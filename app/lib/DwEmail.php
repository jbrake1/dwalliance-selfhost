<?php
declare(strict_types=1);
// Shared helpers for /email (refs #110): the DW Alliance mail system's REST API. Same conventions as /notes and /tasks
// (POST JSON, action, session required, everything scoped to the session brand, history twins with changed_by), but
// the rows live in their own database, dw_mail on app-host, which the mail host (app-host Postfix + ingest) also reads.
//
// Configuration lives outside the web root, per install (staging and production have different data folders):
//   /var/lib/app/data/mailsys/config.json   non-secret settings (see docs/email/README.md)
//   /var/lib/app/data/mailsys/db_password   the dw_mail_app password (root:www-data 0640)
//   /var/lib/app/data/mailsys/verify_secret HMAC secret for the per-brand DNS verification token
// Without config.json the API answers 503 email_not_configured (that is the state of production until rollout).
require_once __DIR__ . '/Dw.php';

final class DwEmail
{
    public const MODULE = 'EMAIL';
    public const RIGHTS = ['CREATE', 'READ', 'DELETE'];   // the operator: "CRD emails (no update)"
    public const DIR = '/var/lib/app/data/mailsys';
    public const DOMAIN_RE = '/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/';
    public const LOCAL_RE = '/^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?$/';
    public const DOMAIN_COLS = 'id, domain_name, status, mx_hostname, dns_verified_at, dns_check_json, dkim_selector, dkim_public_key, created, created_by, disabled_at, disabled_by';
    public const ALIAS_COLS = 'id, email_domain_id, person_id, local_part, address, purpose, provider_name, provider_domain, account_label, notes, status, created, created_by, disabled_at, disabled_by, disable_reason';

    private static ?array $conf = null;
    private static string $actor = '';
    private static array $histCols = [];
    private static array $expected = [];

    public static function setActor(string $who): void
    {
        self::$actor = $who;
    }

    public static function setExpected(array $e): void
    {
        self::$expected = $e;
    }

    /** config.json as an array, or null when the mail system is not configured on this install. */
    public static function conf(): ?array
    {
        if (self::$conf !== null) {
            return self::$conf ?: null;
        }
        $f = self::DIR . '/config.json';
        $c = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
        self::$conf = is_array($c) ? $c : [];
        return self::$conf ?: null;
    }

