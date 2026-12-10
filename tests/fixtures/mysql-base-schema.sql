-- Minimal, disposable MySQL 8 fixture for migration 007 validation.
--
-- This is not a production schema clone. It provides only the `contacts`
-- columns that migration 007 reads or alters, using the production column
-- types confirmed from the 2026-10-30 recovery backup:
--   id int, name varchar(200), email varchar(200), subject varchar(300),
--   message text, is_read tinyint(1), created_at timestamp.
--
-- The integration runner drops and recreates this table in a disposable
-- database, so it must never be pointed at production.

CREATE TABLE IF NOT EXISTS `contacts` (
  `id` INT NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` VARCHAR(200) COLLATE utf8mb4_unicode_ci NOT NULL,
  `subject` VARCHAR(300) COLLATE utf8mb4_unicode_ci NOT NULL,
  `message` TEXT COLLATE utf8mb4_unicode_ci NOT NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
