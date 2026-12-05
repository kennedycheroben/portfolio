-- Rollback for 007_contact_threads.sql.
--
-- Drops the conversation tables and the additive contacts columns. This is
-- destructive for conversation history only; original `contacts` rows and the
-- canonical `message` column are never touched.

DROP TABLE IF EXISTS `contact_messages`;
DROP TABLE IF EXISTS `mail_sync_state`;
DROP TABLE IF EXISTS `mail_sync_failures`;

SET @statement = IF(
  EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND INDEX_NAME = 'uq_contacts_thread_token'),
  'ALTER TABLE `contacts` DROP INDEX `uq_contacts_thread_token`',
  'SELECT 1'
);
PREPARE migration_statement FROM @statement;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @statement = IF(
  EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND INDEX_NAME = 'idx_contacts_root_message_id'),
  'ALTER TABLE `contacts` DROP INDEX `idx_contacts_root_message_id`',
  'SELECT 1'
);
PREPARE migration_statement FROM @statement;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @statement = IF(
  EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND INDEX_NAME = 'idx_contacts_email'),
  'ALTER TABLE `contacts` DROP INDEX `idx_contacts_email`',
  'SELECT 1'
);
PREPARE migration_statement FROM @statement;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @statement = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'thread_token'),
  'ALTER TABLE `contacts` DROP COLUMN `thread_token`',
  'SELECT 1'
);
PREPARE migration_statement FROM @statement;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @statement = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'root_message_id'),
  'ALTER TABLE `contacts` DROP COLUMN `root_message_id`',
  'SELECT 1'
);
PREPARE migration_statement FROM @statement;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;
