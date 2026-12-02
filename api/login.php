<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['success' => false, 'message' => 'Methode nicht erlaubt'], 405);
}
require_same_origin();

const MAX_FAILURES_PER_EMAIL = 5;  // Fehlversuche je Konto
const MAX_FAILURES_PER_IP = 20;    // je IP (höher, weil sich Büros eine IP teilen)
const WINDOW_MINUTES = 15;

$in = json_input();
$email = strtolower(trim((string)($in['email'] ?? '')));
$password = (string)($in['password'] ?? '');
$remember = !empty($in['remember']);
$ip = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);

if ($email === '' || $password === '') {
    json_response(['success' => false, 'message' => 'Bitte E-Mail und Passwort eingeben.'], 400);
}

$pdo = db();

$pdo->exec('DELETE FROM login_attempts WHERE created_at < (NOW() - INTERVAL 1 DAY)');

$stmt = $pdo->prepare(
    'SELECT SUM(email = ?) AS by_email, SUM(ip = ? AND email NOT LIKE \'reset:%\') AS by_ip
     FROM login_attempts WHERE created_at > (NOW() - INTERVAL ' . WINDOW_MINUTES . ' MINUTE)'
);
$stmt->execute([$email, $ip]);
$cnt = $stmt->fetch();
if ((int)$cnt['by_email'] >= MAX_FAILURES_PER_EMAIL || (int)$cnt['by_ip'] >= MAX_FAILURES_PER_IP) {
    json_response(['success' => false, 'message' => 'Zu viele Versuche. Bitte in 15 Minuten erneut versuchen.'], 429);
}

$stmt = $pdo->prepare(
    'SELECT * FROM users
     WHERE email = ? AND is_active = 1 AND deleted_at IS NULL'
);
$stmt->execute([$email]);
$user = $stmt->fetch();

// Immer verifizieren (auch ohne Treffer), damit die Antwortzeit nichts verrät.
$hash = $user['password_hash'] ?? '$2y$12$FYwY0BLI2n8OYMFDsOn/yetdNpIH/jrGHb2Xir.JrGWsVl1c34H0m';
$ok = password_verify($password, $hash) && $user && $user['password_hash'];

if (!$ok) {
    $pdo->prepare('INSERT INTO login_attempts (email, ip) VALUES (?, ?)')->execute([$email, $ip]);
    json_response(['success' => false, 'message' => 'E-Mail oder Passwort ist falsch.'], 401);
}

$pdo->prepare('DELETE FROM login_attempts WHERE email = ?')->execute([$email]);
if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
    $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
}
$lang = enum_or($in, 'language', ['de', 'en', 'uk'], $user['language'] ?? 'de');
$pdo->prepare('UPDATE users SET last_login_at = NOW(), language = ? WHERE id = ?')->execute([$lang, $user['id']]);

start_session();
session_regenerate_id(true);
$_SESSION['user_id'] = (int)$user['id'];
$_SESSION['pwd_at'] = (string)($user['password_changed_at'] ?? '');

if ($remember) {
    $days = (int)(app_config()['session_lifetime_days'] ?? 30);
    $p = session_get_cookie_params();
    setcookie(session_name(), session_id(), [
        'expires' => time() + $days * 86400,
        'path' => $p['path'],
        'secure' => $p['secure'],
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

log_activity((int)$user['id'], 'user', (int)$user['id'], 'login');
json_response(['success' => true, 'redirect' => 'dashboard.html']);
