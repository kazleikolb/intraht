<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/weekly.php';

$u = require_login();
if ($u['role'] === 'external') {
    json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
}
$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];

function week_payload(PDO $pdo, string $week): array
{
    $w = find_weekly($pdo, $week);
    $out = ['week' => $week, 'weekly' => null, 'agenda' => [], 'decisions' => [], 'comments' => [], 'participants' => []];
    if ($w === null) {
        return $out;
    }
    $id = (int)$w['id'];
    $out['weekly'] = ['id' => $id, 'title' => $w['title'], 'status' => $w['status'], 'completed_at' => $w['completed_at']];

    $s = $pdo->prepare(
        "SELECT a.id, a.title, a.status, a.owner_id, a.carry_over_count, CONCAT_WS(' ', o.first_name, o.last_name) AS owner_name
         FROM agenda_items a LEFT JOIN users o ON o.id = a.owner_id
         WHERE a.weekly_id = ? AND a.category = 'custom' AND a.deleted_at IS NULL ORDER BY a.position, a.id"
    );
    $s->execute([$id]);
    $out['agenda'] = $s->fetchAll();

    $s = $pdo->prepare(
        "SELECT id, COALESCE(decision_text, title) AS text FROM agenda_items
         WHERE weekly_id = ? AND category = 'decision' AND deleted_at IS NULL ORDER BY position, id"
    );
    $s->execute([$id]);
    $out['decisions'] = $s->fetchAll();

    $s = $pdo->prepare(
        "SELECT c.id, c.body AS text, c.created_by AS author_id, c.created_at,
                CONCAT_WS(' ', u.first_name, u.last_name) AS author_name
         FROM comments c JOIN users u ON u.id = c.created_by
         WHERE c.entity_type = 'weekly' AND c.entity_id = ? AND c.deleted_at IS NULL ORDER BY c.id"
    );
    $s->execute([$id]);
    $out['comments'] = $s->fetchAll();

    $s = $pdo->prepare(
        "SELECT p.user_id, p.status, CONCAT_WS(' ', u.first_name, u.last_name) AS name, u.email
         FROM weekly_participants p JOIN users u ON u.id = p.user_id WHERE p.weekly_id = ? ORDER BY u.first_name, u.id"
    );
    $s->execute([$id]);
    $out['participants'] = array_map(function (array $r): array {
        $r['name'] = trim($r['name']) !== '' ? $r['name'] : $r['email'];
        unset($r['email']);
        return $r;
    }, $s->fetchAll());

    return $out;
}

function active_user_id(PDO $pdo, mixed $v): int
{
    $s = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1 AND deleted_at IS NULL');
    $s->execute([(int)$v]);
    $r = $s->fetchColumn();
    if ($r === false) {
        json_response(['success' => false, 'message' => 'Unbekannte Person'], 422);
    }
    return (int)$r;
}

function text_field(array $in, string $key, int $max): string
{
    $t = trim((string)($in[$key] ?? ''));
    if ($t === '' || mb_strlen($t) > $max) {
        json_response(['success' => false, 'message' => 'Text fehlt oder ist zu lang'], 400);
    }
    return $t;
}

function assert_editable(array $weekly): void
{
    if (in_array($weekly['status'], ['completed', 'locked'], true)) {
        json_response(['success' => false, 'message' => 'Weekly ist abgeschlossen'], 409);
    }
}

if ($method === 'GET') {
    $week = require_week($_GET['week'] ?? null);
    json_response(['success' => true] + week_payload($pdo, $week));
}

