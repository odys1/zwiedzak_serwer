-- Group membership and group-scoped place data. Existing personal data remains
-- private until its owner creates a group; no user data is deleted here.
SET @group_user_charset = (SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'id');
SET @group_user_collation = (SELECT COLLATION_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'id');
SET @group_place_charset = (SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'places' AND COLUMN_NAME = 'id');
SET @group_place_collation = (SELECT COLLATION_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'places' AND COLUMN_NAME = 'id');
SET @group_image_charset = (SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'place_images' AND COLUMN_NAME = 'id');
SET @group_image_collation = (SELECT COLLATION_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'place_images' AND COLUMN_NAME = 'id');

SET @group_ddl = CONCAT(
  'CREATE TABLE IF NOT EXISTS travel_groups (',
  'id CHAR(36) CHARACTER SET `', @group_user_charset, '` COLLATE `', @group_user_collation, '` NOT NULL PRIMARY KEY, ',
  'owner_id CHAR(36) CHARACTER SET `', @group_user_charset, '` COLLATE `', @group_user_collation, '` NOT NULL, ',
  'name VARCHAR(150) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, ',
  'CONSTRAINT fk_travel_groups_owner FOREIGN KEY (owner_id) REFERENCES users(id)',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
PREPARE group_migration FROM @group_ddl;
EXECUTE group_migration;
DEALLOCATE PREPARE group_migration;

SET @group_ddl = CONCAT(
  'CREATE TABLE IF NOT EXISTS group_members (',
  'group_id CHAR(36) CHARACTER SET `', @group_user_charset, '` COLLATE `', @group_user_collation, '` NOT NULL, ',
  'user_id CHAR(36) CHARACTER SET `', @group_user_charset, '` COLLATE `', @group_user_collation, '` NOT NULL, ',
  'joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (group_id, user_id), ',
  'INDEX idx_group_members_user (user_id), ',
  'CONSTRAINT fk_group_members_group FOREIGN KEY (group_id) REFERENCES travel_groups(id) ON DELETE CASCADE, ',
  'CONSTRAINT fk_group_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
PREPARE group_migration FROM @group_ddl;
EXECUTE group_migration;
DEALLOCATE PREPARE group_migration;

SET @group_ddl = CONCAT(
  'CREATE TABLE IF NOT EXISTS group_legacy_places (',
  'user_id CHAR(36) CHARACTER SET `', @group_user_charset, '` COLLATE `', @group_user_collation, '` NOT NULL, ',
  'place_id CHAR(36) CHARACTER SET `', @group_place_charset, '` COLLATE `', @group_place_collation, '` NOT NULL, ',
  'PRIMARY KEY (user_id, place_id), ',
  'CONSTRAINT fk_group_legacy_place FOREIGN KEY (user_id, place_id) REFERENCES user_places(user_id, place_id) ON DELETE CASCADE',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
PREPARE group_migration FROM @group_ddl;
EXECUTE group_migration;
DEALLOCATE PREPARE group_migration;

SET @group_ddl = CONCAT(
  'CREATE TABLE IF NOT EXISTS group_legacy_images (',
  'image_id CHAR(36) CHARACTER SET `', @group_image_charset, '` COLLATE `', @group_image_collation, '` NOT NULL PRIMARY KEY, ',
  'user_id CHAR(36) CHARACTER SET `', @group_user_charset, '` COLLATE `', @group_user_collation, '` NOT NULL, ',
  'INDEX idx_group_legacy_images_user (user_id), ',
  'CONSTRAINT fk_group_legacy_image FOREIGN KEY (image_id) REFERENCES place_images(id) ON DELETE CASCADE, ',
  'CONSTRAINT fk_group_legacy_image_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
PREPARE group_migration FROM @group_ddl;
EXECUTE group_migration;
DEALLOCATE PREPARE group_migration;

CREATE TABLE IF NOT EXISTS group_legacy_snapshot (
  id TINYINT NOT NULL PRIMARY KEY
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @group_ddl = CONCAT(
  'CREATE TABLE IF NOT EXISTS group_legacy_migrations (',
  'user_id CHAR(36) CHARACTER SET `', @group_user_charset, '` COLLATE `', @group_user_collation, '` NOT NULL PRIMARY KEY, ',
  'group_id CHAR(36) CHARACTER SET `', @group_user_charset, '` COLLATE `', @group_user_collation, '` NOT NULL, ',
  'CONSTRAINT fk_group_legacy_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE, ',
  'CONSTRAINT fk_group_legacy_group FOREIGN KEY (group_id) REFERENCES travel_groups(id)',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
PREPARE group_migration FROM @group_ddl;
EXECUTE group_migration;
DEALLOCATE PREPARE group_migration;

START TRANSACTION;
INSERT INTO group_legacy_places (user_id, place_id)
SELECT user_id, place_id FROM user_places
WHERE NOT EXISTS (SELECT 1 FROM group_legacy_snapshot WHERE id = 1);
INSERT INTO group_legacy_images (image_id, user_id)
SELECT id, added_by FROM place_images
WHERE NOT EXISTS (SELECT 1 FROM group_legacy_snapshot WHERE id = 1);
INSERT INTO group_legacy_snapshot (id)
SELECT 1 WHERE NOT EXISTS (SELECT 1 FROM group_legacy_snapshot WHERE id = 1);
COMMIT;

SET @group_ddl = CONCAT(
  'CREATE TABLE IF NOT EXISTS group_invitations (',
  'token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY, ',
  'group_id CHAR(36) CHARACTER SET `', @group_user_charset, '` COLLATE `', @group_user_collation, '` NOT NULL, ',
  'expires_at DATETIME NOT NULL, used_at DATETIME NULL, ',
  'CONSTRAINT fk_group_invitations_group FOREIGN KEY (group_id) REFERENCES travel_groups(id) ON DELETE CASCADE',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
PREPARE group_migration FROM @group_ddl;
EXECUTE group_migration;
DEALLOCATE PREPARE group_migration;

SET @group_ddl = CONCAT(
  'CREATE TABLE IF NOT EXISTS group_places (',
  'group_id CHAR(36) CHARACTER SET `', @group_user_charset, '` COLLATE `', @group_user_collation, '` NOT NULL, ',
  'place_id CHAR(36) CHARACTER SET `', @group_place_charset, '` COLLATE `', @group_place_collation, '` NOT NULL, ',
  'description TEXT NULL, has_description BOOLEAN NOT NULL DEFAULT FALSE, ',
  'PRIMARY KEY (group_id, place_id), ',
  'CONSTRAINT fk_group_places_group FOREIGN KEY (group_id) REFERENCES travel_groups(id) ON DELETE CASCADE, ',
  'CONSTRAINT fk_group_places_place FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE CASCADE',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
PREPARE group_migration FROM @group_ddl;
EXECUTE group_migration;
DEALLOCATE PREPARE group_migration;

SET @group_ddl = CONCAT(
  'CREATE TABLE IF NOT EXISTS group_images (',
  'group_id CHAR(36) CHARACTER SET `', @group_user_charset, '` COLLATE `', @group_user_collation, '` NOT NULL, ',
  'image_id CHAR(36) CHARACTER SET `', @group_image_charset, '` COLLATE `', @group_image_collation, '` NOT NULL, ',
  'PRIMARY KEY (group_id, image_id), UNIQUE KEY uq_group_image (image_id), ',
  'CONSTRAINT fk_group_images_group FOREIGN KEY (group_id) REFERENCES travel_groups(id) ON DELETE CASCADE, ',
  'CONSTRAINT fk_group_images_image FOREIGN KEY (image_id) REFERENCES place_images(id) ON DELETE CASCADE',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
PREPARE group_migration FROM @group_ddl;
EXECUTE group_migration;
DEALLOCATE PREPARE group_migration;
