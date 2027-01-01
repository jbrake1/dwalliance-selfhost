<?php
declare(strict_types=1);
// /email_relay/ (2026-12-17, issue #124): per-brand pass-through email relays (the brand's own SMTP server or provider,
// Gmail first) and CRM sends through them, with a send log tied to a person (PRSN) or company (CMPNY).
//   Relays: create, read (get), list, update, delete, test.   Mail: send, list_logs (logs).
// Staff only: JSON session + brand (from /session) with module EMAIL_RELAY rights (refs #124):
// READ (read, list, list_logs), CREATE (create, send), UPDATE (update, test), DELETE (delete). send with create_note
// also needs NOTE CREATE. Relays have names (label; "name" is accepted as an alias) and can be picked by name.
// No platform send limits: the relays belong to the brands (no platform-imposed sending limits).
// Secrets (auth_secret) are encrypted at rest (lib/DwEmailRelay.php) and never returned: reads show has_secret only.
// email_relay writes email_relay_history (INSERT, UPDATE, DELETE) in the same transaction. Every send and test attempt,
// sent or failed, is a crm_email_log row.
require_once '/var/www/html/lib/Dw.php';
require_once '/var/www/html/lib/DwEmailRelay.php';

const ER_MAX_RCPTS = 50;
const ER_MAX_BODY = 1000000;
const ER_MAX_HTML = 2000000;
const ER_OUT_COLS = 'id, label, provider_type, from_name, from_email, reply_to, is_default, status, host, port, encryption, auth_type, auth_username, auth_secret_enc, oauth_access_token_enc, oauth_expires_at, last_tested_at, last_error, created, created_by, last_updated, last_updated_by, brand';
const ER_LOG_COLS = 'id, relay_id, purpose, owner_type, owner_id, from_email, to_email, cc, bcc, subject, body_preview, status, provider_message_id, error_message, note_id, sent_at, created, created_by';

function erOut(int $code, array $payload): void
{
    $db = $GLOBALS['db'] ?? null;
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    header('Cache-Control: no-store');
    Dw::jsonOut($code, $payload);
    exit;
}

function erFail(string $error, int $code = 400, array $extra = []): void
{
    erOut($code, ['ok' => false, 'error' => $error] + $extra + ['help' => 'GET /email_relay/ (or POST without action) lists fields and actions']);
}

function erHelp(): void
{
    erOut(200, [
        'ok' => true,
        'path' => '/email_relay/',
        'method' => 'POST, JSON body',
        'what' => 'Send CRM email through your own SMTP server or native REST email provider (postmark, mailtrap, mailersend, smtp2go). Relays belong to your brand; every send and test is logged.',
        'who' => 'Staff: send session and brand (from /session); brand must match the session. Module EMAIL_RELAY rights: READ for read, list, list_logs; CREATE for create, send; UPDATE for update, test; DELETE for delete. send with create_note also needs NOTE CREATE.',
        'relay_fields' => [
            'label' => 'the name of this relay account, up to 100 characters (e.g. "Support Gmail"). create: required. "name" is an alias for label on create and update; send both only with the same value. Names can repeat; picking a relay by a repeated name answers 409.',
            'provider_type' => 'smtp (default), postmark, mailtrap, mailersend, smtp2go (all built). gmail_oauth, resend, sendgrid, ses can be saved but test and send answer 501 until built.',
            'from_email' => 'create: required. For Gmail use the Gmail address or a verified "Send mail as" alias, or Gmail rewrites From. For REST providers use a verified sender/domain.',
            'from_name, reply_to' => 'optional sender name and Reply-To address',
            'host' => 'smtp: required host name, e.g. smtp.gmail.com (private, loopback and link-local addresses are refused). Optional/unused for REST providers (endpoints are hardcoded HTTPS).',
            'port' => 'smtp: optional; default 587 for starttls, 465 for ssl, 25 for none. Allowed: ' . implode(', ', DwEmailRelay::allowedPorts()) . '. Optional/unused for REST providers.',
            'encryption' => 'smtp: starttls (default, port 587), ssl (implicit TLS, port 465) or none (no password allowed without TLS). REST providers always use HTTPS (stored as ssl).',
            'auth_type' => 'smtp: plain_login (default), api_key, none. REST providers: api_key (default for postmark, smtp2go) or bearer_token (default for mailtrap, mailersend); either is accepted. oauth2 is reserved (501).',
            'auth_username' => 'smtp: login username (e.g. you@gmail.com). Unused for REST providers.',
            'auth_secret' => 'write only: SMTP password/App Password (spaces removed for Gmail) or REST provider API key/token (required for postmark, mailtrap, mailersend, smtp2go). Never returned; reads show only has_secret true or false. Leave it out on update to keep the saved one; clear_secret: true removes it.',
            'is_default' => 'true makes this the brand default relay (the previous default is unset). The first relay of a brand becomes default.',
            'status' => 'active or disabled (error is set by test or send when the server refuses)',
        ],
        'actions' => [
            'create' => 'relay fields. Returns id and relay.',
            'read' => 'id, or the relay name in relay_name (relay_label is the same). (get is the same.)',
            'list' => 'optional status. Returns relays (default first) and default_relay_id.',
            'update' => 'id, or the relay name in relay_name (relay_label), plus any relay fields to change (label or name to rename).',
            'delete' => 'id, or the relay name in relay_name (relay_label).',
            'test' => 'id, or the relay name in relay_name (relay_label); optional to_email (default from_email), optional send_email false (SMTP only: connect, TLS and login without sending; REST providers require send_email true). Updates last_tested_at, last_error and status.',
            'send' => 'to_email, subject, body (plain text) and/or html_body; optional cc, bcc (string with commas, or list; up to ' . ER_MAX_RCPTS . ' recipients in all), relay_id or relay_name (relay_label; case-insensitive name, 409 if two relays share it; default: the brand default relay), owner_type PRSN or CMPNY with owner_id (a person or company on your brand), create_note true (adds a /notes note when sent).',
            'list_logs' => 'optional owner_type + owner_id, relay_id, status (sent, failed), purpose (send, test), id, since (YYYY-MM-DD), limit 1 to 100 (default 50), offset, include_body true. (logs is the same.)',
        ],
        'gmail_example' => ['action' => 'create', 'label' => 'Support Gmail', 'provider_type' => 'smtp', 'host' => 'smtp.gmail.com', 'port' => 587, 'encryption' => 'starttls', 'auth_type' => 'plain_login', 'auth_username' => 'you@gmail.com', 'auth_secret' => '(Google App Password)', 'from_email' => 'you@gmail.com', 'from_name' => 'Your Name', 'is_default' => true],
        'rest_examples' => [
            'postmark' => ['action' => 'create', 'label' => 'Brand Postmark', 'provider_type' => 'postmark', 'auth_secret' => '(Postmark Server Token)', 'from_email' => 'hello@example.com', 'from_name' => 'Your Brand'],
            'mailtrap' => ['action' => 'create', 'label' => 'Brand Mailtrap', 'provider_type' => 'mailtrap', 'auth_secret' => '(Mailtrap API Token)', 'from_email' => 'hello@example.com', 'from_name' => 'Your Brand'],
            'mailersend' => ['action' => 'create', 'label' => 'Brand MailerSend', 'provider_type' => 'mailersend', 'auth_secret' => '(MailerSend API Token)', 'from_email' => 'hello@example.com', 'from_name' => 'Your Brand'],
            'smtp2go' => ['action' => 'create', 'label' => 'Brand SMTP2GO', 'provider_type' => 'smtp2go', 'auth_secret' => '(SMTP2GO API Key)', 'from_email' => 'hello@example.com', 'from_name' => 'Your Brand'],
        ],
        'times' => 'Dates are database server time; responses include db_utc_offset.',
    ]);
}

