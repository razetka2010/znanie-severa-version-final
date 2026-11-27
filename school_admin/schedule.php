<?php
require_once __DIR__ . '/../config/session.php';
require_once '../config/database.php';
require_once '../config/auth.php';
require_once __DIR__ . '/../includes/periods_helper.php';

requireSchoolAdmin();

$pdo = getDatabaseConnection();
$context = getSchoolAdminContext($pdo);
$school_id = (int)$context['school_id'];
$school = $context['school'];
$school_periods = getSchoolPeriods($pdo, (int)$school_id);

try {
    // Добавляем базовые предметы если их нет
    $check_subjects = $pdo->prepare("SELECT COUNT(*) as count FROM subjects WHERE school_id = ?");
    $check_subjects->execute([$school_id]);
    $subjects_count = $check_subjects->fetch()['count'];

    if ($subjects_count == 0) {
        $base_subjects = [
                ['name' => 'Математика', 'short_name' => 'Матем'],
                ['name' => 'Русский язык', 'short_name' => 'Рус яз'],
                ['name' => 'Литература', 'short_name' => 'Лит-ра'],
                ['name' => 'История', 'short_name' => 'Ист'],
                ['name' => 'Обществознание', 'short_name' => 'Общ'],
                ['name' => 'География', 'short_name' => 'Геогр'],
                ['name' => 'Биология', 'short_name' => 'Биол'],
                ['name' => 'Физика', 'short_name' => 'Физ'],
                ['name' => 'Химия', 'short_name' => 'Хим'],
                ['name' => 'Английский язык', 'short_name' => 'Англ'],
                ['name' => 'Информатика', 'short_name' => 'Инф'],
                ['name' => 'Физкультура', 'short_name' => 'Физ-ра'],
                ['name' => 'Музыка', 'short_name' => 'Муз'],
                ['name' => 'ИЗО', 'short_name' => 'ИЗО'],
                ['name' => 'Технология', 'short_name' => 'Техн']
        ];

        $stmt = $pdo->prepare("INSERT INTO subjects (school_id, name, short_name) VALUES (?, ?, ?)");
        foreach ($base_subjects as $subject) {
            $stmt->execute([$school_id, $subject['name'], $subject['short_name']]);
        }
    }
} catch (PDOException $e) {
    error_log("Ошибка при создании таблицы subjects: " . $e->getMessage());
}

$action = $_POST['action'] ?? $_GET['action'] ?? 'view';
$schedule_id = isset($_POST['id']) ? intval($_POST['id']) : (isset($_GET['id']) ? intval($_GET['id']) : 0);

function scheduleAssignmentIsValid(PDO $pdo, int $school_id, int $class_id, int $subject_id, int $teacher_id): bool
{
    $stmt = $pdo->prepare("\n        SELECT 1\n        FROM classes c\n        JOIN subjects s ON s.id = ? AND s.school_id = c.school_id\n        JOIN users u ON u.id = ? AND u.school_id = c.school_id\n        JOIN roles r ON r.id = u.role_id AND r.name IN ('teacher', 'class_teacher')\n        WHERE c.id = ? AND c.school_id = ? AND s.is_active = 1 AND u.is_active = 1\n        LIMIT 1\n    ");
    $stmt->execute([$subject_id, $teacher_id, $class_id, $school_id]);

    return (bool)$stmt->fetchColumn();
}

function scheduleSlotExists(PDO $pdo, int $school_id, int $class_id, string $lesson_date, ?int $lesson_number): bool
{
    $sql = "SELECT id FROM schedule WHERE class_id = ? AND lesson_date = ? AND school_id = ?";
    $params = [$class_id, $lesson_date, $school_id];
    if ($lesson_number === null) {
        $sql .= " AND lesson_number IS NULL";
    } else {
        $sql .= " AND lesson_number = ?";
        $params[] = $lesson_number;
    }
    $sql .= " LIMIT 1";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (bool)$stmt->fetchColumn();
}

