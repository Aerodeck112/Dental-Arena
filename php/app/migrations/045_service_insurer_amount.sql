-- December 2026: a service of the CAS / Medoc lists has two prices in Servicii și prețuri: what the
-- patient pays (price_min) and what CAS / Medoc settles (insurer_amount). Empty (NULL) keeps the
-- earlier reading: the list price is what they settle, the patient pays nothing on top.
ALTER TABLE services ADD COLUMN insurer_amount INT NULL;
