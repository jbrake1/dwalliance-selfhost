<?php
declare(strict_types=1);
// /teams (refs #100): named teams of employees. Teams give roles, responsibilities and domains of work.
// Tasks are never assigned to a team: the + picker uses a team only to filter its members.
require_once '/var/www/html/lib/DwTasks.php';

[$sent, $action, $session, $me, $brand, $db] = DwTasks::start('/teams', 'TEAM',
    ['create' => 'CREATE', 'read' => 'READ', 'update' => 'UPDATE', 'delete' => 'DELETE', 'search' => 'READ'],
    [
        'action' => 'required: create, read, update, delete, or search',
        'session' => 'required for every action',
        'id' => 'read, update, delete: the team id',
        'name' => 'create: required, up to 100 characters, unique on the brand. update: optional. search: optional text the name contains',
        'description' => 'create/update: optional, up to 255 characters ("" clears it on update)',
        'is_default' => 'create/update: optional true/false. One default team per brand; its members are pre-selected when tasks come from a photo',
        'order' => 'search: ascend or descend by name (default ascend)',
        'limit' => 'search: 1 to 100, default 100',
    ],
    [
        'create' => 'TEAM CREATE. name required; description, is_default optional. Returns id.',
        'read' => 'TEAM READ. id → team with members (person_id, name, role_description).',
        'update' => 'TEAM UPDATE. id and any of name, description, is_default.',
        'delete' => 'TEAM DELETE. id → deletes the team and its memberships (history kept). Past task assignments stay.',
        'search' => 'TEAM READ. Optional name (contains), is_default. Returns teams with member_count.',
    ]
);

function members(PDO $db, string $brand, string $teamId): array
{
    $q = $db->prepare('SELECT id, team_id, person_id, role_description, created, created_by FROM team_members WHERE team_id = ? AND brand = ? ORDER BY created, id');
    $q->execute([$teamId, $brand]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $names = DwTasks::names($db, $brand, array_column($rows, 'person_id'));
    return array_map(fn($r) => $r + ['name' => $names[$r['person_id']] ?? null], $rows);
}

function nameTaken(PDO $db, string $brand, string $name, ?string $except = null): bool
{
    $q = $db->prepare('SELECT id FROM teams WHERE brand = ? AND name = ?');
    $q->execute([$brand, $name]);
    $v = $q->fetchColumn();
    return $v !== false && $v !== $except;
}

if ($action === 'create') {
    $name = DwTasks::text($sent, 'name', 100, true);
    $desc = DwTasks::text($sent, 'description', 255);
    $def = DwTasks::boolField($sent, 'is_default', false);
    if (nameTaken($db, $brand, $name)) {
        DwTasks::fail($sent, 'a team with that name already exists', 409, 'team_name_taken');
    }
    $id = Dw::randId();
    DwTasks::tx($db, $sent, $action, function () use ($db, $id, $name, $desc, $def, $brand, $me) {
        if ($def) {
            clearDefault($db, $brand);
        }
        $db->prepare('INSERT INTO teams (id, name, description, is_default, brand, created, created_by) VALUES (?, ?, ?, ?, ?, NOW(), ?)')->execute([$id, $name, $desc, $def ? 1 : 0, $brand, $me]);
        DwTasks::archive($db, 'teams', $id, 'INSERT');
    });
    DwTasks::ok(['message' => 'OK create success', 'id' => $id]);
}

function clearDefault(PDO $db, string $brand, ?string $except = null): void
{
    $q = $db->prepare('SELECT id FROM teams WHERE brand = ? AND is_default = 1');
    $q->execute([$brand]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $tid) {
        if ($tid === $except) {
            continue;
        }
        DwTasks::archive($db, 'teams', (string)$tid, 'UPDATE');
        $db->prepare('UPDATE teams SET is_default = 0 WHERE id = ? AND brand = ?')->execute([$tid, $brand]);
    }
}

if ($action === 'search') {
    $name = DwTasks::text($sent, 'name', 100);
    $def = DwTasks::boolField($sent, 'is_default');
    $order = strtoupper(trim((string)($sent['order'] ?? ''))) === '' ? 'ASC' : DwTasks::order($sent);
    $limit = DwTasks::limit($sent);
    $sql = 'SELECT t.id, t.name, t.description, t.is_default, t.created, t.created_by, (SELECT COUNT(*) FROM team_members m WHERE m.team_id = t.id AND m.brand = t.brand) AS member_count FROM teams t WHERE t.brand = ?';
    $vals = [$brand];
    if ($name !== null) {
        $sql .= " AND t.name LIKE ? ESCAPE '\\\\'";
        $vals[] = DwTasks::like($name);
    }
    if ($def !== null) {
        $sql .= ' AND t.is_default = ?';
        $vals[] = $def ? 1 : 0;
    }
    $sql .= ' ORDER BY t.name ' . $order . ', t.id ' . $order . ' LIMIT ' . $limit;
    $q = $db->prepare($sql);
    $q->execute($vals);
    $rows = array_map(fn($r) => ['is_default' => (bool)$r['is_default'], 'member_count' => (int)$r['member_count']] + $r, $q->fetchAll(PDO::FETCH_ASSOC));
    if (DwTasks::boolField($sent, 'with_members', false)) {
        foreach ($rows as &$r) {
            $r['members'] = members($db, $brand, $r['id']);
        }
        unset($r);
    }
    DwTasks::ok(['teams' => $rows]);
}

$id = DwTasks::id($sent, 'id', true);
$team = DwTasks::team($db, $brand, $id);
if ($team === null) {
    DwTasks::fail($sent, 'team not found', 404, 'team_not_found');
}
if ($action === 'read') {
    DwTasks::ok(['team' => $team + ['members' => members($db, $brand, $id)]]);
}
if ($action === 'delete') {
    $n = DwTasks::tx($db, $sent, $action, function () use ($db, $id, $brand) {
        $n = DwTasks::deleteLinked($db, 'team_members', 'team_id', $id, $brand);
        DwTasks::archive($db, 'teams', $id, 'DELETE');
        $db->prepare('DELETE FROM teams WHERE id = ? AND brand = ?')->execute([$id, $brand]);
        return $n;
    });
    DwTasks::ok(['message' => 'OK delete success', 'id' => $id, 'memberships_removed' => $n]);
}
// update
$sets = [];
$vals = [];
$name = DwTasks::text($sent, 'name', 100);
if ($name !== null) {
    if (nameTaken($db, $brand, $name, $id)) {
        DwTasks::fail($sent, 'a team with that name already exists', 409, 'team_name_taken');
    }
    $sets[] = 'name = ?';
    $vals[] = $name;
}
if (array_key_exists('description', $sent)) {
    $sets[] = 'description = ?';
    $vals[] = DwTasks::text($sent, 'description', 255, false, true) ?: null;
}
$def = DwTasks::boolField($sent, 'is_default');
if ($def !== null) {
    $sets[] = 'is_default = ?';
    $vals[] = $def ? 1 : 0;
}
if ($sets === []) {
    DwTasks::fail($sent, 'nothing to update: send name, description or is_default', 400, 'nothing_to_update');
}
DwTasks::tx($db, $sent, $action, function () use ($db, $id, $brand, $sets, $vals, $def) {
    if ($def === true) {
        clearDefault($db, $brand, $id);
    }
    DwTasks::archive($db, 'teams', $id, 'UPDATE');
    $db->prepare('UPDATE teams SET ' . implode(', ', $sets) . ' WHERE id = ? AND brand = ?')->execute(array_merge($vals, [$id, $brand]));
});
DwTasks::ok(['message' => 'OK update success', 'id' => $id]);
