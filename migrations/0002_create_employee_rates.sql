-- Insert-only rate-history table. Every rate assignment is a new row, never
-- an update — this is the direct consequence of the forward-only rate
-- decision (see context/foundation/prd.md § Open Questions).

CREATE TABLE employee_rates (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  hourly_rate DECIMAL(8,2) NOT NULL,
  effective_from DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id),
  INDEX idx_user_effective (user_id, effective_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
