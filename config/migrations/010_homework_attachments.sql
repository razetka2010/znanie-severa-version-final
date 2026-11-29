-- Store optional homework attachments as JSON metadata.
SET @migration_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'homework' AND COLUMN_NAME = 'attached_files') = 0,
  'ALTER TABLE `homework` ADD COLUMN `attached_files` JSON DEFAULT NULL AFTER `lesson_date`',
  'SELECT 1'
);
PREPARE migration_statement FROM @migration_ddl;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;
