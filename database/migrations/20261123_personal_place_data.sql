-- Publishes existing places, including formerly private and rejected places.
-- Back up the database and review these records before running this migration.
SET @personal_user_charset = (SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_places' AND COLUMN_NAME = 'user_id');
SET @personal_user_collation = (SELECT COLLATION_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_places' AND COLUMN_NAME = 'user_id');
SET @personal_place_charset = (SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_places' AND COLUMN_NAME = 'place_id');
SET @personal_place_collation = (SELECT COLLATION_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_places' AND COLUMN_NAME = 'place_id');

SET @personal_ddl = CONCAT(
  'CREATE TABLE IF NOT EXISTS place_personal_data (',
  'user_id CHAR(36) CHARACTER SET `', @personal_user_charset, '` COLLATE `', @personal_user_collation, '` NOT NULL, ',
  'place_id CHAR(36) CHARACTER SET `', @personal_place_charset, '` COLLATE `', @personal_place_collation, '` NOT NULL, ',
  'name VARCHAR(150) NOT NULL, description TEXT NULL, address VARCHAR(255) NULL, ',
  'category VARCHAR(64) NOT NULL, latitude DECIMAL(10,7) NOT NULL, longitude DECIMAL(10,7) NOT NULL, ',
  'has_accommodation BOOLEAN NOT NULL, has_food BOOLEAN NOT NULL, ',
  'PRIMARY KEY (user_id, place_id), ',
  'CONSTRAINT fk_personal_user_place FOREIGN KEY (user_id, place_id) ',
  'REFERENCES user_places(user_id, place_id) ON DELETE CASCADE',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
);
PREPARE personal_migration FROM @personal_ddl;
EXECUTE personal_migration;
DEALLOCATE PREPARE personal_migration;

UPDATE places SET visibility = 'public', status = 'approved'
WHERE visibility <> 'public' OR status <> 'approved';
