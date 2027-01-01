<?php
declare(strict_types=1);
// Native multi-tenant /newsletter/ module (2026-12-24, multi-newsletter v2).
// Modelled on /store/restock/ (DwRestock.php) and /email_relay/ (DwEmailRelay.php).
//
// Public (no-login, host-resolved to brand):
//   POST /newsletter/ { action: "subscribe", email, name?, newsletter_id? | slug? | newsletter?, source?, website? (spam-trap) }
//   GET  /newsletter/?confirm=<token>   shows the 1-click "Confirm my subscription" page with a self-hosted
//                                       CAPTCHA (scanner-safe: GET never changes state). Repeat visits after
//                                       confirming show "Already confirmed" (confirm_token is kept on confirm).
//   POST /newsletter/ confirm=<token> + captcha_challenge + captcha_answer   (form button, ?confirm=<token>,
//                                       or JSON { action: "confirm", token, captcha_challenge, captcha_answer })
//   GET  /newsletter/?unsubscribe=<token>   shows the 1-click "Unsubscribe" page (no CAPTCHA; scanner-safe:
//                                       GET/HEAD never change state). Already unsubscribed shows "Already unsubscribed".
//   POST /newsletter/ unsubscribe=<token>   (form button), POST /newsletter/?unsubscribe=<token> (incl. RFC 8058
//                                       List-Unsubscribe=One-Click), or JSON { action: "unsubscribe", token } / { unsubscribe }
//   Unsubscribe responses send Cache-Control: no-store and X-Robots-Tag: noindex, nofollow.
//
// Staff (session + brand + SUPER_ADMIN or NEWSLETTER/EMAIL_RELAY right):
//   Newsletter CRUD:
//     create_newsletter | list_newsletters | update_newsletter | delete_newsletter
//   Subscribers & Sends (accept optional newsletter_id | slug | newsletter; default to brand's primary active newsletter):
//     list | stats | campaigns | add | unsubscribe | mark_bounced | delete | send

require_once '/var/www/html/lib/Dw.php';
require_once '/var/www/html/lib/DwDomain.php';
require_once '/var/www/html/lib/DwEmailRelay.php';

final class DwNewsletter
{
    private const MAX_BATCH = 200;
    private const DEFAULT_BATCH = 50;
    private const CONFIRM_TTL_DAYS = 7;

    private static PDO $db;
    private static ?string $brand = null;
    private static ?array $staff = null;

    public static function route(): void
    {
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        self::$db = Dw::pdo();

        if ($method === 'GET' || ($method === 'HEAD' && (isset($_GET['confirm']) || isset($_GET['unsubscribe'])))) {
            self::routeGet();
            return;
        }
        if ($method !== 'POST') {
            self::out(405, ['ok' => false, 'error' => 'method not allowed']);
        }

        // Public unsubscribe by token (never a staff call):
        //   - RFC 8058 One-Click: POST /newsletter/?unsubscribe=<token> with body List-Unsubscribe=One-Click
        //   - any other POST /newsletter/?unsubscribe=<token>
        //   - the "Unsubscribe" button form: POST /newsletter/ with unsubscribe=<token>
        //   - JSON { action: "unsubscribe", token } or { unsubscribe: "<token>" } (no session)
        $unsubQueryPresent = isset($_GET['unsubscribe']);
        $unsubQuery = self::tokenParam($_GET['unsubscribe'] ?? null);
        $oneClick = $unsubQueryPresent && (
            (string)($_POST['List-Unsubscribe'] ?? '') === 'One-Click'
            || self::rawBodyIsOneClick()
        );
        if ($unsubQueryPresent && ($oneClick || !isset($_POST['action']))) {
            $ctype = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
            $asJson = $oneClick || str_contains($ctype, 'application/json') || self::wantsJson();
            if ($unsubQuery === null) {
                self::unsubInvalid($asJson);
            }
            self::publicUnsubscribe($unsubQuery, 'one_click', $asJson);
            return;
        }

        $in = self::readBody();
        $action = strtolower(trim((string)(is_string($in['action'] ?? null) ? $in['action'] : '')));

        // Confirmation submission: the "Confirm my subscription" form (confirm=<token>),
        // POST /newsletter/?confirm=<token>, or JSON { action: "confirm", token } / { confirm: "<token>" }.
        $confirmQuery = self::tokenParam($_GET['confirm'] ?? null);
        $isConfirmPost = $action === 'confirm'
            || (($action === '') && (isset($in['confirm']) || isset($_GET['confirm']) || isset($in['captcha_challenge'])));
        if ($isConfirmPost && $unsubQuery === null) {
            $rawTok = $action === 'confirm'
                ? ($in['token'] ?? ($in['confirm'] ?? ($_GET['confirm'] ?? null)))
                : ($in['confirm'] ?? ($_GET['confirm'] ?? null));
            $tok = self::tokenParam($rawTok);
            $ctype = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
            $asJson = str_contains($ctype, 'application/json') || self::wantsJson();
            if ($tok === null) {
                if ($asJson) {
                    self::out(400, ['ok' => false, 'error' => 'a valid confirm token is required']);
                }
                self::confirmHeaders();
                self::htmlPage(400, 'Invalid link', 'This link is not valid or has been cut off. Please check your email and try again.');
            }
            self::publicConfirmSubmit($tok, $in, $asJson);
            return;
        }

        $ctype = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
        $bodyJson = str_contains($ctype, 'application/json');

        // Form button (unsubscribe=<token> in the body) or JSON { unsubscribe: "<token>" } without an action.
        if ($action === '' && isset($in['unsubscribe']) && !isset($in['session'])) {
            $asJson = $bodyJson || self::wantsJson();
            $tok = self::tokenParam($in['unsubscribe']);
            if ($tok === null) {
                self::unsubInvalid($asJson);
            }
            self::publicUnsubscribe($tok, 'clicked', $asJson);
            return;
        }

        if ($action === '') {
            self::help();
            return;
        }

        // Public actions
        if ($action === 'subscribe') {
            self::publicSubscribe($in);
            return;
        }
        if ($action === 'unsubscribe' && !isset($in['session']) && !isset($_COOKIE['session']) && (isset($in['token']) || isset($in['unsubscribe']))) {
            $tok = self::tokenParam($in['token'] ?? ($in['unsubscribe'] ?? null));
            if ($tok === null) {
                self::unsubInvalid(true);
            }
            self::publicUnsubscribe($tok, 'clicked', true);
            return;
        }

        // Staff actions
        $staffRights = [
            'create_newsletter' => 'CREATE',
            'list_newsletters'  => 'READ',
            'update_newsletter' => 'UPDATE',
            'delete_newsletter' => 'DELETE',
            'list'              => 'READ',
            'stats'             => 'READ',
            'campaigns'         => 'READ',
            'add'               => 'CREATE',
            'unsubscribe'       => 'UPDATE',
            'mark_bounced'      => 'UPDATE',
            'delete'            => 'DELETE',
            'send'              => 'CREATE',
        ];
        if (!isset($staffRights[$action])) {
            self::out(400, [
                'ok' => false,
                'error' => 'action must be one of subscribe, confirm, unsubscribe, create_newsletter, list_newsletters, update_newsletter, delete_newsletter, list, stats, campaigns, add, mark_bounced, delete, send',
            ]);
        }

        self::authStaff($in, $staffRights[$action]);

        switch ($action) {
            case 'create_newsletter':
                self::staffCreateNewsletter($in);
                return;
            case 'list_newsletters':
                self::staffListNewsletters($in);
                return;
            case 'update_newsletter':
                self::staffUpdateNewsletter($in);
                return;
            case 'delete_newsletter':
                self::staffDeleteNewsletter($in);
                return;
            case 'list':
                self::staffList($in);
                return;
            case 'stats':
                self::staffStats($in);
                return;
            case 'campaigns':
                self::staffCampaigns($in);
                return;
            case 'add':
                self::staffAdd($in);
                return;
            case 'unsubscribe':
                self::staffUnsubscribe($in);
                return;
            case 'mark_bounced':
                self::staffMarkBounced($in);
                return;
            case 'delete':
                self::staffDelete($in);
                return;
            case 'send':
                self::staffSend($in);
                return;
        }
    }

    private static function routeGet(): void
    {
        $wantsJson = self::wantsJson();
        $confirm = self::tokenParam($_GET['confirm'] ?? null);
        if ($confirm !== null) {
            self::publicConfirmView($confirm, $wantsJson);
            return;
        }
        if (isset($_GET['confirm'])) {
            if ($wantsJson) {
                self::out(400, ['ok' => false, 'error' => 'invalid token']);
            }
            self::htmlPage(400, 'Invalid link', 'This link is not valid or has been cut off. Please check your email and try again.');
            return;
        }
        if (isset($_GET['unsubscribe'])) {
            $unsub = self::tokenParam($_GET['unsubscribe']);
            if ($unsub === null) {
                self::unsubInvalid($wantsJson);
            }
            self::publicUnsubscribeView($unsub, $wantsJson);
            return;
        }
        self::help();
    }

    // ------------------------------------------------------------------ Newsletter CRUD (Staff)

    private static function staffCreateNewsletter(array $in): void
    {
        $brand = (string)self::$brand;
        $name = self::cleanText($in['name'] ?? null, 120);
        if ($name === null) {
            self::out(400, ['ok' => false, 'error' => 'name is required (max 120 chars)']);
        }

        if (isset($in['slug']) && trim((string)$in['slug']) !== '') {
            $slug = self::validateSlug((string)$in['slug']);
            if ($slug === null) {
                self::out(400, ['ok' => false, 'error' => 'slug must be 1-80 lowercase letters, digits, or hyphens']);
            }
        } else {
            $slug = self::slugify($name);
        }

        $description = self::cleanLongText($in['description'] ?? null, 2000);

        $fromEmail = null;
        if (isset($in['from_email']) && trim((string)$in['from_email']) !== '') {
            $fromEmail = self::cleanEmail($in['from_email']);
            if ($fromEmail === null) {
                self::out(400, ['ok' => false, 'error' => 'from_email must be a valid email address']);
            }
        }

        $relayId = null;
        if (isset($in['relay_id']) && trim((string)$in['relay_id']) !== '') {
            $relayId = self::cleanText($in['relay_id'], 50);
            if ($relayId === null || !self::relayExistsForBrand($brand, $relayId)) {
                self::out(400, ['ok' => false, 'error' => 'relay_id was not found for this brand']);
            }
        }

        $chk = self::$db->prepare('SELECT id FROM newsletters WHERE brand = ? AND slug = ? LIMIT 1');
        $chk->execute([$brand, $slug]);
        if ($chk->fetchColumn()) {
            self::out(409, ['ok' => false, 'error' => 'a newsletter with this slug already exists for this brand']);
        }

        $hasActiveQ = self::$db->prepare("SELECT COUNT(*) FROM newsletters WHERE brand = ? AND status = 'active'");
        $hasActiveQ->execute([$brand]);
        $hasActive = ((int)$hasActiveQ->fetchColumn()) > 0;
        $isDefault = array_key_exists('is_default', $in) ? self::toBool($in['is_default']) : !$hasActive;
        if (!$hasActive) {
            $isDefault = true;
        }

        $id = Dw::randId();
        $now = self::now();

        self::$db->beginTransaction();
        try {
            if ($isDefault) {
                self::$db->prepare("UPDATE newsletters SET is_default = 'NO' WHERE brand = ?")->execute([$brand]);
            }
            $ins = self::$db->prepare(
                'INSERT INTO newsletters (id, brand, slug, name, description, from_email, relay_id, is_default, status, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $id, $brand, $slug, $name, $description, $fromEmail, $relayId,
                $isDefault ? 'YES' : 'NO', 'active', $now, $now,
            ]);
            self::$db->commit();
        } catch (Throwable $e) {
            if (self::$db->inTransaction()) {
                self::$db->rollBack();
            }
            error_log('newsletter create error: ' . $e->getMessage());
            self::out(500, ['ok' => false, 'error' => 'could not create newsletter']);
        }

