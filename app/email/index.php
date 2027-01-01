<?php
declare(strict_types=1);
// /email (refs #110): DW Alliance mail system REST API, modeled on /files. the operator (2026-12-10): domains are allowed only
// after their DNS points at us; ONE hidden real mailbox per domain; aliases; email-to-JSON; "/email/domain/alex would
// be owner@example.com"; "CRD emails (no update)".
//
//   POST /email                      search (your domains) | message (id)
//   POST /email/{domain}             check | create | read | delete | search (aliases) | messages | message | create_alias
//   POST /email/{domain}/{local}     create | read | delete | messages          ({local}@{domain} is the alias)
// The same works with JSON fields domain and local on POST /email. Session required; rows belong to the session brand.
require_once '/var/www/html/lib/DwEmail.php';

$expected = [
    'action' => 'required. /email: search, message. /email/{domain}: check, create, read, delete, search, messages, message, create_alias. /email/{domain}/{local}: create, read, delete, messages',
    'session' => 'required (JSON field session or cookie session)',
    'domain' => 'the mail domain, e.g. shop.example.com (or put it in the path)',
    'local' => 'the alias local part, e.g. alex (or put it in the path); a-z 0-9 . _ - up to 64',
    'provider_name' => 'create_alias: required, e.g. Robinhood; the address becomes {slug}-{12 hex}@{domain}. create (alias): optional',
    'provider_domain, account_label, notes' => 'alias create: optional third-party account fields',
    'person_id' => 'alias create: optional person on this brand the address is for',
    'reason' => 'delete: optional reason (aliases)',
    'id' => 'message: the email_json id',
    'status' => 'search: active (default), disabled or all',
    'since' => 'messages: optional YYYY-MM-DD (received on or after)',
    'q' => 'messages: optional text in the subject',
    'limit' => 'search/messages: 1 to 100, default 50',
];
DwEmail::setExpected($expected);

$raw = file_get_contents('php://input') ?: '';
$sent = json_decode($raw, true);
$sent = is_array($sent) ? $sent : $_POST;

// Path: /email/{domain}/{local}
$path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/email'), PHP_URL_PATH) ?: '/email';
$segs = array_values(array_filter(explode('/', rawurldecode($path)), fn($s) => $s !== ''));
if (($segs[0] ?? '') === 'email') {
    array_shift($segs);
}
if (($segs[count($segs) - 1] ?? '') === 'index.php') {
    array_pop($segs);
}
if (count($segs) > 2) {
    DwEmail::fail($sent, 'path must be /email, /email/{domain} or /email/{domain}/{local}', 404, 'bad_path');
}
$domainIn = $segs[0] ?? ($sent['domain'] ?? null);
$localIn = $segs[1] ?? ($sent['local'] ?? null);
if (is_string($domainIn) && strpos($domainIn, '@') !== false && $localIn === null) {
    [$localIn, $domainIn] = explode('@', $domainIn, 2);   // allow domain: "owner@example.com"
}

if ($sent === [] && $_SERVER['REQUEST_METHOD'] === 'GET') {
    Dw::jsonOut(200, ['path' => '/email', 'what' => 'Mail domains (verified by DNS), the ONE hidden mailbox per domain, aliases at /email/{domain}/{local}, and received messages as JSON. Create, read and delete only (no update).', 'fields' => $expected, 'scope' => 'Rows belong to the session brand. Brand, session ids and hidden mailbox addresses are never returned.']);
    exit;
}

