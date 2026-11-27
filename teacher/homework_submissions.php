<?php
require_once __DIR__ . '/../config/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/homework_attachments.php';

requireTeacher();

$pdo = getDatabaseConnection();
$teacherId = (int)$_SESSION['user_id'];
$schoolId = (int)$_SESSION['user_school_id'];
$homeworkId = filter_input(INPUT_GET, 'homework_id', FILTER_VALIDATE_INT);
if (!$homeworkId || $homeworkId < 1) {
    http_response_code(404);
    exit('Домашнее задание не найдено.');
}

$homeworkStmt = $pdo->prepare("
    SELECT h.id, h.title, h.due_date, h.class_id, c.name AS class_name, s.name AS subject_name
    FROM homework h
    JOIN classes c ON c.id = h.class_id AND c.school_id = ?
    JOIN subjects s ON s.id = h.subject_id AND s.school_id = c.school_id
    WHERE h.id = ? AND h.teacher_id = ?
    LIMIT 1
");
$homeworkStmt->execute([$schoolId, $homeworkId, $teacherId]);
$homework = $homeworkStmt->fetch(PDO::FETCH_ASSOC);
if (!$homework) {
    http_response_code(404);
    exit('Домашнее задание не найдено.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
    $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';
    $studentId = filter_input(INPUT_POST, 'student_id', FILTER_VALIDATE_INT);
    $reviewComment = isset($_POST['review_comment']) && is_string($_POST['review_comment'])
        ? trim($_POST['review_comment'])
        : '';

    try {
        if (!in_array($action, ['mark_reviewed', 'return_to_student'], true)
            || !$studentId || $studentId < 1) {
            throw new InvalidArgumentException('Некорректный запрос проверки ответа.');
        }
        if (strlen($reviewComment) > 40000) {
            throw new InvalidArgumentException('Комментарий учителя слишком длинный.');
        }
        if ($action === 'return_to_student' && $reviewComment === '') {
            throw new InvalidArgumentException('Укажите, что ученику нужно исправить.');
        }
        if ($action === 'return_to_student' && !empty($homework['due_date'])
            && $homework['due_date'] < date('Y-m-d')) {
            throw new InvalidArgumentException('После срока сдачи нельзя вернуть ответ на доработку.');
        }

        $submissionStmt = $pdo->prepare("
            SELECT hc.submitted_at
            FROM homework_completion hc
            JOIN users u ON u.id = hc.student_id
            JOIN roles r ON r.id = u.role_id AND r.name = 'student'
            WHERE hc.homework_id = ? AND hc.student_id = ?
                AND hc.submitted_at IS NOT NULL
                AND u.class_id = ? AND u.school_id = ? AND u.is_active = 1
            LIMIT 1
        ");
        $submissionStmt->execute([
            $homeworkId,
            $studentId,
            (int)$homework['class_id'],
            $schoolId
        ]);
        if (!$submissionStmt->fetchColumn()) {
            throw new InvalidArgumentException('Ответ ученика не найден.');
        }

        if ($action === 'mark_reviewed') {
            $updateStmt = $pdo->prepare("
                UPDATE homework_completion
                SET status = CASE WHEN status = 'not_done' THEN 'done' ELSE status END,
                    review_status = 'reviewed', review_comment = NULLIF(?, ''), reviewed_at = NOW()
                WHERE homework_id = ? AND student_id = ?
            ");
            $updateStmt->execute([$reviewComment, $homeworkId, $studentId]);
            $_SESSION['success_message'] = 'Ответ отмечен как проверенный.';
        } else {
            $updateStmt = $pdo->prepare("
                UPDATE homework_completion
                SET status = 'not_done', review_status = 'returned', review_comment = ?, reviewed_at = NOW()
                WHERE homework_id = ? AND student_id = ?
            ");
            $updateStmt->execute([$reviewComment, $homeworkId, $studentId]);
            $_SESSION['success_message'] = 'Ответ возвращён ученику на доработку.';
        }

        header('Location: homework_submissions.php?homework_id=' . $homeworkId . '#student-' . $studentId);
        exit;
    } catch (PDOException $e) {
        $_SESSION['error_message'] = publicErrorMessage($e, basename(__FILE__));
    } catch (InvalidArgumentException $e) {
        $_SESSION['error_message'] = $e->getMessage();
    }

    header('Location: homework_submissions.php?homework_id=' . $homeworkId . '#student-' . (int)$studentId);
    exit;
}

$studentsStmt = $pdo->prepare("
    SELECT u.id, u.full_name,
           hc.status AS submission_status, hc.submitted_at, hc.student_comment, hc.answer_files,
           hc.review_status, hc.review_comment, hc.reviewed_at
    FROM users u
    JOIN roles r ON r.id = u.role_id AND r.name = 'student'
    LEFT JOIN homework_completion hc
        ON hc.student_id = u.id AND hc.homework_id = ?
    WHERE u.class_id = ? AND u.school_id = ? AND u.is_active = 1
    ORDER BY u.full_name, u.id
");
$studentsStmt->execute([$homeworkId, (int)$homework['class_id'], $schoolId]);
$students = $studentsStmt->fetchAll(PDO::FETCH_ASSOC);
$submittedCount = 0;
foreach ($students as $student) {
    if (!empty($student['submitted_at'])) {
        $submittedCount++;
    }
}

$successMessage = $_SESSION['success_message'] ?? null;
$errorMessage = $_SESSION['error_message'] ?? null;
unset($_SESSION['success_message'], $_SESSION['error_message']);
$returnAllowed = empty($homework['due_date']) || $homework['due_date'] >= date('Y-m-d');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <link rel="shortcut icon" href="../logo.png">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Ответы учеников — домашнее задание</title>
    <link rel="stylesheet" href="../css/teacher.css">
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            line-height: 1.55;
        }
        .dashboard-container { display: flex; min-height: 100vh; align-items: stretch; }
        .sidebar { flex: 0 0 280px; }
        .sidebar-header {
            padding: 20px;
            border-bottom: 1px solid rgba(148, 163, 184, .35);
        }
        .sidebar-header h1 { margin: 0 0 6px; font-size: 20px; }
        .sidebar-header p { margin: 0; }
        .sidebar-nav { padding: 0; }
        .user-info {
            padding: 15px 20px;
            border-bottom: 1px solid rgba(148, 163, 184, .35);
        }
        .user-info strong { display: block; margin-bottom: 8px; }
        .user-info .role-badge { margin: 0; }
        .nav-menu { margin: 0; padding: 0; list-style: none; }
        .nav-section { padding: 12px 20px; font-size: 11px; text-transform: uppercase; }
        .nav-link {
            display: block;
            padding: 12px 20px;
            border-left: 3px solid transparent;
            color: rgba(255,255,255,.86);
            text-decoration: none;
            transition: background .2s, border-color .2s;
        }
        .nav-link:hover, .nav-link.active {
            background: rgba(255,255,255,.1);
            border-left-color: #60a5fa;
            color: #fff;
        }
        .main-content { min-width: 0; flex: 1; }
        .content-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            min-height: 100px;
        }
        .header-title h1 { margin: 0 0 5px; font-size: 1.8em; }
        .header-title p { margin: 0; color: #64748b; }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 9px 13px;
            border: 0;
            text-decoration: none;
            cursor: pointer;
            white-space: nowrap;
        }
        .btn-secondary { background: #e2e8f0; color: #1f2937 !important; }
        .submission-section { padding: 24px; }
        .submission-section h2 { margin: 0 0 8px; font-size: 20px; }
        .submission-summary { margin: 0 0 18px; color: #64748b; }
        .submission-table-wrap { max-width: 100%; overflow-x: auto; }
        .submission-table { width: 100%; border-collapse: separate; border-spacing: 0; }
        .submission-table th, .submission-table td {
            padding: 14px;
            vertical-align: top;
            text-align: left;
            border-bottom: 1px solid #dbe4f0;
        }
        .submission-table th { color: #475569; font-size: 12px; text-transform: uppercase; letter-spacing: .04em; }
        .submission-table tbody tr:hover td { background: #f8fafc; }
        .submission-table td:first-child { width: 22%; font-weight: 600; }
        .submission-table td:last-child { width: 34%; }
        .student-profile-link { color: #1d4ed8; text-decoration: none; }
        .student-profile-link:hover { text-decoration: underline; }
        .submission-state {
            display: inline-block;
            margin: 0 5px 5px 0;
            padding: 5px 10px;
            border-radius: 999px;
            background: #e2e8f0;
            font-size: 12px;
            font-weight: 700;
        }
        .submission-state.pending { background: #dbeafe; color: #1d4ed8; }
        .submission-state.reviewed { background: #dcfce7; color: #166534; }
        .submission-state.returned { background: #f3e8ff; color: #6b21a8; }
        .submission-answer {
            max-width: 480px;
            margin-top: 9px;
            padding: 10px 12px;
            border: 1px solid #e2e8f0;
            border-radius: 9px;
            background: #f8fafc;
            white-space: pre-wrap;
            overflow-wrap: anywhere;
        }
        .submission-answer-files { display: grid; gap: 6px; margin-top: 9px; }
        .submission-answer-files a { color: #1d4ed8; overflow-wrap: anywhere; text-decoration: none; }
        .submission-answer-files a:hover { text-decoration: underline; }
        .submission-details { margin-top: 8px; }
        .submission-details summary {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 10px;
            border: 1px solid #dbe4f0;
            border-radius: 8px;
            background: #fff;
            color: #1d4ed8;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            list-style: none;
        }
        .submission-details summary::-webkit-details-marker { display: none; }
        .submission-details summary::before { content: '＋'; font-size: 14px; }
        .submission-details[open] summary::before { content: '−'; }
        .submission-details-content { padding: 10px 0 2px; }
        .review-form { min-width: 260px; display: grid; gap: 8px; }
        .review-form label { display: grid; gap: 6px; color: #475569; font-size: 13px; font-weight: 600; }
        .review-form textarea { width: 100%; min-height: 76px; padding: 10px; resize: vertical; }
        .review-actions { display: flex; flex-wrap: wrap; gap: 8px; }
        .review-actions .btn { padding: 8px 11px; }
        .review-hint { display: block; color: #64748b; font-size: 12px; }
        @media (max-width: 768px) {
            .submission-section { padding: 16px; }
            .content-header, .content-body { padding: 20px !important; }
            .sidebar { flex-basis: auto; }
            .submission-table { min-width: 850px; }
        }
        @media (max-width: 560px) {
            .content-header { flex-direction: column; align-items: flex-start; }
            .header-title h1 { font-size: 1.45em; }
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php $teacherActivePage = 'homework'; require __DIR__ . '/../includes/teacher_sidebar.php'; ?>
    <?php if ($successMessage || $errorMessage): ?>
        <div class="journal-toast-stack" aria-live="polite" aria-atomic="false">
            <?php foreach ([[$successMessage, 'success'], [$errorMessage, 'error']] as [$message, $type]): ?>
                <?php if ($message): ?>
                    <div class="journal-toast<?= $type === 'error' ? ' is-error' : '' ?>" role="<?= $type === 'error' ? 'alert' : 'status' ?>">
                        <?= htmlspecialchars((string)$message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <script>
            document.querySelectorAll('.journal-toast').forEach(function (toast) {
                window.setTimeout(function () {
                    toast.classList.add('is-leaving');
                    window.setTimeout(function () {
                        toast.remove();
                    }, 180);
                }, 3500);
            });
        </script>
    <?php endif; ?>
    <main class="main-content">
        <header class="content-header">
            <div class="header-title">
                <h1>Ответы учеников</h1>
                <p>
                    <?= htmlspecialchars($homework['title'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> —
                    <?= htmlspecialchars($homework['class_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>,
                    <?= htmlspecialchars($homework['subject_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                </p>
            </div>
            <a class="btn btn-secondary" href="homework.php">← К заданиям</a>
        </header>

        <div class="content-body">
            <section class="section submission-section">
                <h2>Срок сдачи: <?= $homework['due_date'] ? date('d.m.Y', strtotime($homework['due_date'])) : 'не указан' ?></h2>
                <p class="submission-summary">
                    Отправили ответ: <?= $submittedCount ?> из <?= count($students) ?> учеников.
                    <?php if (!$returnAllowed): ?>Срок повторной отправки прошёл; можно только отметить ответ проверенным.<?php endif; ?>
                </p>

                <?php if (!$students): ?>
                    <p class="empty-state">В этом классе нет активных учеников.</p>
                <?php else: ?>
                    <div class="submission-table-wrap">
                        <table class="submission-table">
                            <thead>
                            <tr>
                                <th>Ученик</th>
                                <th>Статус и ответ</th>
                                <th>Проверка учителя</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($students as $student): ?>
                                <?php
                                $hasSubmission = !empty($student['submitted_at']);
                                $reviewStatus = is_string($student['review_status'] ?? null)
                                    ? $student['review_status']
                                    : 'pending';
                                $reviewStatusText = [
                                    'pending' => 'Ожидает проверки',
                                    'reviewed' => 'Проверено',
                                    'returned' => 'Нужна доработка'
                                ][$reviewStatus] ?? 'Ожидает проверки';
                                ?>
                                <tr id="student-<?= (int)$student['id'] ?>">
                                    <td>
                                        <strong>
                                            <a
                                                class="student-profile-link"
                                                href="student.php?id=<?= (int)$student['id'] ?>&amp;class_id=<?= (int)$homework['class_id'] ?>&amp;back=homework_submissions&amp;homework_id=<?= (int)$homeworkId ?>"
                                            ><?= htmlspecialchars($student['full_name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></a>
                                        </strong>
                                    </td>
                                    <td>
                                        <?php if (!$hasSubmission): ?>
                                            <span class="submission-state">Не отправлено</span>
                                        <?php else: ?>
                                            <span class="submission-state <?= htmlspecialchars($reviewStatus, ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars($reviewStatusText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                                            </span>
                                            <?php if ($student['submission_status'] === 'late'): ?>
                                                <span class="submission-state">Сдано с опозданием</span>
                                            <?php endif; ?>
                                            <details class="submission-details">
                                                <summary>Ответ от <?= date('d.m.Y H:i', strtotime($student['submitted_at'])) ?></summary>
                                                <div class="submission-details-content">
                                                    <?php if (is_string($student['student_comment']) && trim($student['student_comment']) !== ''): ?>
                                                        <div class="submission-answer"><?= nl2br(htmlspecialchars($student['student_comment'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?></div>
                                                    <?php endif; ?>
                                                    <?php
                                                    $answerFiles = json_decode((string)($student['answer_files'] ?? ''), true);
                                                    if (is_array($answerFiles) && $answerFiles):
                                                    ?>
                                                        <div class="submission-answer-files">
                                                            <?php foreach ($answerFiles as $answerFile):
                                                                $filename = is_array($answerFile) ? ($answerFile['filename'] ?? '') : '';
                                                                $originalName = is_array($answerFile) ? ($answerFile['original_name'] ?? '') : '';
                                                                if (!is_string($filename) || !isHomeworkSubmissionFilename($filename)) {
                                                                    continue;
                                                                }
                                                                if (!is_string($originalName) || $originalName === '') {
                                                                    $originalName = $filename;
                                                                }
                                                            ?>
                                                                <div>
                                                                    📎 <a href="../homework_submission_download.php?homework_id=<?= (int)$homeworkId ?>&amp;student_id=<?= (int)$student['id'] ?>&amp;file=<?= rawurlencode($filename) ?>">
                                                                        <?= htmlspecialchars($originalName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>
                                                                    </a>
                                                                </div>
                                                            <?php endforeach; ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </details>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!$hasSubmission): ?>
                                            —
                                        <?php else: ?>
                                            <details class="submission-details">
                                                <summary>Проверка: <?= htmlspecialchars($reviewStatusText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></summary>
                                                <div class="submission-details-content">
                                                    <?php if ($reviewStatus === 'reviewed' && !empty($student['reviewed_at'])): ?>
                                                        <div class="review-hint">Проверено: <?= date('d.m.Y H:i', strtotime($student['reviewed_at'])) ?></div>
                                                    <?php endif; ?>
                                                    <form method="POST" action="homework_submissions.php?homework_id=<?= (int)$homeworkId ?>" class="review-form">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="student_id" value="<?= (int)$student['id'] ?>">
                                                        <label>
                                                            Комментарий ученику:
                                                            <textarea name="review_comment" maxlength="10000"><?= htmlspecialchars((string)($student['review_comment'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></textarea>
                                                        </label>
                                                        <div class="review-actions">
                                                            <button class="btn btn-success" type="submit" name="action" value="mark_reviewed">Отметить проверенным</button>
                                                            <?php if ($returnAllowed): ?>
                                                                <button class="btn btn-secondary" type="submit" name="action" value="return_to_student">Вернуть на доработку</button>
                                                            <?php endif; ?>
                                                        </div>
                                                        <?php if ($reviewStatus === 'returned'): ?>
                                                            <small class="review-hint">Ученик сможет отправить исправленный ответ до срока сдачи.</small>
                                                        <?php endif; ?>
                                                    </form>
                                                </div>
                                            </details>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        </div>
    </main>
</div>
</body>
</html>
