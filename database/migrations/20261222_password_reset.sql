ALTER TABLE users ADD COLUMN auth_version INT UNSIGNED NOT NULL DEFAULT 0;

SET @reset_user_charset = (SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'id');
SET @reset_user_collation = (SELECT COLLATION_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'id');
SET @reset_ddl = CONCAT(
  'CREATE TABLE password_resets (',
  'user_id CHAR(36) CHARACTER SET `', @reset_user_charset, '` COLLATE `', @reset_user_collation, '` NOT NULL PRIMARY KEY, ',
  'code_hash CHAR(64) NULL, expires_at DATETIME NOT NULL, ',
  'failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0, ',
  'last_sent_at DATETIME NOT NULL, send_window_started_at DATETIME NOT NULL, ',
  'sends_in_window TINYINT UNSIGNED NOT NULL DEFAULT 1, ',
  'CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
PREPARE reset_migration FROM @reset_ddl;
EXECUTE reset_migration;
DEALLOCATE PREPARE reset_migration;
