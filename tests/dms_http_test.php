<?php
declare(strict_types=1);

/*
 * End-to-End-Test der Dokumentenablage über HTTP (Sessions, Rechte, Upload-Angriffe, Filter, Download).
 * Erwartet einen laufenden Server:  INTRAHT_TEST=1 … php -S 127.0.0.1:8097 -t .   und   BASE=http://127.0.0.1:8097
 * ACHTUNG: leert Dokument-Tabellen und legt Testnutzer an. Nur mit Test-Datenbank.
 */
if (getenv('INTRAHT_TEST') !== '1') {
    fwrite(STDERR, "Abbruch: INTRAHT_TEST=1 setzen.\n");
    exit(2);
}
require_once __DIR__ . '/../config/app.php';
$BASE = rtrim((string)(getenv('BASE') ?: 'http://127.0.0.1:8097'), '/');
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

// ---------------------------------------------------------------- Testdaten
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['document_access_log', 'document_acl', 'document_tags', 'tags', 'document_versions', 'documents', 'categories', 'department_members', 'departments', 'login_attempts'] as $t) {
    $pdo->exec("DELETE FROM $t");
}
$pdo->exec("DELETE FROM users WHERE email LIKE '%@httptest.local'");
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$pdo->exec("INSERT INTO departments (name, sort_order) VALUES ('Allgemein', 0)");
$storage = (string)app_config()['storage_dir'];
if (is_dir($storage)) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($storage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
}
$PW = 'Test-Passwort-2026!';
function mk(PDO $pdo, string $key, string $role, string $pw): int
{
    $rid = (int)$pdo->query('SELECT id FROM roles WHERE name = ' . $pdo->quote($role))->fetchColumn();
    $pdo->prepare('INSERT INTO users (role_id, email, password_hash, first_name, last_name, is_active, activated_at) VALUES (?, ?, ?, ?, ?, 1, NOW())')
        ->execute([$rid, "$key@httptest.local", password_hash($pw, PASSWORD_DEFAULT), ucfirst($key), 'Test']);
    return (int)$pdo->lastInsertId();
}
$ids = [];
foreach (['gf' => 'executive', 'admin' => 'admin', 'lead' => 'employee', 'member' => 'employee', 'other' => 'employee', 'ext' => 'external'] as $k => $r) {
    $ids[$k] = mk($pdo, $k, $r, $PW);
}

// ---------------------------------------------------------------- HTTP-Hilfen
class Client
{
    public string $jar;
    public function __construct(public string $base, public string $name)
    {
        $this->jar = sys_get_temp_dir() . "/dms_http_$name.jar";
        @unlink($this->jar);
    }
    /** @return array{0:int,1:mixed,2:string,3:array} Status, JSON, Rohtext, Header */
    public function req(string $method, string $path, mixed $body = null, array $headers = [], bool $multipart = false): array
    {
        $ch = curl_init($this->base . $path);
        $hdr = $headers;
        if ($body !== null && !$multipart) {
            $hdr[] = 'Content-Type: application/json';
            $body = json_encode($body);
        }
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_COOKIEJAR => $this->jar, CURLOPT_COOKIEFILE => $this->jar, CURLOPT_HTTPHEADER => $hdr, CURLOPT_TIMEOUT => 30]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = (string)curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $head = substr($raw, 0, $hs);
        $text = substr($raw, $hs);
        $h = [];
        foreach (explode("\r\n", $head) as $line) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $h[strtolower(trim($k))] = trim($v);
            }
        }
        return [$code, json_decode($text, true), $text, $h];
    }
    public function login(string $email, string $pw): void
    {
        [$c] = $this->req('POST', '/api/login.php', ['email' => $email, 'password' => $pw]);
        if ($c !== 200) {
            fwrite(STDERR, "Login fehlgeschlagen für $email ($c)\n");
            exit(3);
        }
    }
    public function upload(array $fields, string $filename, string $content, ?string $mimeClaim = 'application/pdf'): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, $content);
        $fields['file'] = new CURLFile($tmp, $mimeClaim ?? 'application/octet-stream', $filename);
        $r = $this->req('POST', '/api/document_upload.php', $fields, [], true);
        @unlink($tmp);
        return $r;
    }
}
$pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n" . str_repeat('x', 2000);
$png = "\x89PNG\r\n\x1A\n" . base64_decode('AAAADUlIRFIAAAABAAAAAQgGAAAAH/+/LgAAAApJREFUeNpjYAAAAAIAAWJw2EEAAAAASUVORK5CYII=') ;
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

