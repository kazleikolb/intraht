<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/dms.php';

// POST multipart/form-data: file, department_id, [title, category_id, confidentiality, direction, document_date,
//   counterparty, reference_no, expires_at, description, tags, target=inbox] oder document_id (+ comment) für eine neue Version.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['success' => false, 'message' => 'Methode nicht erlaubt'], 405);
}
$u = require_login();
$pdo = db();
$uid = (int)$u['id'];

if (dms_user_context($u)['is_external']) {
    json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
}

$file = $_FILES['file'] ?? null;
if (!$file && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0 && !$_POST) {
    // PHP verwirft den gesamten Request, wenn er post_max_size überschreitet.
    json_response(['success' => false, 'message' => 'Die Datei ist zu groß (Grenze ' . round(dms_max_upload_bytes() / 1048576) . ' MB)'], 413);
}
if (!$file || !is_array($file) || is_array($file['error'])) {
    json_response(['success' => false, 'message' => 'Keine Datei empfangen'], 400);
}
if ($file['error'] !== UPLOAD_ERR_OK) {
    $msg = match ($file['error']) {
        UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Die Datei ist zu groß (Grenze ' . round(dms_max_upload_bytes() / 1048576) . ' MB)',
        UPLOAD_ERR_PARTIAL => 'Der Upload wurde unterbrochen. Bitte erneut versuchen.',
        UPLOAD_ERR_NO_FILE => 'Keine Datei empfangen',
        default => 'Upload fehlgeschlagen',
    };
    json_response(['success' => false, 'message' => $msg], $file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE ? 413 : 400);
}
$origName = dms_clean_filename((string)$file['name']);
$tmp = (string)$file['tmp_name'];
$size = (int)$file['size'];

$text = fn(string $k, int $max) => dms_clean_text($_POST[$k] ?? null, $max);

// ------------------------------------------------------------ neue Version eines vorhandenen Dokuments
if (!empty($_POST['document_id'])) {
    $docId = (int)$_POST['document_id'];
    $doc = dms_require_doc($pdo, $u, $docId, DMS_EDIT);
    if ($doc['status'] === 'trashed') {
        json_response(['success' => false, 'message' => 'Dokument liegt im Papierkorb'], 409);
    }
    [$ext, $mime] = dms_validate_file($tmp, $origName, $size);
    $sha = hash_file('sha256', $tmp);
    $stored = dms_store_file($tmp);
    try {
        $pdo->beginTransaction();
        $v = (int)$pdo->query('SELECT COALESCE(MAX(version_no), 0) + 1 FROM document_versions WHERE document_id = ' . $docId . ' FOR UPDATE')->fetchColumn();
        $pdo->prepare('INSERT INTO document_versions (document_id, version_no, stored_name, original_name, mime, size, sha256, comment, uploaded_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$docId, $v, $stored, $origName, $mime, $size, $sha, $text('comment', 500), $uid]);
        $pdo->prepare('UPDATE documents SET updated_at = NOW() WHERE id = ?')->execute([$docId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (($p = dms_stored_path($stored)) !== null) {
            @unlink($p);
        }
        throw $e;
    }
    dms_log($docId, $uid, 'upload_version', "v$v " . $origName);
    json_response(['success' => true, 'document_id' => $docId, 'version_no' => $v], 201);
}

// ------------------------------------------------------------ neues Dokument
$deptId = (int)($_POST['department_id'] ?? 0);
$mode = dms_upload_mode($u, $deptId);
if ($mode === null) {
    dms_log(null, $uid, 'denied', "Upload in Bereich $deptId");
    json_response(['success' => false, 'message' => 'Hochladen in diesen Bereich ist nicht erlaubt'], 403);
}
[$ext, $mime] = dms_validate_file($tmp, $origName, $size);

$categoryId = dms_check_category($pdo, !empty($_POST['category_id']) ? (int)$_POST['category_id'] : null, $u);
$conf = 2;
if ($categoryId) {
    $conf = (int)$pdo->query('SELECT default_confidentiality FROM categories WHERE id = ' . $categoryId)->fetchColumn() ?: 2;
}
if (isset($_POST['confidentiality']) && $_POST['confidentiality'] !== '') {
    $c = (int)$_POST['confidentiality'];
    if ($c < 1 || $c > 4) {
        json_response(['success' => false, 'message' => 'Ungültige Vertraulichkeit'], 422);
    }
    $conf = $c;
}
$title = $text('title', 255) ?? mb_substr(pathinfo($origName, PATHINFO_FILENAME), 0, 255);
$direction = in_array($_POST['direction'] ?? '', ['in', 'out', 'internal'], true) ? $_POST['direction'] : null;
$tags = $_POST['tags'] ?? [];
if (is_string($tags)) {
    $decoded = json_decode($tags, true);
    $tags = is_array($decoded) ? $decoded : explode(',', $tags);
}
// Direkt aktiv nur mit Kategorie, Schreibrecht im Bereich und ohne ausdrückliche Bitte um „Eingang“.
$status = ($mode === 'direct' && $categoryId && ($_POST['target'] ?? '') !== 'inbox') ? 'active' : 'inbox';

$sha = hash_file('sha256', $tmp);
$stored = dms_store_file($tmp);
try {
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO documents (title, description, department_id, category_id, confidentiality, status, direction, document_date,
                       counterparty, reference_no, expires_at, owner_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$title, $text('description', 5000), $deptId, $categoryId, $conf, $status, $direction, valid_date($_POST['document_date'] ?? null),
            $text('counterparty', 255), $text('reference_no', 120), valid_date($_POST['expires_at'] ?? null), $uid, $uid]);
    $docId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO document_versions (document_id, version_no, stored_name, original_name, mime, size, sha256, uploaded_by)
                   VALUES (?, 1, ?, ?, ?, ?, ?, ?)')->execute([$docId, $stored, $origName, $mime, $size, $sha, $uid]);
    dms_set_tags($pdo, $docId, dms_clean_tags($tags));
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (($p = dms_stored_path($stored)) !== null) {
        @unlink($p);
    }
    throw $e;
}
dms_log($docId, $uid, 'upload', $origName . " ($status)");
$doc = dms_doc($pdo, $u, $docId);
json_response(['success' => true, 'document' => $doc ? dms_doc_public($doc) : ['id' => $docId]], 201);