function erStr(array $in, string $k): ?string
{
    if (!array_key_exists($k, $in) || $in[$k] === null) {
        return null;
    }
    if (!is_scalar($in[$k]) || is_bool($in[$k])) {
        erFail($k . ' must be a string');
    }
    return trim((string)$in[$k]);
}

function erBool(array $in, string $k): ?bool
{
    if (!array_key_exists($k, $in) || $in[$k] === null) {
        return null;
    }
    $v = $in[$k];
    if (is_bool($v)) {
        return $v;
    }
    $s = strtolower(trim((string)(is_scalar($v) ? $v : '')));
    if (in_array($s, ['1', 'true', 'yes', 'y', 'on'], true)) {
        return true;
    }
    if (in_array($s, ['0', 'false', 'no', 'n', 'off', ''], true)) {
        return false;
    }
    erFail($k . ' must be true or false');
    return null;
}

function erText(?string $v, string $k, int $max, bool $oneLine = true): ?string
{
    if ($v === null || $v === '') {
        return null;
    }
    if (mb_strlen($v) > $max || ($oneLine && preg_match('/[\x00-\x1f\x7f]/', $v)) || !mb_check_encoding($v, 'UTF-8')) {
        erFail($k . ' must be one line of text, up to ' . $max . ' characters');
    }
    return $v;
}