function scheduleWeeklyPlanWarnings(PDO $pdo, int $school_id, int $class_id, int $subject_id, array $lesson_dates): array
{
    $hours_stmt = $pdo->prepare('SELECT hours_per_week FROM class_subjects WHERE school_id = ? AND class_id = ? AND subject_id = ?');
    $hours_stmt->execute([$school_id, $class_id, $subject_id]);
    $planned_hours = $hours_stmt->fetchColumn();
    if ($planned_hours === false) {
        return [];
    }

    $weeks = [];
    foreach ($lesson_dates as $lesson_date) {
        $date = new DateTimeImmutable($lesson_date);
        $week_start = $date->modify('monday this week')->format('Y-m-d');
        $week_end = (new DateTimeImmutable($week_start))->modify('+6 days')->format('Y-m-d');
        $weeks[$week_start] = $week_end;
    }

    $count_stmt = $pdo->prepare("
        SELECT COUNT(*) FROM schedule
        WHERE school_id = ? AND class_id = ? AND subject_id = ? AND lesson_date BETWEEN ? AND ?
    ");
    $warnings = [];
    foreach ($weeks as $week_start => $week_end) {
        $count_stmt->execute([$school_id, $class_id, $subject_id, $week_start, $week_end]);
        $scheduled = (int)$count_stmt->fetchColumn();
        if ($scheduled > (int)$planned_hours) {
            $warnings[] = sprintf(
                'Внимание: на неделе с %s запланировано %d уроков этого предмета при норме %d ч/нед.',
                date('d.m.Y', strtotime($week_start)),
                $scheduled,
                (int)$planned_hours
            );
        }
    }
    return $warnings;
}

function scheduleDateRestriction(PDO $pdo, int $school_id, string $lesson_date): ?string
{
    $date = DateTime::createFromFormat('Y-m-d', $lesson_date);
    if (!$date || $date->format('Y-m-d') !== $lesson_date) {
        return 'Укажите корректную дату урока.';
    }

    $period = getPeriodForDate($pdo, $school_id, $lesson_date);
    if (!$period) {
        return 'Дата урока не входит ни в один активный учебный период.';
    }
    if ((int)$period['is_locked'] === 1) {
        return 'Учебный период закрыт. Изменять расписание в нём нельзя.';
    }

    return null;
}

// Получаем классы
$classes = [];
try {
    $stmt = $pdo->prepare("SELECT id, name, grade_level FROM classes WHERE school_id = ? ORDER BY grade_level, name");
    $stmt->execute([$school_id]);
    $classes = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Ошибка при получении классов: " . $e->getMessage());
}

// Получаем предметы
$subjects = [];
try {
    $stmt = $pdo->prepare("SELECT id, name, short_name FROM subjects WHERE school_id = ? AND is_active = 1 ORDER BY name");
    $stmt->execute([$school_id]);
    $subjects = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Ошибка при получении предметов: " . $e->getMessage());
}

// Получаем учителей
$teachers = [];
try {
    $stmt = $pdo->prepare("
        SELECT u.id, u.full_name 
        FROM users u 
        JOIN roles r ON u.role_id = r.id 
        WHERE u.school_id = ? AND r.name IN ('teacher', 'class_teacher') AND u.is_active = 1
        ORDER BY u.full_name
    ");
    $stmt->execute([$school_id]);
    $teachers = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Ошибка при получении учителей: " . $e->getMessage());
}

// Обработка добавления расписания
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_token();
    if ($action === 'add') {
        $class_id = intval($_POST['class_id']);
        $subject_id = intval($_POST['subject_id']);
        $teacher_id = intval($_POST['teacher_id']);
        $lesson_date = $_POST['lesson_date'];
        $lesson_number = !empty($_POST['lesson_number']) ? intval($_POST['lesson_number']) : null;
        $room = trim($_POST['room'] ?? '');

        // Валидация
        $errors = [];

        if (empty($class_id)) {
            $errors[] = "Выберите класс";
        }

        if (empty($subject_id)) {
            $errors[] = "Выберите предмет";
        }

        if (empty($teacher_id)) {
            $errors[] = "Выберите учителя";
        }

        if (empty($lesson_date)) {
            $errors[] = "Выберите дату урока";
        }

        if (!$errors && ($date_error = scheduleDateRestriction($pdo, (int)$school_id, $lesson_date)) !== null) {
            $errors[] = $date_error;
        }

        if (!$errors && !scheduleAssignmentIsValid($pdo, $school_id, $class_id, $subject_id, $teacher_id)) {
            $errors[] = "Класс, предмет и учитель должны относиться к этой школе и быть активными";
        }

        if (empty($errors)) {
            try {
                // Проверяем, нет ли уже урока в это время
                if (scheduleSlotExists($pdo, $school_id, $class_id, $lesson_date, $lesson_number)) {
                    $errors[] = "У этого класса уже есть урок в это время";
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO schedule (school_id, class_id, subject_id, teacher_id, lesson_date, lesson_number, room) 
                        VALUES (?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([
                            $school_id, $class_id, $subject_id, $teacher_id,
                            $lesson_date, $lesson_number, $room
                    ]);
                    $plan_warnings = scheduleWeeklyPlanWarnings($pdo, $school_id, $class_id, $subject_id, [$lesson_date]);
                    if ($plan_warnings) {
                        $_SESSION['warning_message'] = implode(' ', $plan_warnings);
                    }
                    logUserAction($pdo, 'schedule_lesson_created', json_encode([
                        'school_id' => $school_id,
                        'class_id' => $class_id,
                        'subject_id' => $subject_id,
                        'lesson_date' => $lesson_date
                    ], JSON_UNESCAPED_UNICODE));

                    $_SESSION['success_message'] = "Урок успешно добавлен в расписание!";
                    header('Location: schedule.php');
                    exit;
                }
            } catch (PDOException $e) {
                $_SESSION['error_message'] = publicErrorMessage($e, basename(__FILE__));
            }
        } else {
            $_SESSION['error_message'] = implode("<br>", $errors);
        }
    }
    // Обработка массового добавления расписания на месяц
    elseif ($action === 'add_month') {
        $class_id = intval($_POST['class_id']);
        $subject_id = intval($_POST['subject_id']);
        $teacher_id = intval($_POST['teacher_id']);
        $month = $_POST['month'];
        $lesson_number = !empty($_POST['lesson_number']) ? intval($_POST['lesson_number']) : null;
        $room = trim($_POST['room'] ?? '');
        $days_of_week = $_POST['days_of_week'] ?? [];

        $errors = [];

        if (empty($class_id)) $errors[] = "Выберите класс";
        if (empty($subject_id)) $errors[] = "Выберите предмет";
        if (empty($teacher_id)) $errors[] = "Выберите учителя";
        if (empty($month)) $errors[] = "Выберите месяц";
        if (empty($days_of_week)) $errors[] = "Выберите дни недели";

        if (!$errors && !scheduleAssignmentIsValid($pdo, $school_id, $class_id, $subject_id, $teacher_id)) {
            $errors[] = "Класс, предмет и учитель должны относиться к этой школе и быть активными";
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();

                $year = date('Y', strtotime($month . '-01'));
                $month_num = date('m', strtotime($month . '-01'));
                $days_in_month = cal_days_in_month(CAL_GREGORIAN, $month_num, $year);
                $lessons_added = 0;
                $added_dates = [];

                for ($day = 1; $day <= $days_in_month; $day++) {
                    $date = sprintf("%d-%02d-%02d", $year, $month_num, $day);
                    $day_of_week = date('N', strtotime($date)); // 1-понедельник, 7-воскресенье

                    if (in_array($day_of_week, $days_of_week)) {
                        $date_error = scheduleDateRestriction($pdo, (int)$school_id, $date);
                        if ($date_error !== null) {
                            throw new InvalidArgumentException($date_error);
                        }
                        // Проверяем, нет ли уже урока в эту дату
                        if (!scheduleSlotExists($pdo, $school_id, $class_id, $date, $lesson_number)) {
                            $stmt = $pdo->prepare("
                                INSERT INTO schedule (school_id, class_id, subject_id, teacher_id, lesson_date, lesson_number, room) 
                                VALUES (?, ?, ?, ?, ?, ?, ?)
                            ");
                            $stmt->execute([
                                    $school_id, $class_id, $subject_id, $teacher_id,
                                    $date, $lesson_number, $room
                            ]);
                            $lessons_added++;
                            $added_dates[] = $date;
                        }
                    }
                }

                $pdo->commit();
                $plan_warnings = scheduleWeeklyPlanWarnings($pdo, $school_id, $class_id, $subject_id, $added_dates);
                if ($plan_warnings) {
                    $_SESSION['warning_message'] = implode(' ', $plan_warnings);
                }
                logUserAction($pdo, 'schedule_month_created', json_encode([
                    'school_id' => $school_id,
                    'class_id' => $class_id,
                    'subject_id' => $subject_id,
                    'month' => $month,
                    'lessons_added' => $lessons_added
                ], JSON_UNESCAPED_UNICODE));
                $_SESSION['success_message'] = "Расписание успешно добавлено! Добавлено $lessons_added уроков на месяц.";
                header('Location: schedule.php');
                exit;

            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $_SESSION['error_message'] = publicErrorMessage($e, basename(__FILE__));
            } catch (InvalidArgumentException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $_SESSION['error_message'] = $e->getMessage();
            }
        } else {
            $_SESSION['error_message'] = implode("<br>", $errors);
        }
    }
}

// Обработка удаления урока
if ($action === 'delete' && $schedule_id > 0) {
    try {
        $date_stmt = $pdo->prepare('SELECT lesson_date FROM schedule WHERE id = ? AND school_id = ?');
        $date_stmt->execute([$schedule_id, $school_id]);
        $lesson_date = $date_stmt->fetchColumn();
        if ($lesson_date === false) {
            throw new InvalidArgumentException('Урок не найден в вашей школе.');
        }
        $date_error = scheduleDateRestriction($pdo, (int)$school_id, (string)$lesson_date);
        if ($date_error !== null) {
            throw new InvalidArgumentException($date_error);
        }
        $stmt = $pdo->prepare("DELETE FROM schedule WHERE id = ? AND school_id = ?");
        $stmt->execute([$schedule_id, $school_id]);
        logUserAction($pdo, 'schedule_lesson_deleted', json_encode([
            'school_id' => $school_id,
            'schedule_id' => $schedule_id,
            'lesson_date' => $lesson_date
        ], JSON_UNESCAPED_UNICODE));

        $_SESSION['success_message'] = "Урок успешно удален из расписания!";
        header('Location: schedule.php');
        exit;
    } catch (PDOException $e) {
        $_SESSION['error_message'] = publicErrorMessage($e, basename(__FILE__));
        header('Location: schedule.php');
        exit;
    } catch (InvalidArgumentException $e) {
        $_SESSION['error_message'] = $e->getMessage();
        header('Location: schedule.php');
        exit;
    }
}

// Получение расписания для просмотра
$schedule = [];
$filter_class_id = isset($_GET['filter_class_id']) ? intval($_GET['filter_class_id']) : 0;
$filter_month = isset($_GET['filter_month']) && is_string($_GET['filter_month']) ? $_GET['filter_month'] : date('Y-m');
if ($filter_month !== '' && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $filter_month)) {
    $filter_month = date('Y-m');
}

try {
    $sql = "
        SELECT 
            s.*,
            c.name as class_name,
            sub.name as subject_name,
            sub.short_name as subject_short,
            u.full_name as teacher_name
        FROM schedule s
        JOIN classes c ON s.class_id = c.id
        JOIN subjects sub ON s.subject_id = sub.id
        JOIN users u ON s.teacher_id = u.id
        WHERE s.school_id = ?
    ";

    $params = [$school_id];

    if ($filter_class_id > 0) {
        $sql .= " AND s.class_id = ?";
        $params[] = $filter_class_id;
    }

    if ($filter_month) {
        $sql .= " AND DATE_FORMAT(s.lesson_date, '%Y-%m') = ?";
        $params[] = $filter_month;
    }

    $sql .= " ORDER BY s.lesson_date, s.lesson_number";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $schedule = $stmt->fetchAll();
} catch (PDOException $e) {
    error_log("Ошибка при получении расписания: " . $e->getMessage());
    $_SESSION['error_message'] = publicErrorMessage($e, basename(__FILE__));
} catch (Exception $e) {
    $_SESSION['error_message'] = publicErrorMessage($e, basename(__FILE__));
}

// Группировка расписания по датам для календаря
$schedule_by_date = [];
foreach ($schedule as $lesson) {
    $date = $lesson['lesson_date'];
    if (!isset($schedule_by_date[$date])) {
        $schedule_by_date[$date] = [];
    }
    $schedule_by_date[$date][] = $lesson;
}

$month_names = [
    1 => 'январь', 'февраль', 'март', 'апрель', 'май', 'июнь',
    'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'
];
$weekday_names = [
    1 => 'понедельник', 'вторник', 'среда', 'четверг',
    'пятница', 'суббота', 'воскресенье'
];
$selected_month = (int)substr($filter_month, 5, 2);
$schedule_period_label = $filter_month === ''
    ? 'Все месяцы'
    : $month_names[$selected_month] . ' ' . substr($filter_month, 0, 4);

function scheduleCountLabel(int $count, string $one, string $few, string $many): string
{
    $last_two_digits = $count % 100;
    if ($last_two_digits >= 11 && $last_two_digits <= 14) {
        $word = $many;
    } else {
        $last_digit = $count % 10;
        $word = $last_digit === 1 ? $one : ($last_digit >= 2 && $last_digit <= 4 ? $few : $many);
    }

    return $count . ' ' . $word;
}
?>

<!DOCTYPE html>
<html lang="ru">
<head>
    <link rel="shortcut icon" href="../logo.png" />
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Расписание - Администратор школы</title>
    <link rel="stylesheet" href="../css/dashboard.css">
    <style>
        .alert-warning {
    padding: 10px 15px;
    border-radius: 4px;
    margin-bottom: 15px;
    background: #fff3cd;
    color: #856404;
    border: 1px solid #ffeeba;
        }
        .schedule-container {
            margin-top: 20px;
        }

        .calendar-view {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .calendar-day {
            background: white;
            border-radius: 8px;
            padding: 15px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }

        .calendar-date {
            font-weight: bold;
            font-size: 1.1em;
            margin-bottom: 10px;
            padding-bottom: 8px;
            border-bottom: 2px solid #3498db;
        }

        .lesson-item {
            padding: 8px;
            margin-bottom: 8px;
            background: #f8f9fa;
            border-radius: 4px;
            border-left: 3px solid #3498db;
        }

        .lesson-time {
            font-weight: bold;
            color: #2c3e50;
        }

        .lesson-subject {
            color: #7f8c8d;
            font-size: 0.9em;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 15px;
            margin-bottom: 20px;
        }

        .form-group {
            margin-bottom: 15px;
        }

        .form-group label {
            display: block;
            margin-bottom: 5px;
            font-weight: 600;
            color: #2c3e50;
        }

        .form-group input, .form-group select {
            width: 100%;
            padding: 8px 12px;
            border: 1px solid #ddd;
            border-radius: 4px;
        }

        .days-checkbox {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 5px;
        }

        .day-checkbox label {
            display: flex;
            align-items: center;
            gap: 5px;
            font-weight: normal;
            cursor: pointer;
        }

        .alert {
            padding: 10px 15px;
            border-radius: 4px;
            margin-bottom: 15px;
        }

        .alert-success {
            background: #d4edda;
            color: #155724;
            border: 1px solid #c3e6cb;
        }

        .alert-error {
            background: #f8d7da;
            color: #721c24;
            border: 1px solid #f5c6cb;
        }

        .btn {
            padding: 8px 16px;
            border: none;
            border-radius: 4px;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
        }

        .btn-primary {
            background: #3498db;
            color: white;
        }

        .btn-secondary {
            background: #95a5a6;
            color: white;
        }

        .btn-danger {
            background: #e74c3c;
            color: white;
        }

        .filter-section {
            background: white;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
            margin-bottom: 20px;
        }

        .empty-state {
            text-align: center;
            padding: 40px 20px;
            color: #666;
            background: #f8f9fa;
            border-radius: 8px;
        }

        .tabs {
            display: flex;
            margin-bottom: 20px;
            border-bottom: 1px solid #ddd;
        }

        .tab {
            padding: 10px 20px;
            cursor: pointer;
            border: 1px solid transparent;
            border-bottom: none;
            border-radius: 4px 4px 0 0;
            margin-right: 5px;
        }

        .tab.active {
            background: white;
            border-color: #ddd;
            border-bottom: 1px solid white;
            margin-bottom: -1px;
        }
    </style>
    <link rel="stylesheet" href="../css/school-admin-schedule.css">
</head>
<body class="schedule-page">
<div class="dashboard-container">
    <?php $schoolAdminActivePage = 'schedule'; require __DIR__ . '/../includes/school_admin_sidebar.php'; ?>

    <main class="main-content">
        <header class="content-header">
            <div class="header-title">
                <h1>Расписание уроков</h1>
                <p><?php echo htmlspecialchars($school['full_name']); ?></p>
            </div>
            <div class="header-actions">
                <a href="schedule.php?action=add" class="btn btn-primary">➕ Добавить урок</a>
                <a href="schedule.php?action=add_month" class="btn btn-primary">📅 Расписание на месяц</a>
            </div>
        </header>

        <div class="content-body">
            <?php if (!$school_periods): ?>
                <div class="alert alert-error">
                    В школе нет активных учебных периодов. Создайте период перед добавлением расписания:
                    <a href="academic_periods.php">Учебные периоды</a>.
                </div>
            <?php endif; ?>
            <?php if (isset($_SESSION['success_message'])): ?>
                <div class="alert alert-success"><?php echo consumeFlashMessage('success_message'); ?></div>
            <?php endif; ?>

            <?php if (isset($_SESSION['warning_message'])): ?>
                <div class="alert-warning"><?php echo consumeFlashMessage('warning_message'); ?></div>
            <?php endif; ?>

            <?php if (isset($_SESSION['error_message'])): ?>
                <div class="alert alert-error"><?php echo consumeFlashMessage('error_message'); ?></div>
            <?php endif; ?>

            <!-- Фильтры -->
            <div class="filter-section">
                <div class="filter-heading">
                    <h2>Параметры просмотра</h2>
                    <p>Выберите месяц и класс, чтобы найти нужные уроки</p>
                </div>
                <form method="GET">
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Класс:</label>
                            <select name="filter_class_id" onchange="this.form.submit()">
                                <option value="">Все классы</option>
                                <?php foreach ($classes as $class): ?>
                                    <option value="<?= $class['id'] ?>" <?= $filter_class_id == $class['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($class['name']) ?> (<?= $class['grade_level'] ?> класс)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Месяц:</label>
                            <input type="month" name="filter_month" value="<?= $filter_month ?>" onchange="this.form.submit()">
                        </div>
                        <div class="form-group">
                            <label>&nbsp;</label>
                            <a href="schedule.php" class="btn btn-secondary">🔄 Сбросить</a>
                        </div>
                    </div>
                </form>
            </div>

            <?php if ($action === 'add'): ?>
                <!-- Форма добавления урока -->
                <div class="admin-form">
                    <h2>Добавить урок в расписание</h2>
                    <form method="POST">
                        <?php echo csrf_field(); ?>
                        <div class="form-grid">
                            <div class="form-group">
                                <label>Класс *</label>
                                <select name="class_id" required>
                                    <option value="">Выберите класс</option>
                                    <?php foreach ($classes as $class): ?>
                                        <option value="<?= $class['id'] ?>"><?= htmlspecialchars($class['name']) ?> (<?= $class['grade_level'] ?> класс)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Предмет *</label>
                                <select name="subject_id" required>
                                    <option value="">Выберите предмет</option>
                                    <?php foreach ($subjects as $subject): ?>
                                        <option value="<?= $subject['id'] ?>"><?= htmlspecialchars($subject['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Учитель *</label>
                                <select name="teacher_id" required>
                                    <option value="">Выберите учителя</option>
                                    <?php foreach ($teachers as $teacher): ?>
                                        <option value="<?= $teacher['id'] ?>"><?= htmlspecialchars($teacher['full_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Дата урока *</label>
                                <input type="date" name="lesson_date" required>
                            </div>
                            <div class="form-group">
                                <label>Номер урока</label>
                                <input type="number" name="lesson_number" min="1" max="8" placeholder="1-8">
                            </div>
                            <div class="form-group">
                                <label>Кабинет</label>
                                <input type="text" name="room" placeholder="Например: 101">
                            </div>
                        </div>
                        <div class="form-actions">
                            <button type="submit" class="btn btn-primary">➕ Добавить урок</button>
                            <a href="schedule.php" class="btn btn-secondary">❌ Отмена</a>
                        </div>
                    </form>
                </div>

            <?php elseif ($action === 'add_month'): ?>
                <!-- Форма добавления расписания на месяц -->
                <div class="admin-form">
                    <h2>Добавить расписание на месяц</h2>
                    <form method="POST">
                        <?php echo csrf_field(); ?>
                        <input type="hidden" name="action" value="add_month">
                        <div class="form-grid">
                            <div class="form-group">
                                <label>Класс *</label>
                                <select name="class_id" required>
                                    <option value="">Выберите класс</option>
                                    <?php foreach ($classes as $class): ?>
                                        <option value="<?= $class['id'] ?>"><?= htmlspecialchars($class['name']) ?> (<?= $class['grade_level'] ?> класс)</option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Предмет *</label>
                                <select name="subject_id" required>
                                    <option value="">Выберите предмет</option>
                                    <?php foreach ($subjects as $subject): ?>
                                        <option value="<?= $subject['id'] ?>"><?= htmlspecialchars($subject['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Учитель *</label>
                                <select name="teacher_id" required>
                                    <option value="">Выберите учителя</option>
                                    <?php foreach ($teachers as $teacher): ?>
                                        <option value="<?= $teacher['id'] ?>"><?= htmlspecialchars($teacher['full_name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Месяц *</label>
                                <input type="month" name="month" required>
                            </div>
                            <div class="form-group">
                                <label>Номер урока</label>
                                <input type="number" name="lesson_number" min="1" max="8" placeholder="1-8">
                            </div>
                            <div class="form-group">
                                <label>Кабинет</label>
                                <input type="text" name="room" placeholder="Например: 101">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Дни недели *</label>
                            <div class="days-checkbox">
                                <div class="day-checkbox">
                                    <label><input type="checkbox" name="days_of_week[]" value="1"> Понедельник</label>
                                </div>
                                <div class="day-checkbox">
                                    <label><input type="checkbox" name="days_of_week[]" value="2"> Вторник</label>
                                </div>
                                <div class="day-checkbox">
                                    <label><input type="checkbox" name="days_of_week[]" value="3"> Среда</label>
                                </div>
                                <div class="day-checkbox">
                                    <label><input type="checkbox" name="days_of_week[]" value="4"> Четверг</label>
                                </div>
                                <div class="day-checkbox">
                                    <label><input type="checkbox" name="days_of_week[]" value="5"> Пятница</label>
                                </div>
                                <div class="day-checkbox">
                                    <label><input type="checkbox" name="days_of_week[]" value="6"> Суббота</label>
                                </div>
                            </div>
                        </div>
                        <div class="form-actions">
                            <button type="submit" class="btn btn-primary">📅 Добавить расписание на месяц</button>
                            <a href="schedule.php" class="btn btn-secondary">❌ Отмена</a>
                        </div>
                    </form>
                </div>

            <?php else: ?>
                <!-- Просмотр расписания -->
                <div class="schedule-container">
                    <div class="schedule-heading">
                        <div>
                            <span class="schedule-eyebrow">ПЛАН УРОКОВ</span>
                            <h2>Расписание: <?= htmlspecialchars($schedule_period_label) ?></h2>
                        </div>
                        <?php if (!empty($schedule_by_date)): ?>
                            <div class="schedule-summary">
                                <span><?= scheduleCountLabel(count($schedule), 'урок', 'урока', 'уроков') ?></span>
                                <span><?= scheduleCountLabel(count($schedule_by_date), 'учебный день', 'учебных дня', 'учебных дней') ?></span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if (empty($schedule_by_date)): ?>
                        <div class="empty-state">
                            <div class="empty-state-icon" aria-hidden="true">📅</div>
                            <h3>На этот период уроков пока нет</h3>
                            <p>Добавьте один урок или создайте расписание сразу на месяц.</p>
                            <div class="empty-state-actions">
                                <a href="schedule.php?action=add" class="btn btn-primary">➕ Добавить урок</a>
                                <a href="schedule.php?action=add_month" class="btn btn-secondary">📅 Заполнить месяц</a>
                            </div>
                        </div>
                    <?php else: ?>
                        <div class="calendar-view">
                            <?php foreach ($schedule_by_date as $date => $lessons): ?>
                                <div class="calendar-day">
                                    <div class="calendar-date">
                                        <span class="calendar-date-number"><?= date('d', strtotime($date)) ?></span>
                                        <span class="calendar-date-info">
                                            <strong><?= ucfirst($weekday_names[(int)date('N', strtotime($date))]) ?></strong>
                                            <span><?= date('d.m.Y', strtotime($date)) ?></span>
                                        </span>
                                        <span class="lesson-count"><?= scheduleCountLabel(count($lessons), 'урок', 'урока', 'уроков') ?></span>
                                    </div>
                                    <?php foreach ($lessons as $lesson): ?>
                                        <div class="lesson-item">
                                            <div class="lesson-time">
                                                <span class="lesson-number"><?= $lesson['lesson_number'] ? htmlspecialchars((string)$lesson['lesson_number']) : '—' ?></span>
                                                <span><?= $lesson['lesson_number'] ? 'урок' : 'Номер не указан' ?></span>
                                                <?php if ($lesson['room']): ?>
                                                    <span class="lesson-room">Каб. <?= htmlspecialchars($lesson['room']) ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="lesson-subject">
                                                <strong><?= htmlspecialchars($lesson['subject_name']) ?></strong>
                                                <span class="lesson-class"><?= htmlspecialchars($lesson['class_name']) ?></span>
                                                <span class="lesson-teacher"><?= htmlspecialchars($lesson['teacher_name']) ?></span>
                                            </div>
                                            <div class="lesson-actions">
                                                <?= csrf_post_button('delete', (int)$lesson['id'], '🗑️ Удалить', 'btn btn-danger', 'Удалить урок из расписания?') ?>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </main>
</div>

<script>
    // Автоматическая установка текущей даты в форме добавления урока
    document.addEventListener('DOMContentLoaded', function() {
        const lessonDateInput = document.querySelector('input[name="lesson_date"]');
        if (lessonDateInput && !lessonDateInput.value) {
            lessonDateInput.value = '<?= date('Y-m-d') ?>';
        }

        const monthInput = document.querySelector('input[name="month"]');
        if (monthInput && !monthInput.value) {
            monthInput.value = '<?= date('Y-m') ?>';
        }
    });
</script>
</body>
</html>