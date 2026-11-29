<?php
require_once __DIR__ . '/report_files.php';

function homeworkAttachmentDirectory(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'homework';
}

function homeworkSubmissionDirectory(): string
{
    return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'school_diary_uploads' . DIRECTORY_SEPARATOR . 'homework_answers';
}

function isHomeworkAttachmentFilename(string $filename): bool
{
    return preg_match('/\A[a-f0-9]{32}\.(?:pdf|doc|docx|xls|xlsx|csv|txt|jpe?g|png|gif)\z/i', $filename) === 1;
}

function isHomeworkSubmissionFilename(string $filename): bool
{
    return isHomeworkAttachmentFilename($filename);
}

function removeHomeworkFiles(array $attachments, string $directory, callable $filenameValidator): bool
{
    $success = true;

    foreach ($attachments as $attachment) {
        $filename = is_array($attachment) ? ($attachment['filename'] ?? null) : null;
        if (!is_string($filename) || !$filenameValidator($filename)) {
            error_log('Некорректные метаданные файла домашнего задания при удалении.');
            $success = false;
            continue;
        }

        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        if (is_file($path) && !unlink($path)) {
            error_log('Не удалось удалить файл домашнего задания: ' . $path);
            $success = false;
        }
    }

    return $success;
}

function removeHomeworkAttachments(array $attachments): bool
{
    return removeHomeworkFiles($attachments, homeworkAttachmentDirectory(), 'isHomeworkAttachmentFilename');
}

function removeHomeworkSubmissionFiles(array $attachments): bool
{
    return removeHomeworkFiles($attachments, homeworkSubmissionDirectory(), 'isHomeworkSubmissionFilename');
}

function saveHomeworkFiles(?array $upload, string $directory, callable $filenameValidator): array
{
    if ($upload === null) {
        return [];
    }

    $names = $upload['name'] ?? null;
    if (is_array($names)) {
        if (count($names) > 5) {
            throw new RuntimeException('Можно прикрепить не более 5 файлов.');
        }

        $entries = [];
        foreach ($names as $index => $name) {
            $entry = [];
            foreach (['name', 'tmp_name', 'error', 'size', 'type'] as $field) {
                if (!isset($upload[$field]) || !is_array($upload[$field]) || !array_key_exists($index, $upload[$field])) {
                    throw new RuntimeException('Не удалось прочитать данные загруженного файла.');
                }
                $entry[$field] = $upload[$field][$index];
            }
            $entries[] = $entry;
        }
    } elseif (is_string($names)) {
        $entries = [$upload];
    } else {
        throw new RuntimeException('Некорректные данные загруженных файлов.');
    }

    $storedAttachments = [];
    $totalSize = 0;
    $errorMessages = [
        UPLOAD_ERR_INI_SIZE => 'Файл превышает максимальный размер, разрешенный сервером.',
        UPLOAD_ERR_FORM_SIZE => 'Файл превышает максимальный размер, указанный в форме.',
        UPLOAD_ERR_PARTIAL => 'Файл был загружен только частично.',
        UPLOAD_ERR_NO_TMP_DIR => 'На сервере отсутствует временная папка для загрузки.',
        UPLOAD_ERR_CANT_WRITE => 'Не удалось записать файл на диск.',
        UPLOAD_ERR_EXTENSION => 'Расширение PHP остановило загрузку файла.'
    ];

    try {
        $allowedTypes = reportFileMimeTypes();
        if (!class_exists('finfo')) {
            throw new RuntimeException('На сервере недоступна проверка типа файлов.');
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);

        foreach ($entries as $file) {
            $error = $file['error'] ?? null;
            $clientName = $file['name'] ?? null;
            if (!is_int($error) || !is_string($clientName)) {
                throw new RuntimeException('Некорректные данные загруженного файла.');
            }
            if ($error === UPLOAD_ERR_NO_FILE && $clientName === '') {
                continue;
            }
            if ($error !== UPLOAD_ERR_OK) {
                throw new RuntimeException($errorMessages[$error] ?? 'Неизвестная ошибка загрузки файла.');
            }

            $originalName = basename(str_replace('\\', '/', $clientName));
            $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
            if ($originalName === '' || strlen($originalName) > 255 || strpos($originalName, "\0") !== false
                || !isset($allowedTypes[$extension])) {
                throw new RuntimeException('Недопустимый формат или имя файла. Разрешены PDF, DOC, DOCX, XLS, XLSX, CSV, TXT, JPG, PNG и GIF.');
            }

            $temporaryPath = $file['tmp_name'] ?? null;
            if (!is_string($temporaryPath) || !is_uploaded_file($temporaryPath)) {
                throw new RuntimeException('Не удалось проверить загруженный файл.');
            }

            $fileSize = filesize($temporaryPath);
            if ($fileSize === false || $fileSize < 1 || $fileSize > 10 * 1024 * 1024) {
                throw new RuntimeException('Размер файла должен быть не более 10 МБ.');
            }
            $totalSize += $fileSize;
            if ($totalSize > 20 * 1024 * 1024) {
                throw new RuntimeException('Общий размер вложений не должен превышать 20 МБ.');
            }

            $mimeType = $finfo->file($temporaryPath);
            if (!is_string($mimeType) || !in_array($mimeType, $allowedTypes[$extension], true)) {
                throw new RuntimeException('Содержимое файла не соответствует его расширению.');
            }

            if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new RuntimeException('Не удалось создать папку для вложений.');
            }
            if (DIRECTORY_SEPARATOR !== '\\' && !chmod($directory, 0755)) {
                throw new RuntimeException('Не удалось настроить права доступа к папке вложений.');
            }
            if (!is_writable($directory)) {
                throw new RuntimeException('Папка вложений недоступна для записи.');
            }

            try {
                $randomName = bin2hex(random_bytes(16));
            } catch (Throwable $e) {
                throw new RuntimeException('Не удалось создать безопасное имя файла.', 0, $e);
            }
            $filename = $randomName . '.' . $extension;
            if (!$filenameValidator($filename)) {
                throw new RuntimeException('Не удалось подготовить имя загруженного файла.');
            }
            $destination = $directory . DIRECTORY_SEPARATOR . $filename;
            if (!move_uploaded_file($temporaryPath, $destination)) {
                throw new RuntimeException('Не удалось сохранить файл на сервере.');
            }

            $storedAttachments[] = [
                'filename' => $filename,
                'original_name' => $originalName
            ];
        }
    } catch (Throwable $e) {
        removeHomeworkFiles($storedAttachments, $directory, $filenameValidator);
        throw $e;
    }

    return $storedAttachments;
}

function saveHomeworkAttachments(?array $upload): array
{
    return saveHomeworkFiles($upload, homeworkAttachmentDirectory(), 'isHomeworkAttachmentFilename');
}

function saveHomeworkSubmissionFiles(?array $upload): array
{
    return saveHomeworkFiles($upload, homeworkSubmissionDirectory(), 'isHomeworkSubmissionFilename');
}
