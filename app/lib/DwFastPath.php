<?php
declare(strict_types=1);
// Developer fast path: a paid signup with a card (refs paid-fast-path, 2026-12-15).
//
//   GET  https://app.example.com/fast_path/            small form (plan, billing, name, company, state)
//   POST https://app.example.com/fast_path/            {plan: pro|done_for_you, interval: MONTH|YEAR, first_name, last_name,
//                                                          company_name, state} -> PayPal subscription (APPROVAL_PENDING) and
//                                                          its approve_url (JSON), or a 303 to PayPal (form post).
//   GET  https://app.example.com/fast_path/return/?s=  where PayPal sends the buyer back. Only the browser that started
//                                                          the checkout (cookie __Host-dw_fp) sees anything here.
//
// The account (person, email, company, relation, brand and the same data_access rows /account_setup writes) is created
// ONLY after PayPal confirms payment: a signature-verified webhook (store/paypal_webhook -> DwStore -> handleEvent) or a
// server-side PayPal API read (GET /v1/billing/subscriptions/{id}) that shows ACTIVE, our plan, our custom_id and a paid
// amount >= the quoted total. The return URL's query string is never trusted on its own. Provisioning is idempotent
// (the signup row is locked and moves PENDING -> PROVISIONED once).
// The email on the account is the PayPal subscriber email (PayPal verified it), so paid signups skip the 6-character
// email code. Free signups (/account_setup/) are unchanged. The brand code is emailed to that address, as /account_setup does.
//
// Plan lapse (SUSPENDED, PAYMENT.FAILED, CANCELLED, EXPIRED, REFUNDED, REVERSED): write_blocked = 1 and every OAuth grant
// on the brand loses api.write (DwOAuth::stripWrite). Read-only access (api.read) stays. writeAllowed() is also checked on
// every API request, so a missed webhook cannot keep write access alive.
//
// Config: /var/lib/app/data/fast_path.json (root:www-data 640). Off unless {"enabled": true}.
// Never logged or returned: brand codes, session ids, tokens, the checkout cookie secret.
require_once '/var/www/html/lib/Dw.php';
require_once '/var/www/html/lib/DwDomain.php';
require_once '/var/www/html/lib/DwStore.php';
require_once '/var/www/html/lib/DwPayPal.php';
require_once '/var/www/html/lib/DwPayPalBilling.php';

final class DwFastPath
{
    const CONFIG = '/var/lib/app/data/fast_path.json';
    const COOKIE = '__Host-dw_fp';
    const PLANS = ['pro' => 'Pro', 'done_for_you' => 'Done-for-You'];
    // Same rights /account_setup/ gives a new account (NEW_ACCOUNT_RIGHTS there), plus LOGIN/SUPER_ADMIN (refs #97).
    // infra/fast-path/tests/fast_path_test.php fails if the two lists drift apart.
    const ACCOUNT_RIGHTS = [
        'LOGIN' => ['READ'],
        'FILE' => ['CREATE', 'READ', 'UPDATE', 'DELETE'],
        'CRM' => ['CREATE', 'READ', 'UPDATE', 'DELETE'],
        'NOTE' => ['CREATE', 'READ', 'UPDATE', 'DELETE'],
        'TASK' => ['CREATE', 'READ', 'UPDATE', 'DELETE'],
        'TEAM' => ['CREATE', 'READ', 'UPDATE', 'DELETE'],
        'EMPLOYEE' => ['CREATE', 'READ', 'UPDATE', 'DELETE'],
        'DNS' => ['CREATE', 'READ', 'UPDATE', 'DELETE'],
        'DOMAIN' => ['CREATE', 'READ', 'UPDATE', 'DELETE'],
        'EMAIL' => ['CREATE', 'READ', 'DELETE'],
    ];
    private const DEFAULTS = [
        'enabled' => false,
        'app_origin' => '',   // where PayPal sends the buyer back
        'mcp_url' => '',                                 // shown on the return page once the MCP is live
        'cookie_days' => 7,                              // how long the paying browser may connect an AI without a site sign-in
        'starts_per_ip_hour' => 10,
        'network_check' => true,                         // same Tor/VPN/country rule as /account_setup/ (DwSignup::ipRisk)
        'mail' => 'smtp',                                // smtp | sink (staging: write to sink_dir, send nothing)
        'sink_dir' => '/var/lib/app/data/fastpath-outbox',
        'alert_to' => '',                                // optional internal alert (no brand code in it)
    ];
    private static ?array $conf = null;
    private static array $after = [];

    public static function cfg(string $k)
    {
        if (self::$conf === null) {
            $j = json_decode((string)@file_get_contents(self::CONFIG), true);
            self::$conf = is_array($j) ? $j : [];
        }
        if ($k === 'app_origin') { $v = (string)(self::$conf[$k] ?? ''); return $v !== '' ? $v : 'https://' . DwBrand::appHost(); }
        return array_key_exists($k, self::$conf) ? self::$conf[$k] : (self::DEFAULTS[$k] ?? null);
    }

    /** Test hook: replace the config for this process. */
    public static function setConfigForTest(array $c): void
    {
        self::$conf = $c;
    }

    // ------------------------------------------------------------------ pure helpers (unit tested)
    public static function cents(string $dec): int
    {
        return (int)round(((float)$dec) * 100);
    }

    public static function money(int $c): string
    {
        return sprintf('%d.%02d', intdiv($c, 100), $c % 100);
    }

