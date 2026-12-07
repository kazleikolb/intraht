<?php
/*
 * IntraHT: einmalige Ersteinrichtung (legt den ERSTEN Benutzer an, ohne SSH).
 *
 * Sicherheit:
 *  - Funktioniert nur, solange die Tabelle "users" LEER ist. Danach ist die Seite dauerhaft gesperrt.
 *  - Braucht das geheime "setup_token" aus config/config.local.php (mindestens 16 Zeichen).
 *  - Fehlversuche werden begrenzt (5 je 15 Minuten und IP).
 *  - Nach der Einrichtung diese Datei vom Server löschen und das Token aus der Konfiguration entfernen.
 *
 * Diese Datei ist absichtlich mit älterer PHP-Syntax geschrieben, damit sie auch bei zu alter PHP-Version
 * eine verständliche Meldung anzeigen kann (IntraHT braucht PHP 8.1 oder neuer).
 */

function ih_e($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function ih_page($status, $title, $body)
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    // same-origin statt no-referrer: Bei no-referrer sendet der Browser bei Formularen "Origin: null", das der CSRF-Schutz ablehnt.
    header('Referrer-Policy: same-origin');
    echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>IntraHT | ' . ih_e($title) . '</title><style>'
        . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f7f3f2;color:#1c1b1b;font:16px/1.5 system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;padding:16px;box-sizing:border-box}'
        . 'main{width:100%;max-width:460px;background:#fff;border:1px solid #e5e2e1;padding:32px;box-sizing:border-box}'
        . 'h1{font-size:22px;margin:0 0 4px}p{margin:8px 0}.sub{color:#5d5f5f;font-size:13px;text-transform:uppercase;letter-spacing:.08em;margin-bottom:20px}'
        . 'label{display:block;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;margin-top:14px}'
        . 'input,select{width:100%;box-sizing:border-box;padding:12px;margin-top:4px;border:1px solid #c4c7c7;font:inherit;background:#fdf8f8}'
        . 'button{width:100%;margin-top:20px;padding:14px;background:#FF6A00;color:#fff;border:0;font:700 13px system-ui;letter-spacing:.08em;text-transform:uppercase;cursor:pointer}'
        . '.err{background:#fbeaea;border:1px solid #e6b3b3;color:#a63a3a;padding:10px 12px;margin:12px 0}.ok{background:#e7f5ee;border:1px solid #b4dfc8;color:#1f7a4d;padding:10px 12px;margin:12px 0}'
        . 'small{color:#5d5f5f}code{background:#f3f0ed;padding:1px 5px}'
        . '</style></head><body><main><h1>IntraHT</h1><div class="sub">' . ih_e($title) . '</div>' . $body . '</main></body></html>';
    exit;
}

if (PHP_VERSION_ID < 80100) {
    ih_page(500, 'PHP-Version zu alt', '<div class="err">Auf diesem Server läuft PHP ' . ih_e(PHP_VERSION)
        . '. IntraHT braucht <b>PHP 8.1 oder neuer</b>.</div><p>Im IONOS-Kundenbereich unter dem Hosting-Paket die PHP-Version auf 8.2 oder 8.3 stellen und diese Seite danach neu laden.</p>');
}

require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/config/mail.php';

header('Content-Type: text/html; charset=utf-8');

$cfg = app_config();
$token = (string)(isset($cfg['setup_token']) ? $cfg['setup_token'] : '');
if (strlen($token) < 16) {
    ih_page(403, 'Nicht freigegeben', '<p>Die Ersteinrichtung ist nicht freigegeben.</p>'
        . '<p><small>In <code>config/config.local.php</code> einen Eintrag <code>\'setup_token\' =&gt; \'…\'</code> mit mindestens 16 zufälligen Zeichen setzen und diese Seite neu laden.</small></p>');
}