if ($method === 'POST') {
    $in = json_input();
    $week = require_week($in['week'] ?? null);
    $type = (string)($in['type'] ?? '');
    $uid = (int)$u['id'];

    $weekly = ensure_weekly($pdo, $week, $uid);
    $wid = (int)$weekly['id'];

    if ($type === 'complete') {
        if (!is_management($u)) {
            json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
        }
        assert_editable($weekly);
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE weeklies SET status = 'completed', completed_at = NOW() WHERE id = ?")->execute([$wid]);
        // Offene Agenda-Punkte wandern in die nächste Woche (Carry-over).
        $pdo->prepare(
            "UPDATE agenda_items SET carry_over_count = carry_over_count + 1
             WHERE weekly_id = ? AND category = 'custom' AND status IN ('open','in_progress') AND deleted_at IS NULL"
        )->execute([$wid]);
        log_activity($uid, 'weekly', $wid, 'completed');
        $pdo->commit();
        json_response(['success' => true] + week_payload($pdo, $week));
    }

    assert_editable($weekly);

    if ($type === 'agenda') {
        $title = text_field($in, 'title', 255);
        $owner = ($in['owner_id'] ?? null) ? active_user_id($pdo, $in['owner_id']) : null;
        $pos = (int)$pdo->query('SELECT COALESCE(MAX(position), 0) + 1 FROM agenda_items WHERE weekly_id = ' . $wid)->fetchColumn();
        $pdo->prepare("INSERT INTO agenda_items (weekly_id, title, category, owner_id, position, created_by) VALUES (?, ?, 'custom', ?, ?, ?)")
            ->execute([$wid, $title, $owner, $pos, $uid]);
    } elseif ($type === 'decision') {
        $text = text_field($in, 'text', 2000);
        $pos = (int)$pdo->query('SELECT COALESCE(MAX(position), 0) + 1 FROM agenda_items WHERE weekly_id = ' . $wid)->fetchColumn();
        $pdo->prepare("INSERT INTO agenda_items (weekly_id, title, decision_text, category, status, position, created_by) VALUES (?, ?, ?, 'decision', 'done', ?, ?)")
            ->execute([$wid, mb_substr($text, 0, 255), $text, $pos, $uid]);
        log_activity($uid, 'weekly', $wid, 'decision_added', null, mb_substr($text, 0, 255));
    } elseif ($type === 'comment') {
        $pdo->prepare("INSERT INTO comments (entity_type, entity_id, body, created_by) VALUES ('weekly', ?, ?, ?)")
            ->execute([$wid, text_field($in, 'text', 5000), $uid]);
    } elseif ($type === 'participant') {
        $pdo->prepare('INSERT IGNORE INTO weekly_participants (weekly_id, user_id) VALUES (?, ?)')
            ->execute([$wid, active_user_id($pdo, $in['user_id'] ?? 0)]);
    } else {
        json_response(['success' => false, 'message' => 'Unbekannter Typ'], 400);
    }
    json_response(['success' => true] + week_payload($pdo, $week), 201);
}

if ($method === 'DELETE') {
    $week = require_week($_GET['week'] ?? null);
    $type = (string)($_GET['type'] ?? '');
    $id = (int)($_GET['id'] ?? 0);
    $weekly = find_weekly($pdo, $week);
    if ($weekly === null || !$id) {
        json_response(['success' => false, 'message' => 'Nicht gefunden'], 404);
    }
    assert_editable($weekly);
    $wid = (int)$weekly['id'];

    if ($type === 'agenda' || $type === 'decision') {
        $cat = $type === 'agenda' ? 'custom' : 'decision';
        $pdo->prepare('UPDATE agenda_items SET deleted_at = NOW() WHERE id = ? AND weekly_id = ? AND category = ?')
            ->execute([$id, $wid, $cat]);
    } elseif ($type === 'comment') {
        $s = $pdo->prepare("SELECT created_by FROM comments WHERE id = ? AND entity_type = 'weekly' AND entity_id = ? AND deleted_at IS NULL");
        $s->execute([$id, $wid]);
        $author = $s->fetchColumn();
        if ($author === false) {
            json_response(['success' => false, 'message' => 'Nicht gefunden'], 404);
        }
        if ((int)$author !== (int)$u['id'] && !is_management($u)) {
            json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
        }
        $pdo->prepare('UPDATE comments SET deleted_at = NOW() WHERE id = ?')->execute([$id]);
    } elseif ($type === 'participant') {
        $pdo->prepare('DELETE FROM weekly_participants WHERE weekly_id = ? AND user_id = ?')->execute([$wid, $id]);
    } else {
        json_response(['success' => false, 'message' => 'Unbekannter Typ'], 400);
    }
    json_response(['success' => true] + week_payload($pdo, $week));
}

json_response(['success' => false, 'message' => 'Methode nicht erlaubt'], 405);
