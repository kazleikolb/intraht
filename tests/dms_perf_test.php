<?php
declare(strict_types=1);

/*
 * Leistungstest: 5.000 Dokumente anlegen und Liste/Suche/Facetten messen.
 * Voraussetzung: dms_http_test.php lief zuvor (Testnutzer und Bereiche vorhanden). INTRAHT_TEST=1, BASE=…
 */
if (getenv('INTRAHT_TEST') !== '1') { fwrite(STDERR, "Abbruch: INTRAHT_TEST=1 setzen.\n"); exit(2); }
require_once __DIR__ . '/../config/app.php';
$BASE = rtrim((string)(getenv('BASE') ?: 'http://127.0.0.1:8097'), '/');
$MAX = (float)(getenv('PERF_MAX') ?: 0.5);
$N = (int)(getenv('PERF_DOCS') ?: 5000);
$pdo = db();

$owner = (int)$pdo->query("SELECT id FROM users WHERE email = 'member@httptest.local'")->fetchColumn();
$deps = $pdo->query('SELECT id FROM departments')->fetchAll(PDO::FETCH_COLUMN);
$cats = $pdo->query('SELECT id FROM categories')->fetchAll(PDO::FETCH_COLUMN);
if (!$owner || !$deps || !$cats) { fwrite(STDERR, "Testdaten fehlen: erst tests/dms_http_test.php ausführen\n"); exit(3); }

$pdo->beginTransaction();
$ins = $pdo->prepare('INSERT INTO documents (title, description, department_id, category_id, confidentiality, status, direction, document_date, counterparty, reference_no, owner_id, created_by)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
$ver = $pdo->prepare("INSERT INTO document_versions (document_id, version_no, stored_name, original_name, mime, size, sha256, uploaded_by) VALUES (?, 1, ?, ?, 'application/pdf', 1000, ?, ?)");
$tag = $pdo->prepare('INSERT IGNORE INTO tags (name) VALUES (?)');
for ($i = 1; $i <= $N; $i++) {
    $ins->execute(["Perf-Dokument $i Vertrag Lieferant", 'Beschreibung zu Dokument ' . $i, $deps[$i % count($deps)], $cats[$i % count($cats)],
        1 + ($i % 4), $i % 10 === 0 ? 'inbox' : 'active', ['in', 'out', 'internal'][$i % 3], date('Y-m-d', strtotime('-' . ($i % 900) . ' days')),
        'Firma ' . ($i % 200), 'REF-' . $i, $owner, $owner]);
    $id = (int)$pdo->lastInsertId();
    $ver->execute([$id, '2026/01/' . bin2hex(random_bytes(16)), "datei-$i.pdf", hash('sha256', (string)$i), $owner]);
    if ($i % 5 === 0) {
        $tag->execute(['tag' . ($i % 40)]);
        $pdo->exec("INSERT IGNORE INTO document_tags (document_id, tag_id) SELECT $id, id FROM tags WHERE name = 'tag" . ($i % 40) . "'");
    }
}
$pdo->commit();
$pdo->exec('ANALYZE TABLE documents, document_versions, document_tags, document_acl');

function login(string $base, string $email): string
{
    $jar = sys_get_temp_dir() . '/perf_' . md5($email) . '.jar';
    @unlink($jar);
    $ch = curl_init("$base/api/login.php");
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['email' => $email, 'password' => 'Test-Passwort-2026!']),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_COOKIEJAR => $jar, CURLOPT_RETURNTRANSFER => true]);
    curl_exec($ch);
    return $jar;
}
function timed(string $base, string $jar, string $path): array
{
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [CURLOPT_COOKIEFILE => $jar, CURLOPT_RETURNTRANSFER => true]);
    $t = microtime(true);
    $raw = (string)curl_exec($ch);
    return [microtime(true) - $t, json_decode($raw, true)];
}

$fails = 0;
echo "$N Dokumente, Grenze " . $MAX . " s\n";
foreach (['gf@httptest.local' => 'GF', 'member@httptest.local' => 'Mitglied', 'other@httptest.local' => 'Fremder'] as $email => $label) {
    $jar = login($BASE, $email);
    foreach ([
        'Liste + Facetten' => '/api/documents.php?facets=1',
        'Volltextsuche' => '/api/documents.php?q=lieferant+firma+42&facets=1',
        'Filter Kategorie+Bereich' => '/api/documents.php?category_id=' . $cats[0] . '&department_id=' . $deps[0] . '&facets=1',
        'Fristen/Tag/Datum' => '/api/documents.php?tag=tag5&date_from=2025-01-01&sort=date_desc',
        'Seite 20' => '/api/documents.php?offset=500&limit=25',
    ] as $name => $path) {
        [$sec, $j] = timed($BASE, $jar, $path);
        $ok = isset($j['total']) && $sec <= $MAX;
        printf("  %-9s %-26s %.3fs  Treffer %-5s %s\n", $label, $name, $sec, $j['total'] ?? '?', $ok ? 'ok' : 'ZU LANGSAM');
        if (!$ok) { $fails++; }
    }
}
echo $fails ? "$fails Messungen über der Grenze\n" : "Alle Messungen innerhalb der Grenze\n";
exit($fails ? 1 : 0);
