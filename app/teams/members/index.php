<?php
declare(strict_types=1);
// /teams/members (refs #100): put employees into teams. Only employees of the brand can be members.
require_once '/var/www/html/lib/DwTasks.php';

[$sent, $action, $session, $me, $brand, $db] = DwTasks::start('/teams/members', 'TEAM',
    ['create' => 'CREATE', 'read' => 'READ', 'update' => 'UPDATE', 'delete' => 'DELETE', 'search' => 'READ'],
    [
        'action' => 'required: create, read, update, delete, or search',
        'session' => 'required for every action',
        'id' => 'read, update, delete: the membership id',
        'team_id' => 'create: required. search: optional filter',
        'person_id' => 'create: required, must be an employee (/employees). search: optional filter',
        'role_description' => 'create/update: optional role in the team, up to 200 characters',
        'limit' => 'search: 1 to 100, default 100',
    ],
    [
        'create' => 'TEAM CREATE. team_id, person_id (an employee), optional role_description. Once per person per team (409 already_member).',
        'read' => 'TEAM READ. id → membership with name.',
        'update' => 'TEAM UPDATE. id, role_description.',
        'delete' => 'TEAM DELETE. id → removes the person from the team (history kept; past task assignments stay).',
        'search' => 'TEAM READ. Optional team_id, person_id. Returns memberships with name and team_name.',
    ]
);

const TM_COLS = 'm.id, m.team_id, m.person_id, m.role_description, m.created, m.created_by, t.name AS team_name';

function tmOut(PDO $db, string $brand, array $rows): array
{
    $names = DwTasks::names($db, $brand, array_column($rows, 'person_id'));
    return array_map(fn($r) => $r + ['name' => $names[$r['person_id']] ?? null], $rows);
}

if ($action === 'create') {
    $teamId = DwTasks::id($sent, 'team_id', true);
    $personId = DwTasks::id($sent, 'person_id', true);
    $role = DwTasks::text($sent, 'role_description', 200);
    if (DwTasks::team($db, $brand, $teamId) === null) {
        DwTasks::fail($sent, 'team not found', 404, 'team_not_found');
    }
    if (DwTasks::employeeId($db, $brand, $personId) === null) {
        DwTasks::fail($sent, 'only employees of the brand can be team members: make this person an employee first (/employees create)', 409, 'not_employee');
    }
    if (DwTasks::isMember($db, $brand, $teamId, $personId)) {
        DwTasks::fail($sent, 'this person is already in that team', 409, 'already_member');
    }
    $id = Dw::randId();
    DwTasks::tx($db, $sent, $action, function () use ($db, $id, $teamId, $personId, $role, $brand, $me) {
        $db->prepare('INSERT INTO team_members (id, team_id, person_id, role_description, brand, created, created_by) VALUES (?, ?, ?, ?, ?, NOW(), ?)')->execute([$id, $teamId, $personId, $role, $brand, $me]);
        DwTasks::archive($db, 'team_members', $id, 'INSERT');
    });
    DwTasks::ok(['message' => 'OK create success', 'id' => $id]);
}

if ($action === 'search') {
    $teamId = DwTasks::id($sent, 'team_id');
    $personId = DwTasks::id($sent, 'person_id');
    $limit = DwTasks::limit($sent);
    $sql = 'SELECT ' . TM_COLS . ' FROM team_members m JOIN teams t ON t.id = m.team_id AND t.brand = m.brand WHERE m.brand = ?';
    $vals = [$brand];
    if ($teamId !== null) {
        $sql .= ' AND m.team_id = ?';
        $vals[] = $teamId;
    }
    if ($personId !== null) {
        $sql .= ' AND m.person_id = ?';
        $vals[] = $personId;
    }
    $sql .= ' ORDER BY t.name, m.created, m.id LIMIT ' . $limit;
    $q = $db->prepare($sql);
    $q->execute($vals);
    DwTasks::ok(['team_members' => tmOut($db, $brand, $q->fetchAll(PDO::FETCH_ASSOC))]);
}

$id = DwTasks::id($sent, 'id', true);
$q = $db->prepare('SELECT ' . TM_COLS . ' FROM team_members m JOIN teams t ON t.id = m.team_id AND t.brand = m.brand WHERE m.id = ? AND m.brand = ?');
$q->execute([$id, $brand]);
$row = $q->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    DwTasks::fail($sent, 'team member not found', 404, 'team_member_not_found');
}
if ($action === 'read') {
    DwTasks::ok(['team_member' => tmOut($db, $brand, [$row])[0]]);
}
if ($action === 'delete') {
    DwTasks::tx($db, $sent, $action, function () use ($db, $id, $brand) {
        DwTasks::archive($db, 'team_members', $id, 'DELETE');
        $db->prepare('DELETE FROM team_members WHERE id = ? AND brand = ?')->execute([$id, $brand]);
    });
    DwTasks::ok(['message' => 'OK delete success', 'id' => $id]);
}
if (!array_key_exists('role_description', $sent)) {
    DwTasks::fail($sent, 'nothing to update: send role_description', 400, 'nothing_to_update');
}
$role = DwTasks::text($sent, 'role_description', 200, false, true) ?: null;
DwTasks::tx($db, $sent, $action, function () use ($db, $id, $brand, $role) {
    DwTasks::archive($db, 'team_members', $id, 'UPDATE');
    $db->prepare('UPDATE team_members SET role_description = ? WHERE id = ? AND brand = ?')->execute([$role, $id, $brand]);
});
DwTasks::ok(['message' => 'OK update success', 'id' => $id]);
