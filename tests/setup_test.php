<?php
declare(strict_types=1);

/*
 * Test der einmaligen Ersteinrichtung (einrichten.php) gegen eine echte Datenbank.
 * ACHTUNG: leert die Tabelle "users" (und abhängige). Nur mit INTRAHT_TEST=1 und einer Test-Datenbank.
 * Läuft mit Server:  INTRAHT_TEST=1 INTRAHT_SETUP_TOKEN=… php -S 127.0.0.1:8097 -t . tests/router.php
 * und:               INTRAHT_TEST=1 INTRAHT_SETUP_TOKEN=… BASE=http://127.0.0.1:8097 php tests/setup_test.php
 */
if (getenv('INTRAHT_TEST') !== '1') { fwrite(STDERR, "Abbruch: INTRAHT_TEST=1 setzen.\n"); exit(2); }
require_once __DIR__ . '/../config/app.php';
$BASE = rtrim((string)(getenv('BASE') ?: 'http://127.0.0.1:8097'), '/');
$TOKEN = (string)getenv('INTRAHT_SETUP_TOKEN');
if (strlen($TOKEN) < 16) { fwrite(STDERR, "INTRAHT_SETUP_TOKEN (mind. 16 Zeichen) fehlt.\n"); exit(2); }
$pdo = db();
$fails = 0; $checks = 0;
function check(string $name, bool $ok, string $extra = ''): void
{
    global $fails, $checks;
    $checks++;
    if (!$ok) { $fails++; echo "FEHLER: $name $extra\n"; }
}

// Frischer Zustand: keine Benutzer
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['activity_log', 'auth_tokens', 'department_members', 'document_acl', 'document_access_log', 'login_attempts', 'users'] as $t) {
    $pdo->exec("DELETE FROM $t");
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

function http(string $method, string $path, ?array $form = null, array $headers = [], ?string $jar = null): array
{
    global $BASE;
    $ch = curl_init($BASE . $path);
    $opt = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 20];
    if ($form !== null) { $opt[CURLOPT_POSTFIELDS] = http_build_query($form); }
    if ($jar) { $opt[CURLOPT_COOKIEJAR] = $jar; $opt[CURLOPT_COOKIEFILE] = $jar; }
    curl_setopt_array($ch, $opt);
    $body = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
}
$good = ['token' => $TOKEN, 'first_name' => 'Erika', 'last_name' => 'Muster', 'email' => 'Erika.Muster@setuptest.local',
    'role' => 'executive', 'password' => 'Sehr-Gutes-Passwort-7!', 'password2' => 'Sehr-Gutes-Passwort-7!'];

// ---- Formular
[$c, $b] = http('GET', '/einrichten.php');
check('Formular wird angezeigt', $c === 200 && str_contains($b, 'Ersteinrichtung') && str_contains($b, 'name="token"') && str_contains($b, 'name="password2"'), "Status $c");
check('Seite meldet sich nicht als Suchtreffer an', str_contains($b, 'noindex'));

