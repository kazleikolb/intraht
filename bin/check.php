<?php
declare(strict_types=1);

// Aufruf per SSH/Kommandozeile:  php bin/check.php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/schema_check.php';

$problems = schema_problems(db());
if (!$problems) {
    echo "Datenbank ist aktuell.\n";
    exit(0);
}
echo "Es fehlen Migrationen (Dateien in database/migrations/ einspielen):\n - " . implode("\n - ", $problems) . "\n";
exit(1);
