-- December 2026: the dental laboratories (chosen on a procedure, with its cost), and the doctors'
-- share of what was collected (Încasări medici): a percent set on a procedure overrides the rules
-- (the thresholds of the month, CAS 40%) kept in the setting „plata_medici”.
CREATE TABLE IF NOT EXISTS labs (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(80) NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  sort_order INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_labs_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO labs (name, sort_order, created_at) VALUES ('Polident', 1, NOW()), ('Valinor', 2, NOW()), ('Creative Arts Cluj', 3, NOW()), ('Restore', 4, NOW()), ('Optimus Rogi', 5, NOW()), ('Dental Arena Lab', 6, NOW());
ALTER TABLE procedures
  ADD COLUMN lab_id INT UNSIGNED NULL,
  ADD COLUMN doctor_rate DECIMAL(5,2) NULL;