        $row = self::fetchNewsletterById($brand, $id);
        self::out(200, [
            'ok' => true,
            'newsletter' => self::formatNewsletter($row, ['pending' => 0, 'confirmed' => 0, 'unsubscribed' => 0, 'bounced' => 0, 'total' => 0]),
        ]);
    }

    private static function staffListNewsletters(array $in): void
    {
        $brand = (string)self::$brand;
        $status = strtolower(trim((string)($in['status'] ?? 'all')));
        if (!in_array($status, ['all', 'active', 'archived'], true)) {
            self::out(400, ['ok' => false, 'error' => 'status must be one of all, active, archived']);
        }

        $where = 'brand = ?';
        $args = [$brand];
        if ($status !== 'all') {
            $where .= ' AND status = ?';
            $args[] = $status;
        }

        $q = self::$db->prepare(
            "SELECT * FROM newsletters WHERE {$where} ORDER BY is_default = 'YES' DESC, status = 'active' DESC, created_at ASC, id ASC"
        );
        $q->execute($args);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);

        // Fetch subscriber counts per newsletter in one query
        $countsByNl = [];
        $cq = self::$db->prepare('SELECT newsletter_id, status, COUNT(*) AS n FROM newsletter_subscribers WHERE brand = ? GROUP BY newsletter_id, status');
        $cq->execute([$brand]);
        foreach ($cq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $nid = (string)$r['newsletter_id'];
            if (!isset($countsByNl[$nid])) {
                $countsByNl[$nid] = ['pending' => 0, 'confirmed' => 0, 'unsubscribed' => 0, 'bounced' => 0, 'total' => 0];
            }
            $st = (string)$r['status'];
            $n = (int)$r['n'];
            if (array_key_exists($st, $countsByNl[$nid])) {
                $countsByNl[$nid][$st] = $n;
            }
            $countsByNl[$nid]['total'] += $n;
        }

        $out = [];
        foreach ($rows as $row) {
            $nid = (string)$row['id'];
            $cnt = $countsByNl[$nid] ?? ['pending' => 0, 'confirmed' => 0, 'unsubscribed' => 0, 'bounced' => 0, 'total' => 0];
            $out[] = self::formatNewsletter($row, $cnt);
        }

        self::out(200, ['ok' => true, 'newsletters' => $out]);
    }

    private static function staffUpdateNewsletter(array $in): void
    {
        $brand = (string)self::$brand;
        $target = self::findNewsletterForCrud($brand, $in);

        $sets = [];
        $args = [];

        if (array_key_exists('name', $in)) {
            $name = self::cleanText($in['name'], 120);
            if ($name === null) {
                self::out(400, ['ok' => false, 'error' => 'name cannot be empty (max 120 chars)']);
            }
            $sets[] = 'name = ?';
            $args[] = $name;
        }

        $requestedNewSlug = null;
        if (array_key_exists('new_slug', $in)) {
            $requestedNewSlug = (string)$in['new_slug'];
        } elseif ((isset($in['newsletter_id']) || isset($in['id'])) && array_key_exists('slug', $in)) {
            $requestedNewSlug = (string)$in['slug'];
        }
        if ($requestedNewSlug !== null) {
            $newSlug = self::validateSlug($requestedNewSlug);
            if ($newSlug === null) {
                self::out(400, ['ok' => false, 'error' => 'slug must be 1-80 lowercase letters, digits, or hyphens']);
            }
            if ($newSlug !== (string)$target['slug']) {
                $chk = self::$db->prepare('SELECT id FROM newsletters WHERE brand = ? AND slug = ? AND id <> ? LIMIT 1');
                $chk->execute([$brand, $newSlug, $target['id']]);
                if ($chk->fetchColumn()) {
                    self::out(409, ['ok' => false, 'error' => 'a newsletter with this slug already exists for this brand']);
                }
                $sets[] = 'slug = ?';
                $args[] = $newSlug;
            }
        }

        if (array_key_exists('description', $in)) {
            $sets[] = 'description = ?';
            $args[] = self::cleanLongText($in['description'], 2000);
        }

        if (array_key_exists('from_email', $in)) {
            $raw = trim((string)($in['from_email'] ?? ''));
            if ($raw === '') {
                $sets[] = 'from_email = NULL';
            } else {
                $fe = self::cleanEmail($raw);
                if ($fe === null) {
                    self::out(400, ['ok' => false, 'error' => 'from_email must be a valid email address']);
                }
                $sets[] = 'from_email = ?';
                $args[] = $fe;
            }
        }

        if (array_key_exists('relay_id', $in)) {
            $raw = trim((string)($in['relay_id'] ?? ''));
            if ($raw === '') {
                $sets[] = 'relay_id = NULL';
            } else {
                $rid = self::cleanText($raw, 50);
                if ($rid === null || !self::relayExistsForBrand($brand, $rid)) {
                    self::out(400, ['ok' => false, 'error' => 'relay_id was not found for this brand']);
                }
                $sets[] = 'relay_id = ?';
                $args[] = $rid;
            }
        }

        $newStatus = (string)$target['status'];
        if (array_key_exists('status', $in)) {
            $st = strtolower(trim((string)$in['status']));
            if (!in_array($st, ['active', 'archived'], true)) {
                self::out(400, ['ok' => false, 'error' => 'status must be active or archived']);
            }
            $newStatus = $st;
            $sets[] = 'status = ?';
            $args[] = $st;
        }

        $setDefaultTrue = false;
        $setDefaultFalse = false;
        if (array_key_exists('is_default', $in)) {
            if (self::toBool($in['is_default'])) {
                if ($newStatus !== 'active') {
                    self::out(400, ['ok' => false, 'error' => 'an archived newsletter cannot be set as default']);
                }
                $setDefaultTrue = true;
                $sets[] = "is_default = 'YES'";
            } else {
                $setDefaultFalse = true;
                $sets[] = "is_default = 'NO'";
            }
        } elseif ($newStatus === 'archived' && $target['is_default'] === 'YES') {
            $setDefaultFalse = true;
            $sets[] = "is_default = 'NO'";
        }

        if (!$sets) {
            self::out(200, ['ok' => true, 'newsletter' => self::formatNewsletter($target, self::statusCounts($brand, (string)$target['id']))]);
        }

        $now = self::now();
        $sets[] = 'updated_at = ?';
        $args[] = $now;
        $args[] = $target['id'];
        $args[] = $brand;

        self::$db->beginTransaction();
        try {
            if ($setDefaultTrue) {
                self::$db->prepare("UPDATE newsletters SET is_default = 'NO' WHERE brand = ? AND id <> ?")->execute([$brand, $target['id']]);
            }
            $sql = 'UPDATE newsletters SET ' . implode(', ', $sets) . ' WHERE id = ? AND brand = ?';
            self::$db->prepare($sql)->execute($args);
            if ($setDefaultFalse && $target['is_default'] === 'YES') {
                self::promoteDefaultNewsletter($brand, (string)$target['id']);
            }
            self::$db->commit();
        } catch (Throwable $e) {
            if (self::$db->inTransaction()) {
                self::$db->rollBack();
            }
            error_log('newsletter update error: ' . $e->getMessage());
            self::out(500, ['ok' => false, 'error' => 'could not update newsletter']);
        }

        $updated = self::fetchNewsletterById($brand, (string)$target['id']);
        self::out(200, [
            'ok' => true,
            'newsletter' => self::formatNewsletter($updated, self::statusCounts($brand, (string)$target['id'])),
        ]);
    }

    private static function staffDeleteNewsletter(array $in): void
    {
        $brand = (string)self::$brand;
        $target = self::findNewsletterForCrud($brand, $in);
        $hard = self::toBool($in['hard'] ?? false);
        $nid = (string)$target['id'];

        if ($hard) {
            $sq = self::$db->prepare('SELECT COUNT(*) FROM newsletter_subscribers WHERE brand = ? AND newsletter_id = ?');
            $sq->execute([$brand, $nid]);
            $subCount = (int)$sq->fetchColumn();

            $cq = self::$db->prepare('SELECT COUNT(*) FROM newsletter_campaigns WHERE brand = ? AND newsletter_id = ?');
            $cq->execute([$brand, $nid]);
            $campCount = (int)$cq->fetchColumn();

            if ($subCount > 0 || $campCount > 0) {
                self::out(409, [
                    'ok' => false,
                    'error' => 'newsletter has existing subscribers or campaigns; archive it instead (omit hard: true) or remove them first',
                    'subscriber_count' => $subCount,
                    'campaign_count' => $campCount,
                ]);
            }

            self::$db->beginTransaction();
            try {
                self::$db->prepare('DELETE FROM newsletters WHERE id = ? AND brand = ?')->execute([$nid, $brand]);
                if ($target['is_default'] === 'YES') {
                    self::promoteDefaultNewsletter($brand, $nid);
                }
                self::$db->commit();
            } catch (Throwable $e) {
                if (self::$db->inTransaction()) {
                    self::$db->rollBack();
                }
                self::out(500, ['ok' => false, 'error' => 'could not delete newsletter']);
            }

            self::out(200, [
                'ok' => true,
                'deleted' => true,
                'archived' => false,
                'id' => $nid,
                'slug' => $target['slug'],
            ]);
        }

        // Soft delete -> archive
        $now = self::now();
        self::$db->beginTransaction();
        try {
            self::$db->prepare("UPDATE newsletters SET status = 'archived', is_default = 'NO', updated_at = ? WHERE id = ? AND brand = ?")
                ->execute([$now, $nid, $brand]);
            if ($target['is_default'] === 'YES') {
                self::promoteDefaultNewsletter($brand, $nid);
            }
            self::$db->commit();
        } catch (Throwable $e) {
            if (self::$db->inTransaction()) {
                self::$db->rollBack();
            }
            self::out(500, ['ok' => false, 'error' => 'could not archive newsletter']);
        }

        $updated = self::fetchNewsletterById($brand, $nid);
        self::out(200, [
            'ok' => true,
            'archived' => true,
            'deleted' => false,
            'newsletter' => self::formatNewsletter($updated, self::statusCounts($brand, $nid)),
        ]);
    }

    // ------------------------------------------------------------------ Public actions

    private static function publicSubscribe(array $in): void
    {
        [$brand, $host] = self::resolvePublicBrand($in);

        // Spam-trap / honeypot fields: bots fill hidden fields; return generic 200 without storing or emailing.
        foreach (['website', 'company_url', 'hp'] as $trap) {
            if (isset($in[$trap]) && trim((string)$in[$trap]) !== '') {
                self::out(200, [
                    'ok' => true,
                    'status' => 'pending',
                    'message' => 'Please check your email to confirm your subscription.',
                ]);
            }
        }

        $email = self::cleanEmail($in['email'] ?? null);
        if ($email === null) {
            self::out(400, ['ok' => false, 'error' => 'enter a valid email address']);
        }

        $nl = self::resolveNewsletterForBrand($brand, $in, true, true);
        $newsletterId = (string)$nl['id'];
        $nlName = (string)$nl['name'];

        $name = self::cleanText($in['name'] ?? null, 120);
        $source = self::cleanText($in['source'] ?? null, 80);
        $ip = self::clientIp();

        $limited = self::rateLimited($brand, $email, $ip);
        if ($limited !== null) {
            self::out(429, ['ok' => false, 'error' => $limited, 'retry_after' => 60]);
        }

        $now = self::now();
        $expires = gmdate('Y-m-d H:i:s', time() + self::CONFIRM_TTL_DAYS * 86400);

        self::$db->beginTransaction();
        try {
            $q = self::$db->prepare('SELECT * FROM newsletter_subscribers WHERE brand = ? AND newsletter_id = ? AND email = ? FOR UPDATE');
            $q->execute([$brand, $newsletterId, $email]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;

            if ($row && $row['status'] === 'confirmed') {
                self::$db->commit();
                self::out(200, [
                    'ok' => true,
                    'status' => 'confirmed',
                    'already_confirmed' => true,
                    'newsletter_id' => $newsletterId,
                    'newsletter_slug' => $nl['slug'],
                    'newsletter_name' => $nlName,
                    'message' => 'You are already subscribed to ' . $nlName . '.',
                ]);
            }

            $confirmToken = self::newToken();
            if ($row) {
                $subId = (string)$row['id'];
                $unsubToken = (string)$row['unsub_token'];
                if ($unsubToken === '') {
                    $unsubToken = self::newToken();
                }
                $upd = self::$db->prepare(
                    'UPDATE newsletter_subscribers
                        SET name = COALESCE(?, name),
                            status = ?,
                            confirm_token = ?,
                            confirm_expires_at = ?,
                            unsub_token = ?,
                            signup_host = ?,
                            signup_ip = ?,
                            source = COALESCE(?, source),
                            unsubscribed_at = NULL,
                            unsubscribe_reason = NULL,
                            bounced_at = NULL,
                            bounce_reason = NULL,
                            updated_at = ?
                      WHERE id = ?'
                );
                $upd->execute([$name, 'pending', $confirmToken, $expires, $unsubToken, $host, $ip, $source, $now, $subId]);
            } else {
                $subId = Dw::randId();
                $unsubToken = self::newToken();
                $ins = self::$db->prepare(
                    'INSERT INTO newsletter_subscribers
                        (id, brand, newsletter_id, email, name, status, confirm_token, confirm_expires_at, unsub_token, signup_host, signup_ip, source, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $ins->execute([$subId, $brand, $newsletterId, $email, $name, 'pending', $confirmToken, $expires, $unsubToken, $host, $ip, $source, $now, $now]);
            }

            self::logEvent($brand, $newsletterId, $subId, 'subscribe', $ip, $source ?? $host);
            self::$db->commit();
        } catch (Throwable $e) {
            if (self::$db->inTransaction()) {
                self::$db->rollBack();
            }
            error_log('newsletter subscribe db error: ' . $e->getMessage());
            self::out(500, ['ok' => false, 'error' => 'could not save subscription']);
        }

        // Send double opt-in confirmation email via newsletter/brand /email_relay/ (or staging outbox).
        $confirmUrl = 'https://' . $host . '/newsletter/?confirm=' . $confirmToken;
        $unsubUrl = 'https://' . $host . '/newsletter/?unsubscribe=' . $unsubToken;
        $siteTitle = self::siteTitle($host);
        $subject = 'Confirm your subscription to ' . $nlName;
        $text = "Thanks for signing up for {$nlName} ({$siteTitle}).

"
            . "Please confirm your email address by clicking this link (valid for " . self::CONFIRM_TTL_DAYS . " days):
"
            . $confirmUrl . "

"
            . "If you did not request this, you can safely ignore this email.

"
            . "Unsubscribe: {$unsubUrl}
";
        $safeNlName = htmlspecialchars($nlName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeTitle = htmlspecialchars($siteTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeConfirm = htmlspecialchars($confirmUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $safeUnsub = htmlspecialchars($unsubUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!doctype html><html><body style="font-family:system-ui,-apple-system,sans-serif;line-height:1.6;color:#24332e;max-width:560px;margin:24px auto;padding:0 16px">'
            . '<h2 style="margin-bottom:8px">Confirm your subscription</h2>'
            . '<p>Thanks for signing up for <strong>' . $safeNlName . '</strong> (' . $safeTitle . ').</p>'
            . '<p style="margin:24px 0"><a href="' . $safeConfirm . '" style="display:inline-block;background:#2f5a48;color:#fff;text-decoration:none;padding:12px 24px;border-radius:999px;font-weight:600">Confirm subscription</a></p>'
            . '<p style="font-size:13px;color:#5f7f6e">Or paste this link into your browser:<br>' . $safeConfirm . '</p>'
            . '<p style="font-size:13px;color:#5f7f6e">If you did not ask to subscribe, you can ignore this message. <a href="' . $safeUnsub . '">Unsubscribe</a></p>'
            . '</body></html>';

        $relay = self::pickRelay($brand, !empty($nl['relay_id']) ? (string)$nl['relay_id'] : null, null, false);
        try {
            self::deliverForBrand($brand, $relay, [
                'to' => $email,
                'from_email' => !empty($nl['from_email']) ? (string)$nl['from_email'] : null,
                'subject' => $subject,
                'text' => $text,
                'html' => $html,
                'headers' => [
                    'List-Unsubscribe' => '<' . $unsubUrl . '>',
                    'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
                ],
            ]);
        } catch (DwEmailRelayError $e) {
            error_log('newsletter confirm send failed for brand ' . $brand . ': ' . $e->getMessage());
            self::out($e->http >= 400 && $e->http < 600 ? $e->http : 503, [
                'ok' => false,
                'error' => 'could not send confirmation email right now; please try again later',
            ]);
        }

        self::out(200, [
            'ok' => true,
            'status' => 'pending',
            'newsletter_id' => $newsletterId,
            'newsletter_slug' => $nl['slug'],
            'newsletter_name' => $nlName,
            'message' => 'Please check your email to confirm your subscription.',
        ]);
    }

    /**
     * Look up a subscriber by confirm_token and classify the link.
     * Returns [row|null, newsletter array|null, newsletter name, state] where state is
     * 'missing' | 'confirmed' | 'expired' | 'pending'. Never mutates state.
     */
    private static function confirmLookup(string $token): array
    {
        $q = self::$db->prepare('SELECT * FROM newsletter_subscribers WHERE confirm_token = ? LIMIT 1');
        $q->execute([$token]);
        $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$row) {
            return [null, null, 'our newsletter', 'missing'];
        }
        $nl = self::fetchNewsletterById((string)$row['brand'], (string)$row['newsletter_id']);
        $nlName = $nl ? (string)$nl['name'] : 'our newsletter';
        if ($row['status'] === 'confirmed') {
            return [$row, $nl, $nlName, 'confirmed'];
        }
        if ($row['status'] !== 'pending') {
            return [$row, $nl, $nlName, 'missing'];
        }
        if (!empty($row['confirm_expires_at']) && strtotime((string)$row['confirm_expires_at'] . ' UTC') < time()) {
            return [$row, $nl, $nlName, 'expired'];
        }
        return [$row, $nl, $nlName, 'pending'];
    }

    private static function confirmHeaders(): void
    {
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
    }

    private static function confirmTerminal(string $state, ?array $row, ?array $nl, string $nlName, bool $asJson): void
    {
        self::confirmHeaders();
        $host = $row ? (string)$row['signup_host'] : '';
        if ($state === 'missing') {
            if ($asJson) {
                self::out(404, ['ok' => false, 'error' => 'confirmation link is invalid or has already been used']);
            }
            self::htmlPage(404, 'Link not found', 'This confirmation link is invalid or has already been used.');
        }
        if ($state === 'expired') {
            if ($asJson) {
                self::out(410, ['ok' => false, 'error' => 'confirmation link has expired; please sign up again']);
            }
            self::htmlPage(410, 'Link expired', 'This confirmation link has expired. Please enter your email on the website to request a fresh link.', $host);
        }
        // confirmed
        if ($asJson) {
            self::out(200, [
                'ok' => true,
                'status' => 'confirmed',
                'confirmed' => true,
                'email' => $row['email'],
                'newsletter_id' => $row['newsletter_id'],
                'newsletter_slug' => $nl ? $nl['slug'] : null,
                'newsletter_name' => $nlName,
                'already_confirmed' => true,
            ]);
        }
        self::htmlPage(200, 'Already confirmed', 'Your email address is already confirmed for ' . $nlName . '.', $host);
    }

    /**
     * GET/HEAD /newsletter/?confirm=<token>: never mutates state.
     * Pending links render the 1-click "Confirm my subscription" form with a CAPTCHA.
     */
    private static function publicConfirmView(string $token, bool $asJson): void
    {
        [$row, $nl, $nlName, $state] = self::confirmLookup($token);
        if ($state !== 'pending') {
            self::confirmTerminal($state, $row, $nl, $nlName, $asJson);
            return;
        }
        self::confirmHeaders();
        if ($asJson) {
            [$challenge, $svg] = self::captchaNew($token);
            self::out(200, [
                'ok' => true,
                'status' => 'pending',
                'confirmed' => false,
                'post_required' => true,
                'captcha_required' => true,
                'newsletter_id' => $row['newsletter_id'],
                'newsletter_slug' => $nl ? $nl['slug'] : null,
                'newsletter_name' => $nlName,
                'captcha_challenge' => $challenge,
                'captcha_svg' => $svg,
                'message' => 'Opening this link does not confirm the subscription. POST the confirm token together with captcha_challenge and captcha_answer to confirm.',
            ]);
        }
        self::confirmForm($token, $row, $nlName, null);
    }

    /**
     * POST confirmation (button click or API). Requires a valid CAPTCHA answer while pending.
     * Keeps confirm_token on the row so repeat visits show "Already confirmed".
     */
    private static function publicConfirmSubmit(string $token, array $in, bool $asJson): void
    {
        [$row, $nl, $nlName, $state] = self::confirmLookup($token);
        if ($state !== 'pending') {
            self::confirmTerminal($state, $row, $nl, $nlName, $asJson);
            return;
        }

        $challenge = $in['captcha_challenge'] ?? null;
        $answer = $in['captcha_answer'] ?? null;
        if (!self::captchaValid($token, $challenge, $answer)) {
            self::confirmHeaders();
            if ($asJson) {
                [$fresh, $svg] = self::captchaNew($token);
                self::out(400, [
                    'ok' => false,
                    'status' => 'pending',
                    'confirmed' => false,
                    'captcha_required' => true,
                    'error' => 'The verification answer was missing, incorrect, or expired. Please try again with the new image.',
                    'captcha_challenge' => $fresh,
                    'captcha_svg' => $svg,
                ]);
            }
            self::confirmForm($token, $row, $nlName, 'The verification answer was missing, incorrect, or expired. Please type the characters from the new image.');
            return;
        }

        $now = self::now();
        $upd = self::$db->prepare(
            'UPDATE newsletter_subscribers
                SET status = ?, confirm_expires_at = NULL, confirmed_at = ?, updated_at = ?
              WHERE id = ? AND status = ?'
        );
        $upd->execute(['confirmed', $now, $now, $row['id'], 'pending']);
        if ($upd->rowCount() < 1) {
            // Concurrent submission already confirmed it: do not log a duplicate event.
            [$row2, $nl2, $nlName2, $state2] = self::confirmLookup($token);
            self::confirmTerminal($state2 === 'confirmed' ? 'confirmed' : 'missing', $row2, $nl2, $nlName2, $asJson);
            return;
        }
        self::logEvent((string)$row['brand'], (string)$row['newsletter_id'], (string)$row['id'], 'confirm', self::clientIp(), null);

        self::confirmHeaders();
        if ($asJson) {
            self::out(200, [
                'ok' => true,
                'status' => 'confirmed',
                'confirmed' => true,
                'email' => $row['email'],
                'newsletter_id' => $row['newsletter_id'],
                'newsletter_slug' => $nl ? $nl['slug'] : null,
                'newsletter_name' => $nlName,
                'confirmed_at' => $now,
            ]);
        }
        self::htmlPage(200, 'Subscription confirmed', 'Thank you! Your email address is confirmed and you are subscribed to ' . $nlName . '.', (string)$row['signup_host']);
    }

    private static function confirmForm(string $token, array $row, string $nlName, ?string $error): void
    {
        [$challenge, $svg] = self::captchaNew($token);
        http_response_code($error === null ? 200 : 400);
        header('Content-Type: text/html; charset=utf-8');
        self::confirmHeaders();
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $host = (string)$row['signup_host'];
        $back = $host !== ''
            ? '<p style="margin-top:24px"><a href="https://' . $e($host) . '/" style="color:#2f5a48;font-weight:500">&larr; Back to ' . $e(self::siteTitle($host)) . '</a></p>'
            : '';
        $errHtml = $error !== null
            ? '<p role="alert" style="margin:0 0 16px;padding:10px 14px;border-radius:10px;background:#fbeaea;color:#8a2b2b;border:1px solid #efc9c9">' . $e($error) . '</p>'
            : '';
        $title = 'Confirm your subscription to ' . $nlName;
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>' . $e($title) . '</title>'
            . '<style>body{margin:0;font-family:system-ui,-apple-system,sans-serif;background:#f7f4ee;color:#24332e;display:grid;min-height:100vh;place-items:center;padding:24px}'
            . '.card{background:#fff;border:1px solid #e2ddd3;border-radius:16px;padding:32px;max-width:480px;width:100%;box-sizing:border-box;box-shadow:0 12px 30px rgba(36,51,46,.08)}'
            . 'h1{margin:0 0 12px;font-size:1.5rem}p{margin:0 0 16px;line-height:1.65;color:#4a5f56}'
            . 'label{display:block;font-weight:600;margin:14px 0 6px}'
            . '.cap{display:block;max-width:100%;height:auto;border:1px solid #e2ddd3;border-radius:10px;background:#f7f4ee}'
            . 'input[type=text]{width:100%;box-sizing:border-box;font-size:1.25rem;letter-spacing:.2em;padding:12px;border:1px solid #b9c4bd;border-radius:10px}'
            . 'button{display:block;width:100%;margin-top:20px;background:#2f5a48;color:#fff;border:0;padding:14px 24px;border-radius:999px;font-size:1.05rem;font-weight:600;cursor:pointer}'
            . '.hint{font-size:.9rem;color:#5f7f6e;margin-top:6px}</style></head>'
            . '<body><main class="card"><h1>' . $e($title) . '</h1>'
            . '<p>One last step: type the characters from the image, then click <strong>Confirm my subscription</strong>.</p>'
            . $errHtml
            . '<form method="post" action="/newsletter/">'
            . '<input type="hidden" name="action" value="confirm">'
            . '<input type="hidden" name="confirm" value="' . $e($token) . '">'
            . '<input type="hidden" name="captcha_challenge" value="' . $e($challenge) . '">'
            . '<div class="cap-wrap">' . $svg . '</div>'
            . '<label for="captcha_answer">Characters shown in the image</label>'
            . '<input id="captcha_answer" name="captcha_answer" type="text" inputmode="text" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="12" required aria-describedby="captcha_hint">'
            . '<p id="captcha_hint" class="hint">Not case-sensitive. If you cannot read the image, reload this page for a new one.</p>'
            . '<button type="submit">Confirm my subscription</button>'
            . '</form>' . $back . '</main></body></html>';
        exit;
    }

    // ---- Self-hosted, stateless CAPTCHA for the confirmation form -------------------------------
    // The challenge is expiry.nonce.HMAC(key, token|expiry|nonce|answer). The key is derived from the
    // shared editlink secret (identical on every node), so any node can verify a challenge issued by
    // another. No PHP sessions are used. The answer appears only as vector shapes inside the SVG.

    private const CAPTCHA_TTL = 900;
    private const CAPTCHA_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    private const CAPTCHA_LEN = 5;

    private static function captchaKey(): ?string
    {
        $s = trim((string)@file_get_contents('/var/lib/app/data/editlink.secret'));
        if (strlen($s) < 32) {
            return null;
        }
        return hash_hmac('sha256', 'newsletter-confirm-captcha-v1', $s, true);
    }

    private static function captchaMac(string $key, string $token, string $exp, string $nonce, string $answer): string
    {
        return hash_hmac('sha256', 'nlcap1|' . $token . '|' . $exp . '|' . $nonce . '|' . $answer, $key);
    }

    /** @return array{0:string,1:string} [challenge, svg] */
    private static function captchaNew(string $token): array
    {
        $key = self::captchaKey();
        $alphabet = self::CAPTCHA_ALPHABET;
        $answer = '';
        for ($i = 0; $i < self::CAPTCHA_LEN; $i++) {
            $answer .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $exp = (string)(time() + self::CAPTCHA_TTL);
        $nonce = bin2hex(random_bytes(8));
        $mac = $key === null ? str_repeat('0', 64) : self::captchaMac($key, $token, $exp, $nonce, $answer);
        return [$exp . '.' . $nonce . '.' . $mac, self::captchaSvg($answer)];
    }

    private static function captchaValid(string $token, $challenge, $answer): bool
    {
        $key = self::captchaKey();
        if ($key === null || !is_string($challenge) || !is_string($answer)) {
            return false;
        }
        $parts = explode('.', trim($challenge));
        if (count($parts) !== 3) {
            return false;
        }
        [$exp, $nonce, $mac] = $parts;
        if (!preg_match('/^[0-9]{9,11}$/', $exp) || !preg_match('/^[0-9a-f]{16}$/', $nonce) || !preg_match('/^[0-9a-f]{64}$/', $mac)) {
            return false;
        }
        $expI = (int)$exp;
        if ($expI < time() || $expI > time() + self::CAPTCHA_TTL + 120) {
            return false;
        }
        $norm = strtoupper((string)preg_replace('/\s+/', '', trim($answer)));
        if ($norm === '' || strlen($norm) > 12) {
            return false;
        }
        if (!hash_equals(self::captchaMac($key, $token, $exp, $nonce, $norm), strtolower($mac))) {
            return false;
        }
        return self::consumeCaptchaNonce($nonce, $expI);
    }

    private static function consumeCaptchaNonce(string $nonce, int $exp): bool
    {
        $dir = '/var/lib/app/data/newsletter-captcha-used';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $file = $dir . '/' . $nonce;
        $fp = @fopen($file, 'xb');
        if ($fp === false) {
            return false;
        }
        @fwrite($fp, (string)$exp);
        @fclose($fp);
        if (random_int(1, 50) === 1) {
            $now = time();
            foreach (@glob($dir . '/*') ?: [] as $f) {
                $v = (int)@file_get_contents($f);
                if ($v > 0 && $v < $now - 60) {
                    @unlink($f);
                }
            }
        }
        return true;
    }

    /** Stroke font on a 10x16 grid: each glyph is a list of polylines. */
    private static function captchaGlyphs(): array
    {
        return [
            'A' => [[[0,16],[5,0],[10,16]], [[2,10],[8,10]]],
            'B' => [[[0,0],[0,16]], [[0,0],[7,0],[10,3],[10,5],[7,8],[0,8]], [[0,8],[8,8],[10,11],[10,13],[8,16],[0,16]]],
            'C' => [[[10,3],[7,0],[3,0],[0,3],[0,13],[3,16],[7,16],[10,13]]],
            'D' => [[[0,0],[0,16]], [[0,0],[6,0],[10,4],[10,12],[6,16],[0,16]]],
            'E' => [[[10,0],[0,0],[0,16],[10,16]], [[0,8],[7,8]]],
            'F' => [[[10,0],[0,0],[0,16]], [[0,8],[7,8]]],
            'G' => [[[10,3],[7,0],[3,0],[0,3],[0,13],[3,16],[7,16],[10,13],[10,9],[6,9]]],
            'H' => [[[0,0],[0,16]], [[10,0],[10,16]], [[0,8],[10,8]]],
            'J' => [[[10,0],[10,12],[7,16],[3,16],[0,12]]],
            'K' => [[[0,0],[0,16]], [[10,0],[0,9]], [[3,6],[10,16]]],
            'L' => [[[0,0],[0,16],[10,16]]],
            'M' => [[[0,16],[0,0],[5,8],[10,0],[10,16]]],
            'N' => [[[0,16],[0,0],[10,16],[10,0]]],
            'P' => [[[0,16],[0,0],[7,0],[10,3],[10,6],[7,9],[0,9]]],
            'Q' => [[[5,0],[1,0],[0,3],[0,13],[1,16],[9,16],[10,13],[10,3],[9,0],[5,0]], [[6,11],[10,16]]],
            'R' => [[[0,16],[0,0],[7,0],[10,3],[10,6],[7,9],[0,9]], [[5,9],[10,16]]],
            'S' => [[[10,3],[7,0],[3,0],[0,3],[0,6],[3,8],[7,8],[10,10],[10,13],[7,16],[3,16],[0,13]]],
            'T' => [[[0,0],[10,0]], [[5,0],[5,16]]],
            'U' => [[[0,0],[0,12],[3,16],[7,16],[10,12],[10,0]]],
            'V' => [[[0,0],[5,16],[10,0]]],
            'W' => [[[0,0],[2,16],[5,7],[8,16],[10,0]]],
            'X' => [[[0,0],[10,16]], [[10,0],[0,16]]],
            'Y' => [[[0,0],[5,8],[10,0]], [[5,8],[5,16]]],
            'Z' => [[[0,0],[10,0],[0,16],[10,16]]],
            '2' => [[[0,4],[3,0],[7,0],[10,4],[10,6],[0,16],[10,16]]],
            '3' => [[[0,2],[3,0],[7,0],[10,3],[7,8],[4,8]], [[7,8],[10,11],[10,13],[7,16],[3,16],[0,14]]],
            '4' => [[[7,16],[7,0],[0,11],[10,11]]],
            '5' => [[[10,0],[0,0],[0,7],[6,7],[10,10],[10,13],[7,16],[3,16],[0,14]]],
            '6' => [[[8,0],[3,0],[0,5],[0,13],[3,16],[7,16],[10,13],[10,10],[7,7],[3,7],[0,10]]],
            '7' => [[[0,0],[10,0],[4,16]]],
            '8' => [[[3,8],[0,5],[0,3],[3,0],[7,0],[10,3],[10,5],[7,8],[3,8],[0,11],[0,13],[3,16],[7,16],[10,13],[10,11],[7,8]]],
            '9' => [[[10,6],[7,9],[3,9],[0,6],[0,3],[3,0],[7,0],[10,3],[10,11],[7,16],[2,16]]],
        ];
    }

    private static function captchaSvg(string $answer): string
    {
        $glyphs = self::captchaGlyphs();
        $w = 240;
        $h = 80;
        $colors = ['#1f3d31', '#2f5a48', '#24332e', '#3b4f6b'];
        $out = '<svg xmlns="http://www.w3.org/2000/svg" class="cap" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="Verification image showing ' . self::CAPTCHA_LEN . ' characters">';
        $out .= '<rect width="' . $w . '" height="' . $h . '" fill="#f7f4ee"/>';
        // background noise
        for ($i = 0; $i < 40; $i++) {
            $out .= '<circle cx="' . random_int(0, $w) . '" cy="' . random_int(0, $h) . '" r="' . random_int(1, 2) . '" fill="#c9d3cc"/>';
        }
        $n = strlen($answer);
        for ($i = 0; $i < $n; $i++) {
            $ch = $answer[$i];
            $lines = $glyphs[$ch] ?? [];
            $scale = 2.6 + random_int(0, 4) / 10;
            $cx = 28 + $i * 45 + random_int(-3, 3);
            $cy = 40 + random_int(-6, 6);
            $rot = random_int(-22, 22);
            $d = '';
            foreach ($lines as $poly) {
                foreach ($poly as $k => $pt) {
                    $d .= ($k === 0 ? 'M' : 'L') . $pt[0] . ' ' . $pt[1];
                }
            }
            $color = $colors[random_int(0, count($colors) - 1)];
            $out .= '<g transform="translate(' . $cx . ' ' . $cy . ') rotate(' . $rot . ') scale(' . $scale . ') translate(-5 -8)">'
                . '<path d="' . $d . '" fill="none" stroke="' . $color . '" stroke-width="' . (1.4 + random_int(0, 4) / 10) . '" stroke-linecap="round" stroke-linejoin="round"/></g>';
        }
        // foreground noise lines
        for ($i = 0; $i < 4; $i++) {
            $out .= '<path d="M0 ' . random_int(5, $h - 5) . ' Q ' . random_int(40, 200) . ' ' . random_int(0, $h) . ' ' . $w . ' ' . random_int(5, $h - 5) . '" fill="none" stroke="#8aa396" stroke-width="1.2" opacity="0.7"/>';
        }
        $out .= '</svg>';
        return $out;
    }

    private static function unsubHeaders(): void
    {
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
    }

    private static function unsubInvalid(bool $asJson): void
    {
        self::unsubHeaders();
        if ($asJson) {
            self::out(400, ['ok' => false, 'error' => 'a valid unsubscribe token is required']);
        }
        self::htmlPage(400, 'Invalid link', 'This link is not valid or has been cut off. Please check your email and try again.');
    }

    /** @return array{0:?array,1:?array,2:string} [subscriber row|null, newsletter|null, newsletter name] */
    private static function unsubLookup(string $token): array
    {
        $q = self::$db->prepare('SELECT * FROM newsletter_subscribers WHERE unsub_token = ? LIMIT 1');
        $q->execute([$token]);
        $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$row) {
            return [null, null, 'this newsletter'];
        }
        $nl = self::fetchNewsletterById((string)$row['brand'], (string)$row['newsletter_id']);
        return [$row, $nl, $nl ? (string)$nl['name'] : 'this newsletter'];
    }

    private static function unsubNotFound(bool $asJson): void
    {
        self::unsubHeaders();
        if ($asJson) {
            self::out(404, ['ok' => false, 'error' => 'unsubscribe link is not valid']);
        }
        self::htmlPage(404, 'Link not found', 'This unsubscribe link is not valid.');
    }

    private static function unsubAlready(array $row, ?array $nl, string $nlName, bool $asJson): void
    {
        self::unsubHeaders();
        if ($asJson) {
            self::out(200, [
                'ok' => true,
                'status' => 'unsubscribed',
                'unsubscribed' => true,
                'email' => $row['email'],
                'newsletter_id' => $row['newsletter_id'],
                'newsletter_slug' => $nl ? $nl['slug'] : null,
                'newsletter_name' => $nlName,
                'already_unsubscribed' => true,
            ]);
        }
        self::htmlPage(200, 'Already unsubscribed', 'You are already unsubscribed from ' . $nlName . ' and will not receive emails from this list.', (string)$row['signup_host']);
    }

    /**
     * GET/HEAD /newsletter/?unsubscribe=<token>: never mutates state.
     * Active (confirmed or pending) subscribers get the 1-click "Unsubscribe" form (no CAPTCHA).
     */
    private static function publicUnsubscribeView(string $token, bool $asJson): void
    {
        [$row, $nl, $nlName] = self::unsubLookup($token);
        if (!$row) {
            self::unsubNotFound($asJson);
        }
        if ($row['status'] === 'unsubscribed') {
            self::unsubAlready($row, $nl, $nlName, $asJson);
        }
        self::unsubHeaders();
        if ($asJson) {
            self::out(200, [
                'ok' => true,
                'status' => (string)$row['status'],
                'unsubscribed' => false,
                'post_required' => true,
                'newsletter_id' => $row['newsletter_id'],
                'newsletter_slug' => $nl ? $nl['slug'] : null,
                'newsletter_name' => $nlName,
                'message' => 'Opening this link does not unsubscribe. POST unsubscribe=<token> to /newsletter/ to unsubscribe.',
            ]);
        }
        self::unsubForm($token, $row, $nlName);
    }

    private static function unsubForm(string $token, array $row, string $nlName): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        self::unsubHeaders();
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $host = (string)$row['signup_host'];
        $back = $host !== ''
            ? '<p style="margin-top:24px"><a href="https://' . $e($host) . '/" style="color:#2f5a48;font-weight:500">&larr; Back to ' . $e(self::siteTitle($host)) . '</a></p>'
            : '';
        $title = 'Unsubscribe from ' . $nlName;
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>' . $e($title) . '</title>'
            . '<style>body{margin:0;font-family:system-ui,-apple-system,sans-serif;background:#f7f4ee;color:#24332e;display:grid;min-height:100vh;place-items:center;padding:24px}'
            . '.card{background:#fff;border:1px solid #e2ddd3;border-radius:16px;padding:32px;max-width:480px;width:100%;box-sizing:border-box;box-shadow:0 12px 30px rgba(36,51,46,.08)}'
            . 'h1{margin:0 0 12px;font-size:1.5rem}p{margin:0 0 16px;line-height:1.65;color:#4a5f56}'
            . 'button{display:block;width:100%;margin-top:20px;background:#2f5a48;color:#fff;border:0;padding:14px 24px;border-radius:999px;font-size:1.05rem;font-weight:600;cursor:pointer}</style></head>'
            . '<body><main class="card"><h1>' . $e($title) . '</h1>'
            . '<p>Click <strong>Unsubscribe</strong> to stop receiving emails from ' . $e($nlName) . '.</p>'
            . '<form method="post" action="/newsletter/">'
            . '<input type="hidden" name="unsubscribe" value="' . $e($token) . '">'
            . '<button type="submit">Unsubscribe</button>'
            . '</form>' . $back . '</main></body></html>';
        exit;
    }

    /**
     * POST unsubscribe (form button, ?unsubscribe=<token> including RFC 8058 one-click, or JSON). No CAPTCHA.
     */
    private static function publicUnsubscribe(string $token, string $reason, bool $asJson): void
    {
        [$row, $nl, $nlName] = self::unsubLookup($token);
        if (!$row) {
            self::unsubNotFound($asJson);
        }
        if ($row['status'] === 'unsubscribed') {
            self::unsubAlready($row, $nl, $nlName, $asJson);
        }

        $now = self::now();
        $upd = self::$db->prepare(
            'UPDATE newsletter_subscribers
                SET status = ?, confirm_token = NULL, confirm_expires_at = NULL, unsubscribed_at = ?, unsubscribe_reason = ?, updated_at = ?
              WHERE id = ? AND status <> ?'
        );
        $upd->execute(['unsubscribed', $now, $reason, $now, $row['id'], 'unsubscribed']);
        if ($upd->rowCount() < 1) {
            // Concurrent request already unsubscribed it: do not log a duplicate event.
            [$row2, $nl2, $nlName2] = self::unsubLookup($token);
            if ($row2 && $row2['status'] === 'unsubscribed') {
                self::unsubAlready($row2, $nl2, $nlName2, $asJson);
            }
            self::unsubNotFound($asJson);
        }
        self::logEvent((string)$row['brand'], (string)$row['newsletter_id'], (string)$row['id'], 'unsubscribe', self::clientIp(), $reason);

        self::unsubHeaders();
        if ($asJson) {
            self::out(200, [
                'ok' => true,
                'status' => 'unsubscribed',
                'unsubscribed' => true,
                'email' => $row['email'],
                'newsletter_id' => $row['newsletter_id'],
                'newsletter_slug' => $nl ? $nl['slug'] : null,
                'newsletter_name' => $nlName,
                'already_unsubscribed' => false,
            ]);
        }
        self::htmlPage(200, 'Unsubscribed', 'You have been unsubscribed from ' . $nlName . ' and will no longer receive emails from this list.', (string)$row['signup_host']);
    }

    // ------------------------------------------------------------------ Staff actions (Subscribers & Sends)

    private static function staffList(array $in): void
    {
        $brand = (string)self::$brand;
        $allNewsletters = self::toBool($in['all_newsletters'] ?? false);
        $nl = $allNewsletters ? null : self::resolveNewsletterForBrand($brand, $in, true, false);

        $status = strtolower(trim((string)($in['status'] ?? 'all')));
        $allowed = ['all', 'pending', 'confirmed', 'unsubscribed', 'bounced'];
        if (!in_array($status, $allowed, true)) {
            self::out(400, ['ok' => false, 'error' => 'status must be one of ' . implode(', ', $allowed)]);
        }
        $search = trim((string)($in['search'] ?? ''));
        $limit = max(1, min(500, (int)($in['limit'] ?? 100)));
        $offset = max(0, (int)($in['offset'] ?? 0));

        $where = 'brand = ?';
        $args = [$brand];
        if ($nl !== null) {
            $where .= ' AND newsletter_id = ?';
            $args[] = (string)$nl['id'];
        }
        if ($status !== 'all') {
            $where .= ' AND status = ?';
            $args[] = $status;
        }
        if ($search !== '') {
            $where .= ' AND (email LIKE ? OR name LIKE ?)';
            $like = '%' . $search . '%';
            $args[] = $like;
            $args[] = $like;
        }

        $cntQ = self::$db->prepare("SELECT COUNT(*) FROM newsletter_subscribers WHERE {$where}");
        $cntQ->execute($args);
        $total = (int)$cntQ->fetchColumn();

        $sql = "SELECT id, newsletter_id, email, name, status, signup_host, source, confirmed_at, unsubscribed_at, unsubscribe_reason, bounced_at, bounce_reason, created_at, updated_at
                  FROM newsletter_subscribers
                 WHERE {$where}
              ORDER BY created_at DESC, id DESC
                 LIMIT {$limit} OFFSET {$offset}";
        $q = self::$db->prepare($sql);
        $q->execute($args);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);

        self::out(200, [
            'ok' => true,
            'newsletter' => $nl ? self::formatNewsletterBrief($nl) : null,
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'counts' => self::statusCounts($brand, $nl ? (string)$nl['id'] : null),
            'subscribers' => $rows,
        ]);
    }

    private static function staffStats(array $in): void
    {
        $brand = (string)self::$brand;
        $allNewsletters = self::toBool($in['all_newsletters'] ?? false);
        $nl = $allNewsletters ? null : self::resolveNewsletterForBrand($brand, $in, true, false);
        $nid = $nl ? (string)$nl['id'] : null;

        $counts = self::statusCounts($brand, $nid);

        if ($nid !== null) {
            $cq = self::$db->prepare(
                'SELECT id, newsletter_id, subject, recipient_count, sent_count, failed_count, dry_run, created_at, completed_at
                   FROM newsletter_campaigns
                  WHERE brand = ? AND newsletter_id = ?
               ORDER BY created_at DESC
                  LIMIT 10'
            );
            $cq->execute([$brand, $nid]);
        } else {
            $cq = self::$db->prepare(
                'SELECT id, newsletter_id, subject, recipient_count, sent_count, failed_count, dry_run, created_at, completed_at
                   FROM newsletter_campaigns
                  WHERE brand = ?
               ORDER BY created_at DESC
                  LIMIT 10'
            );
            $cq->execute([$brand]);
        }
        $campaigns = $cq->fetchAll(PDO::FETCH_ASSOC);

        $relay = self::pickRelay($brand, ($nl && !empty($nl['relay_id'])) ? (string)$nl['relay_id'] : null, null, false);
        self::out(200, [
            'ok' => true,
            'newsletter' => $nl ? self::formatNewsletterBrief($nl) : null,
            'counts' => $counts,
            'default_relay' => $relay ? [
                'id' => $relay['id'],
                'label' => $relay['label'],
                'from_email' => ($nl && !empty($nl['from_email'])) ? $nl['from_email'] : $relay['from_email'],
                'from_name' => $relay['from_name'],
                'provider_type' => $relay['provider_type'],
                'status' => $relay['status'],
            ] : null,
            'recent_campaigns' => $campaigns,
        ]);
    }

    private static function staffCampaigns(array $in): void
    {
        $brand = (string)self::$brand;
        $allNewsletters = self::toBool($in['all_newsletters'] ?? false);
        $nl = $allNewsletters ? null : self::resolveNewsletterForBrand($brand, $in, true, false);
        $limit = max(1, min(100, (int)($in['limit'] ?? 25)));
        $offset = max(0, (int)($in['offset'] ?? 0));

        if ($nl !== null) {
            $q = self::$db->prepare(
                "SELECT id, newsletter_id, relay_id, subject, recipient_count, sent_count, failed_count, dry_run, created_by, created_at, completed_at
                   FROM newsletter_campaigns
                  WHERE brand = ? AND newsletter_id = ?
               ORDER BY created_at DESC
                  LIMIT {$limit} OFFSET {$offset}"
            );
            $q->execute([$brand, (string)$nl['id']]);
        } else {
            $q = self::$db->prepare(
                "SELECT id, newsletter_id, relay_id, subject, recipient_count, sent_count, failed_count, dry_run, created_by, created_at, completed_at
                   FROM newsletter_campaigns
                  WHERE brand = ?
               ORDER BY created_at DESC
                  LIMIT {$limit} OFFSET {$offset}"
            );
            $q->execute([$brand]);
        }
        self::out(200, [
            'ok' => true,
            'newsletter' => $nl ? self::formatNewsletterBrief($nl) : null,
            'campaigns' => $q->fetchAll(PDO::FETCH_ASSOC),
        ]);
    }

    private static function staffAdd(array $in): void
    {
        $brand = (string)self::$brand;
        $nl = self::resolveNewsletterForBrand($brand, $in, true, false);
        $newsletterId = (string)$nl['id'];

        $email = self::cleanEmail($in['email'] ?? null);
        if ($email === null) {
            self::out(400, ['ok' => false, 'error' => 'valid email is required']);
        }
        $name = self::cleanText($in['name'] ?? null, 120);
        $source = self::cleanText($in['source'] ?? 'staff', 80);
        $status = strtolower(trim((string)($in['status'] ?? 'confirmed')));
        if (!in_array($status, ['confirmed', 'pending'], true)) {
            self::out(400, ['ok' => false, 'error' => 'status must be confirmed or pending']);
        }
        $host = self::brandPrimaryHost($brand);
        $now = self::now();
        $confirmToken = $status === 'pending' ? self::newToken() : null;
        $confirmExp = $status === 'pending' ? gmdate('Y-m-d H:i:s', time() + self::CONFIRM_TTL_DAYS * 86400) : null;
        $confirmedAt = $status === 'confirmed' ? $now : null;

        $q = self::$db->prepare('SELECT id, unsub_token FROM newsletter_subscribers WHERE brand = ? AND newsletter_id = ? AND email = ? LIMIT 1');
        $q->execute([$brand, $newsletterId, $email]);
        $existing = $q->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($existing) {
            $id = (string)$existing['id'];
            $upd = self::$db->prepare(
                'UPDATE newsletter_subscribers
                    SET name = COALESCE(?, name), status = ?, confirm_token = ?, confirm_expires_at = ?,
                        confirmed_at = COALESCE(?, confirmed_at), unsubscribed_at = NULL, unsubscribe_reason = NULL,
                        bounced_at = NULL, bounce_reason = NULL, source = COALESCE(?, source), updated_at = ?
                  WHERE id = ?'
            );
            $upd->execute([$name, $status, $confirmToken, $confirmExp, $confirmedAt, $source, $now, $id]);
        } else {
            $id = Dw::randId();
            $ins = self::$db->prepare(
                'INSERT INTO newsletter_subscribers
                    (id, brand, newsletter_id, email, name, status, confirm_token, confirm_expires_at, unsub_token, signup_host, source, confirmed_at, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([$id, $brand, $newsletterId, $email, $name, $status, $confirmToken, $confirmExp, self::newToken(), $host, $source, $confirmedAt, $now, $now]);
        }
        self::logEvent($brand, $newsletterId, $id, 'staff_add', self::clientIp(), (string)(self::$staff['person_id'] ?? 'staff'));

        self::out(200, [
            'ok' => true,
            'newsletter' => self::formatNewsletterBrief($nl),
            'subscriber' => [
                'id' => $id,
                'newsletter_id' => $newsletterId,
                'email' => $email,
                'name' => $name,
                'status' => $status,
            ],
        ]);
    }

    private static function staffUnsubscribe(array $in): void
    {
        $row = self::findSubscriberForStaff($in);
        $now = self::now();
        $reason = self::cleanText($in['reason'] ?? 'staff', 80) ?? 'staff';
        $upd = self::$db->prepare(
            'UPDATE newsletter_subscribers
                SET status = ?, confirm_token = NULL, confirm_expires_at = NULL, unsubscribed_at = ?, unsubscribe_reason = ?, updated_at = ?
              WHERE id = ? AND brand = ?'
        );
        $upd->execute(['unsubscribed', $now, $reason, $now, $row['id'], self::$brand]);
        self::logEvent((string)self::$brand, (string)$row['newsletter_id'], (string)$row['id'], 'unsubscribe', self::clientIp(), $reason);

        self::out(200, [
            'ok' => true,
            'id' => $row['id'],
            'newsletter_id' => $row['newsletter_id'],
            'email' => $row['email'],
            'status' => 'unsubscribed',
        ]);
    }

    private static function staffMarkBounced(array $in): void
    {
        $row = self::findSubscriberForStaff($in);
        $now = self::now();
        $reason = self::cleanText($in['reason'] ?? 'marked bounced by staff', 255);
        $upd = self::$db->prepare(
            'UPDATE newsletter_subscribers
                SET status = ?, confirm_token = NULL, confirm_expires_at = NULL, bounced_at = ?, bounce_reason = ?, updated_at = ?
              WHERE id = ? AND brand = ?'
        );
        $upd->execute(['bounced', $now, $reason, $now, $row['id'], self::$brand]);
        self::logEvent((string)self::$brand, (string)$row['newsletter_id'], (string)$row['id'], 'bounced', self::clientIp(), $reason);

        self::out(200, [
            'ok' => true,
            'id' => $row['id'],
            'newsletter_id' => $row['newsletter_id'],
            'email' => $row['email'],
            'status' => 'bounced',
        ]);
    }

    private static function staffDelete(array $in): void
    {
        $row = self::findSubscriberForStaff($in);
        self::$db->prepare('DELETE FROM newsletter_subscribers WHERE id = ? AND brand = ?')->execute([$row['id'], self::$brand]);
        self::logEvent((string)self::$brand, (string)$row['newsletter_id'], (string)$row['id'], 'staff_delete', self::clientIp(), (string)$row['email']);

        self::out(200, [
            'ok' => true,
            'deleted' => true,
            'id' => $row['id'],
            'newsletter_id' => $row['newsletter_id'],
            'email' => $row['email'],
        ]);
    }

    private static function staffSend(array $in): void
    {
        $brand = (string)self::$brand;
        $nl = self::resolveNewsletterForBrand($brand, $in, true, false);
        $newsletterId = (string)$nl['id'];
        $nlName = (string)$nl['name'];

        $subject = self::cleanText($in['subject'] ?? null, 200);
        if ($subject === null || $subject === '') {
            self::out(400, ['ok' => false, 'error' => 'subject is required (max 200 chars)']);
        }
        $bodyText = trim((string)($in['text'] ?? ($in['body'] ?? '')));
        if ($bodyText === '') {
            self::out(400, ['ok' => false, 'error' => 'text (or body) is required']);
        }
        $bodyHtml = isset($in['html']) && is_string($in['html']) && trim($in['html']) !== '' ? trim($in['html']) : null;
        $dryRun = self::toBool($in['dry_run'] ?? false);
        $batchSize = max(1, min(self::MAX_BATCH, (int)($in['batch_size'] ?? self::DEFAULT_BATCH)));
        $offset = max(0, (int)($in['offset'] ?? 0));

        $relayId = self::cleanText($in['relay_id'] ?? null, 50);
        $relayLabel = self::cleanText($in['relay_label'] ?? null, 100);
        if ($relayId === null && $relayLabel === null && !empty($nl['relay_id'])) {
            $relayId = (string)$nl['relay_id'];
        }
        $fromEmailOverride = !empty($nl['from_email']) ? (string)$nl['from_email'] : null;

        $testEmail = isset($in['test_email']) ? self::cleanEmail($in['test_email']) : null;
        if (isset($in['test_email']) && $testEmail === null) {
            self::out(400, ['ok' => false, 'error' => 'test_email must be a valid email address']);
        }

        $relay = self::pickRelay($brand, $relayId, $relayLabel, false);
        $isProd = (getenv('DW_DB_NAME') ?: 'dwalliance') === 'dwalliance';
        if ($relay === null && ($isProd || !$dryRun && !getenv('DW_MAIL_OUTBOX'))) {
            self::out(400, [
                'ok' => false,
                'error' => 'no active /email_relay/ account is configured for this brand; create one in /email_relay/ first',
            ]);
        }

        $defaultHost = self::brandPrimaryHost($brand);
        $now = self::now();

        if ($testEmail !== null) {
            $recipients = [[
                'id' => 'test',
                'email' => $testEmail,
                'name' => 'Test Recipient',
                'unsub_token' => str_repeat('0', 64),
                'signup_host' => $defaultHost,
            ]];
            $totalConfirmed = 1;
        } else {
            $cntQ = self::$db->prepare('SELECT COUNT(*) FROM newsletter_subscribers WHERE brand = ? AND newsletter_id = ? AND status = ?');
            $cntQ->execute([$brand, $newsletterId, 'confirmed']);
            $totalConfirmed = (int)$cntQ->fetchColumn();

            $rq = self::$db->prepare(
                "SELECT id, email, name, unsub_token, signup_host
                   FROM newsletter_subscribers
                  WHERE brand = ? AND newsletter_id = ? AND status = 'confirmed'
               ORDER BY created_at ASC, id ASC
                  LIMIT {$batchSize} OFFSET {$offset}"
            );
            $rq->execute([$brand, $newsletterId]);
            $recipients = $rq->fetchAll(PDO::FETCH_ASSOC);
        }

        $campaignId = Dw::randId();
        $insC = self::$db->prepare(
            'INSERT INTO newsletter_campaigns
                (id, brand, newsletter_id, relay_id, subject, body_text, body_html, recipient_count, sent_count, failed_count, dry_run, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?)'
        );
        $insC->execute([
            $campaignId,
            $brand,
            $newsletterId,
            $relay ? (string)$relay['id'] : null,
            $subject,
            $bodyText,
            $bodyHtml,
            $totalConfirmed,
            $dryRun ? 'YES' : 'NO',
            (string)(self::$staff['person_id'] ?? ''),
            $now,
        ]);

        $sent = 0;
        $failed = 0;
        $samples = [];
        $errors = [];

        foreach ($recipients as $r) {
            $host = !empty($r['signup_host']) ? (string)$r['signup_host'] : $defaultHost;
            $unsubUrl = 'https://' . $host . '/newsletter/?unsubscribe=' . (string)$r['unsub_token'];
            [$pText, $pHtml] = self::personalize($bodyText, $bodyHtml, (string)$r['email'], (string)($r['name'] ?? ''), $unsubUrl, $nlName);
            $headers = [
                'List-Unsubscribe' => '<' . $unsubUrl . '>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ];

            if ($dryRun) {
                if (count($samples) < 5) {
                    $samples[] = [
                        'email' => $r['email'],
                        'unsubscribe_url' => $unsubUrl,
                        'headers' => $headers,
                        'text_preview' => mb_substr($pText, 0, 400),
                    ];
                }
                self::logSend($campaignId, $brand, $newsletterId, (string)$r['id'], (string)$r['email'], 'dry_run', null, null);
                continue;
            }

            try {
                $res = self::deliverForBrand($brand, $relay, [
                    'to' => (string)$r['email'],
                    'from_email' => $fromEmailOverride,
                    'subject' => $subject,
                    'text' => $pText,
                    'html' => $pHtml,
                    'headers' => $headers,
                ]);
                $sent++;
                self::logSend($campaignId, $brand, $newsletterId, (string)$r['id'], (string)$r['email'], 'sent', $res['message_id'] ?? null, null);
            } catch (Throwable $e) {
                $failed++;
                $msg = substr($e->getMessage(), 0, 450);
                self::logSend($campaignId, $brand, $newsletterId, (string)$r['id'], (string)$r['email'], 'failed', null, $msg);
                if (count($errors) < 10) {
                    $errors[] = ['email' => $r['email'], 'error' => $msg];
                }
            }
        }

        $doneAt = self::now();
        self::$db->prepare('UPDATE newsletter_campaigns SET sent_count = ?, failed_count = ?, completed_at = ? WHERE id = ?')
            ->execute([$sent, $failed, $doneAt, $campaignId]);

        $nextOffset = $offset + count($recipients);
        $hasMore = ($testEmail === null) && ($nextOffset < $totalConfirmed);

        $effectiveFrom = $fromEmailOverride ?? ($relay ? $relay['from_email'] : null);
        $out = [
            'ok' => true,
            'campaign_id' => $campaignId,
            'newsletter' => self::formatNewsletterBrief($nl),
            'dry_run' => $dryRun,
            'relay' => $relay ? ['id' => $relay['id'], 'label' => $relay['label'], 'from_email' => $effectiveFrom] : null,
            'recipient_count' => $totalConfirmed,
            'batch_size' => $batchSize,
            'offset' => $offset,
            'batch_processed' => count($recipients),
            'sent_count' => $sent,
            'failed_count' => $failed,
            'has_more' => $hasMore,
            'next_offset' => $hasMore ? $nextOffset : null,
        ];
        if ($dryRun) {
            $out['samples'] = $samples;
        }
        if ($errors) {
            $out['errors'] = $errors;
        }
        self::out(200, $out);
    }

    // ------------------------------------------------------------------ Delivery via /email_relay/

    /**
     * Delivers one message through the brand's /email_relay/ account (SMTP or REST).
     * On non-production DBs, external delivery is strictly blocked: only local staging mock relays
     * explicitly listed in email_relay.json allow_hosts OR DW_MAIL_OUTBOX capture are permitted.
     */
    private static function deliverForBrand(string $brand, ?array $relay, array $m): array
    {
        if ($relay === null) {
            $relay = self::pickRelay($brand, null, null, false);
        }

        $isProd = (getenv('DW_DB_NAME') ?: 'dwalliance') === 'dwalliance';
        $outboxDir = (string)(getenv('DW_MAIL_OUTBOX') ?: '');
        $hasOutbox = (!$isProd && $outboxDir !== '');
        $fromOverride = !empty($m['from_email']) ? (string)$m['from_email'] : null;

        if (!$isProd) {
            $allowMock = false;
            if ($relay !== null && $relay['provider_type'] === 'smtp' && !empty($relay['host'])) {
                $cfg = DwEmailRelay::config();
                $allowedHosts = is_array($cfg['allow_hosts'] ?? null) ? $cfg['allow_hosts'] : [];
                $h = strtolower(trim((string)$relay['host']));
                foreach ($allowedHosts as $ah) {
                    $ahClean = strtolower(trim(explode('/', (string)$ah)[0]));
                    if ($h === $ahClean) {
                        $allowMock = true;
                        break;
                    }
                }
            }
            if (!$allowMock) {
                if (!$hasOutbox) {
                    throw new DwEmailRelayError('staging safety: outbound email blocked (no local mock relay or DW_MAIL_OUTBOX)', 503, 'config');
                }
                $fromEmail = $fromOverride ?? ($relay['from_email'] ?? ('newsletter@' . self::brandPrimaryHost($brand)));
                $fromName = $relay['from_name'] ?? self::siteTitle(self::brandPrimaryHost($brand));
                [$mid, $raw] = DwEmailRelay::buildMessage([
                    'from_name' => $fromName,
                    'from_email' => $fromEmail,
                    'reply_to' => $relay['reply_to'] ?? null,
                    'to' => $m['to'],
                    'cc' => [],
                    'subject' => $m['subject'],
                    'text' => $m['text'],
                    'html' => $m['html'] ?? null,
                    'headers' => $m['headers'] ?? [],
                ]);
                if (!is_dir($outboxDir)) {
                    @mkdir($outboxDir, 0700, true);
                }
                $file = rtrim($outboxDir, '/') . '/' . date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.eml';
                file_put_contents($file, $raw);
                return ['message_id' => '<' . $mid . '>', 'reply' => 'captured to DW_MAIL_OUTBOX'];
            }
        }

        if ($relay === null) {
            throw new DwEmailRelayError('no active /email_relay/ account configured for this brand', 503, 'config');
        }

        $secret = null;
        if (($relay['auth_type'] ?? 'none') !== 'none' && !empty($relay['auth_secret_enc'])) {
            $secret = DwEmailRelay::decrypt(
                (string)$relay['auth_secret_enc'],
                DwEmailRelay::aad($brand, (string)$relay['id'], 'auth_secret_enc')
            );
        }

        $effectiveFromEmail = $fromOverride ?? (string)$relay['from_email'];
        $msg = [
            'from_name' => $relay['from_name'],
            'from_email' => $effectiveFromEmail,
            'reply_to' => $relay['reply_to'],
            'to' => $m['to'],
            'cc' => [],
            'bcc' => [],
            'subject' => $m['subject'],
            'text' => $m['text'],
            'html' => $m['html'] ?? null,
            'headers' => $m['headers'] ?? [],
        ];

        if (!DwEmailRelay::isRestProvider((string)$relay['provider_type'])) {
            [$mid, $data] = DwEmailRelay::buildMessage($msg);
            $env = ['from' => $effectiveFromEmail, 'rcpts' => [$m['to']], 'data' => $data];
            $reply = DwEmailRelay::smtp($relay, $secret, $env);
            return ['message_id' => '<' . $mid . '>', 'reply' => $reply];
        }

        return DwEmailRelay::restSend($relay, $secret, $msg);
    }

    private static function pickRelay(string $brand, ?string $id, ?string $label, bool $required): ?array
    {
        if ($id !== null && $id !== '') {
            $q = self::$db->prepare("SELECT * FROM email_relay WHERE brand = ? AND id = ? AND status = 'active' LIMIT 1");
            $q->execute([$brand, $id]);
        } elseif ($label !== null && $label !== '') {
            $q = self::$db->prepare("SELECT * FROM email_relay WHERE brand = ? AND label = ? AND status = 'active' LIMIT 1");
            $q->execute([$brand, $label]);
        } else {
            $q = self::$db->prepare("SELECT * FROM email_relay WHERE brand = ? AND status = 'active' ORDER BY is_default = 'YES' DESC, created ASC, id ASC LIMIT 1");
            $q->execute([$brand]);
        }
        $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$row && $required) {
            self::out(400, ['ok' => false, 'error' => 'no active email_relay account found for this brand']);
        }
        return $row;
    }

    private static function relayExistsForBrand(string $brand, string $relayId): bool
    {
        $q = self::$db->prepare('SELECT 1 FROM email_relay WHERE brand = ? AND id = ? LIMIT 1');
        $q->execute([$brand, $relayId]);
        return (bool)$q->fetchColumn();
    }

    // ------------------------------------------------------------------ Newsletter resolution helpers

    private static function resolveNewsletterForBrand(string $brand, array $in, bool $allowAutoCreate, bool $requireActive): array
    {
        $nlId = self::cleanText($in['newsletter_id'] ?? null, 50);
        $slug = self::cleanText($in['slug'] ?? null, 80);
        $nlSelector = self::cleanText($in['newsletter'] ?? null, 80);

        $row = null;
        $explicit = false;

        if ($nlId !== null) {
            $explicit = true;
            $q = self::$db->prepare('SELECT * FROM newsletters WHERE brand = ? AND id = ? LIMIT 1');
            $q->execute([$brand, $nlId]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } elseif ($slug !== null) {
            $explicit = true;
            $q = self::$db->prepare('SELECT * FROM newsletters WHERE brand = ? AND slug = ? LIMIT 1');
            $q->execute([$brand, strtolower($slug)]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } elseif ($nlSelector !== null) {
            $explicit = true;
            $q = self::$db->prepare('SELECT * FROM newsletters WHERE brand = ? AND (slug = ? OR id = ?) LIMIT 1');
            $q->execute([$brand, strtolower($nlSelector), $nlSelector]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        if ($explicit) {
            if (!$row) {
                self::out(404, ['ok' => false, 'error' => 'newsletter not found']);
            }
            if ($requireActive && $row['status'] !== 'active') {
                self::out(404, ['ok' => false, 'error' => 'this newsletter is not currently accepting signups']);
            }
            return $row;
        }

        // Default newsletter for brand
        $q = self::$db->prepare(
            "SELECT * FROM newsletters WHERE brand = ? AND status = 'active' ORDER BY is_default = 'YES' DESC, created_at ASC, id ASC LIMIT 1"
        );
        $q->execute([$brand]);
        $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($row) {
            return $row;
        }

        if (!$allowAutoCreate) {
            self::out(404, ['ok' => false, 'error' => 'no active newsletter found for this brand']);
        }

        // Auto-create a default newsletter for backwards compatibility
        $id = Dw::randId();
        $now = self::now();
        $baseSlug = 'default';
        $chk = self::$db->prepare('SELECT 1 FROM newsletters WHERE brand = ? AND slug = ? LIMIT 1');
        $chk->execute([$brand, $baseSlug]);
        if ($chk->fetchColumn()) {
            $baseSlug = 'default-' . substr(bin2hex(random_bytes(3)), 0, 6);
        }
        $defaultName = self::siteTitle(self::brandPrimaryHost($brand)) . ' Newsletter';
        $ins = self::$db->prepare(
            "INSERT INTO newsletters (id, brand, slug, name, description, from_email, relay_id, is_default, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, NULL, NULL, NULL, 'YES', 'active', ?, ?)"
        );
        $ins->execute([$id, $brand, $baseSlug, mb_substr($defaultName, 0, 120), $now, $now]);
        return self::fetchNewsletterById($brand, $id) ?? [
            'id' => $id, 'brand' => $brand, 'slug' => $baseSlug, 'name' => mb_substr($defaultName, 0, 120),
            'description' => null, 'from_email' => null, 'relay_id' => null, 'is_default' => 'YES', 'status' => 'active',
            'created_at' => $now, 'updated_at' => $now,
        ];
    }

    private static function findNewsletterForCrud(string $brand, array $in): array
    {
        $nlId = self::cleanText($in['newsletter_id'] ?? ($in['id'] ?? null), 50);
        $nlSel = self::cleanText($in['newsletter'] ?? null, 80);
        $slug = self::cleanText($in['slug'] ?? null, 80);

        $row = null;
        if ($nlId !== null) {
            $q = self::$db->prepare('SELECT * FROM newsletters WHERE brand = ? AND id = ? LIMIT 1');
            $q->execute([$brand, $nlId]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } elseif ($nlSel !== null) {
            $q = self::$db->prepare('SELECT * FROM newsletters WHERE brand = ? AND (slug = ? OR id = ?) LIMIT 1');
            $q->execute([$brand, strtolower($nlSel), $nlSel]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } elseif ($slug !== null) {
            $q = self::$db->prepare('SELECT * FROM newsletters WHERE brand = ? AND slug = ? LIMIT 1');
            $q->execute([$brand, strtolower($slug)]);
            $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } else {
            self::out(400, ['ok' => false, 'error' => 'newsletter_id or slug is required']);
        }

        if (!$row) {
            self::out(404, ['ok' => false, 'error' => 'newsletter not found']);
        }
        return $row;
    }

    private static function fetchNewsletterById(string $brand, string $id): ?array
    {
        $q = self::$db->prepare('SELECT * FROM newsletters WHERE brand = ? AND id = ? LIMIT 1');
        $q->execute([$brand, $id]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function promoteDefaultNewsletter(string $brand, string $excludeId): void
    {
        $q = self::$db->prepare(
            "SELECT id FROM newsletters WHERE brand = ? AND status = 'active' AND id <> ? ORDER BY created_at ASC, id ASC LIMIT 1"
        );
        $q->execute([$brand, $excludeId]);
        $nextId = $q->fetchColumn();
        if (is_string($nextId) && $nextId !== '') {
            self::$db->prepare("UPDATE newsletters SET is_default = 'YES' WHERE id = ? AND brand = ?")->execute([$nextId, $brand]);
        }
    }

    private static function formatNewsletter(?array $row, ?array $counts = null): array
    {
        if (!$row) {
            return [];
        }
        $out = [
            'id' => $row['id'],
            'slug' => $row['slug'],
            'name' => $row['name'],
            'description' => $row['description'],
            'from_email' => $row['from_email'],
            'relay_id' => $row['relay_id'],
            'is_default' => ($row['is_default'] === 'YES'),
            'status' => $row['status'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
        if ($counts !== null) {
            $out['counts'] = $counts;
        }
        return $out;
    }

    private static function formatNewsletterBrief(array $row): array
    {
        return [
            'id' => $row['id'],
            'slug' => $row['slug'],
            'name' => $row['name'],
            'from_email' => $row['from_email'],
            'relay_id' => $row['relay_id'],
            'is_default' => ($row['is_default'] === 'YES'),
            'status' => $row['status'],
        ];
    }

    // ------------------------------------------------------------------ Helpers

    private static function personalize(string $text, ?string $html, string $email, string $name, string $unsubUrl, string $nlName): array
    {
        $rep = [
            '{{unsubscribe_url}}' => $unsubUrl,
            '{{email}}' => $email,
            '{{name}}' => $name,
            '{{newsletter_name}}' => $nlName,
        ];
        $hasTextUnsub = (strpos($text, '{{unsubscribe_url}}') !== false);
        $outText = strtr($text, $rep);
        if (!$hasTextUnsub) {
            $outText .= "

---
Unsubscribe from {$nlName}: " . $unsubUrl . "
";
        }

        $outHtml = null;
        if ($html !== null) {
            $hasHtmlUnsub = (strpos($html, '{{unsubscribe_url}}') !== false);
            $safeRep = [
                '{{unsubscribe_url}}' => htmlspecialchars($unsubUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                '{{email}}' => htmlspecialchars($email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                '{{name}}' => htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                '{{newsletter_name}}' => htmlspecialchars($nlName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ];
            $outHtml = strtr($html, $safeRep);
            if (!$hasHtmlUnsub) {
                $footer = '<p style="margin-top:28px;padding-top:12px;border-top:1px solid #d8e0dc;font-size:12px;color:#5f7f6e">'
                    . 'No longer want ' . $safeRep['{{newsletter_name}}'] . '? <a href="' . $safeRep['{{unsubscribe_url}}'] . '">Unsubscribe</a>.</p>';
                if (stripos($outHtml, '</body>') !== false) {
                    $outHtml = preg_replace('/<\/body>/i', $footer . '</body>', $outHtml, 1) ?? ($outHtml . $footer);
                } else {
                    $outHtml .= $footer;
                }
            }
        }
        return [$outText, $outHtml];
    }

    private static function authStaff(array $in, string $right): void
    {
        $s = Dw::session($in);
        if ($s === null) {
            self::out(401, ['ok' => false, 'error' => 'a valid session is required']);
        }
        $b = trim((string)(is_string($in['brand'] ?? null) ? $in['brand'] : ''));
        if ($b === '' || !hash_equals((string)$s['brand'], $b)) {
            self::out(403, ['ok' => false, 'error' => 'brand does not match this session']);
        }
        $ok = Dw::allows($s, 'NEWSLETTER', [$right]) || Dw::allows($s, 'EMAIL_RELAY', [$right]);
        if (!$ok) {
            self::out(403, ['ok' => false, 'error' => 'needs SUPER_ADMIN, NEWSLETTER ' . $right . ', or EMAIL_RELAY ' . $right . ' on this brand']);
        }
        self::$staff = $s;
        self::$brand = $b;
    }

    private static function resolvePublicBrand(array $in): array
    {
        $host = DwDomain::requestHost();
        if ($host === '') {
            self::out(400, ['ok' => false, 'error' => 'unknown site host']);
        }
        $candidates = [$host];
        if (str_starts_with($host, 'www.')) {
            $candidates[] = substr($host, 4);
        } else {
            $candidates[] = 'www.' . $host;
        }
        foreach ($candidates as $cand) {
            $q = self::$db->prepare('SELECT code, domain_name FROM domain WHERE domain_name = ? LIMIT 1');
            $q->execute([$cand]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
            if ($r && !empty($r['code'])) {
                return [(string)$r['code'], $host];
            }
        }
        self::out(404, ['ok' => false, 'error' => 'no brand is registered for this domain']);
        return ['', ''];
    }

    private static function brandPrimaryHost(string $brand): string
    {
        $q = self::$db->prepare("SELECT domain_name FROM domain WHERE code = ? ORDER BY domain_name LIKE 'www.%' ASC, created ASC LIMIT 1");
        $q->execute([$brand]);
        $d = $q->fetchColumn();
        if (is_string($d) && $d !== '') {
            return $d;
        }
        return DwDomain::requestHost() ?: 'app.dwalliance.com';
    }

    private static function rateLimited(string $brand, string $email, string $ip): ?string
    {
        $msg = 'too many signup requests right now; please try again in a minute';
        $q1 = self::$db->prepare(
            "SELECT COUNT(*) FROM newsletter_events e
               JOIN newsletter_subscribers s ON s.id = e.subscriber_id
              WHERE e.brand = ? AND s.email = ? AND e.event = 'subscribe' AND e.created_at >= (NOW() - INTERVAL 1 MINUTE)"
        );
        $q1->execute([$brand, $email]);
        if ((int)$q1->fetchColumn() >= 3) {
            return $msg;
        }
        $q2 = self::$db->prepare(
            "SELECT COUNT(*) FROM newsletter_events e
               JOIN newsletter_subscribers s ON s.id = e.subscriber_id
              WHERE e.brand = ? AND s.email = ? AND e.event = 'subscribe' AND e.created_at >= (NOW() - INTERVAL 1 HOUR)"
        );
        $q2->execute([$brand, $email]);
        if ((int)$q2->fetchColumn() >= 8) {
            return $msg;
        }
        if ($ip !== '') {
            $q3 = self::$db->prepare(
                "SELECT COUNT(*) FROM newsletter_events WHERE ip = ? AND event = 'subscribe' AND created_at >= (NOW() - INTERVAL 1 MINUTE)"
            );
            $q3->execute([$ip]);
            if ((int)$q3->fetchColumn() >= 8) {
                return $msg;
            }
            $q4 = self::$db->prepare(
                "SELECT COUNT(*) FROM newsletter_events WHERE ip = ? AND event = 'subscribe' AND created_at >= (NOW() - INTERVAL 1 HOUR)"
            );
            $q4->execute([$ip]);
            if ((int)$q4->fetchColumn() >= 30) {
                return $msg;
            }
        }
        return null;
    }

    private static function findSubscriberForStaff(array $in): array
    {
        $brand = (string)self::$brand;
        $id = self::cleanText($in['id'] ?? null, 50);
        $email = self::cleanEmail($in['email'] ?? null);
        $hasNlFilter = isset($in['newsletter_id']) || isset($in['slug']) || isset($in['newsletter']);

        if ($id !== null) {
            if ($hasNlFilter) {
                $nl = self::resolveNewsletterForBrand($brand, $in, false, false);
                $q = self::$db->prepare('SELECT * FROM newsletter_subscribers WHERE id = ? AND brand = ? AND newsletter_id = ? LIMIT 1');
                $q->execute([$id, $brand, (string)$nl['id']]);
            } else {
                $q = self::$db->prepare('SELECT * FROM newsletter_subscribers WHERE id = ? AND brand = ? LIMIT 1');
                $q->execute([$id, $brand]);
            }
        } elseif ($email !== null) {
            $nl = self::resolveNewsletterForBrand($brand, $in, true, false);
            $q = self::$db->prepare('SELECT * FROM newsletter_subscribers WHERE email = ? AND brand = ? AND newsletter_id = ? LIMIT 1');
            $q->execute([$email, $brand, (string)$nl['id']]);
        } else {
            self::out(400, ['ok' => false, 'error' => 'id or email is required']);
        }
        $row = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$row) {
            self::out(404, ['ok' => false, 'error' => 'subscriber not found']);
        }
        return $row;
    }

    private static function statusCounts(string $brand, ?string $newsletterId = null): array
    {
        $counts = ['pending' => 0, 'confirmed' => 0, 'unsubscribed' => 0, 'bounced' => 0, 'total' => 0];
        if ($newsletterId !== null) {
            $q = self::$db->prepare('SELECT status, COUNT(*) AS n FROM newsletter_subscribers WHERE brand = ? AND newsletter_id = ? GROUP BY status');
            $q->execute([$brand, $newsletterId]);
        } else {
            $q = self::$db->prepare('SELECT status, COUNT(*) AS n FROM newsletter_subscribers WHERE brand = ? GROUP BY status');
            $q->execute([$brand]);
        }
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $st = (string)$r['status'];
            $n = (int)$r['n'];
            if (array_key_exists($st, $counts)) {
                $counts[$st] = $n;
            }
            $counts['total'] += $n;
        }
        return $counts;
    }

    private static function logEvent(string $brand, ?string $newsletterId, string $subId, string $event, ?string $ip, ?string $detail): void
    {
        $q = self::$db->prepare('INSERT INTO newsletter_events (id, brand, newsletter_id, subscriber_id, event, ip, detail, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $q->execute([Dw::randId(), $brand, $newsletterId, $subId, $event, $ip, $detail !== null ? mb_substr($detail, 0, 255) : null, self::now()]);
    }

    private static function logSend(string $campaignId, string $brand, ?string $newsletterId, string $subId, string $email, string $status, ?string $mid, ?string $err): void
    {
        $q = self::$db->prepare(
            'INSERT INTO newsletter_send_log (id, campaign_id, brand, newsletter_id, subscriber_id, email, status, provider_message_id, error_message, sent_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $q->execute([Dw::randId(), $campaignId, $brand, $newsletterId, $subId, $email, $status, $mid, $err, self::now()]);
    }

    private static function readBody(): array
    {
        $raw = (string)file_get_contents('php://input');
        if ($raw !== '') {
            $dec = json_decode($raw, true);
            if (is_array($dec)) {
                return $dec;
            }
        }
        return is_array($_POST) ? $_POST : [];
    }

    private static function rawBodyIsOneClick(): bool
    {
        $raw = trim((string)file_get_contents('php://input'));
        return stripos($raw, 'List-Unsubscribe=One-Click') !== false;
    }

    private static function wantsJson(): bool
    {
        if (strtolower((string)($_GET['format'] ?? '')) === 'json') {
            return true;
        }
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        return str_contains($accept, 'application/json') && !str_contains($accept, 'text/html');
    }

    private static function tokenParam($v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $s = strtolower(trim($v));
        return preg_match('/^[0-9a-f]{64}$/', $s) ? $s : null;
    }

    private static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    private static function validateSlug(string $v): ?string
    {
        $s = strtolower(trim($v));
        if ($s === '' || strlen($s) > 80) {
            return null;
        }
        return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,78}[a-z0-9])?$/', $s) ? $s : null;
    }

    private static function slugify(string $name): string
    {
        $s = strtolower(trim($name));
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        $s = trim($s, '-');
        if ($s === '') {
            return 'newsletter';
        }
        return substr($s, 0, 80);
    }

    private static function cleanEmail($v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $e = strtolower(trim($v));
        if ($e === '' || strlen($e) > 254 || preg_match('/[\r\n\s<>]/', $e)) {
            return null;
        }
        return filter_var($e, FILTER_VALIDATE_EMAIL) ? $e : null;
    }

    private static function cleanText($v, int $max): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $s = trim(preg_replace('/[\r\n]+/', ' ', $v) ?? '');
        if ($s === '') {
            return null;
        }
        return mb_substr($s, 0, $max);
    }

    private static function cleanLongText($v, int $max): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $s = trim($v);
        if ($s === '') {
            return null;
        }
        return mb_substr($s, 0, $max);
    }

    private static function toBool($v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v)) {
            return $v !== 0;
        }
        if (is_string($v)) {
            return in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'on'], true);
        }
        return false;
    }

    private static function clientIp(): string
    {
        $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($xff !== '') {
            $first = trim(explode(',', $xff)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }
        $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    private static function siteTitle(string $host): string
    {
        $h = preg_replace('/^www\./i', '', $host) ?? $host;
        return $h !== '' ? $h : 'our newsletter';
    }

    private static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private static function out(int $code, array $payload): void
    {
        Dw::jsonOut($code, $payload);
        exit;
    }

    private static function htmlPage(int $code, string $title, string $message, string $host = ''): void
    {
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        $t = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $m = htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $back = $host !== ''
            ? '<p style="margin-top:24px"><a href="https://' . htmlspecialchars($host, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '/" style="color:#2f5a48;font-weight:500">&larr; Back to ' . htmlspecialchars(self::siteTitle($host), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</a></p>'
            : '';
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . $t . '</title>'
            . '<style>body{margin:0;font-family:system-ui,-apple-system,sans-serif;background:#f7f4ee;color:#24332e;display:grid;min-height:100vh;place-items:center;padding:24px}'
            . '.card{background:#fff;border:1px solid #e2ddd3;border-radius:16px;padding:32px;max-width:480px;box-shadow:0 12px 30px rgba(36,51,46,.08)}'
            . 'h1{margin:0 0 12px;font-size:1.5rem}p{margin:0;line-height:1.65;color:#4a5f56}</style></head>'
            . '<body><main class="card"><h1>' . $t . '</h1><p>' . $m . '</p>' . $back . '</main></body></html>';
        exit;
    }

    private static function help(): void
    {
        self::out(200, [
            'ok' => true,
            'module' => 'newsletter',
            'summary' => 'Multi-tenant newsletter module supporting multiple named newsletters per brand (each with its own id, slug, name, description, optional from_email/relay_id, and independent subscriber list), double opt-in, spam trap, rate limiting, one-click unsubscribe, and batched staff sends via /email_relay/.',
            'openapi' => 'https://app.dwalliance.com/openapi/newsletter.json',
            'targeting' => 'Pass newsletter_id, slug, or newsletter (slug or id) on public subscribe and all staff subscriber/send actions. When omitted, actions automatically target the brand\'s default active newsletter for backwards compatibility.',
            'public_actions' => [
                'subscribe' => 'POST /newsletter/ { action: "subscribe", email, name?, newsletter_id? | slug? | newsletter?, source?, website? (leave blank; spam trap) } on the brand domain.',
                'confirm' => 'GET /newsletter/?confirm=<64-hex-token> never confirms by itself (safe for email link scanners): while pending it shows the 1-click "Confirm my subscription" page with a CAPTCHA image (or, with ?format=json, status "pending", captcha_challenge and captcha_svg). The subscription is confirmed only by POST /newsletter/ with confirm=<token> (or ?confirm=<token>, or JSON { action: "confirm", token }) plus captcha_challenge and captcha_answer from that page. A missing, wrong, or expired CAPTCHA answer returns 400 with a fresh CAPTCHA. After confirming, the link keeps working: repeat GET or POST visits return "Already confirmed".',
                'unsubscribe' => 'GET /newsletter/?unsubscribe=<64-hex-token> never unsubscribes by itself (safe for email link scanners): while the subscription is active it shows a 1-click "Unsubscribe" confirmation page with no CAPTCHA (or, with ?format=json, the current status, unsubscribed false and post_required true). The unsubscribe is completed only by POST: the page button (POST /newsletter/ with unsubscribe=<token>), POST /newsletter/?unsubscribe=<token> including RFC 8058 mail-client one-click (body List-Unsubscribe=One-Click), or JSON { action: "unsubscribe", token } or { unsubscribe: "<token>" }. Already unsubscribed links return "Already unsubscribed"; malformed tokens return 400 and unknown tokens 404. All unsubscribe responses send Cache-Control: no-store and X-Robots-Tag: noindex, nofollow. Unsubscribes only from that specific newsletter.',
            ],
            'staff_actions' => [
                'auth' => 'Send session + brand. Requires SUPER_ADMIN, NEWSLETTER <right>, or EMAIL_RELAY <right>.',
                'create_newsletter' => 'POST { action: "create_newsletter", session, brand, name, slug?, description?, from_email?, relay_id?, is_default?: true|false }',
                'list_newsletters' => 'POST { action: "list_newsletters", session, brand, status?: "all|active|archived" } (returns subscriber counts per newsletter)',
                'update_newsletter' => 'POST { action: "update_newsletter", session, brand, newsletter_id | slug, name?, new_slug?, description?, from_email?, relay_id?, is_default?, status?: "active|archived" }',
                'delete_newsletter' => 'POST { action: "delete_newsletter", session, brand, newsletter_id | slug, hard?: false|true } (archives by default; hard:true deletes only if empty)',
                'list' => 'POST { action: "list", session, brand, newsletter_id? | slug?, all_newsletters?: false, status?: "all|pending|confirmed|unsubscribed|bounced", search?, limit?, offset? }',
                'stats' => 'POST { action: "stats", session, brand, newsletter_id? | slug?, all_newsletters?: false }',
                'campaigns' => 'POST { action: "campaigns", session, brand, newsletter_id? | slug?, all_newsletters?: false, limit?, offset? }',
                'add' => 'POST { action: "add", session, brand, newsletter_id? | slug?, email, name?, status?: "confirmed|pending", source? }',
                'unsubscribe' => 'POST { action: "unsubscribe", session, brand, newsletter_id? | slug?, id? | email?, reason? }',
                'mark_bounced' => 'POST { action: "mark_bounced", session, brand, newsletter_id? | slug?, id? | email?, reason? }',
                'delete' => 'POST { action: "delete", session, brand, newsletter_id? | slug?, id? | email? }',
                'send' => 'POST { action: "send", session, brand, newsletter_id? | slug?, subject, text, html?, relay_id?, relay_label?, dry_run?: true|false, batch_size?: 50, offset?: 0, test_email? }',
            ],
        ]);
    }
}
