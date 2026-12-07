<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/dms.php';

$u = require_login();
$pdo = db();
$ctx = dms_user_context($u);
$method = $_SERVER['REQUEST_METHOD'];
$id = (int)($_GET['id'] ?? 0);
$uid = (int)$u['id'];

const FILE_GROUPS = [
    'pdf' => ["m.mime = 'application/pdf'"],
    'office' => ["m.mime LIKE 'application/vnd.%'", "m.mime = 'application/msword'", "m.mime = 'application/rtf'", "m.mime = 'text/csv'"],
    'image' => ["m.mime LIKE 'image/%'"],
    'mail' => ["m.mime = 'message/rfc822'", "m.mime = 'application/vnd.ms-outlook'"],
    'text' => ["m.mime = 'text/plain'"],
];

function like(string $term): string
{
    return '%' . addcslashes($term, '%_\\') . '%';
}

/** Alle Kategorie-IDs unterhalb (und einschließlich) von $root. */
function category_subtree(PDO $pdo, int $root): array
{
    $map = [];
    foreach ($pdo->query('SELECT id, parent_id FROM categories')->fetchAll() as $r) {
        $map[(int)($r['parent_id'] ?? 0)][] = (int)$r['id'];
    }
    $out = [$root];
    for ($i = 0; $i < count($out); $i++) {
        foreach ($map[$out[$i]] ?? [] as $c) {
            if (!in_array($c, $out, true)) {
                $out[] = $c;
            }
        }
    }
    return $out;
}

/**
 * Filter als benannte Bedingungen. Rückgabe: [key => [sql, params]].
 * Die Sichtbarkeit (Rechte) kommt NICHT hier hinein, sondern immer zusätzlich aus dms_visible_sql().
 */
function build_filters(PDO $pdo, array $u, array $q): array
{
    global $uid, $ctx;
    $f = [];

    $term = trim((string)($q['q'] ?? ''));
    if ($term !== '') {
        $parts = [];
        $params = [];
        foreach (array_slice(preg_split('/\s+/u', $term) ?: [], 0, 6) as $w) {
            $l = like($w);
            $parts[] = '(d.title LIKE ? OR d.description LIKE ? OR d.counterparty LIKE ? OR d.reference_no LIKE ?
                OR EXISTS (SELECT 1 FROM document_tags dt JOIN tags t ON t.id = dt.tag_id WHERE dt.document_id = d.id AND t.name LIKE ?)
                OR EXISTS (SELECT 1 FROM document_versions v WHERE v.document_id = d.id AND v.original_name LIKE ?))';
            array_push($params, $l, $l, $l, $l, $l, $l);
        }
        $f['q'] = [implode(' AND ', $parts), $params];
    }
    if (!empty($q['department_id'])) {
        $f['department'] = ['d.department_id = ?', [(int)$q['department_id']]];
    }
    if (!empty($q['category_id'])) {
        $ids = category_subtree($pdo, (int)$q['category_id']);
        $f['category'] = ['d.category_id IN (' . implode(',', array_map('intval', $ids)) . ')', []];
    }
    if (in_array($q['direction'] ?? '', ['in', 'out', 'internal'], true)) {
        $f['direction'] = ['d.direction = ?', [$q['direction']]];
    }
    if (!empty($q['confidentiality']) && (int)$q['confidentiality'] >= 1 && (int)$q['confidentiality'] <= 4) {
        $f['confidentiality'] = ['d.confidentiality = ?', [(int)$q['confidentiality']]];
    }
    $status = (string)($q['status'] ?? '');
    $f['status'] = match ($status) {
        'inbox' => ["d.status = 'inbox'", []],
        'active' => ["d.status = 'active'", []],
        'trashed' => ["d.status = 'trashed'", []],
        default => ["d.status IN ('inbox','active')", []],
    };
    if (!empty($q['tag'])) {
        $f['tag'] = ['EXISTS (SELECT 1 FROM document_tags dt JOIN tags t ON t.id = dt.tag_id WHERE dt.document_id = d.id AND t.name = ?)',
            [mb_strtolower(trim((string)$q['tag']))]];
    }
    if (!empty($q['mine'])) {
        $f['mine'] = ["d.owner_id = $uid", []];
    }
    if (!empty($q['shared'])) {
        $member = dms_ids_sql($ctx['member']);
        $f['shared'] = ["EXISTS (SELECT 1 FROM document_acl a WHERE a.document_id = d.id AND (a.expires_at IS NULL OR a.expires_at >= CURDATE())
            AND ((a.principal_type = 'user' AND a.principal_id = $uid) OR (a.principal_type = 'department' AND a.principal_id IN ($member))))", []];
    }
    $df = valid_date($q['date_from'] ?? null);
    $dt = valid_date($q['date_to'] ?? null);
    if ($df || $dt) {
        $c = [];
        $p = [];
        if ($df) {
            $c[] = 'd.document_date >= ?';
            $p[] = $df;
        }
        if ($dt) {
            $c[] = 'd.document_date <= ?';
            $p[] = $dt;
        }
        $f['date'] = [implode(' AND ', $c), $p];
    }
    $uf = valid_date($q['uploaded_from'] ?? null);
    $ut = valid_date($q['uploaded_to'] ?? null);
    if ($uf || $ut) {
        $c = [];
        $p = [];
        if ($uf) {
            $c[] = 'd.created_at >= ?';
            $p[] = $uf . ' 00:00:00';
        }
        if ($ut) {
            $c[] = 'd.created_at <= ?';
            $p[] = $ut . ' 23:59:59';
        }
        $f['uploaded'] = [implode(' AND ', $c), $p];
    }
    if (!empty($q['expires_within'])) {
        $n = max(1, min(3650, (int)$q['expires_within']));
        $f['expires'] = ["d.expires_at IS NOT NULL AND d.expires_at BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL $n DAY)", []];
    } elseif (!empty($q['expired'])) {
        $f['expires'] = ['d.expires_at IS NOT NULL AND d.expires_at < CURDATE()', []];
    }
    if (isset(FILE_GROUPS[$q['file_type'] ?? ''])) {
        $f['ftype'] = ['EXISTS (SELECT 1 FROM document_versions m WHERE m.document_id = d.id AND (' . implode(' OR ', FILE_GROUPS[$q['file_type']]) . '))', []];
    }
    if (!empty($q['owner_id'])) {
        $f['owner'] = ['d.owner_id = ?', [(int)$q['owner_id']]];
    }
    if (!empty($q['counterparty'])) {
        $f['counterparty'] = ['d.counterparty LIKE ?', [like(trim((string)$q['counterparty']))]];
    }
    return $f;
}

