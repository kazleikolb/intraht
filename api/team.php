<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/mail.php';

const RANK = ['external' => 0, 'employee' => 1, 'admin' => 2, 'executive' => 3, 'superadmin' => 4];

$u = require_login();
if (!is_management($u)) {
    json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
}
$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];
$actorRank = RANK[$u['role']];
$isSuper = $u['role'] === 'superadmin';

/** Rollen, die der Nutzer vergeben darf: bis zur eigenen Stufe, aber nie „superadmin“ (außer als Superadmin). */
function assignable_roles(array $u): array
{
    if ($u['role'] === 'superadmin') {
        return array_keys(RANK);
    }
    return array_values(array_filter(array_keys(RANK), fn($r) => RANK[$r] <= RANK[$u['role']] && $r !== 'superadmin'));
}

function user_state(array $r): string
{
    if ((int)$r['is_active']) {
        return 'active';
    }
    return $r['activated_at'] === null ? 'invited' : 'inactive';
}

function team_list(PDO $pdo, array $u): array
{
    $rows = $pdo->query(
        "SELECT u.id, u.email, u.first_name, u.last_name, u.is_active, u.invited_at, u.activated_at, u.last_login_at,
                r.name AS role, r.label AS role_label
         FROM users u JOIN roles r ON r.id = u.role_id WHERE u.deleted_at IS NULL
         ORDER BY u.is_active DESC, u.first_name, u.email"
    )->fetchAll();
    $isSuper = $u['role'] === 'superadmin';
    return array_map(function (array $r) use ($u, $isSuper): array {
        $manageable = (int)$r['id'] !== (int)$u['id']
            && ($isSuper || ($r['role'] !== 'superadmin' && RANK[$r['role']] <= RANK[$u['role']]));
        return [
            'id' => (int)$r['id'],
            'name' => display_name($r),
            'email' => $r['email'],
            'role' => $r['role'],
            'role_label' => $r['role_label'],
            'state' => user_state($r),
            'invited_at' => $r['invited_at'],
            'last_login_at' => $r['last_login_at'],
            'manageable' => $manageable,
        ];
    }, $rows);
}

function send_invitation(PDO $pdo, array $actor, int $userId, string $email, string $first): void
{
    $token = create_auth_token($pdo, $userId, $email, 'invitation', 7 * 24 * 60);
    $link = base_url() . '/reset-password.html?token=' . $token;
    $hello = $first !== '' ? "Hallo $first," : 'Hallo,';
    $ok = send_mail($email, 'Einladung zu IntraHT',
        "$hello\n\n" . display_name($actor) . " hat Sie zu IntraHT eingeladen.\n"
        . "Über diesen Link legen Sie Ihr Passwort fest und aktivieren Ihr Konto (7 Tage gültig):\n\n$link\n\n"
        . "Ihre Anmeldung erfolgt danach mit dieser E-Mail-Adresse.\n");
    if (!$ok) {
        json_response(['success' => false, 'message' => 'Die Einladungs-E-Mail konnte nicht versendet werden. Bitte Mail-Einstellungen prüfen.'], 502);
    }
}

function load_target(PDO $pdo, array $u, int $id): array
{
    $s = $pdo->prepare(
        'SELECT u.id, u.email, u.first_name, u.is_active, u.activated_at, r.name AS role
         FROM users u JOIN roles r ON r.id = u.role_id WHERE u.id = ? AND u.deleted_at IS NULL'
    );
    $s->execute([$id]);
    $t = $s->fetch();
    if (!$t) {
        json_response(['success' => false, 'message' => 'Person nicht gefunden'], 404);
    }
    $isSuper = $u['role'] === 'superadmin';
    if ((int)$t['id'] === (int)$u['id'] || (!$isSuper && ($t['role'] === 'superadmin' || RANK[$t['role']] > RANK[$u['role']]))) {
        json_response(['success' => false, 'message' => 'Keine Berechtigung für diese Person'], 403);
    }
    return $t;
}

if ($method === 'GET') {
    json_response(['success' => true, 'users' => team_list($pdo, $u), 'assignable_roles' => assignable_roles($u)]);
}