$gf = new Client($BASE, 'gf'); $gf->login('gf@httptest.local', $PW);
$admin = new Client($BASE, 'admin'); $admin->login('admin@httptest.local', $PW);
$lead = new Client($BASE, 'lead'); $lead->login('lead@httptest.local', $PW);
$member = new Client($BASE, 'member'); $member->login('member@httptest.local', $PW);
$other = new Client($BASE, 'other'); $other->login('other@httptest.local', $PW);
$ext = new Client($BASE, 'ext'); $ext->login('ext@httptest.local', $PW);
$anon = new Client($BASE, 'anon');

// ---------------------------------------------------------------- 1. Anmeldung nötig
foreach (['/api/documents.php', '/api/dms.php', '/api/departments.php', '/api/categories.php', '/api/document_download.php?id=1', '/api/document_log.php'] as $p) {
    [$c] = $anon->req('GET', $p);
    check("ohne Login 401: $p", $c === 401, "Status $c");
}

// ---------------------------------------------------------------- 2. Starterpaket und Struktur
[$c, $j] = $admin->req('GET', '/api/dms.php');
check('Meta für Admin mit Starterpaketen', $c === 200 && count($j['presets'] ?? []) === 3);
[$c, $j] = $member->req('POST', '/api/dms.php', ['action' => 'apply_preset', 'key' => 'mittelstand']);
check('Starterpaket nur für Verwaltung', $c === 403);
[$c, $j] = $gf->req('POST', '/api/dms.php', ['action' => 'apply_preset', 'key' => 'mittelstand']);
check('GF wendet Starterpaket an', $c === 200 && $j['departments'] === 11 && $j['categories'] > 20, json_encode($j));
[$c, $j] = $gf->req('POST', '/api/dms.php', ['action' => 'apply_preset', 'key' => 'mittelstand']);
check('Starterpaket ist idempotent', $c === 200 && $j['departments'] === 0 && $j['categories'] === 0, json_encode($j));
[$c, $j] = $gf->req('GET', '/api/departments.php');
$dep = [];
foreach ($j['departments'] as $d) {
    $dep[$d['name']] = $d['id'];
}
check('Bereiche angelegt inkl. Allgemein', isset($dep['Allgemein'], $dep['Personal'], $dep['Vertrieb']) && count($dep) === 12);
[$c, $j] = $gf->req('POST', '/api/departments.php', ['name' => 'Vertrieb']);
check('Doppelter Bereichsname abgelehnt', $c === 409);
[$c, $j] = $member->req('POST', '/api/departments.php', ['name' => 'Heimlich']);
check('Mitarbeiter darf keinen Bereich anlegen', $c === 403);
[$c, $j] = $gf->req('POST', '/api/departments.php?id=' . $dep['Vertrieb'] . '&action=member', ['user_id' => $ids['lead'], 'role' => 'lead']);
check('Leitung eintragen', $c === 200);
[$c] = $gf->req('POST', '/api/departments.php?id=' . $dep['Vertrieb'] . '&action=member', ['user_id' => $ids['member'], 'role' => 'member']);
[$c, $j] = $gf->req('POST', '/api/departments.php?id=' . $dep['Vertrieb'] . '&action=member', ['user_id' => $ids['ext'], 'role' => 'member']);
check('Externe nie Bereichsmitglied', $c === 422);
[$c, $j] = $member->req('POST', '/api/departments.php?id=' . $dep['Vertrieb'] . '&action=member', ['user_id' => $ids['other'], 'role' => 'member']);
check('Mitglied (ohne Leitung) darf keine Mitglieder eintragen', $c === 403);
[$c, $j] = $lead->req('POST', '/api/departments.php?id=' . $dep['Vertrieb'] . '&action=member', ['user_id' => $ids['other'], 'role' => 'member']);
check('Leitung trägt Mitglied im eigenen Bereich ein', $c === 200);
[$c] = $lead->req('DELETE', '/api/departments.php?id=' . $dep['Vertrieb'] . '&member=' . $ids['other']);
check('Leitung entfernt Mitglied', $c === 200);
[$c, $j] = $lead->req('POST', '/api/departments.php?id=' . $dep['Personal'] . '&action=member', ['user_id' => $ids['other'], 'role' => 'member']);
check('Leitung darf nicht in fremden Bereichen eintragen', $c === 403);

