<?php
declare(strict_types=1);
// Shared helpers for /tasks, /tasks/assigned_to, /tasks/tools, /tasks/materials, /tasks/done, /tasks/photo,
// /teams, /teams/members and /employees (refs #100). Same pattern as /notes and /note_files: POST JSON with
// action create/read/update/delete/search, a session (JSON field session or cookie session), every row scoped to
// the session brand, history twins written in the same transaction, and responses never carry brand or session.
// Uses only Dw::randId, Dw::pdo, Dw::session, Dw::allows, Dw::history and Dw::jsonOut, so it runs on staging's
// older lib/Dw.php as well as main's.
require_once __DIR__ . '/Dw.php';

final class DwTasks
{
    public const MODULES = ['TASK', 'TEAM', 'EMPLOYEE'];
    public const RIGHTS = ['CREATE', 'READ', 'UPDATE', 'DELETE'];

    /**
     * /permissions grant_tasks: TASK, TEAM, EMPLOYEE x CREATE/READ/UPDATE/DELETE for one person on one brand, with the
     * same data_access + data_access_history statements account_setup uses, then refresh their sessions. Idempotent.
     */
    public static function grantRights(PDO $db, string $personId, string $brand, string $by): int
    {
        $db->beginTransaction();
        try {
            $has = $db->prepare('SELECT 1 FROM data_access WHERE person_id = ? AND brand = ? AND module_name = ? AND right_name = ?');
            $ins = $db->prepare('INSERT INTO data_access (id, person_id, module_name, right_name, brand, created, created_by_person_id) VALUES (?, ?, ?, ?, ?, NOW(), ?)');
            $hist = $db->prepare('INSERT INTO data_access_history (history_id, id, person_id, module_name, right_name, brand, created, created_by_person_id, action, archived_at) SELECT ?, id, person_id, module_name, right_name, brand, created, created_by_person_id, ?, NOW() FROM data_access WHERE id = ?');
            $n = 0;
            foreach (self::MODULES as $m) {
                foreach (self::RIGHTS as $r) {
                    $has->execute([$personId, $brand, $m, $r]);
                    if ($has->fetchColumn()) {
                        continue;
                    }
                    $id = Dw::randId();
                    $ins->execute([$id, $personId, $m, $r, $brand, $by]);
                    $hist->execute([Dw::randId(), 'INSERT', $id]);
                    $n++;
                }
            }
            Dw::refreshSessionRights($db, $personId, $brand);
            $db->commit();
            return $n;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function revokeRights(PDO $db, string $personId, string $brand): int
    {
        $db->beginTransaction();
        try {
            $q = $db->prepare("SELECT id FROM data_access WHERE person_id = ? AND brand = ? AND module_name IN ('TASK','TEAM','EMPLOYEE')");
            $q->execute([$personId, $brand]);
            $n = 0;
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $id) {
                $db->prepare('INSERT INTO data_access_history (history_id, id, person_id, module_name, right_name, brand, created, created_by_person_id, action, archived_at) SELECT ?, id, person_id, module_name, right_name, brand, created, created_by_person_id, ?, NOW() FROM data_access WHERE id = ?')->execute([Dw::randId(), 'DELETE', $id]);
                $db->prepare('DELETE FROM data_access WHERE id = ?')->execute([$id]);
                $n++;
            }
            Dw::refreshSessionRights($db, $personId, $brand);
            $db->commit();
            return $n;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public const ID_RE = '/^[A-Za-z0-9_-]{1,50}$/';
    public const STATUSES = ['open', 'in_progress', 'done'];

    private static string $path = '';
    private static array $expected = [];

    public static function body(): array
    {
        $raw = file_get_contents('php://input') ?: '';
        $json = json_decode($raw, true);
        $data = is_array($json) ? $json : $_POST;
        foreach (['action', 'id', 'task_id', 'team_id'] as $k) {
            if (!isset($data[$k]) && isset($_GET[$k]) && is_string($_GET[$k])) {
                $data[$k] = $_GET[$k];
            }
        }
        return $data;
    }

    public static function shown(array $sent): array
    {
        if (array_key_exists('session', $sent)) {
            $sent['session'] = '(sent, not shown)';
        }
        foreach (['text', 'file_data'] as $big) {
            if (isset($sent[$big]) && is_string($sent[$big]) && strlen($sent[$big]) > 300) {
                $sent[$big] = substr($sent[$big], 0, 300) . '... (' . strlen($sent[$big]) . ' bytes)';
            }
        }
        return $sent;
    }

    /** Fail with ok:false, a readable error, a stable error_code for AI callers, what was sent and what is expected. */
    public static function fail(array $sent, string $error, int $code = 400, string $errorCode = 'bad_input', array $extra = []): void
    {
        Dw::jsonOut($code, ['ok' => false, 'error' => $error, 'error_code' => $errorCode] + $extra + ['you_sent' => self::shown($sent), 'expected' => self::$expected]);
        exit;
    }

    public static function ok(array $payload): void
    {
        Dw::jsonOut(200, ['ok' => true] + $payload);
        exit;
    }

    /**
     * Common request start. Returns [sent, action, session, me, brand, db].
     * $need maps action => right (CREATE/READ/UPDATE/DELETE) on $module. $idActions need an id.
     */
    public static function start(string $path, string $module, array $need, array $expected, array $help, array $idActions = ['read', 'update', 'delete']): array
    {
        self::$path = $path;
        self::$expected = $expected;
        $sent = self::body();
        if ($sent === []) {
            Dw::jsonOut(200, ['path' => $path, 'session' => 'Send the session id as JSON field session or as cookie session.', 'actions' => $help, 'fields' => $expected, 'scope' => 'Rows belong to the session brand. Brand and session id are never returned.']);
            exit;
        }
        $action = strtolower(trim((string)($sent['action'] ?? '')));
        if (!isset($need[$action])) {
            self::fail($sent, 'action must be ' . implode(', ', array_keys($need)), 400, 'bad_action');
        }
        if (in_array($action, $idActions, true) && self::id($sent, 'id') === null) {
            self::fail($sent, 'id is required for ' . $action, 400, 'id_required');
        }
        try {
            $session = Dw::session($sent);
        } catch (Throwable $e) {
            self::fail($sent, 'database unavailable', 500, 'database_unavailable');
        }
        if ($session === null) {
            self::fail($sent, 'a valid session is required for ' . $action, 401, 'session_required');
        }
        if (!Dw::allows($session, $module, [$need[$action]])) {
            self::fail($sent, 'this session does not have ' . $module . ' ' . $need[$action], 403, 'forbidden');
        }
        try {
            $db = Dw::pdo();
        } catch (Throwable $e) {
            self::fail($sent, 'database unavailable', 500, 'database_unavailable');
        }
        self::$actor = (string)$session['person_id'];
        return [$sent, $action, $session, (string)$session['person_id'], (string)$session['brand'], $db];
    }

    public static function id(array $sent, string $key, bool $required = false): ?string
    {
        if (!array_key_exists($key, $sent) || $sent[$key] === null || $sent[$key] === '') {
            if ($required) {
                self::fail($sent, $key . ' is required', 400, $key . '_required');
            }
            return null;
        }
        $v = is_string($sent[$key]) ? trim($sent[$key]) : '';
        if (!preg_match(self::ID_RE, $v)) {
            self::fail($sent, $key . ' must be an id of up to 50 letters, digits, _ or -', 400, 'bad_' . $key);
        }
        return $v;
    }

    /** Text field. Returns null when absent. $allowEmpty lets update clear an optional field with "". */
    public static function text(array $sent, string $key, int $max, bool $required = false, bool $allowEmpty = false): ?string
    {
        if (!array_key_exists($key, $sent) || $sent[$key] === null) {
            if ($required) {
                self::fail($sent, $key . ' is required', 400, $key . '_required');
            }
            return null;
        }
        if (!is_string($sent[$key]) && !is_int($sent[$key]) && !is_float($sent[$key])) {
            self::fail($sent, $key . ' must be text', 400, 'bad_' . $key);
        }
        $v = trim((string)$sent[$key]);
        if ($v === '' && ($required || !$allowEmpty)) {
            if ($required) {
                self::fail($sent, $key . ' is required', 400, $key . '_required');
            }
            return null;
        }
        if (mb_strlen($v) > $max) {
            self::fail($sent, $key . ' is longer than ' . $max . ' characters', 400, 'too_long');
        }
        return $v;
    }

    public static function boolField(array $sent, string $key, ?bool $default = null): ?bool
    {
        if (!array_key_exists($key, $sent) || $sent[$key] === null || $sent[$key] === '') {
            return $default;
        }
        $v = $sent[$key];
        if (is_bool($v)) {
            return $v;
        }
        if ($v === 1 || $v === 0 || in_array(strtolower((string)$v), ['1', '0', 'true', 'false', 'yes', 'no'], true)) {
            return in_array(strtolower((string)$v), ['1', 'true', 'yes'], true);
        }
        self::fail($sent, $key . ' must be true or false', 400, 'bad_' . $key);
        return null;
    }

    public const REMOTE_SYSTEM = ['YES', 'NO'];

    /**
     * person.remote_system (refs #104): YES for AI agents and outside systems, NO for people (the column default).
     * Returns 'YES' or 'NO' for a string in any letter case, or null when the value is anything else (booleans,
     * numbers, other words, empty text). Callers send their own 400 so every endpoint keeps its own error shape.
     */
    public static function remoteValue($v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $u = strtoupper(trim($v));
        return in_array($u, self::REMOTE_SYSTEM, true) ? $u : null;
    }

    /** remote_system field for the DwTasks endpoints: null when absent (or JSON null), else YES/NO or a 400 bad_remote_system. */
    public static function remoteField(array $sent, string $key = 'remote_system'): ?string
    {
        if (!array_key_exists($key, $sent) || $sent[$key] === null) {
            return null;
        }
        $v = self::remoteValue($sent[$key]);
        if ($v === null) {
            self::fail($sent, $key . ' must be YES or NO', 400, 'bad_remote_system');
        }
        return $v;
    }

    public static function status(array $sent, bool $required = false): ?string
    {
        $v = self::text($sent, 'status', 20, $required);
        if ($v === null) {
            return null;
        }
        $v = strtolower(str_replace([' ', '-'], '_', $v));
        if (!in_array($v, self::STATUSES, true)) {
            self::fail($sent, 'status must be open, in_progress or done', 400, 'bad_status');
        }
        return $v;
    }

    public static function order(array $sent): string
    {
        $v = strtolower(trim((string)($sent['order'] ?? '')));
        if ($v === '' || $v === 'descend' || $v === 'desc') {
            return 'DESC';
        }
        if ($v === 'ascend' || $v === 'asc') {
            return 'ASC';
        }
        self::fail($sent, 'order must be ascend or descend', 400, 'bad_order');
        return 'DESC';
    }

    public static function limit(array $sent, int $max = 100): int
    {
        if (!array_key_exists('limit', $sent) || $sent['limit'] === '' || $sent['limit'] === null) {
            return $max;
        }
        $v = $sent['limit'];
        $n = null;
        if (is_int($v) || (is_float($v) && floor($v) === $v)) {
            $n = (int)$v;
        } elseif (is_string($v) && preg_match('/^\d{1,4}$/', trim($v))) {
            $n = (int)trim($v);
        }
        if ($n === null || $n < 1 || $n > $max) {
            self::fail($sent, 'limit must be a whole number from 1 to ' . $max, 400, 'bad_limit');
        }
        return $n;
    }

    public static function like(string $value): string
    {
        return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value) . '%';
    }

    /** The session person making this request; written to <table>_history.changed_by on every change. */
    private static string $actor = '';

    private static array $histCols = [];

    /**
     * History row in the same transaction: the row as it is (after INSERT, before UPDATE/DELETE, like Dw::history)
     * plus action, archived_at and changed_by = the session person who made the change (the operator, 2026-12-08:
     * "each change records who made it").
     */
    public static function archive(PDO $db, string $table, string $id, string $action): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,50}$/', $table) || !in_array($action, ['INSERT', 'UPDATE', 'DELETE'], true)) {
            throw new InvalidArgumentException('DwTasks::archive: bad table or action');
        }
        if (!$db->inTransaction()) {
            throw new LogicException('DwTasks::archive must run inside the transaction that changes ' . $table);
        }
        if (!isset(self::$histCols[$table])) {
            $q = $db->prepare('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?) ORDER BY ORDINAL_POSITION');
            $q->execute([$table, $table . '_history']);
            $base = [];
            $hist = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($r['TABLE_NAME'] === $table) {
                    $base[] = (string)$r['COLUMN_NAME'];
                } else {
                    $hist[(string)$r['COLUMN_NAME']] = true;
                }
            }
            foreach (['history_id', 'id', 'action', 'archived_at', 'changed_by'] as $need) {
                if (!isset($hist[$need])) {
                    throw new RuntimeException('DwTasks::archive: ' . $table . '_history is missing ' . $need);
                }
            }
            self::$histCols[$table] = array_values(array_filter($base, fn($c) => isset($hist[$c]) && !in_array($c, ['history_id', 'action', 'archived_at', 'changed_by'], true)));
        }
        $list = '`' . implode('`, `', self::$histCols[$table]) . '`';
        $db->prepare('INSERT INTO `' . $table . '_history` (history_id, ' . $list . ', action, archived_at, changed_by) SELECT ?, ' . $list . ', ?, NOW(), ? FROM `' . $table . '` WHERE id = ?')
            ->execute([Dw::randId(), $action, self::$actor, $id]);
    }

    private static ?array $personHist = null;

    /**
     * person_history row for a person write (refs #104): the same copy Dw::history makes (the row as it is after an
     * INSERT, before an UPDATE or DELETE) plus changed_by = $actor, the person who made the change (the session
     * person; an end user or a new sign-up is their own actor). Until migration 031 adds person_history.changed_by it
     * falls back to Dw::history, so the code and the DDL can roll out in either order. Static state lives for one
     * request only (php-fpm does not keep it between requests), so no reload is needed after the DDL.
     */
    public static function personHistory(PDO $db, string $personId, string $action, string $actor): void
    {
        if (!in_array($action, ['INSERT', 'UPDATE', 'DELETE'], true)) {
            throw new InvalidArgumentException('DwTasks::personHistory: bad action');
        }
        if (!$db->inTransaction()) {
            throw new LogicException('DwTasks::personHistory must run inside the transaction that changes person');
        }
        if (self::$personHist === null) {
            $q = $db->prepare("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('person', 'person_history') ORDER BY ORDINAL_POSITION");
            $q->execute();
            $base = [];
            $hist = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($r['TABLE_NAME'] === 'person') {
                    $base[] = (string)$r['COLUMN_NAME'];
                } else {
                    $hist[(string)$r['COLUMN_NAME']] = true;
                }
            }
            self::$personHist = [
                'actor' => isset($hist['changed_by']),
                'cols' => array_values(array_filter($base, fn($c) => isset($hist[$c]) && !in_array($c, ['history_id', 'action', 'archived_at', 'changed_by'], true))),
            ];
        }
        if (!self::$personHist['actor']) {
            Dw::history($db, 'person', $personId, $action);
            return;
        }
        $list = '`' . implode('`, `', self::$personHist['cols']) . '`';
        $db->prepare('INSERT INTO person_history (history_id, ' . $list . ', action, archived_at, changed_by) SELECT ?, ' . $list . ', ?, NOW(), ? FROM person WHERE id = ?')
            ->execute([Dw::randId(), $action, $actor === '' ? null : substr($actor, 0, 50), $personId]);
    }

    public static function names(PDO $db, string $brand, array $personIds): array
    {
        $personIds = array_values(array_unique(array_filter($personIds, 'is_string')));
        if ($personIds === []) {
            return [];
        }
        $q = $db->prepare('SELECT id, first_name, last_name FROM person WHERE brand = ? AND id IN (' . implode(',', array_fill(0, count($personIds), '?')) . ')');
        $q->execute(array_merge([$brand], $personIds));
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['id']] = trim($r['first_name'] . ' ' . $r['last_name']);
        }
        return $out;
    }

    public static function personOnBrand(PDO $db, string $brand, string $personId): bool
    {
        $q = $db->prepare('SELECT 1 FROM person WHERE id = ? AND brand = ?');
        $q->execute([$personId, $brand]);
        return (bool)$q->fetchColumn();
    }

    public static function employeeId(PDO $db, string $brand, string $personId): ?string
    {
        $q = $db->prepare('SELECT id FROM employees WHERE person_id = ? AND brand = ?');
        $q->execute([$personId, $brand]);
        $v = $q->fetchColumn();
        return $v === false ? null : (string)$v;
    }

    public static function team(PDO $db, string $brand, string $teamId): ?array
    {
        $q = $db->prepare('SELECT id, name, description, is_default, created, created_by FROM teams WHERE id = ? AND brand = ?');
        $q->execute([$teamId, $brand]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        $r['is_default'] = (bool)$r['is_default'];
        return $r;
    }

    public static function isMember(PDO $db, string $brand, string $teamId, string $personId): bool
    {
        $q = $db->prepare('SELECT 1 FROM team_members WHERE team_id = ? AND person_id = ? AND brand = ?');
        $q->execute([$teamId, $personId, $brand]);
        return (bool)$q->fetchColumn();
    }

    public static function task(PDO $db, string $brand, string $taskId): ?array
    {
        $q = $db->prepare('SELECT ' . self::TASK_COLS . ' FROM tasks WHERE id = ? AND brand = ?');
        $q->execute([$taskId, $brand]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    public const TASK_COLS = 'id, description, location, status, source_file_id, source_line, source_line_no, person_id, created, created_by';

    /** A task row must exist on this brand or the request fails 404. */
    public static function needTask(PDO $db, array $sent, string $brand, string $taskId): array
    {
        $t = self::task($db, $brand, $taskId);
        if ($t === null) {
            self::fail($sent, 'task not found', 404, 'task_not_found');
        }
        return $t;
    }

    /** A file on this brand (any owner: the brand's /files rules already let FILE READ sessions see it). */
    public static function fileOnBrand(PDO $db, string $brand, string $fileId): ?array
    {
        $q = $db->prepare('SELECT id, file_type, owner_id FROM files WHERE id = ? AND brand = ?');
        $q->execute([$fileId, $brand]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /**
     * Validate one assignment request: person must be a current member of team_id on this brand (and so an
     * employee). Fails with error_code not_team_member / team_not_found / already_assigned.
     */
    public static function checkAssignable(PDO $db, array $sent, string $brand, string $taskId, string $personId, string $teamId, ?string $exceptId = null): void
    {
        if (self::team($db, $brand, $teamId) === null) {
            self::fail($sent, 'team not found', 404, 'team_not_found');
        }
        if (self::employeeId($db, $brand, $personId) === null) {
            self::fail($sent, 'only team members can be assigned tasks: this person is not an employee of the brand', 409, 'not_employee');
        }
        if (!self::isMember($db, $brand, $teamId, $personId)) {
            self::fail($sent, 'only team members can be assigned tasks: this person is not a current member of that team', 409, 'not_team_member');
        }
        $q = $db->prepare('SELECT id FROM task_assigned_to WHERE task_id = ? AND person_id = ? AND brand = ?');
        $q->execute([$taskId, $personId, $brand]);
        $dup = $q->fetchColumn();
        if ($dup !== false && $dup !== $exceptId) {
            self::fail($sent, 'this person is already assigned to that task', 409, 'already_assigned', ['existing_id' => $dup]);
        }
    }

    public static function insertAssignment(PDO $db, string $brand, string $me, string $taskId, string $personId, string $teamId, ?string $role): string
    {
        $id = Dw::randId();
        $db->prepare('INSERT INTO task_assigned_to (id, task_id, person_id, team_id, role_description, brand, created, created_by) VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)')
            ->execute([$id, $taskId, $personId, $teamId, $role, $brand, $me]);
        self::archive($db, 'task_assigned_to', $id, 'INSERT');
        return $id;
    }

    /** Delete every row of $table linked by $col = $value on this brand, archiving each as DELETE. */
    public static function deleteLinked(PDO $db, string $table, string $col, string $value, string $brand): int
    {
        $q = $db->prepare('SELECT id FROM `' . $table . '` WHERE `' . $col . '` = ? AND brand = ?');
        $q->execute([$value, $brand]);
        $n = 0;
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $rowId) {
            self::archive($db, $table, (string)$rowId, 'DELETE');
            $db->prepare('DELETE FROM `' . $table . '` WHERE id = ? AND brand = ?')->execute([$rowId, $brand]);
            $n++;
        }
        return $n;
    }

    public static function assignees(PDO $db, string $brand, array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        $q = $db->prepare('SELECT a.id, a.task_id, a.person_id, a.team_id, a.role_description, a.created, a.created_by, t.name AS team_name
            FROM task_assigned_to a LEFT JOIN teams t ON t.id = a.team_id AND t.brand = a.brand
            WHERE a.brand = ? AND a.task_id IN (' . implode(',', array_fill(0, count($taskIds), '?')) . ') ORDER BY a.created, a.id');
        $q->execute(array_merge([$brand], $taskIds));
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $names = self::names($db, $brand, array_column($rows, 'person_id'));
        $out = [];
        foreach ($rows as $r) {
            $r['name'] = $names[$r['person_id']] ?? null;
            $out[$r['task_id']][] = $r;
        }
        return $out;
    }

    /** Run $fn inside a transaction; on any error roll back and fail 500 (fail() inside $fn exits after rollback is skipped, so validate first). */
    public static function tx(PDO $db, array $sent, string $action, callable $fn)
    {
        try {
            $db->beginTransaction();
            $r = $fn();
            $db->commit();
            return $r;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            error_log('DwTasks ' . self::$path . ' ' . $action . ': ' . $e->getMessage());
            self::fail($sent, 'could not complete ' . $action, 500, 'server_error');
        }
        return null;
    }
}
