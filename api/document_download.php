<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/dms.php';

// GET ?id=<Dokument>&version=<Nr>&inline=1
// Einzige Stelle, über die Dateien ausgeliefert werden. Der Speicherordner ist nicht öffentlich erreichbar.
$u = require_login();
$pdo = db();
$uid = (int)$u['id'];
$id = (int)($_GET['id'] ?? 0);
$inline = !empty($_GET['inline']);

$doc = dms_doc($pdo, $u, $id);
if ($doc === null) {
    dms_log($id ?: null, $uid, 'denied', 'Download: kein Zugriff oder nicht vorhanden');
    json_response(['success' => false, 'message' => 'Dokument nicht gefunden'], 404);
}

if (!empty($_GET['version'])) {
    $s = $pdo->prepare('SELECT * FROM document_versions WHERE document_id = ? AND version_no = ?');
    $s->execute([$id, (int)$_GET['version']]);
} else {
    $s = $pdo->prepare('SELECT * FROM document_versions WHERE document_id = ? ORDER BY version_no DESC LIMIT 1');
    $s->execute([$id]);
}
$ver = $s->fetch();
if (!$ver) {
    json_response(['success' => false, 'message' => 'Datei nicht gefunden'], 404);
}

$ext = strtolower(pathinfo((string)$ver['original_name'], PATHINFO_EXTENSION));
$canInline = in_array($ext, DMS_INLINE_EXT, true);
// Ansehen (Stufe 1) erlaubt nur die Vorschau; Herunterladen braucht Stufe 2.
$needed = ($inline && $canInline) ? DMS_VIEW : DMS_DOWNLOAD;
if ($doc['level'] < $needed) {
    dms_log($id, $uid, 'denied', "Download: Stufe {$doc['level']} < $needed");
    json_response(['success' => false, 'message' => 'Keine Berechtigung zum Herunterladen'], 403);
}

$path = dms_stored_path((string)$ver['stored_name']);
if ($path === null) {
    error_log("IntraHT: Datei fehlt im Speicher: {$ver['stored_name']} (Dokument $id)");
    json_response(['success' => false, 'message' => 'Die Datei ist im Speicher nicht vorhanden'], 410);
}

dms_log($id, $uid, ($inline && $canInline) ? 'preview' : 'download', 'v' . $ver['version_no']);

$name = (string)$ver['original_name'];
$ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $name) ?: 'datei';
$disposition = ($inline && $canInline) ? 'inline' : 'attachment';

while (ob_get_level() > 0) {
    ob_end_clean();
}
header_remove('Content-Type');
header('Content-Type: ' . $ver['mime']);
header('Content-Length: ' . filesize($path));
header("Content-Disposition: $disposition; filename=\"$ascii\"; filename*=UTF-8''" . rawurlencode($name));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-cache');
if ($disposition === 'inline' && $ext !== 'pdf') {
    // Bilder: nichts ausführbar, kein Nachladen. (PDF bleibt ohne Sandbox, sonst zeigt der Browser seinen Viewer nicht.)
    header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; sandbox");
}
$fh = fopen($path, 'rb');
while ($fh && !feof($fh)) {
    echo fread($fh, 1048576);
    flush();
}
if ($fh) {
    fclose($fh);
}
exit;