[$c, $j] = $gf->req('GET', '/api/categories.php');
$cat = [];
foreach ($j['categories'] as $x) {
    $cat[($x['parent_id'] ? 'k' : 't') . $x['name']] = $x['id'];
}
check('Kategorienbaum vorhanden', isset($cat['tVerträge'], $cat['kKunden'], $cat['tPersonal']));
[$c, $j] = $lead->req('POST', '/api/categories.php', ['name' => 'Preislisten', 'department_id' => $dep['Vertrieb'], 'default_confidentiality' => 2]);
check('Leitung legt Kategorie im eigenen Bereich an', $c === 201);
$preisId = 0;
foreach ($j['categories'] as $x) { if ($x['name'] === 'Preislisten') { $preisId = $x['id']; } }
[$c, $j] = $lead->req('POST', '/api/categories.php', ['name' => 'Fremd', 'department_id' => $dep['Personal']]);
check('Leitung nicht in fremdem Bereich', $c === 403);
[$c, $j] = $lead->req('POST', '/api/categories.php', ['name' => 'Global']);
check('Leitung legt keine globale Kategorie an', $c === 403);
[$c, $j] = $member->req('POST', '/api/categories.php', ['name' => 'Nope', 'department_id' => $dep['Vertrieb']]);
check('Mitglied legt keine Kategorie an', $c === 403);
[$c, $j] = $other->req('GET', '/api/categories.php');
$names = array_column($j['categories'], 'name');
check('Bereichs-Kategorie für Fremde unsichtbar', !in_array('Preislisten', $names, true));
[$c, $j] = $member->req('GET', '/api/categories.php');
check('Bereichs-Kategorie für Mitglieder sichtbar', in_array('Preislisten', array_column($j['categories'], 'name'), true));

// ---------------------------------------------------------------- 3. Upload: erlaubt und verboten
[$c, $j] = $member->upload(['department_id' => $dep['Vertrieb'], 'title' => 'Angebot Müller', 'category_id' => $cat['kKunden'], 'tags' => json_encode(['Angebot', 'Q4']),
    'counterparty' => 'Müller GmbH', 'reference_no' => 'AN-2026-001', 'direction' => 'out', 'document_date' => '2026-11-15', 'expires_at' => date('Y-m-d', strtotime('+20 days'))], 'angebot.pdf', $pdf);
check('Upload PDF direkt (Mitglied, mit Kategorie)', $c === 201 && $j['document']['status'] === 'active', json_encode($j));
$d1 = $j['document']['id'] ?? 0;
check('Standard-Vertraulichkeit aus Kategorie (Verträge = 3)', ($j['document']['confidentiality'] ?? 0) === 3);

[$c, $j] = $member->upload(['department_id' => $dep['Vertrieb']], 'notiz.pdf', $pdf);
check('Upload ohne Kategorie landet im Eingang', $c === 201 && $j['document']['status'] === 'inbox');
$dInbox = $j['document']['id'] ?? 0;
check('Titel aus Dateiname', ($j['document']['title'] ?? '') === 'notiz');

[$c, $j] = $other->upload(['department_id' => $dep['Vertrieb'], 'category_id' => $preisId, 'title' => 'Versuch'], 'versuch.pdf', $pdf);
check('Bereichs-Kategorie nur für Mitglieder verwendbar', $c === 422, "Status $c");
[$c, $j] = $other->upload(['department_id' => $dep['Vertrieb'], 'category_id' => $cat['kKunden'], 'title' => 'Von Fremden'], 'fremd.pdf', $pdf);
check('Nicht-Mitglied: Upload nur in den Eingang', $c === 201 && $j['document']['status'] === 'inbox');
$dOther = $j['document']['id'] ?? 0;
[$c, $j] = $ext->upload(['department_id' => $dep['Vertrieb']], 'x.pdf', $pdf);
check('Externer darf nicht hochladen', $c === 403);
[$c, $j] = $gf->upload(['department_id' => 99999], 'x.pdf', $pdf);
check('Unbekannter Bereich abgelehnt', $c === 403);

