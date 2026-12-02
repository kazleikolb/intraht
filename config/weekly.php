<?php
declare(strict_types=1);

/** Montag der Woche als YYYY-MM-DD prüfen; sonst 400. */
function require_week(mixed $v): string
{
    $d = valid_date($v);
    if ($d === null || (int)date('N', strtotime($d)) !== 1) {
        json_response(['success' => false, 'message' => 'Ungültige Woche (Montag erwartet)'], 400);
    }
    return $d;
}

function find_weekly(PDO $pdo, string $week): ?array
{
    $s = $pdo->prepare('SELECT id, title, status, week_start, completed_at FROM weeklies WHERE week_start = ? AND deleted_at IS NULL');
    $s->execute([$week]);
    return $s->fetch() ?: null;
}

/** Weekly der Woche holen oder anlegen (Ersteller wird Teilnehmer). */
function ensure_weekly(PDO $pdo, string $week, int $userId): array
{
    if (($w = find_weekly($pdo, $week)) !== null) {
        return $w;
    }
    $ts = strtotime($week);
    $title = 'Weekly KW ' . date('W', $ts) . '/' . date('o', $ts);
    $pdo->prepare('INSERT IGNORE INTO weeklies (title, scheduled_at, week_start, status, created_by) VALUES (?, ?, ?, \'draft\', ?)')
        ->execute([$title, $week . ' 00:00:00', $week, $userId]);
    $w = find_weekly($pdo, $week);
    $pdo->prepare('INSERT IGNORE INTO weekly_participants (weekly_id, user_id) VALUES (?, ?)')->execute([$w['id'], $userId]);
    return $w;
}
