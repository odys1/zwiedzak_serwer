-- Resolve duplicate group names before applying this migration.
SET @group_ddl = IF(
  EXISTS (SELECT 1 FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'travel_groups' AND INDEX_NAME = 'uq_travel_groups_name'),
  'SELECT 1',
  'ALTER TABLE travel_groups ADD UNIQUE KEY uq_travel_groups_name (name)'
);
PREPARE group_migration FROM @group_ddl;
EXECUTE group_migration;
DEALLOCATE PREPARE group_migration;

SET @group_charset = (SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'group_legacy_migrations' AND COLUMN_NAME = 'group_id');
SET @group_collation = (SELECT COLLATION_NAME FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'group_legacy_migrations' AND COLUMN_NAME = 'group_id');
SET @group_ddl = IF(
  EXISTS (SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'group_legacy_migrations'
      AND CONSTRAINT_NAME = 'fk_group_legacy_group'),
  'ALTER TABLE group_legacy_migrations DROP FOREIGN KEY fk_group_legacy_group',
  'SELECT 1'
);
PREPARE group_migration FROM @group_ddl;
EXECUTE group_migration;
DEALLOCATE PREPARE group_migration;
SET @group_ddl = CONCAT(
  'ALTER TABLE group_legacy_migrations ',
  'MODIFY group_id CHAR(36) CHARACTER SET `', @group_charset, '` COLLATE `', @group_collation, '` NULL, ',
  'ADD CONSTRAINT fk_group_legacy_group FOREIGN KEY (group_id) REFERENCES travel_groups(id) ON DELETE SET NULL');
PREPARE group_migration FROM @group_ddl;
EXECUTE group_migration;
DEALLOCATE PREPARE group_migration;
