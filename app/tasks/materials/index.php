<?php
declare(strict_types=1);
// /tasks/materials (refs #100): materials needed for a task, with an optional quantity.
require_once '/var/www/html/lib/DwTasks.php';

const TABLE = 'task_materials';
const FIELD = 'materials';
const HAS_QTY = true;
const COLS = 'id, task_id, materials, quantity, person_id, created, created_by';

[$sent, $action, $session, $me, $brand, $db] = DwTasks::start('/tasks/' . FIELD, 'TASK',
    ['create' => 'UPDATE', 'read' => 'READ', 'update' => 'UPDATE', 'delete' => 'UPDATE', 'search' => 'READ'],
    [
        'action' => 'required: create, read, update, delete, or search',
        'session' => 'required for every action',
        'id' => 'read, update, delete: the row id',
        'task_id' => 'create: required. search: optional filter',
        FIELD => 'create: required text, up to 65000 characters. update: optional',
    ] + (HAS_QTY ? ['quantity' => 'create/update: optional, up to 50 characters (e.g. "2 gal", "12")'] : []) + [
        'limit' => 'search: 1 to 100, default 100',
    ],
    [
        'create' => 'TASK UPDATE. task_id, ' . FIELD . (HAS_QTY ? ', optional quantity' : '') . '.',
        'read' => 'TASK READ. id.',
        'update' => 'TASK UPDATE. id and ' . FIELD . (HAS_QTY ? ' and/or quantity' : '') . '.',
        'delete' => 'TASK UPDATE. id (history kept).',
        'search' => 'TASK READ. Optional task_id, q (text contains).',
    ]
);

if ($action === 'create') {
    $taskId = DwTasks::id($sent, 'task_id', true);
    $text = DwTasks::text($sent, FIELD, 65000, true);
    $qty = HAS_QTY ? DwTasks::text($sent, 'quantity', 50) : null;
    DwTasks::needTask($db, $sent, $brand, $taskId);
    $id = Dw::randId();
    DwTasks::tx($db, $sent, $action, function () use ($db, $id, $taskId, $text, $qty, $brand, $me) {
        if (HAS_QTY) {
            $db->prepare('INSERT INTO ' . TABLE . ' (id, task_id, ' . FIELD . ', quantity, person_id, brand, created, created_by) VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)')->execute([$id, $taskId, $text, $qty, $me, $brand, $me]);
        } else {
            $db->prepare('INSERT INTO ' . TABLE . ' (id, task_id, ' . FIELD . ', person_id, brand, created, created_by) VALUES (?, ?, ?, ?, ?, NOW(), ?)')->execute([$id, $taskId, $text, $me, $brand, $me]);
        }
        DwTasks::archive($db, TABLE, $id, 'INSERT');
    });
    DwTasks::ok(['message' => 'OK create success', 'id' => $id]);
}

if ($action === 'search') {
    $sql = 'SELECT ' . COLS . ' FROM ' . TABLE . ' WHERE brand = ?';
    $vals = [$brand];
    if (($t = DwTasks::id($sent, 'task_id')) !== null) {
        $sql .= ' AND task_id = ?';
        $vals[] = $t;
    }
    if (($q = DwTasks::text($sent, 'q', 200)) !== null) {
        $sql .= ' AND ' . FIELD . " LIKE ? ESCAPE '\\\\'";
        $vals[] = DwTasks::like($q);
    }
    $sql .= ' ORDER BY created, id LIMIT ' . DwTasks::limit($sent);
    $st = $db->prepare($sql);
    $st->execute($vals);
    DwTasks::ok([FIELD => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

$id = DwTasks::id($sent, 'id', true);
$st = $db->prepare('SELECT ' . COLS . ' FROM ' . TABLE . ' WHERE id = ? AND brand = ?');
$st->execute([$id, $brand]);
$row = $st->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    DwTasks::fail($sent, FIELD . ' row not found', 404, 'not_found');
}
if ($action === 'read') {
    DwTasks::ok([FIELD => $row]);
}
if ($action === 'delete') {
    DwTasks::tx($db, $sent, $action, function () use ($db, $id, $brand) {
        DwTasks::archive($db, TABLE, $id, 'DELETE');
        $db->prepare('DELETE FROM ' . TABLE . ' WHERE id = ? AND brand = ?')->execute([$id, $brand]);
    });
    DwTasks::ok(['message' => 'OK delete success', 'id' => $id]);
}
$sets = [];
$vals = [];
if (($t = DwTasks::text($sent, FIELD, 65000)) !== null) {
    $sets[] = FIELD . ' = ?';
    $vals[] = $t;
}
if (HAS_QTY && array_key_exists('quantity', $sent)) {
    $sets[] = 'quantity = ?';
    $vals[] = DwTasks::text($sent, 'quantity', 50, false, true) ?: null;
}
if ($sets === []) {
    DwTasks::fail($sent, 'nothing to update: send ' . FIELD . (HAS_QTY ? ' or quantity' : ''), 400, 'nothing_to_update');
}
DwTasks::tx($db, $sent, $action, function () use ($db, $id, $brand, $sets, $vals) {
    DwTasks::archive($db, TABLE, $id, 'UPDATE');
    $db->prepare('UPDATE ' . TABLE . ' SET ' . implode(', ', $sets) . ' WHERE id = ? AND brand = ?')->execute(array_merge($vals, [$id, $brand]));
});
DwTasks::ok(['message' => 'OK update success', 'id' => $id]);
