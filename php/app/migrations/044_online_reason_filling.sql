-- December 2026: „Obturație (plombă)” among the reasons of the online booking, on the composite
-- filling (45 minutes). A label the clinic already gave this service stays as it is.
UPDATE services SET bookable_online = 1, online_label = 'Obturație (plombă)', online_hint = 'O carie, o plombă căzută sau spartă.'
WHERE code = 'SG-OBT-COMPOZIT' AND (online_label IS NULL OR online_label = '');