/** WHERE-Teil aus den Filtern (ohne $except) plus Sichtbarkeit. Liefert [sql, params]. */
function where_of(array $filters, array $u, array $except = []): array
{
    $sql = [dms_visible_sql($u)];
    $params = [];
    foreach ($filters as $k => [$c, $p]) {
        if (in_array($k, $except, true)) {
            continue;
        }
        $sql[] = "($c)";
        array_push($params, ...$p);
    }
    return [implode(' AND ', $sql), $params];
}

function facet(PDO $pdo, array $filters, array $u, string $col, string $key): array
{
    [$w, $p] = where_of($filters, $u, [$key]);
    $s = $pdo->prepare("SELECT d.$col AS k, COUNT(*) AS n FROM documents d WHERE $w GROUP BY d.$col");
    $s->execute($p);
    $out = [];
    foreach ($s->fetchAll() as $r) {
        $out[(string)($r['k'] ?? '')] = (int)$r['n'];
    }
    return $out;
}

function attach_tags(PDO $pdo, array &$rows): void
{
    if (!$rows) {
        return;
    }
    $ids = implode(',', array_map(fn($r) => (int)$r['id'], $rows));
    $map = [];
    foreach ($pdo->query("SELECT dt.document_id, t.name FROM document_tags dt JOIN tags t ON t.id = dt.tag_id WHERE dt.document_id IN ($ids) ORDER BY t.name")->fetchAll() as $r) {
        $map[(int)$r['document_id']][] = $r['name'];
    }
    foreach ($rows as &$r) {
        $r['tags'] = $map[$r['id']] ?? [];
    }
}

function list_row(array $r): array
{
    $d = dms_doc_public($r);
    $d['department_name'] = $r['department_name'];
    $d['category_name'] = $r['category_name'];
    $d['owner_name'] = trim((string)$r['owner_name']);
    $d['file'] = $r['original_name'] !== null ? ['name' => $r['original_name'], 'size' => (int)$r['size'], 'mime' => $r['mime']] : null;
    $d['can_download'] = $d['level'] >= DMS_DOWNLOAD;
    return $d;
}

