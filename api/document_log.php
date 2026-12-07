<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/dms.php';

// Protokoll der Dokumentenablage.
//  - mit document_id: nur mit „Verwalten“ auf dem Dokument
//  - ohne: GF alles · Bereichsleitung die Dokumente der eigenen Bereiche · Admin nur Zugriffsverweigerungen (ohne Titel) · sonst nur eigene Einträge
$u = require_login();
$pdo = db();
$ctx = dms_user_context($u);
$uid = (int)$u['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['success' => false, 'message' => 'Methode nicht erlaubt'], 405);
}

$where = [];
$params = [];
$showTitle = true;
$docId = (int)($_GET['document_id'] ?? 0);

if ($docId) {
    dms_require_doc($pdo, $u, $docId, DMS_MANAGE);
    $where[] = 'l.document_id = ?';
    $params[] = $docId;
} elseif ($ctx['is_exec']) {
    // alles
} elseif ($ctx['lead']) {
    $where[] = '(l.user_id = ' . $uid . ' OR doc.department_id IN (' . dms_ids_sql($ctx['lead']) . '))';
} elseif ($ctx['is_structure_admin']) {
    $where[] = "l.action = 'denied'";
    $showTitle = false;
} else {
    $where[] = 'l.user_id = ' . $uid;
}
if (!empty($_GET['action'])) {
    $where[] = 'l.action = ?';
    $params[] = (string)$_GET['action'];
}
$limit = max(1, min(200, (int)($_GET['limit'] ?? 50)));
$offset = max(0, (int)($_GET['offset'] ?? 0));
$w = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$s = $pdo->prepare(
    "SELECT l.id, l.created_at, l.action, l.detail, l.document_id,
            COALESCE(NULLIF(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), ''), u.email) AS user_name,
            doc.title AS document_title
     FROM document_access_log l
     LEFT JOIN users u ON u.id = l.user_id
     LEFT JOIN documents doc ON doc.id = l.document_id
     $w ORDER BY l.id DESC LIMIT $limit OFFSET $offset"
);
$s->execute($params);
$rows = array_map(function (array $r) use ($showTitle): array {
    return [
        'id' => (int)$r['id'], 'created_at' => $r['created_at'], 'action' => $r['action'],
        'detail' => $showTitle ? $r['detail'] : null,
        'user_name' => $r['user_name'], 'document_id' => $showTitle ? $r['document_id'] : null,
        'document_title' => $showTitle ? $r['document_title'] : null,
    ];
}, $s->fetchAll());
json_response(['success' => true, 'log' => $rows]);