if ($method === 'POST') {
    $in = json_input();
    $email = strtolower(trim((string)($in['email'] ?? '')));
    $first = trim((string)($in['first_name'] ?? ''));
    $last = trim((string)($in['last_name'] ?? ''));
    $role = (string)($in['role'] ?? 'employee');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 255) {
        json_response(['success' => false, 'message' => 'Bitte eine gültige E-Mail-Adresse eingeben.'], 422);
    }
    if (mb_strlen($first) > 100 || mb_strlen($last) > 100) {
        json_response(['success' => false, 'message' => 'Name ist zu lang.'], 422);
    }
    if (!in_array($role, assignable_roles($u), true)) {
        json_response(['success' => false, 'message' => 'Diese Rolle dürfen Sie nicht vergeben.'], 403);
    }
    $r = $pdo->prepare('SELECT id FROM roles WHERE name = ?');
    $r->execute([$role]);
    $roleId = (int)$r->fetchColumn();

    $ex = $pdo->prepare('SELECT id, is_active, activated_at, deleted_at FROM users WHERE email = ?');
    $ex->execute([$email]);
    $existing = $ex->fetch();
    if ($existing) {
        json_response(['success' => false, 'message' => 'Für diese E-Mail-Adresse gibt es bereits ein Konto.'], 409);
    }

    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO users (role_id, email, first_name, last_name, is_active, invited_at) VALUES (?, ?, ?, ?, 0, NOW())')
        ->execute([$roleId, $email, $first !== '' ? $first : null, $last !== '' ? $last : null]);
    $newId = (int)$pdo->lastInsertId();
    send_invitation($pdo, $u, $newId, $email, $first);
    log_activity((int)$u['id'], 'user', $newId, 'invited', null, $role);
    $pdo->commit();

    json_response(['success' => true, 'message' => 'Einladung gesendet.', 'users' => team_list($pdo, $u)], 201);
}

if (in_array($method, ['PUT', 'PATCH'], true)) {
    $id = (int)($_GET['id'] ?? 0);
    $in = json_input();
    $action = (string)($in['action'] ?? '');
    $t = load_target($pdo, $u, $id);

    switch ($action) {
        case 'deactivate':
            if (!(int)$t['is_active']) {
                json_response(['success' => false, 'message' => 'Konto ist nicht aktiv.'], 409);
            }
            $pdo->prepare('UPDATE users SET is_active = 0 WHERE id = ?')->execute([$id]);
            log_activity((int)$u['id'], 'user', $id, 'deactivated');
            break;

        case 'reactivate':
            if ((int)$t['is_active'] || $t['activated_at'] === null) {
                json_response(['success' => false, 'message' => 'Konto kann nicht reaktiviert werden.'], 409);
            }
            $pdo->prepare('UPDATE users SET is_active = 1 WHERE id = ?')->execute([$id]);
            log_activity((int)$u['id'], 'user', $id, 'reactivated');
            break;

        case 'resend':
            if ($t['activated_at'] !== null) {
                json_response(['success' => false, 'message' => 'Die Person hat das Konto bereits aktiviert.'], 409);
            }
            send_invitation($pdo, $u, $id, $t['email'], (string)$t['first_name']);
            $pdo->prepare('UPDATE users SET invited_at = NOW() WHERE id = ?')->execute([$id]);
            break;

        case 'revoke':
            if ($t['activated_at'] !== null) {
                json_response(['success' => false, 'message' => 'Aktivierte Konten bitte deaktivieren statt löschen.'], 409);
            }
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM auth_tokens WHERE user_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM users WHERE id = ? AND activated_at IS NULL')->execute([$id]);
            log_activity((int)$u['id'], 'user', $id, 'invitation_revoked', $t['email']);
            $pdo->commit();
            break;

        case 'role':
            $role = (string)($in['role'] ?? '');
            if (!in_array($role, assignable_roles($u), true)) {
                json_response(['success' => false, 'message' => 'Diese Rolle dürfen Sie nicht vergeben.'], 403);
            }
            $pdo->prepare('UPDATE users SET role_id = (SELECT id FROM roles WHERE name = ?) WHERE id = ?')->execute([$role, $id]);
            log_activity((int)$u['id'], 'user', $id, 'role_changed', $t['role'], $role);
            break;

        default:
            json_response(['success' => false, 'message' => 'Unbekannte Aktion'], 400);
    }
    json_response(['success' => true, 'users' => team_list($pdo, $u)]);
}

json_response(['success' => false, 'message' => 'Methode nicht erlaubt'], 405);
