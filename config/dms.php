<?php
declare(strict_types=1);

/*
 * Dokumentenablage: Rechte-Engine und Hilfsfunktionen.
 *
 * Es gibt GENAU EINE Stelle, die über Zugriff entscheidet: dms_level_sql().
 * Sie liefert einen SQL-Ausdruck, der je Dokument die Berechtigungsstufe des Nutzers berechnet.
 * Liste, Suche, Zähler, Detailabruf und Download benutzen alle denselben Ausdruck.
 *
 * Stufen: 0 kein Zugriff · 1 Ansehen · 2 Herunterladen · 3 Bearbeiten · 4 Verwalten
 * Vertraulichkeit: 1 Intern · 2 Bereich · 3 Eingeschränkt · 4 Streng vertraulich
 *
 *                       Eigent. GF  Leitung Mitgl. Anderer Admin Extern
 *   1 Intern              4     4     4      3      2      2     0
 *   2 Bereich             4     4     4      3      0      0     0
 *   3 Eingeschränkt       4     4     4      0      0      0     0
 *   4 Streng vertraulich  4     0     0      0      0      0     0
 *
 * Dazu kommen ausdrückliche Freigaben (document_acl) an Personen oder Bereiche.
 * Externe erreichen nie mehr als „Herunterladen“.
 */

const DMS_VIEW = 1;
const DMS_DOWNLOAD = 2;
const DMS_EDIT = 3;
const DMS_MANAGE = 4;

const DMS_CONF_LABELS = [1 => 'Intern', 2 => 'Bereich', 3 => 'Eingeschränkt', 4 => 'Streng vertraulich'];

/** Mitgliedschaften und Rolle des Nutzers. Mit $fresh = true neu laden (Tests, nach Änderungen). */
function dms_user_context(array $u, bool $fresh = false): array
{
    static $cache = [];
    $uid = (int)$u['id'];
    if ($fresh || !isset($cache[$uid])) {
        $s = db()->prepare(
            'SELECT dm.department_id, dm.role FROM department_members dm
             JOIN departments d ON d.id = dm.department_id AND d.is_active = 1
             WHERE dm.user_id = ?'
        );
        $s->execute([$uid]);
        $lead = [];
        $member = [];
        foreach ($s->fetchAll() as $r) {
            $member[] = (int)$r['department_id'];
            if ($r['role'] === 'lead') {
                $lead[] = (int)$r['department_id'];
            }
        }
        $external = $u['role'] === 'external';
        $cache[$uid] = [
            'uid' => $uid,
            'is_exec' => $u['role'] === 'executive',
            'is_external' => $external,
            'is_internal' => !$external,
            'is_structure_admin' => in_array($u['role'], ['executive', 'admin', 'superadmin'], true),
            // Externe sind nie Mitglied eines Bereichs (zusätzliche Absicherung)
            'lead' => $external ? [] : $lead,
            'member' => $external ? [] : $member,
        ];
    }
    return $cache[$uid];
}

function dms_ids_sql(array $ids): string
{
    return $ids ? implode(',', array_map('intval', $ids)) : '0';
}

/** SQL-Ausdruck: Berechtigungsstufe (0–4) des Nutzers für das Dokument mit dem Alias $d. */
function dms_level_sql(array $u, string $d = 'd'): string
{
    $c = dms_user_context($u);
    $uid = (int)$c['uid'];
    $lead = dms_ids_sql($c['lead']);
    $member = dms_ids_sql($c['member']);

    $parts = ["CASE WHEN $d.owner_id = $uid THEN 4 ELSE 0 END"];
    if ($c['is_exec']) {
        $parts[] = "CASE WHEN $d.confidentiality < 4 THEN 4 ELSE 0 END";
    }
    $parts[] = "CASE WHEN $d.department_id IN ($lead) AND $d.confidentiality < 4 THEN 4 ELSE 0 END";
    $parts[] = "CASE WHEN $d.department_id IN ($member) AND $d.confidentiality <= 2 THEN 3 ELSE 0 END";
    if ($c['is_internal']) {
        $parts[] = "CASE WHEN $d.confidentiality = 1 THEN 2 ELSE 0 END";
    }
    $parts[] = "COALESCE((SELECT MAX(a.level) FROM document_acl a WHERE a.document_id = $d.id
        AND (a.expires_at IS NULL OR a.expires_at >= CURDATE())
        AND ((a.principal_type = 'user' AND a.principal_id = $uid)
          OR (a.principal_type = 'department' AND a.principal_id IN ($member)))), 0)";

    $expr = 'GREATEST(' . implode(', ', $parts) . ')';
    return $c['is_external'] ? "LEAST($expr, 2)" : $expr;
}

