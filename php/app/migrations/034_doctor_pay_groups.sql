-- December 2026: three kinds of work for the doctors' share (Stomatologie, CAS, Specialist), each
-- with its percent per doctor (setting „plata_medici”); a work's kind comes from its service, or
-- is set on the work itself.
ALTER TABLE procedures ADD COLUMN pay_group VARCHAR(16) NULL;
