-- December 2026: a treatment plan „activated” moves its works into the patient's procedures (not
-- done yet); each procedure keeps its plan line, so done / not done goes both ways.
ALTER TABLE procedures ADD COLUMN plan_item_id INT UNSIGNED NULL;
ALTER TABLE procedures ADD KEY procedures_plan_item (plan_item_id);
ALTER TABLE treatment_plans ADD COLUMN activated_at DATETIME NULL;
