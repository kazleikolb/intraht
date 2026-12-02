<?php
declare(strict_types=1);

// Nur per Kommandozeile (SSH bzw. lokal):
//   php bin/create_user.php email@firma.de executive "Vorname" "Nachname"
// Rollen: superadmin, executive, admin, employee, external. Das Passwort wird interaktiv abgefragt.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/app.php';

[$script, $email, $role, $first, $last] = $argv + [null, null, null, '', ''];
if (!$email || !$role) {
    fwrite(STDERR, "Aufruf: php bin/create_user.php email rolle [vorname] [nachname]\n");
    exit(1);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Ungültige E-Mail.\n");
    exit(1);
}

$pdo = db();
$r = $pdo->prepare('SELECT id FROM roles WHERE name = ?');
$r->execute([$role]);
$roleId = $r->fetchColumn();
if (!$roleId) {
    fwrite(STDERR, "Unbekannte Rolle.\n");
    exit(1);
}

fwrite(STDOUT, 'Passwort (min. 12 Zeichen): ');
if (stripos(PHP_OS, 'WIN') !== 0) {
    system('stty -echo');
}
$pw = trim((string)fgets(STDIN));
if (stripos(PHP_OS, 'WIN') !== 0) {
    system('stty echo');
}
fwrite(STDOUT, "\n");
if (mb_strlen($pw) < 12) {
    fwrite(STDERR, "Passwort zu kurz.\n");
    exit(1);
}

$pdo->prepare(
    'INSERT INTO users (role_id, email, password_hash, first_name, last_name, is_active, activated_at)
     VALUES (?, ?, ?, ?, ?, 1, NOW())'
)->execute([$roleId, strtolower($email), password_hash($pw, PASSWORD_DEFAULT), $first, $last]);
fwrite(STDOUT, "Nutzer angelegt.\n");
