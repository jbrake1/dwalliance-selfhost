<?php
declare(strict_types=1);
// /tasks (refs #100): to-do tasks, typed in or read from a whiteboard/notebook photo (/tasks/photo).
// Tasks start unassigned. People are added later through /tasks/assigned_to (only current team members).
require_once '/var/www/html/lib/DwTasks.php';

[$sent, $action, $session, $me, $brand, $db] = DwTasks::start('/tasks', 'TASK',
    ['create' => 'CREATE', 'read' => 'READ', 'update' => 'UPDATE', 'delete' => 'DELETE', 'search' => 'READ'],
    [
        'action' => 'required: create, read, update, delete, or search',
        'session' => 'required for every action',
        'id' => 'read, update, delete: the task id',
        'description' => 'create: required, up to 65000 characters. update: optional. search: optional text it contains (also q)',
        'location' => 'create/update: optional, up to 100 characters (e.g. stair or unit number). search: optional exact location',
        'status' => 'create/update: optional open (default), in_progress or done. search: optional filter',
        'source_file_id' => 'create: optional, the /files id of the photo the task was read from. search: optional filter',
        'source_line' => 'create: optional, the line as written on the photo, up to 500 characters',
        'source_line_no' => 'create: optional line number on the photo',
        'assign' => 'create: optional list of {person_id, team_id, role_description} (each person must be a current member of that team). Default: none, tasks start unassigned',
        'tasks' => 'create: optional list of task objects (same fields) to save a reviewed photo in one go, 1 to 100; all or nothing',
        'assigned_to' => 'search: optional person_id; mine: true = assigned to the session person; unassigned: true = nobody assigned',
        'date' => 'search: optional created day YYYY-MM-DD',
        'order' => 'search: ascend or descend by created (default descend)',
        'limit' => 'search: 1 to 100, default 100',
    ],
    [
        'create' => 'TASK CREATE. description required; location, status, source_file_id, source_line, source_line_no, assign optional. Or tasks: [...] for a batch. Returns id (or ids).',
        'read' => 'TASK READ. id → task with assigned_to (name, team), tools, materials, done.',
        'update' => 'TASK UPDATE. id and any of description, location, status.',
        'delete' => 'TASK DELETE. id → deletes the task and its assigned_to, tools, materials and done rows (history kept; notes and photos are not deleted).',
        'search' => 'TASK READ. Filters: status, q/description, location, source_file_id, assigned_to, mine, unassigned, date. Each task comes with assigned_to.',
    ]
);

/** Validate one task object from create (top level or one item of tasks[]). Returns a clean row. */
function taskInput(PDO $db, array $sent, array $t, string $brand): array
{
    $row = [
        'description' => DwTasks::text($t, 'description', 65000, true),
        'location' => DwTasks::text($t, 'location', 100),
        'status' => DwTasks::status($t) ?? 'open',
        'source_file_id' => DwTasks::id($t, 'source_file_id'),
        'source_line' => DwTasks::text($t, 'source_line', 500),
        'source_line_no' => null,
        'assign' => [],
    ];
    if (isset($t['source_line_no']) && $t['source_line_no'] !== '') {
        if (!is_numeric($t['source_line_no']) || (int)$t['source_line_no'] < 1 || (int)$t['source_line_no'] > 10000) {
            DwTasks::fail($sent, 'source_line_no must be a whole number from 1 to 10000', 400, 'bad_source_line_no');
        }
        $row['source_line_no'] = (int)$t['source_line_no'];
    }
    if ($row['source_file_id'] !== null && DwTasks::fileOnBrand($db, $brand, $row['source_file_id']) === null) {
        DwTasks::fail($sent, 'source_file_id is not a file on this brand', 404, 'file_not_found');
    }
    $assign = $t['assign'] ?? [];
    if (!is_array($assign) || count($assign) > 50) {
        DwTasks::fail($sent, 'assign must be a list of up to 50 {person_id, team_id} objects', 400, 'bad_assign');
    }
    $seen = [];
    foreach ($assign as $a) {
        if (!is_array($a)) {
            DwTasks::fail($sent, 'assign must be a list of {person_id, team_id} objects', 400, 'bad_assign');
        }
        $pid = DwTasks::id($a, 'person_id', true);
        $tid = DwTasks::id($a, 'team_id', true);
        if (isset($seen[$pid])) {
            continue;
        }
        $seen[$pid] = true;
        DwTasks::checkAssignable($db, $sent, $brand, '-', $pid, $tid);
        $row['assign'][] = ['person_id' => $pid, 'team_id' => $tid, 'role_description' => DwTasks::text($a, 'role_description', 200)];
    }
    return $row;
}