// Datenbankverbindung mit verständlicher Fehlermeldung
foreach (array('db_host', 'db_name', 'db_user', 'db_pass') as $k) {
    if (!isset($cfg[$k])) {
        ih_page(500, 'Konfiguration unvollständig', '<div class="err">In <code>config/config.local.php</code> fehlen die Datenbank-Zugangsdaten.</div>');
    }
}
try {
    $pdo = new PDO('mysql:host=' . $cfg['db_host'] . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4', $cfg['db_user'], $cfg['db_pass'],
        array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
} catch (PDOException $e) {
    error_log('IntraHT Einrichtung: ' . $e->getMessage());
    ih_page(500, 'Keine Datenbankverbindung', '<div class="err">Verbindung zur Datenbank fehlgeschlagen.</div><p>Host, Datenbankname, Benutzer und Passwort in <code>config/config.local.php</code> mit den Angaben aus dem IONOS-Kundenbereich vergleichen.</p>');
}

try {
    $userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
} catch (PDOException $e) {
    ih_page(500, 'Datenbank leer', '<div class="err">Die Tabellen fehlen.</div><p>Die Datei <code>schema.sql</code> in die Datenbank importieren (phpMyAdmin → Importieren) und diese Seite neu laden.</p>');
}
if ($userCount > 0) {
    ih_page(410, 'Bereits eingerichtet', '<p>Diese Installation ist bereits eingerichtet. Die Einrichtungsseite ist dauerhaft gesperrt.</p>'
        . '<p><small>Bitte die Datei <code>einrichten.php</code> vom Server löschen und das <code>setup_token</code> aus der Konfiguration entfernen.</small></p><p><a href="index.html">Zur Anmeldung</a></p>');
}

$ip = substr(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '', 0, 45);
$errors = array();
$f = array('first_name' => '', 'last_name' => '', 'email' => '', 'role' => 'executive');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_same_origin();

    // Bremse gegen Raten des Tokens (nur wenn die Tabelle existiert)
    $limited = false;
    try {
        $c = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND email LIKE 'setup:%' AND created_at > (NOW() - INTERVAL 15 MINUTE)");
        $c->execute(array($ip));
        $limited = (int)$c->fetchColumn() >= 5;
    } catch (PDOException $e) {
        $limited = false;
    }
    if ($limited) {
        ih_page(429, 'Zu viele Versuche', '<div class="err">Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.</div>');
    }

    $given = isset($_POST['token']) ? (string)$_POST['token'] : '';
    if (!hash_equals($token, $given)) {
        try {
            $pdo->prepare('INSERT INTO login_attempts (email, ip) VALUES (?, ?)')->execute(array('setup:' . substr(hash('sha256', $given), 0, 12), $ip));
        } catch (PDOException $e) {
            // Tabelle fehlt: Bremse nicht verfügbar
        }
        $errors[] = 'Das Einrichtungs-Token stimmt nicht.';
        $status = 403;
    } else {
        $status = 422;
        $f['first_name'] = trim(isset($_POST['first_name']) ? (string)$_POST['first_name'] : '');
        $f['last_name'] = trim(isset($_POST['last_name']) ? (string)$_POST['last_name'] : '');
        $f['email'] = strtolower(trim(isset($_POST['email']) ? (string)$_POST['email'] : ''));
        $f['role'] = (isset($_POST['role']) && $_POST['role'] === 'superadmin') ? 'superadmin' : 'executive';
        $pw = isset($_POST['password']) ? (string)$_POST['password'] : '';
        $pw2 = isset($_POST['password2']) ? (string)$_POST['password2'] : '';

        if (!filter_var($f['email'], FILTER_VALIDATE_EMAIL) || mb_strlen($f['email']) > 255) {
            $errors[] = 'Bitte eine gültige E-Mail-Adresse eingeben.';
        }
        if ($f['first_name'] === '' || $f['last_name'] === '' || mb_strlen($f['first_name']) > 100 || mb_strlen($f['last_name']) > 100) {
            $errors[] = 'Bitte Vor- und Nachnamen angeben.';
        }
        if ($pw !== $pw2) {
            $errors[] = 'Die Passwörter stimmen nicht überein.';
        } elseif (($pe = password_policy_error($pw)) !== null) {
            $errors[] = $pe;
        } elseif (!$errors) {
            $local = explode('@', $f['email'])[0];
            if (mb_strlen($local) >= 4 && stripos($pw, $local) !== false) {
                $errors[] = 'Das Passwort darf nicht Ihren Benutzernamen enthalten.';
            }
        }

        if (!$errors) {
            $r = $pdo->prepare('SELECT id FROM roles WHERE name = ?');
            $r->execute(array($f['role']));
            $roleId = $r->fetchColumn();
            if ($roleId === false) {
                ih_page(500, 'Datenbank unvollständig', '<div class="err">Die Rolle „' . ih_e($f['role']) . '“ fehlt. Bitte <code>schema.sql</code> vollständig importieren.</div>');
            }
            // Nur einfügen, wenn wirklich noch kein Benutzer existiert (schützt vor gleichzeitigen Aufrufen)
            $ins = $pdo->prepare("INSERT INTO users (role_id, email, password_hash, first_name, last_name, language, is_active, activated_at)
                                  SELECT ?, ?, ?, ?, ?, 'de', 1, NOW() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM users)");
            $ins->execute(array((int)$roleId, $f['email'], password_hash($pw, PASSWORD_DEFAULT), $f['first_name'], $f['last_name']));
            if ($ins->rowCount() !== 1) {
                ih_page(410, 'Bereits eingerichtet', '<p>Die Installation wurde soeben bereits eingerichtet.</p>');
            }
            $newId = (int)$pdo->lastInsertId();
            try {
                log_activity($newId, 'user', $newId, 'first_setup');
            } catch (Throwable $e) {
                // Protokoll ist nicht kritisch
            }
            ih_page(200, 'Eingerichtet', '<div class="ok">Der erste Benutzer wurde angelegt.</div>'
                . '<p><b>Wichtig, jetzt:</b></p><ol><li>Die Datei <code>einrichten.php</code> per FileZilla vom Server <b>löschen</b>.</li>'
                . '<li>In <code>config/config.local.php</code> die Zeile mit <code>setup_token</code> entfernen.</li></ol>'
                . '<p><a href="index.html">Weiter zur Anmeldung</a></p>');
        }
    }
    http_response_code($status);
}

