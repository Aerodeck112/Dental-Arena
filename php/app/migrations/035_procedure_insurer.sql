-- December 2026: a procedure paid in part by CAS or Medoc. „price” stays what the patient pays
-- (the extra on top); insurer_amount is what CAS / Medoc pays for it. The doctor's share is on
-- both together.
ALTER TABLE procedures ADD COLUMN insurer VARCHAR(8) NULL;
ALTER TABLE procedures ADD COLUMN insurer_amount INT NOT NULL DEFAULT 0;
