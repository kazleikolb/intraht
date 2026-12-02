<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/mail.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['success' => false, 'message' => 'Methode nicht erlaubt'], 405);
}
require_same_origin();

$in = json_input();
$email = strtolower(trim((string)($in['email'] ?? '')));
$ip = substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
$pdo = db();

// Immer dieselbe Antwort: verrät nicht, ob die Adresse existiert.
$generic = ['success' => true, 'message' => 'Falls ein Konto mit dieser Adresse existiert, wurde eine E-Mail mit weiteren Schritten gesendet.'];

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    json_response(['success' => false, 'message' => 'Bitte eine gültige E-Mail-Adresse eingeben.'], 400);
}

// Bremse pro IP: 5 Anfragen / 15 Minuten.
$n = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND email LIKE 'reset:%' AND created_at > (NOW() - INTERVAL 15 MINUTE)");
$n->execute([$ip]);
if ((int)$n->fetchColumn() >= 5) {
    json_response(['success' => false, 'message' => 'Zu viele Anfragen. Bitte in einigen Minuten erneut versuchen.'], 429);
}
$pdo->prepare('INSERT INTO login_attempts (email, ip) VALUES (?, ?)')->execute([substr('reset:' . $email, 0, 255), $ip]);

$s = $pdo->prepare('SELECT id, first_name FROM users WHERE email = ? AND is_active = 1 AND deleted_at IS NULL');
$s->execute([$email]);
$user = $s->fetch();

if ($user) {
    // Höchstens 3 Links pro Stunde je Konto.
    $c = $pdo->prepare("SELECT COUNT(*) FROM auth_tokens WHERE user_id = ? AND type = 'password_reset' AND created_at > (NOW() - INTERVAL 1 HOUR)");
    $c->execute([$user['id']]);
    if ((int)$c->fetchColumn() < 3) {
        $token = create_auth_token($pdo, (int)$user['id'], $email, 'password_reset', 60);
        $link = base_url() . '/reset-password.html?token=' . $token;
        $hello = trim((string)$user['first_name']) !== '' ? 'Hallo ' . $user['first_name'] . ',' : 'Hallo,';
        send_mail($email, 'IntraHT: Passwort zurücksetzen',
            "$hello\n\nfür Ihr IntraHT-Konto wurde das Zurücksetzen des Passworts angefordert.\n"
            . "Über diesen Link können Sie ein neues Passwort festlegen (60 Minuten gültig):\n\n$link\n\n"
            . "Wenn Sie das nicht angefordert haben, können Sie diese E-Mail ignorieren. Ihr Passwort bleibt unverändert.\n");
        log_activity((int)$user['id'], 'user', (int)$user['id'], 'password_reset_requested');
    }
}
json_response($generic);
