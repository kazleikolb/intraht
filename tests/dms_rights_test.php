<?php
declare(strict_types=1);

/*
 * Rechte-Matrix der Dokumentenablage gegen eine echte Datenbank.
 * ACHTUNG: leert die Dokument-Tabellen. Nur mit INTRAHT_TEST=1 und einer Test-Datenbank ausführen.
 *   INTRAHT_TEST=1 INTRAHT_DB_HOST=… INTRAHT_DB_NAME=… INTRAHT_DB_USER=… INTRAHT_DB_PASS=… php tests/dms_rights_test.php
 */
if (getenv('INTRAHT_TEST') !== '1') {
    fwrite(STDERR, "Abbruch: INTRAHT_TEST=1 setzen. Der Test leert Tabellen und gehört nicht auf eine Echt-Datenbank.\n");
    exit(2);
}
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/dms.php';

$pdo = db();
$fails = 0;
$checks = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fails, $checks;
    $checks++;
    if (!$ok) {
        $fails++;
        echo "FEHLER: $name $extra\n";
    }
}

// ------------------------------------------------------------------ Testdaten
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['document_access_log', 'document_acl', 'document_tags', 'tags', 'document_versions', 'documents', 'categories',
    'department_members', 'departments'] as $t) {
    $pdo->exec("DELETE FROM $t");
}
$pdo->exec("DELETE FROM users WHERE email LIKE '%@dmstest.local'");
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

function mkuser(PDO $pdo, string $key, string $role): array
{
    $rid = (int)$pdo->query("SELECT id FROM roles WHERE name = " . $pdo->quote($role))->fetchColumn();
    $pdo->prepare('INSERT INTO users (role_id, email, first_name, last_name, is_active) VALUES (?, ?, ?, ?, 1)')
        ->execute([$rid, "$key@dmstest.local", $key, 'Test']);
    return ['id' => (int)$pdo->lastInsertId(), 'role' => $role, 'key' => $key];
}
$U = [
    'exec' => mkuser($pdo, 'exec', 'executive'),
    'admin' => mkuser($pdo, 'admin', 'admin'),
    'super' => mkuser($pdo, 'super', 'superadmin'),
    'owner' => mkuser($pdo, 'owner', 'employee'),
    'lead' => mkuser($pdo, 'lead', 'employee'),
    'member' => mkuser($pdo, 'member', 'employee'),
    'memberB' => mkuser($pdo, 'memberB', 'employee'),
    'other' => mkuser($pdo, 'other', 'employee'),
    'ext' => mkuser($pdo, 'ext', 'external'),
];
$pdo->exec("INSERT INTO departments (id, name) VALUES (1, 'A'), (2, 'B')");
$pdo->exec("INSERT INTO departments (id, name, is_active) VALUES (3, 'Inaktiv', 0)");
$mem = $pdo->prepare('INSERT INTO department_members (department_id, user_id, role) VALUES (?, ?, ?)');
$mem->execute([1, $U['owner']['id'], 'member']);
$mem->execute([1, $U['lead']['id'], 'lead']);
$mem->execute([1, $U['member']['id'], 'member']);
$mem->execute([2, $U['memberB']['id'], 'member']);
// Ein Externer wird fälschlich als Mitglied eingetragen: darf trotzdem nichts erben.
$mem->execute([1, $U['ext']['id'], 'member']);

