<?php
declare(strict_types=1);
// /employees (refs #100): make people of the brand employees. Only employees can be team members.
// people = search the brand's existing person list (the person table /crm writes; no new person store).
require_once '/var/www/html/lib/DwTasks.php';

[$sent, $action, $session, $me, $brand, $db] = DwTasks::start('/employees', 'EMPLOYEE',
    ['create' => 'CREATE', 'read' => 'READ', 'update' => 'UPDATE', 'delete' => 'DELETE', 'search' => 'READ', 'people' => 'READ'],
    [
        'action' => 'required: create, read, update, delete, search, or people',
        'session' => 'required for every action',
        'id' => 'read, update, delete: the employee id',
        'person_id' => 'create: required, a person on this brand (from people or /crm create_person). search: optional filter',
        'remote_system' => 'create: optional YES or NO, sets the person\'s remote_system (needs CRM UPDATE too; the person keeps its value when omitted). update: required YES or NO. search, people: optional filter. YES marks an AI agent or outside system',
        'q' => 'search, people: optional name or email text to look for',
        'employees_only' => 'people: optional true to list only people who are employees',
        'order' => 'search: ascend or descend by created (default descend)',
        'limit' => 'search, people: 1 to 100, default 100',
    ],
    [
        'people' => 'EMPLOYEE READ. Search the brand\'s person list (first, last, email). Returns id, first_name, last_name, remote_system, emails, is_employee, employee_id. Optional remote_system filter.',
        'create' => 'EMPLOYEE CREATE. person_id → makes that person an employee. Optional remote_system (YES or NO) also sets that on the person (needs CRM UPDATE as well). Once per person per brand (409 already_employee).',
        'read' => 'EMPLOYEE READ. id → the employee with name, remote_system and teams.',
        'update' => 'EMPLOYEE UPDATE + CRM UPDATE. id, remote_system (YES or NO) → sets remote_system on the employee\'s person (history kept). Returns the employee.',
        'search' => 'EMPLOYEE READ. Optional q (name), person_id, remote_system. Returns employees with names and remote_system.',
        'delete' => 'EMPLOYEE DELETE. id → removes the employee and their team memberships (history kept). Past task assignments stay.',
    ],
    ['read', 'update', 'delete']
);

/** The person's remote_system moves with the person, so changing it needs the same right /crm asks for (CRM UPDATE). */
function setRemoteSystem(PDO $db, array $sent, array $session, string $brand, string $personId, string $value): void
{
    if (!Dw::allows($session, 'CRM', ['UPDATE'])) {
        DwTasks::fail($sent, 'changing remote_system edits the person, so this session also needs CRM UPDATE', 403, 'forbidden');
    }
    $q = $db->prepare('SELECT remote_system FROM person WHERE id = ? AND brand = ? FOR UPDATE');
    $q->execute([$personId, $brand]);
    $cur = $q->fetchColumn();
    if ($cur === false) {
        throw new RuntimeException('person vanished');
    }
    if ((string)$cur === $value) {
        return;
    }
    DwTasks::personHistory($db, $personId, 'UPDATE', (string)$session['person_id']);
    $db->prepare('UPDATE person SET remote_system = ? WHERE id = ? AND brand = ?')->execute([$value, $personId, $brand]);
}

