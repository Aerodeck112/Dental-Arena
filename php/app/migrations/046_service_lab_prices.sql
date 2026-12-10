-- December 2026: a work of the price list has its laboratory cost at each laboratory (Polident 250,
-- Restore 450…), written in Servicii și prețuri. At „Adaugă procedură” the laboratory is chosen
-- (it must be, for these works) and its cost is filled in from here.
CREATE TABLE IF NOT EXISTS service_lab_prices (
  service_id INT UNSIGNED NOT NULL,
  lab_id INT UNSIGNED NOT NULL,
  cost INT NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (service_id, lab_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
