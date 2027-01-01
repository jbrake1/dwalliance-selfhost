<?php
declare(strict_types=1);
// DW Chat Integration browser extension: server side (production 2026-11-23). Contract: dw-chat-ext/SERVER_CONTRACT.md.
// Reached from DwEdit::route for /_dw/ext/*.
//   app host (app.dwalliance.com; on staging also localhost):
//     GET  /_dw/ext/sites/<site>.json  public, sealed instructions file, strong ETag, 304, no-cache, <= 64 KB
//     POST /_dw/ext/report             anonymous error report: exactly six fields, 204, no IP / User-Agent stored
//   customer host with the editor on (DwPermissions::editorEnabled), same people as /_dw/whoami edit:true:
//     POST /_dw/ext/pass               short-lived editor pass (300 s), X-DW-Ext: 1, same-origin only, no CORS
//     POST /_dw/ext/files              the editor's own /files draft|preview|publish|versions|restore under the
//                                      signed-in person's cookie session; needs X-DW-Pass (a valid pass). No deletes.
// Secrets (root:www-data 640) in /var/lib/app/data: ext.secret (HMAC key for sub and pass), ext-pass-ed25519.key
// (base64 64-byte Ed25519 secret key; optional, adds "sig"). Never logged, never sent.
require_once '/var/www/html/lib/Dw.php';
require_once '/var/www/html/lib/DwDomain.php';
require_once '/var/www/html/lib/DwEdit.php';

final class DwExt
{
    const DATA = '/var/lib/app/data';
    const SECRET = self::DATA . '/ext.secret';
    const SIGN_KEY = self::DATA . '/ext-pass-ed25519.key';
    const SITES = self::DATA . '/ext/sites';
    const REPORTS = self::DATA . '/ext/reports';
    const RL = self::DATA . '/ext/rl';
    const TTL = 300;
    const PASS_PER_MIN = 30;
    const REPORTS_PER_IP_HOUR = 60;
    const REPORTS_PER_DAY = 20000;
    const FILE_ACTIONS = ['draft', 'preview', 'publish', 'versions', 'restore'];   // never delete / discard
    // Production rollout: pass + (optional) GET sites only. report and files stay off.
    const ENABLE_REPORT = false;
    const ENABLE_FILES = false;
    const REPORT_RX = [
        'site' => '/^[a-z0-9_-]{1,32}$/', 'step' => '/^[a-z_]{1,32}$/',
        'extVersion' => '/^[0-9A-Za-z._-]{1,32}$/', 'instructionsVersion' => '/^[0-9A-Za-z._-]{1,32}$/',
        'errorCode' => '/^[a-z0-9_]{1,40}$/',
    ];

    // ------------------------------------------------------------------ helpers
    private static function secret(): string
    {
        $s = trim((string)@file_get_contents(self::SECRET));
        if (strlen($s) < 32) {
            throw new RuntimeException('ext not configured');
        }
        return $s;
    }

    private static function b64u(string $b): string
    {
        return rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
    }