function mkdoc(PDO $pdo, int $dept, int $conf, int $owner, string $status = 'active'): int
{
    $pdo->prepare('INSERT INTO documents (title, department_id, confidentiality, status, owner_id, created_by) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute(["Dok S$conf $status", $dept, $conf, $status, $owner, $owner]);
    return (int)$pdo->lastInsertId();
}
$D = [];
foreach ([1, 2, 3, 4] as $s) {
    $D[$s] = mkdoc($pdo, 1, $s, $U['owner']['id']);
}

// ------------------------------------------------------------------ Erwartung (unabhängig von dms.php notiert)
$M = [
    1 => ['owner' => 4, 'exec' => 4, 'lead' => 4, 'member' => 3, 'other' => 2, 'admin' => 2, 'ext' => 0],
    2 => ['owner' => 4, 'exec' => 4, 'lead' => 4, 'member' => 3, 'other' => 0, 'admin' => 0, 'ext' => 0],
    3 => ['owner' => 4, 'exec' => 4, 'lead' => 4, 'member' => 0, 'other' => 0, 'admin' => 0, 'ext' => 0],
    4 => ['owner' => 4, 'exec' => 0, 'lead' => 0, 'member' => 0, 'other' => 0, 'admin' => 0, 'ext' => 0],
];
$types = [   // welche Spalten gelten für wen (Dokumente liegen in Bereich A)
    'exec' => ['exec'], 'admin' => ['admin'], 'super' => ['admin'], 'owner' => ['owner', 'member'], 'lead' => ['lead', 'member'],
    'member' => ['member'], 'memberB' => ['other'], 'other' => ['other'], 'ext' => ['ext'],
];
function expected(array $M, array $types, string $who, int $stufe): int
{
    $best = 0;
    foreach ($types[$who] as $t) {
        $best = max($best, $M[$stufe][$t]);
    }
    return $best;
}
function level_of(PDO $pdo, array $user, int $docId): int
{
    dms_user_context($user, true);
    $d = dms_doc($pdo, $user, $docId);
    return $d ? $d['level'] : 0;
}
function visible_ids(PDO $pdo, array $user): array
{
    dms_user_context($user, true);
    $ids = $pdo->query('SELECT d.id FROM documents d WHERE ' . dms_visible_sql($user))->fetchAll(PDO::FETCH_COLUMN);
    sort($ids);
    return array_map('intval', $ids);
}

// ------------------------------------------------------------------ 1. Matrix: Stufe x Person
foreach ($U as $who => $user) {
    foreach ([1, 2, 3, 4] as $s) {
        $want = expected($M, $types, $who, $s);
        $got = level_of($pdo, $user, $D[$s]);
        check("Matrix $who auf Stufe $s", $got === $want, "erwartet $want, erhalten $got");
    }
    $wantIds = [];
    foreach ([1, 2, 3, 4] as $s) {
        if (expected($M, $types, $who, $s) >= 1) {
            $wantIds[] = $D[$s];
        }
    }
    sort($wantIds);
    check("Liste für $who enthält genau die sichtbaren Dokumente", visible_ids($pdo, $U[$who]) === $wantIds,
        'erwartet ' . json_encode($wantIds) . ' erhalten ' . json_encode(visible_ids($pdo, $U[$who])));
}

// ------------------------------------------------------------------ 2. Einzelfreigaben
$acl = $pdo->prepare('INSERT INTO document_acl (document_id, principal_type, principal_id, level, expires_at, granted_by) VALUES (?, ?, ?, ?, ?, ?)');
$gb = $U['exec']['id'];
$acl->execute([$D[4], 'user', $U['other']['id'], 2, null, $gb]);
check('Freigabe an Person öffnet Stufe 4', level_of($pdo, $U['other'], $D[4]) === 2);
check('andere Personen bleiben ausgesperrt (Stufe 4)', level_of($pdo, $U['member'], $D[4]) === 0 && level_of($pdo, $U['memberB'], $D[4]) === 0);

$acl->execute([$D[3], 'department', 2, 3, null, $gb]);
check('Freigabe an Bereich B gilt für dessen Mitglieder', level_of($pdo, $U['memberB'], $D[3]) === 3);
check('Freigabe an Bereich B gilt nicht für Fremde', level_of($pdo, $U['other'], $D[3]) === 0);

$acl->execute([$D[2], 'user', $U['other']['id'], 3, date('Y-m-d', strtotime('-1 day')), $gb]);
check('abgelaufene Freigabe wirkt nicht', level_of($pdo, $U['other'], $D[2]) === 0);
$pdo->prepare('UPDATE document_acl SET expires_at = ? WHERE document_id = ? AND principal_id = ?')
    ->execute([date('Y-m-d', strtotime('+3 days')), $D[2], $U['other']['id']]);
check('befristete Freigabe wirkt bis zum Ablauf', level_of($pdo, $U['other'], $D[2]) === 3);

$acl->execute([$D[2], 'user', $U['ext']['id'], 4, date('Y-m-d', strtotime('+5 days')), $gb]);
check('Externe bleiben auf „Herunterladen“ begrenzt', level_of($pdo, $U['ext'], $D[2]) === 2);
check('Extern ohne Freigabe: Stufe 1 bleibt gesperrt', level_of($pdo, $U['ext'], $D[1]) === 0);

$acl->execute([$D[2], 'user', $U['member']['id'], 1, null, $gb]);
check('niedrige Freigabe senkt vorhandene Rechte nicht', level_of($pdo, $U['member'], $D[2]) === 3);

$acl->execute([$D[4], 'user', $U['exec']['id'], 1, null, $gb]);
check('GF kann bei Stufe 4 nur per ausdrücklicher Freigabe zugreifen', level_of($pdo, $U['exec'], $D[4]) === 1);
check('Leitung hat bei Stufe 4 ohne Freigabe nichts', level_of($pdo, $U['lead'], $D[4]) === 0);

// ------------------------------------------------------------------ 3. Papierkorb
$T = mkdoc($pdo, 1, 2, $U['owner']['id'], 'trashed');
check('Papierkorb: Eigentümer (Verwalten) sieht es', level_of($pdo, $U['owner'], $T) === 4);
check('Papierkorb: GF sieht es', level_of($pdo, $U['exec'], $T) === 4);
check('Papierkorb: Mitglied (nur Bearbeiten) sieht es nicht', level_of($pdo, $U['member'], $T) === 0);
check('Papierkorb: Liste verbirgt es für Mitglied', !in_array($T, visible_ids($pdo, $U['member']), true));

// ------------------------------------------------------------------ 4. Hochladen
$mode = fn(string $who, int $dept) => (function () use ($U, $who, $dept, $pdo) { dms_user_context($U[$who], true); return dms_upload_mode($U[$who], $dept); })();
check('Upload: GF überall direkt', $mode('exec', 1) === 'direct' && $mode('exec', 2) === 'direct');
check('Upload: Mitglied direkt im eigenen Bereich', $mode('member', 1) === 'direct');
check('Upload: Mitglied nur in den Eingang fremder Bereiche', $mode('member', 2) === 'inbox');
check('Upload: Mitarbeiter ohne Bereich nur Eingang', $mode('other', 1) === 'inbox');
check('Upload: Admin nur Eingang', $mode('admin', 1) === 'inbox');
check('Upload: Extern nie', $mode('ext', 1) === null);
check('Upload: inaktiver Bereich nie', $mode('exec', 3) === null);
check('Upload: unbekannter Bereich nie', $mode('exec', 999) === null);

// ------------------------------------------------------------------ 5. Struktur-Hilfen
check('Strukturrechte: GF/Admin/Superadmin', dms_is_structure_admin($U['exec']) && dms_is_structure_admin($U['admin']) && dms_is_structure_admin($U['super']));
check('Strukturrechte: Mitarbeiter nicht', !dms_is_structure_admin($U['lead']) && !dms_is_structure_admin($U['member']));
check('Leitung erkennbar', dms_is_lead_of($U['lead'], 1) && !dms_is_lead_of($U['lead'], 2) && !dms_is_lead_of($U['member'], 1));

echo "$checks Prüfungen, $fails Fehler\n";
exit($fails ? 1 : 0);