$action = strtolower(trim((string)($sent['action'] ?? '')));
$domain = $domainIn === null || $domainIn === '' ? null : DwEmail::domainName($domainIn);
if ($domainIn !== null && $domainIn !== '' && $domain === null) {
    DwEmail::fail($sent, 'domain is not a valid domain name', 400, 'bad_domain');
}
$local = null;
if ($localIn !== null && $localIn !== '') {
    $local = DwEmail::localPart($localIn);
    if ($local === null || $domain === null) {
        DwEmail::fail($sent, 'local must be a-z, 0-9, dot, underscore or dash (max 64), with a domain', 400, 'bad_local');
    }
}
$level = $local !== null ? 'alias' : ($domain !== null ? 'domain' : 'root');
$allowed = [
    'root' => ['search' => 'READ', 'message' => 'READ'],
    'domain' => ['check' => 'READ', 'create' => 'CREATE', 'read' => 'READ', 'delete' => 'DELETE', 'search' => 'READ', 'messages' => 'READ', 'message' => 'READ', 'create_alias' => 'CREATE'],
    'alias' => ['create' => 'CREATE', 'read' => 'READ', 'delete' => 'DELETE', 'messages' => 'READ'],
][$level];
if (!isset($allowed[$action])) {
    DwEmail::fail($sent, 'action must be one of ' . implode(', ', array_keys($allowed)) . ' here (' . $level . ' level). Updates are not supported: delete and create again.', 400, 'bad_action');
}
if (DwEmail::conf() === null) {
    DwEmail::fail($sent, 'the mail system is not configured on this server yet', 503, 'email_not_configured');
}
try {
    $session = Dw::session($sent);
} catch (Throwable $e) {
    DwEmail::fail($sent, 'database unavailable', 500, 'database_unavailable');
}
if ($session === null) {
    DwEmail::fail($sent, 'a valid session is required', 401, 'session_required');
}
if (!Dw::allows($session, DwEmail::MODULE, [$allowed[$action]])) {
    DwEmail::fail($sent, 'this session does not have EMAIL ' . $allowed[$action], 403, 'forbidden');
}
$me = (string)$session['person_id'];
$brand = (string)$session['brand'];
DwEmail::setActor($me);
try {
    $app = Dw::pdo();
    $m = DwEmail::mailPdo();
} catch (Throwable $e) {
    error_log('email: db connect: ' . $e->getMessage());
    DwEmail::fail($sent, 'mail database unavailable', 500, 'database_unavailable');
}

$limit = 50;
if (isset($sent['limit'])) {
    if (!is_numeric($sent['limit']) || (int)$sent['limit'] < 1 || (int)$sent['limit'] > 100) {
        DwEmail::fail($sent, 'limit must be 1 to 100', 400, 'bad_limit');
    }
    $limit = (int)$sent['limit'];
}
$str = function (string $k, int $max) use ($sent): ?string {
    if (!isset($sent[$k]) || $sent[$k] === '') {
        return null;
    }
    if (!is_string($sent[$k]) || mb_strlen($sent[$k]) > $max || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $sent[$k])) {
        DwEmail::fail($sent, $k . ' must be text up to ' . $max . ' characters', 400, 'bad_' . $k);
    }
    return trim($sent[$k]);
};

/** The session brand's active domain row, or fail. */
$needDomain = function (bool $activeOnly = true) use ($m, $brand, $domain, $sent): array {
    $d = DwEmail::domainRow($m, $brand, (string)$domain);
    if ($d === null || isset($d['foreign'])) {
        DwEmail::fail($sent, 'no such mail domain on this brand', 404, 'domain_not_found');
    }
    if ($activeOnly && $d['status'] !== 'active') {
        DwEmail::fail($sent, 'this mail domain was deleted', 410, 'domain_deleted');
    }
    return $d;
};

$messageList = function (array $where, array $vals) use ($m, $brand, $sent, $limit, $str): array {
    $sql = 'SELECT j.id, j.thread_id, j.envelope_recipient, j.from_address, j.from_name, j.subject, j.received_at, j.spam_score, j.spam_action, j.link_status, j.summary_json, (SELECT COUNT(*) FROM email_files f WHERE f.email_json_id = j.id AND f.kind <> \'raw\') AS file_count FROM email_json j WHERE j.brand = ? AND j.parent_email_json_id IS NULL';
    array_unshift($vals, $brand);
    foreach ($where as $w) {
        $sql .= ' AND ' . $w;
    }
    if (($since = $str('since', 10)) !== null) {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $since);
        if (!$d || $d->format('Y-m-d') !== $since) {
            DwEmail::fail($sent, 'since must be YYYY-MM-DD', 400, 'bad_since');
        }
        $sql .= ' AND j.received_at >= ?';
        $vals[] = $since . ' 00:00:00';
    }
    if (($q = $str('q', 200)) !== null) {
        $sql .= " AND j.subject LIKE ? ESCAPE '\\\\'";
        $vals[] = '%' . addcslashes($q, '%_\\') . '%';
    }
    $sql .= ' ORDER BY j.received_at DESC, j.id DESC LIMIT ' . $limit;
    $st = $m->prepare($sql);
    $st->execute($vals);
    return array_map(function ($r) {
        $r['summary'] = $r['summary_json'] !== null ? json_decode((string)$r['summary_json'], true) : null;
        unset($r['summary_json']);
        $r['file_count'] = (int)$r['file_count'];
        return $r;
    }, $st->fetchAll(PDO::FETCH_ASSOC));
};

