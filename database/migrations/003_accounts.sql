-- Sitzungs-Invalidierung nach Passwortänderung und schnelle Token-Suche.
-- Wichtigstes zuerst: bricht ein späterer Befehl ab (z. B. Index existiert schon), ist die Spalte trotzdem da.
ALTER TABLE users ADD COLUMN password_changed_at DATETIME DEFAULT NULL;
ALTER TABLE auth_tokens ADD INDEX idx_token_hash (token_hash);
