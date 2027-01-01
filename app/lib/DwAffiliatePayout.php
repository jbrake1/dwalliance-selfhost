<?php
declare(strict_types=1);

// Affiliate trust levels, holds (payable portions), clawbacks and monthly PayPal payouts (refs #95, staging 2026-12-04).
//
// Ledger (affiliate_ledger, migration 027): every commission gets one or two payable PORTIONS when the client payment
// lands. The split uses the affiliate's trust level at that moment (stored on each row as trust_at_payment):
//   trusted    100% payable 30 days after the client pays
//   untrusted   50% payable at +30 days and 50% at +60 days (odd cent goes to the first portion)
// A refund voids portions that are not yet in a payout; whatever was already paid out (or is in a payout still in
// flight) becomes a negative CLAWBACK row, payable at once, so it nets against the next payout. A balance below $5
// (including a negative one) is carried forward; a payout never goes below zero.
//
// Payouts: one batch per brand + month (YYYY-MM, Hawaii time) + env. The UNIQUE key on (brand, period, env) makes a
// rerun of the same month a no-op that only re-syncs status. Ledger rows are linked to the payout item in the same
// transaction that creates the batch, BEFORE PayPal is called, so a crash or retry can never pay a row twice. Items
// that fail or come back (FAILED, RETURNED, BLOCKED, REFUNDED, REVERSED, DENIED) release their rows, which carry
// forward to the next month. UNCLAIMED stays linked until PayPal returns the money (RETURNED, after 30 days).
//
// PayPal: /var/lib/app/data/affiliate-payout.json {"enabled": bool, "env": "sandbox"|"live"} must match store.json
// paypal.env before any credential is read. Live calls need "enabled": true (default off); dry runs never call PayPal.
// Live payouts need a separate, reviewed change (see docs/affiliates/PAYOUTS.md). Credentials are never logged or returned.
require_once __DIR__ . '/Dw.php';
require_once __DIR__ . '/DwAffiliate.php';

final class DwAffiliatePayout
{
    public const HOLD_DAYS_FIRST = 30;
    public const HOLD_DAYS_SECOND = 60;
    public const MIN_PAYOUT_CENTS = 500;
    public const CURRENCY = 'USD';
    public const PERIOD_TZ = 'Pacific/Honolulu';
    public const CHECKS = ['id_check', 'channel_check', 'phone_interview'];
    public const CONFIG_FILE = '/var/lib/app/data/affiliate-payout.json';
    public const STORE_FILE = '/var/lib/app/data/store.json';
    public const SANDBOX_API = 'https://api-m.sandbox.paypal.com';
    public const LIVE_API = 'https://api-m.paypal.com';
    /** Item statuses where the money did not arrive or came back: release the ledger rows (carry forward). */
    public const RELEASE_STATUSES = ['FAILED', 'RETURNED', 'BLOCKED', 'REFUNDED', 'REVERSED', 'DENIED', 'CANCELED'];

    /** Test hook: fn(string $method, string $path, ?array $body): array{0:int,1:?array}. Never set in production code. */
    public static $transport = null;

    /** Test hook: replaces affiliate-payout.json. */
    public static ?array $configOverride = null;

    /** Test hook: replaces the PayPal env read from store.json ('sandbox' or 'live'). */
    public static ?string $storeEnvOverride = null;

    /** Begin a transaction unless the caller already has one (tests and webhook paths nest). */
    private static function begin(PDO $db): bool
    {
        if ($db->inTransaction()) {
            return false;
        }
        $db->beginTransaction();
        return true;
    }

    // ------------------------------------------------------------------ money and dates

    public static function cents(mixed $dec): int
    {
        return (int)round(((float)$dec) * 100);
    }

