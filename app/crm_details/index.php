<?php
declare(strict_types=1);
// CRM contact details (2026-12-16, issue #122): one-to-many phones, emails, websites, titles, categories,
// ratings and external IDs for a person (PRSN) or company (CMPNY) on the session brand, in the address
// pattern (owner_type + owner_id). Every create, update and delete writes <table>_history in the same
// transaction (UPDATE and DELETE keep the old row).
// Staff only: JSON session + brand with module CRM rights (CREATE, READ, UPDATE, DELETE by action).
// These rows are CRM contact data only. Sign-in emails stay in the email table (/account_setup,
// /end_user_account_setup); nothing here can be used to sign in.
require_once '/var/www/html/lib/Dw.php';

// type => table, fields (kind, max length), required (at least one of each group), find (lookup fields)
const CD_TYPES = [
    'phone' => ['table' => 'crm_phone', 'fields' => ['phone_number' => ['phone', 40], 'label' => ['text', 50]], 'required' => [['phone_number']], 'find' => ['phone_number']],
    'email' => ['table' => 'crm_email', 'fields' => ['email' => ['email', 254], 'label' => ['text', 50]], 'required' => [['email']], 'find' => ['email']],
    'website' => ['table' => 'crm_website', 'fields' => ['url' => ['url', 2048], 'label' => ['text', 50]], 'required' => [['url']], 'find' => ['url']],
    'title' => ['table' => 'crm_title', 'fields' => ['title' => ['text', 255], 'label' => ['text', 50]], 'required' => [['title']], 'find' => []],
    'category' => ['table' => 'crm_category', 'fields' => ['name' => ['text', 200], 'label' => ['text', 50]], 'required' => [['name']], 'find' => ['name']],
    'rating' => ['table' => 'crm_rating', 'fields' => ['score' => ['score', 0], 'review_count' => ['count', 0], 'source' => ['text', 100]], 'required' => [['score', 'review_count']], 'find' => []],
    'external_id' => ['table' => 'crm_external_id', 'fields' => ['source_name' => ['text', 100], 'external_id' => ['text', 255], 'source_url' => ['url', 2048]], 'required' => [['external_id', 'source_url']], 'find' => ['external_id', 'source_url']],
];
const CD_META = ['owner_type', 'owner_id', 'created', 'created_by', 'last_updated', 'last_updated_by'];
const CD_MAX_ITEMS = 50;

function cdOut(int $code, array $payload): void
{
    $db = $GLOBALS['db'] ?? null;
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    header('Cache-Control: no-store');
    Dw::jsonOut($code, $payload);
    exit;
}

function cdFail(string $error, int $code = 400): void
{
    cdOut($code, ['ok' => false, 'error' => $error, 'help' => 'GET /crm_details/ (or POST without action) lists types, fields and actions']);
}

function cdHelp(): void
{
    $types = [];
    foreach (CD_TYPES as $t => $d) {
        $f = [];
        foreach ($d['fields'] as $name => [$kind, $max]) {
            $f[$name] = $kind . ($max ? ' (max ' . $max . ')' : '');
        }
        $types[$t] = ['table' => $d['table'], 'fields' => $f, 'required' => implode('; ', array_map(fn($g) => count($g) > 1 ? 'at least one of ' . implode(' or ', $g) : $g[0], $d['required'])), 'find_by' => $d['find']];
    }
    cdOut(200, [
        'ok' => true,
        'path' => '/crm_details/',
        'method' => 'POST, JSON body',
        'who' => 'Staff: send session and brand (from /session). Brand must match the session. Needs module CRM right CREATE, READ, UPDATE or DELETE for the action.',
        'owner' => 'owner_type PRSN (person) or CMPNY (company) and owner_id: a person or company on your brand.',
        'types' => $types,
        'kinds' => [
            'phone' => 'must contain a digit; stored as sent (trimmed). find matches on digits only (last 10 digits when 10 or more).',
            'email' => 'a valid email address.',
            'url' => 'http(s) URL; a bare host like example.com gets https:// in front.',
            'text' => 'trimmed; empty string clears an optional field on update.',
            'score' => 'number 0 to 999.99 (2 decimals).',
            'count' => 'whole number 0 or more.',
        ],
        'actions' => [
            'create' => 'type, owner_type, owner_id, plus the fields. Or items: [ {fields}, ... ] (up to ' . CD_MAX_ITEMS . ') for several rows of one type in one transaction. Returns ids (and id when one row).',
            'list' => 'owner_type, owner_id, optional type. With type: items. Without type: details grouped by every type.',
            'read' => 'type, id. (get is the same.)',
            'update' => 'type, id, plus any fields to change.',
            'delete' => 'type, id.',
            'find' => 'type phone, email, website, category or external_id, plus a lookup field (external_id may add source_name). Exact match on your brand, newest first, up to 50. Use it to avoid duplicates.',
        ],
        'history' => 'Every create, update and delete writes <table>_history in the same transaction.',
    ]);
}

