<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/dms.php';

$u = require_login();
$ctx = dms_user_context($u);
if ($ctx['is_external']) {
    json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
}
$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];
$id = (int)($_GET['id'] ?? 0);
$admin = $ctx['is_structure_admin'];

function dept_or_404(PDO $pdo, int $id): array
{
    $s = $pdo->prepare('SELECT * FROM departments WHERE id = ?');
    $s->execute([$id]);
    $d = $s->fetch();
    if (!$d) {
        json_response(['success' => false, 'message' => 'Bereich nicht gefunden'], 404);
    }
    return $d;
}

function dept_list(PDO $pdo, array $u, bool $admin): array
{
    $vis = dms_visible_sql($u, 'doc');
    $rows = $pdo->query(
        "SELECT d.id, d.name, d.description, d.sort_order, d.is_active,
                (SELECT COUNT(*) FROM department_members m WHERE m.department_id = d.id) AS member_count,
                (SELECT COUNT(*) FROM documents doc WHERE doc.department_id = d.id AND doc.status <> 'trashed' AND $vis) AS document_count
         FROM departments d " . ($admin ? '' : 'WHERE d.is_active = 1 ') . 'ORDER BY d.is_active DESC, d.sort_order, d.name'
    )->fetchAll();
    $ctx = dms_user_context($u);
    return array_map(fn(array $r): array => [
        'id' => (int)$r['id'], 'name' => $r['name'], 'description' => $r['description'], 'sort_order' => (int)$r['sort_order'],
        'is_active' => (bool)$r['is_active'], 'member_count' => (int)$r['member_count'], 'document_count' => (int)$r['document_count'],
        'my_role' => in_array((int)$r['id'], $ctx['lead'], true) ? 'lead' : (in_array((int)$r['id'], $ctx['member'], true) ? 'member' : null),
        'can_manage' => $admin || in_array((int)$r['id'], $ctx['lead'], true),
    ], $rows);
}

function members_of(PDO $pdo, int $deptId): array
{
    $s = $pdo->prepare(
        "SELECT u.id, u.email, CONCAT_WS(' ', u.first_name, u.last_name) AS name, m.role
         FROM department_members m JOIN users u ON u.id = m.user_id
         WHERE m.department_id = ? AND u.deleted_at IS NULL ORDER BY m.role, u.first_name, u.last_name"
    );
    $s->execute([$deptId]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => trim($r['name']) !== '' ? $r['name'] : $r['email'], 'email' => $r['email'], 'role' => $r['role']], $s->fetchAll());
}

if ($method === 'GET') {
    if ($id && isset($_GET['members'])) {
        $dept = dept_or_404($pdo, $id);
        if (!$admin && !in_array($id, $ctx['member'], true)) {
            json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
        }
        json_response(['success' => true, 'members' => members_of($pdo, $id)]);
    }
    json_response(['success' => true, 'departments' => dept_list($pdo, $u, $admin)]);
}

if ($method === 'POST' && !isset($_GET['action'])) {
    if (!$admin) {
        json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
    }
    $in = json_input();
    $name = dms_clean_text($in['name'] ?? null, 120);
    if ($name === null) {
        json_response(['success' => false, 'message' => 'Name fehlt'], 422);
    }
    $e = $pdo->prepare('SELECT id FROM departments WHERE name = ?');
    $e->execute([$name]);
    if ($e->fetchColumn() !== false) {
        json_response(['success' => false, 'message' => 'Diesen Bereich gibt es schon'], 409);
    }
    $order = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM departments')->fetchColumn();
    $pdo->prepare('INSERT INTO departments (name, description, sort_order) VALUES (?, ?, ?)')
        ->execute([$name, dms_clean_text($in['description'] ?? null, 500), $order]);
    log_activity((int)$u['id'], 'department', (int)$pdo->lastInsertId(), 'created', null, $name);
    json_response(['success' => true, 'departments' => dept_list($pdo, $u, $admin)], 201);
}

