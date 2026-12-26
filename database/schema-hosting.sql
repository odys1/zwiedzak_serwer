CREATE TABLE users (
  id CHAR(36) NOT NULL PRIMARY KEY,
  email VARCHAR(254) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  auth_version INT UNSIGNED NOT NULL DEFAULT 0,
  role ENUM('user', 'admin') NOT NULL DEFAULT 'user',
  admin_slot TINYINT GENERATED ALWAYS AS (CASE WHEN role = 'admin' THEN 1 ELSE NULL END) STORED,
  UNIQUE KEY uq_single_admin (admin_slot),
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE password_resets (
  user_id CHAR(36) NOT NULL PRIMARY KEY,
  code_hash CHAR(64) NULL,
  expires_at DATETIME NOT NULL,
  failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_sent_at DATETIME NOT NULL,
  send_window_started_at DATETIME NOT NULL,
  sends_in_window TINYINT UNSIGNED NOT NULL DEFAULT 1,
  CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE sync_operations (
  user_id CHAR(36) NOT NULL,
  operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  response_status SMALLINT UNSIGNED NULL,
  response_json MEDIUMTEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, operation_id),
  CONSTRAINT fk_sync_operation_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE pending_registrations (
  email VARCHAR(254) NOT NULL PRIMARY KEY,
  password_hash VARCHAR(255) NOT NULL,
  code_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  last_sent_at DATETIME NOT NULL,
  send_window_started_at DATETIME NOT NULL,
  sends_in_window TINYINT UNSIGNED NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_pending_registrations_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE place_categories (
  code VARCHAR(64) NOT NULL PRIMARY KEY,
  name VARCHAR(150) NOT NULL,
  parent_code VARCHAR(64) NULL,
  CONSTRAINT fk_place_category_parent FOREIGN KEY (parent_code) REFERENCES place_categories(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO place_categories (code, name) VALUES
  ('zamek', 'Zamek'),
  ('dwor', 'Dwór'),
  ('grod', 'Gród'),
  ('forteca', 'Forteca'),
  ('stanowisko_archeologiczne', 'Stanowisko archeologiczne'),
  ('zabytkowe_miejsce', 'Miejsce zabytkowe'),
  ('inne', 'Inne');

CREATE TABLE places (
  id CHAR(36) NOT NULL PRIMARY KEY,
  owner_id CHAR(36) NOT NULL,
  name VARCHAR(150) NOT NULL,
  normalized_name VARCHAR(150) NOT NULL,
  description TEXT NULL,
  address VARCHAR(255) NULL,
  category VARCHAR(64) NOT NULL,
  latitude DECIMAL(10, 7) NOT NULL,
  longitude DECIMAL(10, 7) NOT NULL,
  has_accommodation BOOLEAN NOT NULL DEFAULT FALSE,
  has_food BOOLEAN NOT NULL DEFAULT FALSE,
  visibility ENUM('private', 'public') NOT NULL DEFAULT 'private',
  status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'approved',
  source_name VARCHAR(64) NULL,
  source_id VARCHAR(64) NULL,
  source_url VARCHAR(2048) NULL,
  source_license VARCHAR(64) NULL,
  location_precision ENUM('approximate', 'source_reported') NOT NULL DEFAULT 'approximate',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_places_owner FOREIGN KEY (owner_id) REFERENCES users(id),
  CONSTRAINT fk_places_category FOREIGN KEY (category) REFERENCES place_categories(code),
  INDEX idx_places_nearby (visibility, status, latitude, longitude),
  INDEX idx_places_owner (owner_id, created_at),
  INDEX idx_places_name (normalized_name),
  UNIQUE INDEX uq_places_source (source_name, source_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE place_images (
  id CHAR(36) NOT NULL PRIMARY KEY,
  place_id CHAR(36) NOT NULL,
  added_by CHAR(36) NOT NULL,
  image_url VARCHAR(2048) NOT NULL,
  caption VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_images_place FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE CASCADE,
  CONSTRAINT fk_images_user FOREIGN KEY (added_by) REFERENCES users(id),
  INDEX idx_images_place (place_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_places (
  user_id CHAR(36) NOT NULL,
  place_id CHAR(36) NOT NULL,
  status ENUM('planned', 'visited', 'avoid') NOT NULL DEFAULT 'planned',
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, place_id),
  CONSTRAINT fk_user_places_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_user_places_place FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE CASCADE,
  INDEX idx_user_places_status (user_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE place_personal_data (
  user_id CHAR(36) NOT NULL,
  place_id CHAR(36) NOT NULL,
  name VARCHAR(150) NOT NULL,
  description TEXT NULL,
  address VARCHAR(255) NULL,
  category VARCHAR(64) NOT NULL,
  latitude DECIMAL(10, 7) NOT NULL,
  longitude DECIMAL(10, 7) NOT NULL,
  has_accommodation BOOLEAN NOT NULL,
  has_food BOOLEAN NOT NULL,
  PRIMARY KEY (user_id, place_id),
  CONSTRAINT fk_personal_user_place FOREIGN KEY (user_id, place_id)
    REFERENCES user_places(user_id, place_id) ON DELETE CASCADE,
  CONSTRAINT fk_personal_category FOREIGN KEY (category) REFERENCES place_categories(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE place_visits (
  id CHAR(36) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NOT NULL,
  place_id CHAR(36) NOT NULL,
  visited_at DATETIME(6) NOT NULL,
  CONSTRAINT fk_visits_user_place FOREIGN KEY (user_id, place_id)
    REFERENCES user_places(user_id, place_id) ON DELETE CASCADE,
  INDEX idx_visits_history (user_id, place_id, visited_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE place_ratings (
  user_id CHAR(36) NOT NULL,
  place_id CHAR(36) NOT NULL,
  score TINYINT UNSIGNED NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, place_id),
  CONSTRAINT fk_ratings_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_ratings_place FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE CASCADE,
  INDEX idx_ratings_place (place_id),
  CHECK (score BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE travel_groups (
  id CHAR(36) NOT NULL PRIMARY KEY,
  owner_id CHAR(36) NOT NULL,
  name VARCHAR(150) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_travel_groups_name (name),
  CONSTRAINT fk_travel_groups_owner FOREIGN KEY (owner_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE group_members (
  group_id CHAR(36) NOT NULL,
  user_id CHAR(36) NOT NULL,
  joined_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (group_id, user_id),
  INDEX idx_group_members_user (user_id),
  CONSTRAINT fk_group_members_group FOREIGN KEY (group_id) REFERENCES travel_groups(id) ON DELETE CASCADE,
  CONSTRAINT fk_group_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE group_invitations (
  token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  group_id CHAR(36) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  CONSTRAINT fk_group_invitations_group FOREIGN KEY (group_id) REFERENCES travel_groups(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE group_legacy_migrations (
  user_id CHAR(36) NOT NULL PRIMARY KEY,
  group_id CHAR(36) NULL,
  CONSTRAINT fk_group_legacy_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_group_legacy_group FOREIGN KEY (group_id) REFERENCES travel_groups(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE group_legacy_places (
  user_id CHAR(36) NOT NULL,
  place_id CHAR(36) NOT NULL,
  PRIMARY KEY (user_id, place_id),
  CONSTRAINT fk_group_legacy_place FOREIGN KEY (user_id, place_id) REFERENCES user_places(user_id, place_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE group_legacy_images (
  image_id CHAR(36) NOT NULL PRIMARY KEY,
  user_id CHAR(36) NOT NULL,
  INDEX idx_group_legacy_images_user (user_id),
  CONSTRAINT fk_group_legacy_image FOREIGN KEY (image_id) REFERENCES place_images(id) ON DELETE CASCADE,
  CONSTRAINT fk_group_legacy_image_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE group_legacy_snapshot (id TINYINT NOT NULL PRIMARY KEY)
  ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO group_legacy_snapshot (id) VALUES (1);

CREATE TABLE group_places (
  group_id CHAR(36) NOT NULL,
  place_id CHAR(36) NOT NULL,
  description TEXT NULL,
  has_description BOOLEAN NOT NULL DEFAULT FALSE,
  PRIMARY KEY (group_id, place_id),
  CONSTRAINT fk_group_places_group FOREIGN KEY (group_id) REFERENCES travel_groups(id) ON DELETE CASCADE,
  CONSTRAINT fk_group_places_place FOREIGN KEY (place_id) REFERENCES places(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE group_images (
  group_id CHAR(36) NOT NULL,
  image_id CHAR(36) NOT NULL,
  PRIMARY KEY (group_id, image_id),
  UNIQUE KEY uq_group_image (image_id),
  CONSTRAINT fk_group_images_group FOREIGN KEY (group_id) REFERENCES travel_groups(id) ON DELETE CASCADE,
  CONSTRAINT fk_group_images_image FOREIGN KEY (image_id) REFERENCES place_images(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
