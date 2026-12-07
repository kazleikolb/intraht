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

function cat_visible_list(PDO $pdo, array $ctx, bool $admin, bool $all): array
{
    $rows = $pdo->query('SELECT id, parent_id, department_id, name, sort_order, is_active, default_confidentiality
                         FROM categories ORDER BY sort_order, name')->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        if (!$all && !(int)$r['is_active']) {
            continue;
        }
        // Bereichsspezifische Kategorien sehen nur Mitglieder und Verwaltung.
        if ($r['department_id'] !== null && !$admin && !in_array((int)$r['department_id'], $ctx['member'], true)) {
            continue;
        }
        $out[] = [
            'id' => (int)$r['id'], 'parent_id' => $r['parent_id'] !== null ? (int)$r['parent_id'] : null,
            'department_id' => $r['department_id'] !== null ? (int)$r['department_id'] : null,
            'name' => $r['name'], 'sort_order' => (int)$r['sort_order'], 'is_active' => (bool)$r['is_active'],
            'default_confidentiality' => (int)$r['default_confidentiality'],
        ];
    }
    return $out;
}

function cat_depth(PDO $pdo, ?int $parentId): int
{
    $d = 1;
    while ($parentId) {
        $s = $pdo->prepare('SELECT parent_id FROM categories WHERE id = ?');
        $s->execute([$parentId]);
        $p = $s->fetch();
        if (!$p) {
            json_response(['success' => false, 'message' => 'Übergeordnete Kategorie nicht gefunden'], 422);
        }
        $d++;
        $parentId = $p['parent_id'] !== null ? (int)$p['parent_id'] : null;
        if ($d > 5) {
            break;
        }
    }
    return $d;
}

function conf_or_default(mixed $v, int $default = 2): int
{
    $n = (int)$v;
    return $n >= 1 && $n <= 4 ? $n : $default;
}

if ($method === 'GET') {
    json_response(['success' => true, 'categories' => cat_visible_list($pdo, $ctx, $admin, $admin && isset($_GET['all']))]);
}

if ($method === 'POST') {
    $in = json_input();
    $name = dms_clean_text($in['name'] ?? null, 120);
    if ($name === null) {
        json_response(['success' => false, 'message' => 'Name fehlt'], 422);
    }
    $parent = ($in['parent_id'] ?? null) ? (int)$in['parent_id'] : null;
    $dept = ($in['department_id'] ?? null) ? (int)$in['department_id'] : null;

    if ($parent) {
        $s = $pdo->prepare('SELECT department_id FROM categories WHERE id = ? AND is_active = 1');
        $s->execute([$parent]);
        $p = $s->fetch();
        if (!$p) {
            json_response(['success' => false, 'message' => 'Übergeordnete Kategorie nicht gefunden'], 422);
        }
        // Unterkategorien bereichsspezifischer Äste bleiben im selben Bereich.
        if ($p['department_id'] !== null) {
            $dept = (int)$p['department_id'];
        }
    }
    if (!$admin) {
        // Leitung darf nur im eigenen Bereich anlegen.
        if (!$dept || !in_array($dept, $ctx['lead'], true)) {
            json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
        }
    }
    if ($dept) {
        $s = $pdo->prepare('SELECT id FROM departments WHERE id = ?');
        $s->execute([$dept]);
        if ($s->fetchColumn() === false) {
            json_response(['success' => false, 'message' => 'Bereich nicht gefunden'], 422);
        }
    }
    if (cat_depth($pdo, $parent) > 3) {
        json_response(['success' => false, 'message' => 'Höchstens drei Ebenen'], 422);
    }
    $order = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM categories')->fetchColumn();
    $pdo->prepare('INSERT INTO categories (parent_id, department_id, name, sort_order, default_confidentiality) VALUES (?, ?, ?, ?, ?)')
        ->execute([$parent, $dept, $name, $order, conf_or_default($in['default_confidentiality'] ?? 2)]);
    log_activity((int)$u['id'], 'category', (int)$pdo->lastInsertId(), 'created', null, $name);
    json_response(['success' => true, 'categories' => cat_visible_list($pdo, $ctx, $admin, $admin)], 201);
}

if (in_array($method, ['PUT', 'PATCH'], true)) {
    $s = $pdo->prepare('SELECT * FROM categories WHERE id = ?');
    $s->execute([$id]);
    $cat = $s->fetch();
    if (!$cat) {
        json_response(['success' => false, 'message' => 'Kategorie nicht gefunden'], 404);
    }
    $isLead = $cat['department_id'] !== null && in_array((int)$cat['department_id'], $ctx['lead'], true);
    if (!$admin && !$isLead) {
        json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
    }
    $in = json_input();
    $set = [];
    $vals = [];
    if (array_key_exists('name', $in)) {
        $name = dms_clean_text($in['name'], 120);
        if ($name === null) {
            json_response(['success' => false, 'message' => 'Name fehlt'], 422);
        }
        $set[] = 'name = ?';
        $vals[] = $name;
    }
    if (array_key_exists('default_confidentiality', $in)) {
        $set[] = 'default_confidentiality = ?';
        $vals[] = conf_or_default($in['default_confidentiality'], (int)$cat['default_confidentiality']);
    }
    if (array_key_exists('sort_order', $in)) {
        $set[] = 'sort_order = ?';
        $vals[] = (int)$in['sort_order'];
    }
    if (array_key_exists('is_active', $in)) {
        $active = !empty($in['is_active']) ? 1 : 0;
        $set[] = 'is_active = ?';
        $vals[] = $active;
        if (!$active) {
            // Unterkategorien mit ausblenden
            $pdo->prepare('UPDATE categories SET is_active = 0 WHERE parent_id = ?')->execute([$id]);
        }
    }
    if ($set) {
        $vals[] = $id;
        $pdo->prepare('UPDATE categories SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
        log_activity((int)$u['id'], 'category', $id, 'updated');
    }
    json_response(['success' => true, 'categories' => cat_visible_list($pdo, $ctx, $admin, $admin)]);
}

json_response(['success' => false, 'message' => 'Methode nicht erlaubt'], 405);
