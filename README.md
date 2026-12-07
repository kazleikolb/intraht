# IntraHT

Interner Executive Hub (Aufgaben, Freigaben, Weeklies) für PHP 8 + MySQL/MariaDB, ohne Build-Schritt auf dem Server.

## Einrichten (IONOS)
Voraussetzung: **PHP 8.1 oder neuer** (IONOS-Kundenbereich → Hosting → PHP-Version) und eine **leere Datenbank**.
1. Datenbank im IONOS-Kundenbereich anlegen. Zugangsdaten notieren.
2. `database/schema.sql` in diese Datenbank importieren (phpMyAdmin → Datenbank wählen → Importieren). Die Datei legt keine Datenbank an und setzt den Zeichensatz selbst.
3. `config/config.example.php` nach `config/config.local.php` kopieren und ausfüllen: Datenbank, `base_url`, `mail_from` und für die Ersteinrichtung ein zufälliges `setup_token` (mind. 16 Zeichen).
4. Dateien per SFTP/FileZilla hochladen, dann **einmal** `einrichten.php` im Browser öffnen und den ersten Benutzer anlegen (Token aus Schritt 3). Danach `einrichten.php` löschen und das `setup_token` aus der Konfiguration entfernen. `einrichten.php` wird von der automatischen Übertragung bewusst nicht hochgeladen.
5. Prüfen, ob die Datenbank aktuell ist: `php bin/check.php`, oder angemeldet als GF `api/health.php` aufrufen.
Weitere Benutzer lädt die GF unter „Team“ ein. Mit SSH geht der erste Benutzer auch per `php bin/create_user.php email executive Vorname Nachname`.

Meldet die App „Datenbank nicht aktuell“, fehlt eine Migration; `health.php` nennt, welche.

## Dokumentenablage
Seiten: `dokumente.html` (Suche, Filter, Upload), `dokument.html` (Detail, Rechte, Versionen), `ablage-verwalten.html` (Bereiche, Mitglieder, Kategorien, Starterpakete, Protokoll).

**Einrichten**
1. Migration `database/migrations/004_dokumente.sql` einspielen (bei neuer Datenbank in `schema.sql` enthalten).
2. Der Ordner `storage/` muss für PHP beschreibbar sein. Er ist per `storage/.htaccess` gesperrt, Dateien werden nur über `api/document_download.php` nach Rechteprüfung ausgeliefert. Optional in `config.local.php`: `'storage_dir' => '/pfad/ausserhalb/des/webroots'` (besser) und `'max_upload_mb' => 25`.
3. Als GF unter „Ablage verwalten → Starterpakete“ ein Paket anwenden oder Bereiche und Kategorien selbst anlegen.
4. Upload-Grenzen: `.user.ini` setzt 32 MB. Die tatsächlich wirksame Grenze zeigt der Upload-Dialog an (IONOS kann sie je Tarif begrenzen).

**Rechte** (Details im Plan): Vertraulichkeit 1 Intern · 2 Bereich · 3 Eingeschränkt · 4 Streng vertraulich, dazu Einzelfreigaben. Die Entscheidung trifft allein `config/dms.php` (`dms_level_sql`).

**Tests** (gegen eine Test-Datenbank, leeren Tabellen!): `INTRAHT_TEST=1 php tests/dms_rights_test.php`, danach mit laufendem Server `php -S 127.0.0.1:8097 -t . tests/router.php` und `INTRAHT_TEST=1 BASE=http://127.0.0.1:8097 php tests/dms_http_test.php`. In der CI laufen sie bei jedem Pull Request automatisch.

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
