ALTER TABLE user_places
  MODIFY status ENUM('planned', 'visited', 'avoid') NOT NULL DEFAULT 'planned';
