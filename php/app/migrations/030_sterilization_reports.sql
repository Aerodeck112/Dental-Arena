-- November 2026: the autoclave's report of a cycle (the .txt file it gives) is attached to the
-- cycle; the QR of a label opens a public page of the pouch (/plic/{code}/{token}) with the cycle
-- and its report, for anyone who scans it (the patient too), without patient data.
ALTER TABLE sterilization_cycles
  ADD COLUMN report_text MEDIUMTEXT NULL,
  ADD COLUMN report_name VARCHAR(190) NULL,
  ADD COLUMN report_at DATETIME NULL,
  ADD COLUMN report_by INT UNSIGNED NULL;
ALTER TABLE sterilization_packs ADD COLUMN public_token CHAR(10) NULL;
UPDATE sterilization_packs SET public_token = LOWER(SUBSTRING(MD5(CONCAT(id, '-', code, '-', RAND(), '-', NOW(6))), 1, 10)) WHERE public_token IS NULL;