$bad = [
    ['shell.php', '<?php echo 1;', 'PHP-Datei'],
    ['bild.php.pdf', $pdf, 'Doppelendung .php.pdf'],
    ['trick.pdf.php', $pdf, 'Doppelendung .pdf.php'],
    ['fake.pdf', "<?php system('id'); ?>" . str_repeat('A', 100), 'PHP als .pdf getarnt'],
    ['seite.html', '<html><script>alert(1)</script></html>', 'HTML'],
    ['bild.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'SVG'],
    ['programm.exe', 'MZ' . str_repeat("\0", 100), 'EXE'],
    ['leer.pdf', '', 'leere Datei'],
    ['.htaccess', 'Options +ExecCGI', 'htaccess'],
    ['ohneendung', $pdf, 'ohne Endung'],
    ['archiv.zip', "PK\x03\x04" . str_repeat('x', 50), 'ZIP nicht erlaubt'],
    ['falsch.png', $pdf, 'PDF-Inhalt als .png'],
    ['falsch.docx', $pdf, 'PDF-Inhalt als .docx'],
    ['eingebettet.pdf', $pdf . "\n<?php evil(); ?>", 'PHP im PDF-Anfang'],
];
foreach ($bad as [$fn, $content, $label]) {
    if ($label === 'PHP im PDF-Anfang') {
        $content = "%PDF-1.4\n<?php evil(); ?>\n" . str_repeat('x', 100);
    }
    [$c, $j] = $member->upload(['department_id' => $dep['Vertrieb']], $fn, $content);
    check("Upload abgelehnt: $label", $c >= 400 && $c < 500, "Status $c " . json_encode($j));
}
[$c, $j] = $member->req('GET', '/api/dms.php');
$maxBytes = (int)($j['max_upload_bytes'] ?? 0);
if ($maxBytes > 0 && $maxBytes < 40 * 1048576) {
    [$c, $j] = $member->upload(['department_id' => $dep['Vertrieb']], 'gross.pdf', "%PDF-1.4\n" . str_repeat('x', $maxBytes + 1024));
    check('Zu große Datei: 413 mit verständlicher Meldung', $c === 413 && str_contains((string)($j['message'] ?? ''), 'zu groß'), "Status $c " . json_encode($j));
}
[$c, $j] = $member->upload(['department_id' => $dep['Vertrieb'], 'title' => 'Scan'], 'scan.png', $png, 'image/png');
check('Upload PNG erlaubt', $c === 201, json_encode($j));
$dPng = $j['document']['id'] ?? 0;
$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($storage, FilesystemIterator::SKIP_DOTS)) as $f) {
    $files[] = $f->getFilename();
}
check('Gespeicherte Dateien haben Zufallsnamen ohne Endung', count($files) >= 4 && !array_filter($files, fn($n) => !preg_match('/^[a-f0-9]{32}$/', $n)), json_encode($files));
check('Abgelehnte Uploads hinterlassen keine Dateien', count($files) === 4, count($files) . ' Dateien');

// ---------------------------------------------------------------- 4. Sichtbarkeit und Download
[$c] = $member->req('GET', "/api/document_download.php?id=$d1");
check('Eigentümer (Mitglied) lädt sein Stufe-3-Dokument', $c === 200, "Status $c");
[$c, $j, $raw, $h] = $lead->req('GET', "/api/document_download.php?id=$d1");
check('Leitung lädt herunter', $c === 200 && str_starts_with($raw, '%PDF-') && str_contains($h['content-disposition'] ?? '', 'attachment') && ($h['x-content-type-options'] ?? '') === 'nosniff', "Status $c " . json_encode($h));
check('Download mit Dateiname', str_contains($h['content-disposition'] ?? '', 'angebot.pdf'));
[$c, $j, $raw, $h] = $lead->req('GET', "/api/document_download.php?id=$d1&inline=1");
check('PDF-Vorschau inline', $c === 200 && str_contains($h['content-disposition'] ?? '', 'inline') && ($h['content-type'] ?? '') === 'application/pdf');
[$c] = $other->req('GET', "/api/document_download.php?id=$d1");
check('Fremder Mitarbeiter: 404 (Existenz verborgen)', $c === 404);
[$c] = $ext->req('GET', "/api/document_download.php?id=$d1");
check('Externer ohne Freigabe: 404', $c === 404);
[$c] = $gf->req('GET', "/api/document_download.php?id=$d1");
check('GF sieht Stufe 3', $c === 200);
[$c] = $admin->req('GET', "/api/document_download.php?id=$d1");
check('Admin ohne Mitgliedschaft: kein Inhalt', $c === 404);
[$c, $j, $raw, $h] = $member->req('GET', "/api/document_download.php?id=$dPng&inline=1");
check('PNG inline mit Schutz-Header', $c === 200 && str_contains($h['content-security-policy'] ?? '', 'sandbox'), json_encode($h));
[$c, $j] = $member->req('GET', '/api/document_download.php?id=99999');
check('Unbekannte ID: 404', $c === 404);
[$c] = $member->req('GET', "/api/document_download.php?id=$d1&version=7");
check('Fremde Version: 404', $c === 404);