const SELECT_LIST = "SELECT d.*, dep.name AS department_name, cat.name AS category_name,
        CONCAT_WS(' ', o.first_name, o.last_name) AS owner_name, lv.original_name, lv.size, lv.mime";
const FROM_LIST = " FROM documents d
        JOIN departments dep ON dep.id = d.department_id
        LEFT JOIN categories cat ON cat.id = d.category_id
        JOIN users o ON o.id = d.owner_id
        LEFT JOIN document_versions lv ON lv.document_id = d.id
             AND lv.version_no = (SELECT MAX(v2.version_no) FROM document_versions v2 WHERE v2.document_id = d.id)";

// --------------------------------------------------------------------------- GET
if ($method === 'GET') {
    if (isset($_GET['tags'])) {
        $q = trim((string)($_GET['q'] ?? ''));
        $s = $pdo->prepare('SELECT t.name, COUNT(*) AS n FROM tags t JOIN document_tags dt ON dt.tag_id = t.id JOIN documents d ON d.id = dt.document_id
                            WHERE ' . dms_visible_sql($u) . ' AND t.name LIKE ? GROUP BY t.name ORDER BY n DESC, t.name LIMIT 30');
        $s->execute([addcslashes(mb_strtolower($q), '%_\\') . '%']);
        json_response(['success' => true, 'tags' => $s->fetchAll()]);
    }

    if ($id) {
        $doc = dms_doc($pdo, $u, $id);
        if ($doc === null) {
            dms_log($id, $uid, 'denied', 'Detail: kein Zugriff oder nicht vorhanden');
            json_response(['success' => false, 'message' => 'Dokument nicht gefunden'], 404);
        }
        $s = $pdo->prepare(SELECT_LIST . ', ' . dms_level_sql($u) . ' AS level' . FROM_LIST . ' WHERE d.id = ?');
        $s->execute([$id]);
        $row = $s->fetch();
        $d = list_row($row);
        $d['tags'] = dms_doc_tags($pdo, $id);
        $v = $pdo->prepare("SELECT v.version_no, v.original_name, v.mime, v.size, v.comment, v.created_at,
                                   CONCAT_WS(' ', u.first_name, u.last_name) AS uploader
                            FROM document_versions v JOIN users u ON u.id = v.uploaded_by WHERE v.document_id = ? ORDER BY v.version_no DESC");
        $v->execute([$id]);
        $d['versions'] = $v->fetchAll();
        $d['can_edit'] = $d['level'] >= DMS_EDIT;
        $d['can_manage'] = $d['level'] >= DMS_MANAGE;
        $d['previewable'] = $row['original_name'] !== null && in_array(strtolower(pathinfo($row['original_name'], PATHINFO_EXTENSION)), DMS_INLINE_EXT, true);
        $recent = $pdo->prepare("SELECT 1 FROM document_access_log WHERE document_id = ? AND user_id = ? AND action = 'view'
                                 AND created_at > (NOW() - INTERVAL 10 MINUTE) LIMIT 1");
        $recent->execute([$id, $uid]);
        if ($recent->fetchColumn() === false) {
            dms_log($id, $uid, 'view', 'Detail');
        }
        json_response(['success' => true, 'document' => $d]);
    }

    $filters = build_filters($pdo, $u, $_GET);
    [$w, $p] = where_of($filters, $u);

    $limit = max(1, min(100, (int)($_GET['limit'] ?? 25)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));
    $order = [
        'created_desc' => 'd.created_at DESC, d.id DESC',
        'date_desc' => 'd.document_date IS NULL, d.document_date DESC, d.id DESC',
        'title_asc' => 'd.title ASC, d.id ASC',
        'expires_asc' => 'd.expires_at IS NULL, d.expires_at ASC, d.id ASC',
        'updated_desc' => 'd.updated_at DESC, d.id DESC',
    ][$_GET['sort'] ?? ''] ?? 'd.created_at DESC, d.id DESC';

    $c = $pdo->prepare("SELECT COUNT(*) FROM documents d WHERE $w");
    $c->execute($p);
    $total = (int)$c->fetchColumn();

    $s = $pdo->prepare(SELECT_LIST . ', ' . dms_level_sql($u) . ' AS level' . FROM_LIST . " WHERE $w ORDER BY $order LIMIT $limit OFFSET $offset");
    $s->execute($p);
    $rows = $s->fetchAll();
    attach_tags($pdo, $rows);
    $items = array_map(function (array $r): array {
        $d = list_row($r);
        $d['tags'] = $r['tags'] ?? [];
        return $d;
    }, $rows);

    $out = ['success' => true, 'total' => $total, 'items' => $items, 'limit' => $limit, 'offset' => $offset];
    if (!empty($_GET['facets'])) {
        $out['facets'] = [
            'department' => facet($pdo, $filters, $u, 'department_id', 'department'),
            'category' => facet($pdo, $filters, $u, 'category_id', 'category'),
            'direction' => facet($pdo, $filters, $u, 'direction', 'direction'),
            'confidentiality' => facet($pdo, $filters, $u, 'confidentiality', 'confidentiality'),
            'status' => facet($pdo, $filters, $u, 'status', 'status'),
        ];
    }
    json_response($out);
}

// --------------------------------------------------------------------------- Änderungen
if ($ctx['is_external']) {
    json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
}

if (in_array($method, ['PUT', 'PATCH'], true)) {
    if (($_GET['action'] ?? '') === 'restore') {
        $doc = dms_require_doc($pdo, $u, $id, DMS_MANAGE);
        if ($doc['status'] !== 'trashed') {
            json_response(['success' => false, 'message' => 'Das Dokument liegt nicht im Papierkorb'], 409);
        }
        $pdo->prepare("UPDATE documents SET status = 'active', trashed_at = NULL WHERE id = ?")->execute([$id]);
        dms_log($id, $uid, 'restore');
        json_response(['success' => true]);
    }

    $doc = dms_require_doc($pdo, $u, $id, DMS_EDIT);
    if ($doc['status'] === 'trashed') {
        json_response(['success' => false, 'message' => 'Dokument liegt im Papierkorb'], 409);
    }
    $in = json_input();
    $set = [];
    $vals = [];
    $changed = [];

    $same = fn(mixed $old, mixed $new): bool => (string)($old ?? '') === (string)($new ?? '');
    if (array_key_exists('title', $in)) {
        $t = dms_clean_text($in['title'], 255);
        if ($t === null) {
            json_response(['success' => false, 'message' => 'Titel fehlt'], 422);
        }
        if (!$same($doc['title'], $t)) {
            $set[] = 'title = ?'; $vals[] = $t; $changed[] = 'Titel';
        }
    }
    foreach (['description' => [5000, 'Beschreibung'], 'counterparty' => [255, 'Gegenpartei'], 'reference_no' => [120, 'Aktenzeichen']] as $f => [$max, $label]) {
        if (array_key_exists($f, $in)) {
            $new = dms_clean_text($in[$f], $max);
            if (!$same($doc[$f], $new)) {
                $set[] = "$f = ?"; $vals[] = $new; $changed[] = $label;
            }
        }
    }
    if (array_key_exists('direction', $in)) {
        $new = in_array($in['direction'], ['in', 'out', 'internal'], true) ? $in['direction'] : null;
        if (!$same($doc['direction'], $new)) {
            $set[] = 'direction = ?'; $vals[] = $new; $changed[] = 'Richtung';
        }
    }
    foreach (['document_date' => 'Dokumentdatum', 'expires_at' => 'Ablaufdatum'] as $f => $label) {
        if (array_key_exists($f, $in)) {
            $new = valid_date($in[$f]);
            if (!$same($doc[$f], $new)) {
                $set[] = "$f = ?"; $vals[] = $new; $changed[] = $label;
            }
        }
    }
    if (array_key_exists('category_id', $in)) {
        $newCat = dms_check_category($pdo, $in['category_id'] ? (int)$in['category_id'] : null, $u);
        if (!$same($doc['category_id'], $newCat)) {
            $set[] = 'category_id = ?'; $vals[] = $newCat; $changed[] = 'Kategorie';
        }
    }
    if (array_key_exists('confidentiality', $in)) {
        $c = (int)$in['confidentiality'];
        if ($c < 1 || $c > 4) {
            json_response(['success' => false, 'message' => 'Ungültige Vertraulichkeit'], 422);
        }
        if ($c !== (int)$doc['confidentiality']) {
            if ($doc['level'] < DMS_MANAGE) {
                dms_log($id, $uid, 'denied', 'Vertraulichkeit ändern');
                json_response(['success' => false, 'message' => 'Vertraulichkeit ändern erfordert „Verwalten“'], 403);
            }
            $set[] = 'confidentiality = ?'; $vals[] = $c; $changed[] = "Vertraulichkeit {$doc['confidentiality']}→$c";
        }
    }
    if (array_key_exists('department_id', $in) && (int)$in['department_id'] !== (int)$doc['department_id']) {
        $target = (int)$in['department_id'];
        if (dms_upload_mode($u, $target) !== 'direct') {
            json_response(['success' => false, 'message' => 'Verschieben nur in Bereiche, in denen Sie ablegen dürfen'], 403);
        }
        $set[] = 'department_id = ?'; $vals[] = $target; $changed[] = 'Bereich verschoben';
    }
    if (array_key_exists('status', $in)) {
        if ($in['status'] === 'active' && $doc['status'] === 'inbox') {
            $set[] = "status = 'active'"; $changed[] = 'abgelegt (Eingang verlassen)';
        } elseif ($in['status'] !== $doc['status']) {
            json_response(['success' => false, 'message' => 'Ungültiger Statuswechsel'], 422);
        }
    }

    $pdo->beginTransaction();
    if ($set) {
        $vals[] = $id;
        $pdo->prepare('UPDATE documents SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
    }
    if (array_key_exists('tags', $in)) {
        $newTags = dms_clean_tags($in['tags']);
        $oldTags = dms_doc_tags($pdo, $id);
        sort($newTags);
        sort($oldTags);
        if ($newTags !== $oldTags) {
            dms_set_tags($pdo, $id, $newTags);
            $changed[] = 'Tags';
        }
    }
    $pdo->commit();
    if ($changed) {
        dms_log($id, $uid, 'update', implode(', ', $changed));
    }
    $d = dms_doc($pdo, $u, $id);
    if ($d === null) {
        // Wer ein Dokument auf „Streng vertraulich“ setzt und darüber den eigenen Zugriff verliert (GF, Leitung),
        // bekommt eine ausdrückliche, sichtbare Freigabe, damit niemand sich selbst aussperrt.
        $pdo->prepare("INSERT INTO document_acl (document_id, principal_type, principal_id, level, granted_by) VALUES (?, 'user', ?, 4, ?)
                       ON DUPLICATE KEY UPDATE level = 4")->execute([$id, $uid, $uid]);
        dms_log($id, $uid, 'acl_set', 'automatisch: eigener Zugriff nach Vertraulichkeitsänderung');
        $d = dms_doc($pdo, $u, $id);
    }
    json_response(['success' => true, 'document' => $d ? dms_doc_public($d) : null]);
}

if ($method === 'DELETE') {
    $doc = dms_require_doc($pdo, $u, $id, DMS_MANAGE);
    if (!empty($_GET['permanent'])) {
        if ($doc['status'] !== 'trashed') {
            json_response(['success' => false, 'message' => 'Nur Dokumente im Papierkorb können endgültig gelöscht werden'], 409);
        }
        $files = $pdo->prepare('SELECT stored_name FROM document_versions WHERE document_id = ?');
        $files->execute([$id]);
        $names = $files->fetchAll(PDO::FETCH_COLUMN);
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM documents WHERE id = ?')->execute([$id]);
        $pdo->commit();
        foreach ($names as $n) {
            if (($p = dms_stored_path((string)$n)) !== null) {
                @unlink($p);
            }
        }
        dms_log($id, $uid, 'delete_permanent', $doc['title']);
        json_response(['success' => true]);
    }
    if ($doc['status'] === 'trashed') {
        json_response(['success' => true]);
    }
    $pdo->prepare("UPDATE documents SET status = 'trashed', trashed_at = NOW() WHERE id = ?")->execute([$id]);
    dms_log($id, $uid, 'trash');
    json_response(['success' => true]);
}

json_response(['success' => false, 'message' => 'Methode nicht erlaubt'], 405);