    /** Hawaii GET on top, same rounding as DwStore::totals (half up to the cent). */
    public static function quote(int $subCents, ?string $state, string $rate, array $hiStates): array
    {
        $norm = fn($s) => (string)preg_replace('/[^A-Z]/', '', strtoupper((string)$s));
        $hi = $norm($state) !== '' && in_array($norm($state), array_map($norm, $hiStates), true);
        $rateMicro = (int)round((float)$rate * 10000);
        $tax = $hi ? intdiv($subCents * $rateMicro + 500000, 1000000) : 0;
        return ['subtotal' => self::money($subCents), 'tax' => self::money($tax), 'total' => self::money($subCents + $tax),
            'tax_label' => $hi ? 'Hawaii GET ' . $rate . '%' : null, '_c' => [$subCents, $tax]];
    }

    public static function customId(string $signupId): string
    {
        return 'fp=' . $signupId;
    }

    public static function signupIdFromCustom(?string $custom): ?string
    {
        return preg_match('/^fp=([0-9a-f]{50})$/', (string)$custom, $m) ? $m[1] : null;
    }

    /**
     * true when PayPal's own record shows this signup is paid; otherwise a short reason.
     * $s is DwPayPal::getSubscription() output (server-side API read).
     */
    public static function checkPaid(array $row, array $s): bool|string
    {
        if (($s['status'] ?? '') !== 'ACTIVE') {
            return 'status ' . strtolower((string)($s['status'] ?? 'unknown'));
        }
        if (!hash_equals((string)$row['plan_id'], (string)($s['plan_id'] ?? ''))) {
            return 'plan mismatch';
        }
        if (!hash_equals(self::customId((string)$row['id']), (string)($s['custom_id'] ?? ''))) {
            return 'custom_id mismatch';
        }
        if (($s['last_payment_amount'] ?? null) === null || ($s['last_payment_currency'] ?? '') !== 'USD') {
            return 'no payment yet';
        }
        if (self::cents((string)$s['last_payment_amount']) < self::cents((string)$row['total'])) {
            return 'amount below total';
        }
        $e = strtolower(trim((string)($s['subscriber_email'] ?? '')));
        if ($e === '' || strlen($e) > 100 || !filter_var($e, FILTER_VALIDATE_EMAIL)) {
            return 'no payer email';
        }
        return true;
    }