/** WHERE-Teil: nur Dokumente, die der Nutzer sehen darf (Papierkorb nur mit „Verwalten“). */
function dms_visible_sql(array $u, string $d = 'd'): string
{
    $lvl = dms_level_sql($u, $d);
    return "(($d.status <> 'trashed' AND $lvl >= 1) OR ($d.status = 'trashed' AND $lvl >= 4))";
}

function dms_log(?int $docId, ?int $userId, string $action, ?string $detail = null): void
{
    db()->prepare('INSERT INTO document_access_log (document_id, user_id, action, detail, ip) VALUES (?, ?, ?, ?, ?)')
        ->execute([$docId, $userId, $action, $detail !== null ? mb_substr($detail, 0, 500) : null,
            substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45) ?: null]);
}

/** Dokument laden, wenn sichtbar. Sonst null (die Existenz wird nicht verraten). */
function dms_doc(PDO $pdo, array $u, int $id): ?array
{
    $s = $pdo->prepare('SELECT d.*, ' . dms_level_sql($u) . ' AS level FROM documents d WHERE d.id = ?');
    $s->execute([$id]);
    $row = $s->fetch();
    if (!$row) {
        return null;
    }
    $row['level'] = (int)$row['level'];
    if ($row['status'] === 'trashed' && $row['level'] < DMS_MANAGE) {
        $row['level'] = 0;
    }
    return $row['level'] >= DMS_VIEW ? $row : null;
}

/** Dokument mit Mindeststufe holen; sonst Fehlerantwort (404 unsichtbar, 403 zu wenig Recht) und Protokoll. */
function dms_require_doc(PDO $pdo, array $u, int $id, int $min): array
{
    $doc = dms_doc($pdo, $u, $id);
    if ($doc === null) {
        dms_log($id ?: null, (int)$u['id'], 'denied', 'kein Zugriff oder nicht vorhanden');
        json_response(['success' => false, 'message' => 'Dokument nicht gefunden'], 404);
    }
    if ($doc['level'] < $min) {
        dms_log($id, (int)$u['id'], 'denied', "Stufe {$doc['level']} < $min");
        json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
    }
    return $doc;
}

/** 'direct' = darf aktiv ablegen, 'inbox' = nur in den Eingang, null = gar nicht. */
function dms_upload_mode(array $u, int $departmentId): ?string
{
    $c = dms_user_context($u);
    if ($c['is_external']) {
        return null;
    }
    $s = db()->prepare('SELECT is_active FROM departments WHERE id = ?');
    $s->execute([$departmentId]);
    $active = $s->fetchColumn();
    if ($active === false || !(int)$active) {
        return null;
    }
    if ($c['is_exec'] || in_array($departmentId, $c['member'], true)) {
        return 'direct';
    }
    return 'inbox';
}

function dms_is_structure_admin(array $u): bool
{
    return dms_user_context($u)['is_structure_admin'];
}

function dms_is_lead_of(array $u, int $departmentId): bool
{
    return in_array($departmentId, dms_user_context($u)['lead'], true);
}

function dms_is_any_lead(array $u): bool
{
    return (bool)dms_user_context($u)['lead'];
}

// ---------------------------------------------------------------- Eingabe prüfen

function dms_clean_text(mixed $v, int $max): ?string
{
    if ($v === null) {
        return null;
    }
    $t = trim((string)$v);
    $t = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $t) ?? '';
    if ($t === '') {
        return null;
    }
    return mb_substr($t, 0, $max);
}

function dms_clean_tags(mixed $v): array
{
    if (!is_array($v)) {
        return [];
    }
    $out = [];
    foreach ($v as $t) {
        $t = mb_strtolower(trim((string)$t));
        $t = preg_replace('/[\x00-\x1F]/u', '', $t) ?? '';
        $t = mb_substr($t, 0, 60);
        if ($t !== '' && !in_array($t, $out, true)) {
            $out[] = $t;
        }
        if (count($out) >= 20) {
            break;
        }
    }
    return $out;
}

function dms_set_tags(PDO $pdo, int $docId, array $tags): void
{
    $pdo->prepare('DELETE FROM document_tags WHERE document_id = ?')->execute([$docId]);
    foreach ($tags as $name) {
        $pdo->prepare('INSERT IGNORE INTO tags (name) VALUES (?)')->execute([$name]);
        $s = $pdo->prepare('SELECT id FROM tags WHERE name = ?');
        $s->execute([$name]);
        $pdo->prepare('INSERT IGNORE INTO document_tags (document_id, tag_id) VALUES (?, ?)')->execute([$docId, (int)$s->fetchColumn()]);
    }
}

function dms_doc_tags(PDO $pdo, int $docId): array
{
    $s = $pdo->prepare('SELECT t.name FROM document_tags dt JOIN tags t ON t.id = dt.tag_id WHERE dt.document_id = ? ORDER BY t.name');
    $s->execute([$docId]);
    return $s->fetchAll(PDO::FETCH_COLUMN);
}