// ---- Validierung (alles ohne Wirkung auf die Datenbank)
[$c] = http('POST', '/einrichten.php', array_merge($good, ['password' => 'kurz', 'password2' => 'kurz']));
check('Schwaches Passwort abgelehnt (422)', $c === 422, "Status $c");
[$c] = http('POST', '/einrichten.php', array_merge($good, ['password2' => 'Anderes-Passwort-8!']));
check('Abweichende Wiederholung abgelehnt (422)', $c === 422, "Status $c");
[$c] = http('POST', '/einrichten.php', array_merge($good, ['email' => 'keine-mail']));
check('Ungültige E-Mail abgelehnt (422)', $c === 422, "Status $c");
[$c] = http('POST', '/einrichten.php', array_merge($good, ['first_name' => '']));
check('Fehlender Name abgelehnt (422)', $c === 422, "Status $c");
[$c] = http('POST', '/einrichten.php', array_merge($good, ['password' => 'Erika.Muster-1234!x', 'password2' => 'Erika.Muster-1234!x']));
check('Passwort mit Benutzernamen abgelehnt (422)', $c === 422, "Status $c");
check('Bisher kein Benutzer angelegt', (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0);
[$c, $b] = http('POST', '/einrichten.php', array_merge($good, ['email' => '"><script>alert(1)</script>']));
check('Eingaben werden maskiert angezeigt (kein XSS)', !str_contains($b, '<script>alert(1)'), '');

// ---- Token
$pdo->exec('DELETE FROM login_attempts');
[$c] = http('POST', '/einrichten.php', array_merge($good, ['token' => 'falsches-token-0123456789']));
check('Falsches Token abgelehnt (403)', $c === 403, "Status $c");
check('Kein Benutzer nach falschem Token', (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0);
for ($i = 0; $i < 4; $i++) { http('POST', '/einrichten.php', array_merge($good, ['token' => "raten-$i-0123456789abcdef"])); }
[$c] = http('POST', '/einrichten.php', $good);
check('Nach 5 Fehlversuchen gesperrt, sogar mit richtigem Token (429)', $c === 429, "Status $c");
check('Auch jetzt kein Benutzer', (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0);
$pdo->exec('DELETE FROM login_attempts');

// ---- Fremde Origin
[$c] = http('POST', '/einrichten.php', $good, ['Origin: https://evil.example']);
check('Fremde Origin abgelehnt (403)', $c === 403, "Status $c");
check('Kein Benutzer nach fremder Origin', (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0);

// ---- Origin wie im Browser: die eigene Origin muss funktionieren, "null" (z. B. bei no-referrer) wird abgelehnt
[$c] = http('POST', '/einrichten.php', $good, ['Origin: null']);
check('Origin "null" abgelehnt (403)', $c === 403, "Status $c");
[$c, $b] = http('GET', '/einrichten.php');
$hdr = get_headers($BASE . '/einrichten.php', true);
check('Antwort sendet Referrer-Policy same-origin', isset($hdr['Referrer-Policy']) && $hdr['Referrer-Policy'] === 'same-origin', json_encode($hdr['Referrer-Policy'] ?? null));
check('Kein Benutzer nach Origin "null"', (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0);

// ---- Erfolg (mit der eigenen Origin, wie ein Browser sie sendet)
[$c, $b] = http('POST', '/einrichten.php', $good, ['Origin: ' . $BASE]);
check('Einrichtung erfolgreich (200)', $c === 200 && str_contains($b, 'erste Benutzer wurde angelegt') && str_contains($b, 'löschen'), "Status $c");
$u = $pdo->query("SELECT u.*, r.name AS role FROM users u JOIN roles r ON r.id = u.role_id")->fetch();
check('Genau ein Benutzer mit Rolle Geschäftsführung', $u && (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1 && $u['role'] === 'executive');
check('E-Mail klein geschrieben, aktiv, aktiviert', $u && $u['email'] === 'erika.muster@setuptest.local' && (int)$u['is_active'] === 1 && $u['activated_at'] !== null);
check('Passwort nur als Hash gespeichert und prüfbar', $u && $u['password_hash'] !== $good['password'] && password_verify($good['password'], $u['password_hash']));
check('Aktivität protokolliert', (int)$pdo->query("SELECT COUNT(*) FROM activity_log WHERE action = 'first_setup'")->fetchColumn() === 1);

// ---- Danach gesperrt
[$c, $b] = http('GET', '/einrichten.php');
check('Seite danach gesperrt (410)', $c === 410 && !str_contains($b, 'name="password"'), "Status $c");
[$c] = http('POST', '/einrichten.php', array_merge($good, ['email' => 'zweiter@setuptest.local']));
check('Zweiter Benutzer wird abgelehnt (410)', $c === 410, "Status $c");
check('Weiterhin genau ein Benutzer', (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1);

// ---- Anmeldung funktioniert
$jar = sys_get_temp_dir() . '/setup_test.jar'; @unlink($jar);
$ch = curl_init($BASE . '/api/login.php');
curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['email' => 'erika.muster@setuptest.local', 'password' => $good['password']]),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
curl_exec($ch);
check('Anmeldung mit dem neuen Benutzer', (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200);
$ch = curl_init($BASE . '/api/me.php');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
$me = json_decode((string)curl_exec($ch), true);
check('Angemeldet als Geschäftsführung mit Freigaberecht', ($me['user']['role'] ?? '') === 'executive' && ($me['user']['can_approve'] ?? false) === true, json_encode($me));
@unlink($jar);

echo "$checks Prüfungen, $fails Fehler\n";
exit($fails ? 1 : 0);
