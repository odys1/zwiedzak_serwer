SET @visit_user_charset = (SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_places' AND COLUMN_NAME = 'user_id');
SET @visit_user_collation = (SELECT COLLATION_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_places' AND COLUMN_NAME = 'user_id');
SET @visit_place_charset = (SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_places' AND COLUMN_NAME = 'place_id');
SET @visit_place_collation = (SELECT COLLATION_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_places' AND COLUMN_NAME = 'place_id');

SET @visit_ddl = CONCAT(
  'CREATE TABLE IF NOT EXISTS place_visits (',
  'id CHAR(36) NOT NULL PRIMARY KEY, ',
  'user_id CHAR(36) CHARACTER SET `', @visit_user_charset, '` COLLATE `', @visit_user_collation, '` NOT NULL, ',
  'place_id CHAR(36) CHARACTER SET `', @visit_place_charset, '` COLLATE `', @visit_place_collation, '` NOT NULL, ',
  'visited_at DATETIME(6) NOT NULL, ',
  'CONSTRAINT fk_visits_user_place FOREIGN KEY (user_id, place_id) ',
  'REFERENCES user_places(user_id, place_id) ON DELETE CASCADE, ',
  'INDEX idx_visits_history (user_id, place_id, visited_at, id)',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);
PREPARE visit_migration FROM @visit_ddl;
EXECUTE visit_migration;
DEALLOCATE PREPARE visit_migration;