    private static function out(int $code, ?array $p = null, array $headers = []): void
    {
        http_response_code($code);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        foreach ($headers as $h) {
            header($h);
        }
        if ($p !== null) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($p, JSON_UNESCAPED_SLASHES);
        }
        exit;
    }

    private static function err(int $code, string $e): void
    {
        self::out($code, ['ok' => false, 'error' => $e]);
    }

    /** Request host as the browser sent it (lower-case, no port). On staging an alias such as dwalliance.localhost. */
    private static function pageHost(): string
    {
        return DwDomain::requestHost();
    }

    /** X-DW-Ext: 1, POST, and when present Sec-Fetch-Site same-origin and Origin == this host. */
    private static function requireSameOriginExt(string $method): void
    {
        if ($method !== 'POST') {
            self::err(405, 'method_not_allowed');
        }
        if (($_SERVER['HTTP_X_DW_EXT'] ?? '') !== '1') {
            self::err(403, 'missing_header');
        }
        $sfs = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
        if ($sfs !== '' && $sfs !== 'same-origin') {
            self::err(403, 'cross_origin');
        }
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin !== '') {
            $oh = parse_url($origin, PHP_URL_HOST);
            $op = parse_url($origin, PHP_URL_PORT);
            $hp = parse_url('http://' . strtolower((string)($_SERVER['HTTP_HOST'] ?? '')), PHP_URL_PORT);
            // nginx may pass HTTP_HOST without the port (staging through a tunnel); compare ports only when it has one,
            // as markup/index.php does.
            if (!is_string($oh) || strtolower($oh) !== self::pageHost() || ($hp !== null && $op !== $hp)) {
                self::err(403, 'cross_origin');
            }
        }
    }

    /** Session behind the site cookie WITHOUT rolling it (the pass never extends a session). */
    private static function editorSession(string $host, string $brand): ?array
    {
        $c = DwEdit::currentSiteCookie($host);
        if ($c === null) {
            return null;
        }
        $q = Dw::pdo()->prepare('SELECT id, person_id, rights, brand FROM session WHERE id = ?');
        $q->execute([$c['sid']]);
        $s = $q->fetch(PDO::FETCH_ASSOC);
        if (!$s) {
            return null;
        }
        return DwEdit::isEditor($s, $brand, $host) ? $s : null;
    }

    private static function sub(array $s, string $brand): string
    {
        return hash_hmac('sha256', 'sub|' . $s['person_id'] . '|' . $brand, self::secret());
    }

    private static function passMac(string $site, string $sub, int $exp, string $rnd): string
    {
        return hash_hmac('sha256', 'pass|v1|' . $site . '|' . $sub . '|' . $exp . '|' . $rnd, self::secret());
    }

    /** Stateless pass: 32 hex random + 10 hex exp + 64 hex HMAC over (site, sub, exp, random). */
    public static function makePass(string $site, string $sub, int $exp): string
    {
        $rnd = bin2hex(random_bytes(16));
        return $rnd . sprintf('%010x', $exp) . self::passMac($site, $sub, $exp, $rnd);
    }

    /** True when $pass was issued by us for this site and person and has not expired. */
    public static function checkPass(string $pass, string $site, string $sub, ?int $now = null): bool
    {
        if (!preg_match('/^([0-9a-f]{32})([0-9a-f]{10})([0-9a-f]{64})$/', $pass, $m)) {
            return false;
        }
        $exp = (int)hexdec($m[2]);
        $now = $now ?? time();
        if ($exp <= $now || $exp > $now + self::TTL + 5) {
            return false;
        }
        return hash_equals(self::passMac($site, $sub, $exp, $m[1]), $m[3]);
    }

    /** Canonical JSON of {exp, iat, pass, role, site, sub}: sorted keys, no whitespace (= extension lib/util.js canonical()). */
    public static function canonical(array $p): string
    {
        return '{"exp":' . (int)$p['exp'] . ',"iat":' . (int)$p['iat'] . ',"pass":' . json_encode((string)$p['pass'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . ',"role":' . json_encode((string)$p['role'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . ',"site":' . json_encode((string)$p['site'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . ',"sub":' . json_encode((string)$p['sub'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . '}';
    }

    private static function sign(string $msg): ?string
    {
        $raw = @file_get_contents(self::SIGN_KEY);
        if (!is_string($raw) || trim($raw) === '' || !function_exists('sodium_crypto_sign_detached')) {
            return null;
        }
        $sk = base64_decode(trim($raw), true);
        if (!is_string($sk) || strlen($sk) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            return null;
        }
        return self::b64u(sodium_crypto_sign_detached($msg, $sk));
    }

    /** Fixed-window counter in RL dir; key is already a keyed hash (never a raw IP or session id). */
    private static function limited(string $key, int $window, int $max): bool
    {
        if (!is_dir(self::RL)) {
            return false;   // limiter not installed: fail open (the endpoint is still auth-gated)
        }
        $slot = intdiv(time(), $window);
        $f = self::RL . '/' . $key . '.' . $window . '.' . $slot;
        $fh = @fopen($f, 'c+');
        if ($fh === false) {
            return false;
        }
        flock($fh, LOCK_EX);
        $n = (int)stream_get_contents($fh) + 1;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, (string)$n);
        flock($fh, LOCK_UN);
        fclose($fh);
        if (mt_rand(1, 50) === 1) {
            foreach ((array)glob(self::RL . '/*') as $old) {
                if (is_string($old) && @filemtime($old) < time() - 7200) {
                    @unlink($old);
                }
            }
        }
        return $n > $max;
    }

    // ------------------------------------------------------------------ route
    public static function route(array $parts, string $host): void
    {
        $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $op = $parts[2] ?? '';
        try {
            if (DwDomain::isAppHost($host)) {
                if ($op === 'sites' && count($parts) === 4 && in_array($m, ['GET', 'HEAD'], true)) {
                    self::sites((string)$parts[3]);
                }
                if ($op === 'report' && count($parts) === 3) {
                    if (!self::ENABLE_REPORT) {
                        self::err(404, 'not_found');
                    }
                    self::report($m);
                }
                self::err(404, 'not_found');
            }
            $ops = ['pass'];
            if (self::ENABLE_FILES) {
                $ops[] = 'files';
            }
            if (count($parts) !== 3 || !in_array($op, $ops, true)) {
                self::err(404, 'not_found');
            }
            $brand = DwDomain::brandForHost($host, [Dw::class, 'pdo']);
            require_once '/var/www/html/lib/DwPermissions.php';
            if ($brand === null || !DwPermissions::editorEnabled($brand, $host)) {
                self::err(404, 'not_found');
            }
            self::requireSameOriginExt($m);
            $s = self::editorSession($host, $brand);
            if ($s === null) {
                self::err(403, 'not_editor');
            }
            $site = self::pageHost();
            $sub = self::sub($s, $brand);
            if ($op === 'pass') {
                self::pass($s, $site, $sub);
            }
            self::files($s, $site, $sub);
        } catch (Throwable $e) {
            error_log('dw_ext: ' . get_class($e));
            self::err(503, 'unavailable');
        }
    }

    // ------------------------------------------------------------------ 1. instructions
    private static function sites(string $file): void
    {
        if (!preg_match('/^([a-z0-9_-]{1,32})\.json$/', $file, $mm)) {
            self::err(404, 'not_found');
        }
        $path = self::SITES . '/' . $mm[1] . '.json';
        $body = is_file($path) ? @file_get_contents($path) : false;
        if (!is_string($body) || $body === '' || strlen($body) > 65536) {
            self::err(404, 'not_found');
        }
        $etag = '"' . hash('sha256', $body) . '"';
        header('Cache-Control: no-cache');
        header('ETag: ' . $etag);
        header('Access-Control-Allow-Origin: *');
        header('X-Content-Type-Options: nosniff');
        $inm = (string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
        if ($inm !== '' && in_array($etag, array_map('trim', explode(',', $inm)), true)) {
            http_response_code(304);
            exit;
        }
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Length: ' . strlen($body));
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            echo $body;
        }
        exit;
    }

    // ------------------------------------------------------------------ 2. pass
    private static function pass(array $s, string $site, string $sub): void
    {
        if (self::limited(hash_hmac('sha256', 'rl-pass|' . $s['id'], self::secret()), 60, self::PASS_PER_MIN)) {
            self::out(429, ['ok' => false, 'error' => 'rate_limited'], ['Retry-After: 60']);
        }
        $now = time();
        $p = ['ok' => true, 'pass' => '', 'site' => $site, 'sub' => $sub, 'role' => 'editor', 'iat' => $now, 'exp' => $now + self::TTL, 'now' => $now];
        $p['pass'] = self::makePass($site, $sub, $p['exp']);
        $sig = self::sign(self::canonical($p));
        if ($sig !== null) {
            $p['sig'] = $sig;
        }
        self::out(200, $p, ['Vary: Cookie']);
    }

    // ------------------------------------------------------------------ 4b. editor /files actions
    private static function files(array $s, string $site, string $sub): void
    {
        if (!self::checkPass((string)($_SERVER['HTTP_X_DW_PASS'] ?? ''), $site, $sub)) {
            self::err(403, 'bad_pass');
        }
        if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) {
            self::err(415, 'json_only');
        }
        $raw = (string)file_get_contents('php://input');
        $j = json_decode($raw, true);
        if (!is_array($j)) {
            self::err(400, 'bad_json');
        }
        $action = strtolower(trim((string)($j['action'] ?? '')));
        if (!in_array($action, self::FILE_ACTIONS, true)) {
            self::err(400, 'action_not_allowed');
        }
        if (array_key_exists('session', $j) || array_key_exists('brand', $j)) {
            self::err(400, 'field_not_allowed');
        }
        // Hand over to /files with the person's own session (the editor never sees the session id).
        header('Cache-Control: no-store');
        $_GET = [];
        $_COOKIE['session'] = (string)$s['id'];
        require '/var/www/html/files/index.php';
        exit;
    }

    /** Peer address; behind our own proxy (private peer) the last X-Forwarded-For hop, which that proxy added. */
    private static function clientIp(): string
    {
        $peer = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        $private = filter_var($peer, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        if ($private && $xff !== '') {
            $hops = array_map('trim', explode(',', $xff));
            return (string)end($hops);
        }
        return $peer;
    }

    // ------------------------------------------------------------------ 3. reports
    /** Validates a decoded report body; returns the six fields or null. Exactly the six fields: anything extra is refused. */
    public static function cleanReport($j): ?array
    {
        if (!is_array($j) || array_is_list($j) || count($j) !== 6) {
            return null;
        }
        $out = [];
        foreach (self::REPORT_RX as $k => $rx) {
            if (!isset($j[$k]) || !is_string($j[$k]) || !preg_match($rx, $j[$k])) {
                return null;
            }
            $out[$k] = $j[$k];
        }
        if (!isset($j['ts']) || !is_int($j['ts']) || $j['ts'] < 1700000000 || $j['ts'] > 4102444800) {
            return null;
        }
        $out['ts'] = $j['ts'];
        return $out;
    }

    private static function report(string $m): void
    {
        if ($m !== 'POST') {
            self::err(405, 'method_not_allowed');
        }
        $raw = (string)file_get_contents('php://input', false, null, 0, 1025);
        if (strlen($raw) > 1024) {
            self::err(413, 'too_large');
        }
        $r = self::cleanReport(json_decode($raw, true));
        if ($r === null) {
            self::err(400, 'bad_report');
        }
        // Per-IP limit: keyed hash of IP + hour only, file removed after two hours; the IP itself is never written.
        $ip = self::clientIp();
        if (self::limited(hash_hmac('sha256', 'rl-rep|' . $ip, self::secret()), 3600, self::REPORTS_PER_IP_HOUR)
            || self::limited('global-reports', 86400, self::REPORTS_PER_DAY)) {
            self::out(429, null, ['Retry-After: 3600']);
        }
        if (is_dir(self::REPORTS)) {
            $f = self::REPORTS . '/' . gmdate('Y-m-d') . '.json';
            $fh = @fopen($f, 'c+');
            if ($fh !== false) {
                flock($fh, LOCK_EX);
                $c = json_decode((string)stream_get_contents($fh), true);
                $c = is_array($c) ? $c : [];
                $key = implode('|', [$r['site'], $r['step'], $r['errorCode'], $r['instructionsVersion'], $r['extVersion']]);
                $c[$key] = (int)($c[$key] ?? 0) + 1;
                ftruncate($fh, 0);
                rewind($fh);
                fwrite($fh, json_encode($c, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
                flock($fh, LOCK_UN);
                fclose($fh);
            }
        }
        self::out(204);
    }
}