function erEmail(?string $v, string $k): ?string
{
    if ($v === null || $v === '') {
        return null;
    }
    if (strlen($v) > 254 || filter_var($v, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\s<>,;"]/', $v)) {
        erFail($k . ' must be a valid email address');
    }
    return $v;
}

function erEmails(array $in, string $k): array
{
    if (!isset($in[$k]) || $in[$k] === '' || $in[$k] === []) {
        return [];
    }
    $list = is_array($in[$k]) ? $in[$k] : (is_string($in[$k]) ? explode(',', $in[$k]) : null);
    if ($list === null) {
        erFail($k . ' must be an email address, a comma separated string, or a list');
    }
    $out = [];
    foreach ($list as $e) {
        if (!is_string($e)) {
            erFail($k . ' must hold email addresses');
        }
        $e = trim($e);
        if ($e !== '') {
            $out[strtolower($e)] = erEmail($e, $k);
        }
    }
    return array_values($out);
}

function erDbOffset(PDO $db): string
{
    $t = (string)$db->query("SELECT TIME_FORMAT(TIMEDIFF(NOW(), UTC_TIMESTAMP()), '%H:%i')")->fetchColumn();
    return str_starts_with($t, '-') ? $t : '+' . $t;
}

function erPublic(array $r): array
{
    return [
        'id' => (string)$r['id'],
        'label' => $r['label'],
        'provider_type' => $r['provider_type'],
        'from_name' => $r['from_name'],
        'from_email' => $r['from_email'],
        'reply_to' => $r['reply_to'],
        'is_default' => $r['is_default'] === 'YES',
        'status' => $r['status'],
        'host' => $r['host'],
        'port' => $r['port'] === null ? null : (int)$r['port'],
        'encryption' => $r['encryption'],
        'auth_type' => $r['auth_type'],
        'auth_username' => $r['auth_username'],
        'has_secret' => ($r['auth_secret_enc'] ?? null) !== null && $r['auth_secret_enc'] !== '',
        'has_oauth_token' => ($r['oauth_access_token_enc'] ?? null) !== null && $r['oauth_access_token_enc'] !== '',
        'oauth_expires_at' => $r['oauth_expires_at'],
        'last_tested_at' => $r['last_tested_at'],
        'last_error' => $r['last_error'],
        'created' => $r['created'],
        'created_by' => $r['created_by'],
        'last_updated' => $r['last_updated'],
        'last_updated_by' => $r['last_updated_by'],
    ];
}

// Find a relay on the brand by name (label), case-insensitive. 404 if none, 409 if more than one.
function erLoadByName(PDO $db, string $brand, string $name): array
{
    if ($name === '' || mb_strlen($name) > 100) {
        erFail('relay_name must be a relay name of up to 100 characters');
    }
    $q = $db->prepare('SELECT ' . ER_OUT_COLS . ' FROM email_relay WHERE brand = ? AND label = ? ORDER BY created, id LIMIT 3');
    $q->execute([$brand, $name]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) {
        erFail('no relay named "' . $name . '" on this brand', 404);
    }
    if (count($rows) > 1) {
        erFail('more than one relay is named "' . $name . '" on this brand; use relay_id', 409, ['relay_ids' => array_map(fn($r) => (string)$r['id'], $rows)]);
    }
    return $rows[0];
}

// The relay a request points at: id (or relay_id), else relay_name / relay_label.
function erPick(PDO $db, string $brand, array $in, bool $lock, bool $useRelayId): array
{
    $id = '';
    foreach ($useRelayId ? ['relay_id', 'id'] : ['id'] as $k) {
        $v = trim((string)(is_scalar($in[$k] ?? null) ? $in[$k] : ''));
        if ($v !== '') {
            $id = $v;
            break;
        }
    }
    $name = '';
    foreach (['relay_name', 'relay_label'] as $k) {
        $v = erStr($in, $k);
        if ($v !== null && $v !== '') {
            $name = $v;
            break;
        }
    }
    if ($id !== '' && $name !== '') {
        erFail('send either the relay id or relay_name, not both');
    }
    if ($id === '' && $name !== '') {
        return erLoadByName($db, $brand, $name);
    }
    return erLoad($db, $brand, $id, $lock);
}

function erLoad(PDO $db, string $brand, string $id, bool $lock): array
{
    if ($id === '' || strlen($id) > 50) {
        erFail('id is required');
    }
    $q = $db->prepare('SELECT ' . ER_OUT_COLS . ' FROM email_relay WHERE id = ? AND brand = ?' . ($lock ? ' FOR UPDATE' : ''));
    $q->execute([$id, $brand]);
    $r = $q->fetch(PDO::FETCH_ASSOC);
    if (!$r) {
        erFail('relay not found on this brand (send id or relay_name)', 404);
    }
    return $r;
}

// Relay fields from the request, validated against the row they will produce. Returns [columns, secret|null|false, warnings]
// (secret false = keep, null = clear).
function erRelayValues(array $in, ?array $old): array
{
    $v = [];
    $create = $old === null;
    $label = erStr($in, 'label');
    $name = erStr($in, 'name');
    if ($label !== null && $name !== null && $label !== $name) {
        erFail('label and name are the same field; send one of them');
    }
    $label = $label ?? $name;
    if ($label !== null) {
        $v['label'] = erText($label, 'label', 100);
        if ($v['label'] === null) {
            erFail('label (name) cannot be empty');
        }
    }
    if (($s = erStr($in, 'provider_type')) !== null) {
        $s = strtolower($s);
        if (!in_array($s, DwEmailRelay::PROVIDERS, true)) {
            erFail('provider_type must be one of ' . implode(', ', DwEmailRelay::PROVIDERS));
        }
        $v['provider_type'] = $s;
    }
    foreach (['from_email', 'reply_to'] as $k) {
        if (($s = erStr($in, $k)) !== null) {
            $v[$k] = erEmail($s, $k);
        }
    }
    if (($s = erStr($in, 'from_name')) !== null) {
        $v['from_name'] = erText($s, 'from_name', 100);
    }
    if (($s = erStr($in, 'auth_username')) !== null) {
        $v['auth_username'] = erText($s, 'auth_username', 254);
    }
    if (($s = erStr($in, 'status')) !== null) {
        $s = strtolower($s);
        if (!in_array($s, ['active', 'disabled'], true)) {
            erFail('status must be active or disabled');
        }
        $v['status'] = $s;
    }
    if (($s = erStr($in, 'encryption')) !== null) {
        $s = strtolower($s);
        if (!in_array($s, DwEmailRelay::ENCRYPTIONS, true)) {
            erFail('encryption must be starttls, ssl or none');
        }
        $v['encryption'] = $s;
    }
    if (($s = erStr($in, 'auth_type')) !== null) {
        $s = strtolower($s);
        if (!in_array($s, DwEmailRelay::AUTH_TYPES, true)) {
            erFail('auth_type must be one of ' . implode(', ', DwEmailRelay::AUTH_TYPES));
        }
        $v['auth_type'] = $s;
    }
    if (($s = erStr($in, 'host')) !== null) {
        if ($s === '') {
            $v['host'] = null;
        } else {
            $h = DwEmailRelay::hostSyntax($s);
            if ($h === null) {
                erFail('host must be a host name such as smtp.gmail.com (no scheme, no port)');
            }
            $v['host'] = $h;
        }
    }
    if (array_key_exists('port', $in)) {
        if ($in['port'] === null || $in['port'] === '') {
            $v['port'] = null;
        } else {
            $p = $in['port'];
            if (!(is_int($p) || (is_string($p) && preg_match('/^\d{1,5}$/', trim($p)))) || (int)$p < 1 || (int)$p > 65535) {
                erFail('port must be a whole number');
            }
            if (!DwEmailRelay::portAllowed((int)$p)) {
                erFail('port ' . (int)$p . ' is not allowed (use ' . implode(', ', DwEmailRelay::allowedPorts()) . ')');
            }
            $v['port'] = (int)$p;
        }
    }
    $targetProvider = (string)($v['provider_type'] ?? ($old['provider_type'] ?? 'smtp'));
    $isRest = DwEmailRelay::isRestProvider($targetProvider);
    if ($isRest) {
        if (!array_key_exists('encryption', $v) && ($create || (isset($v['provider_type']) && !DwEmailRelay::isRestProvider((string)($old['provider_type'] ?? ''))))) {
            $v['encryption'] = 'ssl';
        }
        if (!array_key_exists('auth_type', $v) && ($create || (isset($v['provider_type']) && !DwEmailRelay::isRestProvider((string)($old['provider_type'] ?? ''))))) {
            $v['auth_type'] = DwEmailRelay::REST_DEFAULT_AUTH[$targetProvider];
        }
    }
    $row = array_merge($old ?? ['provider_type' => 'smtp', 'encryption' => $isRest ? 'ssl' : 'starttls', 'auth_type' => $isRest ? DwEmailRelay::REST_DEFAULT_AUTH[$targetProvider] : 'plain_login', 'status' => 'active', 'port' => null, 'host' => null, 'auth_username' => null, 'label' => null, 'from_email' => null, 'auth_secret_enc' => null], $v);
    if (!$isRest && !array_key_exists('port', $v) && ($create || array_key_exists('encryption', $v)) && ($create || $row['port'] === null || in_array((int)$row['port'], [25, 465, 587], true))) {
        $v['port'] = $row['port'] = ['starttls' => 587, 'ssl' => 465, 'none' => 25][$row['encryption']];
    }
    // secret
    $secret = false;
    if (erBool($in, 'clear_secret') === true) {
        $secret = null;
    }
    if (array_key_exists('auth_secret', $in) && $in['auth_secret'] !== null && $in['auth_secret'] !== '') {
        if (!is_string($in['auth_secret']) || strlen($in['auth_secret']) > 4096 || preg_match('/[\x00\r\n]/', $in['auth_secret'])) {
            erFail('auth_secret must be a string of up to 4096 characters on one line');
        }
        $secret = $in['auth_secret'];
        if ($row['provider_type'] === 'smtp' && preg_match('/(^|\.)(gmail|googlemail)\.com$/', (string)$row['host']) && preg_match('/^\s*[a-z]{4}( [a-z]{4}){3}\s*$/i', $secret)) {
            $secret = str_replace(' ', '', trim($secret));   // Google shows App Passwords in four groups
        }
    }
    foreach (['label', 'from_email'] as $k) {
        if ($row[$k] === null || $row[$k] === '') {
            erFail($k . ' is required');
        }
    }
    $warnings = [];
    $hasSecret = $secret !== false ? $secret !== null : ($row['auth_secret_enc'] ?? null) !== null;
    if ($row['provider_type'] === 'smtp') {
        if ($row['host'] === null) {
            erFail('host is required for provider_type smtp');
        }
        if ($create || array_key_exists('host', $v)) {
            try {
                DwEmailRelay::resolve((string)$row['host']);
            } catch (DwEmailRelayError $e) {
                erFail($e->getMessage(), 400);
            }
        }
        if (in_array($row['auth_type'], ['plain_login', 'api_key'], true)) {
            if ($row['auth_username'] === null || $row['auth_username'] === '' || !$hasSecret) {
                erFail('auth_username and auth_secret are required for auth_type ' . $row['auth_type'] . ' (or use auth_type none)');
            }
            if ($row['encryption'] === 'none' && empty(DwEmailRelay::config()['allow_auth_without_tls'])) {
                erFail('encryption none cannot carry a password; use starttls (587) or ssl (465)');
            }
        }
        if (in_array($row['auth_type'], ['bearer_token', 'oauth2'], true)) {
            $warnings[] = 'auth_type ' . $row['auth_type'] . ' is saved but not built yet for SMTP; test and send answer 501';
        }
        if (preg_match('/(^|\.)(gmail|googlemail)\.com$/', (string)$row['host']) && strcasecmp((string)$row['auth_username'], (string)$row['from_email']) !== 0) {
            $warnings[] = 'Gmail sends as auth_username unless from_email is a verified "Send mail as" alias in that Gmail account';
        }
        if ($row['encryption'] === 'starttls' && (int)$row['port'] === 465) {
            $warnings[] = 'port 465 normally needs encryption ssl';
        }
        if ($row['encryption'] === 'ssl' && (int)$row['port'] === 587) {
            $warnings[] = 'port 587 normally needs encryption starttls';
        }
    } elseif ($isRest) {
        if (!in_array($row['auth_type'], ['api_key', 'bearer_token'], true)) {
            erFail('auth_type must be api_key or bearer_token for provider_type ' . $row['provider_type']);
        }
        if (!$hasSecret) {
            erFail('auth_secret (API key/token) is required for provider_type ' . $row['provider_type']);
        }
    } else {
        $warnings[] = 'provider_type ' . $row['provider_type'] . ' is saved but not built yet; test and send answer 501';
    }
    return [$v, $secret, $warnings];
}

function erUnsetDefaults(PDO $db, string $brand, string $keepId, string $actor): void
{
    $q = $db->prepare("SELECT id FROM email_relay WHERE brand = ? AND is_default = 'YES' AND id <> ? FOR UPDATE");
    $q->execute([$brand, $keepId]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $oid) {
        Dw::history($db, 'email_relay', (string)$oid, 'UPDATE');
        $db->prepare("UPDATE email_relay SET is_default = 'NO', last_updated = NOW(), last_updated_by = ? WHERE id = ? AND brand = ?")->execute([$actor, $oid, $brand]);
    }
}

// Relay status after a test or send. Only connection, TLS and login problems mark the relay error.
function erMark(PDO $db, array $relay, string $actor, ?string $error, bool $tested, ?string $kind = null): void
{
    $status = (string)$relay['status'];
    if ($status !== 'disabled') {
        if ($error === null) {
            $status = 'active';
        } elseif ($tested || in_array((string)$kind, ['connect', 'tls', 'auth', 'ssrf', 'key', 'host'], true)) {
            $status = 'error';
        }
    }
    $lastError = $error === null ? null : substr($error, 0, 500);
    if (!$tested && $status === $relay['status'] && $lastError === $relay['last_error']) {
        return;
    }
    $db->beginTransaction();
    Dw::history($db, 'email_relay', (string)$relay['id'], 'UPDATE');
    $db->prepare('UPDATE email_relay SET status = ?, last_error = ?' . ($tested ? ', last_tested_at = NOW()' : '') . ' WHERE id = ? AND brand = ?')
        ->execute([$status, $lastError, $relay['id'], $relay['brand']]);
    $db->commit();
}

function erLog(PDO $db, array $f): string
{
    $id = Dw::randId();
    $db->prepare('INSERT INTO crm_email_log (id, relay_id, purpose, owner_type, owner_id, from_email, to_email, cc, bcc, subject, body_preview, body, html_body, status, provider_message_id, error_message, note_id, sent_at, created, created_by, brand) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), ?, ?)')
        ->execute([
            $id, $f['relay_id'], $f['purpose'], $f['owner_type'] ?? null, $f['owner_id'] ?? null, $f['from_email'], $f['to_email'],
            ($f['cc'] ?? []) === [] ? null : implode(', ', $f['cc']), ($f['bcc'] ?? []) === [] ? null : implode(', ', $f['bcc']),
            mb_substr((string)$f['subject'], 0, 998), $f['body'] === null ? null : mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)$f['body'])), 0, 200),
            $f['body'], $f['html_body'] ?? null, $f['status'], $f['provider_message_id'] ?? null,
            isset($f['error_message']) ? substr((string)$f['error_message'], 0, 500) : null, $f['note_id'] ?? null, $f['created_by'], $f['brand'],
        ]);
    return $id;
}