function insertTask(PDO $db, array $row, string $brand, string $me): string
{
    $id = Dw::randId();
    $db->prepare('INSERT INTO tasks (id, description, location, status, source_file_id, source_line, source_line_no, person_id, brand, created, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)')
        ->execute([$id, $row['description'], $row['location'], $row['status'], $row['source_file_id'], $row['source_line'], $row['source_line_no'], $me, $brand, $me]);
    DwTasks::archive($db, 'tasks', $id, 'INSERT');
    foreach ($row['assign'] as $a) {
        DwTasks::insertAssignment($db, $brand, $me, $id, $a['person_id'], $a['team_id'], $a['role_description']);
    }
    return $id;
}

if ($action === 'create') {
    if (array_key_exists('tasks', $sent)) {
        if (!is_array($sent['tasks']) || count($sent['tasks']) < 1 || count($sent['tasks']) > 100) {
            DwTasks::fail($sent, 'tasks must be a list of 1 to 100 task objects', 400, 'bad_tasks');
        }
        $rows = [];
        foreach ($sent['tasks'] as $t) {
            if (!is_array($t)) {
                DwTasks::fail($sent, 'tasks must be a list of task objects', 400, 'bad_tasks');
            }
            $rows[] = taskInput($db, $sent, $t, $brand);
        }
        $ids = DwTasks::tx($db, $sent, $action, fn() => array_map(fn($r) => insertTask($db, $r, $brand, $me), $rows));
        DwTasks::ok(['message' => 'OK create success', 'ids' => $ids, 'count' => count($ids)]);
    }
    $row = taskInput($db, $sent, $sent, $brand);
    $id = DwTasks::tx($db, $sent, $action, fn() => insertTask($db, $row, $brand, $me));
    DwTasks::ok(['message' => 'OK create success', 'id' => $id, 'assigned' => count($row['assign'])]);
}

if ($action === 'search') {
    $text = DwTasks::text($sent, 'q', 200) ?? DwTasks::text($sent, 'description', 200);
    $loc = DwTasks::text($sent, 'location', 100);
    $status = DwTasks::status($sent);
    $fileId = DwTasks::id($sent, 'source_file_id');
    $assignedTo = DwTasks::id($sent, 'assigned_to');
    if (DwTasks::boolField($sent, 'mine', false)) {
        $assignedTo = $me;
    }
    $unassigned = DwTasks::boolField($sent, 'unassigned', false);
    $order = DwTasks::order($sent);
    $limit = DwTasks::limit($sent);
    $sql = 'SELECT ' . DwTasks::TASK_COLS . ' FROM tasks WHERE brand = ?';
    $vals = [$brand];
    if ($text !== null) {
        $sql .= " AND description LIKE ? ESCAPE '\\\\'";
        $vals[] = DwTasks::like($text);
    }
    if ($loc !== null) {
        $sql .= ' AND location = ?';
        $vals[] = $loc;
    }
    if ($status !== null) {
        $sql .= ' AND status = ?';
        $vals[] = $status;
    }
    if ($fileId !== null) {
        $sql .= ' AND source_file_id = ?';
        $vals[] = $fileId;
    }
    if ($assignedTo !== null) {
        $sql .= ' AND EXISTS (SELECT 1 FROM task_assigned_to a WHERE a.task_id = tasks.id AND a.brand = tasks.brand AND a.person_id = ?)';
        $vals[] = $assignedTo;
    }
    if ($unassigned) {
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM task_assigned_to a WHERE a.task_id = tasks.id AND a.brand = tasks.brand)';
    }
    if (($date = DwTasks::text($sent, 'date', 10)) !== null) {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$day || $day->format('Y-m-d') !== $date) {
            DwTasks::fail($sent, 'date must be YYYY-MM-DD', 400, 'bad_date');
        }
        $sql .= ' AND created >= ? AND created < ?';
        array_push($vals, $date . ' 00:00:00', $day->modify('+1 day')->format('Y-m-d') . ' 00:00:00');
    }
    $sql .= ' ORDER BY created ' . $order . ', source_line_no ' . ($order === 'DESC' ? 'ASC' : 'ASC') . ', id ' . $order . ' LIMIT ' . $limit;
    $q = $db->prepare($sql);
    $q->execute($vals);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $who = DwTasks::assignees($db, $brand, array_column($rows, 'id'));
    DwTasks::ok(['tasks' => array_map(fn($r) => $r + ['assigned_to' => $who[$r['id']] ?? []], $rows)]);
}