// Parse one field. Returns [present, value]; value null means empty (clear). Fails on bad input.
function cdValue(string $field, array $spec, mixed $raw): array
{
    [$kind, $max] = $spec;
    if ($raw === null) {
        return [true, null];
    }
    if (is_bool($raw) || is_array($raw)) {
        cdFail($field . ' must be ' . ($kind === 'score' || $kind === 'count' ? 'a number' : 'a string'));
    }
    $s = trim(preg_replace('/\s+/u', ' ', (string)$raw) ?? '');
    if ($s === '') {
        return [true, null];
    }
    switch ($kind) {
        case 'score':
            if (!is_numeric($s) || (float)$s < 0 || (float)$s > 999.99) {
                cdFail($field . ' must be a number from 0 to 999.99');
            }
            return [true, number_format(round((float)$s, 2), 2, '.', '')];
        case 'count':
            if (!preg_match('/^\d{1,10}$/', $s) || (int)$s > 4294967295) {
                cdFail($field . ' must be a whole number 0 or more');
            }
            return [true, (int)$s];
        case 'email':
            if (strlen($s) > $max || filter_var($s, FILTER_VALIDATE_EMAIL) === false) {
                cdFail($field . ' must be a valid email address');
            }
            return [true, $s];
        case 'url':
            if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $s)) {
                if (str_contains($s, ' ') || !preg_match('/^[^\/?#@]+\.[a-z]{2,}([\/?#].*)?$/i', $s)) {
                    cdFail($field . ' must be an http(s) URL');
                }
                $s = 'https://' . $s;
            }
            $scheme = strtolower((string)parse_url($s, PHP_URL_SCHEME));
            if (strlen($s) > $max || !in_array($scheme, ['http', 'https'], true) || filter_var($s, FILTER_VALIDATE_URL) === false) {
                cdFail($field . ' must be an http(s) URL of at most ' . $max . ' characters');
            }
            return [true, $s];
        case 'phone':
            if (mb_strlen($s) > $max || !preg_match('/\d/', $s) || preg_match('/[\x00-\x1f<>]/', $s)) {
                cdFail($field . ' must be a phone number (with digits) of at most ' . $max . ' characters');
            }
            return [true, $s];
        default:
            if (mb_strlen($s) > $max || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $s)) {
                cdFail($field . ' must be text of at most ' . $max . ' characters');
            }
            return [true, $s];
    }
}

// Fields present in one input object (only known fields), parsed.
function cdValues(array $def, array $src): array
{
    $vals = [];
    foreach ($def['fields'] as $f => $spec) {
        if (array_key_exists($f, $src)) {
            $vals[$f] = cdValue($f, $spec, $src[$f])[1];
        }
    }
    return $vals;
}

function cdCheckRequired(array $def, array $row, string $prefix = ''): void
{
    foreach ($def['required'] as $group) {
        $has = false;
        foreach ($group as $f) {
            if (($row[$f] ?? null) !== null) {
                $has = true;
            }
        }
        if (!$has) {
            cdFail($prefix . (count($group) > 1 ? 'at least one of ' . implode(' or ', $group) . ' is required' : $group[0] . ' is required'));
        }
    }
}

function cdItem(array $def, array $r): array
{
    $o = ['id' => (string)$r['id']];
    foreach ($def['fields'] as $f => [$kind]) {
        $v = $r[$f] ?? null;
        if ($v !== null && $kind === 'score') {
            $v = (float)$v;
        } elseif ($v !== null && $kind === 'count') {
            $v = (int)$v;
        }
        $o[$f] = $v;
    }
    foreach (CD_META as $m) {
        $o[$m] = $r[$m] ?? null;
    }
    return $o;
}