function dms_check_category(PDO $pdo, ?int $categoryId, ?array $u = null): ?int
{
    if (!$categoryId) {
        return null;
    }
    $s = $pdo->prepare('SELECT id, department_id FROM categories WHERE id = ? AND is_active = 1');
    $s->execute([$categoryId]);
    $c = $s->fetch();
    if (!$c) {
        json_response(['success' => false, 'message' => 'Unbekannte Kategorie'], 422);
    }
    // Bereichsspezifische Kategorien dürfen nur Mitglieder dieses Bereichs und die Verwaltung verwenden.
    if ($u !== null && $c['department_id'] !== null) {
        $ctx = dms_user_context($u);
        if (!$ctx['is_structure_admin'] && !in_array((int)$c['department_id'], $ctx['member'], true)) {
            json_response(['success' => false, 'message' => 'Unbekannte Kategorie'], 422);
        }
    }
    return $categoryId;
}

// ---------------------------------------------------------------- Dateien

/** Erlaubte Dateitypen: Endung => [kanonischer MIME-Typ, Prüfart] */
const DMS_TYPES = [
    'pdf'  => ['application/pdf', 'pdf'],
    'doc'  => ['application/msword', 'ole'],
    'xls'  => ['application/vnd.ms-excel', 'ole'],
    'ppt'  => ['application/vnd.ms-powerpoint', 'ole'],
    'msg'  => ['application/vnd.ms-outlook', 'ole'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'zip'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'zip'],
    'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'zip'],
    'odt'  => ['application/vnd.oasis.opendocument.text', 'zip'],
    'ods'  => ['application/vnd.oasis.opendocument.spreadsheet', 'zip'],
    'odp'  => ['application/vnd.oasis.opendocument.presentation', 'zip'],
    'txt'  => ['text/plain', 'text'],
    'csv'  => ['text/csv', 'text'],
    'eml'  => ['message/rfc822', 'text'],
    'rtf'  => ['application/rtf', 'rtf'],
    'jpg'  => ['image/jpeg', 'jpeg'],
    'jpeg' => ['image/jpeg', 'jpeg'],
    'png'  => ['image/png', 'png'],
    'tif'  => ['image/tiff', 'tiff'],
    'tiff' => ['image/tiff', 'tiff'],
];
const DMS_INLINE_EXT = ['pdf', 'jpg', 'jpeg', 'png'];
const DMS_BLOCKED_PARTS = ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'pl', 'py', 'cgi', 'asp', 'aspx',
    'jsp', 'exe', 'bat', 'cmd', 'sh', 'js', 'mjs', 'html', 'htm', 'xhtml', 'svg', 'dll', 'com', 'scr', 'vbs', 'jar', 'htaccess', 'ini'];

function dms_storage_dir(): string
{
    $dir = (string)(app_config()['storage_dir'] ?? (dirname(__DIR__) . '/storage'));
    return rtrim($dir, '/');
}

