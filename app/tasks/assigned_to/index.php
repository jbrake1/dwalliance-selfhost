<?php
declare(strict_types=1);
// /tasks/assigned_to (refs #100): put named people on a task. Never a whole team.
// person_id is required and must be a current member of team_id (the team they were picked through) - checked here.
// People from different teams can be on the same task.
require_once '/var/www/html/lib/DwTasks.php';

[$sent, $action, $session, $me, $brand, $db] = DwTasks::start('/tasks/assigned_to', 'TASK',
    ['create' => 'UPDATE', 'read' => 'READ', 'update' => 'UPDATE', 'delete' => 'UPDATE', 'search' => 'READ'],
    [
        'action' => 'required: create, read, update, delete, or search',
        'session' => 'required for every action',
        'id' => 'read, update, delete: the assignment id',
        'task_id' => 'create: required. search: optional filter',
        'person_id' => 'create: required, a current member of team_id. search: optional filter',
        'team_id' => 'create: required, the team the person was picked through. search: optional filter',
        'role_description' => 'create/update: optional, up to 200 characters',
        'limit' => 'search: 1 to 100, default 100',
    ],
    [
        'create' => 'TASK UPDATE. task_id, person_id, team_id (+ role_description). 409 not_team_member / not_employee / already_assigned.',
        'read' => 'TASK READ. id.',
        'update' => 'TASK UPDATE. id, role_description.',
        'delete' => 'TASK UPDATE. id → takes the person off the task (history kept).',
        'search' => 'TASK READ. Optional task_id, person_id, team_id.',
    ]
);

const A_COLS = 'a.id, a.task_id, a.person_id, a.team_id, a.role_description, a.created, a.created_by, t.name AS team_name';
const A_FROM = ' FROM task_assigned_to a LEFT JOIN teams t ON t.id = a.team_id AND t.brand = a.brand';

function aOut(PDO $db, string $brand, array $rows): array
{
    $names = DwTasks::names($db, $brand, array_column($rows, 'person_id'));
    return array_map(fn($r) => $r + ['name' => $names[$r['person_id']] ?? null], $rows);
}

if ($action === 'create') {
    $taskId = DwTasks::id($sent, 'task_id', true);
    $personId = DwTasks::id($sent, 'person_id', true);
    $teamId = DwTasks::id($sent, 'team_id', true);
    $role = DwTasks::text($sent, 'role_description', 200);
    DwTasks::needTask($db, $sent, $brand, $taskId);
    DwTasks::checkAssignable($db, $sent, $brand, $taskId, $personId, $teamId);
    $id = DwTasks::tx($db, $sent, $action, fn() => DwTasks::insertAssignment($db, $brand, $me, $taskId, $personId, $teamId, $role));
    DwTasks::ok(['message' => 'OK create success', 'id' => $id]);
}

if ($action === 'search') {
    $sql = 'SELECT ' . A_COLS . A_FROM . ' WHERE a.brand = ?';
    $vals = [$brand];
    foreach (['task_id', 'person_id', 'team_id'] as $k) {
        if (($v = DwTasks::id($sent, $k)) !== null) {
            $sql .= ' AND a.' . $k . ' = ?';
            $vals[] = $v;
        }
    }
    $sql .= ' ORDER BY a.created, a.id LIMIT ' . DwTasks::limit($sent);
    $q = $db->prepare($sql);
    $q->execute($vals);
    DwTasks::ok(['assigned_to' => aOut($db, $brand, $q->fetchAll(PDO::FETCH_ASSOC))]);
}

$id = DwTasks::id($sent, 'id', true);
$q = $db->prepare('SELECT ' . A_COLS . A_FROM . ' WHERE a.id = ? AND a.brand = ?');
$q->execute([$id, $brand]);
$row = $q->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    DwTasks::fail($sent, 'assignment not found', 404, 'assignment_not_found');
}
if ($action === 'read') {
    DwTasks::ok(['assigned_to' => aOut($db, $brand, [$row])[0]]);
}
if ($action === 'delete') {
    DwTasks::tx($db, $sent, $action, function () use ($db, $id, $brand) {
        DwTasks::archive($db, 'task_assigned_to', $id, 'DELETE');
        $db->prepare('DELETE FROM task_assigned_to WHERE id = ? AND brand = ?')->execute([$id, $brand]);
    });
    DwTasks::ok(['message' => 'OK delete success', 'id' => $id]);
}
if (!array_key_exists('role_description', $sent)) {
    DwTasks::fail($sent, 'nothing to update: send role_description (to change the person or team, delete and create)', 400, 'nothing_to_update');
}
$role = DwTasks::text($sent, 'role_description', 200, false, true) ?: null;
DwTasks::tx($db, $sent, $action, function () use ($db, $id, $brand, $role) {
    DwTasks::archive($db, 'task_assigned_to', $id, 'UPDATE');
    $db->prepare('UPDATE task_assigned_to SET role_description = ? WHERE id = ? AND brand = ?')->execute([$role, $id, $brand]);
});
DwTasks::ok(['message' => 'OK update success', 'id' => $id]);
