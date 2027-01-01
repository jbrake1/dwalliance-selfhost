<?php
declare(strict_types=1);
// Email relay (2026-12-17, issue #124): per-brand pass-through sending through the brand's own SMTP server or
// provider (Gmail first: smtp.gmail.com 587 STARTTLS or 465 SSL with a Google App Password).
//
// Secrets: auth_secret_enc / oauth_access_token_enc are AES-256-GCM ("v1:" + base64(iv 12 | tag 16 | ciphertext)),
// with additional data binding the ciphertext to its brand, relay id and column, so a value copied to another row
// will not decrypt. The 32-byte key is base64 in /var/lib/app/data/email_relay.key (or env DW_EMAIL_RELAY_KEY), never
// in the database or the repository. Every node that serves /email_relay/ needs the same key.
//
// SSRF: the SMTP host is resolved and every address must be public (no loopback, private, link-local, CGNAT,
// multicast, reserved, IPv4-mapped). The connection goes to the checked address (no second lookup), TLS checks the
// certificate against the host name. Ports 25, 465, 587, 2525 only. /var/lib/app/data/email_relay.json (outside the
// repo and the database) may add, for staging tests only:
//   {"allow_hosts": ["172.18.0.1"], "allow_ports": [12587], "ca_file": "/var/lib/app/data/email_relay_ca.pem"}
// plus optional helo, deny_cidrs, connect_timeout (10), io_timeout (30).
// Production should have no allow_hosts or allow_ports.
//
// Zero dependencies: plain PHP streams + openssl.
require_once '/var/www/html/lib/Dw.php';

final class DwEmailRelayError extends RuntimeException
{
    public function __construct(string $message, public readonly int $http = 502, public readonly string $kind = 'smtp')
    {
        parent::__construct($message);
    }
}

