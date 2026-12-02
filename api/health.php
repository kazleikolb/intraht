<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/schema_check.php';

// Nur für Geschäftsführung/Admins: zeigt, welche Datenbank-Migrationen noch fehlen.
$u = require_login();
if (!is_management($u)) {
    json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
}
$problems = schema_problems(db());
json_response(['success' => true, 'ok' => !$problems, 'missing' => $problems]);