    public static function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '') . number_format(abs($cents) / 100, 2, '.', '');
    }

    private static function now(PDO $db): string
    {
        return (string)$db->query('SELECT NOW()')->fetchColumn();
    }

    private static function addDays(string $at, int $days): string
    {
        return (new DateTimeImmutable($at))->modify('+' . $days . ' days')->format('Y-m-d H:i:s');
    }

    /**
     * Payable portions for a commission of $cents paid at $paidAt by an affiliate whose trust level is $trust.
     * @return list<array{portion:int,cents:int,payable_at:string}>
     */
    public static function holdPlan(int $cents, string $trust, string $paidAt): array
    {
        if ($cents <= 0) {
            return [];
        }
        if ($trust === 'trusted') {
            return [['portion' => 1, 'cents' => $cents, 'payable_at' => self::addDays($paidAt, self::HOLD_DAYS_FIRST)]];
        }
        $first = intdiv($cents + 1, 2);
        $out = [['portion' => 1, 'cents' => $first, 'payable_at' => self::addDays($paidAt, self::HOLD_DAYS_FIRST)]];
        if ($cents - $first > 0) {
            $out[] = ['portion' => 2, 'cents' => $cents - $first, 'payable_at' => self::addDays($paidAt, self::HOLD_DAYS_SECOND)];
        }
        return $out;
    }

    public static function currentPeriod(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(self::PERIOD_TZ)))->format('Y-m');
    }

    // ------------------------------------------------------------------ ledger

    private static function insertLedger(PDO $db, array $r): string
    {
        $id = Dw::randId();
        $db->prepare(
            'INSERT INTO affiliate_ledger (id, affiliate_id, commission_id, kind, portion, amount, trust_at_payment, paid_at, payable_at, status, payout_item_id, note, created, updated)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'active\', NULL, ?, NOW(), NOW())'
        )->execute([$id, $r['affiliate_id'], $r['commission_id'], $r['kind'], $r['portion'], self::money($r['cents']), $r['trust'] ?? null,
            $r['paid_at'], $r['payable_at'], isset($r['note']) ? mb_substr((string)$r['note'], 0, 255) : null]);
        Dw::history($db, 'affiliate_ledger', $id, 'INSERT');
        return $id;
    }

    /**
     * Bring one commission's ledger in line with the commission row. Target = the commission amount, or 0 when the
     * commission is reversed. Unpaid portions are voided and rebuilt; paid-out money that is no longer owed becomes a
     * clawback. Idempotent. Runs in the caller's transaction (or its own).
     */
    public static function syncPortions(PDO $db, string $commissionId): void
    {
        $own = !$db->inTransaction();
        if ($own) {
            $db->beginTransaction();
        }
        try {
            $q = $db->prepare('SELECT c.id, c.affiliate_id, c.commission, c.status, c.created, c.payment_id, a.trust_status
                                 FROM affiliate_commission c JOIN affiliate a ON a.affiliate_id = c.affiliate_id WHERE c.id = ? FOR UPDATE');
            $q->execute([$commissionId]);
            $c = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($c)) {
                if ($own) {
                    $db->commit();
                }
                return;
            }
            $target = (string)$c['status'] === 'reversed' ? 0 : self::cents($c['commission']);
            $q = $db->prepare("SELECT id, kind, amount, payout_item_id, paid_at, trust_at_payment FROM affiliate_ledger
                                WHERE commission_id = ? AND status = 'active' ORDER BY created, portion FOR UPDATE");
            $q->execute([$commissionId]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $net = array_sum(array_map(fn($r) => self::cents($r['amount']), $rows));
            if ($net === $target) {
                if ($own) {
                    $db->commit();
                }
                return;
            }
            $now = self::now($db);
            $voidPaidAt = null;
            $voidTrust = null;
            foreach ($rows as $r) {
                if ($r['kind'] !== 'commission' || $r['payout_item_id'] !== null) {
                    continue;
                }
                Dw::history($db, 'affiliate_ledger', (string)$r['id'], 'UPDATE');
                $db->prepare("UPDATE affiliate_ledger SET status = 'void', note = ?, updated = NOW() WHERE id = ?")
                    ->execute([$target === 0 ? 'commission reversed before payout' : 'commission amount changed before payout', $r['id']]);
                $net -= self::cents($r['amount']);
                if ($voidPaidAt === null || $r['paid_at'] < $voidPaidAt) {
                    $voidPaidAt = (string)$r['paid_at'];
                    $voidTrust = (string)$r['trust_at_payment'];
                }
            }
            $delta = $target - $net;
            if ($delta > 0) {
                $paidAt = $voidPaidAt;
                if ($paidAt === null) {
                    // First portions for this commission: hold from when the client payment landed.
                    $paidAt = $now;
                    $seen = $db->prepare('SELECT COUNT(*) FROM affiliate_ledger WHERE commission_id = ?');
                    $seen->execute([$commissionId]);
                    if ((int)$seen->fetchColumn() === 0 && !empty($c['payment_id'])) {
                        $pq = $db->prepare('SELECT created FROM payments WHERE id = ?');
                        $pq->execute([$c['payment_id']]);
                        $pc = $pq->fetchColumn();
                        if (is_string($pc) && $pc !== '' && $pc <= $now) {
                            $paidAt = $pc;
                        }
                    }
                }
                $trust = $voidTrust ?: (string)$c['trust_status'];
                foreach (self::holdPlan($delta, $trust, $paidAt) as $p) {
                    self::insertLedger($db, ['affiliate_id' => $c['affiliate_id'], 'commission_id' => $commissionId, 'kind' => 'commission',
                        'portion' => $p['portion'], 'cents' => $p['cents'], 'trust' => $trust, 'paid_at' => $paidAt, 'payable_at' => $p['payable_at']]);
                }
            } elseif ($delta < 0) {
                self::insertLedger($db, ['affiliate_id' => $c['affiliate_id'], 'commission_id' => $commissionId, 'kind' => 'clawback',
                    'portion' => 1, 'cents' => $delta, 'trust' => null, 'paid_at' => $now, 'payable_at' => $now,
                    'note' => 'refund after payout: netted against later payouts']);
            }
            if ($own) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /** syncPortions inside a savepoint: a ledger problem is logged and never undoes the caller's commission write. */
    public static function syncPortionsSafe(PDO $db, string $commissionId): bool
    {
        try {
            if (!$db->inTransaction()) {
                self::syncPortions($db, $commissionId);
                return true;
            }
            $db->exec('SAVEPOINT aff_ledger');
            try {
                self::syncPortions($db, $commissionId);
                $db->exec('RELEASE SAVEPOINT aff_ledger');
                return true;
            } catch (Throwable $e) {
                $db->exec('ROLLBACK TO SAVEPOINT aff_ledger');
                throw $e;
            }
        } catch (Throwable $e) {
            error_log('affiliate ledger sync failed: ' . get_class($e));
            return false;
        }
    }

    /** Commissions on this brand whose ledger does not match (older rows, or a sync that failed). Fixes them. */
    public static function reconcile(PDO $db, string $brand, bool $fix = true): int
    {
        $q = $db->prepare(
            "SELECT c.id FROM affiliate_commission c
               JOIN affiliate a ON a.affiliate_id = c.affiliate_id JOIN person p ON p.id = a.person_id
               LEFT JOIN (SELECT commission_id, SUM(amount) AS s FROM affiliate_ledger WHERE status = 'active' AND commission_id IS NOT NULL GROUP BY commission_id) l
                      ON l.commission_id = c.id
              WHERE p.brand = ? AND COALESCE(l.s, 0) <> IF(c.status = 'reversed', 0, c.commission)"
        );
        $q->execute([$brand]);
        $ids = $q->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if ($fix) {
            foreach ($ids as $id) {
                self::syncPortions($db, (string)$id);
            }
        }
        return count($ids);
    }

    /** Commission status from its portions: paid when every portion is in a SUCCESS item, approved when any is in a payout. */
    private static function refreshCommissionStatus(PDO $db, string $commissionId): void
    {
        $q = $db->prepare("SELECT c.status, COUNT(l.id) AS n, SUM(l.payout_item_id IS NOT NULL) AS linked, SUM(i.status = 'SUCCESS') AS ok
                             FROM affiliate_commission c
                             LEFT JOIN affiliate_ledger l ON l.commission_id = c.id AND l.status = 'active' AND l.kind = 'commission'
                             LEFT JOIN affiliate_payout_item i ON i.id = l.payout_item_id
                            WHERE c.id = ? GROUP BY c.id, c.status");
        $q->execute([$commissionId]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r) || $r['status'] === 'reversed' || (int)$r['n'] === 0) {
            return;
        }
        $want = (int)$r['ok'] === (int)$r['n'] ? 'paid' : ((int)$r['linked'] > 0 ? 'approved' : 'pending');
        if ($want !== $r['status']) {
            Dw::history($db, 'affiliate_commission', $commissionId, 'UPDATE');
            $db->prepare('UPDATE affiliate_commission SET status = ?, updated = NOW() WHERE id = ?')->execute([$want, $commissionId]);
        }
    }

    // ------------------------------------------------------------------ trust levels

    private static function affiliateOnBrand(PDO $db, string $brand, string $ref): ?array
    {
        $ref = trim($ref);
        if ($ref === '') {
            return null;
        }
        $res = DwAffiliate::resolve($db, $ref, $brand);
        if ($res === null) {
            return null;
        }
        $q = $db->prepare('SELECT a.* FROM affiliate a JOIN person p ON p.id = a.person_id WHERE a.affiliate_id = ? AND p.brand = ?');
        $q->execute([$res['affiliate_id'], $brand]);
        $a = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($a) ? $a : null;
    }

    /** Latest result per check, and whether the affiliate can be made trusted. */
    public static function trustStatus(PDO $db, string $affiliateId): array
    {
        $q = $db->prepare('SELECT trust_status, trust_changed_at, trust_changed_by, trust_note FROM affiliate WHERE affiliate_id = ?');
        $q->execute([$affiliateId]);
        $a = $q->fetch(PDO::FETCH_ASSOC) ?: ['trust_status' => 'untrusted', 'trust_changed_at' => null, 'trust_changed_by' => null, 'trust_note' => null];
        $checks = [];
        $missing = [];
        foreach (self::CHECKS as $type) {
            $c = $db->prepare('SELECT id, result, checked_by, checked_via, checked_at, notes FROM affiliate_trust_check
                                WHERE affiliate_id = ? AND check_type = ? ORDER BY checked_at DESC, created DESC LIMIT 1');
            $c->execute([$affiliateId, $type]);
            $row = $c->fetch(PDO::FETCH_ASSOC);
            $checks[$type] = is_array($row) ? [
                'result' => (string)$row['result'], 'checked_at' => (string)$row['checked_at'], 'checked_by' => (string)$row['checked_by'],
                'checked_via' => (string)$row['checked_via'], 'notes' => (string)($row['notes'] ?? ''), 'check_id' => (string)$row['id'],
            ] : null;
            if (!is_array($row) || $row['result'] !== 'pass') {
                $missing[] = $type;
            }
        }
        return [
            'affiliate_id' => $affiliateId,
            'trust_status' => (string)$a['trust_status'],
            'trust_changed_at' => $a['trust_changed_at'],
            'trust_changed_by' => $a['trust_changed_by'],
            'trust_note' => $a['trust_note'],
            'checks' => $checks,
            'ready_to_trust' => $missing === [],
            'missing_or_failed' => $missing,
        ];
    }

    public static function staffTrustStatus(PDO $db, string $brand, string $ref): array
    {
        $a = self::affiliateOnBrand($db, $brand, $ref);
        return $a === null ? ['ok' => false, 'http' => 404, 'error' => 'affiliate not found'] : ['ok' => true] + self::trustStatus($db, (string)$a['affiliate_id']);
    }

    /** Staff record one check (who = the signed-in staff person). A failed check on a trusted affiliate revokes trust. */
    public static function recordCheck(PDO $db, string $brand, string $ref, string $type, string $result, ?string $notes, ?string $checkedAt, string $byPerson, string $via): array
    {
        $type = ['id' => 'id_check', 'identity' => 'id_check', 'channel' => 'channel_check', 'channel_review' => 'channel_check',
                 'phone' => 'phone_interview', 'interview' => 'phone_interview'][strtolower(trim($type))] ?? strtolower(trim($type));
        $result = ['passed' => 'pass', 'failed' => 'fail', 'true' => 'pass', 'false' => 'fail'][strtolower(trim($result))] ?? strtolower(trim($result));
        $a = self::affiliateOnBrand($db, $brand, $ref);
        if ($a === null) {
            return ['ok' => false, 'http' => 404, 'error' => 'affiliate not found'];
        }
        if (!in_array($type, self::CHECKS, true)) {
            return ['ok' => false, 'error' => 'check must be one of: ' . implode(', ', self::CHECKS)];
        }
        if (!in_array($result, ['pass', 'fail'], true)) {
            return ['ok' => false, 'error' => 'result must be pass or fail'];
        }
        $notes = trim((string)$notes);
        if (mb_strlen($notes) > 2000) {
            return ['ok' => false, 'error' => 'notes are longer than 2000 characters'];
        }
        $now = self::now($db);
        $at = $now;
        if ($checkedAt !== null && trim($checkedAt) !== '') {
            $t = strtotime(trim($checkedAt));
            if ($t === false) {
                return ['ok' => false, 'error' => 'checked_at must be a date and time (YYYY-MM-DD HH:MM:SS)'];
            }
            $at = date('Y-m-d H:i:s', $t);
            if ($at > $now) {
                return ['ok' => false, 'error' => 'checked_at cannot be in the future'];
            }
        }
        $aid = (string)$a['affiliate_id'];
        $revoked = false;
        $own = self::begin($db);
        try {
            if ($checkedAt === null || trim($checkedAt) === '') {
                // "Now": keep checks of one type in the order they were recorded (the latest counts), even within a second.
                $l = $db->prepare('SELECT MAX(checked_at) FROM affiliate_trust_check WHERE affiliate_id = ? AND check_type = ? FOR UPDATE');
                $l->execute([$aid, $type]);
                $last = (string)$l->fetchColumn();
                if ($last !== '' && $last >= $at) {
                    $at = date('Y-m-d H:i:s', strtotime($last) + 1);
                }
            }
            $id = Dw::randId();
            $db->prepare('INSERT INTO affiliate_trust_check (id, affiliate_id, check_type, result, checked_by, checked_via, checked_at, notes, created, updated)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())')
                ->execute([$id, $aid, $type, $result, $byPerson, mb_substr($via, 0, 80), $at, $notes !== '' ? $notes : null]);
            Dw::history($db, 'affiliate_trust_check', $id, 'INSERT');
            if ($result === 'fail' && (string)$a['trust_status'] === 'trusted') {
                self::setTrust($db, $aid, 'untrusted', $byPerson, 'trust revoked: ' . $type . ' failed');
                $revoked = true;
            }
            if ($own) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'error' => 'could not record the check'];
        }
        return ['ok' => true, 'status' => 'recorded', 'check_id' => $id, 'trust_revoked' => $revoked] + self::trustStatus($db, $aid);
    }

    private static function setTrust(PDO $db, string $affiliateId, string $status, string $byPerson, string $note): void
    {
        DwAffiliate::history($db, 'affiliate', $affiliateId, 'UPDATE');
        $db->prepare('UPDATE affiliate SET trust_status = ?, trust_changed_at = NOW(), trust_changed_by = ?, trust_note = ?, updated = NOW() WHERE affiliate_id = ?')
            ->execute([$status, $byPerson, mb_substr($note, 0, 255), $affiliateId]);
    }

    /** Make an affiliate trusted. Only when the latest ID check, channel check and phone interview all passed. */
    public static function setTrusted(PDO $db, string $brand, string $ref, string $byPerson, ?string $note): array
    {
        $a = self::affiliateOnBrand($db, $brand, $ref);
        if ($a === null) {
            return ['ok' => false, 'http' => 404, 'error' => 'affiliate not found'];
        }
        $aid = (string)$a['affiliate_id'];
        $st = self::trustStatus($db, $aid);
        if (!$st['ready_to_trust']) {
            return ['ok' => false, 'http' => 409, 'error' => 'trusted needs a passed ID check, channel check and phone interview; missing or failed: ' . implode(', ', $st['missing_or_failed'])] + $st;
        }
        if ($st['trust_status'] === 'trusted') {
            return ['ok' => true, 'status' => 'already_trusted'] + $st;
        }
        $own = self::begin($db);
        try {
            self::setTrust($db, $aid, 'trusted', $byPerson, trim((string)$note) !== '' ? trim((string)$note) : 'all three checks passed');
            if ($own) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'error' => 'could not change the trust level'];
        }
        return ['ok' => true, 'status' => 'trusted', 'note' => 'applies to client payments from now on; commissions already recorded keep their hold'] + self::trustStatus($db, $aid);
    }

    public static function revokeTrust(PDO $db, string $brand, string $ref, string $byPerson, ?string $reason): array
    {
        $a = self::affiliateOnBrand($db, $brand, $ref);
        if ($a === null) {
            return ['ok' => false, 'http' => 404, 'error' => 'affiliate not found'];
        }
        $reason = trim((string)$reason);
        if ($reason === '') {
            return ['ok' => false, 'error' => 'reason is required'];
        }
        $aid = (string)$a['affiliate_id'];
        if ((string)$a['trust_status'] !== 'trusted') {
            return ['ok' => true, 'status' => 'already_untrusted'] + self::trustStatus($db, $aid);
        }
        $own = self::begin($db);
        try {
            self::setTrust($db, $aid, 'untrusted', $byPerson, 'trust revoked: ' . $reason);
            if ($own) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            return ['ok' => false, 'error' => 'could not change the trust level'];
        }
        return ['ok' => true, 'status' => 'untrusted'] + self::trustStatus($db, $aid);
    }

    // ------------------------------------------------------------------ balances

    /** The affiliate's own view: payable now, held (with dates), in payouts, paid, and whether payouts can be sent. */
    public static function balance(PDO $db, string $affiliateId, ?string $asOf = null): array
    {
        $asOf = $asOf ?? self::now($db);
        $q = $db->prepare('SELECT status, country, payout_email, trust_status FROM affiliate WHERE affiliate_id = ?');
        $q->execute([$affiliateId]);
        $a = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        $q = $db->prepare("SELECT
                COALESCE(SUM(CASE WHEN l.payout_item_id IS NULL AND l.payable_at <= ? THEN l.amount END), 0) AS payable,
                COALESCE(SUM(CASE WHEN l.payout_item_id IS NULL AND l.payable_at > ? THEN l.amount END), 0) AS held,
                COALESCE(SUM(CASE WHEN i.status = 'SUCCESS' THEN l.amount END), 0) AS paid,
                COALESCE(SUM(CASE WHEN l.payout_item_id IS NOT NULL AND (i.status IS NULL OR i.status <> 'SUCCESS') THEN l.amount END), 0) AS in_payout
              FROM affiliate_ledger l LEFT JOIN affiliate_payout_item i ON i.id = l.payout_item_id
             WHERE l.affiliate_id = ? AND l.status = 'active'");
        $q->execute([$asOf, $asOf, $affiliateId]);
        $s = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        // UTC days, like every other date in the API (the database clock may be local time)
        $h = $db->prepare("SELECT DATE(CONVERT_TZ(payable_at, @@session.time_zone, '+00:00')) AS payable_on, SUM(amount) AS amount FROM affiliate_ledger
                            WHERE affiliate_id = ? AND status = 'active' AND payout_item_id IS NULL AND payable_at > ? GROUP BY payable_on ORDER BY payable_on LIMIT 24");
        $h->execute([$affiliateId, $asOf]);
        // money sent to PayPal but not delivered yet, by PayPal status (explains why `paid` can lag)
        $ip = $db->prepare("SELECT i.status, SUM(l.amount) AS amount FROM affiliate_ledger l JOIN affiliate_payout_item i ON i.id = l.payout_item_id
                             WHERE l.affiliate_id = ? AND l.status = 'active' AND i.status <> 'SUCCESS' GROUP BY i.status ORDER BY i.status");
        $ip->execute([$affiliateId]);
        $inPayoutBy = [];
        foreach ($ip->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $inPayoutBy[(string)$r['status']] = self::money(self::cents($r['amount']));
        }
        $asOfUtc = (string)$db->query("SELECT CONVERT_TZ(" . $db->quote($asOf) . ", @@session.time_zone, '+00:00')")->fetchColumn();
        $payable = self::cents($s['payable'] ?? 0);
        $blocked = [];
        if (($a['status'] ?? '') !== 'active') {
            $blocked[] = 'affiliate_not_active';
        }
        if (($a['country'] ?? '') !== DwAffiliate::PROGRAM_COUNTRY) {
            $blocked[] = 'country_not_us';
        }
        if ((string)($a['payout_email'] ?? '') === '') {
            $blocked[] = 'no_payout_email';
        }
        return [
            'ok' => true,
            'currency' => self::CURRENCY,
            'as_of' => str_replace(' ', 'T', substr($asOfUtc !== '' ? $asOfUtc : $asOf, 0, 19)) . 'Z',
            'time_zone' => 'UTC',
            'trust_status' => (string)($a['trust_status'] ?? 'untrusted'),
            'payable_now' => self::money($payable),
            'held' => self::money(self::cents($s['held'] ?? 0)),
            'held_schedule' => array_map(fn($r) => ['payable_on' => (string)$r['payable_on'], 'amount' => self::money(self::cents($r['amount']))], $h->fetchAll(PDO::FETCH_ASSOC) ?: []),
            'in_payout' => self::money(self::cents($s['in_payout'] ?? 0)),
            'in_payout_by_status' => $inPayoutBy === [] ? new stdClass() : $inPayoutBy,   // always a JSON object
            'paid_note' => 'paid counts only payouts PayPal reports as SUCCESS; see in_payout_by_status and the payouts report view for what each unfinished payout is waiting on.',
            'paid' => self::money(self::cents($s['paid'] ?? 0)),
            'minimum_payout' => self::money(self::MIN_PAYOUT_CENTS),
            'meets_minimum' => $payable >= self::MIN_PAYOUT_CENTS,
            'payout_ready' => $blocked === [],
            'payout_blocked_by' => $blocked,
            'payout_email' => DwAffiliate::maskEmail($a['payout_email'] ?? null),
            'country' => $a['country'] ?? null,
            'schedule' => 'monthly via PayPal; balances under $5.00 carry forward',
        ];
    }

    // ------------------------------------------------------------------ payout runs

    /**
     * affiliate-payout.json: {"enabled": false, "env": "sandbox"|"live"}. Missing file = disabled.
     * enabled (default false) is the ONLY switch that lets a real run send money; env must match the store's
     * PayPal env (store.json), so a sandbox config on a live server (or the reverse) refuses to call PayPal.
     * Dry runs never call PayPal and work in either env, enabled or not.
     */
    public static function config(): array
    {
        if (self::$configOverride !== null) {
            $j = self::$configOverride;
        } else {
            $raw = @file_get_contents(self::CONFIG_FILE);
            $j = is_string($raw) ? json_decode($raw, true) : null;
            $j = is_array($j) ? $j : [];
        }
        $env = (string)($j['env'] ?? 'sandbox');
        return ['enabled' => ($j['enabled'] ?? false) === true, 'env' => in_array($env, ['sandbox', 'live'], true) ? $env : 'invalid'];
    }

    private static function storePaypal(): array
    {
        $raw = @file_get_contents(self::STORE_FILE);
        $j = is_string($raw) ? json_decode($raw, true) : null;
        $p = is_array($j) ? ($j['paypal'] ?? []) : [];
        $p = is_array($p) ? $p : [];
        if (self::$storeEnvOverride !== null) {
            $p['env'] = self::$storeEnvOverride;
        }
        return $p;
    }

    /**
     * Refuse any PayPal Payouts call unless the payout env is valid and matches the store's PayPal env, and (live only)
     * payouts are enabled. Sandbox calls are allowed while disabled so staging can poll its test batches.
     */
    public static function assertEnv(): string
    {
        $cfg = self::config();
        if ($cfg['env'] === 'invalid') {
            throw new RuntimeException('affiliate-payout.json env must be sandbox or live');
        }
        if ((string)(self::storePaypal()['env'] ?? '') !== $cfg['env']) {
            throw new RuntimeException('affiliate-payout.json env (' . $cfg['env'] . ') does not match the store PayPal env: payouts refused');
        }
        if ($cfg['env'] === 'live' && !$cfg['enabled']) {
            throw new RuntimeException('live PayPal payouts are switched off (affiliate-payout.json enabled is false)');
        }
        return $cfg['env'];
    }

    /** Kept for callers of the sandbox-only build: same checks as assertEnv(). */
    public static function assertSandbox(): void
    {
        self::assertEnv();
    }

    /**
     * Plan (dry run) or run the payout for one brand and month. $opt: period (YYYY-MM, default this month in Hawaii),
     * as_of (default now; a later date is a sandbox test aid only), dry_run (bool), by (person id or "cron"), via.
     */
    public static function run(PDO $db, string $brand, array $opt): array
    {
        $dry = (bool)($opt['dry_run'] ?? true);
        $cfg = self::config();
        $period = trim((string)($opt['period'] ?? '')) ?: self::currentPeriod();
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
            return ['ok' => false, 'error' => 'period must be YYYY-MM'];
        }
        $now = self::now($db);
        $asOf = $now;
        if (trim((string)($opt['as_of'] ?? '')) !== '') {
            $t = strtotime((string)$opt['as_of']);
            if ($t === false) {
                return ['ok' => false, 'error' => 'as_of must be a date and time'];
            }
            $asOf = date('Y-m-d H:i:s', $t);
            if ($asOf > $now && $cfg['env'] !== 'sandbox') {
                return ['ok' => false, 'error' => 'as_of in the future is only allowed on the PayPal sandbox'];
            }
        }
        if (substr($asOf, 0, 7) !== $period && substr($asOf, 0, 7) !== self::shiftMonth($period, 1)) {
            // as_of is "now" in UTC; allow the first hours of the next UTC month for a Hawaii-time period.
            return ['ok' => false, 'error' => 'as_of must fall in the period month'];
        }
        $existing = self::batchFor($db, $brand, $period, $cfg['env']);
        if ($existing !== null) {
            if (!$dry && $cfg['enabled'] && in_array($existing['status'], ['created', 'send_failed'], true)) {
                self::send($db, $existing['id']);
            } elseif (!$dry && $cfg['enabled'] && (string)$existing['paypal_batch_id'] !== '') {
                self::sync($db, $existing['id']);
            }
            return ['ok' => true, 'status' => 'already_run', 'dry_run' => $dry, 'period' => $period,
                'note' => 'one payout per brand and month: nothing new was paid', 'batch' => self::batchSummary($db, $existing['id'])];
        }
        $plan = self::plan($db, $brand, $asOf);
        $out = ['ok' => true, 'dry_run' => $dry, 'period' => $period, 'as_of' => $asOf, 'env' => $cfg['env'],
            'minimum' => self::money(self::MIN_PAYOUT_CENTS), 'needs_reconcile' => self::reconcile($db, $brand, false)] + $plan['summary'];
        $out['items'] = array_map(fn($r) => array_diff_key($r, ['ledger_ids' => 1, 'email' => 1, 'cents' => 1, 'commission_ids' => 1]), $plan['items']);
        $out['skipped'] = $plan['skipped'];
        if ($dry) {
            $out['status'] = 'dry_run';
            return $out;
        }
        if (!$cfg['enabled']) {
            return ['ok' => false, 'http' => 409, 'error' => 'affiliate payouts are not enabled on this server (affiliate-payout.json)'];
        }
        try {
            self::assertEnv();
        } catch (Throwable $e) {
            return ['ok' => false, 'http' => 409, 'error' => $e->getMessage()];
        }
        // Write the batch, the items and the ledger links in one transaction, BEFORE PayPal is called.
        $own = self::begin($db);
        try {
            self::reconcile($db, $brand, true);
            $plan = self::plan($db, $brand, $asOf, true);
            $bid = Dw::randId();
            $sender = 'DWAFF-' . $period . '-' . substr(hash('sha256', $brand . '|' . $period . '|' . $cfg['env']), 0, 16);
            $total = array_sum(array_map(fn($r) => $r['cents'], $plan['items']));
            $db->prepare('INSERT INTO affiliate_payout_batch (id, brand, period, env, as_of, sender_batch_id, paypal_batch_id, status, item_count, total, skipped, error, created_by, created_via, sent_at, synced_at, created, updated)
                          VALUES (?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, NULL, ?, ?, NULL, NULL, NOW(), NOW())')
                ->execute([$bid, $brand, $period, $cfg['env'], $asOf, $sender, $plan['items'] === [] ? 'empty' : 'created', count($plan['items']), self::money($total),
                    json_encode($plan['skipped'], JSON_UNESCAPED_SLASHES), mb_substr((string)($opt['by'] ?? 'cron'), 0, 50), mb_substr((string)($opt['via'] ?? 'cli'), 0, 80)]);
            Dw::history($db, 'affiliate_payout_batch', $bid, 'INSERT');
            $commissions = [];
            foreach ($plan['items'] as $it) {
                $iid = Dw::randId();
                $db->prepare('INSERT INTO affiliate_payout_item (id, batch_id, affiliate_id, amount, receiver_email, sender_item_id, paypal_item_id, status, error, released_at, created, updated)
                              VALUES (?, ?, ?, ?, ?, ?, NULL, \'queued\', NULL, NULL, NOW(), NOW())')
                    ->execute([$iid, $bid, $it['affiliate_id'], self::money($it['cents']), $it['email'], substr($iid, 0, 40)]);
                Dw::history($db, 'affiliate_payout_item', $iid, 'INSERT');
                foreach ($it['ledger_ids'] as $lid) {
                    Dw::history($db, 'affiliate_ledger', $lid, 'UPDATE');
                    $db->prepare('UPDATE affiliate_ledger SET payout_item_id = ?, updated = NOW() WHERE id = ? AND payout_item_id IS NULL')->execute([$iid, $lid]);
                }
                foreach ($it['commission_ids'] as $cid) {
                    $commissions[$cid] = true;
                }
            }
            foreach (array_keys($commissions) as $cid) {
                self::refreshCommissionStatus($db, (string)$cid);
            }
            if ($own) {
                $db->commit();
            }
        } catch (PDOException $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            if ((string)$e->getCode() === '23000') {   // a concurrent run won the UNIQUE (brand, period, env) race
                $existing = self::batchFor($db, $brand, $period, $cfg['env']);
                return ['ok' => true, 'status' => 'already_run', 'dry_run' => false, 'period' => $period, 'batch' => $existing ? self::batchSummary($db, $existing['id']) : null];
            }
            error_log('affiliate payout run failed: ' . get_class($e));
            return ['ok' => false, 'http' => 500, 'error' => 'could not create the payout batch'];
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            error_log('affiliate payout run failed: ' . get_class($e));
            return ['ok' => false, 'http' => 500, 'error' => 'could not create the payout batch'];
        }
        if ($plan['items'] !== []) {
            self::send($db, $bid);
        }
        return ['ok' => true, 'status' => 'run', 'dry_run' => false, 'period' => $period, 'as_of' => $asOf, 'skipped' => $plan['skipped'],
            'batch' => self::batchSummary($db, $bid)];
    }

    private static function shiftMonth(string $period, int $n): string
    {
        return (new DateTimeImmutable($period . '-01'))->modify(($n >= 0 ? '+' : '') . $n . ' month')->format('Y-m');
    }

    private static function batchFor(PDO $db, string $brand, string $period, string $env): ?array
    {
        $q = $db->prepare('SELECT * FROM affiliate_payout_batch WHERE brand = ? AND period = ? AND env = ?');
        $q->execute([$brand, $period, $env]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    /** Payable balances per affiliate on this brand at $asOf, split into items to pay and skipped (carried forward). */
    private static function plan(PDO $db, string $brand, string $asOf, bool $lock = false): array
    {
        $q = $db->prepare("SELECT l.id, l.affiliate_id, l.commission_id, l.amount, a.status, a.country, a.payout_email
                             FROM affiliate_ledger l JOIN affiliate a ON a.affiliate_id = l.affiliate_id JOIN person p ON p.id = a.person_id
                            WHERE p.brand = ? AND l.status = 'active' AND l.payout_item_id IS NULL AND l.payable_at <= ?
                            ORDER BY l.affiliate_id, l.payable_at, l.id" . ($lock ? ' FOR UPDATE' : ''));
        $q->execute([$brand, $asOf]);
        $by = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $aid = (string)$r['affiliate_id'];
            $by[$aid] ??= ['affiliate_id' => $aid, 'cents' => 0, 'ledger_ids' => [], 'commission_ids' => [], 'status' => $r['status'], 'country' => $r['country'], 'email' => (string)$r['payout_email']];
            $by[$aid]['cents'] += self::cents($r['amount']);
            $by[$aid]['ledger_ids'][] = (string)$r['id'];
            if ($r['commission_id'] !== null) {
                $by[$aid]['commission_ids'][(string)$r['commission_id']] = (string)$r['commission_id'];
            }
        }
        $items = [];
        $skipped = [];
        foreach ($by as $aid => $b) {
            $reason = null;
            if ($b['status'] !== 'active') {
                $reason = 'affiliate_not_active';
            } elseif ($b['country'] !== DwAffiliate::PROGRAM_COUNTRY) {
                $reason = 'country_not_us';
            } elseif ($b['email'] === '') {
                $reason = 'no_payout_email';
            } elseif ($b['cents'] < self::MIN_PAYOUT_CENTS) {
                $reason = $b['cents'] < 0 ? 'negative_balance_carried_forward' : 'below_minimum_carried_forward';
            }
            if ($reason !== null) {
                $skipped[] = ['affiliate_id' => $aid, 'amount' => self::money($b['cents']), 'reason' => $reason];
                continue;
            }
            $items[] = ['affiliate_id' => $aid, 'amount' => self::money($b['cents']), 'cents' => $b['cents'], 'email' => $b['email'],
                'payout_email' => DwAffiliate::maskEmail($b['email']), 'ledger_ids' => $b['ledger_ids'], 'commission_ids' => array_values($b['commission_ids']),
                'entries' => count($b['ledger_ids'])];
        }
        $total = array_sum(array_map(fn($r) => $r['cents'], $items));
        return ['items' => $items, 'skipped' => $skipped, 'summary' => ['item_count' => count($items), 'total' => self::money($total), 'skipped_count' => count($skipped)]];
    }

    // ------------------------------------------------------------------ PayPal Payouts (sandbox, or live when switched on)

    /** @return array{0:int,1:?array} */
    private static function api(string $method, string $path, ?array $body): array
    {
        $env = self::assertEnv();   // before the test transport too, so the switch is covered by the tests
        if (self::$transport !== null) {
            return (self::$transport)($method, $path, $body);
        }
        $base = $env === 'live' ? self::LIVE_API : self::SANDBOX_API;
        $dir = (string)(self::storePaypal()['credentials_dir'] ?? '/var/lib/app/data/paypal');
        $raw = @file_get_contents($dir . '/default.json');
        $j = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($j) || empty($j['client_id']) || empty($j['client_secret'])) {
            throw new RuntimeException('PayPal credentials are not set up');
        }
        $ch = curl_init($base . '/v1/oauth2/token');
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_USERPWD => $j['client_id'] . ':' . $j['client_secret'], CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded']]);
        $tok = json_decode((string)curl_exec($ch), true);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        unset($j);
        if ($code !== 200 || !is_array($tok) || empty($tok['access_token'])) {
            error_log('affiliate payout: paypal token http ' . $code);
            throw new RuntimeException('PayPal sign-in failed');
        }
        $ch = curl_init($base . $path);
        $headers = ['Authorization: Bearer ' . $tok['access_token'], 'Content-Type: application/json', 'Accept: application/json'];
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
        }
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $out = is_string($resp) ? json_decode($resp, true) : null;
        if ($code < 200 || $code >= 300) {
            error_log('affiliate payout: paypal ' . $method . ' ' . preg_replace('/[A-Z0-9]{10,}/', 'X', $path) . ' http ' . $code); // never the body
        }
        return [$code, is_array($out) ? $out : null];
    }

    /** Send a created batch to PayPal (same sender_batch_id on every retry, so PayPal never pays it twice). */
    public static function send(PDO $db, string $batchId): void
    {
        $b = $db->prepare('SELECT * FROM affiliate_payout_batch WHERE id = ?');
        $b->execute([$batchId]);
        $batch = $b->fetch(PDO::FETCH_ASSOC);
        if (!is_array($batch) || !in_array($batch['status'], ['created', 'send_failed'], true)) {
            return;
        }
        $q = $db->prepare("SELECT id, amount, receiver_email, sender_item_id FROM affiliate_payout_item WHERE batch_id = ? AND status = 'queued' ORDER BY created, id");
        $q->execute([$batchId]);
        $items = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) ?: [] as $it) {
            $items[] = ['recipient_type' => 'EMAIL', 'amount' => ['value' => (string)$it['amount'], 'currency' => self::CURRENCY],
                'receiver' => (string)$it['receiver_email'], 'sender_item_id' => (string)$it['sender_item_id'],
                'note' => 'DW Alliance affiliate commission for ' . $batch['period'] . '. Thank you for referring clients.'];
        }
        $status = 'send_failed';
        $error = null;
        $ppId = null;
        try {
            [$code, $res] = self::api('POST', '/v1/payments/payouts', [
                'sender_batch_header' => ['sender_batch_id' => (string)$batch['sender_batch_id'], 'recipient_type' => 'EMAIL',
                    'email_subject' => 'You have a payout from DW Alliance', 'email_message' => 'Your DW Alliance affiliate commission for ' . $batch['period'] . '.'],
                'items' => $items,
            ]);
            if ($code === 201 || $code === 200) {
                $ppId = (string)($res['batch_header']['payout_batch_id'] ?? '');
                $status = strtoupper((string)($res['batch_header']['batch_status'] ?? 'PENDING')) ?: 'PENDING';
            } else {
                $name = (string)($res['name'] ?? ('http_' . $code));
                $error = mb_substr($name . (isset($res['message']) ? ': ' . $res['message'] : ''), 0, 255);
                $status = $name === 'SENDER_BATCH_ID_ALREADY_USED' || $name === 'USER_BUSINESS_ERROR' && str_contains((string)($res['message'] ?? ''), 'already') ? 'needs_review' : 'send_failed';
            }
        } catch (Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 255);
        }
        $own = self::begin($db);
        try {
            Dw::history($db, 'affiliate_payout_batch', $batchId, 'UPDATE');
            $db->prepare('UPDATE affiliate_payout_batch SET status = ?, paypal_batch_id = COALESCE(?, paypal_batch_id), error = ?, sent_at = IF(? IS NULL, sent_at, NOW()), updated = NOW() WHERE id = ?')
                ->execute([$status, $ppId ?: null, $error, $ppId ?: null, $batchId]);
            if ($ppId) {
                foreach (array_column($items, 'sender_item_id') as $sid) {
                    $iq = $db->prepare('SELECT id FROM affiliate_payout_item WHERE sender_item_id = ?');
                    $iq->execute([$sid]);
                    $iid = (string)$iq->fetchColumn();
                    Dw::history($db, 'affiliate_payout_item', $iid, 'UPDATE');
                    $db->prepare("UPDATE affiliate_payout_item SET status = 'PENDING', updated = NOW() WHERE id = ? AND status = 'queued'")->execute([$iid]);
                }
            }
            if ($own) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            error_log('affiliate payout: could not record the send result: ' . get_class($e));
        }
        if ($ppId) {
            self::sync($db, $batchId);
        }
    }

    /** Poll PayPal for a sent batch and apply item results (success, unclaimed, failed/returned = carry forward). */
    public static function sync(PDO $db, string $batchId): array
    {
        $b = $db->prepare('SELECT * FROM affiliate_payout_batch WHERE id = ?');
        $b->execute([$batchId]);
        $batch = $b->fetch(PDO::FETCH_ASSOC);
        if (!is_array($batch)) {
            return ['ok' => false, 'http' => 404, 'error' => 'payout batch not found'];
        }
        if ((string)$batch['paypal_batch_id'] === '') {
            return ['ok' => true, 'status' => (string)$batch['status'], 'note' => 'not sent to PayPal yet'];
        }
        try {
            [$code, $res] = self::api('GET', '/v1/payments/payouts/' . rawurlencode((string)$batch['paypal_batch_id']) . '?page_size=1000', null);
        } catch (Throwable $e) {
            return ['ok' => false, 'http' => 502, 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
        if ($code !== 200 || !is_array($res)) {
            return ['ok' => false, 'http' => 502, 'error' => 'PayPal did not answer the status check (http ' . $code . ')'];
        }
        $bstatus = strtoupper((string)($res['batch_header']['batch_status'] ?? $batch['status']));
        $commissions = [];
        $own = self::begin($db);
        try {
            $seen = [];
            foreach ($res['items'] ?? [] as $pi) {
                $sid = (string)($pi['payout_item']['sender_item_id'] ?? '');
                $q = $db->prepare('SELECT * FROM affiliate_payout_item WHERE batch_id = ? AND sender_item_id = ? FOR UPDATE');
                $q->execute([$batchId, $sid]);
                $it = $q->fetch(PDO::FETCH_ASSOC);
                if (!is_array($it)) {
                    continue;
                }
                $seen[(string)$it['id']] = true;
                $st = strtoupper((string)($pi['transaction_status'] ?? 'PENDING'));
                $err = isset($pi['errors']) ? mb_substr((string)($pi['errors']['name'] ?? '') . ' ' . (string)($pi['errors']['message'] ?? ''), 0, 255) : null;
                $commissions += self::applyItem($db, $it, $st, (string)($pi['payout_item_id'] ?? ''), $err);
            }
            if ($bstatus === 'DENIED') {
                $q = $db->prepare('SELECT * FROM affiliate_payout_item WHERE batch_id = ? FOR UPDATE');
                $q->execute([$batchId]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) ?: [] as $it) {
                    if (!isset($seen[(string)$it['id']])) {
                        $commissions += self::applyItem($db, $it, 'DENIED', '', 'batch denied by PayPal');
                    }
                }
            }
            foreach (array_keys($commissions) as $cid) {
                self::refreshCommissionStatus($db, (string)$cid);
            }
            Dw::history($db, 'affiliate_payout_batch', $batchId, 'UPDATE');
            $db->prepare('UPDATE affiliate_payout_batch SET status = ?, synced_at = NOW(), updated = NOW() WHERE id = ?')->execute([mb_substr($bstatus, 0, 20), $batchId]);
            if ($own) {
                $db->commit();
            }
        } catch (Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            error_log('affiliate payout sync failed: ' . get_class($e));
            return ['ok' => false, 'http' => 500, 'error' => 'could not record the PayPal status'];
        }
        return ['ok' => true, 'status' => 'synced', 'batch' => self::batchSummary($db, $batchId)];
    }

    /** @return array<string,bool> commission ids touched */
    private static function applyItem(PDO $db, array $it, string $status, string $ppItemId, ?string $err): array
    {
        $touched = [];
        $changed = $status !== (string)$it['status'] || ($ppItemId !== '' && $ppItemId !== (string)$it['paypal_item_id']);
        $release = in_array($status, self::RELEASE_STATUSES, true) && $it['released_at'] === null;
        if (!$changed && !$release) {
            return $touched;
        }
        $lq = $db->prepare('SELECT id, commission_id FROM affiliate_ledger WHERE payout_item_id = ? FOR UPDATE');
        $lq->execute([$it['id']]);
        $ledger = $lq->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($ledger as $l) {
            if ($l['commission_id'] !== null) {
                $touched[(string)$l['commission_id']] = true;
            }
        }
        if ($release) {
            foreach ($ledger as $l) {
                Dw::history($db, 'affiliate_ledger', (string)$l['id'], 'UPDATE');
                $db->prepare('UPDATE affiliate_ledger SET payout_item_id = NULL, note = ?, updated = NOW() WHERE id = ?')
                    ->execute(['payout ' . strtolower($status) . ': carried forward', $l['id']]);
            }
        }
        Dw::history($db, 'affiliate_payout_item', (string)$it['id'], 'UPDATE');
        $db->prepare('UPDATE affiliate_payout_item SET status = ?, paypal_item_id = COALESCE(NULLIF(?, \'\'), paypal_item_id), error = ?, released_at = IF(?, NOW(), released_at), updated = NOW() WHERE id = ?')
            ->execute([mb_substr($status, 0, 20), $ppItemId, $err, $release ? 1 : 0, $it['id']]);
        return $touched;
    }

    /** Sync every sent batch that is not final yet (cron). */
    public static function syncOpen(PDO $db, ?string $brand = null): array
    {
        $sql = "SELECT DISTINCT b.id FROM affiliate_payout_batch b LEFT JOIN affiliate_payout_item i ON i.batch_id = b.id
                 WHERE b.paypal_batch_id IS NOT NULL AND (b.status IN ('PENDING','PROCESSING','NEW') OR i.status IN ('PENDING','UNCLAIMED','ONHOLD','NEW'))";
        $args = [];
        if ($brand !== null) {
            $sql .= ' AND b.brand = ?';
            $args[] = $brand;
        }
        $q = $db->prepare($sql);
        $q->execute($args);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $r = self::sync($db, (string)$id);
            $out[] = ['batch_id' => (string)$id, 'ok' => !empty($r['ok']), 'status' => $r['batch']['status'] ?? ($r['error'] ?? '')];
        }
        return $out;
    }

    /** PayPal webhook nudge: never trusts the body, only looks up our batch by PayPal id and re-polls PayPal. */
    public static function onWebhook(PDO $db, array $event): array
    {
        $r = $event['resource'] ?? [];
        $pp = (string)($r['payout_batch_id'] ?? ($r['batch_header']['payout_batch_id'] ?? ''));
        if ($pp === '' || !preg_match('/^[A-Z0-9]{6,40}$/', $pp)) {
            return ['ok' => true, 'status' => 'ignored'];
        }
        $q = $db->prepare('SELECT id FROM affiliate_payout_batch WHERE paypal_batch_id = ?');
        $q->execute([$pp]);
        $id = $q->fetchColumn();
        if (!is_string($id)) {
            return ['ok' => true, 'status' => 'ignored'];
        }
        $s = self::sync($db, $id);
        return ['ok' => true, 'status' => !empty($s['ok']) ? 'synced' : 'sync_failed'];
    }

    // ------------------------------------------------------------------ reports

    public static function batchSummary(PDO $db, string $batchId): ?array
    {
        $q = $db->prepare('SELECT id, period, env, as_of, paypal_batch_id, status, item_count, total, error, created_by, created_via, sent_at, synced_at, created FROM affiliate_payout_batch WHERE id = ?');
        $q->execute([$batchId]);
        $b = $q->fetch(PDO::FETCH_ASSOC);
        if (!is_array($b)) {
            return null;
        }
        $i = $db->prepare('SELECT id, affiliate_id, amount, receiver_email, paypal_item_id, status, error, released_at FROM affiliate_payout_item WHERE batch_id = ? ORDER BY created, id');
        $i->execute([$batchId]);
        $items = [];
        foreach ($i->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $items[] = ['item_id' => (string)$r['id'], 'affiliate_id' => (string)$r['affiliate_id'], 'amount' => (string)$r['amount'],
                'payout_email' => DwAffiliate::maskEmail((string)$r['receiver_email']), 'paypal_item_id' => $r['paypal_item_id'],
                'status' => (string)$r['status'], 'error' => $r['error'], 'carried_forward' => $r['released_at'] !== null];
        }
        return ['batch_id' => (string)$b['id'], 'period' => (string)$b['period'], 'env' => (string)$b['env'], 'as_of' => (string)$b['as_of'],
            'paypal_batch_id' => $b['paypal_batch_id'], 'status' => (string)$b['status'], 'item_count' => (int)$b['item_count'], 'total' => (string)$b['total'],
            'error' => $b['error'], 'created_by' => (string)$b['created_by'], 'created_via' => (string)$b['created_via'], 'sent_at' => $b['sent_at'],
            'synced_at' => $b['synced_at'], 'created' => (string)$b['created'], 'items' => $items];
    }

    public static function listBatches(PDO $db, string $brand, int $limit = 12): array
    {
        $limit = max(1, min(60, $limit));
        $q = $db->prepare("SELECT id FROM affiliate_payout_batch WHERE brand = ? ORDER BY period DESC, created DESC LIMIT $limit");
        $q->execute([$brand]);
        return ['ok' => true, 'batches' => array_values(array_filter(array_map(fn($id) => self::batchSummary($db, (string)$id), $q->fetchAll(PDO::FETCH_COLUMN) ?: [])))];
    }

    /** Brands that have affiliate commissions or ledger rows (for the cron: --all). */
    public static function brandsWithLedger(PDO $db): array
    {
        return $db->query('SELECT DISTINCT p.brand FROM affiliate_commission c JOIN affiliate a ON a.affiliate_id = c.affiliate_id JOIN person p ON p.id = a.person_id
                           UNION SELECT DISTINCT p.brand FROM affiliate_ledger l JOIN affiliate a ON a.affiliate_id = l.affiliate_id JOIN person p ON p.id = a.person_id')
            ->fetchAll(PDO::FETCH_COLUMN) ?: [];
    }
}
