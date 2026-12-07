<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/dms.php';

// Einzelfreigaben eines Dokuments. Alles hier erfordert die Stufe „Verwalten“ auf dem Dokument.
$u = require_login();
$pdo = db();
$uid = (int)$u['id'];
$method = $_SERVER['REQUEST_METHOD'];

if (dms_user_context($u)['is_external']) {
    json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
}

const LEVEL_NAMES = [1 => 'Ansehen', 2 => 'Herunterladen', 3 => 'Bearbeiten', 4 => 'Verwalten'];

function acl_list(PDO $pdo, int $docId): array
{
    $s = $pdo->prepare(
        "SELECT a.id, a.principal_type, a.principal_id, a.level, a.expires_at, a.created_at,
                CASE a.principal_type WHEN 'user' THEN COALESCE(NULLIF(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), ''), u.email) ELSE d.name END AS name,
                r.name AS role,
                CONCAT_WS(' ', g.first_name, g.last_name) AS granted_by
         FROM document_acl a
         LEFT JOIN users u ON a.principal_type = 'user' AND u.id = a.principal_id
         LEFT JOIN roles r ON r.id = u.role_id
         LEFT JOIN departments d ON a.principal_type = 'department' AND d.id = a.principal_id
         JOIN users g ON g.id = a.granted_by
         WHERE a.document_id = ? ORDER BY a.principal_type, name"
    );
    $s->execute([$docId]);
    return array_map(fn(array $r): array => [
        'id' => (int)$r['id'], 'principal_type' => $r['principal_type'], 'principal_id' => (int)$r['principal_id'],
        'name' => $r['name'], 'external' => $r['role'] === 'external', 'level' => (int)$r['level'], 'level_name' => LEVEL_NAMES[(int)$r['level']],
        'expires_at' => $r['expires_at'], 'granted_by' => trim((string)$r['granted_by']),
        'expired' => $r['expires_at'] !== null && $r['expires_at'] < date('Y-m-d'),
    ], $s->fetchAll());
}

if ($method === 'GET') {
    $docId = (int)($_GET['document_id'] ?? 0);
    dms_require_doc($pdo, $u, $docId, DMS_MANAGE);
    json_response(['success' => true, 'acl' => acl_list($pdo, $docId)]);
}

if ($method === 'POST') {
    $in = json_input();
    $docId = (int)($in['document_id'] ?? 0);
    $doc = dms_require_doc($pdo, $u, $docId, DMS_MANAGE);
    if ($doc['status'] === 'trashed') {
        json_response(['success' => false, 'message' => 'Dokument liegt im Papierkorb'], 409);
    }
    $type = ($in['principal_type'] ?? '') === 'department' ? 'department' : 'user';
    $pid = (int)($in['principal_id'] ?? 0);
    $level = (int)($in['level'] ?? 0);
    if ($level < 1 || $level > 4) {
        json_response(['success' => false, 'message' => 'Ungültige Berechtigungsstufe'], 422);
    }
    $expires = valid_date($in['expires_at'] ?? null);
    if (($in['expires_at'] ?? null) && !$expires) {
        json_response(['success' => false, 'message' => 'Ungültiges Ablaufdatum'], 422);
    }
    if ($expires && $expires < date('Y-m-d')) {
        json_response(['success' => false, 'message' => 'Das Ablaufdatum liegt in der Vergangenheit'], 422);
    }

    if ($type === 'user') {
        $s = $pdo->prepare('SELECT u.id, r.name AS role FROM users u JOIN roles r ON r.id = u.role_id
                            WHERE u.id = ? AND u.is_active = 1 AND u.deleted_at IS NULL');
        $s->execute([$pid]);
        $target = $s->fetch();
        if (!$target) {
            json_response(['success' => false, 'message' => 'Person nicht gefunden'], 422);
        }
        if ($target['role'] === 'external') {
            if ($level > 2) {
                json_response(['success' => false, 'message' => 'Externe können höchstens „Herunterladen“ erhalten'], 422);
            }
            if (!$expires) {
                json_response(['success' => false, 'message' => 'Für Externe ist ein Ablaufdatum Pflicht'], 422);
            }
            if ($expires > date('Y-m-d', strtotime('+90 days'))) {
                json_response(['success' => false, 'message' => 'Freigaben für Externe gelten höchstens 90 Tage'], 422);
            }
        }
    } else {
        $s = $pdo->prepare('SELECT id FROM departments WHERE id = ? AND is_active = 1');
        $s->execute([$pid]);
        if ($s->fetchColumn() === false) {
            json_response(['success' => false, 'message' => 'Bereich nicht gefunden'], 422);
        }
    }
    $pdo->prepare('INSERT INTO document_acl (document_id, principal_type, principal_id, level, expires_at, granted_by) VALUES (?, ?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE level = VALUES(level), expires_at = VALUES(expires_at), granted_by = VALUES(granted_by)')
        ->execute([$docId, $type, $pid, $level, $expires, $uid]);
    dms_log($docId, $uid, 'acl_set', "$type:$pid " . LEVEL_NAMES[$level] . ($expires ? " bis $expires" : ''));
    json_response(['success' => true, 'acl' => acl_list($pdo, $docId)], 201);
}

if ($method === 'DELETE') {
    $s = $pdo->prepare('SELECT * FROM document_acl WHERE id = ?');
    $s->execute([(int)($_GET['id'] ?? 0)]);
    $row = $s->fetch();
    if (!$row) {
        json_response(['success' => false, 'message' => 'Freigabe nicht gefunden'], 404);
    }
    dms_require_doc($pdo, $u, (int)$row['document_id'], DMS_MANAGE);
    $pdo->prepare('DELETE FROM document_acl WHERE id = ?')->execute([$row['id']]);
    dms_log((int)$row['document_id'], $uid, 'acl_remove', "{$row['principal_type']}:{$row['principal_id']}");
    json_response(['success' => true, 'acl' => acl_list($pdo, (int)$row['document_id'])]);
}

json_response(['success' => false, 'message' => 'Methode nicht erlaubt'], 405);
