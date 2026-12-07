<?php
declare(strict_types=1);

/** Erwartete Tabellen/Spalten je Migration. Liefert Textzeilen für alles, was in der Datenbank fehlt. */
function schema_problems(PDO $pdo): array
{
    $expected = [
        '001_login_attempts' => ['login_attempts' => ['email', 'ip', 'created_at']],
        '002_weekly_links' => ['weeklies' => ['week_start'], 'tasks' => ['source', 'weekly_id']],
        '003_accounts' => ['users' => ['password_changed_at']],
        '004_dokumente' => [
            'departments' => ['name', 'is_active'], 'department_members' => ['role'],
            'categories' => ['default_confidentiality'], 'documents' => ['confidentiality', 'status', 'owner_id'],
            'document_versions' => ['sha256', 'stored_name'], 'tags' => ['name'], 'document_tags' => ['tag_id'],
            'document_acl' => ['level', 'expires_at'], 'document_access_log' => ['action'],
        ],
    ];
    $s = $pdo->query('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()');
    $have = [];
    foreach ($s->fetchAll() as $r) {
        $have[strtolower($r['TABLE_NAME'])][strtolower($r['COLUMN_NAME'])] = true;
    }
    $out = [];
    foreach ($expected as $migration => $tables) {
        foreach ($tables as $table => $cols) {
            if (!isset($have[$table])) {
                $out[] = "$migration: Tabelle $table fehlt";
                continue;
            }
            foreach ($cols as $c) {
                if (!isset($have[$table][$c])) {
                    $out[] = "$migration: Spalte $table.$c fehlt";
                }
            }
        }
    }
    return $out;
}
