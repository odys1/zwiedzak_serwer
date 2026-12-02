-- Run once with API and imports stopped, after the earlier category and group migrations.
-- Resolve multiple existing administrators before running this migration.
ALTER TABLE place_categories MODIFY code VARCHAR(64)
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL;
ALTER TABLE places MODIFY category VARCHAR(64)
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL;
ALTER TABLE place_personal_data MODIFY category VARCHAR(64)
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL;

INSERT INTO place_categories (code, name)
SELECT category, category FROM places
ON DUPLICATE KEY UPDATE code = place_categories.code;

INSERT INTO place_categories (code, name)
SELECT category, category FROM place_personal_data
ON DUPLICATE KEY UPDATE code = place_categories.code;

ALTER TABLE users
  ADD COLUMN admin_slot TINYINT GENERATED ALWAYS AS
    (CASE WHEN role = 'admin' THEN 1 ELSE NULL END) STORED,
  ADD UNIQUE KEY uq_single_admin (admin_slot);

ALTER TABLE places
  ADD CONSTRAINT fk_places_category FOREIGN KEY (category) REFERENCES place_categories(code);

ALTER TABLE place_personal_data
  ADD CONSTRAINT fk_personal_category FOREIGN KEY (category) REFERENCES place_categories(code);
