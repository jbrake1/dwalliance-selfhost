<?php
declare(strict_types=1);
// /tasks/done (refs #100): link a task to the work log of the work done - a /notes note (text, GPS, photos via
// /note_files) - plus a comment. Like note_files. By default creating a link also marks the task done.
require_once '/var/www/html/lib/DwTasks.php';

[$sent, $action, $session, $me, $brand, $db] = DwTasks::start('/tasks/done', 'TASK',
    ['create' => 'UPDATE', 'read' => 'READ', 'update' => 'UPDATE', 'delete' => 'UPDATE', 'search' => 'READ'],
    [
        'action' => 'required: create, read, update, delete, or search',
        'session' => 'required for every action',
        'id' => 'read, update, delete: the link id',
        'task_id' => 'create: required. search: optional filter',
        'note_id' => 'create: required, a /notes note of the session person on this brand (the work log). search: optional filter',
        'comment' => 'create/update: optional, up to 65000 characters',
        'mark_done' => 'create: optional true (default) sets the task status to done; false only links the note',
        'limit' => 'search: 1 to 100, default 100',
    ],
    [
        'create' => 'TASK UPDATE. task_id, note_id (your note), optional comment, mark_done (default true). Once per task and note (409 already_linked).',
        'read' => 'TASK READ. id.',
        'update' => 'TASK UPDATE. id, comment.',
        'delete' => 'TASK UPDATE. id → removes the link (the note itself stays; task status is not changed).',
        'search' => 'TASK READ. Optional task_id, note_id.',
    ]
);

const COLS = 'id, task_id, note_id, comment, person_id, created, created_by';

if ($action === 'create') {
    $taskId = DwTasks::id($sent, 'task_id', true);
    $noteId = DwTasks::id($sent, 'note_id', true);
    $comment = DwTasks::text($sent, 'comment', 65000);
    $markDone = DwTasks::boolField($sent, 'mark_done', true);
    $task = DwTasks::needTask($db, $sent, $brand, $taskId);
    $q = $db->prepare('SELECT 1 FROM notes WHERE id = ? AND person_id = ? AND brand = ?');
    $q->execute([$noteId, $me, $brand]);
    if (!$q->fetchColumn()) {
        DwTasks::fail($sent, 'note not found: note_id must be one of your notes on this brand (/notes create)', 404, 'note_not_found');
    }
    $q = $db->prepare('SELECT id FROM task_done WHERE task_id = ? AND note_id = ? AND brand = ?');
    $q->execute([$taskId, $noteId, $brand]);
    if (($dup = $q->fetchColumn()) !== false) {
        DwTasks::fail($sent, 'that note is already linked to this task', 409, 'already_linked', ['existing_id' => $dup]);
    }
    $id = Dw::randId();
    DwTasks::tx($db, $sent, $action, function () use ($db, $id, $taskId, $noteId, $comment, $markDone, $task, $brand, $me) {
        $db->prepare('INSERT INTO task_done (id, task_id, note_id, comment, person_id, brand, created, created_by) VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)')->execute([$id, $taskId, $noteId, $comment, $me, $brand, $me]);
        DwTasks::archive($db, 'task_done', $id, 'INSERT');
        if ($markDone && $task['status'] !== 'done') {
            DwTasks::archive($db, 'tasks', $taskId, 'UPDATE');
            $db->prepare("UPDATE tasks SET status = 'done' WHERE id = ? AND brand = ?")->execute([$taskId, $brand]);
        }
    });
    DwTasks::ok(['message' => 'OK create success', 'id' => $id, 'task_status' => $markDone ? 'done' : $task['status']]);
}

if ($action === 'search') {
    $sql = 'SELECT ' . COLS . ' FROM task_done WHERE brand = ?';
    $vals = [$brand];
    foreach (['task_id', 'note_id'] as $k) {
        if (($v = DwTasks::id($sent, $k)) !== null) {
            $sql .= ' AND ' . $k . ' = ?';
            $vals[] = $v;
        }
    }
    $sql .= ' ORDER BY created, id LIMIT ' . DwTasks::limit($sent);
    $q = $db->prepare($sql);
    $q->execute($vals);
    DwTasks::ok(['done' => $q->fetchAll(PDO::FETCH_ASSOC)]);
}

$id = DwTasks::id($sent, 'id', true);
$q = $db->prepare('SELECT ' . COLS . ' FROM task_done WHERE id = ? AND brand = ?');
$q->execute([$id, $brand]);
$row = $q->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    DwTasks::fail($sent, 'done link not found', 404, 'done_not_found');
}
if ($action === 'read') {
    DwTasks::ok(['done' => $row]);
}
if ($action === 'delete') {
    DwTasks::tx($db, $sent, $action, function () use ($db, $id, $brand) {
        DwTasks::archive($db, 'task_done', $id, 'DELETE');
        $db->prepare('DELETE FROM task_done WHERE id = ? AND brand = ?')->execute([$id, $brand]);
    });
    DwTasks::ok(['message' => 'OK delete success', 'id' => $id]);
}
if (!array_key_exists('comment', $sent)) {
    DwTasks::fail($sent, 'nothing to update: send comment', 400, 'nothing_to_update');
}
$comment = DwTasks::text($sent, 'comment', 65000, false, true) ?: null;
DwTasks::tx($db, $sent, $action, function () use ($db, $id, $brand, $comment) {
    DwTasks::archive($db, 'task_done', $id, 'UPDATE');
    $db->prepare('UPDATE task_done SET comment = ? WHERE id = ? AND brand = ?')->execute([$comment, $id, $brand]);
});
DwTasks::ok(['message' => 'OK update success', 'id' => $id]);
