-- December 2026: the usual laboratory cost of a service (Servicii și prețuri), and of a service of a
-- clinic's own list; choosing the service for a procedure or a plan fills it in (it can be changed).
ALTER TABLE services ADD COLUMN lab_cost INT NULL;
ALTER TABLE clinic_services ADD COLUMN lab_cost INT NULL;
