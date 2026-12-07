<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/dms.php';
require_once __DIR__ . '/../config/dms_presets.php';

$u = require_login();
$pdo = db();
$ctx = dms_user_context($u);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $deps = [];
    if ($ctx['is_internal']) {
        foreach ($pdo->query('SELECT id, name FROM departments WHERE is_active = 1 ORDER BY sort_order, name')->fetchAll() as $d) {
            $deps[] = ['id' => (int)$d['id'], 'name' => $d['name'], 'upload' => dms_upload_mode($u, (int)$d['id'])];
        }
    }
    $storage = dms_storage_dir();
    $out = [
        'success' => true,
        'me' => [
            'id' => (int)$u['id'],
            'is_structure_admin' => $ctx['is_structure_admin'],
            'is_exec' => $ctx['is_exec'],
            'is_external' => $ctx['is_external'],
            'lead' => $ctx['lead'],
            'member' => $ctx['member'],
        ],
        'departments' => $deps,
        'confidentiality' => DMS_CONF_LABELS,
        'max_upload_bytes' => dms_max_upload_bytes(),
        'allowed_extensions' => array_keys(DMS_TYPES),
    ];
    if ($ctx['is_structure_admin']) {
        $out['presets'] = [];
        foreach (dms_presets() as $k => $p) {
            $out['presets'][] = ['key' => $k, 'label' => $p['label'], 'departments' => $p['departments'], 'categories' => count($p['categories'])];
        }
        $out['storage'] = ['dir_exists' => is_dir($storage), 'writable' => is_dir($storage) ? is_writable($storage) : is_writable(dirname($storage))];
    }
    json_response($out);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$ctx['is_structure_admin']) {
        json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
    }
    $in = json_input();
    if (($in['action'] ?? '') === 'apply_preset') {
        $r = dms_apply_preset($pdo, (string)($in['key'] ?? ''));
        log_activity((int)$u['id'], 'dms', 0, 'preset_applied', null, (string)$in['key']);
        json_response(['success' => true] + $r);
    }
    json_response(['success' => false, 'message' => 'Unbekannte Aktion'], 400);
}

json_response(['success' => false, 'message' => 'Methode nicht erlaubt'], 405);
