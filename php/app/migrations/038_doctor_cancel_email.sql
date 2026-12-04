-- December 2026: a doctor is told by e-mail (the address in Echipa → medic) when one of their
-- appointments is cancelled, by the clinic or by the patient; on by default, switched off per doctor.
ALTER TABLE doctors ADD COLUMN notify_cancel TINYINT(1) NOT NULL DEFAULT 1;
