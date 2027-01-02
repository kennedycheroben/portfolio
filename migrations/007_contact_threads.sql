-- 007: two-way email conversations.
--
-- Additive only. Existing `contacts` rows and their canonical `message` column
-- are preserved; the new columns stay NULL until a conversation is used.
-- Run manually against a backup (phpMyAdmin). Every statement is idempotent.

-- 1. Thread routing token on the enquiry.
SET @statement = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'thread_token'),
  'SELECT 1',
  'ALTER TABLE `contacts` ADD COLUMN `thread_token` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL'
);
PREPARE migration_statement FROM @statement;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

-- 2. Message-ID of the enquiry notification (thread root).
SET @statement = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND COLUMN_NAME = 'root_message_id'),
  'SELECT 1',
  'ALTER TABLE `contacts` ADD COLUMN `root_message_id` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL'
);
PREPARE migration_statement FROM @statement;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @statement = IF(
  EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND INDEX_NAME = 'uq_contacts_thread_token'),
  'SELECT 1',
  'ALTER TABLE `contacts` ADD UNIQUE KEY `uq_contacts_thread_token` (`thread_token`)'
);
PREPARE migration_statement FROM @statement;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @statement = IF(
  EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND INDEX_NAME = 'idx_contacts_email'),
  'SELECT 1',
  'ALTER TABLE `contacts` ADD KEY `idx_contacts_email` (`email`)'
);
PREPARE migration_statement FROM @statement;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @statement = IF(
  EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contacts' AND INDEX_NAME = 'idx_contacts_root_message_id'),
  'SELECT 1',
  'ALTER TABLE `contacts` ADD KEY `idx_contacts_root_message_id` (`root_message_id`)'
);
PREPARE migration_statement FROM @statement;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

-- 3. Threaded messages. contact_id NULL means "unmatched inbound".
CREATE TABLE IF NOT EXISTS `contact_messages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `contact_id` INT NULL DEFAULT NULL,
  `direction` VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'received',
  `from_email` VARCHAR(254) NOT NULL DEFAULT '',
  `from_name` VARCHAR(200) NULL DEFAULT NULL,
  `to_emails` VARCHAR(1000) NOT NULL DEFAULT '',
  `subject` VARCHAR(500) NULL DEFAULT NULL,
  `body_text` MEDIUMTEXT NOT NULL,
  `message_id` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  `content_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  `in_reply_to` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
  `references_header` TEXT NULL,
  `sent_at` DATETIME NULL DEFAULT NULL,
  `received_at` DATETIME NULL DEFAULT NULL,
  `error_message` VARCHAR(500) NULL DEFAULT NULL,
  `mailbox` VARCHAR(64) NULL DEFAULT NULL,
  `mailbox_uid` BIGINT UNSIGNED NULL DEFAULT NULL,
  `uidvalidity` BIGINT UNSIGNED NULL DEFAULT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_by` INT NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_contact_messages_message_id` (`message_id`),
  UNIQUE KEY `uq_contact_messages_content_hash` (`content_hash`),
  UNIQUE KEY `uq_contact_messages_mailbox_uid` (`mailbox`, `uidvalidity`, `mailbox_uid`),
  KEY `idx_contact_messages_contact` (`contact_id`, `created_at`),
  KEY `idx_contact_messages_in_reply_to` (`in_reply_to`),
  KEY `idx_contact_messages_unread` (`direction`, `is_read`),
  CONSTRAINT `fk_contact_messages_contact` FOREIGN KEY (`contact_id`) REFERENCES `contacts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3b. Upgrade installs that already created contact_messages before the
-- content hash was added (still idempotent).
SET @statement = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contact_messages' AND COLUMN_NAME = 'content_hash'),
  'SELECT 1',
  'ALTER TABLE `contact_messages` ADD COLUMN `content_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL'
);
PREPARE migration_statement FROM @statement;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

SET @statement = IF(
  EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contact_messages' AND INDEX_NAME = 'uq_contact_messages_content_hash'),
  'SELECT 1',
  'ALTER TABLE `contact_messages` ADD UNIQUE KEY `uq_contact_messages_content_hash` (`content_hash`)'
);
PREPARE migration_statement FROM @statement;
EXECUTE migration_statement;
DEALLOCATE PREPARE migration_statement;

-- 4. Per-folder synchronization cursors.
CREATE TABLE IF NOT EXISTS `mail_sync_state` (
  `mailbox` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `uidvalidity` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `last_uid` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `last_run_at` DATETIME NULL DEFAULT NULL,
  `last_success_at` DATETIME NULL DEFAULT NULL,
  `last_error` VARCHAR(500) NULL DEFAULT NULL,
  `consecutive_failures` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`mailbox`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Durable quarantine for a message that cannot be parsed/imported. The
-- synchronization cursor may advance past one only after it is recorded here.
CREATE TABLE IF NOT EXISTS `mail_sync_failures` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `mailbox` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `uidvalidity` BIGINT UNSIGNED NOT NULL,
  `mailbox_uid` BIGINT UNSIGNED NOT NULL,
  `direction` VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `error_message` VARCHAR(500) NULL DEFAULT NULL,
  `attempts` INT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_attempt_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_mail_sync_failures_uid` (`mailbox`, `uidvalidity`, `mailbox_uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