    public static function mailPdo(): PDO
    {
        $c = self::conf();
        if ($c === null) {
            throw new RuntimeException('mail system not configured');
        }
        $pw = trim((string)@file_get_contents(self::DIR . '/db_password'));
        if ($pw === '') {
            throw new RuntimeException('mail db password missing');
        }
        return new PDO(
            'mysql:host=' . ($c['db_host'] ?? '127.0.0.1') . ';dbname=' . ($c['db_name'] ?? 'dw_mail') . ';charset=utf8mb4',
            (string)($c['db_user'] ?? 'dw_mail_app'),
            $pw,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]
        );
    }

    public static function shown(array $sent): array
    {
        if (array_key_exists('session', $sent)) {
            $sent['session'] = '(sent, not shown)';
        }
        return $sent;
    }

    public static function fail(array $sent, string $error, int $code = 400, string $errorCode = 'bad_input', array $extra = []): void
    {
        Dw::jsonOut($code, ['ok' => false, 'error' => $error, 'error_code' => $errorCode] + $extra + ['you_sent' => self::shown($sent), 'expected' => self::$expected]);
        exit;
    }

    /**
     * Hidden mailbox redaction (Delivered-To fix, 2026-12-15). A domain's hidden mailbox_address must never be
     * returned. Postfix used to add "Delivered-To: <mailbox>" (pipe flag D, now removed on app-host), and messages
     * stored before that still carry it. Every /email success response passes through here: every mailbox_address in
     * dw_mail (all brands; they are random 50-hex local parts, so false matches don't happen) is replaced,
     * case-insensitively, wherever it appears in any string value or key. That covers headers (Delivered-To,
     * X-Original-To, Return-Path, a Received "for <...>" clause), summaries, bodies and lists. If the lookup fails,
     * anything shaped like a 50-hex mailbox local part is redacted instead, so the address is never returned by accident.
     */
    public const HIDDEN = '[hidden mailbox]';

    public static function hiddenMailboxes(): ?array
    {
        static $cache = false;
        if ($cache !== false) {
            return $cache;
        }
        try {
            $rows = self::mailPdo()->query('SELECT mailbox_address FROM email_domains')->fetchAll(PDO::FETCH_COLUMN);
            $out = [];
            foreach ($rows as $a) {
                $a = strtolower(trim((string)$a));
                if ($a === '') {
                    continue;
                }
                $out[$a] = true;
                $local = strstr($a, '@', true);
                if ($local !== false && strlen($local) >= 16) {
                    $out[$local] = true;   // the bare local part, in case a header shows it without the domain
                }
            }
            $cache = array_keys($out);
            usort($cache, fn($x, $y) => strlen($y) <=> strlen($x));
        } catch (Throwable $e) {
            $cache = null;
        }
        return $cache;
    }

    public static function redactHidden($v, ?array $boxes)
    {
        if (is_string($v)) {
            if ($boxes === null) {
                return preg_replace('/\b[0-9a-f]{50}@[a-z0-9.-]+\b/i', self::HIDDEN, $v);   // only with @domain, so 50-hex ids stay
            }
            foreach ($boxes as $b) {
                if ($b !== '' && stripos($v, $b) !== false) {
                    $v = str_ireplace($b, self::HIDDEN, $v);
                }
            }
            return $v;
        }
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $x) {
                $out[is_string($k) ? self::redactHidden($k, $boxes) : $k] = self::redactHidden($x, $boxes);
            }
            return $out;
        }
        return $v;
    }

    public static function ok(array $payload): void
    {
        Dw::jsonOut(200, self::redactHidden(['ok' => true] + $payload, self::hiddenMailboxes()));
        exit;
    }

    public static function domainName($v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $d = rtrim(strtolower(trim($v)), '.');
        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7e]/', $d)) {
            $d = (string)idn_to_ascii($d, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        }
        return preg_match(self::DOMAIN_RE, $d) ? $d : null;
    }

    public static function localPart($v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $l = strtolower(trim($v));
        if (!preg_match(self::LOCAL_RE, $l) || strpos($l, '..') !== false) {
            return null;
        }
        return $l;
    }

    /** {slug}-{rand12} per the spec's alias scheme (provider name or domain, a-z0-9, max 16). */
    public static function generatedLocal(string $provider): string
    {
        $slug = substr(preg_replace('/[^a-z0-9]/', '', strtolower($provider)) ?: 'acct', 0, 16);
        return $slug . '-' . bin2hex(random_bytes(6));
    }

    public static function verifyToken(string $brand, string $domain): string
    {
        $secret = trim((string)@file_get_contents(self::DIR . '/verify_secret'));
        if ($secret === '') {
            throw new RuntimeException('verify secret missing');
        }
        return substr(hash_hmac('sha256', $brand . '|' . $domain, $secret), 0, 32);
    }

    /** Records the customer must publish for this domain (MX + verification TXT; DKIM/SPF/DMARC are advisory). */
    public static function requiredRecords(string $brand, string $domain): array
    {
        $c = self::conf() ?? [];
        $mx = (string)(($c['mx_hosts'] ?? ['mx.' . DwBrand::domain()])[0]);
        return [
            ['type' => 'MX', 'name' => $domain, 'value' => $mx, 'priority' => 10, 'required' => true],
            ['type' => 'TXT', 'name' => '_dw-email.' . $domain, 'value' => 'dw-email-verify=' . self::verifyToken($brand, $domain), 'required' => 'unless the domain is already claimed by this brand through /domain'],
            ['type' => 'TXT', 'name' => $domain, 'value' => 'v=spf1 mx a:' . $mx . ' -all', 'required' => false, 'note' => 'merge with any existing SPF record'],
            ['type' => 'TXT', 'name' => '_dmarc.' . $domain, 'value' => 'v=DMARC1; p=quarantine; adkim=s; aspf=s', 'required' => false],
        ];
    }

    /** Is this a staging test domain whose DNS check may be skipped? Only on staging, only for listed suffixes. */
    public static function bypassAllowed(string $domain): bool
    {
        $c = self::conf() ?? [];
        $dbName = class_exists('DwConfig') ? DwConfig::get('DB_NAME', 'dwalliance') : (string)(getenv('DW_DB_NAME') ?: 'dwalliance');
        if (($c['env'] ?? '') !== 'staging' || $dbName !== 'dw_staging') {
            return false;
        }
        foreach ((array)($c['dns_bypass_suffixes'] ?? []) as $sfx) {
            $sfx = strtolower((string)$sfx);
            if ($sfx !== '' && $sfx[0] === '.' && substr($domain, -strlen($sfx)) === $sfx) {
                return true;
            }
        }
        return false;
    }

    /**
     * DNS check. pointed = an MX host of the domain is one of mx_hosts, or resolves to one of mx_ips.
     * owned = TXT _dw-email.{domain} carries this brand's token, or the domain (or its parent) is claimed by this
     * brand in the app's domain table.
     */
    public static function dnsCheck(PDO $app, string $brand, string $domain): array
    {
        $c = self::conf() ?? [];
        $hosts = array_map('strtolower', (array)($c['mx_hosts'] ?? ['mx.' . DwBrand::domain()]));
        $ips = (array)($c['mx_ips'] ?? []);
        $mx = [];
        foreach ((@dns_get_record($domain, DNS_MX) ?: []) as $r) {
            $t = rtrim(strtolower((string)($r['target'] ?? '')), '.');
            $mx[] = ['host' => $t, 'priority' => (int)($r['pri'] ?? 0), 'ips' => $t !== '' ? (gethostbynamel($t) ?: []) : []];
        }
        $pointed = false;
        foreach ($mx as $m) {
            if (in_array($m['host'], $hosts, true) || array_intersect($m['ips'], $ips)) {
                $pointed = true;
            }
        }
        $token = self::verifyToken($brand, $domain);
        $txt = [];
        foreach ((@dns_get_record('_dw-email.' . $domain, DNS_TXT) ?: []) as $r) {
            $txt[] = (string)($r['txt'] ?? '');
        }
        $tokenOk = in_array('dw-email-verify=' . $token, $txt, true);
        $claimed = false;
        $parts = explode('.', $domain);
        $names = [];
        for ($i = 0; $i < count($parts) - 1; $i++) {
            $names[] = implode('.', array_slice($parts, $i));
        }
        try {
            $in = implode(',', array_fill(0, count($names), '?'));
            $q = $app->prepare('SELECT 1 FROM domain WHERE code = ? AND domain_name IN (' . $in . ') LIMIT 1');
            $q->execute(array_merge([$brand], $names));
            $claimed = (bool)$q->fetchColumn();
        } catch (Throwable $e) {
            $claimed = false;
        }
        return ['mx' => $mx, 'pointed_at_us' => $pointed, 'expected_mx' => $hosts, 'expected_ips' => $ips,
            'txt_token_found' => $tokenOk, 'claimed_by_brand' => $claimed, 'owned' => $tokenOk || $claimed,
            'ok' => $pointed && ($tokenOk || $claimed), 'checked_at' => gmdate('c')];
    }

    public static function companyId(PDO $app, string $brand): ?string
    {
        try {
            $q = $app->prepare('SELECT dw_company_id FROM brand WHERE code = ? LIMIT 1');
            $q->execute([$brand]);
            $v = $q->fetchColumn();
            return is_string($v) && $v !== '' ? $v : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    public static function personOnBrand(PDO $app, string $brand, string $personId): bool
    {
        $q = $app->prepare('SELECT 1 FROM person WHERE id = ? AND brand = ? LIMIT 1');
        $q->execute([$personId, $brand]);
        return (bool)$q->fetchColumn();
    }

    public static function domainRow(PDO $m, string $brand, string $domain): ?array
    {
        $q = $m->prepare('SELECT ' . self::DOMAIN_COLS . ', brand FROM email_domains WHERE domain_name = ?');
        $q->execute([$domain]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        if ($r['brand'] !== $brand) {
            return ['foreign' => true];
        }
        unset($r['brand']);
        return self::cleanDomain($r);
    }

    public static function cleanDomain(array $r): array
    {
        $r['dns_check'] = isset($r['dns_check_json']) && $r['dns_check_json'] !== null ? json_decode((string)$r['dns_check_json'], true) : null;
        unset($r['dns_check_json']);
        $r['has_hidden_mailbox'] = true;   // the ONE real mailbox exists; its address is never returned
        return $r;
    }

    public static function aliasRow(PDO $m, string $brand, string $address): ?array
    {
        $q = $m->prepare('SELECT ' . self::ALIAS_COLS . ', brand FROM email_aliases WHERE address = ?');
        $q->execute([$address]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            return null;
        }
        if ($r['brand'] !== $brand) {
            return ['foreign' => true];
        }
        unset($r['brand']);
        return $r;
    }

    /** History twin row (columns shared with the base table) + action, archived_at, changed_by. Inside the tx. */
    public static function archive(PDO $db, string $table, string $id, string $action): void
    {
        if (!preg_match('/^email_[a-z_]{1,40}$/', $table) || !in_array($action, ['INSERT', 'UPDATE', 'DELETE'], true)) {
            throw new InvalidArgumentException('DwEmail::archive: bad table or action');
        }
        if (!$db->inTransaction()) {
            throw new LogicException('DwEmail::archive must run inside the transaction');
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
                    throw new RuntimeException('DwEmail::archive: ' . $table . '_history is missing ' . $need);
                }
            }
            self::$histCols[$table] = array_values(array_filter($base, fn($c) => isset($hist[$c]) && !in_array($c, ['history_id', 'action', 'archived_at', 'changed_by'], true)));
        }
        $list = '`' . implode('`, `', self::$histCols[$table]) . '`';
        $db->prepare('INSERT INTO `' . $table . '_history` (history_id, ' . $list . ', action, archived_at, changed_by) SELECT ?, ' . $list . ', ?, NOW(), ? FROM `' . $table . '` WHERE id = ?')
            ->execute([Dw::randId(), $action, self::$actor !== '' ? self::$actor : 'system', $id]);
    }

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
            if ($e instanceof PDOException && ($e->errorInfo[1] ?? 0) === 1062) {
                self::fail($sent, 'that address or domain already exists', 409, 'already_exists');
            }
            error_log('DwEmail ' . $action . ': ' . $e->getMessage());
            self::fail($sent, 'could not complete ' . $action, 500, 'server_error');
        }
        return null;
    }

    /** /permissions grant_email: EMAIL CREATE/READ/DELETE on one brand (same statements as DwTasks::grantRights). */
    public static function grantRights(PDO $db, string $personId, string $brand, string $by): int
    {
        $db->beginTransaction();
        try {
            $has = $db->prepare('SELECT 1 FROM data_access WHERE person_id = ? AND brand = ? AND module_name = ? AND right_name = ?');
            $ins = $db->prepare('INSERT INTO data_access (id, person_id, module_name, right_name, brand, created, created_by_person_id) VALUES (?, ?, ?, ?, ?, NOW(), ?)');
            $hist = $db->prepare('INSERT INTO data_access_history (history_id, id, person_id, module_name, right_name, brand, created, created_by_person_id, action, archived_at) SELECT ?, id, person_id, module_name, right_name, brand, created, created_by_person_id, ?, NOW() FROM data_access WHERE id = ?');
            $n = 0;
            foreach (self::RIGHTS as $r) {
                $has->execute([$personId, $brand, self::MODULE, $r]);
                if ($has->fetchColumn()) {
                    continue;
                }
                $id = Dw::randId();
                $ins->execute([$id, $personId, self::MODULE, $r, $brand, $by]);
                $hist->execute([Dw::randId(), 'INSERT', $id]);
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

    public static function revokeRights(PDO $db, string $personId, string $brand): int
    {
        $db->beginTransaction();
        try {
            $q = $db->prepare("SELECT id FROM data_access WHERE person_id = ? AND brand = ? AND module_name = 'EMAIL'");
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
}
