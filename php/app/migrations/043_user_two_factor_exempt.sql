-- December 2026: an account for which VITIM switches the second factor off (Utilizatori → cont →
-- „Fără dubla autentificare”): the rule in Setări → Securitate does not ask it, and the login asks
-- no code from the phone.
ALTER TABLE users ADD COLUMN two_factor_exempt TINYINT(1) NOT NULL DEFAULT 0;
