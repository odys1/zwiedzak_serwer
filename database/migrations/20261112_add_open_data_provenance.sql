ALTER TABLE places
  ADD COLUMN source_name VARCHAR(64) NULL AFTER status,
  ADD COLUMN source_id VARCHAR(64) NULL AFTER source_name,
  ADD COLUMN source_url VARCHAR(2048) NULL AFTER source_id,
  ADD COLUMN source_license VARCHAR(64) NULL AFTER source_url,
  ADD COLUMN location_precision ENUM('approximate', 'source_reported')
    NOT NULL DEFAULT 'approximate' AFTER source_license,
  ADD UNIQUE INDEX uq_places_source (source_name, source_id);
