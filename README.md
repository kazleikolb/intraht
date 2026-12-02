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
