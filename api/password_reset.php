<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/mail.php';

$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];

/** Gültigen Token samt Nutzer laden (Passwort-Reset oder Einladung). */
function find_token(PDO $pdo, string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return null;
    }
    $s = $pdo->prepare(
        "SELECT t.id AS token_id, t.type, u.id AS user_id, u.email, u.first_name, u.is_active
         FROM auth_tokens t JOIN users u ON u.id = t.user_id
         WHERE t.token_hash = ? AND t.used_at IS NULL AND t.expires_at > NOW() AND u.deleted_at IS NULL"
    );
    $s->execute([hash('sha256', $token)]);
    $r = $s->fetch();
    if (!$r) {
        return null;
    }
    // Ein Reset-Link gilt nur für aktive Konten, eine Einladung nur für noch nicht aktivierte.
    if ($r['type'] === 'password_reset' && !(int)$r['is_active']) {
        return null;
    }
    if ($r['type'] === 'invitation' && (int)$r['is_active']) {
        return null;
    }
    return $r;
}

if ($method === 'GET') {
    $t = find_token($pdo, (string)($_GET['token'] ?? ''));
    if (!$t) {
        json_response(['success' => false, 'valid' => false, 'message' => 'Dieser Link ist ungültig oder abgelaufen.'], 404);
    }
    json_response(['success' => true, 'valid' => true, 'type' => $t['type'], 'first_name' => $t['first_name']]);
}

if ($method === 'POST') {
    require_same_origin();
    $in = json_input();
    $t = find_token($pdo, (string)($in['token'] ?? ''));
    if (!$t) {
        json_response(['success' => false, 'message' => 'Dieser Link ist ungültig oder abgelaufen.'], 400);
    }
    $pw = (string)($in['password'] ?? '');
    if ($err = password_policy_error($pw)) {
        json_response(['success' => false, 'message' => $err], 422);
    }
    $local = explode('@', $t['email'])[0];
    if (mb_strlen($local) >= 4 && stripos($pw, $local) !== false) {
        json_response(['success' => false, 'message' => 'Das Passwort darf nicht Ihren Benutzernamen enthalten.'], 422);
    }

    $pdo->beginTransaction();
    $hasPwdCol = (bool)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'password_changed_at'")->fetchColumn();
    $pdo->prepare(
        'UPDATE users SET password_hash = ?, ' . ($hasPwdCol ? 'password_changed_at = NOW(), ' : '') .
        'is_active = 1, activated_at = COALESCE(activated_at, NOW()) WHERE id = ?'
    )->execute([password_hash($pw, PASSWORD_DEFAULT), $t['user_id']]);
    $pdo->prepare('UPDATE auth_tokens SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')->execute([$t['user_id']]);
    $pdo->prepare('DELETE FROM login_attempts WHERE email = ?')->execute([strtolower($t['email'])]);
    log_activity((int)$t['user_id'], 'user', (int)$t['user_id'], $t['type'] === 'invitation' ? 'account_activated' : 'password_reset');
    $pdo->commit();

    json_response(['success' => true, 'message' => 'Passwort gespeichert. Sie können sich jetzt anmelden.', 'redirect' => 'index.html?set=1']);
}

json_response(['success' => false, 'message' => 'Methode nicht erlaubt'], 405);
