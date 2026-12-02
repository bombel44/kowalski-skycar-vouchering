-- One row per Start/Stop session. `ended_at` is NULL while the session is
-- active; at most one row per user should have `ended_at IS NULL` at a time
-- (enforced at the application layer, not here — see src/sessions.php).

CREATE TABLE work_sessions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  started_at DATETIME NOT NULL,
  ended_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  INDEX idx_user_started (user_id, started_at),
  INDEX idx_user_ended (user_id, ended_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