// ---------------- root level ----------------
if ($level === 'root' && $action === 'search') {
    $status = $str('status', 10) ?? 'active';
    if (!in_array($status, ['active', 'disabled', 'all'], true)) {
        DwEmail::fail($sent, 'status must be active, disabled or all', 400, 'bad_status');
    }
    $sql = 'SELECT ' . DwEmail::DOMAIN_COLS . ', (SELECT COUNT(*) FROM email_aliases a WHERE a.email_domain_id = email_domains.id AND a.status = \'active\') AS active_aliases FROM email_domains WHERE brand = ?' . ($status === 'all' ? '' : ' AND status = ?') . ' ORDER BY domain_name LIMIT ' . $limit;
    $st = $m->prepare($sql);
    $st->execute($status === 'all' ? [$brand] : [$brand, $status]);
    DwEmail::ok(['domains' => array_map(fn($r) => DwEmail::cleanDomain($r) + ['active_aliases' => (int)$r['active_aliases']], $st->fetchAll(PDO::FETCH_ASSOC))]);
}

if ($action === 'message') {
    $id = $str('id', 50);
    if ($id === null || !preg_match('/^[0-9a-f]{50}$/', $id)) {
        DwEmail::fail($sent, 'id (the message id) is required', 400, 'id_required');
    }
    $st = $m->prepare('SELECT j.*, d.domain_name FROM email_json j JOIN email_domains d ON d.id = j.email_domain_id WHERE j.id = ? AND j.brand = ?');
    $st->execute([$id, $brand]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (!$r || ($domain !== null && $r['domain_name'] !== $domain)) {
        DwEmail::fail($sent, 'no such message on this brand', 404, 'message_not_found');
    }
    foreach (['to_addresses', 'cc_addresses', 'reply_to_addresses', 'headers_json', 'summary_json'] as $k) {
        $r[$k] = $r[$k] !== null ? json_decode((string)$r[$k], true) : null;
    }
    $r['headers'] = $r['headers_json'];
    $r['summary'] = $r['summary_json'];
    foreach (['headers_json', 'summary_json', 'brand', 'company_id', 'raw_storage_path', 'json_storage_path'] as $k) {
        unset($r[$k]);
    }
    $f = $m->prepare('SELECT id, kind, filename, mime_type, content_id, is_message_rfc822, size_bytes, sha256, child_email_json_id, storage_host, created FROM email_files WHERE email_json_id = ? AND brand = ? ORDER BY created, id');
    $f->execute([$id, $brand]);
    $c = $m->prepare('SELECT id, subject, from_address FROM email_json WHERE parent_email_json_id = ? AND brand = ? ORDER BY created, id');
    $c->execute([$id, $brand]);
    $lp = $m->prepare('SELECT person_id, match_method, created FROM email_json_person WHERE email_json_id = ? AND brand = ?');
    $lp->execute([$id, $brand]);
    $lc = $m->prepare('SELECT company_id, match_method, created FROM email_json_company WHERE email_json_id = ? AND brand = ?');
    $lc->execute([$id, $brand]);
    DwEmail::ok(['message' => $r, 'files' => $f->fetchAll(PDO::FETCH_ASSOC), 'attached_messages' => $c->fetchAll(PDO::FETCH_ASSOC),
        'crm_links' => ['persons' => $lp->fetchAll(PDO::FETCH_ASSOC), 'companies' => $lc->fetchAll(PDO::FETCH_ASSOC)],
        'file_download' => 'not yet: attachment bytes stay encrypted on the mail host (phase 2)']);
}

// ---------------- domain level ----------------
if ($level === 'domain' && $action === 'check') {
    $bypass = DwEmail::bypassAllowed((string)$domain);
    DwEmail::ok(['domain' => $domain, 'dns' => DwEmail::dnsCheck($app, $brand, (string)$domain), 'staging_test_domain' => $bypass,
        'records' => DwEmail::requiredRecords($brand, (string)$domain)]);
}

if ($level === 'domain' && $action === 'create') {
    $existing = DwEmail::domainRow($m, $brand, (string)$domain);
    if ($existing !== null && isset($existing['foreign'])) {
        DwEmail::fail($sent, 'this domain belongs to another brand', 409, 'domain_taken');
    }
    if ($existing !== null && $existing['status'] === 'active') {
        DwEmail::fail($sent, 'this mail domain already exists', 409, 'already_exists', ['domain' => $existing]);
    }
    $bypass = DwEmail::bypassAllowed((string)$domain);
    $check = $bypass ? ['ok' => true, 'staging_bypass' => true, 'checked_at' => gmdate('c')] : DwEmail::dnsCheck($app, $brand, (string)$domain);
    if (empty($check['ok'])) {
        DwEmail::fail($sent, 'the DNS for this domain does not point at us yet: publish the records below, then try again', 409, 'dns_not_pointed',
            ['dns' => $check, 'records' => DwEmail::requiredRecords($brand, (string)$domain)]);
    }
    $conf = DwEmail::conf();
    $mxHost = (string)(($conf['mx_hosts'] ?? ['mx.' . DwBrand::domain()])[0]);
    $id = DwEmail::tx($m, $sent, $action, function () use ($m, $app, $brand, $me, $domain, $check, $existing, $mxHost) {
        if ($existing !== null) {   // a deleted domain of this brand: switch it back on (same hidden mailbox)
            DwEmail::archive($m, 'email_domains', $existing['id'], 'UPDATE');
            $m->prepare("UPDATE email_domains SET status = 'active', dns_verified_at = NOW(), dns_check_json = ?, disabled_at = NULL, disabled_by = NULL WHERE id = ? AND brand = ?")
                ->execute([json_encode($check), $existing['id'], $brand]);
            return $existing['id'];
        }
        $id = Dw::randId();
        $mailbox = Dw::randId() . '@' . $domain;   // the ONE hidden real mailbox; never returned by the API
        $m->prepare("INSERT INTO email_domains (id, brand, company_id, domain_name, mailbox_address, status, mx_hostname, dns_verified_at, dns_check_json, verify_token, dkim_selector, created, created_by) VALUES (?, ?, ?, ?, ?, 'active', ?, NOW(), ?, ?, 'dw2026', NOW(), ?)")
            ->execute([$id, $brand, DwEmail::companyId($app, $brand), $domain, $mailbox, $mxHost, json_encode($check), DwEmail::verifyToken($brand, (string)$domain), $me]);
        DwEmail::archive($m, 'email_domains', $id, 'INSERT');
        return $id;
    });
    DwEmail::ok(['message' => 'OK create success', 'id' => $id, 'domain' => DwEmail::domainRow($m, $brand, (string)$domain)]);
}

if ($level === 'domain' && $action === 'read') {
    $d = $needDomain(false);
    DwEmail::ok(['domain' => $d, 'records' => DwEmail::requiredRecords($brand, (string)$domain)]);
}

if ($level === 'domain' && $action === 'delete') {
    $d = $needDomain(true);
    DwEmail::tx($m, $sent, $action, function () use ($m, $d, $brand, $me) {
        DwEmail::archive($m, 'email_domains', $d['id'], 'UPDATE');
        $m->prepare("UPDATE email_domains SET status = 'disabled', disabled_at = NOW(), disabled_by = ? WHERE id = ? AND brand = ?")->execute([$me, $d['id'], $brand]);
    });
    DwEmail::ok(['message' => 'OK delete success', 'id' => $d['id'], 'note' => 'The domain stops receiving mail at once. Stored messages and history are kept; create it again to switch it back on.']);
}

if ($level === 'domain' && $action === 'search') {
    $d = $needDomain(false);
    $status = $str('status', 10) ?? 'active';
    if (!in_array($status, ['active', 'disabled', 'all'], true)) {
        DwEmail::fail($sent, 'status must be active, disabled or all', 400, 'bad_status');
    }
    $st = $m->prepare('SELECT ' . DwEmail::ALIAS_COLS . ' FROM email_aliases WHERE brand = ? AND email_domain_id = ?' . ($status === 'all' ? '' : ' AND status = ?') . ' ORDER BY address LIMIT ' . $limit);
    $st->execute($status === 'all' ? [$brand, $d['id']] : [$brand, $d['id'], $status]);
    DwEmail::ok(['domain' => $domain, 'aliases' => $st->fetchAll(PDO::FETCH_ASSOC)]);
}

if ($action === 'messages') {
    $d = $needDomain(false);
    if ($level === 'alias') {
        DwEmail::ok(['address' => $local . '@' . $domain, 'messages' => $messageList(['j.email_domain_id = ?', 'j.envelope_recipient = ?'], [$d['id'], $local . '@' . $domain])]);
    }
    DwEmail::ok(['domain' => $domain, 'messages' => $messageList(['j.email_domain_id = ?'], [$d['id']])]);
}

// ---------------- alias create (named or generated) ----------------
if ($action === 'create_alias' || ($level === 'alias' && $action === 'create')) {
    $d = $needDomain(true);
    $provider = $str('provider_name', 100);
    if ($action === 'create_alias' && $provider === null) {
        DwEmail::fail($sent, 'provider_name is required to generate an alias (or POST create to /email/{domain}/{local} to pick the name)', 400, 'provider_required');
    }
    $personId = $str('person_id', 50);
    if ($personId !== null && !DwEmail::personOnBrand($app, $brand, $personId)) {
        DwEmail::fail($sent, 'person_id is not a person on this brand', 404, 'person_not_found');
    }
    $fields = ['provider_domain' => $str('provider_domain', 253), 'account_label' => $str('account_label', 200), 'notes' => $str('notes', 5000)];
    $makeLocal = $action === 'create_alias';
    if (!$makeLocal) {
        $ex = DwEmail::aliasRow($m, $brand, $local . '@' . $domain);
        if ($ex !== null) {
            if (isset($ex['foreign'])) {
                DwEmail::fail($sent, 'that address is taken', 409, 'already_exists');
            }
            if ($ex['status'] === 'disabled') {
                DwEmail::fail($sent, 'that address was deleted and is retired: addresses are never reused so old mail cannot reach a new owner', 409, 'address_retired', ['alias' => $ex]);
            }
            DwEmail::fail($sent, 'that alias already exists', 409, 'already_exists', ['alias' => $ex]);
        }
        $hidden = $m->prepare('SELECT 1 FROM email_domains WHERE mailbox_address = ?');
        $hidden->execute([$local . '@' . $domain]);
        if ($hidden->fetchColumn()) {
            DwEmail::fail($sent, 'that address is taken', 409, 'already_exists');
        }
    }
    $res = null;
    for ($try = 0; $try < 5 && $res === null; $try++) {
        $lp = $makeLocal ? DwEmail::generatedLocal($provider) : (string)$local;
        try {
            $m->beginTransaction();
            $id = Dw::randId();
            $m->prepare("INSERT INTO email_aliases (id, brand, company_id, email_domain_id, person_id, local_part, address, purpose, provider_name, provider_domain, account_label, notes, status, created, created_by) VALUES (?, ?, (SELECT company_id FROM email_domains WHERE id = ?), ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', NOW(), ?)")
                ->execute([$id, $brand, $d['id'], $d['id'], $personId, $lp, $lp . '@' . $domain, $makeLocal ? 'third_party_account' : 'alias', $provider, $fields['provider_domain'], $fields['account_label'], $fields['notes'], $me]);
            DwEmail::archive($m, 'email_aliases', $id, 'INSERT');
            $m->commit();
            $res = [$id, $lp . '@' . $domain];
        } catch (Throwable $e) {
            if ($m->inTransaction()) {
                $m->rollBack();
            }
            if (!($e instanceof PDOException && ($e->errorInfo[1] ?? 0) === 1062 && $makeLocal)) {
                if ($e instanceof PDOException && ($e->errorInfo[1] ?? 0) === 1062) {
                    DwEmail::fail($sent, 'that alias already exists', 409, 'already_exists');
                }
                error_log('email alias create: ' . $e->getMessage());
                DwEmail::fail($sent, 'could not complete create', 500, 'server_error');
            }
        }
    }
    if ($res === null) {
        DwEmail::fail($sent, 'could not generate a unique alias', 500, 'server_error');
    }
    DwEmail::ok(['message' => 'OK create success', 'id' => $res[0], 'address' => $res[1], 'alias' => DwEmail::aliasRow($m, $brand, $res[1])]);
}

// ---------------- alias read / delete ----------------
$address = $local . '@' . $domain;
$alias = DwEmail::aliasRow($m, $brand, $address);
if ($alias === null || isset($alias['foreign'])) {
    DwEmail::fail($sent, 'no such alias on this brand', 404, 'alias_not_found');
}
if ($action === 'read') {
    DwEmail::ok(['alias' => $alias]);
}
// delete = switch off (rows and history stay; the address is retired, never reused)
if ($alias['status'] === 'disabled') {
    DwEmail::fail($sent, 'this alias was already deleted', 410, 'alias_deleted', ['alias' => $alias]);
}
$reason = $str('reason', 255);
DwEmail::tx($m, $sent, $action, function () use ($m, $alias, $brand, $me, $reason) {
    DwEmail::archive($m, 'email_aliases', $alias['id'], 'UPDATE');
    $m->prepare("UPDATE email_aliases SET status = 'disabled', disabled_at = NOW(), disabled_by = ?, disable_reason = ? WHERE id = ? AND brand = ?")->execute([$me, $reason, $alias['id'], $brand]);
});
DwEmail::ok(['message' => 'OK delete success', 'id' => $alias['id'], 'address' => $address, 'note' => 'New mail to this address is now rejected. Stored messages are kept.']);