function erLogItem(array $r, bool $body): array
{
    $o = [];
    foreach (explode(', ', ER_LOG_COLS) as $c) {
        $o[$c] = $r[$c] ?? null;
    }
    $o['cc'] = $o['cc'] === null ? [] : explode(', ', (string)$o['cc']);
    $o['bcc'] = $o['bcc'] === null ? [] : explode(', ', (string)$o['bcc']);
    if ($body) {
        $o['body'] = $r['body'] ?? null;
        $o['html_body'] = $r['html_body'] ?? null;
    }
    return $o;
}

// ---- request ---------------------------------------------------------------------------------------------------------

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    erHelp();
}
$in = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($in)) {
    $in = $_POST ?: [];
}
$action = strtolower(trim((string)(is_string($in['action'] ?? null) ? $in['action'] : '')));
if ($action === '') {
    erHelp();
}
$action = ['get' => 'read', 'logs' => 'list_logs'][$action] ?? $action;
$rights = ['create' => 'CREATE', 'read' => 'READ', 'list' => 'READ', 'update' => 'UPDATE', 'delete' => 'DELETE', 'test' => 'UPDATE', 'send' => 'CREATE', 'list_logs' => 'READ'];
if (!isset($rights[$action])) {
    erFail('action must be one of ' . implode(', ', array_keys($rights)) . ' (get = read, logs = list_logs)');
}