function employeeOut(PDO $db, string $brand, array $rows): array
{
    $names = DwTasks::names($db, $brand, array_column($rows, 'person_id'));
    $teams = [];
    if ($rows !== []) {
        $ids = array_column($rows, 'person_id');
        $q = $db->prepare('SELECT m.person_id, t.id, t.name FROM team_members m JOIN teams t ON t.id = m.team_id AND t.brand = m.brand WHERE m.brand = ? AND m.person_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY t.name');
        $q->execute(array_merge([$brand], $ids));
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $teams[$r['person_id']][] = ['team_id' => $r['id'], 'name' => $r['name']];
        }
    }
    $remote = [];
    if ($rows !== []) {
        $ids = array_values(array_unique(array_column($rows, 'person_id')));
        $q = $db->prepare('SELECT id, remote_system FROM person WHERE brand = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $q->execute(array_merge([$brand], $ids));
        $remote = $q->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    return array_map(fn($r) => $r + ['name' => $names[$r['person_id']] ?? null, 'remote_system' => $remote[$r['person_id']] ?? 'NO', 'teams' => $teams[$r['person_id']] ?? []], $rows);
}

const EMP_COLS = 'id, person_id, created, created_by';

if ($action === 'people') {
    $text = DwTasks::text($sent, 'q', 100);
    $onlyEmp = DwTasks::boolField($sent, 'employees_only', false);
    $limit = DwTasks::limit($sent);
    $remoteFilter = DwTasks::remoteField($sent);
    $sql = 'SELECT p.id, p.first_name, p.last_name, p.remote_system, e.id AS employee_id FROM person p LEFT JOIN employees e ON e.person_id = p.id AND e.brand = p.brand WHERE p.brand = ?';
    $vals = [$brand];
    if ($text !== null) {
        $like = DwTasks::like($text);
        $sql .= " AND (CONCAT_WS(' ', p.first_name, p.last_name) LIKE ? ESCAPE '\\\\' OR EXISTS (SELECT 1 FROM email m WHERE m.owner_id = p.id AND m.owner_type = 'PRSN' AND m.brand = p.brand AND m.email LIKE ? ESCAPE '\\\\'))";
        array_push($vals, $like, $like);
    }
    if ($onlyEmp) {
        $sql .= ' AND e.id IS NOT NULL';
    }
    if ($remoteFilter !== null) {
        $sql .= ' AND p.remote_system = ?';
        $vals[] = $remoteFilter;
    }
    $sql .= ' ORDER BY p.first_name, p.last_name, p.id LIMIT ' . $limit;
    $q = $db->prepare($sql);
    $q->execute($vals);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $emails = [];
    if ($rows !== []) {
        $ids = array_column($rows, 'id');
        $e = $db->prepare("SELECT owner_id, email FROM email WHERE owner_type = 'PRSN' AND brand = ? AND owner_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY created');
        $e->execute(array_merge([$brand], $ids));
        foreach ($e->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $emails[$r['owner_id']][] = $r['email'];
        }
    }
    DwTasks::ok(['people' => array_map(fn($r) => [
        'id' => $r['id'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name'], 'remote_system' => $r['remote_system'],
        'emails' => $emails[$r['id']] ?? [], 'is_employee' => $r['employee_id'] !== null, 'employee_id' => $r['employee_id'],
    ], $rows)]);
}

if ($action === 'create') {
    $personId = DwTasks::id($sent, 'person_id', true);
    $remote = DwTasks::remoteField($sent);
    if ($remote !== null && !Dw::allows($session, 'CRM', ['UPDATE'])) {
        DwTasks::fail($sent, 'changing remote_system edits the person, so this session also needs CRM UPDATE', 403, 'forbidden');
    }
    if (!DwTasks::personOnBrand($db, $brand, $personId)) {
        DwTasks::fail($sent, 'person not found on this brand', 404, 'person_not_found');
    }
    $existing = DwTasks::employeeId($db, $brand, $personId);
    if ($existing !== null) {
        DwTasks::fail($sent, 'this person is already an employee', 409, 'already_employee', ['existing_id' => $existing]);
    }
    $id = Dw::randId();
    DwTasks::tx($db, $sent, $action, function () use ($db, $sent, $session, $id, $personId, $brand, $me, $remote) {
        $db->prepare('INSERT INTO employees (id, person_id, brand, created, created_by) VALUES (?, ?, ?, NOW(), ?)')->execute([$id, $personId, $brand, $me]);
        DwTasks::archive($db, 'employees', $id, 'INSERT');
        if ($remote !== null) {
            setRemoteSystem($db, $sent, $session, $brand, $personId, $remote);
        }
    });
    $now = $db->prepare('SELECT remote_system FROM person WHERE id = ? AND brand = ?');
    $now->execute([$personId, $brand]);
    DwTasks::ok(['message' => 'OK create success', 'id' => $id, 'person_id' => $personId, 'remote_system' => (string)$now->fetchColumn()]);
}

if ($action === 'search') {
    $text = DwTasks::text($sent, 'q', 100);
    $personId = DwTasks::id($sent, 'person_id');
    $order = DwTasks::order($sent);
    $limit = DwTasks::limit($sent);
    $remoteFilter = DwTasks::remoteField($sent);
    $sql = 'SELECT e.id, e.person_id, e.created, e.created_by FROM employees e LEFT JOIN person p ON p.id = e.person_id AND p.brand = e.brand WHERE e.brand = ?';
    $vals = [$brand];
    if ($personId !== null) {
        $sql .= ' AND e.person_id = ?';
        $vals[] = $personId;
    }
    if ($text !== null) {
        $sql .= " AND CONCAT_WS(' ', p.first_name, p.last_name) LIKE ? ESCAPE '\\\\'";
        $vals[] = DwTasks::like($text);
    }
    if ($remoteFilter !== null) {
        $sql .= ' AND p.remote_system = ?';
        $vals[] = $remoteFilter;
    }
    $sql .= ' ORDER BY e.created ' . $order . ', e.id ' . $order . ' LIMIT ' . $limit;
    $q = $db->prepare($sql);
    $q->execute($vals);
    DwTasks::ok(['employees' => employeeOut($db, $brand, $q->fetchAll(PDO::FETCH_ASSOC))]);
}

$id = DwTasks::id($sent, 'id', true);
$q = $db->prepare('SELECT ' . EMP_COLS . ' FROM employees WHERE id = ? AND brand = ?');
$q->execute([$id, $brand]);
$row = $q->fetch(PDO::FETCH_ASSOC);
if (!$row) {
    DwTasks::fail($sent, 'employee not found', 404, 'employee_not_found');
}
if ($action === 'read') {
    DwTasks::ok(['employee' => employeeOut($db, $brand, [$row])[0]]);
}
if ($action === 'update') {
    $remote = DwTasks::remoteField($sent);
    if ($remote === null) {
        DwTasks::fail($sent, 'remote_system is required for update (YES or NO)', 400, 'remote_system_required');
    }
    if (!Dw::allows($session, 'CRM', ['UPDATE'])) {
        DwTasks::fail($sent, 'changing remote_system edits the person, so this session also needs CRM UPDATE', 403, 'forbidden');
    }
    DwTasks::tx($db, $sent, $action, function () use ($db, $sent, $session, $brand, $row, $remote) {
        setRemoteSystem($db, $sent, $session, $brand, $row['person_id'], $remote);
    });
    DwTasks::ok(['message' => 'OK update success', 'employee' => employeeOut($db, $brand, [$row])[0]]);
}
// delete
$removed = DwTasks::tx($db, $sent, $action, function () use ($db, $id, $row, $brand) {
    $n = DwTasks::deleteLinked($db, 'team_members', 'person_id', $row['person_id'], $brand);
    DwTasks::archive($db, 'employees', $id, 'DELETE');
    $db->prepare('DELETE FROM employees WHERE id = ? AND brand = ?')->execute([$id, $brand]);
    return $n;
});
DwTasks::ok(['message' => 'OK delete success', 'id' => $id, 'team_memberships_removed' => $removed]);