final class DwEmailRelay
{
    public const KEY_FILE = '/var/lib/app/data/email_relay.key';
    public const CONFIG_FILE = '/var/lib/app/data/email_relay.json';
    public const PROVIDERS = ['smtp', 'gmail_oauth', 'resend', 'postmark', 'sendgrid', 'ses', 'mailtrap', 'mailersend', 'smtp2go'];
    public const REST_PROVIDERS = ['postmark', 'mailtrap', 'mailersend', 'smtp2go'];
    public const REST_ENDPOINTS = [
        'postmark'   => 'https://api.postmarkapp.com/email',
        'mailtrap'   => 'https://send.api.mailtrap.io/api/send',
        'mailersend' => 'https://api.mailersend.com/v1/email',
        'smtp2go'    => 'https://api.smtp2go.com/v3/email/send',
    ];
    public const REST_DEFAULT_AUTH = [
        'postmark'   => 'api_key',
        'mailtrap'   => 'bearer_token',
        'mailersend' => 'bearer_token',
        'smtp2go'    => 'api_key',
    ];
    public const ENCRYPTIONS = ['starttls', 'ssl', 'none'];
    public const AUTH_TYPES = ['plain_login', 'api_key', 'bearer_token', 'oauth2', 'none'];
    public const SMTP_PORTS = [25, 465, 587, 2525];
    private const BLOCKED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
        '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
        '::/128', '::1/128', '::ffff:0:0/96', '64:ff9b::/96', '100::/64', '2001:db8::/32', 'fc00::/7', 'fe80::/10', 'ff00::/8',
    ];

    private static ?array $config = null;
    /** @var string[] values that must never appear in an error message */
    private static array $redact = [];

    public static function config(): array
    {
        if (self::$config === null) {
            $j = is_readable(self::CONFIG_FILE) ? json_decode((string)@file_get_contents(self::CONFIG_FILE), true) : null;
            self::$config = is_array($j) ? $j : [];
        }
        return self::$config;
    }

    public static function setConfigForTest(?array $c): void
    {
        self::$config = $c;
    }

    private static function cfgList(string $k): array
    {
        $v = self::config()[$k] ?? [];
        return array_values(array_filter(array_map(fn($x) => is_scalar($x) ? trim((string)$x) : '', is_array($v) ? $v : [$v]), fn($x) => $x !== ''));
    }

    private static function cfgInt(string $k, int $def, int $min, int $max): int
    {
        $v = self::config()[$k] ?? null;
        return is_numeric($v) ? max($min, min($max, (int)$v)) : $def;
    }

    // ---- encryption ----------------------------------------------------------------------------------------------

    private static function key(): string
    {
        $raw = getenv('DW_EMAIL_RELAY_KEY');
        if (!is_string($raw) || $raw === '') {
            $raw = is_readable(self::KEY_FILE) ? (string)@file_get_contents(self::KEY_FILE) : '';
        }
        $k = base64_decode(trim($raw), true);
        if ($k === false || strlen($k) !== 32) {
            throw new DwEmailRelayError('the email relay encryption key is not set up on this server', 503, 'key');
        }
        return $k;
    }

    public static function keyReady(): bool
    {
        try {
            self::key();
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public static function aad(string $brand, string $id, string $field): string
    {
        return 'dw-email-relay|v1|' . $field . '|' . $brand . '|' . $id;
    }

    public static function encrypt(string $plain, string $aad): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if (!is_string($ct) || strlen($tag) !== 16) {
            throw new DwEmailRelayError('could not encrypt the secret', 500, 'key');
        }
        return 'v1:' . base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(string $enc, string $aad): string
    {
        $b = str_starts_with($enc, 'v1:') ? base64_decode(substr($enc, 3), true) : false;
        if (!is_string($b) || strlen($b) < 29) {
            throw new DwEmailRelayError('the stored secret is not in a known format; set auth_secret again', 500, 'key');
        }
        $pt = openssl_decrypt(substr($b, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16), $aad);
        if (!is_string($pt)) {
            throw new DwEmailRelayError('the stored secret could not be decrypted on this server (key differs or the row was changed); set auth_secret again', 500, 'key');
        }
        return $pt;
    }

    // ---- SSRF ----------------------------------------------------------------------------------------------------

    /** Lower-case host name or IP literal, or null when it is not one. */
    public static function hostSyntax(string $h): ?string
    {
        $h = strtolower(trim($h));
        if (preg_match('/^\[([0-9a-f:.]+)\]$/', $h, $m)) {
            $h = $m[1];
        }
        if ($h === '' || strlen($h) > 253) {
            return null;
        }
        if (filter_var($h, FILTER_VALIDATE_IP) !== false) {
            return $h;
        }
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        return preg_match('/^' . $label . '(?:\.' . $label . ')+$/', $h) && !preg_match('/\.(local|localhost|internal|lan|home|corp|localdomain)$/', $h) ? $h : null;
    }

    private static function cidrMatch(string $ip, string $cidr): bool
    {
        [$net, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        $a = @inet_pton($ip);
        $b = @inet_pton((string)$net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return false;
        }
        $bits = $bits === null ? strlen($a) * 8 : (int)$bits;
        $full = intdiv($bits, 8);
        if (substr($a, 0, $full) !== substr($b, 0, $full)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xff << (8 - $rest)) & 0xff;
        return (ord($a[$full]) & $mask) === (ord($b[$full]) & $mask);
    }

    private static function inList(string $ip, array $list): bool
    {
        foreach ($list as $c) {
            if (self::cidrMatch($ip, $c)) {
                return true;
            }
        }
        return false;
    }

    public static function ipBlocked(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return true;
        }
        if (self::inList($ip, self::cfgList('allow_hosts'))) {
            return false;
        }
        if (self::inList($ip, self::cfgList('deny_cidrs')) || self::inList($ip, self::BLOCKED)) {
            return true;
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    public static function portAllowed(int $port): bool
    {
        return in_array($port, self::SMTP_PORTS, true) || in_array((string)$port, self::cfgList('allow_ports'), true);
    }

    public static function allowedPorts(): array
    {
        $p = array_unique(array_merge(self::SMTP_PORTS, array_map('intval', self::cfgList('allow_ports'))));
        sort($p);
        return $p;
    }

    /** Every address the host resolves to; throws (400) unless all are allowed. Returns them IPv4 first. */
    public static function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips = [$host];
        } else {
            $v4 = @gethostbynamel($host . '.');
            $ips = is_array($v4) ? $v4 : [];
            foreach (@dns_get_record($host . '.', DNS_AAAA) ?: [] as $r) {
                if (isset($r['ipv6'])) {
                    $ips[] = (string)$r['ipv6'];
                }
            }
            $ips = array_values(array_unique($ips));
        }
        if ($ips === []) {
            throw new DwEmailRelayError('host ' . $host . ' does not resolve', 400, 'host');
        }
        foreach ($ips as $ip) {
            if (self::ipBlocked($ip)) {
                throw new DwEmailRelayError('host ' . $host . ' is not allowed: it points at a private, loopback, link-local or reserved address', 400, 'ssrf');
            }
        }
        usort($ips, fn($a, $b) => (int)str_contains($a, ':') <=> (int)str_contains($b, ':'));
        return $ips;
    }

    // ---- message -------------------------------------------------------------------------------------------------

    public static function headerText(string $s): string
    {
        if (preg_match('/^[\x20-\x7e]*$/', $s)) {
            return $s;
        }
        return mb_encode_mimeheader($s, 'UTF-8', 'B', "\r\n", 9);
    }

    public static function mailbox(?string $name, string $email): string
    {
        $name = trim((string)$name);
        if ($name === '') {
            return $email;
        }
        if (preg_match('/^[\x20-\x7e]*$/', $name)) {
            return '"' . addcslashes($name, '"\\') . '" <' . $email . '>';
        }
        return mb_encode_mimeheader($name, 'UTF-8', 'B', "\r\n", 6) . ' <' . $email . '>';
    }

    private static function crlf(string $s): string
    {
        return (string)preg_replace("/\r\n|\r|\n/", "\r\n", $s);
    }

    /**
     * $m: from_name, from_email, reply_to, to (string), cc (list), subject, text, html (optional).
     * Returns [message_id (no brackets), data (CRLF, not yet dot-stuffed)]. Bcc is never a header.
     */
    public static function buildMessage(array $m): array
    {
        $from = (string)$m['from_email'];
        $domain = substr((string)strrchr($from, '@'), 1) ?: DwBrand::domain();
        $mid = bin2hex(random_bytes(16)) . '@' . $domain;
        $h = [
            'Date: ' . date('r'),
            'From: ' . self::mailbox($m['from_name'] ?? null, $from),
        ];
        if (!empty($m['reply_to'])) {
            $h[] = 'Reply-To: ' . $m['reply_to'];
        }
        $h[] = 'To: ' . $m['to'];
        if (!empty($m['cc'])) {
            $h[] = 'Cc: ' . implode(', ', $m['cc']);
        }
        $h[] = 'Subject: ' . self::headerText((string)$m['subject']);
        $h[] = 'Message-ID: <' . $mid . '>';
        $h[] = 'MIME-Version: 1.0';
        $h[] = 'X-Mailer: ' . DwBrand::name() . ' email relay';
        $text = quoted_printable_encode(self::crlf((string)$m['text']));
        $html = isset($m['html']) && $m['html'] !== null && $m['html'] !== '' ? quoted_printable_encode(self::crlf((string)$m['html'])) : null;
        if ($html === null) {
            $h[] = 'Content-Type: text/plain; charset=UTF-8';
            $h[] = 'Content-Transfer-Encoding: quoted-printable';
            $body = $text;
        } else {
            $b = '=_dw_' . bin2hex(random_bytes(12));
            $h[] = 'Content-Type: multipart/alternative; boundary="' . $b . '"';
            $body = "This is a multi-part message in MIME format.\r\n\r\n"
                . '--' . $b . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . $text . "\r\n"
                . '--' . $b . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . $html . "\r\n"
                . '--' . $b . "--\r\n";
        }
        return [$mid, implode("\r\n", $h) . "\r\n\r\n" . $body];
    }

    public static function dotStuff(string $data): string
    {
        $data = self::crlf($data);
        $data = (string)preg_replace('/(^|\r\n)\./', '$1..', $data);
        if (!str_ends_with($data, "\r\n")) {
            $data .= "\r\n";
        }
        return $data . ".\r\n";
    }

    // ---- SMTP ----------------------------------------------------------------------------------------------------

    /** Server text made safe for logs and API output: printable, short, secrets removed. */
    public static function clean(string $s): string
    {
        foreach (self::$redact as $r) {
            if ($r !== '' && strlen($r) >= 3) {
                $s = str_replace($r, '[redacted]', $s);
            }
        }
        $s = trim((string)preg_replace('/[^\x20-\x7e]+/', ' ', $s));
        return strlen($s) > 300 ? substr($s, 0, 297) . '...' : $s;
    }

    /**
     * Talk SMTP to the relay. $relay: host, port, encryption, auth_type, auth_username. $secret: plain secret or null.
     * $env: null = connect, TLS and AUTH only (no message). Otherwise from, rcpts (list), data (unstuffed).
     * Returns the server's final reply text. Throws DwEmailRelayError (502 or 400) with a safe message.
     */
    public static function smtp(array $relay, ?string $secret, ?array $env): string
    {
        $host = (string)$relay['host'];
        $port = (int)$relay['port'];
        $enc = (string)$relay['encryption'];
        $auth = (string)$relay['auth_type'];
        $user = (string)($relay['auth_username'] ?? '');
        self::$redact = array_values(array_filter([(string)$secret, base64_encode((string)$secret), base64_encode("\0" . $user . "\0" . (string)$secret)]));
        if (!self::portAllowed($port)) {
            throw new DwEmailRelayError('port ' . $port . ' is not allowed (use ' . implode(', ', self::allowedPorts()) . ')', 400, 'ssrf');
        }
        if (in_array($auth, ['bearer_token', 'oauth2'], true)) {
            throw new DwEmailRelayError('auth_type ' . $auth . ' is not built yet for SMTP; use plain_login (Gmail: App Password)', 501, 'not_implemented');
        }
        $needAuth = in_array($auth, ['plain_login', 'api_key'], true);
        if ($needAuth && $enc === 'none' && empty(self::config()['allow_auth_without_tls'])) {
            throw new DwEmailRelayError('refusing to send a password without TLS: use encryption starttls or ssl', 400, 'tls');
        }
        if ($needAuth && ($secret === null || $secret === '' || $user === '')) {
            throw new DwEmailRelayError('auth_username and auth_secret are required for auth_type ' . $auth, 400, 'auth');
        }
        $ips = self::resolve($host);
        $ip = $ips[0];
        $ssl = [
            'peer_name' => $host,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => filter_var($host, FILTER_VALIDATE_IP) === false,
            'disable_compression' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];
        $ca = (string)(self::config()['ca_file'] ?? '');
        if ($ca !== '' && is_readable($ca)) {
            $ssl['cafile'] = $ca;
        }
        $ctx = stream_context_create(['ssl' => $ssl]);
        $target = (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . ':' . $port;
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client(($enc === 'ssl' ? 'ssl://' : 'tcp://') . $target, $errno, $errstr, self::cfgInt('connect_timeout', 10, 1, 60), STREAM_CLIENT_CONNECT, $ctx);
        if (!is_resource($fp)) {
            $why = $errstr !== '' ? self::clean($errstr) : ($enc === 'ssl' ? 'TLS handshake failed (certificate not trusted, wrong host name, or the port does not speak SSL)' : 'connection failed');
            throw new DwEmailRelayError('could not connect to ' . $host . ':' . $port . ($enc === 'ssl' ? ' over SSL' : '') . ': ' . $why, 502, 'connect');
        }
        stream_set_timeout($fp, self::cfgInt('io_timeout', 30, 5, 120));
        $read = function () use ($fp): array {
            $lines = [];
            while (true) {
                $l = fgets($fp, 4096);
                if ($l === false) {
                    $meta = stream_get_meta_data($fp);
                    throw new DwEmailRelayError(!empty($meta['timed_out']) ? 'the SMTP server did not answer in time' : 'the SMTP server closed the connection', 502, 'protocol');
                }
                $l = rtrim($l, "\r\n");
                $lines[] = $l;
                if (count($lines) > 100) {
                    throw new DwEmailRelayError('the SMTP server sent too many lines', 502, 'protocol');
                }
                if (strlen($l) < 4 || $l[3] !== '-') {
                    return [(int)substr($l, 0, 3), $lines];
                }
            }
        };
        $write = function (string $s) use ($fp): void {
            while ($s !== '') {
                $n = @fwrite($fp, $s);
                if ($n === false || $n === 0) {
                    throw new DwEmailRelayError('could not write to the SMTP server', 502, 'protocol');
                }
                $s = (string)substr($s, $n);
            }
        };
        $expect = function (array $ok, string $step, string $kind = 'smtp') use ($read): array {
            [$code, $lines] = $read();
            if (!in_array($code, $ok, true)) {
                $text = implode(' ', array_map(fn($l) => strlen($l) > 4 ? substr($l, 4) : $l, $lines));
                throw new DwEmailRelayError($step . ' failed: ' . $code . ' ' . self::clean($text), 502, $kind);
            }
            return $lines;
        };
        $caps = function (array $lines): array {
            $c = [];
            foreach (array_slice($lines, 1) as $l) {
                $c[] = strtoupper(trim(substr($l, 4)));
            }
            return $c;
        };
        $helo = (string)(self::config()['helo'] ?? '');
        if (self::hostSyntax($helo) === null) {
            $helo = DwBrand::appHost();
        }
        try {
            $expect([220], 'greeting', 'connect');
            $write('EHLO ' . $helo . "\r\n");
            $cap = $caps($expect([250], 'EHLO'));
            if ($enc === 'starttls') {
                if (!in_array('STARTTLS', $cap, true)) {
                    throw new DwEmailRelayError('the server does not offer STARTTLS on port ' . $port . ' (use encryption ssl for port 465)', 502, 'tls');
                }
                $write("STARTTLS\r\n");
                $expect([220], 'STARTTLS', 'tls');
                $ok = @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
                if ($ok !== true) {
                    throw new DwEmailRelayError('TLS handshake failed after STARTTLS (certificate not trusted or wrong host name)', 502, 'tls');
                }
                $write('EHLO ' . $helo . "\r\n");
                $cap = $caps($expect([250], 'EHLO after STARTTLS'));
            }
            if ($needAuth) {
                $mechs = [];
                foreach ($cap as $c) {
                    if (preg_match('/^AUTH[ =](.*)$/', $c, $m)) {
                        $mechs = array_merge($mechs, preg_split('/\s+/', trim($m[1])) ?: []);
                    }
                }
                if (in_array('PLAIN', $mechs, true)) {
                    $write('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $secret) . "\r\n");
                    $expect([235], 'authentication', 'auth');
                } elseif (in_array('LOGIN', $mechs, true)) {
                    $write("AUTH LOGIN\r\n");
                    $expect([334], 'authentication', 'auth');
                    $write(base64_encode($user) . "\r\n");
                    $expect([334], 'authentication', 'auth');
                    $write(base64_encode((string)$secret) . "\r\n");
                    $expect([235], 'authentication', 'auth');
                } else {
                    throw new DwEmailRelayError('the server offers no AUTH PLAIN or LOGIN' . ($enc === 'none' ? ' (it may need TLS first)' : ''), 502, 'auth');
                }
            }
            $final = 'connected' . ($needAuth ? ' and authenticated' : '');
            if ($env !== null) {
                $write('MAIL FROM:<' . $env['from'] . ">\r\n");
                $expect([250], 'MAIL FROM', 'sender');
                foreach ($env['rcpts'] as $r) {
                    $write('RCPT TO:<' . $r . ">\r\n");
                    $expect([250, 251], 'RCPT TO ' . $r, 'recipient');
                }
                $write("DATA\r\n");
                $expect([354], 'DATA');
                $write(self::dotStuff((string)$env['data']));
                $lines = $expect([250], 'message');
                $final = self::clean(substr((string)end($lines), 4));
            }
            try {
                $write("QUIT\r\n");
                @fgets($fp, 512);
            } catch (Throwable) {
            }
            return $final;
        } catch (DwEmailRelayError $e) {
            try {
                @fwrite($fp, "QUIT\r\n");
            } catch (Throwable) {
            }
            throw $e;
        } finally {
            @fclose($fp);
            self::$redact = [];
        }
    }

    // ---- REST providers (refs #126) ------------------------------------------------------------------------------

    public static function isRestProvider(string $provider): bool
    {
        return in_array($provider, self::REST_PROVIDERS, true);
    }

    /** Hardcoded official HTTPS endpoint, with staging-only override from email_relay.json rest_endpoints. */
    public static function restEndpoint(string $provider): string
    {
        if (!isset(self::REST_ENDPOINTS[$provider])) {
            throw new DwEmailRelayError('provider_type ' . $provider . ' is not a supported REST provider', 501, 'not_implemented');
        }
        $overrides = self::config()['rest_endpoints'] ?? null;
        if (is_array($overrides) && isset($overrides[$provider]) && is_string($overrides[$provider])) {
            $u = trim($overrides[$provider]);
            if (preg_match('#^https?://#i', $u)) {
                return $u;
            }
        }
        return self::REST_ENDPOINTS[$provider];
    }

    /** UTF-8 mailbox format for JSON REST APIs (no MIME header encoding needed). */
    public static function restMailbox(?string $name, string $email): string
    {
        $name = trim((string)$name);
        if ($name === '') {
            return $email;
        }
        return '"' . addcslashes($name, '"\\') . '" <' . $email . '>';
    }

    /**
     * HTTP POST JSON with strict TLS verification, redirects disabled, and bounded timeouts.
     * Uses curl when loaded, falling back to PHP streams.
     * Returns ['status' => int, 'headers' => array<string,string>, 'body' => string].
     */
    private static function httpPostJson(string $provider, string $url, array $headers, array $payload): array
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new DwEmailRelayError('could not encode ' . $provider . ' request payload', 500, 'provider');
        }
        $connectTimeout = self::cfgInt('rest_connect_timeout', 10, 2, 30);
        $totalTimeout = self::cfgInt('rest_timeout', 20, 5, 60);
        $ca = self::config()['ca_file'] ?? null;
        $caFile = (is_string($ca) && $ca !== '' && is_readable($ca)) ? $ca : null;

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new DwEmailRelayError('could not initialize HTTP client for ' . $provider, 502, 'connect');
            }
            $respHeaders = [];
            $opts = [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $json,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                CURLOPT_TIMEOUT => $totalTimeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => preg_replace('/[^A-Za-z0-9._-]/', '-', DwBrand::name()) . '-Email-Relay/1.0',
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                    $len = strlen($line);
                    $pos = strpos($line, ':');
                    if ($pos !== false) {
                        $k = strtolower(trim(substr($line, 0, $pos)));
                        $v = trim(substr($line, $pos + 1));
                        if ($k !== '') {
                            $respHeaders[$k] = $v;
                        }
                    }
                    return $len;
                },
            ];
            if ($caFile !== null) {
                $opts[CURLOPT_CAINFO] = $caFile;
            }
            curl_setopt_array($ch, $opts);
            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if ($errno !== 0 || !is_string($body)) {
                throw new DwEmailRelayError('could not reach ' . $provider . ': ' . self::clean($err !== '' ? $err : 'network error'), 502, 'connect');
            }
            return ['status' => $status, 'headers' => $respHeaders, 'body' => $body];
        }

        // Stream fallback if curl extension is unavailable
        $ssl = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ];
        if ($caFile !== null) {
            $ssl['cafile'] = $caFile;
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", array_merge($headers, ['User-Agent: ' . preg_replace('/[^A-Za-z0-9._-]/', '-', DwBrand::name()) . '-Email-Relay/1.0'])),
                'content' => $json,
                'timeout' => $totalTimeout,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
            'ssl' => $ssl,
        ]);
        $errMsg = '';
        set_error_handler(static function (int $no, string $str) use (&$errMsg): bool {
            $errMsg = $str;
            return true;
        });
        $body = @file_get_contents($url, false, $ctx);
        restore_error_handler();
        if (!is_string($body)) {
            throw new DwEmailRelayError('could not reach ' . $provider . ': ' . self::clean($errMsg !== '' ? $errMsg : 'network error'), 502, 'connect');
        }
        $status = 0;
        $respHeaders = [];
        foreach (($http_response_header ?? []) as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $hm)) {
                $status = (int)$hm[1];
            } elseif (($pos = strpos($line, ':')) !== false) {
                $k = strtolower(trim(substr($line, 0, $pos)));
                $v = trim(substr($line, $pos + 1));
                if ($k !== '') {
                    $respHeaders[$k] = $v;
                }
            }
        }
        return ['status' => $status, 'headers' => $respHeaders, 'body' => $body];
    }

    /**
     * Send one message through a native REST transactional email provider (postmark, mailtrap, mailersend, smtp2go).
     * $m: from_name, from_email, reply_to, to (string), cc (list), bcc (list), subject, text (?string), html (?string).
     * Returns ['message_id' => ?string, 'reply' => string]. Throws DwEmailRelayError (502/400/501) with secret-free message.
     */
    public static function restSend(array $relay, ?string $secret, array $m): array
    {
        $provider = (string)$relay['provider_type'];
        if (!self::isRestProvider($provider)) {
            throw new DwEmailRelayError('provider_type ' . $provider . ' is not a supported REST provider', 501, 'not_implemented');
        }
        if ($secret === null || $secret === '') {
            throw new DwEmailRelayError('auth_secret (API key/token) is required for provider_type ' . $provider, 400, 'auth');
        }
        self::$redact = array_values(array_filter([$secret, base64_encode($secret)]));
        try {
            $url = self::restEndpoint($provider);
            $fromEmail = (string)$m['from_email'];
            $fromName = trim((string)($m['from_name'] ?? ''));
            $replyTo = trim((string)($m['reply_to'] ?? ''));
            $to = (string)$m['to'];
            $cc = array_values(array_filter($m['cc'] ?? [], fn($e) => is_string($e) && $e !== ''));
            $bcc = array_values(array_filter($m['bcc'] ?? [], fn($e) => is_string($e) && $e !== ''));
            $subject = (string)$m['subject'];
            $text = isset($m['text']) && $m['text'] !== '' ? (string)$m['text'] : null;
            $html = isset($m['html']) && $m['html'] !== '' ? (string)$m['html'] : null;

            $headers = ['Accept: application/json', 'Content-Type: application/json'];
            $payload = [];

            if ($provider === 'postmark') {
                $headers[] = 'X-Postmark-Server-Token: ' . $secret;
                $payload = [
                    'From' => self::restMailbox($fromName, $fromEmail),
                    'To' => $to,
                    'Subject' => $subject,
                ];
                if ($cc !== []) {
                    $payload['Cc'] = implode(', ', $cc);
                }
                if ($bcc !== []) {
                    $payload['Bcc'] = implode(', ', $bcc);
                }
                if ($replyTo !== '') {
                    $payload['ReplyTo'] = $replyTo;
                }
                if ($text !== null) {
                    $payload['TextBody'] = $text;
                }
                if ($html !== null) {
                    $payload['HtmlBody'] = $html;
                }
            } elseif ($provider === 'mailtrap') {
                $headers[] = 'Authorization: Bearer ' . $secret;
                $fromObj = ['email' => $fromEmail];
                if ($fromName !== '') {
                    $fromObj['name'] = $fromName;
                }
                $payload = [
                    'from' => $fromObj,
                    'to' => [['email' => $to]],
                    'subject' => $subject,
                ];
                if ($cc !== []) {
                    $payload['cc'] = array_map(fn($e) => ['email' => $e], $cc);
                }
                if ($bcc !== []) {
                    $payload['bcc'] = array_map(fn($e) => ['email' => $e], $bcc);
                }
                if ($replyTo !== '') {
                    $payload['headers'] = ['Reply-To' => $replyTo];
                }
                if ($text !== null) {
                    $payload['text'] = $text;
                }
                if ($html !== null) {
                    $payload['html'] = $html;
                }
            } elseif ($provider === 'mailersend') {
                $headers[] = 'Authorization: Bearer ' . $secret;
                $fromObj = ['email' => $fromEmail];
                if ($fromName !== '') {
                    $fromObj['name'] = $fromName;
                }
                $payload = [
                    'from' => $fromObj,
                    'to' => [['email' => $to]],
                    'subject' => $subject,
                ];
                if ($cc !== []) {
                    $payload['cc'] = array_map(fn($e) => ['email' => $e], $cc);
                }
                if ($bcc !== []) {
                    $payload['bcc'] = array_map(fn($e) => ['email' => $e], $bcc);
                }
                if ($replyTo !== '') {
                    $payload['reply_to'] = ['email' => $replyTo];
                }
                if ($text !== null) {
                    $payload['text'] = $text;
                }
                if ($html !== null) {
                    $payload['html'] = $html;
                }
            } elseif ($provider === 'smtp2go') {
                $headers[] = 'X-Smtp2go-Api-Key: ' . $secret;
                $payload = [
                    'sender' => self::restMailbox($fromName, $fromEmail),
                    'to' => [$to],
                    'subject' => $subject,
                ];
                if ($cc !== []) {
                    $payload['cc'] = $cc;
                }
                if ($bcc !== []) {
                    $payload['bcc'] = $bcc;
                }
                if ($text !== null) {
                    $payload['text_body'] = $text;
                }
                if ($html !== null) {
                    $payload['html_body'] = $html;
                }
                if ($replyTo !== '') {
                    $payload['custom_headers'] = [['header' => 'Reply-To', 'value' => $replyTo]];
                }
            }

            $res = self::httpPostJson($provider, $url, $headers, $payload);
            $status = $res['status'];
            $body = $res['body'];
            $respHeaders = $res['headers'];
            $j = $body !== '' ? json_decode($body, true) : null;
            $is2xx = $status >= 200 && $status < 300;
            $errKind = in_array($status, [401, 403], true) ? 'auth' : 'provider';

            if ($provider === 'postmark') {
                if ($is2xx && is_array($j) && isset($j['ErrorCode']) && (int)$j['ErrorCode'] === 0) {
                    $mid = isset($j['MessageID']) && is_string($j['MessageID']) && trim($j['MessageID']) !== '' ? trim($j['MessageID']) : null;
                    $msg = isset($j['Message']) && is_string($j['Message']) ? self::clean($j['Message']) : 'OK';
                    return ['message_id' => $mid, 'reply' => 'HTTP ' . $status . ' ' . $msg];
                }
                $detail = is_array($j) && isset($j['Message']) && is_string($j['Message'])
                    ? $j['Message'] . (isset($j['ErrorCode']) ? ' (ErrorCode ' . (int)$j['ErrorCode'] . ')' : '')
                    : ($body !== '' ? $body : 'unexpected response');
                throw new DwEmailRelayError('postmark rejected the message (HTTP ' . $status . '): ' . self::clean($detail), 502, $errKind);
            }

            if ($provider === 'mailtrap') {
                if ($is2xx && is_array($j) && ($j['success'] ?? false) === true) {
                    $mid = (isset($j['message_ids']) && is_array($j['message_ids']) && isset($j['message_ids'][0]) && is_scalar($j['message_ids'][0]))
                        ? trim((string)$j['message_ids'][0])
                        : null;
                    return ['message_id' => $mid !== '' ? $mid : null, 'reply' => 'HTTP ' . $status . ' OK'];
                }
                $detail = '';
                if (is_array($j)) {
                    if (isset($j['errors']) && is_array($j['errors'])) {
                        $detail = implode('; ', array_map(fn($x) => is_scalar($x) ? (string)$x : json_encode($x), $j['errors']));
                    } elseif (isset($j['message']) && is_string($j['message'])) {
                        $detail = $j['message'];
                    }
                }
                if ($detail === '') {
                    $detail = $body !== '' ? $body : 'unexpected response';
                }
                throw new DwEmailRelayError('mailtrap rejected the message (HTTP ' . $status . '): ' . self::clean($detail), 502, $errKind);
            }

            if ($provider === 'mailersend') {
                if ($is2xx) {
                    $mid = isset($respHeaders['x-message-id']) && trim($respHeaders['x-message-id']) !== ''
                        ? trim($respHeaders['x-message-id'])
                        : null;
                    return ['message_id' => $mid, 'reply' => 'HTTP ' . $status . ' Accepted'];
                }
                $detail = '';
                if (is_array($j) && isset($j['message']) && is_string($j['message'])) {
                    $detail = $j['message'];
                    if (isset($j['errors']) && is_array($j['errors'])) {
                        $parts = [];
                        foreach ($j['errors'] as $ek => $ev) {
                            $parts[] = $ek . ': ' . (is_array($ev) ? implode(', ', array_map('strval', $ev)) : (string)$ev);
                        }
                        if ($parts !== []) {
                            $detail .= ' (' . implode('; ', $parts) . ')';
                        }
                    }
                }
                if ($detail === '') {
                    $detail = $body !== '' ? $body : 'unexpected response';
                }
                throw new DwEmailRelayError('mailersend rejected the message (HTTP ' . $status . '): ' . self::clean($detail), 502, $errKind);
            }

            // smtp2go
            $data = is_array($j) && is_array($j['data'] ?? null) ? $j['data'] : null;
            if ($is2xx && $data !== null && (int)($data['succeeded'] ?? 0) >= 1 && (int)($data['failed'] ?? 0) === 0) {
                $mid = isset($data['email_id']) && is_scalar($data['email_id']) && trim((string)$data['email_id']) !== ''
                    ? trim((string)$data['email_id'])
                    : null;
                return ['message_id' => $mid, 'reply' => 'HTTP ' . $status . ' OK'];
            }
            $detail = '';
            if ($data !== null) {
                if (isset($data['error']) && is_string($data['error']) && $data['error'] !== '') {
                    $detail = $data['error'];
                } elseif (isset($data['failures']) && is_array($data['failures']) && $data['failures'] !== []) {
                    $detail = implode('; ', array_map(fn($x) => is_scalar($x) ? (string)$x : json_encode($x), $data['failures']));
                }
            }
            if ($detail === '' && is_array($j) && isset($j['message']) && is_string($j['message'])) {
                $detail = $j['message'];
            }
            if ($detail === '') {
                $detail = $body !== '' ? $body : 'unexpected response';
            }
            throw new DwEmailRelayError('smtp2go rejected the message (HTTP ' . $status . '): ' . self::clean($detail), 502, $errKind);
        } finally {
            self::$redact = [];
        }
    }

    // ---- EMAIL_RELAY rights (refs #124) ---------------------------------------------------------------------------
    // Same statements as DwEmail::grantRights / revokeRights (033 pattern). Each grant or revoke is archived to
    // data_access_history and the person's session.rights are refreshed, all in one transaction.
    public const MODULE = 'EMAIL_RELAY';
    public const RIGHTS = ['CREATE', 'READ', 'UPDATE', 'DELETE'];

    /** /permissions grant_email_relay: EMAIL_RELAY CREATE/READ/UPDATE/DELETE for one person on one brand. */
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

    /** /permissions revoke_email_relay: removes EMAIL_RELAY rights from one person on one brand. */
    public static function revokeRights(PDO $db, string $personId, string $brand): int
    {
        $db->beginTransaction();
        try {
            $q = $db->prepare("SELECT id FROM data_access WHERE person_id = ? AND brand = ? AND module_name = 'EMAIL_RELAY'");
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
