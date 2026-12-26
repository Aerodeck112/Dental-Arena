-- December 2026: the laboratory of a work in a treatment plan (its cost and which laboratory), for
-- the staff only (not on the plan printed for the patient); it goes into the file with the work and
-- is taken off the price in Încasări medici.
ALTER TABLE treatment_plan_items ADD COLUMN lab_cost INT NOT NULL DEFAULT 0;
ALTER TABLE treatment_plan_items ADD COLUMN lab_id INT UNSIGNED NULL;
