<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/app.php';

$u = require_login();
$pdo = db();

if (is_management($u)) {
    $vis = '1=1';
    $p = [];
} else {
    $vis = '(t.owner_id = :v1 OR t.reviewer_id = :v2 OR t.created_by = :v3
             OR EXISTS (SELECT 1 FROM task_participants x WHERE x.task_id = t.id AND x.user_id = :v4))';
    $p = ['v1' => $u['id'], 'v2' => $u['id'], 'v3' => $u['id'], 'v4' => $u['id']];
}

$stmt = $pdo->prepare(
    "SELECT
       COALESCE(SUM(t.status IN ('open','in_progress','blocked')), 0) AS open_tasks,
       COALESCE(SUM(t.status = 'review'), 0) AS review_tasks,
       COALESCE(SUM(t.status NOT IN ('done','deferred') AND t.due_date IS NOT NULL AND t.due_date < CURDATE()), 0) AS overdue_tasks,
       COALESCE(SUM(t.status = 'blocked'), 0) AS blocked_tasks
     FROM tasks t WHERE t.deleted_at IS NULL AND t.archived_at IS NULL AND $vis"
);
$stmt->execute($p);
$data = array_map('intval', $stmt->fetch());

$data['carry_over_items'] = (int)$pdo->query(
    "SELECT COUNT(*) FROM agenda_items
     WHERE deleted_at IS NULL AND archived_at IS NULL AND status IN ('open','in_progress') AND carry_over_count > 0"
)->fetchColumn();

$n = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL');
$n->execute([$u['id']]);
$data['unread_notifications'] = (int)$n->fetchColumn();

$ownerName = "CONCAT_WS(' ', o.first_name, o.last_name)";
$base = "FROM tasks t LEFT JOIN users o ON o.id = t.owner_id
         WHERE t.deleted_at IS NULL AND t.archived_at IS NULL AND $vis";

// Kritische Punkte: überfällig, blockiert oder Priorität kritisch (nicht erledigt/zurückgestellt).
$s = $pdo->prepare(
    "SELECT t.id, t.title, t.status, t.priority, t.due_date, $ownerName AS owner_name,
            (t.due_date IS NOT NULL AND t.due_date < CURDATE()) AS is_overdue
     $base AND t.status NOT IN ('done','deferred')
       AND (t.status = 'blocked' OR t.priority = 'critical' OR (t.due_date IS NOT NULL AND t.due_date < CURDATE()))
     ORDER BY (t.due_date IS NOT NULL AND t.due_date < CURDATE()) DESC, FIELD(t.priority,'critical','high','medium','low'), t.due_date
     LIMIT 6"
);
$s->execute($p);
$data['critical'] = $s->fetchAll();

// Meine nächsten Aufgaben.
$s = $pdo->prepare(
    "SELECT t.id, t.title, t.status, t.priority, t.due_date
     FROM tasks t WHERE t.deleted_at IS NULL AND t.archived_at IS NULL
       AND t.owner_id = ? AND t.status IN ('open','in_progress','blocked','review')
     ORDER BY t.due_date IS NULL, t.due_date, FIELD(t.priority,'critical','high','medium','low') LIMIT 5"
);
$s->execute([$u['id']]);
$data['my_tasks'] = $s->fetchAll();

// Status-Verteilung (sichtbare Aufgaben).
$s = $pdo->prepare("SELECT t.status, COUNT(*) AS n $base GROUP BY t.status");
$s->execute($p);
$data['status_counts'] = array_map('intval', array_column($s->fetchAll(), 'n', 'status'));

// Weekly der laufenden Woche.
$monday = date('Y-m-d', strtotime('monday this week'));
$w = $pdo->prepare('SELECT id, status FROM weeklies WHERE week_start = ? AND deleted_at IS NULL');
$w->execute([$monday]);
$weekly = $w->fetch();
$data['weekly'] = ['week' => $monday, 'exists' => false, 'status' => null, 'agenda' => 0, 'decisions' => 0, 'participants' => 0];
if ($weekly) {
    $c = $pdo->prepare(
        "SELECT SUM(category = 'custom') AS agenda, SUM(category = 'decision') AS decisions
         FROM agenda_items WHERE weekly_id = ? AND deleted_at IS NULL"
    );
    $c->execute([$weekly['id']]);
    $cnt = $c->fetch();
    $pc = $pdo->prepare('SELECT COUNT(*) FROM weekly_participants WHERE weekly_id = ?');
    $pc->execute([$weekly['id']]);
    $data['weekly'] = ['week' => $monday, 'exists' => true, 'status' => $weekly['status'],
        'agenda' => (int)$cnt['agenda'], 'decisions' => (int)$cnt['decisions'], 'participants' => (int)$pc->fetchColumn()];
}

// GF-Sicht: Freigaben, die auf Entscheidung warten.
if (can_approve($u)) {
    $r = $pdo->query(
        "SELECT t.id, t.title, t.priority, t.due_date, $ownerName AS owner_name
         FROM tasks t LEFT JOIN users o ON o.id = t.owner_id
         WHERE t.status = 'review' AND t.deleted_at IS NULL AND t.archived_at IS NULL
         ORDER BY FIELD(t.priority,'critical','high','medium','low'), t.id LIMIT 20"
    );
    $data['pending_approvals'] = $r->fetchAll();
}

$data['can_approve'] = can_approve($u);

json_response(['success' => true, 'data' => $data]);