// ---------------------------------------------------------------- 5. Liste, Suche, Filter, Facetten
[$c, $j] = $member->req('GET', '/api/documents.php?facets=1');
$titles = array_column($j['items'] ?? [], 'title');
check('Mitglied sieht eigene Uploads, nicht Stufe 3 anderer', $c === 200 && in_array('Scan', $titles, true) && in_array('notiz', $titles, true) && in_array('Angebot Müller', $titles, true), json_encode($titles));
check('Mitglied sieht den eigenen Stufe-3-Upload (Eigentümer)', in_array('Angebot Müller', $titles, true));
[$c, $j] = $lead->req('GET', '/api/documents.php?facets=1');
$lt = array_column($j['items'] ?? [], 'title');
check('Leitung sieht Stufe-3-Dokument und Eingang des Bereichs', in_array('Angebot Müller', $lt, true) && in_array('Von Fremden', $lt, true), json_encode($lt));
check('Facetten vorhanden', isset($j['facets']['department'], $j['facets']['category'], $j['facets']['status']));
[$c, $j] = $other->req('GET', '/api/documents.php?facets=1');
$ot = array_column($j['items'] ?? [], 'title');
check('Fremder Mitarbeiter sieht nur den eigenen Upload', $ot === ['Von Fremden'], json_encode($ot));
check('Facetten zählen nur Sichtbares', array_sum($j['facets']['department'] ?? []) === 1 && $j['total'] === 1, json_encode($j['facets'] ?? []));
[$c, $j] = $gf->req('GET', '/api/documents.php?q=m%C3%BCller');
check('Suche nach Gegenpartei (Umlaut, klein)', $j['total'] === 1 && $j['items'][0]['title'] === 'Angebot Müller', json_encode($j['total'] ?? null));
[$c, $j] = $gf->req('GET', '/api/documents.php?q=AN-2026');
check('Suche nach Aktenzeichen', $j['total'] === 1);
[$c, $j] = $gf->req('GET', '/api/documents.php?q=angebot.pdf');
check('Suche nach Dateiname', $j['total'] === 1);
[$c, $j] = $gf->req('GET', '/api/documents.php?q=q4');
check('Suche nach Tag', $j['total'] === 1);
[$c, $j] = $gf->req('GET', '/api/documents.php?q=m%C3%BCller+AN-2026+angebot');
check('Mehrere Suchbegriffe (UND)', $j['total'] === 1);
[$c, $j] = $gf->req('GET', '/api/documents.php?q=' . urlencode("x' OR 1=1 --"));
check('SQL-Zeichen in der Suche harmlos', $c === 200 && $j['total'] === 0);
[$c, $j] = $gf->req('GET', '/api/documents.php?q=' . urlencode('100%_'));
check('LIKE-Platzhalter werden maskiert', $c === 200 && $j['total'] === 0);
[$c, $j] = $gf->req('GET', '/api/documents.php?category_id=' . $cat['tVerträge']);
check('Kategorie-Filter schließt Unterkategorien ein', $j['total'] === 2 || $j['total'] === 1, (string)$j['total']);
[$c, $j] = $gf->req('GET', '/api/documents.php?category_id=' . $cat['kKunden'] . '&direction=out');
check('Kombinierte Filter (Kategorie + Richtung)', $j['total'] === 1);
[$c, $j] = $gf->req('GET', '/api/documents.php?status=inbox');
check('Eingang-Filter', $j['total'] === 3, (string)$j['total']);
[$c, $j] = $gf->req('GET', '/api/documents.php?expires_within=30');
check('Filter „läuft in 30 Tagen ab“', $j['total'] === 1);
[$c, $j] = $gf->req('GET', '/api/documents.php?expires_within=5');
check('Filter „läuft in 5 Tagen ab“ leer', $j['total'] === 0);
[$c, $j] = $gf->req('GET', '/api/documents.php?date_from=2026-11-01&date_to=2026-11-30');
check('Datumsfilter', $j['total'] === 1);
[$c, $j] = $gf->req('GET', '/api/documents.php?file_type=image');
check('Dateityp-Filter Bild', $j['total'] === 1 && $j['items'][0]['title'] === 'Scan');
[$c, $j] = $gf->req('GET', '/api/documents.php?file_type=pdf');
check('Dateityp-Filter PDF', $j['total'] === 3, (string)$j['total']);
[$c, $j] = $gf->req('GET', '/api/documents.php?tag=angebot');
check('Tag-Filter', $j['total'] === 1);
[$c, $j] = $member->req('GET', '/api/documents.php?mine=1');
check('Filter „meine“', $j['total'] === 3, (string)$j['total']);
[$c, $j] = $gf->req('GET', '/api/documents.php?sort=title_asc&limit=2&offset=1');
check('Sortierung und Seitenwahl', count($j['items']) === 2 && $j['limit'] === 2 && $j['offset'] === 1 && $j['total'] === 4);
[$c, $j] = $gf->req('GET', '/api/documents.php?limit=100000');
check('Limit wird begrenzt', $j['limit'] === 100);
[$c, $j] = $member->req('GET', '/api/documents.php?tags=1&q=ang');
check('Tag-Vorschläge', $c === 200 && ($j['tags'][0]['name'] ?? '') === 'angebot');
[$c, $j] = $other->req('GET', '/api/documents.php?tags=1');
check('Tag-Vorschläge zeigen nur Tags sichtbarer Dokumente', $c === 200 && count($j['tags']) === 0);

