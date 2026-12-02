-- December 2026: a work of a treatment plan settled in part by CAS or Medoc: who and how much (the
-- price stays what the patient pays on top). It goes into the file with the work, and the sum is
-- added to Raport încasări on the day the work is done.
ALTER TABLE treatment_plan_items ADD COLUMN insurer VARCHAR(8) NULL;
ALTER TABLE treatment_plan_items ADD COLUMN insurer_amount INT NOT NULL DEFAULT 0;
