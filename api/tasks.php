<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/weekly.php';

const STATUSES = ['open', 'in_progress', 'blocked', 'review', 'done', 'deferred'];
const PRIORITIES = ['low', 'medium', 'high', 'critical'];

$u = require_login();
if ($u['role'] === 'external') {
    json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
}
$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

/** SQL-Bedingung + Parameter: welche Aufgaben darf der Nutzer sehen? (Alias t) */
function visibility(array $u): array
{
    if (is_management($u)) {
        return ['1=1', []];
    }
    return [
        '(t.owner_id = :v1 OR t.reviewer_id = :v2 OR t.created_by = :v3
          OR EXISTS (SELECT 1 FROM task_participants p WHERE p.task_id = t.id AND p.user_id = :v4))',
        ['v1' => $u['id'], 'v2' => $u['id'], 'v3' => $u['id'], 'v4' => $u['id']],
    ];
}

function load_task(PDO $pdo, array $u, int $id): ?array
{
    [$vis, $params] = visibility($u);
    $stmt = $pdo->prepare("SELECT t.* FROM tasks t WHERE t.id = :id AND t.deleted_at IS NULL AND $vis");
    $stmt->execute($params + ['id' => $id]);
    return $stmt->fetch() ?: null;
}

function existing_user_id(PDO $pdo, mixed $v): ?int
{
    if ($v === null || $v === '' || !is_numeric($v)) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1 AND deleted_at IS NULL');
    $stmt->execute([(int)$v]);
    $r = $stmt->fetchColumn();
    if ($r === false) {
        json_response(['success' => false, 'message' => 'Unbekannte Person'], 422);
    }
    return (int)$r;
}

function task_detail(PDO $pdo, int $id): array
{
    $t = $pdo->prepare(
        "SELECT t.id, t.title, t.description, t.status, t.priority, t.due_date, t.owner_id, t.reviewer_id,
                t.created_by, t.source, t.weekly_id, t.completed_at, t.approved_at, t.approved_by, t.created_at, t.updated_at,
                CONCAT_WS(' ', o.first_name, o.last_name) AS owner_name
         FROM tasks t LEFT JOIN users o ON o.id = t.owner_id WHERE t.id = ?"
    );
    $t->execute([$id]);
    $task = $t->fetch();
    $c = $pdo->prepare('SELECT id, title, is_done, position FROM task_checklist_items WHERE task_id = ? ORDER BY position, id');
    $c->execute([$id]);
    $task['checklist'] = $c->fetchAll();
    $p = $pdo->prepare('SELECT user_id FROM task_participants WHERE task_id = ?');
    $p->execute([$id]);
    $task['participants'] = array_map('intval', $p->fetchAll(PDO::FETCH_COLUMN));
    return $task;
}

function sync_checklist(PDO $pdo, int $taskId, mixed $items): void
{
    if (!is_array($items)) {
        return;
    }
    $pdo->prepare('DELETE FROM task_checklist_items WHERE task_id = ?')->execute([$taskId]);
    $ins = $pdo->prepare('INSERT INTO task_checklist_items (task_id, title, is_done, position) VALUES (?, ?, ?, ?)');
    foreach (array_slice(array_values($items), 0, 100) as $i => $it) {
        $title = trim((string)($it['title'] ?? ''));
        if ($title !== '') {
            $ins->execute([$taskId, mb_substr($title, 0, 255), empty($it['is_done']) ? 0 : 1, $i]);
        }
    }
}

function sync_participants(PDO $pdo, int $taskId, mixed $ids): void
{
    if (!is_array($ids)) {
        return;
    }
    $pdo->prepare('DELETE FROM task_participants WHERE task_id = ?')->execute([$taskId]);
    $ins = $pdo->prepare('INSERT IGNORE INTO task_participants (task_id, user_id) VALUES (?, ?)');
    foreach (array_unique(array_slice($ids, 0, 100)) as $uid) {
        if (($uid = existing_user_id($pdo, $uid)) !== null) {
            $ins->execute([$taskId, $uid]);
        }
    }
}

if ($method === 'GET' && isset($_GET['activity'])) {
    [$vis, $params] = visibility($u);
    $stmt = $pdo->prepare(
        "SELECT a.action, a.created_at, t.title
         FROM activity_log a JOIN tasks t ON t.id = a.entity_id
         WHERE a.entity_type = 'task' AND $vis
         ORDER BY a.id DESC LIMIT 15"
    );
    $stmt->execute($params);
    json_response(['success' => true, 'activity' => $stmt->fetchAll()]);
}