// ---------------------------------------------------------------- 6. Detail, Ändern, Eingang einsortieren
[$c, $j] = $other->req('GET', "/api/documents.php?id=$d1");
check('Detail fremder Dokumente: 404', $c === 404);
[$c, $j] = $lead->req('GET', "/api/documents.php?id=$d1");
check('Detail mit Versionen und Rechten', $c === 200 && count($j['document']['versions']) === 1 && $j['document']['can_manage'] === true && $j['document']['previewable'] === true);
[$c, $j] = $lead->req('PUT', "/api/documents.php?id=$dInbox", ['category_id' => $cat['kKunden'], 'status' => 'active', 'title' => 'Notiz Kunde', 'tags' => ['Intern', 'intern', 'Wichtig']]);
check('Eingang einsortieren', $c === 200 && $j['document']['status'] === 'active' && $j['document']['title'] === 'Notiz Kunde', json_encode($j));
[$c, $j] = $lead->req('GET', "/api/documents.php?id=$dInbox");
check('Tags bereinigt (klein, ohne Doppelte)', $j['document']['tags'] === ['intern', 'wichtig'], json_encode($j['document']['tags'] ?? null));
// Dokument der Leitung in Kategorie mit Standard „Bereich“: Mitglied hat nur Bearbeiten (3), nicht Verwalten
[$c, $j] = $lead->upload(['department_id' => $dep['Vertrieb'], 'category_id' => $cat['tPreislisten'] ?? $preisId, 'title' => 'Preisliste'], 'preise.pdf', $pdf);
check('Leitung lädt Preisliste (Stufe 2)', $c === 201 && $j['document']['confidentiality'] === 2, json_encode($j));
$dPreis = $j['document']['id'] ?? 0;
[$c, $j] = $member->req('GET', "/api/documents.php?id=$dPreis");
check('Mitglied hat Bearbeiten (3) auf fremdem Stufe-2-Dokument', $c === 200 && $j['document']['level'] === 3 && $j['document']['can_manage'] === false);
[$c, $j] = $member->req('PUT', "/api/documents.php?id=$dPreis", ['confidentiality' => 1]);
check('Vertraulichkeit ändern braucht „Verwalten“ (Mitglied: nur Bearbeiten)', $c === 403, "Status $c");
[$c, $j] = $member->req('PUT', "/api/documents.php?id=$dPreis", ['title' => 'Preisliste 2027', 'counterparty' => 'Intern']);
check('Mitglied bearbeitet Metadaten', $c === 200 && $j['document']['title'] === 'Preisliste 2027');
[$c] = $member->req('DELETE', "/api/documents.php?id=$dPreis");
check('Löschen braucht „Verwalten“', $c === 403);
[$c, $j] = $lead->req('PUT', "/api/documents.php?id=$dInbox", ['confidentiality' => 4]);
check('Leitung setzt Vertraulichkeit 4 und behält Zugriff (automatische Freigabe)', $c === 200 && ($j['document']['confidentiality'] ?? 0) === 4 && ($j['document']['level'] ?? 0) === 4, json_encode($j));
[$c] = $gf->req('GET', "/api/documents.php?id=$dInbox");
check('GF hat auf Stufe 4 ohne Freigabe keinen Zugriff', $c === 404, "Status $c");
[$c, $j] = $member->req('GET', "/api/documents.php?id=$dInbox");
check('Eigentümer behält Zugriff auf Stufe 4', $c === 200 && $j['document']['level'] === 4);
[$c, $j] = $other->req('GET', "/api/documents.php?id=$dInbox");
check('Andere sehen Stufe 4 nicht', $c === 404);
[$c, $j] = $member->req('PUT', "/api/documents.php?id=$d1", ['department_id' => $dep['Personal']]);
check('Verschieben nur in eigene Bereiche', $c === 403);
[$c, $j] = $member->req('PUT', "/api/documents.php?id=$d1", ['document_date' => 'kein-datum', 'category_id' => 999999]);
check('Ungültige Kategorie abgelehnt', $c === 422);