    /** Read-only rows for a rights list: READ wherever the person can read (SUPER_ADMIN reads every module). */
    public static function readOnlyRights(array $rows): array
    {
        $mods = array_keys(self::ACCOUNT_RIGHTS);
        $super = false;
        $read = [];
        foreach ($rows as $r) {
            $m = (string)($r['module_name'] ?? '');
            $mods[] = $m;
            if (($r['right_name'] ?? '') === 'SUPER_ADMIN') {
                $super = true;
            } elseif (($r['right_name'] ?? '') === 'READ') {
                $read[$m] = true;
            }
        }
        $out = [];
        foreach (array_unique($mods) as $m) {
            if ($m !== '' && ($super || isset($read[$m]))) {
                $out[] = ['module_name' => $m, 'right_name' => 'READ'];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ plan / write gate (used by DwOAuth)
    /**
     * May an OAuth api.write token change this brand? The platform's own brand: yes. Otherwise it needs an ACTIVE
     * Pro or Done-for-You entitlement inside its paid period (+grace), PayPal not suspended or cancelled, and no
     * fast-path lapse flag.
     */
    public static function writeAllowed(PDO $db, string $brand): bool
    {
        if ($brand === '') {
            return false;
        }
        require_once '/var/www/html/lib/DwGate.php';
        if (DwGate::isSeller($db, $brand)) {
            return true;
        }
        try {
            $f = $db->prepare("SELECT write_blocked FROM fastpath_signup WHERE brand = ? AND status = 'PROVISIONED' ORDER BY provisioned_at DESC LIMIT 1");
            $f->execute([$brand]);
            $wb = $f->fetchColumn();
            if ($wb !== false && (int)$wb === 1) {
                return false;
            }
        } catch (PDOException $e) {
            if ((string)$e->getCode() !== '42S02') {   // table not there yet: no fast-path rows
                throw $e;
            }
        }
        $q = $db->prepare("SELECT 1 FROM brand_entitlement WHERE brand = ? AND entitlement IN ('pro','done_for_you') AND status = 'ACTIVE'
            AND starts_at <= NOW() AND (grace_until IS NULL OR grace_until > NOW())
            AND (provider_status IS NULL OR provider_status IN ('ACTIVE','APPROVED')) LIMIT 1");
        $q->execute([$brand]);
        return (bool)$q->fetchColumn();
    }

    /** Plan name on the brand for display (Pro / Done-for-You), or null. */
    public static function planName(PDO $db, string $brand): ?string
    {
        $q = $db->prepare("SELECT entitlement FROM brand_entitlement WHERE brand = ? AND entitlement IN ('pro','done_for_you') AND status IN ('ACTIVE','CANCELLED')
            AND (grace_until IS NULL OR grace_until > NOW()) ORDER BY entitlement = 'done_for_you' DESC LIMIT 1");
        $q->execute([$brand]);
        $e = $q->fetchColumn();
        return is_string($e) ? (self::PLANS[$e] ?? null) : null;
    }

    /** Existing-subscription path (DwStore): a lapsed Pro/DFY subscription takes api.write off that brand's grants. */
    public static function onPlanLapse(PDO $db, ?string $sid, string $why): int
    {
        if ($sid === null || $sid === '') {
            return 0;
        }
        $q = $db->prepare("SELECT DISTINCT brand FROM brand_entitlement WHERE provider_ref = ? AND entitlement IN ('pro','done_for_you')");
        $q->execute([$sid]);
        $n = 0;
        require_once '/var/www/html/lib/DwOAuth.php';
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $b) {
            $n += DwOAuth::stripWrite($db, (string)$b, $why);
        }
        return $n;
    }

    // ------------------------------------------------------------------ rows
    private static function history(PDO $db, string $id, string $action): void
    {
        $db->prepare('INSERT INTO fastpath_signup_history (history_id, id, status, entitlement, paypal_subscription_id, provider_status, person_id, brand, entitlement_id, write_blocked, note, action, archived_at)
            SELECT ?, id, status, entitlement, paypal_subscription_id, provider_status, person_id, brand, entitlement_id, write_blocked, note, ?, NOW() FROM fastpath_signup WHERE id = ?')
            ->execute([Dw::randId(), $action, $id]);
    }

    private static function setRow(PDO $db, string $id, array $set): void
    {
        $cols = [];
        $vals = [];
        foreach ($set as $k => $v) {
            if (!preg_match('/^[a-z_]+$/', $k)) {
                throw new InvalidArgumentException('bad column');
            }
            $cols[] = $k . ' = ?';
            $vals[] = $v;
        }
        $vals[] = $id;
        $db->prepare('UPDATE fastpath_signup SET ' . implode(', ', $cols) . ' WHERE id = ?')->execute($vals);
        self::history($db, $id, 'UPDATE');
    }

    public static function owns(PDO $db, ?string $sid, ?string $custom): bool
    {
        if (self::signupIdFromCustom($custom) !== null) {
            return true;
        }
        if ($sid === null) {
            return false;
        }
        try {
            $q = $db->prepare('SELECT 1 FROM fastpath_signup WHERE paypal_subscription_id = ? LIMIT 1');
            $q->execute([$sid]);
            return (bool)$q->fetchColumn();
        } catch (PDOException $e) {
            return false;
        }
    }

    private static function lockRow(PDO $db, ?string $sid, ?string $custom): ?array
    {
        $id = self::signupIdFromCustom($custom);
        if ($id !== null) {
            $q = $db->prepare('SELECT * FROM fastpath_signup WHERE id = ? FOR UPDATE');
            $q->execute([$id]);
        } else {
            $q = $db->prepare('SELECT * FROM fastpath_signup WHERE paypal_subscription_id = ? FOR UPDATE');
            $q->execute([(string)$sid]);
        }
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    // ------------------------------------------------------------------ PayPal events (inside DwStore's webhook transaction)
    /** Called by DwStore::handlePaypalEvent after the webhook signature was verified with PayPal and the event id stored. */
    public static function handleEvent(PDO $db, string $company, array $event): string
    {
        $type = DwPayPalBilling::eventType($event);
        $sid = DwPayPalBilling::subscriptionIdFromEvent($event);
        $row = self::lockRow($db, $sid, DwPayPalBilling::customIdFromEvent($event));
        if ($row === null) {
            return 'fast path: unknown signup';
        }
        if ($sid !== null && !empty($row['paypal_subscription_id']) && !hash_equals((string)$row['paypal_subscription_id'], $sid)) {
            return 'fast path: subscription mismatch';
        }
        switch (DwPayPalBilling::kind($type)) {
            case DwPayPalBilling::KIND_ATTACH:
            case DwPayPalBilling::KIND_SYNC:
                return $row['status'] === 'PENDING' ? 'fast path: waiting for payment' : 'fast path: noted';
            case DwPayPalBilling::KIND_GRANT_OR_WAIT:
            case DwPayPalBilling::KIND_SALE:
                return self::verifiedSync($db, $company, $row);
            case DwPayPalBilling::KIND_NOTE_GRACE:
                return self::lapse($db, $row, DwPayPalBilling::statusFromEvent($event) ?? 'SUSPENDED', null, 'paypal ' . strtolower($type));
            case DwPayPalBilling::KIND_CANCEL:
                return self::lapse($db, $row, DwPayPalBilling::statusFromEvent($event) ?? 'CANCELLED', 'CANCELLED', 'paypal ' . strtolower($type));
            case DwPayPalBilling::KIND_REVOKE:
                return self::lapse($db, $row, 'REFUNDED', 'REVOKED', 'paypal ' . strtolower($type));
        }
        return 'fast path: ignored';
    }

    /** Server-side PayPal read; provisions a PENDING signup or refreshes a provisioned one. $row must be locked. */
    public static function verifiedSync(PDO $db, string $company, array $row, ?callable $reader = null): string
    {
        $sid = (string)($row['paypal_subscription_id'] ?? '');
        if ($sid === '') {
            return 'fast path: no subscription yet';
        }
        try {
            $s = $reader !== null ? $reader($sid) : DwPayPal::getSubscription($company, $sid);
        } catch (DwPayPalError $e) {
            return 'fast path: PayPal read failed';
        }
        $ok = self::checkPaid($row, $s);
        if ($ok !== true) {
            return 'fast path: not paid yet (' . $ok . ')';
        }
        if ($row['status'] === 'PENDING') {
            self::provision($db, $row, $s);
            return 'fast path: account created';
        }
        if ($row['status'] !== 'PROVISIONED' || empty($row['entitlement_id'])) {
            return 'fast path: ' . strtolower((string)$row['status']);
        }
        $e = $db->prepare('SELECT status FROM brand_entitlement WHERE id = ? FOR UPDATE');
        $e->execute([$row['entitlement_id']]);
        $st = (string)($e->fetchColumn() ?: '');
        if ($st === 'REVOKED') {
            return 'fast path: entitlement revoked; staff review';
        }
        self::extendEntitlement($db, (string)$row['entitlement_id'], (string)$row['billing_interval'], $s, 'payment confirmed');
        self::setRow($db, (string)$row['id'], ['provider_status' => 'ACTIVE', 'write_blocked' => 0, 'note' => 'payment confirmed']);
        return 'fast path: plan active';
    }

    private static function graceDays(): int
    {
        $c = (array)(DwStore::storeCfg()['entitlements'] ?? []);
        return max(0, min(60, (int)($c['grace_days'] ?? 7)));
    }

    private static function extendEntitlement(PDO $db, string $entId, string $interval, array $s, string $note): void
    {
        $unit = $interval === 'YEAR' ? 'YEAR' : 'MONTH';
        $g = self::graceDays();
        $db->prepare("UPDATE brand_entitlement SET status = 'ACTIVE', provider_status = 'ACTIVE', next_billing_time = ?,
            paid_through = NOW() + INTERVAL 1 $unit, grace_until = NOW() + INTERVAL 1 $unit + INTERVAL $g DAY, note = ? WHERE id = ?")
            ->execute([DwPayPalBilling::toUtcDatetime($s['next_billing_time'] ?? null), $note, $entId]);
        Dw::history($db, 'brand_entitlement', $entId, 'UPDATE');
    }

    private static function uniqueBrand(PDO $db): array
    {
        for ($n = 0; $n < 20; $n++) {
            $id = Dw::randId();
            $code = substr($id, 0, 10);
            $q = $db->prepare('SELECT 1 FROM brand WHERE code = ? OR id = ?');
            $q->execute([$code, $id]);
            if (!$q->fetch()) {
                return [$id, $code];
            }
        }
        throw new RuntimeException('could not allocate a brand');
    }

    /** The same rows /account_setup/ step 2 writes, for the PayPal payer. $row is locked; idempotent. */
    private static function provision(PDO $db, array $row, array $s): void
    {
        $own = !$db->inTransaction();
        if ($own) {
            $db->beginTransaction();
        }
        try {
            $q = $db->prepare('SELECT status FROM fastpath_signup WHERE id = ? FOR UPDATE');
            $q->execute([$row['id']]);
            if ($q->fetchColumn() !== 'PENDING') {
                if ($own) {
                    $db->commit();
                }
                return;
            }
            $seller = DwStore::fastPathSeller($db);
            $email = strtolower(trim((string)$s['subscriber_email']));
            [$brandId, $brand] = self::uniqueBrand($db);
            $personId = Dw::randId();
            $emailId = Dw::randId();
            $companyId = Dw::randId();
            $relationId = Dw::randId();
            $db->prepare('INSERT INTO person (id, first_name, last_name, created, brand) VALUES (?, ?, ?, NOW(), ?)')
                ->execute([$personId, $row['first_name'], $row['last_name'], $brand]);
            if (is_file('/var/www/html/lib/DwTasks.php')) {
                require_once '/var/www/html/lib/DwTasks.php';
                DwTasks::personHistory($db, $personId, 'INSERT', $personId);
            } else {
                Dw::history($db, 'person', $personId, 'INSERT');
            }
            $db->prepare('INSERT INTO email (id, email, owner_id, owner_type, created, created_by, brand) VALUES (?, ?, ?, ?, NOW(), ?, ?)')
                ->execute([$emailId, $email, $personId, 'PRSN', $personId, $brand]);
            Dw::history($db, 'email', $emailId, 'INSERT');
            $db->prepare('INSERT INTO company (id, company_name, brand) VALUES (?, ?, ?)')->execute([$companyId, $row['company_name'], $brand]);
            Dw::history($db, 'company', $companyId, 'INSERT');
            $db->prepare('INSERT INTO relation (id, person_id, company, created_on, created_by, brand) VALUES (?, ?, ?, NOW(), ?, ?)')
                ->execute([$relationId, $personId, $companyId, $personId, $brand]);
            $db->prepare('INSERT INTO relation_history (history_id, id, person_id, company, created_on, created_by, brand, action) SELECT ?, id, person_id, company, created_on, created_by, brand, ? FROM relation WHERE id = ?')
                ->execute([Dw::randId(), 'INSERT', $relationId]);
            $db->prepare('INSERT INTO brand (id, code, created, dw_person_id, dw_company_id) VALUES (?, ?, NOW(), ?, ?)')->execute([$brandId, $brand, $personId, $companyId]);
            Dw::history($db, 'brand', $brandId, 'INSERT');
            $access = $db->prepare('INSERT INTO data_access (id, person_id, module_name, right_name, brand, created, created_by_person_id) VALUES (?, ?, ?, ?, ?, NOW(), ?)');
            $accessHistory = $db->prepare('INSERT INTO data_access_history (history_id, id, person_id, module_name, right_name, brand, created, created_by_person_id, action, archived_at) SELECT ?, id, person_id, module_name, right_name, brand, created, created_by_person_id, ?, NOW() FROM data_access WHERE id = ?');
            $rights = self::ACCOUNT_RIGHTS;
            $rights['LOGIN'][] = 'SUPER_ADMIN';
            foreach ($rights as $module => $list) {
                foreach ($list as $right) {
                    $aid = Dw::randId();
                    $access->execute([$aid, $personId, $module, $right, $brand, $personId]);
                    $accessHistory->execute([Dw::randId(), 'INSERT', $aid]);
                }
            }
            // The plan: brand-wide (domain_id NULL), paid for one billing period plus the store's grace days.
            $entId = Dw::randId();
            $unit = $row['billing_interval'] === 'YEAR' ? 'YEAR' : 'MONTH';
            $g = self::graceDays();
            $db->prepare("INSERT INTO brand_entitlement (id, brand, domain_id, entitlement, status, starts_at, paid_through, grace_until, source_brand, source_variant_id,
                provider_ref, provider_status, next_billing_time, note, created_by_person_id)
                VALUES (?, ?, NULL, ?, 'ACTIVE', NOW(), NOW() + INTERVAL 1 $unit, NOW() + INTERVAL 1 $unit + INTERVAL $g DAY, ?, ?, ?, 'ACTIVE', ?, 'developer fast path', ?)")
                ->execute([$entId, $brand, $row['entitlement'], (string)($seller['brand'] ?? ''), $row['variant_id'], $row['paypal_subscription_id'],
                    DwPayPalBilling::toUtcDatetime($s['next_billing_time'] ?? null), $personId]);
            Dw::history($db, 'brand_entitlement', $entId, 'INSERT');
            $db->prepare("UPDATE fastpath_signup SET status = 'PROVISIONED', payer_email = ?, person_id = ?, company_id = ?, brand = ?, entitlement_id = ?,
                provider_status = 'ACTIVE', write_blocked = 0, provisioned_at = NOW(), note = 'account created' WHERE id = ?")
                ->execute([$email, $personId, $companyId, $brand, $entId, $row['id']]);
            self::history($db, (string)$row['id'], 'UPDATE');
            if ($own) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        $plan = self::PLANS[$row['entitlement']] ?? 'paid';
        self::$after[] = function () use ($email, $brand, $plan): void {
            self::mail($email, 'the platform brand', "Your " . $plan . " account is ready.\nYour brand code is " . $brand
                . "\nSend it as brand with your email to /session to get a session id, or connect your AI agent with one click (see the page you came back to after paying).\nKeep it private.\n");
        };
        $alert = (string)self::cfg('alert_to');
        if ($alert !== '') {
            $who = $email;
            $short = substr($personId, 0, 8);
            self::$after[] = function () use ($alert, $who, $plan, $row, $short): void {
                self::mail($alert, 'DW fast path signup OK - ' . $who, "Plan: " . $plan . ' ' . strtolower((string)$row['billing_interval']) . "\nTotal: $" . $row['total']
                    . "\nCompany: " . $row['company_name'] . "\nPerson id starts: " . $short . "\n");
            };
        }
    }

    /** Lower the account after a lapse. $entStatus null = keep the entitlement (grace), else CANCELLED / REVOKED. */
    private static function lapse(PDO $db, array $row, string $providerStatus, ?string $entStatus, string $why): string
    {
        if ($row['status'] === 'PENDING') {
            if ($entStatus !== null) {
                self::setRow($db, (string)$row['id'], ['status' => 'CANCELLED', 'provider_status' => mb_substr($providerStatus, 0, 32), 'note' => mb_substr($why, 0, 200)]);
            }
            return 'fast path: never provisioned (' . $why . ')';
        }
        if (!empty($row['entitlement_id'])) {
            $set = $entStatus !== null ? ", status = IF(status = 'REVOKED', 'REVOKED', ?)" : '';
            $vals = [mb_substr($providerStatus, 0, 32), mb_substr($why, 0, 200)];
            if ($entStatus !== null) {
                $vals[] = $entStatus;
            }
            $vals[] = $row['entitlement_id'];
            $db->prepare("UPDATE brand_entitlement SET provider_status = ?, note = ?$set WHERE id = ?")->execute($vals);
            Dw::history($db, 'brand_entitlement', (string)$row['entitlement_id'], 'UPDATE');
        }
        self::setRow($db, (string)$row['id'], ['provider_status' => mb_substr($providerStatus, 0, 32), 'write_blocked' => 1, 'note' => mb_substr($why, 0, 200)]);
        $n = 0;
        if (!empty($row['brand'])) {
            require_once '/var/www/html/lib/DwOAuth.php';
            $n = DwOAuth::stripWrite($db, (string)$row['brand'], $why);
        }
        return 'fast path: write access off, ' . $n . ' connection(s) now read-only';
    }

    public static function runAfterCommit(): void
    {
        $jobs = self::$after;
        self::$after = [];
        foreach ($jobs as $j) {
            try {
                $j();
            } catch (Throwable $e) {
                error_log('fast_path after-commit: ' . get_class($e));
            }
        }
    }

    private static function mail(string $to, string $subject, string $body): void
    {
        if (self::cfg('mail') === 'sink') {
            $dir = (string)self::cfg('sink_dir');
            if (!is_dir($dir)) {
                @mkdir($dir, 0700, true);
            }
            $f = $dir . '/' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.txt';
            @file_put_contents($f, "To: " . $to . "\nSubject: " . $subject . "\n\n" . $body);
            @chmod($f, 0600);
            return;
        }
        if (!Dw::sendMail($to, $subject, $body)) {
            error_log('fast_path: mail not accepted by the relay');
        }
    }

    // ------------------------------------------------------------------ browser binding (checkout cookie)
    /** The provisioned signup bound to this browser (checkout cookie), or null. Used by the OAuth consent on the app host. */
    public static function browserSignup(PDO $db, bool $provisionedOnly = true): ?array
    {
        $c = (string)($_COOKIE[self::COOKIE] ?? '');
        if (!preg_match('/^[0-9a-f]{64}$/', $c)) {
            return null;
        }
        try {
            $q = $db->prepare('SELECT * FROM fastpath_signup WHERE browser_hash = ? AND browser_expires > NOW()');
            $q->execute([hash('sha256', $c)]);
        } catch (PDOException $e) {
            return null;
        }
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r) || ($provisionedOnly && $r['status'] !== 'PROVISIONED')) {
            return null;
        }
        return $r;
    }

    // ------------------------------------------------------------------ HTTP
    private static function h(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function page(int $code, string $title, string $body, string $script = '', string $formTo = ''): void
    {
        $nonce = bin2hex(random_bytes(12));
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-$nonce'; connect-src 'self'; form-action 'self'" . ($formTo !== '' ? ' ' . $formTo : '') . "; base-uri 'none'; frame-ancestors 'none'");
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>' . self::h($title) . ' | the platform</title><style>'
            . 'body{margin:0;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;background:#f4f6fb;color:#14213d}'
            . 'header{background:#0b1f3a;color:#fff;padding:14px 22px;font-weight:700}header span{color:#f2b134}'
            . 'main{max-width:600px;margin:32px auto;padding:0 16px}.card{background:#fff;border-radius:14px;box-shadow:0 2px 14px rgba(11,31,58,.08);padding:26px}'
            . 'h1{font-size:22px;margin:0 0 10px}.muted{color:#5b6b84;font-size:14px}label{display:block;font-weight:600;margin-top:10px}'
            . 'input,select{width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #c8d1e0;border-radius:9px;font-size:16px;margin:4px 0 6px}'
            . 'button{border:0;border-radius:9px;padding:12px 20px;font-size:16px;font-weight:600;cursor:pointer;background:#1d4ed8;color:#fff;margin-top:14px}'
            . 'code,pre{background:#eef2ff;border-radius:6px;padding:2px 6px;font-size:14px}pre{padding:10px;overflow:auto}'
            . '</style></head><body><header>DW <span>Alliance</span> &middot; developer fast path</header><main><div class="card">' . $body . '</div></main>'
            . ($script !== '' ? '<script nonce="' . $nonce . '">' . $script . '<\/script>' : '') . '</body></html>';
        exit;
    }

    private static function input(): array
    {
        $ct = (string)($_SERVER['CONTENT_TYPE'] ?? '');
        if (stripos($ct, 'json') !== false) {
            $j = json_decode((string)file_get_contents('php://input', false, null, 0, 65536), true);
            return is_array($j) ? $j : [];
        }
        return $_POST;
    }

    private static function out(bool $json, int $code, array $p): void
    {
        if ($json) {
            Dw::jsonOut($code, $p);
            exit;
        }
        self::page($code, $code < 300 ? 'Fast path' : 'Cannot continue', '<h1>' . ($code < 300 ? 'OK' : 'Cannot continue') . '</h1><p>' . self::h((string)($p['error'] ?? '')) . '</p><p><a href="/fast_path/">Back</a></p>');
    }

    public static function route(string $op): void
    {
        header('Cache-Control: no-store');
        try {
            if (!self::cfg('enabled')) {
                Dw::jsonOut(404, ['ok' => false, 'error' => 'the developer fast path is not switched on']);
                exit;
            }
            require_once '/var/www/html/lib/DwOAuth.php';
            if (!DwDomain::isAppHost(DwOAuth::host())) {
                Dw::jsonOut(404, ['ok' => false, 'error' => 'use app.example.com/fast_path/']);
                exit;
            }
            $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            if ($op === 'return') {
                self::returnPage();
            }
            if ($m === 'POST') {
                self::start();
            }
            self::form();
        } catch (Throwable $e) {
            error_log('fast_path: ' . get_class($e) . ' ' . substr($e->getMessage(), 0, 160));
            Dw::jsonOut(503, ['ok' => false, 'error' => 'temporarily unavailable, please try again']);
            exit;
        }
    }

    private static function form(): void
    {
        $opts = '';
        foreach (['pro|MONTH' => 'Pro, monthly ($29/mo)', 'pro|YEAR' => 'Pro, yearly ($290/yr)', 'done_for_you|MONTH' => 'Done-for-You, monthly ($199/mo, $499 setup billed separately)',
                     'done_for_you|YEAR' => 'Done-for-You, yearly ($1,990/yr, $499 setup billed separately)'] as $v => $l) {
            $opts .= '<option value="' . $v . '">' . self::h($l) . '</option>';
        }
        $js = "document.getElementById('pl').addEventListener('change',function(e){var p=e.target.value.split('|');document.getElementById('p').value=p[0];document.getElementById('i').value=p[1];});";
        self::page(200, 'Developer fast path', '<h1>Developer fast path</h1><p>Pay by card through PayPal. Your account is created as soon as PayPal confirms the payment. No confirmation code, no waiting for email.</p>'
            . '<form method="post" action="/fast_path/"><label>Plan</label><select id="pl">' . $opts . '</select>'
            . '<input type="hidden" id="p" name="plan" value="pro"><input type="hidden" id="i" name="interval" value="MONTH">'
            . '<label>First name</label><input name="first_name" required maxlength="100" autocomplete="given-name"><label>Last name</label><input name="last_name" required maxlength="100" autocomplete="family-name">'
            . '<label>Company or project name</label><input name="company_name" required maxlength="200" autocomplete="organization">'
            . '<label>Billing state (US, two letters)</label><input name="state" required maxlength="2" placeholder="HI" autocomplete="address-level1">'
            . '<p class="muted">Hawaii billing addresses pay Hawaii GET (4.712%) on top. The account email is the email on your PayPal account.</p>'
            . '<button>Continue to PayPal</button></form>', $js);
    }

    private static function start(): void
    {
        $json = stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'json') !== false;
        $in = self::input();
        $plan = (string)($in['plan'] ?? '');
        $interval = strtoupper((string)($in['interval'] ?? ''));
        $first = trim((string)($in['first_name'] ?? ''));
        $last = trim((string)($in['last_name'] ?? ''));
        $company = trim((string)($in['company_name'] ?? ''));
        $state = strtoupper(trim((string)($in['state'] ?? '')));
        if (!isset(self::PLANS[$plan]) || !in_array($interval, ['MONTH', 'YEAR'], true)) {
            self::out($json, 400, ['ok' => false, 'error' => 'plan must be pro or done_for_you and interval MONTH or YEAR']);
        }
        foreach ([$first, $last, $company] as $v) {
            if ($v === '' || mb_strlen($v) > 100 || preg_match('/[\x00-\x1f<>]/', $v)) {
                self::out($json, 400, ['ok' => false, 'error' => 'first_name, last_name and company_name are required (plain text, up to 100 characters)']);
            }
        }
        if (!preg_match('/^[A-Z]{2}$/', $state)) {
            self::out($json, 400, ['ok' => false, 'error' => 'state is the two-letter US billing state, for example HI']);
        }
        require_once '/var/www/html/lib/DwSignup.php';
        require_once '/var/www/html/lib/DwEdit.php';
        $ip = DwSignup::clientIp();
        if (self::cfg('network_check')) {
            $risk = DwSignup::ipRisk($ip);
            if ($risk['action'] !== 'allow') {
                self::out($json, 403, ['ok' => false, 'error' => 'Signups from your network or location are not accepted. Email support@example.com if this is a mistake.']);
            }
        }
        $db = Dw::pdo();
        $ipHash = DwEdit::keyedHash('fp-ip|' . $ip);
        $c = $db->prepare('SELECT COUNT(*) FROM fastpath_signup WHERE ip_hash = ? AND created > NOW() - INTERVAL 1 HOUR');
        $c->execute([$ipHash]);
        if ((int)$c->fetchColumn() >= (int)self::cfg('starts_per_ip_hour')) {
            header('Retry-After: 3600');
            self::out($json, 429, ['ok' => false, 'error' => 'Too many checkouts from your network. Please try again in an hour.']);
        }
        $seller = DwStore::fastPathSeller($db);
        if (empty($seller['brand']) || empty($seller['paypal_enabled'])) {
            self::out($json, 501, ['ok' => false, 'error' => 'card payments are not switched on yet']);
        }
        $v = $db->prepare("SELECT v.id, v.price AS variant_price, p.price, v.paypal_plan_id FROM product_variant v JOIN product p ON p.id = v.product_id
            WHERE p.brand = ? AND v.brand = ? AND p.entitlements = ? AND p.active = 1 AND v.billing_interval = ? ORDER BY v.id LIMIT 1");
        $v->execute([$seller['brand'], $seller['brand'], $plan, $interval]);
        $var = $v->fetch(PDO::FETCH_ASSOC);
        if (!is_array($var) || !preg_match('/^P-[A-Z0-9]+$/', (string)$var['paypal_plan_id'])) {
            self::out($json, 409, ['ok' => false, 'error' => 'that plan is not available by card yet']);
        }
        $q = self::quote(self::cents((string)($var['variant_price'] ?? $var['price'])), $state, (string)$seller['hi_get_rate'], (array)$seller['hi_states']);
        $id = Dw::randId();
        $secret = bin2hex(random_bytes(32));
        $days = max(1, min(30, (int)self::cfg('cookie_days')));
        $db->prepare("INSERT INTO fastpath_signup (id, status, entitlement, billing_interval, variant_id, plan_id, subtotal, tax, total, state, first_name, last_name, company_name,
            browser_hash, browser_expires, ip_hash, created) VALUES (?, 'PENDING', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW() + INTERVAL $days DAY, ?, NOW())")
            ->execute([$id, $plan, $interval, $var['id'], $var['paypal_plan_id'], $q['subtotal'], $q['tax'], $q['total'], $state, $first, $last, $company, hash('sha256', $secret), $ipHash]);
        self::history($db, $id, 'INSERT');
        $ret = rtrim((string)self::cfg('app_origin'), '/') . '/fast_path/return/?s=' . $id;
        $body = [
            'plan_id' => $var['paypal_plan_id'],
            'custom_id' => self::customId($id),
            'application_context' => ['brand_name' => 'the platform LLC', 'locale' => 'en-US', 'shipping_preference' => 'NO_SHIPPING',
                'user_action' => 'SUBSCRIBE_NOW', 'return_url' => $ret, 'cancel_url' => $ret . '&cancelled=1'],
        ];
        if ($q['_c'][1] > 0) {
            // Plans stay untaxed; Hawaii GET is a per-subscription price override, exactly like /store/invoice/payment paypal_subscribe.
            $body['plan'] = ['billing_cycles' => [['sequence' => 1, 'total_cycles' => 0,
                'pricing_scheme' => ['fixed_price' => ['value' => $q['total'], 'currency_code' => 'USD']]]]];
        }
        try {
            DwPayPal::requireConfiguredApi();
            $sub = DwPayPal::createSubscription((string)$seller['company'], $body);
        } catch (DwPayPalError $e) {
            self::setRow($db, $id, ['status' => 'FAILED', 'note' => 'paypal create failed']);
            self::out($json, 502, ['ok' => false, 'error' => 'PayPal is not answering right now, please try again']);
        }
        if (($sub['id'] ?? '') === '' || empty($sub['approve_url'])) {
            self::setRow($db, $id, ['status' => 'FAILED', 'note' => 'no approve link']);
            self::out($json, 502, ['ok' => false, 'error' => 'PayPal did not return an approval link']);
        }
        self::setRow($db, $id, ['paypal_subscription_id' => $sub['id'], 'provider_status' => mb_substr((string)$sub['status'], 0, 32)]);
        setcookie(self::COOKIE, $secret, ['expires' => time() + $days * 86400, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
        if (!$json) {
            header('Location: ' . $sub['approve_url'], true, 303);
            exit;
        }
        Dw::jsonOut(200, ['ok' => true, 'signup_id' => $id, 'status' => $sub['status'], 'approve_url' => $sub['approve_url'],
            'plan' => self::PLANS[$plan], 'interval' => $interval, 'subtotal' => $q['subtotal'], 'tax' => $q['tax'], 'tax_label' => $q['tax_label'], 'total' => $q['total'],
            'next' => 'Open approve_url in the same browser, pay, and you come back to /fast_path/return/. The account is created when PayPal confirms the payment.']);
        exit;
    }

    private static function returnPage(): void
    {
        $id = (string)($_GET['s'] ?? '');
        $db = Dw::pdo();
        $row = self::browserSignup($db, false);
        if (!preg_match('/^[0-9a-f]{50}$/', $id) || $row === null || !hash_equals((string)$row['id'], $id)) {
            self::page(403, 'Open in the same browser', '<h1>Open this page in the browser you paid in</h1><p>For your safety this page only works in the browser that started the checkout. Your payment is not affected: the account is created as soon as PayPal confirms it, and your brand code is emailed to your PayPal email address.</p>');
        }
        if ($row['status'] === 'PENDING') {
            if (($_GET['cancelled'] ?? '') === '1') {
                $db->beginTransaction();
                $l = self::lockRow($db, null, self::customId($id));
                if ($l !== null && $l['status'] === 'PENDING') {
                    self::setRow($db, $id, ['status' => 'CANCELLED', 'note' => 'buyer cancelled at PayPal']);
                }
                $db->commit();
                self::page(200, 'Checkout cancelled', '<h1>Checkout cancelled</h1><p>Nothing was charged. <a href="/fast_path/">Start again</a></p>');
            }
            // Verified read: the same checks as the webhook. Never the query string alone.
            $seller = DwStore::fastPathSeller($db);
            $db->beginTransaction();
            try {
                $l = self::lockRow($db, null, self::customId($id));
                if ($l !== null && $l['status'] === 'PENDING') {
                    self::verifiedSync($db, (string)$seller['company'], $l);
                }
                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
                error_log('fast_path return: ' . get_class($e));
            }
            self::runAfterCommit();
            $row = self::browserSignup($db, false) ?? $row;
        }
        if (($_GET['poll'] ?? '') === '1') {
            Dw::jsonOut(200, ['state' => strtolower((string)$row['status'])]);
            exit;
        }
        if ($row['status'] === 'PENDING') {
            $js = "setTimeout(function(){location.reload();},5000);";
            self::page(200, 'Waiting for PayPal', '<h1>Waiting for PayPal to confirm your payment</h1><p>This usually takes a few seconds. This page checks again by itself.</p>', $js);
        }
        if ($row['status'] !== 'PROVISIONED') {
            self::page(200, 'Not completed', '<h1>This checkout did not complete</h1><p>Nothing was set up. <a href="/fast_path/">Start again</a></p>');
        }
        $mcp = (string)self::cfg('mcp_url');
        $mail = (string)$row['payer_email'];
        $at = strpos($mail, '@');
        $masked = $at > 1 ? substr($mail, 0, 1) . str_repeat('*', max(1, $at - 1)) . substr($mail, $at) : $mail;
        $connect = $mcp !== ''
            ? '<h2>Connect your AI agent</h2><p>Add this MCP server to your AI client (Claude, ChatGPT, Cursor or any MCP client):</p><pre>' . self::h($mcp) . '</pre>'
              . '<p>Your client opens a the platform page. Click <b>Allow</b> once, in this browser, and the agent is connected to your new account. It can then claim your domain, set DNS and publish your files in one run.</p>'
            : '<h2>Connect your AI agent</h2><p>The Code Mode MCP server is not switched on yet. Until it is, use your brand code (emailed to you) with /session.</p>';
        self::page(200, 'Your account is ready', '<h1>Your ' . self::h(self::PLANS[$row['entitlement']] ?? '') . ' account is ready</h1>'
            . '<p>Signed up as ' . self::h($masked) . ' (your PayPal email). Your brand code was emailed there too. Keep it private.</p>' . $connect
            . '<p class="muted">Manage or cancel the subscription in your PayPal account. If the plan is cancelled or a payment fails, connected agents switch to read-only.</p>');
    }
}