if ($method === 'GET') {
    if ($id) {
        if (!load_task($pdo, $u, $id)) {
            json_response(['success' => false, 'message' => 'Aufgabe nicht gefunden'], 404);
        }
        json_response(['success' => true, 'task' => task_detail($pdo, $id)]);
    }

    [$vis, $params] = visibility($u);
    $where = "t.deleted_at IS NULL AND t.archived_at IS NULL AND $vis";

    // KPIs über ALLE sichtbaren Aufgaben, unabhängig von Filter und Limit.
    $k = $pdo->prepare(
        "SELECT
           SUM(t.status IN ('open','in_progress')) AS open_count,
           SUM(t.status = 'blocked') AS blocked,
           SUM(t.status = 'review') AS review,
           SUM(t.status NOT IN ('done','deferred') AND t.due_date IS NOT NULL AND t.due_date < CURDATE()) AS overdue
         FROM tasks t WHERE $where"
    );
    $k->execute($params);
    $kpi = $k->fetch();

    $filter = '';
    if (($s = enum_or($_GET, 'status', STATUSES, null)) !== null) {
        $filter .= ' AND t.status = :f_status';
        $params['f_status'] = $s;
    }
    if (($_GET['scope'] ?? '') === 'mine') {
        $filter .= ' AND (t.owner_id = :f_me OR t.reviewer_id = :f_me2)';
        $params['f_me'] = $u['id'];
        $params['f_me2'] = $u['id'];
    }
    $limit = max(1, min(200, (int)($_GET['limit'] ?? 100)));
    $offset = max(0, (int)($_GET['offset'] ?? 0));

    $stmt = $pdo->prepare(
        "SELECT t.id, t.title, t.status, t.priority, t.due_date, t.owner_id, t.reviewer_id, t.source, t.created_at,
                DATE_FORMAT(w.week_start, '%Y-%m-%d') AS weekly_week,
                CONCAT_WS(' ', o.first_name, o.last_name) AS owner_name,
                (t.status NOT IN ('done','deferred') AND t.due_date IS NOT NULL AND t.due_date < CURDATE()) AS is_overdue
         FROM tasks t LEFT JOIN users o ON o.id = t.owner_id LEFT JOIN weeklies w ON w.id = t.weekly_id
         WHERE $where $filter
         ORDER BY FIELD(t.priority,'critical','high','medium','low'), t.due_date IS NULL, t.due_date, t.id DESC
         LIMIT $limit OFFSET $offset"
    );
    $stmt->execute($params);
    $tasks = array_map(function (array $r): array {
        $r['id'] = (int)$r['id'];
        $r['is_overdue'] = (bool)$r['is_overdue'];
        return $r;
    }, $stmt->fetchAll());

    json_response([
        'success' => true,
        'tasks' => $tasks,
        'kpis' => [
            'open' => (int)$kpi['open_count'],
            'blocked' => (int)$kpi['blocked'],
            'review' => (int)$kpi['review'],
            'overdue' => (int)$kpi['overdue'],
        ],
    ]);
}

if ($method === 'POST') {
    $in = json_input();
    $title = trim((string)($in['title'] ?? ''));
    if ($title === '' || mb_strlen($title) > 255) {
        json_response(['success' => false, 'message' => 'Titel fehlt oder ist zu lang'], 400);
    }
    $status = enum_or($in, 'status', ['open', 'in_progress', 'blocked', 'deferred'], 'open');

    $source = enum_or($in, 'source', ['manual', 'weekly'], 'manual');

    $pdo->beginTransaction();
    $pdo->prepare(
        'INSERT INTO tasks (title, description, status, priority, owner_id, reviewer_id, created_by, due_date, source, weekly_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $title,
        isset($in['description']) ? (string)$in['description'] : null,
        $status,
        enum_or($in, 'priority', PRIORITIES, 'medium'),
        existing_user_id($pdo, $in['owner_id'] ?? null),
        existing_user_id($pdo, $in['reviewer_id'] ?? null),
        $u['id'],
        valid_date($in['due_date'] ?? null),
        $source,
        $source === 'weekly' ? (int)ensure_weekly($pdo, require_week($in['weekly_week'] ?? null), (int)$u['id'])['id'] : null,
    ]);
    $newId = (int)$pdo->lastInsertId();
    sync_checklist($pdo, $newId, $in['checklist'] ?? null);
    sync_participants($pdo, $newId, $in['participants'] ?? null);
    log_activity((int)$u['id'], 'task', $newId, 'created', null, $title);
    $pdo->commit();

    json_response(['success' => true, 'message' => 'Aufgabe erstellt', 'task' => task_detail($pdo, $newId)], 201);
}

