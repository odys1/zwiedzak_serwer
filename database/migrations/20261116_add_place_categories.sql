CREATE TABLE IF NOT EXISTS place_categories (
  code VARCHAR(64) NOT NULL PRIMARY KEY,
  name VARCHAR(150) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO place_categories (code, name) VALUES
  ('zamek', 'Zamek'),
  ('dwor', 'Dwór'),
  ('grod', 'Gród'),
  ('forteca', 'Forteca'),
  ('stanowisko_archeologiczne', 'Stanowisko archeologiczne'),
  ('zabytkowe_miejsce', 'Miejsce zabytkowe'),
  ('inne', 'Inne')
ON DUPLICATE KEY UPDATE code = place_categories.code;

INSERT INTO place_categories (code, name)
SELECT DISTINCT category, category FROM places WHERE TRIM(category) <> ''
ON DUPLICATE KEY UPDATE code = place_categories.code;