$msg = '';
foreach ($errors as $e) {
    $msg .= '<div class="err">' . ih_e($e) . '</div>';
}
ih_page(http_response_code() >= 400 ? http_response_code() : 200, 'Ersteinrichtung', $msg
    . '<p>Legen Sie den ersten Benutzer an. Diese Seite funktioniert nur ein einziges Mal.</p>'
    . '<form method="post" autocomplete="off">'
    . '<label for="token">Einrichtungs-Token</label><input id="token" name="token" type="password" required autocomplete="off">'
    . '<small>Steht in <code>config/config.local.php</code> unter <code>setup_token</code>.</small>'
    . '<label for="first_name">Vorname</label><input id="first_name" name="first_name" required maxlength="100" value="' . ih_e($f['first_name']) . '" autocomplete="given-name">'
    . '<label for="last_name">Nachname</label><input id="last_name" name="last_name" required maxlength="100" value="' . ih_e($f['last_name']) . '" autocomplete="family-name">'
    . '<label for="email">E-Mail (Benutzername)</label><input id="email" name="email" type="email" required maxlength="255" value="' . ih_e($f['email']) . '" autocomplete="email" autocapitalize="none" spellcheck="false">'
    . '<label for="role">Rolle</label><select id="role" name="role"><option value="executive"' . ($f['role'] === 'executive' ? ' selected' : '') . '>Geschäftsführung (empfohlen)</option>'
    . '<option value="superadmin"' . ($f['role'] === 'superadmin' ? ' selected' : '') . '>Superadmin (verwaltet nur die Struktur)</option></select>'
    . '<label for="password">Passwort</label><input id="password" name="password" type="password" required minlength="12" autocomplete="new-password">'
    . '<small>Mindestens 12 Zeichen, davon drei Arten: Klein-, Großbuchstabe, Ziffer, Sonderzeichen.</small>'
    . '<label for="password2">Passwort wiederholen</label><input id="password2" name="password2" type="password" required minlength="12" autocomplete="new-password">'
    . '<button type="submit">Ersten Benutzer anlegen</button></form>');
