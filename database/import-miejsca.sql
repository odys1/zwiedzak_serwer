-- Import from the restored `miejsca_source` database into the selected Zwiedzak database.
-- Run only after applying 20261226_place_subcategories.sql.
-- Existing places and categories are not deleted or overwritten.
-- Run php/bin/normalize-miejsca-names.php before either Wikidata import.
START TRANSACTION;

CREATE TEMPORARY TABLE tmp_miejsca_assert (ok TINYINT NOT NULL);
INSERT INTO tmp_miejsca_assert
SELECT IF(COUNT(*) = 1, 1, NULL) FROM users WHERE role = 'admin';
SET @miejsca_owner := (SELECT id FROM users WHERE role = 'admin' LIMIT 1);

CREATE TEMPORARY TABLE tmp_miejsca_category (
  source_id INT NOT NULL PRIMARY KEY,
  code VARCHAR(64) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  name VARCHAR(150) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL
);
INSERT INTO tmp_miejsca_category (source_id, code, name)
SELECT id_kategoria,
       CASE id_kategoria WHEN 1 THEN 'palac' WHEN 6 THEN 'inne'
         WHEN 9 THEN 'dwor' WHEN 13 THEN 'zamek'
         ELSE CONCAT('miejsca_kat_', id_kategoria) END,
       kat_nazwa
  FROM miejsca_source.kategoria;

-- A code collision must not silently change the meaning of an existing category.
INSERT INTO tmp_miejsca_assert
SELECT IF(COUNT(*) = 0, 1, NULL)
  FROM tmp_miejsca_category c JOIN place_categories existing ON existing.code = c.code
 WHERE existing.parent_code IS NOT NULL OR existing.name <> c.name;
INSERT INTO place_categories (code, name)
SELECT c.code, c.name FROM tmp_miejsca_category c
 WHERE NOT EXISTS (SELECT 1 FROM place_categories existing WHERE existing.code = c.code);

INSERT INTO tmp_miejsca_assert
SELECT IF(COUNT(*) = 0, 1, NULL)
  FROM miejsca_source.podkategoria s
  LEFT JOIN tmp_miejsca_category c ON c.source_id =
    CASE WHEN s.id = 17 AND s.id_kategoria = 0 THEN 296 ELSE s.id_kategoria END
 WHERE c.source_id IS NULL;
INSERT INTO tmp_miejsca_assert
SELECT IF(COUNT(*) = 0, 1, NULL)
  FROM miejsca_source.podkategoria s
  JOIN tmp_miejsca_category c ON c.source_id =
    CASE WHEN s.id = 17 AND s.id_kategoria = 0 THEN 296 ELSE s.id_kategoria END
  JOIN place_categories existing ON existing.code = CONCAT('miejsca_sub_', s.id)
 WHERE existing.parent_code IS NULL OR existing.parent_code <> c.code OR existing.name <> s.podkat_nazwa;
INSERT INTO place_categories (code, name, parent_code)
SELECT CONCAT('miejsca_sub_', s.id), s.podkat_nazwa, c.code
  FROM miejsca_source.podkategoria s JOIN tmp_miejsca_category c ON c.source_id =
    CASE WHEN s.id = 17 AND s.id_kategoria = 0 THEN 296 ELSE s.id_kategoria END
 WHERE NOT EXISTS (SELECT 1 FROM place_categories existing WHERE existing.code = CONCAT('miejsca_sub_', s.id));

INSERT INTO tmp_miejsca_assert
SELECT IF(COUNT(*) = 0, 1, NULL)
  FROM miejsca_source.miejsce m
 WHERE CHAR_LENGTH(m.miejsce_nazwa) < 2 OR CHAR_LENGTH(m.miejsce_nazwa) > 150
    OR CHAR_LENGTH(CONCAT_WS(', ', NULLIF(m.adr_ulica, ''), NULLIF(m.adr_miasto, ''),
                            NULLIF(m.adr_gmina, ''), NULLIF(m.adr_wojewodztwo, ''),
                            NULLIF(m.adr_kraj, ''))) > 255;

INSERT INTO places
  (id, owner_id, name, normalized_name, address, category, latitude, longitude,
   has_accommodation, has_food, visibility, status, source_name, source_id, location_precision)
SELECT UUID(), @miejsca_owner, m.miejsce_nazwa,
       TRIM(REGEXP_REPLACE(REPLACE(LOWER(m.miejsce_nazwa), 'ł', 'l'), '[^[:alnum:]]+', ' ')),
       NULLIF(CONCAT_WS(', ', NULLIF(m.adr_ulica, ''), NULLIF(m.adr_miasto, ''),
                        NULLIF(m.adr_gmina, ''), NULLIF(m.adr_wojewodztwo, ''),
                        NULLIF(m.adr_kraj, '')), ''),
       CASE WHEN s.id IS NOT NULL
                 AND (CASE WHEN s.id = 17 AND s.id_kategoria = 0 THEN 296 ELSE s.id_kategoria END) = m.id_kategoria
            THEN CONCAT('miejsca_sub_', s.id) ELSE COALESCE(c.code, 'inne') END,
       m.gps_latitude, m.gps_longtitude, m.hotel <> 0,
       (m.restauracja <> 0 OR m.kawiarnia <> 0), 'public', 'approved',
       'Miejsca', CAST(m.id_miejsce AS CHAR), 'source_reported'
  FROM miejsca_source.miejsce m
  LEFT JOIN tmp_miejsca_category c ON c.source_id = m.id_kategoria
  LEFT JOIN miejsca_source.podkategoria s ON s.id = m.id_podkategoria
 WHERE m.gps_latitude BETWEEN -90 AND 90 AND m.gps_longtitude BETWEEN -180 AND 180
   AND NOT (m.gps_latitude = 0 AND m.gps_longtitude = 0)
   AND NOT EXISTS (
       SELECT 1 FROM places existing
        WHERE existing.source_name = 'Miejsca'
          AND existing.source_id = CAST(m.id_miejsce AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci
   );

DROP TEMPORARY TABLE tmp_miejsca_category;
DROP TEMPORARY TABLE tmp_miejsca_assert;
COMMIT;
