-- Add student answer files and the teacher review workflow.
SET @migration_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'homework_completion' AND COLUMN_NAME = 'answer_files') = 0,
  'ALTER TABLE `homework_completion` ADD COLUMN `answer_files` JSON DEFAULT NULL AFTER `student_comment`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_ddl;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'homework_completion' AND COLUMN_NAME = 'review_status') = 0,
  'ALTER TABLE `homework_completion` ADD COLUMN `review_status` ENUM(''pending'',''reviewed'',''returned'') NOT NULL DEFAULT ''pending'' AFTER `answer_files`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_ddl;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'homework_completion' AND COLUMN_NAME = 'review_comment') = 0,
  'ALTER TABLE `homework_completion` ADD COLUMN `review_comment` TEXT DEFAULT NULL AFTER `review_status`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_ddl;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @migration_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'homework_completion' AND COLUMN_NAME = 'reviewed_at') = 0,
  'ALTER TABLE `homework_completion` ADD COLUMN `reviewed_at` TIMESTAMP NULL DEFAULT NULL AFTER `review_comment`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_ddl;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;