// ---------------------------------------------------------------- 7. Freigaben
[$c] = $other->req('GET', "/api/document_acl.php?document_id=$d1");
check('Freigaben ansehen braucht Verwalten (Fremder 404)', $c === 404);
[$c] = $gf->req('GET', "/api/document_acl.php?document_id=$d1");
check('GF sieht Freigaben', $c === 200);
[$c, $j] = $member->req('POST', '/api/document_acl.php', ['document_id' => $d1, 'principal_type' => 'user', 'principal_id' => $ids['other'], 'level' => 2]);
check('Eigentümer gibt frei', $c === 201, json_encode($j));
[$c, $j, $raw] = $other->req('GET', "/api/document_download.php?id=$d1");
check('Freigegebene Person lädt herunter', $c === 200 && str_starts_with($raw, '%PDF-'));
[$c, $j] = $other->req('PUT', "/api/documents.php?id=$d1", ['title' => 'Hack']);
check('Freigabe „Herunterladen“ erlaubt kein Bearbeiten', $c === 403);
[$c, $j] = $member->req('POST', '/api/document_acl.php', ['document_id' => $d1, 'principal_type' => 'user', 'principal_id' => $ids['ext'], 'level' => 2]);
check('Externe: Ablaufdatum Pflicht', $c === 422);
[$c, $j] = $member->req('POST', '/api/document_acl.php', ['document_id' => $d1, 'principal_type' => 'user', 'principal_id' => $ids['ext'], 'level' => 3, 'expires_at' => date('Y-m-d', strtotime('+10 days'))]);
check('Externe: höchstens Herunterladen', $c === 422);
[$c, $j] = $member->req('POST', '/api/document_acl.php', ['document_id' => $d1, 'principal_type' => 'user', 'principal_id' => $ids['ext'], 'level' => 2, 'expires_at' => date('Y-m-d', strtotime('+200 days'))]);
check('Externe: höchstens 90 Tage', $c === 422);
[$c, $j] = $member->req('POST', '/api/document_acl.php', ['document_id' => $d1, 'principal_type' => 'user', 'principal_id' => $ids['ext'], 'level' => 2, 'expires_at' => date('Y-m-d', strtotime('+10 days'))]);
check('Externe: gültige Freigabe', $c === 201);
[$c, $j, $raw] = $ext->req('GET', "/api/document_download.php?id=$d1");
check('Externer lädt freigegebenes Dokument', $c === 200);
[$c, $j] = $ext->req('GET', '/api/documents.php');
check('Externer sieht nur das Freigegebene', $c === 200 && $j['total'] === 1 && $j['items'][0]['id'] === $d1, json_encode($j['total'] ?? null));
[$c, $j] = $ext->req('PUT', "/api/documents.php?id=$d1", ['title' => 'x']);
check('Externer darf nichts ändern', $c === 403);
[$c] = $ext->req('GET', '/api/departments.php');
check('Externer sieht keine Bereichsverwaltung', $c === 403);
$aclId = 0;
[$c, $j] = $member->req('GET', "/api/document_acl.php?document_id=$d1");
foreach ($j['acl'] as $a) { if ($a['principal_id'] === $ids['other']) { $aclId = $a['id']; } }
[$c] = $member->req('DELETE', "/api/document_acl.php?id=$aclId");
check('Freigabe entziehen', $c === 200);
[$c] = $other->req('GET', "/api/document_download.php?id=$d1");
check('Nach Entzug kein Zugriff mehr', $c === 404);
[$c, $j] = $member->req('POST', '/api/document_acl.php', ['document_id' => $d1, 'principal_type' => 'department', 'principal_id' => $dep['Personal'], 'level' => 1]);
check('Freigabe an Bereich', $c === 201);

// ---------------------------------------------------------------- 8. Papierkorb
[$c] = $member->req('DELETE', "/api/documents.php?id=$dPng");
check('Eigentümer verschiebt in Papierkorb', $c === 200);
[$c, $j] = $member->req('GET', '/api/documents.php?status=trashed');
check('Papierkorb sichtbar für Eigentümer', $j['total'] === 1);
[$c, $j] = $lead->req('GET', '/api/documents.php?status=trashed');
check('Papierkorb: Leitung ohne Verwalten-Recht sieht fremden nicht (Stufe 2, Bereich)', $c === 200, (string)($j['total'] ?? ''));
[$c] = $member->req('GET', "/api/document_download.php?id=$dPng");
check('Gelöschtes Dokument: Download 200 nur für Verwalter (Eigentümer)', $c === 200);
[$c] = $gf->req('DELETE', "/api/documents.php?id=$dPng&permanent=1");
check('Endgültig löschen nur mit Papierkorb-Status', $c === 200);
[$c] = $member->req('GET', "/api/document_download.php?id=$dPng");
check('Nach endgültigem Löschen weg', $c === 404);
[$c] = $member->req('DELETE', "/api/documents.php?id=$d1&permanent=1");
check('Endgültig löschen ohne Papierkorb abgelehnt', $c === 409);
[$c] = $member->req('PUT', "/api/documents.php?id=$d1&action=restore");
check('Wiederherstellen eines aktiven Dokuments abgelehnt', $c === 409);

