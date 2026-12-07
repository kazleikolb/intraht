<?php
declare(strict_types=1);

function app_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = __DIR__ . '/config.local.php';
        $cfg = is_file($file) ? (require $file) : [];
        $env = ['db_host' => 'INTRAHT_DB_HOST', 'db_name' => 'INTRAHT_DB_NAME', 'db_user' => 'INTRAHT_DB_USER', 'db_pass' => 'INTRAHT_DB_PASS',
            'storage_dir' => 'INTRAHT_STORAGE_DIR', 'max_upload_mb' => 'INTRAHT_MAX_UPLOAD_MB', 'setup_token' => 'INTRAHT_SETUP_TOKEN'];
        foreach ($env as $key => $name) {
            if (($v = getenv($name)) !== false) {
                $cfg[$key] = $v;
            }
        }
    }
    return $cfg;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $c = app_config();
    foreach (['db_host', 'db_name', 'db_user', 'db_pass'] as $k) {
        if (!isset($c[$k])) {
            json_response(['success' => false, 'message' => 'Server nicht konfiguriert'], 500);
        }
    }
    try {
        $pdo = new PDO(
            "mysql:host={$c['db_host']};dbname={$c['db_name']};charset=utf8mb4",
            $c['db_user'],
            $c['db_pass'],
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
    } catch (PDOException $e) {
        error_log('IntraHT DB: ' . $e->getMessage());
        json_response(['success' => false, 'message' => 'Datenbankverbindung fehlgeschlagen'], 500);
    }
    return $pdo;
}
