ALTER TABLE place_categories
  ADD COLUMN parent_code VARCHAR(64)
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL AFTER name,
  ADD CONSTRAINT fk_place_category_parent
    FOREIGN KEY (parent_code) REFERENCES place_categories(code);