function dms_max_upload_bytes(): int
{
    $toBytes = function (string $v): int {
        $v = trim($v);
        $n = (int)$v;
        return match (strtolower(substr($v, -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
    };
    $cfg = (int)(app_config()['max_upload_mb'] ?? 25) * 1048576;
    $limits = [$cfg];
    foreach (['upload_max_filesize', 'post_max_size'] as $k) {
        $b = $toBytes((string)ini_get($k));
        if ($b > 0) {
            $limits[] = $b;
        }
    }
    return min($limits);
}

/** Dateiname säubern: kein Pfad, keine Steuerzeichen, begrenzte Länge. */
function dms_clean_filename(string $name): string
{
    $name = str_replace('\\', '/', $name);
    $name = basename($name);
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
    $name = trim($name);
    return mb_substr($name !== '' ? $name : 'datei', 0, 200);
}

/**
 * Prüft Name und Inhalt. Liefert [ext, mime] oder wirft eine 4xx-Antwort.
 * Es zählt nie der vom Browser gemeldete Typ.
 */
function dms_validate_file(string $tmpPath, string $origName, int $size): array
{
    $name = dms_clean_filename($origName);
    if ($name[0] === '.' || !str_contains($name, '.')) {
        json_response(['success' => false, 'message' => 'Dateiname ohne gültige Endung'], 422);
    }
    $parts = explode('.', strtolower($name));
    $ext = array_pop($parts);
    foreach ($parts as $i => $p) {
        if ($i > 0 && in_array($p, DMS_BLOCKED_PARTS, true)) {
            json_response(['success' => false, 'message' => 'Dieser Dateityp ist nicht erlaubt'], 422);
        }
    }
    if (!isset(DMS_TYPES[$ext])) {
        json_response(['success' => false, 'message' => 'Dateityp „.' . $ext . '“ ist nicht erlaubt'], 422);
    }
    if ($size <= 0) {
        json_response(['success' => false, 'message' => 'Die Datei ist leer'], 422);
    }
    if ($size > dms_max_upload_bytes()) {
        json_response(['success' => false, 'message' => 'Die Datei ist zu groß (Grenze ' . round(dms_max_upload_bytes() / 1048576) . ' MB)'], 413);
    }

    [$mime, $kind] = DMS_TYPES[$ext];
    $fh = fopen($tmpPath, 'rb');
    $head = $fh ? (string)fread($fh, 65536) : '';
    if ($fh) {
        fclose($fh);
    }
    $ok = match ($kind) {
        'pdf'  => str_contains(substr($head, 0, 1024), '%PDF-'),
        'ole'  => str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"),
        'zip'  => str_starts_with($head, "PK\x03\x04"),
        'rtf'  => str_starts_with($head, '{\\rtf'),
        'jpeg' => str_starts_with($head, "\xFF\xD8\xFF"),
        'png'  => str_starts_with($head, "\x89PNG\r\n\x1A\n"),
        'tiff' => str_starts_with($head, "II*\x00") || str_starts_with($head, "MM\x00*"),
        'text' => !str_contains(substr($head, 0, 8192), "\0"),
        default => false,
    };
    if (!$ok) {
        json_response(['success' => false, 'message' => 'Der Inhalt passt nicht zur Dateiendung'], 422);
    }
    // Zusätzliche Absicherung: kein eingebetteter PHP-Code.
    if (preg_match('/<\?(php|=)/i', $head)) {
        json_response(['success' => false, 'message' => 'Die Datei enthält unzulässigen Code'], 422);
    }
    if (in_array($kind, ['jpeg', 'png', 'tiff', 'pdf'], true) && class_exists('finfo')) {
        $real = (new finfo(FILEINFO_MIME_TYPE))->file($tmpPath) ?: '';
        $expected = ['pdf' => ['application/pdf'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'tiff' => ['image/tiff']][$kind];
        if (!in_array($real, $expected, true)) {
            json_response(['success' => false, 'message' => 'Der Inhalt passt nicht zur Dateiendung'], 422);
        }
    }
    return [$ext, $mime];
}

/** Datei im Speicher ablegen (Zufallsname, nach Jahr/Monat). Liefert den relativen Namen. */
function dms_store_file(string $tmpPath): string
{
    $sub = date('Y/m');
    $dir = dms_storage_dir() . '/' . $sub;
    if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
        error_log('IntraHT: Speicherordner nicht anlegbar: ' . $dir);
        json_response(['success' => false, 'message' => 'Speicherordner nicht beschreibbar'], 500);
    }
    $name = bin2hex(random_bytes(16));
    $target = "$dir/$name";
    // Nur von PHP selbst entgegengenommene Uploads dürfen verschoben werden.
    $moved = is_uploaded_file($tmpPath) && move_uploaded_file($tmpPath, $target);
    if (!$moved) {
        error_log('IntraHT: Datei nicht speicherbar: ' . $target);
        json_response(['success' => false, 'message' => 'Datei konnte nicht gespeichert werden'], 500);
    }
    @chmod($target, 0640);
    return "$sub/$name";
}

/** Absoluter Pfad zu einer gespeicherten Datei; verhindert Pfad-Tricks. */
function dms_stored_path(string $stored): ?string
{
    if (!preg_match('#^\d{4}/\d{2}/[a-f0-9]{32}$#', $stored)) {
        return null;
    }
    $base = realpath(dms_storage_dir());
    $path = realpath(dms_storage_dir() . '/' . $stored);
    if ($base === false || $path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) {
        return null;
    }
    return $path;
}

/** Öffentliche Darstellung eines Dokuments. */
function dms_doc_public(array $r): array
{
    return [
        'id' => (int)$r['id'],
        'title' => $r['title'],
        'description' => $r['description'] ?? null,
        'department_id' => (int)$r['department_id'],
        'category_id' => $r['category_id'] !== null ? (int)$r['category_id'] : null,
        'confidentiality' => (int)$r['confidentiality'],
        'confidentiality_label' => DMS_CONF_LABELS[(int)$r['confidentiality']] ?? '',
        'status' => $r['status'],
        'direction' => $r['direction'],
        'document_date' => $r['document_date'],
        'counterparty' => $r['counterparty'],
        'reference_no' => $r['reference_no'],
        'expires_at' => $r['expires_at'],
        'owner_id' => (int)$r['owner_id'],
        'created_at' => $r['created_at'],
        'updated_at' => $r['updated_at'] ?? null,
        'level' => (int)($r['level'] ?? 0),
    ];
}
