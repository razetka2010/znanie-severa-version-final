<?php
require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/auth.php';
require_once __DIR__ . '/config/homework_attachments.php';

requireAuth();
$role = $_SESSION['user_role'] ?? '';
$userId = (int)($_SESSION['user_id'] ?? 0);
$schoolId = (int)($_SESSION['user_school_id'] ?? 0);

if ($role === 'student') {
    requireStudent();
    $studentId = $userId;
} elseif (in_array($role, ['teacher', 'class_teacher'], true)) {
    requireTeacher();
    $studentId = filter_input(INPUT_GET, 'student_id', FILTER_VALIDATE_INT);
} else {
    http_response_code(404);
    exit('Файл не найден.');
}

$homeworkId = filter_input(INPUT_GET, 'homework_id', FILTER_VALIDATE_INT);
$filename = isset($_GET['file']) && is_string($_GET['file']) ? $_GET['file'] : '';
if (!$homeworkId || $homeworkId < 1 || !$studentId || $studentId < 1
    || !isHomeworkSubmissionFilename($filename)) {
    http_response_code(404);
    exit('Файл не найден.');
}

$pdo = getDatabaseConnection();
$stmt = $pdo->prepare("
    SELECT hc.student_id, hc.answer_files, h.teacher_id, h.class_id, c.school_id,
           u.class_id AS student_class_id, u.school_id AS student_school_id, r.name AS student_role
    FROM homework_completion hc
    JOIN homework h ON h.id = hc.homework_id
    JOIN classes c ON c.id = h.class_id
    JOIN users u ON u.id = hc.student_id
    JOIN roles r ON r.id = u.role_id
    WHERE hc.homework_id = ? AND hc.student_id = ?
    LIMIT 1
");
$stmt->execute([$homeworkId, $studentId]);
$submission = $stmt->fetch(PDO::FETCH_ASSOC);

$canDownload = false;
if ($submission && $submission['student_role'] === 'student'
    && (int)$submission['student_class_id'] === (int)$submission['class_id']
    && (int)$submission['student_school_id'] === (int)$submission['school_id']) {
    if ($role === 'student') {
        $canDownload = (int)$submission['student_id'] === $userId
            && (int)$submission['student_school_id'] === $schoolId;
    } else {
        $canDownload = (int)$submission['teacher_id'] === $userId
            && (int)$submission['school_id'] === $schoolId;
    }
}

if (!$canDownload) {
    http_response_code(404);
    exit('Файл не найден.');
}

$answerFiles = is_string($submission['answer_files'])
    ? json_decode($submission['answer_files'], true)
    : [];
if (!is_array($answerFiles)) {
    http_response_code(404);
    exit('Файл не найден.');
}

$originalName = null;
foreach ($answerFiles as $answerFile) {
    if (is_array($answerFile) && ($answerFile['filename'] ?? null) === $filename) {
        $originalName = is_string($answerFile['original_name'] ?? null)
            ? $answerFile['original_name']
            : $filename;
        break;
    }
}
if ($originalName === null) {
    http_response_code(404);
    exit('Файл не найден.');
}

$directory = homeworkSubmissionDirectory();
$realDirectory = realpath($directory);
$path = $directory . DIRECTORY_SEPARATOR . $filename;
$realPath = realpath($path);
if ($realDirectory === false || $realPath === false
    || strpos($realPath, $realDirectory . DIRECTORY_SEPARATOR) !== 0
    || !is_file($realPath) || !is_readable($realPath)) {
    error_log('Вложение ответа на домашнее задание отсутствует или недоступно.');
    http_response_code(404);
    exit('Файл не найден.');
}

$originalName = basename(str_replace('\\', '/', $originalName));
$fallbackName = preg_replace('/[^A-Za-z0-9._-]/', '_', $originalName);
if ($fallbackName === '' || $fallbackName === null) {
    $fallbackName = 'homework-answer.' . strtolower(pathinfo($filename, PATHINFO_EXTENSION));
}

header('Content-Type: application/octet-stream');
header('Content-Length: ' . filesize($realPath));
header('Content-Disposition: attachment; filename="' . $fallbackName . '"; filename*=UTF-8\'\'' . rawurlencode($originalName));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
session_write_close();
readfile($realPath);
