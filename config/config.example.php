<?php
// Kopie als config/config.local.php speichern und Werte aus dem IONOS-Kundenbereich eintragen.
// config.local.php steht in .gitignore und wird NIE eingecheckt.
return [
    'db_host' => 'localhost',          // bei IONOS steht hier meist ein Host wie dbXXXX.db.1and1.com
    'db_name' => 'intrath',
    'db_user' => 'DB_USER',
    'db_pass' => 'DB_PASSWORT',
    'session_lifetime_days' => 30,     // Dauer bei "Angemeldet bleiben"
    'base_url' => '',                  // z. B. https://intranet.example.de (leer = automatisch erkennen)
    'mail_from' => 'noreply@example.de', // Absender, Domain muss zu IONOS-Postfach/Domain passen
    'mail_from_name' => 'IntraHT',
    'mail_debug' => false,             // true: Mails nur ins Fehlerlog schreiben (Entwicklung)
    'setup_token' => '',               // nur für die Ersteinrichtung: mind. 16 zufällige Zeichen, danach wieder entfernen
];
