# IntraHT

Interner Executive Hub (Aufgaben, Freigaben, Weeklies) für PHP 8 + MySQL/MariaDB, ohne Build-Schritt auf dem Server.

## Einrichten (IONOS)
1. Dateien hochladen (der Ordner `tools/` wird nicht benötigt).
2. `config/config.example.php` nach `config/config.local.php` kopieren und ausfüllen (Datenbank, `mail_from`, `base_url`).
3. Datenbank: **neu** → `database/schema.sql` importieren (UTF-8). **Bestehend** → fehlende Dateien aus `database/migrations/` der Reihe nach importieren (001, 002, 003).
4. Ersten Nutzer anlegen: `php bin/create_user.php email executive Vorname Nachname`.
5. Prüfen, ob die Datenbank aktuell ist: `php bin/check.php`, oder angemeldet als GF `api/health.php` aufrufen.

Meldet die App „Datenbank nicht aktuell“, fehlt eine Migration; `health.php` nennt, welche.

## Weiterentwickeln
CSS/JS ändern → `cd tools && npm install && npm run build` und die geänderten Dateien **inkl. HTML** committen (siehe `tools/README.md`).

## Automatisches Deployment (GitHub → IONOS per SFTP)
Bei jedem Push auf `main` prüft GitHub den Code (PHP-Syntax, gebautes CSS aktuell) und lädt ihn per SFTP hoch
(`.github/workflows/deploy.yml`). Ohne die folgenden Einstellungen wird das Hochladen **übersprungen** (kein Fehler).

**Einmalig einrichten** (GitHub → Repo → Settings → Secrets and variables → Actions):

| Art | Name | Wert |
|---|---|---|
| Secret | `SFTP_HOST` | SFTP-Server aus dem IONOS-Kundenbereich (Hosting → SFTP/SSH-Zugang) |
| Secret | `SFTP_USER` | SFTP-Benutzername |
| Secret | `SFTP_PASSWORD` | SFTP-Passwort |
| Secret (optional, sicherer) | `SFTP_KNOWN_HOSTS` | Ausgabe von `ssh-keyscan -t ed25519 <host>` |
| Variable | `SFTP_REMOTE_DIR` | Zielordner auf dem Webspace, in dem `index.html` liegen soll (z. B. `/` oder `/intranet`) |
| Variable (optional) | `SFTP_PORT` | Standard `22` |
| Variable (optional) | `SITE_URL` | z. B. `https://intranet.example.de` für den Schnelltest nach dem Upload |

**Ersten Lauf als Probelauf:** Actions → „Deploy auf IONOS“ → *Run workflow* mit Haken bei „Probelauf“. Das listet nur auf,
was hochgeladen würde. Den richtigen `SFTP_REMOTE_DIR` findest du, indem du dich mit denselben Zugangsdaten per
FileZilla/Dateimanager verbindest und schaust, wo die Seite liegt.

**Sicherheit:** `config/config.local.php` wird nie hochgeladen und auf dem Server nie angefasst; es wird nichts gelöscht
(altes bleibt liegen). `tools/`, `.github/`, `.git*` und `README.md` werden nicht hochgeladen. Datenbank-Migrationen
werden **nicht** automatisch ausgeführt, sie müssen weiter von Hand eingespielt werden (`php bin/check.php` / `api/health.php`).
