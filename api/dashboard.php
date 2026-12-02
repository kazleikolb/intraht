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

// Module noch nicht im Schema; Frontend erwartet die Felder.
$data['crisis_red'] = 0;
$data['workflows_active'] = 0;

// GF-Sicht: Freigaben, die auf Entscheidung warten.
if (can_approve($u)) {
    $r = $pdo->query(
        "SELECT t.id, t.title, t.priority, t.due_date
         FROM tasks t WHERE t.status = 'review' AND t.deleted_at IS NULL
         ORDER BY FIELD(t.priority,'critical','high','medium','low'), t.id LIMIT 10"
    );
    $data['pending_approvals'] = $r->fetchAll();
}

json_response(['success' => true, 'data' => $data]);