if (in_array($method, ['PUT', 'PATCH'], true)) {
    $dept = dept_or_404($pdo, $id);
    $isLead = in_array($id, $ctx['lead'], true);
    if (!$admin && !$isLead) {
        json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
    }
    $in = json_input();
    $set = [];
    $vals = [];
    if (array_key_exists('description', $in)) {
        $set[] = 'description = ?';
        $vals[] = dms_clean_text($in['description'], 500);
    }
    // Name, Reihenfolge und Aktivstatus nur durch Verwaltung
    foreach (['name', 'sort_order', 'is_active'] as $f) {
        if (array_key_exists($f, $in) && !$admin) {
            json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
        }
    }
    if (array_key_exists('name', $in)) {
        $name = dms_clean_text($in['name'], 120);
        if ($name === null) {
            json_response(['success' => false, 'message' => 'Name fehlt'], 422);
        }
        $e = $pdo->prepare('SELECT id FROM departments WHERE name = ? AND id <> ?');
        $e->execute([$name, $id]);
        if ($e->fetchColumn() !== false) {
            json_response(['success' => false, 'message' => 'Diesen Bereich gibt es schon'], 409);
        }
        $set[] = 'name = ?';
        $vals[] = $name;
    }
    if (array_key_exists('sort_order', $in)) {
        $set[] = 'sort_order = ?';
        $vals[] = (int)$in['sort_order'];
    }
    if (array_key_exists('is_active', $in)) {
        $active = !empty($in['is_active']) ? 1 : 0;
        if (!$active && (int)$pdo->query('SELECT COUNT(*) FROM departments WHERE is_active = 1 AND id <> ' . $id)->fetchColumn() === 0) {
            json_response(['success' => false, 'message' => 'Mindestens ein Bereich muss aktiv bleiben'], 409);
        }
        $set[] = 'is_active = ?';
        $vals[] = $active;
    }
    if ($set) {
        $vals[] = $id;
        $pdo->prepare('UPDATE departments SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
        log_activity((int)$u['id'], 'department', $id, 'updated');
    }
    json_response(['success' => true, 'departments' => dept_list($pdo, $u, $admin)]);
}

// Mitglieder: POST ?id=&action=member {user_id, role}   DELETE ?id=&member=<user_id>
if ($method === 'POST' && ($_GET['action'] ?? '') === 'member') {
    $dept = dept_or_404($pdo, $id);
    if (!$admin && !in_array($id, $ctx['lead'], true)) {
        json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
    }
    $in = json_input();
    $uid = (int)($in['user_id'] ?? 0);
    $role = ($in['role'] ?? 'member') === 'lead' ? 'lead' : 'member';
    $s = $pdo->prepare("SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id
                        WHERE u.id = ? AND u.is_active = 1 AND u.deleted_at IS NULL AND r.name <> 'external'");
    $s->execute([$uid]);
    if ($s->fetchColumn() === false) {
        json_response(['success' => false, 'message' => 'Person nicht gefunden oder extern'], 422);
    }
    $pdo->prepare('INSERT INTO department_members (department_id, user_id, role) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE role = VALUES(role)')
        ->execute([$id, $uid, $role]);
    log_activity((int)$u['id'], 'department', $id, 'member_set', null, "$uid:$role");
    dms_user_context(['id' => $uid, 'role' => 'employee'], true);
    json_response(['success' => true, 'members' => members_of($pdo, $id)]);
}

if ($method === 'DELETE' && isset($_GET['member'])) {
    dept_or_404($pdo, $id);
    if (!$admin && !in_array($id, $ctx['lead'], true)) {
        json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
    }
    $uid = (int)$_GET['member'];
    $pdo->prepare('DELETE FROM department_members WHERE department_id = ? AND user_id = ?')->execute([$id, $uid]);
    log_activity((int)$u['id'], 'department', $id, 'member_removed', null, (string)$uid);
    json_response(['success' => true, 'members' => members_of($pdo, $id)]);
}

json_response(['success' => false, 'message' => 'Methode nicht erlaubt'], 405);