if (in_array($method, ['PUT', 'PATCH'], true)) {
    if (!$id || !($task = load_task($pdo, $u, $id))) {
        json_response(['success' => false, 'message' => 'Aufgabe nicht gefunden'], 404);
    }
    $in = json_input();
    $set = [];
    $vals = [];

    if (array_key_exists('title', $in)) {
        $title = trim((string)$in['title']);
        if ($title === '' || mb_strlen($title) > 255) {
            json_response(['success' => false, 'message' => 'Titel fehlt oder ist zu lang'], 400);
        }
        $set[] = 'title = ?';
        $vals[] = $title;
    }
    if (array_key_exists('description', $in)) {
        $set[] = 'description = ?';
        $vals[] = $in['description'] === null ? null : (string)$in['description'];
    }
    if (array_key_exists('priority', $in)) {
        $set[] = 'priority = ?';
        $vals[] = enum_or($in, 'priority', PRIORITIES, $task['priority']);
    }
    if (array_key_exists('due_date', $in)) {
        $set[] = 'due_date = ?';
        $vals[] = valid_date($in['due_date']);
    }
    foreach (['owner_id', 'reviewer_id'] as $f) {
        if (array_key_exists($f, $in)) {
            $set[] = "$f = ?";
            $vals[] = existing_user_id($pdo, $in[$f]);
        }
    }

    $newStatus = enum_or($in, 'status', STATUSES, null);
    if ($newStatus !== null && $newStatus !== $task['status']) {
        if ($newStatus === 'done') {
            // Abschluss nur durch Geschäftsführung bzw. den eingetragenen Reviewer.
            $isReviewer = (int)$task['reviewer_id'] === (int)$u['id'];
            if (!can_approve($u) && !$isReviewer) {
                json_response(['success' => false, 'message' => 'Abschluss erfordert Freigabe durch GF oder Reviewer'], 403);
            }
            array_push($set, 'completed_at = NOW()', 'approved_at = NOW()', 'approved_by = ?');
            $vals[] = $u['id'];
        } elseif ($task['status'] === 'done') {
            array_push($set, 'completed_at = NULL', 'approved_at = NULL', 'approved_by = NULL');
        }
        $set[] = 'status = ?';
        $vals[] = $newStatus;
    }

    $pdo->beginTransaction();
    if ($set) {
        $vals[] = $id;
        $pdo->prepare('UPDATE tasks SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($vals);
    }
    sync_checklist($pdo, $id, $in['checklist'] ?? null);
    sync_participants($pdo, $id, $in['participants'] ?? null);
    $note = trim((string)($in['comment'] ?? ''));
    if ($note !== '' && mb_strlen($note) <= 5000) {
        $pdo->prepare("INSERT INTO comments (entity_type, entity_id, body, created_by) VALUES ('task', ?, ?, ?)")
            ->execute([$id, $note, $u['id']]);
    }
    if ($newStatus !== null && $newStatus !== $task['status']) {
        log_activity((int)$u['id'], 'task', $id, 'status_changed', $task['status'], $newStatus);
    } else {
        log_activity((int)$u['id'], 'task', $id, 'updated');
    }
    $pdo->commit();

    json_response(['success' => true, 'task' => task_detail($pdo, $id)]);
}

if ($method === 'DELETE') {
    if (!$id || !($task = load_task($pdo, $u, $id))) {
        json_response(['success' => false, 'message' => 'Aufgabe nicht gefunden'], 404);
    }
    if (!is_management($u) && (int)$task['created_by'] !== (int)$u['id']) {
        json_response(['success' => false, 'message' => 'Keine Berechtigung'], 403);
    }
    $pdo->prepare('UPDATE tasks SET deleted_at = NOW() WHERE id = ?')->execute([$id]);
    log_activity((int)$u['id'], 'task', $id, 'deleted', $task['title']);
    json_response(['success' => true]);
}

json_response(['success' => false, 'message' => 'Methode nicht erlaubt'], 405);
