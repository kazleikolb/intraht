<?php
declare(strict_types=1);

require_once __DIR__ . '/database.php';

date_default_timezone_set('Europe/Berlin');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

set_exception_handler(function (Throwable $e): void {
    error_log('IntraHT: ' . $e);
    // 42S02 = Tabelle fehlt, 42S22 = Spalte fehlt: sehr wahrscheinlich fehlt eine Migration.
    if ($e instanceof PDOException && in_array((string)$e->getCode(), ['42S02', '42S22'], true)) {
        json_response(['success' => false, 'message' => 'Datenbank nicht aktuell: Es fehlen Migrationen (Ordner database/migrations). Details im Server-Fehlerlog.'], 500);
    }
    json_response(['success' => false, 'message' => 'Interner Fehler'], 500);
});

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_input(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === '' || $raw === false) {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        json_response(['success' => false, 'message' => 'Ungültige Anfrage'], 400);
    }
    return $data;
}

/** Zustandsändernde Requests nur von der eigenen Origin (CSRF-Schutz zusätzlich zu SameSite=Strict). */
function require_same_origin(): void
{
    if (in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') {
        return;
    }
    $p = parse_url($origin);
    $originHost = ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
    if (!hash_equals(strtolower($_SERVER['HTTP_HOST'] ?? ''), strtolower($originHost))) {
        json_response(['success' => false, 'message' => 'Anfrage abgelehnt'], 403);
    }
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $days = (int)(app_config()['session_lifetime_days'] ?? 30);
    ini_set('session.gc_maxlifetime', (string)($days * 86400));
    ini_set('session.use_strict_mode', '1');
    session_name('intraht_sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    start_session();
    $user = null;
    if (!empty($_SESSION['user_id'])) {
        $stmt = db()->prepare(
            'SELECT u.*, r.name AS role, r.label AS role_label
             FROM users u JOIN roles r ON r.id = u.role_id
             WHERE u.id = :id AND u.is_active = 1 AND u.deleted_at IS NULL'
        );
        $stmt->execute(['id' => $_SESSION['user_id']]);
        $user = $stmt->fetch() ?: null;
        if ($user !== null) {
            unset($user['password_hash']); // nie weitergeben
        }
        if ($user !== null && (string)($_SESSION['pwd_at'] ?? '') !== (string)($user['password_changed_at'] ?? '')) {
            $user = null; // Passwort wurde seit dem Login geändert
        }
        if ($user === null) {
            $_SESSION = [];
        }
    }
    return $user;
}

function require_login(): array
{
    require_same_origin();
    $u = current_user();
    if ($u === null) {
        json_response(['success' => false, 'message' => 'Nicht angemeldet'], 401);
    }
    return $u;
}

/** Rollen mit Vollzugriff auf alle Aufgaben. */
function is_management(array $u): bool
{
    return in_array($u['role'], ['superadmin', 'executive', 'admin'], true);
}

/** Freigaben nur durch Geschäftsführung. */
function can_approve(array $u): bool
{
    return in_array($u['role'], ['superadmin', 'executive'], true);
}

function display_name(array $u): string
{
    $n = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
    return $n !== '' ? $n : $u['email'];
}

function log_activity(int $actorId, string $entity, int $entityId, string $action, ?string $old = null, ?string $new = null): void
{
    db()->prepare(
        'INSERT INTO activity_log (actor_id, entity_type, entity_id, action, old_value, new_value)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([$actorId, $entity, $entityId, $action, $old, $new]);
}

/** Nur erlaubte Werte durchlassen. */
function enum_or(array $input, string $key, array $allowed, ?string $default): ?string
{
    $v = $input[$key] ?? null;
    return is_string($v) && in_array($v, $allowed, true) ? $v : $default;
}

function valid_date(mixed $v): ?string
{
    if (!is_string($v) || $v === '') {
        return null;
    }
    $d = DateTime::createFromFormat('Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : null;
}
