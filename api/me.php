<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

$u = require_login();

json_response([
    'success' => true,
    'user' => [
        'id' => (int)$u['id'],
        'name' => display_name($u),
        'email' => $u['email'],
        'role' => $u['role'],
        'role_label' => $u['role_label'],
        'language' => $u['language'],
        'can_approve' => can_approve($u),
    ],
]);
