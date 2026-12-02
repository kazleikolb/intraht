<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

$u = require_login();
if ($u['role'] === 'external') {
    json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
}
$rows = db()->query(
    "SELECT u.id, u.first_name, u.last_name, u.email, r.name AS role
     FROM users u JOIN roles r ON r.id = u.role_id
     WHERE u.is_active = 1 AND u.deleted_at IS NULL AND r.name <> 'external'
     ORDER BY u.first_name, u.last_name, u.email"
)->fetchAll();

json_response(['success' => true, 'users' => array_map(fn(array $r): array => [
    'id' => (int)$r['id'],
    'name' => display_name($r),
    'role' => $r['role'],
], $rows)]);
