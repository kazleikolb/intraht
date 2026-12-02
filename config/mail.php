<?php
declare(strict_types=1);

/** Basis-URL der App (ohne Schrägstrich am Ende), z. B. https://intranet.example.de */
function base_url(): string
{
    $c = app_config();
    if (!empty($c['base_url'])) {
        return rtrim((string)$c['base_url'], '/');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $dir = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir;
}

/** Plaintext-Mail über PHP mail() (bei IONOS-Webhosting verfügbar). */
function send_mail(string $to, string $subject, string $body): bool
{
    $c = app_config();
    $from = (string)($c['mail_from'] ?? 'noreply@localhost');
    $name = (string)($c['mail_from_name'] ?? 'IntraHT');

    // Header-Injection verhindern.
    foreach ([$to, $from, $name] as $v) {
        if (preg_match('/[\r\n]/', $v)) {
            return false;
        }
    }
    if (!empty($c['mail_debug'])) {
        error_log("IntraHT Mail an $to: $subject\n$body");
        return true;
    }
    $headers = [
        'From' => '=?UTF-8?B?' . base64_encode($name) . '?= <' . $from . '>',
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => '8bit',
    ];
    $ok = mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
    if (!$ok) {
        error_log('IntraHT: mail() fehlgeschlagen für ' . $to);
    }
    return $ok;
}

/** Erzeugt ein Einmal-Token, speichert nur den Hash, liefert den Klartext für den Link. */
function create_auth_token(PDO $pdo, int $userId, string $email, string $type, int $ttlMinutes): string
{
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('UPDATE auth_tokens SET used_at = NOW() WHERE user_id = ? AND type = ? AND used_at IS NULL')
        ->execute([$userId, $type]);
    $pdo->prepare(
        'INSERT INTO auth_tokens (user_id, email, type, token_hash, expires_at)
         VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? MINUTE))'
    )->execute([$userId, $email, $type, hash('sha256', $token), $ttlMinutes]);
    return $token;
}

function password_policy_error(string $pw): ?string
{
    if (mb_strlen($pw) < 12) {
        return 'Das Passwort muss mindestens 12 Zeichen lang sein.';
    }
    if (mb_strlen($pw) > 200) {
        return 'Das Passwort ist zu lang.';
    }
    $classes = (preg_match('/\p{Ll}/u', $pw) ? 1 : 0) + (preg_match('/\p{Lu}/u', $pw) ? 1 : 0)
        + (preg_match('/\d/', $pw) ? 1 : 0) + (preg_match('/[^\p{L}\d]/u', $pw) ? 1 : 0);
    if ($classes < 3) {
        return 'Bitte mindestens drei der Arten Kleinbuchstabe, Großbuchstabe, Ziffer und Sonderzeichen verwenden.';
    }
    return null;
}