$id = DwTasks::id($sent, 'id', true);
$task = DwTasks::needTask($db, $sent, $brand, $id);

if ($action === 'read') {
    $sub = function (string $table, string $cols) use ($db, $brand, $id): array {
        $q = $db->prepare('SELECT ' . $cols . ' FROM ' . $table . ' WHERE task_id = ? AND brand = ? ORDER BY created, id');
        $q->execute([$id, $brand]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    };
    DwTasks::ok(['task' => $task + [
        'assigned_to' => DwTasks::assignees($db, $brand, [$id])[$id] ?? [],
        'tools' => $sub('task_tools', 'id, task_id, tools, person_id, created, created_by'),
        'materials' => $sub('task_materials', 'id, task_id, materials, quantity, person_id, created, created_by'),
        'done' => $sub('task_done', 'id, task_id, note_id, comment, person_id, created, created_by'),
    ]]);
}

if ($action === 'delete') {
    $counts = DwTasks::tx($db, $sent, $action, function () use ($db, $id, $brand) {
        $c = [];
        foreach (['task_assigned_to', 'task_tools', 'task_materials', 'task_done'] as $t) {
            $c[$t] = DwTasks::deleteLinked($db, $t, 'task_id', $id, $brand);
        }
        DwTasks::archive($db, 'tasks', $id, 'DELETE');
        $db->prepare('DELETE FROM tasks WHERE id = ? AND brand = ?')->execute([$id, $brand]);
        return $c;
    });
    DwTasks::ok(['message' => 'OK delete success', 'id' => $id, 'removed' => $counts]);
}

// update
$sets = [];
$vals = [];
if (($d = DwTasks::text($sent, 'description', 65000)) !== null) {
    $sets[] = 'description = ?';
    $vals[] = $d;
}
if (array_key_exists('location', $sent)) {
    $sets[] = 'location = ?';
    $vals[] = DwTasks::text($sent, 'location', 100, false, true) ?: null;
}
if (($s = DwTasks::status($sent)) !== null) {
    $sets[] = 'status = ?';
    $vals[] = $s;
}
if ($sets === []) {
    DwTasks::fail($sent, 'nothing to update: send description, location or status', 400, 'nothing_to_update');
}
DwTasks::tx($db, $sent, $action, function () use ($db, $id, $brand, $sets, $vals) {
    DwTasks::archive($db, 'tasks', $id, 'UPDATE');
    $db->prepare('UPDATE tasks SET ' . implode(', ', $sets) . ' WHERE id = ? AND brand = ?')->execute(array_merge($vals, [$id, $brand]));
});
DwTasks::ok(['message' => 'OK update success', 'id' => $id]);