try {
    $s = Dw::session($in);
    if ($s === null) {
        erFail('a valid session is required', 401);
    }
    $brand = trim((string)(is_string($in['brand'] ?? null) ? $in['brand'] : ''));
    if ($brand === '' || !hash_equals((string)$s['brand'], $brand)) {
        erFail('brand does not match this session', 403);
    }
    if (!Dw::allows($s, 'EMAIL_RELAY', [$rights[$action]])) {
        erFail('this session needs module EMAIL_RELAY right ' . $rights[$action], 403);
    }
    $actor = (string)$s['person_id'];
    $db = Dw::pdo();
    if ($action === 'read') {
        $r = erPick($db, $brand, $in, false, false);
        erOut(200, ['ok' => true, 'relay' => erPublic($r), 'db_utc_offset' => erDbOffset($db)]);
    }

    if ($action === 'list') {
        $st = erStr($in, 'status');
        $sql = 'SELECT ' . ER_OUT_COLS . ' FROM email_relay WHERE brand = ?';
        $args = [$brand];
        if ($st !== null && $st !== '' && $st !== 'all') {
            if (!in_array($st, ['active', 'disabled', 'error'], true)) {
                erFail('status must be active, disabled, error or all');
            }
            $sql .= ' AND status = ?';
            $args[] = $st;
        }
        $q = $db->prepare($sql . " ORDER BY is_default = 'YES' DESC, created, id LIMIT 200");
        $q->execute($args);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $items = array_map('erPublic', $rows);
        $def = null;
        foreach ($items as $it) {
            if ($it['is_default']) {
                $def = $it['id'];
            }
        }
        erOut(200, ['ok' => true, 'relays' => $items, 'default_relay_id' => $def, 'key_ready' => DwEmailRelay::keyReady(), 'db_utc_offset' => erDbOffset($db)]);
    }

    if ($action === 'create') {
        [$v, $secret, $warnings] = erRelayValues($in, null);
        $newId = Dw::randId();
        $enc = null;
        if (is_string($secret)) {
            $enc = DwEmailRelay::encrypt($secret, DwEmailRelay::aad($brand, $newId, 'auth_secret'));
        }
        $wantDefault = erBool($in, 'is_default');
        $db->beginTransaction();
        $q = $db->prepare("SELECT COUNT(*) FROM email_relay WHERE brand = ? AND is_default = 'YES' FOR UPDATE");
        $q->execute([$brand]);
        $isDefault = $wantDefault === true || ($wantDefault !== false && (int)$q->fetchColumn() === 0);
        if ($isDefault) {
            erUnsetDefaults($db, $brand, $newId, $actor);
        }
        $cols = array_merge($v, ['auth_secret_enc' => $enc, 'is_default' => $isDefault ? 'YES' : 'NO']);
        $names = array_keys($cols);
        $db->prepare('INSERT INTO email_relay (id, ' . implode(', ', $names) . ', created, created_by, brand) VALUES (?' . str_repeat(', ?', count($names)) . ', NOW(), ?, ?)')
            ->execute([$newId, ...array_values($cols), $actor, $brand]);
        Dw::history($db, 'email_relay', $newId, 'INSERT');
        $db->commit();
        erOut(200, ['ok' => true, 'id' => $newId, 'relay' => erPublic(erLoad($db, $brand, $newId, false)), 'warnings' => $warnings]);
    }

    if ($action === 'update') {
        $db->beginTransaction();
        $old = erPick($db, $brand, $in, true, false);
        [$v, $secret, $warnings] = erRelayValues($in, $old);
        $wantDefault = erBool($in, 'is_default');
        if ($secret !== false) {
            $v['auth_secret_enc'] = $secret === null ? null : DwEmailRelay::encrypt($secret, DwEmailRelay::aad($brand, (string)$old['id'], 'auth_secret'));
        }
        if ($wantDefault !== null) {
            $v['is_default'] = $wantDefault ? 'YES' : 'NO';
        }
        if ($v === []) {
            erFail('send at least one field to change');
        }
        $transport = array_intersect(array_keys($v), ['host', 'port', 'encryption', 'auth_type', 'auth_username', 'auth_secret_enc', 'provider_type']) !== [];
        if ($transport && $old['status'] === 'error' && !isset($v['status'])) {
            $v['status'] = 'active';
        }
        if ($transport) {
            $v['last_error'] = null;
        }
        if ($wantDefault === true) {
            erUnsetDefaults($db, $brand, (string)$old['id'], $actor);
        }
        Dw::history($db, 'email_relay', (string)$old['id'], 'UPDATE');
        $sets = implode(', ', array_map(fn($c) => "$c = ?", array_keys($v)));
        $db->prepare("UPDATE email_relay SET $sets, last_updated = NOW(), last_updated_by = ? WHERE id = ? AND brand = ?")
            ->execute([...array_values($v), $actor, $old['id'], $brand]);
        $db->commit();
        $r = erLoad($db, $brand, (string)$old['id'], false);
        erOut(200, ['ok' => true, 'id' => (string)$old['id'], 'relay' => erPublic($r), 'warnings' => $warnings, 'secret_changed' => $secret !== false]);
    }

    if ($action === 'delete') {
        $db->beginTransaction();
        $old = erPick($db, $brand, $in, true, false);
        Dw::history($db, 'email_relay', (string)$old['id'], 'DELETE');
        $db->prepare('DELETE FROM email_relay WHERE id = ? AND brand = ?')->execute([$old['id'], $brand]);
        $db->commit();
        erOut(200, ['ok' => true, 'id' => (string)$old['id'], 'deleted' => true, 'was_default' => $old['is_default'] === 'YES', 'note' => 'send log rows keep this relay_id']);
    }

    if ($action === 'list_logs') {
        $where = ['brand = ?'];
        $args = [$brand];
        $ot = strtoupper((string)erStr($in, 'owner_type'));
        $oid = (string)erStr($in, 'owner_id');
        if ($ot !== '' || $oid !== '') {
            if (!in_array($ot, ['PRSN', 'CMPNY'], true) || $oid === '' || strlen($oid) > 50) {
                erFail('owner_type (PRSN or CMPNY) and owner_id go together');
            }
            $where[] = 'owner_type = ? AND owner_id = ?';
            array_push($args, $ot, $oid);
        }
        foreach (['relay_id' => null, 'id' => null, 'status' => ['sent', 'failed'], 'purpose' => ['send', 'test']] as $k => $allowed) {
            $val = (string)erStr($in, $k);
            if ($val === '') {
                continue;
            }
            if (($allowed !== null && !in_array($val, $allowed, true)) || strlen($val) > 50) {
                erFail($k . ($allowed !== null ? ' must be ' . implode(' or ', $allowed) : ' is too long'));
            }
            $where[] = "$k = ?";
            $args[] = $val;
        }
        $since = (string)erStr($in, 'since');
        if ($since !== '') {
            $d = DateTime::createFromFormat('!Y-m-d', $since);
            if (!$d || $d->format('Y-m-d') !== $since) {
                erFail('since must be YYYY-MM-DD');
            }
            $where[] = 'sent_at >= ?';
            $args[] = $since . ' 00:00:00';
        }
        $limit = isset($in['limit']) && is_numeric($in['limit']) ? (int)$in['limit'] : 50;
        $offset = isset($in['offset']) && is_numeric($in['offset']) ? (int)$in['offset'] : 0;
        if ($limit < 1 || $limit > 100 || $offset < 0 || $offset > 100000) {
            erFail('limit must be 1 to 100 and offset 0 to 100000');
        }
        $withBody = erBool($in, 'include_body') === true;
        $w = implode(' AND ', $where);
        $c = $db->prepare("SELECT COUNT(*) FROM crm_email_log WHERE $w");
        $c->execute($args);
        $total = (int)$c->fetchColumn();
        $q = $db->prepare('SELECT ' . ER_LOG_COLS . ($withBody ? ', body, html_body' : '') . " FROM crm_email_log WHERE $w ORDER BY sent_at DESC, id LIMIT $limit OFFSET $offset");
        $q->execute($args);
        $items = array_map(fn($r) => erLogItem($r, $withBody), $q->fetchAll(PDO::FETCH_ASSOC));
        erOut(200, ['ok' => true, 'total' => $total, 'limit' => $limit, 'offset' => $offset, 'next_offset' => $offset + count($items) < $total ? $offset + count($items) : null, 'items' => $items, 'db_utc_offset' => erDbOffset($db)]);
    }

    // ---- test and send ---------------------------------------------------------------------------------------------
    $isTest = $action === 'test';
    $ot = null;
    $oid = null;
    $cc = [];
    $bcc = [];
    $noteWanted = false;
    $html = null;
    if ($isTest) {
        $relay = erPick($db, $brand, $in, false, false);
        $to = erEmail(erStr($in, 'to_email'), 'to_email') ?? (string)$relay['from_email'];
        $sendEmail = erBool($in, 'send_email') !== false;
        $subject = DwBrand::name() . ' email relay test';
        $body = "This is a test from " . DwBrand::name() . " through your email relay \"" . $relay['label'] . "\".\r\nIf you can read it, the relay works.\r\n";
    } else {
        $hasPick = false;
        foreach (['relay_id', 'relay_name', 'relay_label'] as $k) {
            if (trim((string)(is_scalar($in[$k] ?? null) ? $in[$k] : '')) !== '') {
                $hasPick = true;
            }
        }
        if ($hasPick) {
            $relay = erPick($db, $brand, $in, false, true);
        } else {
            $q = $db->prepare('SELECT ' . ER_OUT_COLS . " FROM email_relay WHERE brand = ? AND is_default = 'YES' LIMIT 1");
            $q->execute([$brand]);
            $relay = $q->fetch(PDO::FETCH_ASSOC);
            if (!$relay) {
                erFail('this brand has no default relay: send relay_id or relay_name, or create a relay with is_default true', 409);
            }
        }
        $to = erEmail(erStr($in, 'to_email'), 'to_email');
        if ($to === null) {
            erFail('to_email is required');
        }
        $cc = array_values(array_filter(erEmails($in, 'cc'), fn($e) => strcasecmp($e, $to) !== 0));
        $bcc = array_values(array_filter(erEmails($in, 'bcc'), fn($e) => strcasecmp($e, $to) !== 0 && !in_array(strtolower($e), array_map('strtolower', $cc), true)));
        if (1 + count($cc) + count($bcc) > ER_MAX_RCPTS) {
            erFail('at most ' . ER_MAX_RCPTS . ' recipients in to_email, cc and bcc together');
        }
        $subject = erStr($in, 'subject');
        if ($subject === null || $subject === '') {
            erFail('subject is required');
        }
        $subject = erText((string)preg_replace('/[\r\n\t]+/', ' ', $subject), 'subject', 900);
        $body = array_key_exists('body', $in) && $in['body'] !== null ? (is_string($in['body']) ? $in['body'] : erFail('body must be a string')) : null;
        $html = array_key_exists('html_body', $in) && $in['html_body'] !== null && $in['html_body'] !== '' ? (is_string($in['html_body']) ? $in['html_body'] : erFail('html_body must be a string')) : null;
        if (($body === null || trim($body) === '') && $html === null) {
            erFail('body (plain text) or html_body is required');
        }
        if ($body !== null && (strlen($body) > ER_MAX_BODY || !mb_check_encoding($body, 'UTF-8'))) {
            erFail('body must be UTF-8 text up to ' . ER_MAX_BODY . ' bytes');
        }
        if ($html !== null && (strlen($html) > ER_MAX_HTML || !mb_check_encoding($html, 'UTF-8'))) {
            erFail('html_body must be UTF-8 up to ' . ER_MAX_HTML . ' bytes');
        }
        if ($body === null || trim($body) === '') {
            $body = trim(html_entity_decode(strip_tags((string)preg_replace('#<(br|/p|/div|/li|/h[1-6])[^>]*>#i', "\n", (string)$html)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        $otIn = strtoupper((string)erStr($in, 'owner_type'));
        $oidIn = (string)erStr($in, 'owner_id');
        if ($otIn !== '' || $oidIn !== '') {
            if (!in_array($otIn, ['PRSN', 'CMPNY'], true) || $oidIn === '' || strlen($oidIn) > 50) {
                erFail('owner_type (PRSN or CMPNY) and owner_id go together');
            }
            $t = $otIn === 'PRSN' ? 'person' : 'company';
            $q = $db->prepare("SELECT 1 FROM $t WHERE id = ? AND brand = ?");
            $q->execute([$oidIn, $brand]);
            if (!$q->fetchColumn()) {
                erFail($t . ' not found on this brand', 404);
            }
            [$ot, $oid] = [$otIn, $oidIn];
        }
        $noteWanted = erBool($in, 'create_note') === true;
        if ($noteWanted && !Dw::allows($s, 'NOTE', ['CREATE'])) {
            erFail('create_note needs module NOTE right CREATE', 403);
        }
        $sendEmail = true;
    }
    if ($relay['status'] === 'disabled' && !$isTest) {
        erFail('this relay is disabled', 409, ['relay_id' => (string)$relay['id']]);
    }
    $logBase = ['relay_id' => (string)$relay['id'], 'purpose' => $isTest ? 'test' : 'send', 'owner_type' => $ot, 'owner_id' => $oid,
        'from_email' => (string)$relay['from_email'], 'to_email' => $to, 'cc' => $cc, 'bcc' => $bcc, 'subject' => $subject,
        'body' => $body, 'html_body' => $html, 'created_by' => $actor, 'brand' => $brand];

    $provider = (string)$relay['provider_type'];
    $isRest = DwEmailRelay::isRestProvider($provider);
    if ($provider !== 'smtp' && !$isRest) {
        $err = 'provider_type ' . $provider . ' is not built yet (smtp, postmark, mailtrap, mailersend, smtp2go work now)';
        $logId = $sendEmail ? erLog($db, $logBase + ['status' => 'failed', 'error_message' => $err]) : null;
        erFail($err, 501, ['log_id' => $logId, 'relay_id' => (string)$relay['id']]);
    }
    if ($isRest && $isTest && !$sendEmail) {
        erFail('REST providers (' . $provider . ') require send_email: true to test', 400, ['relay_id' => (string)$relay['id']]);
    }

        $secret = null;
        $providerMid = null;
        $reply = null;
        $errKind = null;
        $error = null;
        $errHttp = null;
        try {
            if (($relay['auth_secret_enc'] ?? null) !== null) {
                $secret = DwEmailRelay::decrypt((string)$relay['auth_secret_enc'], DwEmailRelay::aad($brand, (string)$relay['id'], 'auth_secret'));
            }
            if ($provider === 'smtp') {
                $env = null;
                $mid = null;
                if ($sendEmail) {
                    [$mid, $data] = DwEmailRelay::buildMessage(['from_name' => $relay['from_name'], 'from_email' => $relay['from_email'], 'reply_to' => $relay['reply_to'],
                        'to' => $to, 'cc' => $cc, 'subject' => $subject, 'text' => $body, 'html' => $html]);
                    $env = ['from' => (string)$relay['from_email'], 'rcpts' => array_merge([$to], $cc, $bcc), 'data' => $data];
                    $providerMid = '<' . $mid . '>';
                }
                $reply = DwEmailRelay::smtp($relay, $secret, $env);
            } else {
                $res = DwEmailRelay::restSend($relay, $secret, [
                    'from_name' => $relay['from_name'],
                    'from_email' => $relay['from_email'],
                    'reply_to' => $relay['reply_to'],
                    'to' => $to,
                    'cc' => $cc,
                    'bcc' => $bcc,
                    'subject' => $subject,
                    'text' => $body,
                    'html' => $html,
                ]);
                $providerMid = $res['message_id'];
                $reply = $res['reply'];
            }
        } catch (DwEmailRelayError $e) {
            $error = $e->getMessage();
            $errKind = $e->kind;
            $errHttp = $e->http;
        }
        $secret = null;
        $noteId = null;
        $logId = null;
        if ($sendEmail) {
            $db->beginTransaction();
            if ($error === null && $noteWanted) {
                $noteId = Dw::randId();
                $about = $ot === null ? '' : "\nAbout: " . ($ot === 'PRSN' ? 'person ' : 'company ') . $oid;
                $text = 'Email sent to ' . $to . ($cc ? ' (cc ' . implode(', ', $cc) . ')' : '') . ' via relay "' . $relay['label'] . '"' . "\nSubject: " . $subject . $about
                    . "\n\n" . mb_substr(trim((string)$body), 0, 1000);
                $db->prepare('INSERT INTO notes (id, person_id, note, gps, brand, created, created_by) VALUES (?, ?, ?, NULL, ?, NOW(), ?)')->execute([$noteId, $actor, $text, $brand, $actor]);
                Dw::history($db, 'notes', $noteId, 'INSERT');
            }
            $logId = erLog($db, $logBase + ['status' => $error === null ? 'sent' : 'failed', 'provider_message_id' => $providerMid, 'error_message' => $error, 'note_id' => $noteId]);
            $db->commit();
        }
        erMark($db, $relay, $actor, $error, $isTest, $errKind);
    $after = erLoad($db, $brand, (string)$relay['id'], false);
    $out = ['relay_id' => (string)$relay['id'], 'relay_label' => (string)$after['label'], 'relay_status' => $after['status'], 'log_id' => $logId];
    if ($error !== null) {
        $code = in_array($errHttp ?? 502, [400, 501, 503], true) ? (int)$errHttp : 502;
        erOut($code, ['ok' => false, 'status' => 'failed', 'error' => $error] + $out);
    }
    erOut(200, ['ok' => true, 'status' => $sendEmail ? 'sent' : 'verified', 'to_email' => $sendEmail ? $to : null, 'message_id' => $providerMid, 'server_reply' => $reply, 'note_id' => $noteId] + $out);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $kind = $e instanceof DwEmailRelayError ? $e->http : 500;
    if ($e instanceof DwEmailRelayError) {
        erOut($kind, ['ok' => false, 'error' => $e->getMessage()]);
    }
    error_log('email_relay: ' . get_class($e) . ' ' . substr($e->getMessage(), 0, 200));
    erOut(500, ['ok' => false, 'error' => 'could not complete ' . $action]);
}