function cdCols(array $def): string
{
    return 'id, ' . implode(', ', array_keys($def['fields'])) . ', ' . implode(', ', CD_META);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    cdHelp();
}
$raw = (string)file_get_contents('php://input');
$in = json_decode($raw, true);
if (!is_array($in)) {
    $in = $_POST ?: [];
}
$action = strtolower(trim((string)(is_string($in['action'] ?? null) ? $in['action'] : '')));
if ($action === '') {
    cdHelp();
}
if ($action === 'get') {
    $action = 'read';
}
$actions = ['create', 'list', 'read', 'update', 'delete', 'find'];
if (!in_array($action, $actions, true)) {
    cdFail('action must be one of ' . implode(', ', $actions) . ' (get = read)');
}
$type = strtolower(trim((string)(is_string($in['type'] ?? null) ? $in['type'] : '')));
if ($type !== '' && !isset(CD_TYPES[$type])) {
    cdFail('type must be one of ' . implode(', ', array_keys(CD_TYPES)));
}
if ($type === '' && $action !== 'list') {
    cdFail('type is required: ' . implode(', ', array_keys(CD_TYPES)));
}

try {
    $s = Dw::session($in);
    if ($s === null) {
        cdFail('a valid session is required', 401);
    }
    $brand = trim((string)(is_string($in['brand'] ?? null) ? $in['brand'] : ''));
    if ($brand === '' || !hash_equals((string)$s['brand'], $brand)) {
        cdFail('brand does not match this session', 403);
    }
    $right = ['create' => 'CREATE', 'update' => 'UPDATE', 'delete' => 'DELETE', 'read' => 'READ', 'list' => 'READ', 'find' => 'READ'][$action];
    if (!Dw::allows($s, 'CRM', [$right])) {
        cdFail('this session needs module CRM right ' . $right, 403);
    }
    $actor = (string)$s['person_id'];
    $db = Dw::pdo();
    $def = $type !== '' ? CD_TYPES[$type] : null;
    $table = $def['table'] ?? '';

    $owner = function () use ($in, $db, $brand): array {
        $ot = strtoupper(trim((string)(is_string($in['owner_type'] ?? null) ? $in['owner_type'] : '')));
        $oid = trim((string)(is_scalar($in['owner_id'] ?? null) ? $in['owner_id'] : ''));
        if (!in_array($ot, ['PRSN', 'CMPNY'], true) || $oid === '' || strlen($oid) > 50) {
            cdFail('owner_type (PRSN or CMPNY) and owner_id are required');
        }
        $t = $ot === 'PRSN' ? 'person' : 'company';
        $q = $db->prepare("SELECT 1 FROM $t WHERE id = ? AND brand = ?");
        $q->execute([$oid, $brand]);
        if (!$q->fetchColumn()) {
            cdFail($t . ' not found on this brand', 404);
        }
        return [$ot, $oid];
    };
    $load = function (bool $lock) use ($in, $db, $brand, $def, $table): array {
        $id = trim((string)(is_scalar($in['id'] ?? null) ? $in['id'] : ''));
        if ($id === '' || strlen($id) > 50) {
            cdFail('id is required');
        }
        $q = $db->prepare('SELECT ' . cdCols($def) . " FROM $table WHERE id = ? AND brand = ?" . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$id, $brand]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            cdFail('not found', 404);
        }
        return $r;
    };

    if ($action === 'read') {
        cdOut(200, ['ok' => true, 'type' => $type, 'item' => cdItem($def, $load(false))]);
    }

    if ($action === 'list') {
        [$ot, $oid] = $owner();
        $pick = $type !== '' ? [$type => $def] : CD_TYPES;
        $res = [];
        foreach ($pick as $t => $d) {
            $q = $db->prepare('SELECT ' . cdCols($d) . ' FROM ' . $d['table'] . ' WHERE brand = ? AND owner_type = ? AND owner_id = ? ORDER BY created, id LIMIT 500');
            $q->execute([$brand, $ot, $oid]);
            $res[$t] = array_map(fn($r) => cdItem($d, $r), $q->fetchAll(PDO::FETCH_ASSOC));
        }
        $base = ['ok' => true, 'owner_type' => $ot, 'owner_id' => $oid];
        cdOut(200, $type !== '' ? $base + ['type' => $type, 'items' => $res[$type]] : $base + ['details' => $res]);
    }

    if ($action === 'find') {
        if ($def['find'] === []) {
            cdFail('find works for type ' . implode(', ', array_keys(array_filter(CD_TYPES, fn($d) => $d['find'] !== []))));
        }
        $vals = cdValues($def, $in);
        $where = [];
        $args = [$brand];
        foreach ($def['find'] as $f) {
            if (($vals[$f] ?? null) === null) {
                continue;
            }
            if ($def['fields'][$f][0] === 'phone') {
                // digits only; with 10+ digits compare the last 10 so +1 (808) 555-0101 matches 808-555-0101
                $digits = (string)preg_replace('/\D/', '', (string)$vals[$f]);
                if (strlen($digits) >= 10) {
                    $where[] = "RIGHT(REGEXP_REPLACE($f, '[^0-9]', ''), 10) = ?";
                    $args[] = substr($digits, -10);
                } else {
                    $where[] = "REGEXP_REPLACE($f, '[^0-9]', '') = ?";
                    $args[] = $digits;
                }
            } else {
                $where[] = "$f = ?";
                $args[] = $vals[$f];
            }
        }
        if ($where === []) {
            cdFail('send ' . implode(' or ', $def['find']) . ' to find');
        }
        $sql = 'SELECT ' . cdCols($def) . " FROM $table WHERE brand = ? AND (" . implode(' OR ', $where) . ')';
        if ($type === 'external_id' && ($vals['source_name'] ?? null) !== null) {
            $sql .= ' AND source_name = ?';
            $args[] = $vals['source_name'];
        }
        $q = $db->prepare($sql . ' ORDER BY created DESC, id LIMIT 50');
        $q->execute($args);
        cdOut(200, ['ok' => true, 'type' => $type, 'items' => array_map(fn($r) => cdItem($def, $r), $q->fetchAll(PDO::FETCH_ASSOC))]);
    }

    if ($action === 'create') {
        [$ot, $oid] = $owner();
        if (array_key_exists('items', $in)) {
            $list = $in['items'];
            if (!is_array($list) || !array_is_list($list) || $list === [] || count($list) > CD_MAX_ITEMS) {
                cdFail('items must be a list of 1 to ' . CD_MAX_ITEMS . ' objects');
            }
        } else {
            $list = [$in];
        }
        $rows = [];
        foreach ($list as $n => $src) {
            if (!is_array($src)) {
                cdFail('items[' . $n . '] must be an object');
            }
            $vals = cdValues($def, $src);
            cdCheckRequired($def, $vals, count($list) > 1 || isset($in['items']) ? 'items[' . $n . ']: ' : '');
            $rows[] = $vals;
        }
        $fields = array_keys($def['fields']);
        $ins = $db->prepare("INSERT INTO $table (id, " . implode(', ', $fields) . ', owner_id, owner_type, created, created_by, brand) VALUES (?, ' . implode(', ', array_fill(0, count($fields), '?')) . ', ?, ?, NOW(), ?, ?)');
        $ids = [];
        $db->beginTransaction();
        foreach ($rows as $vals) {
            $id = Dw::randId();
            $ins->execute([$id, ...array_map(fn($f) => $vals[$f] ?? null, $fields), $oid, $ot, $actor, $brand]);
            Dw::history($db, $table, $id, 'INSERT');
            $ids[] = $id;
        }
        $db->commit();
        $out = ['ok' => true, 'type' => $type, 'owner_type' => $ot, 'owner_id' => $oid, 'ids' => $ids];
        if (count($ids) === 1 && !isset($in['items'])) {
            $out['id'] = $ids[0];
        }
        cdOut(200, $out);
    }

    if ($action === 'update') {
        $vals = cdValues($def, $in);
        if ($vals === []) {
            cdFail('send at least one field to change: ' . implode(', ', array_keys($def['fields'])));
        }
        $db->beginTransaction();
        $row = $load(true);
        cdCheckRequired($def, array_merge($row, $vals));
        Dw::history($db, $table, (string)$row['id'], 'UPDATE');
        $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($vals)));
        $db->prepare("UPDATE $table SET $sets, last_updated = NOW(), last_updated_by = ? WHERE id = ? AND brand = ?")
            ->execute([...array_values($vals), $actor, $row['id'], $brand]);
        $db->commit();
        $q = $db->prepare('SELECT ' . cdCols($def) . " FROM $table WHERE id = ? AND brand = ?");
        $q->execute([$row['id'], $brand]);
        cdOut(200, ['ok' => true, 'type' => $type, 'id' => (string)$row['id'], 'item' => cdItem($def, (array)$q->fetch(PDO::FETCH_ASSOC))]);
    }

    // delete
    $db->beginTransaction();
    $row = $load(true);
    Dw::history($db, $table, (string)$row['id'], 'DELETE');
    $db->prepare("DELETE FROM $table WHERE id = ? AND brand = ?")->execute([$row['id'], $brand]);
    $db->commit();
    cdOut(200, ['ok' => true, 'type' => $type, 'id' => (string)$row['id'], 'deleted' => true]);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('crm_details: ' . get_class($e) . ' ' . substr($e->getMessage(), 0, 200));
    cdOut(500, ['ok' => false, 'error' => 'could not complete ' . $action]);
}
