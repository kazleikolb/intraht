-- Schnelle Token-Suche und Sitzungs-Invalidierung nach Passwortänderung.
ALTER TABLE auth_tokens ADD INDEX idx_token_hash (token_hash);
ALTER TABLE users ADD COLUMN password_changed_at DATETIME DEFAULT NULL;