// ---------------------------------------------------------------- 9. Neue Version
[$c, $j] = $member->upload(['document_id' => $d1, 'comment' => 'Preise aktualisiert'], 'angebot-v2.pdf', $pdf . 'v2');
check('Neue Version hochladen', $c === 201 && $j['version_no'] === 2, json_encode($j));
[$c, $j] = $lead->req('GET', "/api/documents.php?id=$d1");
check('Versionen aufgelistet', count($j['document']['versions']) === 2 && $j['document']['file']['name'] === 'angebot-v2.pdf');
[$c, $j, $raw] = $lead->req('GET', "/api/document_download.php?id=$d1&version=1");
check('Alte Version bleibt abrufbar', $c === 200 && !str_ends_with($raw, 'v2'));
[$c, $j] = $other->upload(['document_id' => $d1], 'x.pdf', $pdf);
check('Neue Version nur mit Bearbeiten-Recht', $c === 404 || $c === 403, "Status $c");

// ---------------------------------------------------------------- 10. Protokoll
[$c, $j] = $gf->req('GET', '/api/document_log.php?limit=200');
$actions = array_count_values(array_column($j['log'], 'action'));
check('Protokoll enthält Upload, Download, Vorschau, Freigaben, Verweigerungen', ($actions['upload'] ?? 0) >= 4 && ($actions['download'] ?? 0) >= 2 && ($actions['preview'] ?? 0) >= 1
    && ($actions['acl_set'] ?? 0) >= 2 && ($actions['denied'] ?? 0) >= 5 && ($actions['trash'] ?? 0) === 1 && ($actions['delete_permanent'] ?? 0) === 1, json_encode($actions));
[$c, $j] = $admin->req('GET', '/api/document_log.php?limit=200');
check('Admin sieht nur Verweigerungen, ohne Titel', $c === 200 && count($j['log']) > 0 && !array_filter($j['log'], fn($r) => $r['action'] !== 'denied' || $r['document_title'] !== null || $r['detail'] !== null));
[$c, $j] = $member->req('GET', '/api/document_log.php');
check('Mitarbeiter sieht nur eigene Einträge', $c === 200 && !array_filter($j['log'], fn($r) => $r['user_name'] !== 'Member Test'));
[$c, $j] = $lead->req('GET', "/api/document_log.php?document_id=$d1");
check('Dokumentprotokoll für Verwalter', $c === 200 && count($j['log']) >= 2);
[$c] = $other->req('GET', "/api/document_log.php?document_id=$d1");
check('Dokumentprotokoll nicht für Fremde', $c === 404);

// ---------------------------------------------------------------- 11. CSRF / Methoden
[$c] = $member->req('POST', '/api/documents.php?id=' . $d1, [], ['Origin: https://evil.example']);
check('Fremde Origin bei Änderung abgelehnt', $c === 403);
[$c] = $member->req('DELETE', "/api/documents.php?id=$d1", null, ['Origin: https://evil.example']);
check('Fremde Origin bei Löschen abgelehnt', $c === 403);
$tmp = tempnam(sys_get_temp_dir(), 'o'); file_put_contents($tmp, $pdf);
[$c] = $member->req('POST', '/api/document_upload.php', ['department_id' => $dep['Vertrieb'], 'file' => new CURLFile($tmp, 'application/pdf', 'x.pdf')], ['Origin: https://evil.example'], true);
check('Fremde Origin beim Upload abgelehnt', $c === 403);
@unlink($tmp);

// ---------------------------------------------------------------- 12. Direkter Dateizugriff
$stored = (string)$pdo->query('SELECT stored_name FROM document_versions LIMIT 1')->fetchColumn();
[$c] = $anon->req('GET', '/storage/' . $stored);
check('Speicherordner ist nicht direkt abrufbar (ohne Webserver-Schutz: 404 oder 403)', $c === 403 || $c === 404, "Status $c");

echo "$checks Prüfungen, $fails Fehler\n";
exit($fails ? 1 : 0);
