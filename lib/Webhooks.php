<?php
/**
 * lib/Webhooks.php — outbound webhooks: signed, queued, retried, logged.
 *
 * Endpoints (an https address, the events it wants, a signing secret) are
 * managed in Studio → Webhooks. When a domain event fires (Events::emit), one
 * delivery row per subscribed endpoint is queued. Nothing is sent inside the
 * request that emitted the event: on PHP-FPM / LiteSpeed the queue is tried
 * after the response has been flushed; everywhere else tasks/cron.php (every
 * five minutes) or db/webhooks_run.php sends it.
 *
 * Each POST carries (docs/webhooks.md has PHP and Node verification):
 *   X-AV-Event, X-AV-Event-Id, X-AV-Delivery, X-AV-Timestamp,
 *   X-AV-Signature: sha256=hex(HMAC_SHA256("{timestamp}.{raw body}", secret))
 *   X-AV-Signature-Previous: the same with the old secret, for a day after a rotation.
 * Body: {"id","event","created_at","site","data":{…}} (+ "at", an alias of created_at kept for old receivers).
 *
 * Safety:
 *   · only https, and only to public addresses — every resolved address is
 *     checked (private, loopback, link-local, CGNAT, multicast, metadata are
 *     refused) and cURL is pinned to the checked address; redirects are not followed;
 *   · short timeouts (3s connect, 8s total); exponential backoff with a cap;
 *   · an endpoint that fails PAUSE_AFTER attempts in a row is paused, the
 *     Super Admins are emailed, and the trail records it; resuming re-queues what it held;
 *   · '*' means every event in Events::catalog(), never an internal one, and
 *     NEVER lists events that are not sent to any endpoint at all.
 */
declare(strict_types=1);

final class Webhooks
{
    /** Attempts before a delivery is given up on. */
    const MAX_ATTEMPTS = 8;
    /** Backoff: BASE · FACTOR^(attempt−1) seconds, never more than CAP (1m, 4m, 16m, 64m, ~4h, then 6h). */
    const BACKOFF_BASE = 60;
    const BACKOFF_FACTOR = 4;
    const BACKOFF_CAP = 21600;
    /** Failed attempts in a row (across deliveries) that pause an endpoint. */
    const PAUSE_AFTER = 10;
    const CONNECT_TIMEOUT = 3;
    const TIMEOUT = 8;
    /** A row being sent is leased for this long; a crashed sender's row is picked up after it. */
    const LEASE = 120;
    /** After a rotation the old secret also signs (X-AV-Signature-Previous) for this long. */
    const ROTATE_GRACE = 86400;
    /** Receivers should refuse a timestamp further than this from their clock. */
    const TOLERANCE = 300;
    /** Delivered and given-up rows are kept this long. */
    const KEEP_DAYS = 30;
    /** One queue run stops starting new sends after this many seconds. */
    const RUN_BUDGET = 60;
    /** Never sent to any endpoint, whatever it subscribes to: sign-in, security and settings internals. */
    const NEVER = ['auth.', 'security.', 'superadmin.', 'member.password.', 'settings.'];

    /** Test seams. transport: fn(string $url, array $headers, string $body, array $opt): array{code:int, error?:string, body?:string}. */
    public static $transport = null;
    /** resolver: fn(string $host): list<string> of IP addresses. */
    public static $resolver = null;
    /** notifier: fn(array $endpoint, string $reason): void — replaces the email when set. */
    public static $notifier = null;
    /** Clock (unix seconds) for tests; null is the real time. */
    public static ?int $now = null;

    private static array $flushIds = [];
    private static bool $flushRegistered = false;

    public static function available(): bool
    {
        return class_exists('Database');
    }

    private static function now(): int { return self::$now ?? time(); }
    private static function ts(?int $t = null): string { return gmdate('Y-m-d H:i:s', $t ?? self::now()); }

    /* ── schema (the ladder has it too: db/migrations/0003_webhook_safety) ── */
    private static function ddl(): string
    {
        return "CREATE TABLE IF NOT EXISTS webhook_endpoints (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            url VARCHAR(500) NOT NULL DEFAULT '',
            secret VARCHAR(120) NOT NULL DEFAULT '',
            events VARCHAR(500) NOT NULL DEFAULT '*',
            enabled INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            secret_prev VARCHAR(120) NOT NULL DEFAULT '',
            secret_prev_until VARCHAR(32) NOT NULL DEFAULT '',
            consecutive_failures INTEGER NOT NULL DEFAULT 0,
            paused_at VARCHAR(32) NOT NULL DEFAULT '',
            paused_reason VARCHAR(300) NOT NULL DEFAULT '',
            last_success_at VARCHAR(32) NOT NULL DEFAULT '',
            last_failure_at VARCHAR(32) NOT NULL DEFAULT '',
            created_by VARCHAR(160) NOT NULL DEFAULT ''
        );
        CREATE TABLE IF NOT EXISTS webhook_deliveries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            endpoint_id INTEGER NOT NULL,
            event VARCHAR(80) NOT NULL DEFAULT '',
            payload TEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            attempts INTEGER NOT NULL DEFAULT 0,
            last_code INTEGER NOT NULL DEFAULT 0,
            last_error VARCHAR(300) NOT NULL DEFAULT '',
            next_attempt_at VARCHAR(32) NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now')),
            duration_ms INTEGER NOT NULL DEFAULT 0,
            is_test INTEGER NOT NULL DEFAULT 0
        );";
    }

    public static function ensure(?PDO $pdo = null): void
    {
        static $done = false;
        $db = $pdo ?: Database::pdo();
        if ($done && $pdo === null) return;
        /* Creates what is missing and adds the columns an older table lacks. */
        Database::syncTablesFromDdl($db, self::ddl(), null, 'webhooks');
        Database::ensureIndex($db, 'idx_wh_deliv_status', 'webhook_deliveries', 'status, next_attempt_at');
        Database::ensureIndex($db, 'idx_wh_deliv_endpoint', 'webhook_deliveries', 'endpoint_id, id');
        if ($pdo === null) $done = true;
    }

    /* ══ Signing ═══════════════════════════════════════════════════════════ */

    /** The X-AV-Signature value for a body sent at $timestamp. */
    public static function sign(string $secret, string $timestamp, string $body): string
    {
        return 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /**
     * What a receiver does (the reference for docs/webhooks.md): the timestamp is
     * recent, and the signature over "{timestamp}.{raw body}" matches in constant time.
     */
    public static function verify(string $secret, string $body, string $timestamp, string $signature, int $tolerance = self::TOLERANCE, ?int $now = null): bool
    {
        if ($secret === '' || !ctype_digit($timestamp)) return false;
        if (abs(($now ?? time()) - (int) $timestamp) > $tolerance) return false;
        return hash_equals(self::sign($secret, $timestamp, $body), trim($signature));
    }

    /** Exponential and capped: attempt 1 → 60s, 2 → 240s, 3 → 960s … never above BACKOFF_CAP. */
    public static function backoffSeconds(int $attempt): int
    {
        $attempt = max(1, $attempt);
        $s = self::BACKOFF_BASE * (self::BACKOFF_FACTOR ** min($attempt - 1, 20));
        return (int) min(self::BACKOFF_CAP, $s);
    }

    /* ══ Where a webhook may go ════════════════════════════════════════════ */

    /** Local development only: AV_WEBHOOKS_ALLOW_LOCAL=1 on a non-production host lets http(s)://localhost through. */
    private static function localAllowed(): bool
    {
        if (getenv('AV_WEBHOOKS_ALLOW_LOCAL') !== '1') return false;
        return !(function_exists('av_is_prod') && av_is_prod());
    }

    /**
     * Is $url somewhere a webhook may be sent?
     * @return array{ok:bool, error?:string, pin?:string}
     */
    public static function checkUrl(string $url): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 500 || preg_match('/\s/', $url)) return ['ok' => false, 'error' => 'Enter the full https:// address of the endpoint (up to 500 characters, no spaces).'];
        $p = parse_url($url);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $host = strtolower(trim((string) ($p['host'] ?? ''), '[]'));
        if ($host === '' || !in_array($scheme, ['http', 'https'], true)) return ['ok' => false, 'error' => 'Enter the full https:// address of the endpoint.'];
        $isLocalName = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($isLocalName && self::localAllowed()) return ['ok' => true, 'pin' => ''];
        if ($scheme !== 'https') return ['ok' => false, 'error' => 'Use an https:// address. Over plain http the payload and its signature travel in the clear.'];
        if ($isLocalName || preg_match('/(^|\.)(localhost|local|internal|localdomain|home\.arpa)$/', $host)) {
            return ['ok' => false, 'error' => 'That address is this server or a private network. Webhooks go only to public addresses.'];
        }
        $port = (int) ($p['port'] ?? 443);
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            if (!preg_match('/^[a-z0-9.\-]+$/', $host)) return ['ok' => false, 'error' => 'That host name is not valid.'];
            $ips = self::resolve($host);
            if (!$ips) return ['ok' => false, 'error' => 'That host name does not resolve. Check the address.'];
        }
        foreach ($ips as $ip) {
            if (!self::publicIp($ip)) return ['ok' => false, 'error' => 'That address is on a private, loopback or reserved network. Webhooks go only to public addresses.'];
        }
        $pin = filter_var($host, FILTER_VALIDATE_IP) ? '' : $host . ':' . $port . ':' . (str_contains($ips[0], ':') ? '[' . $ips[0] . ']' : $ips[0]);
        return ['ok' => true, 'pin' => $pin];
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        if (is_callable(self::$resolver)) return array_values(array_map('strval', (array) (self::$resolver)($host)));
        $ips = [];
        foreach (@dns_get_record($host, DNS_A + DNS_AAAA) ?: [] as $r) {
            if (!empty($r['ip'])) $ips[] = (string) $r['ip'];
            if (!empty($r['ipv6'])) $ips[] = (string) $r['ipv6'];
        }
        if (!$ips) { $one = @gethostbynamel($host); if ($one) $ips = $one; }
        return array_values(array_unique($ips));
    }

    /** True only for a public, routable address. */
    public static function publicIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) return false;
        if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return self::publicIp(substr($ip, 7));
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return false;
        /* The flags above miss ranges that matter here (CGNAT, benchmarking, NAT64, docs), and vary by PHP version. */
        $blocked = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            ? ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24',
               '192.0.2.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4']
            : ['::/127', '64:ff9b::/96', '100::/64', '2001:db8::/32', 'fc00::/7', 'fe80::/10', 'ff00::/8'];
        foreach ($blocked as $cidr) if (self::inCidr($ip, $cidr)) return false;
        return true;
    }

    private static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $a = @inet_pton($ip); $b = @inet_pton($net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
        $bits = (int) $bits; $bytes = intdiv($bits, 8); $rem = $bits % 8;
        if (strncmp($a, $b, $bytes) !== 0) return false;
        if ($rem === 0) return true;
        $mask = (0xFF << (8 - $rem)) & 0xFF;
        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }

    /* ══ Events ════════════════════════════════════════════════════════════ */

    /** May $event ever leave the site? */
    public static function deliverable(string $event): bool
    {
        foreach (self::NEVER as $pre) if (str_starts_with($event, $pre)) return false;
        return (bool) preg_match('/^[a-z][a-z0-9_.\-]{1,79}$/', $event);
    }

    /** Does an endpoint's subscription list take $event? '*' is the catalogue; 'engage.*' a prefix; else exact. */
    public static function subscribes(string $events, string $event): bool
    {
        if (!self::deliverable($event)) return false;
        $subs = array_filter(array_map('trim', explode(',', $events)));
        if (!$subs) $subs = ['*'];
        $catalog = class_exists('Events') ? Events::catalog() : [];
        foreach ($subs as $s) {
            if ($s === '*' && isset($catalog[$event])) return true;
            if ($s === $event) return true;
            if (str_ends_with($s, '.*') && strlen($s) > 2 && str_starts_with($event, substr($s, 0, -1))) return true;
        }
        return false;
    }

    /** Enabled endpoints subscribed to $event. */
    private static function endpointsForEvent(PDO $db, string $event): array
    {
        $out = [];
        foreach ($db->query('SELECT id, events FROM webhook_endpoints WHERE enabled = 1')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $ep) {
            if (self::subscribes((string) $ep['events'], $event)) $out[] = $ep;
        }
        return $out;
    }

    /** The body every delivery of one event carries. */
    public static function envelope(string $event, array $data, ?string $id = null): string
    {
        $at = gmdate('c', self::now());
        return (string) json_encode([
            'id'         => $id ?? 'evt_' . bin2hex(random_bytes(12)),
            'event'      => $event,
            'created_at' => $at,
            'site'       => defined('SITE_URL') ? SITE_URL : '',
            'data'       => (object) $data,
            'at'         => $at,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /* ── dispatch: queue only; the send happens after the response or on the cron tick ── */
    public static function dispatch(string $event, array $payload): void
    {
        if (!self::available() || !self::deliverable($event)) return;
        $db = Database::pdo();
        self::ensure();
        $endpoints = self::endpointsForEvent($db, $event);
        if (!$endpoints) return;
        $body = self::envelope($event, $payload);
        $now = self::ts();
        $ins = $db->prepare('INSERT INTO webhook_deliveries (endpoint_id, event, payload, status, next_attempt_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?)');
        foreach ($endpoints as $ep) {
            $ins->execute([(int) $ep['id'], $event, $body, 'pending', $now, $now, $now]);
            self::$flushIds[] = (int) $db->lastInsertId();
        }
        self::scheduleFlush();
    }

    /**
     * Try the queued rows once the response has gone — only where the server can
     * finish the response first (PHP-FPM, LiteSpeed). Anywhere else (mod_php, the
     * CLI, a test) the rows wait for the cron tick, so the request is never held up.
     */
    private static function scheduleFlush(): void
    {
        if (self::$flushRegistered || PHP_SAPI === 'cli' || self::$transport !== null) return;
        $finish = function_exists('fastcgi_finish_request') ? 'fastcgi_finish_request' : (function_exists('litespeed_finish_request') ? 'litespeed_finish_request' : null);
        if ($finish === null) return;
        self::$flushRegistered = true;
        register_shutdown_function(static function () use ($finish): void {
            @$finish();
            $start = time();
            foreach (array_slice(array_unique(self::$flushIds), 0, 10) as $id) {
                if (time() - $start > 20) break;
                try { self::deliver($id); } catch (Throwable $e) { /* the cron tick retries */ }
            }
        });
    }

    /* ══ Delivery ══════════════════════════════════════════════════════════ */

    /** Deliver one queued row if it is due and nobody else holds it. True on a 2xx. */
    public static function deliver(int $deliveryId): bool
    {
        if (!self::available()) return false;
        $db = Database::pdo(); self::ensure();
        $now = self::ts();
        /* Claim it: only one sender (the post-response flush, a cron tick, a button) gets a row. */
        $claim = $db->prepare("UPDATE webhook_deliveries SET status = 'sending', next_attempt_at = ?, updated_at = ? WHERE id = ? AND status IN ('pending','failed','sending') AND next_attempt_at <= ?");
        $claim->execute([self::ts(self::now() + self::LEASE), $now, $deliveryId, $now]);
        if ($claim->rowCount() !== 1) return false;

        $d = $db->prepare('SELECT * FROM webhook_deliveries WHERE id = ?'); $d->execute([$deliveryId]);
        $row = $d->fetch(PDO::FETCH_ASSOC);
        $ep = self::endpointRow($db, (int) $row['endpoint_id']);
        if (!$ep) { self::finish($db, $deliveryId, 'dead', 0, 'The endpoint was deleted.', (int) $row['attempts'], 0); return false; }
        if ((int) $ep['enabled'] !== 1) { self::finish($db, $deliveryId, 'held', 0, 'Held while the endpoint is paused; resuming it sends this.', (int) $row['attempts'], 0); return false; }

        $r = self::send($ep, (string) $row['event'], $deliveryId, (string) $row['payload']);
        $attempts = (int) $row['attempts'] + 1;
        $isTest = (int) $row['is_test'] === 1;
        if ($r['ok']) {
            self::finish($db, $deliveryId, 'success', $r['code'], '', $attempts, $r['ms']);
            if (!$isTest) $db->prepare('UPDATE webhook_endpoints SET consecutive_failures = 0, last_success_at = ? WHERE id = ?')->execute([$now, (int) $ep['id']]);
            return true;
        }
        if ($isTest) { self::finish($db, $deliveryId, 'dead', $r['code'], $r['error'], $attempts, $r['ms']); return false; }
        if ($attempts >= self::MAX_ATTEMPTS) self::finish($db, $deliveryId, 'dead', $r['code'], $r['error'], $attempts, $r['ms']);
        else self::finish($db, $deliveryId, 'failed', $r['code'], $r['error'], $attempts, $r['ms'], self::ts(self::now() + self::backoffSeconds($attempts)));
        self::noteFailure($db, $ep, $r['error'] !== '' ? $r['error'] : 'HTTP ' . $r['code']);
        return false;
    }

    private static function endpointRow(PDO $db, int $id): ?array
    {
        $e = $db->prepare('SELECT * FROM webhook_endpoints WHERE id = ?'); $e->execute([$id]);
        return $e->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function finish(PDO $db, int $id, string $status, int $code, string $err, int $attempts, int $ms, string $next = ''): void
    {
        $db->prepare('UPDATE webhook_deliveries SET status = ?, last_code = ?, last_error = ?, attempts = ?, next_attempt_at = ?, duration_ms = ?, updated_at = ? WHERE id = ?')
           ->execute([$status, $code, mb_substr($err, 0, 280), $attempts, $next, $ms, self::ts(), $id]);
    }

    /** One more failure in a row; at PAUSE_AFTER the endpoint is paused and people are told. */
    private static function noteFailure(PDO $db, array $ep, string $why): void
    {
        $id = (int) $ep['id'];
        $db->prepare('UPDATE webhook_endpoints SET consecutive_failures = consecutive_failures + 1, last_failure_at = ? WHERE id = ?')->execute([self::ts(), $id]);
        $n = (int) $db->query('SELECT consecutive_failures FROM webhook_endpoints WHERE id = ' . $id)->fetchColumn();
        if ($n < self::PAUSE_AFTER) return;
        $reason = 'Paused after ' . $n . ' failed attempts in a row. Last error: ' . mb_substr($why, 0, 160);
        $st = $db->prepare('UPDATE webhook_endpoints SET enabled = 0, paused_at = ?, paused_reason = ? WHERE id = ? AND enabled = 1');
        $st->execute([self::ts(), $reason, $id]);
        if ($st->rowCount() !== 1) return;   // someone else paused it first, and told people
        $db->prepare("UPDATE webhook_deliveries SET status = 'held', last_error = 'Held while the endpoint is paused; resuming it sends this.', next_attempt_at = '' WHERE endpoint_id = ? AND status IN ('pending','failed')")->execute([$id]);
        if (class_exists('AdminAudit')) { try { AdminAudit::log('webhooks', 'endpoint_paused', 'webhook:' . $id, (string) $ep['url'] . ' — ' . $reason, null, 'system'); } catch (Throwable $e) {} }
        $ep['paused_reason'] = $reason;
        self::tell($ep, $reason);
    }

    private static function tell(array $ep, string $reason): void
    {
        if (is_callable(self::$notifier)) { try { (self::$notifier)($ep, $reason); } catch (Throwable $e) {} return; }
        if (!class_exists('Mailer')) return;
        $to = class_exists('AdminRoles') ? AdminRoles::superadmins() : [];
        $by = strtolower((string) ($ep['created_by'] ?? ''));
        if (filter_var($by, FILTER_VALIDATE_EMAIL)) $to[] = $by;
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $title = 'A webhook endpoint was paused';
        $html = '<p><b>' . $h($title) . '</b></p><p>' . $h((string) $ep['url']) . '</p><p>' . $h($reason) . '</p>'
              . '<p>Nothing more is sent to it, and what was waiting is held. Fix the receiver, send a test event from Studio → Webhooks, then choose Resume endpoint; the held deliveries go out then.</p>';
        foreach (array_unique($to) as $addr) {
            try { Mailer::send($addr, $title, $html); } catch (Throwable $e) { error_log('[webhooks] pause mail: ' . $e->getMessage()); }
        }
    }

    /**
     * POST the signed body. Never throws.
     * @return array{ok:bool, code:int, error:string, ms:int}
     */
    private static function send(array $ep, string $event, int $deliveryId, string $body): array
    {
        $url = (string) $ep['url'];
        $chk = self::checkUrl($url);
        if (!$chk['ok']) return ['ok' => false, 'code' => 0, 'error' => 'Not sent: ' . $chk['error'], 'ms' => 0];
        $ts = (string) self::now();
        $evId = (string) (json_decode($body, true)['id'] ?? '');
        $headers = [
            'Content-Type: application/json',
            'User-Agent: Afrovanguard-Webhooks/2.0',
            'X-AV-Event: ' . $event,
            'X-AV-Event-Id: ' . $evId,
            'X-AV-Delivery: ' . $deliveryId,
            'X-AV-Timestamp: ' . $ts,
            'X-AV-Signature: ' . self::sign((string) $ep['secret'], $ts, $body),
        ];
        if ((string) ($ep['secret_prev'] ?? '') !== '' && (string) ($ep['secret_prev_until'] ?? '') > self::ts()) {
            $headers[] = 'X-AV-Signature-Previous: ' . self::sign((string) $ep['secret_prev'], $ts, $body);
        }
        $t0 = microtime(true);
        $snip = '';
        if (is_callable(self::$transport)) {
            try { $r = (array) (self::$transport)($url, $headers, $body, ['pin' => $chk['pin'], 'connect_timeout' => self::CONNECT_TIMEOUT, 'timeout' => self::TIMEOUT]); }
            catch (Throwable $e) { $r = ['code' => 0, 'error' => $e->getMessage()]; }
            $code = (int) ($r['code'] ?? 0); $err = (string) ($r['error'] ?? ''); $snip = (string) ($r['body'] ?? '');
        } elseif (!function_exists('curl_init')) {
            return ['ok' => false, 'code' => 0, 'error' => 'cURL is not installed on this server.', 'ms' => 0];
        } else {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_RESOLVE        => $chk['pin'] !== '' ? [$chk['pin']] : [],
                CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
                CURLOPT_TIMEOUT        => self::TIMEOUT,
                CURLOPT_NOSIGNAL       => true,
                CURLOPT_COOKIEFILE     => '',
                CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$snip): int {
                    if (strlen($snip) < 300) $snip .= substr($chunk, 0, 300 - strlen($snip));
                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = $ok === false ? (string) curl_error($ch) : '';
            curl_close($ch);
        }
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $good = $code >= 200 && $code < 300;
        if (!$good && $err === '') {
            $err = $code >= 300 && $code < 400 ? 'HTTP ' . $code . ': redirects are not followed; save the final address instead.'
                 : ($code > 0 ? 'HTTP ' . $code . (trim($snip) !== '' ? ': ' . preg_replace('/\s+/', ' ', trim(strip_tags($snip))) : '') : 'No response.');
        }
        return ['ok' => $good, 'code' => $code, 'error' => $good ? '' : $err, 'ms' => $ms];
    }

    /** Process due deliveries (cron, the Studio's button). */
    public static function runQueue(int $max = 50): array
    {
        if (!self::available()) return ['processed' => 0, 'ok' => 0];
        $db = Database::pdo(); self::ensure();
        $sel = $db->prepare("SELECT id FROM webhook_deliveries WHERE status IN ('pending','failed','sending') AND next_attempt_at <= ? ORDER BY id ASC LIMIT " . max(1, min(500, $max)));
        $sel->execute([self::ts()]);
        $ids = array_map('intval', $sel->fetchAll(PDO::FETCH_COLUMN));
        $ok = 0; $done = 0; $start = time();
        foreach ($ids as $id) {
            if (time() - $start > self::RUN_BUDGET) break;
            $done++;
            if (self::deliver($id)) $ok++;
        }
        /* Keep the log a log: delivered and given-up rows go after KEEP_DAYS. */
        try { $db->prepare("DELETE FROM webhook_deliveries WHERE status IN ('success','dead') AND updated_at < ?")->execute([self::ts(self::now() - self::KEEP_DAYS * 86400)]); }
        catch (Throwable $e) {}
        return ['processed' => $done, 'ok' => $ok];
    }

    /* ══ Studio actions (each audited) ═════════════════════════════════════ */

    /** Clean a subscription list: '*', exact names and 'prefix.*'; nothing that may never be sent. */
    private static function cleanEvents($in): array
    {
        $list = is_array($in) ? $in : explode(',', (string) $in);
        $out = [];
        foreach ($list as $e) {
            $e = strtolower(trim((string) $e));
            if ($e === '') continue;
            if ($e === '*') return ['ok' => true, 'events' => '*'];
            $name = str_ends_with($e, '.*') ? substr($e, 0, -2) . '.x' : $e;
            if (!self::deliverable($name)) return ['ok' => false, 'error' => '"' . $e . '" is not an event that can be sent to an endpoint.'];
            $out[$e] = true;
        }
        $joined = implode(',', array_keys($out));
        if (strlen($joined) > 500) return ['ok' => false, 'error' => 'Too many events picked. Choose "All events" or fewer events.'];
        return ['ok' => true, 'events' => $out ? $joined : '*'];
    }

    /**
     * Add (no id) or change an endpoint. A new endpoint gets a generated secret,
     * returned here once; an existing one keeps its secret (rotateSecret changes it).
     */
    public static function endpointSave(array $in, ?string $actor = null): array
    {
        if (!self::available()) return ['ok' => false, 'error' => 'Webhooks are unavailable.'];
        $db = Database::pdo(); self::ensure();
        $url = trim((string) ($in['url'] ?? ''));
        $chk = self::checkUrl($url);
        if (!$chk['ok']) return ['ok' => false, 'error' => $chk['error']];
        $ev = self::cleanEvents($in['events'] ?? '*');
        if (!$ev['ok']) return $ev;
        $enabled = !array_key_exists('enabled', $in) || !empty($in['enabled']) ? 1 : 0;
        $id = (int) ($in['id'] ?? 0);
        if ($id > 0) {
            $old = self::endpointRow($db, $id);
            if (!$old) return ['ok' => false, 'error' => 'That endpoint no longer exists.'];
            $db->prepare('UPDATE webhook_endpoints SET url = ?, events = ?, enabled = ? WHERE id = ?')->execute([$url, $ev['events'], $enabled, $id]);
            if ($enabled && (int) $old['enabled'] !== 1) self::reopen($db, $id);
            if (!$enabled && (int) $old['enabled'] === 1) $db->prepare("UPDATE webhook_endpoints SET paused_at = ?, paused_reason = 'Turned off in the Studio.' WHERE id = ?")->execute([self::ts(), $id]);
            if (class_exists('AdminAudit')) AdminAudit::log('webhooks', 'endpoint_changed', 'webhook:' . $id, $url, null, $actor,
                ['url' => [(string) $old['url'], $url], 'events' => [(string) $old['events'], $ev['events']], 'enabled' => [(int) $old['enabled'], $enabled]]);
            return ['ok' => true, 'id' => $id];
        }
        $secret = 'whsec_' . bin2hex(random_bytes(24));
        $by = $actor ?? (function_exists('av_admin_actor') ? (string) av_admin_actor() : '');
        $db->prepare('INSERT INTO webhook_endpoints (url, secret, events, enabled, created_at, created_by) VALUES (?,?,?,?,?,?)')
           ->execute([$url, $secret, $ev['events'], $enabled, self::ts(), mb_substr($by, 0, 160)]);
        $id = (int) $db->lastInsertId();
        if (class_exists('AdminAudit')) AdminAudit::log('webhooks', 'endpoint_added', 'webhook:' . $id, $url . ' · ' . $ev['events'], null, $actor);
        return ['ok' => true, 'id' => $id, 'secret' => $secret];
    }

    /** Back on: the failure count starts again and what was held is queued now. */
    private static function reopen(PDO $db, int $id): int
    {
        $db->prepare("UPDATE webhook_endpoints SET enabled = 1, consecutive_failures = 0, paused_at = '', paused_reason = '' WHERE id = ?")->execute([$id]);
        $st = $db->prepare("UPDATE webhook_deliveries SET status = 'pending', attempts = 0, next_attempt_at = ?, last_error = '' WHERE endpoint_id = ? AND status = 'held'");
        $st->execute([self::ts(), $id]);
        return $st->rowCount();
    }

    public static function resume(int $id, ?string $actor = null): array
    {
        if (!self::available()) return ['ok' => false, 'error' => 'Webhooks are unavailable.'];
        $db = Database::pdo(); self::ensure();
        $ep = self::endpointRow($db, $id);
        if (!$ep) return ['ok' => false, 'error' => 'That endpoint no longer exists.'];
        if ((int) $ep['enabled'] === 1) return ['ok' => false, 'error' => 'That endpoint is already on.'];
        $requeued = self::reopen($db, $id);
        if (class_exists('AdminAudit')) AdminAudit::log('webhooks', 'endpoint_resumed', 'webhook:' . $id, $ep['url'] . ' · ' . $requeued . ' held deliveries queued', null, $actor);
        return ['ok' => true, 'requeued' => $requeued];
    }

    /** A new secret, returned once. The old one also signs (X-AV-Signature-Previous) for ROTATE_GRACE. */
    public static function rotateSecret(int $id, ?string $actor = null): array
    {
        if (!self::available()) return ['ok' => false, 'error' => 'Webhooks are unavailable.'];
        $db = Database::pdo(); self::ensure();
        $ep = self::endpointRow($db, $id);
        if (!$ep) return ['ok' => false, 'error' => 'That endpoint no longer exists.'];
        $secret = 'whsec_' . bin2hex(random_bytes(24));
        $until = self::ts(self::now() + self::ROTATE_GRACE);
        $db->prepare('UPDATE webhook_endpoints SET secret = ?, secret_prev = ?, secret_prev_until = ? WHERE id = ?')->execute([$secret, (string) $ep['secret'], $until, $id]);
        if (class_exists('AdminAudit')) AdminAudit::log('webhooks', 'secret_rotated', 'webhook:' . $id, (string) $ep['url'] . ' · old secret also signs until ' . $until . ' UTC', null, $actor);
        return ['ok' => true, 'secret' => $secret, 'previous_until' => $until];
    }

    /**
     * Send a signed webhook.test to ONE endpoint now, and record it. Works on a
     * paused endpoint (so a fix can be checked before resuming) and never counts
     * toward pausing.
     */
    public static function sendTest(int $endpointId, ?string $actor = null): array
    {
        if (!self::available()) return ['ok' => false, 'error' => 'Webhooks are unavailable.'];
        $db = Database::pdo(); self::ensure();
        $ep = self::endpointRow($db, $endpointId);
        if (!$ep) return ['ok' => false, 'error' => 'That endpoint no longer exists.'];
        $body = self::envelope('webhook.test', ['message' => 'Test delivery from the Afrovanguard Studio.', 'endpoint_id' => $endpointId]);
        $now = self::ts();
        $db->prepare('INSERT INTO webhook_deliveries (endpoint_id, event, payload, status, attempts, next_attempt_at, created_at, updated_at, is_test) VALUES (?,?,?,?,?,?,?,?,1)')
           ->execute([$endpointId, 'webhook.test', $body, 'sending', 0, self::ts(self::now() + self::LEASE), $now, $now]);
        $id = (int) $db->lastInsertId();
        $r = self::send($ep, 'webhook.test', $id, $body);
        self::finish($db, $id, $r['ok'] ? 'success' : 'dead', $r['code'], $r['error'], 1, $r['ms']);
        if (class_exists('AdminAudit')) AdminAudit::log('webhooks', 'test_sent', 'webhook:' . $endpointId, (string) $ep['url'] . ' → ' . ($r['ok'] ? 'HTTP ' . $r['code'] : $r['error']), null, $actor);
        return ['ok' => $r['ok'], 'code' => $r['code'], 'error' => $r['error'], 'ms' => $r['ms'], 'delivery_id' => $id];
    }

    /** Send a failed, given-up or held delivery again now, with a fresh set of attempts. */
    public static function retryDelivery(int $deliveryId, ?string $actor = null): array
    {
        if (!self::available()) return ['ok' => false, 'error' => 'Webhooks are unavailable.'];
        $db = Database::pdo(); self::ensure();
        $d = $db->prepare('SELECT * FROM webhook_deliveries WHERE id = ?'); $d->execute([$deliveryId]);
        $row = $d->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['ok' => false, 'error' => 'That delivery is no longer in the log.'];
        if (!in_array($row['status'], ['failed', 'dead', 'held'], true)) return ['ok' => false, 'error' => 'Only a failed or held delivery can be sent again (this one is ' . $row['status'] . ').'];
        $ep = self::endpointRow($db, (int) $row['endpoint_id']);
        if (!$ep) return ['ok' => false, 'error' => 'Its endpoint was deleted.'];
        if ((int) $ep['enabled'] !== 1) return ['ok' => false, 'error' => 'The endpoint is paused. Resume it first; held deliveries go out then.'];
        $db->prepare("UPDATE webhook_deliveries SET status = 'pending', attempts = 0, next_attempt_at = ? WHERE id = ?")->execute([self::ts(), $deliveryId]);
        $ok = self::deliver($deliveryId);
        $d->execute([$deliveryId]); $after = $d->fetch(PDO::FETCH_ASSOC) ?: [];
        if (class_exists('AdminAudit')) AdminAudit::log('webhooks', 'delivery_retried', 'webhook_delivery:' . $deliveryId, (string) $row['event'] . ' → ' . ($ok ? 'delivered' : (string) ($after['last_error'] ?? '')), null, $actor);
        return ['ok' => $ok, 'code' => (int) ($after['last_code'] ?? 0), 'error' => (string) ($after['last_error'] ?? ''), 'ms' => (int) ($after['duration_ms'] ?? 0), 'status' => (string) ($after['status'] ?? '')];
    }

    public static function endpointDelete(int $id, ?string $actor = null): array
    {
        if (!self::available()) return ['ok' => false, 'error' => 'Webhooks are unavailable.'];
        $db = Database::pdo(); self::ensure();
        $ep = self::endpointRow($db, $id);
        if (!$ep) return ['ok' => false, 'error' => 'That endpoint no longer exists.'];
        $db->prepare('DELETE FROM webhook_endpoints WHERE id = ?')->execute([$id]);
        $db->prepare('DELETE FROM webhook_deliveries WHERE endpoint_id = ?')->execute([$id]);
        if (class_exists('AdminAudit')) AdminAudit::log('webhooks', 'endpoint_deleted', 'webhook:' . $id, (string) $ep['url'] . ' · ' . (string) $ep['events'], null, $actor);
        return ['ok' => true];
    }

    /** Endpoints for the Studio — never the secret, only its last four characters. */
    public static function endpointsAll(): array
    {
        if (!self::available()) return [];
        $db = Database::pdo(); self::ensure();
        $rows = $db->query('SELECT * FROM webhook_endpoints ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $now = self::ts();
        return array_map(static function (array $r) use ($now): array {
            $hint = '…' . substr((string) $r['secret'], -4);
            $rotating = (string) $r['secret_prev'] !== '' && (string) $r['secret_prev_until'] > $now ? (string) $r['secret_prev_until'] : '';
            unset($r['secret'], $r['secret_prev']);
            return $r + ['secret_hint' => $hint, 'rotating_until' => $rotating];
        }, $rows);
    }

    public static function recentDeliveries(int $limit = 25, int $endpointId = 0): array
    {
        if (!self::available()) return [];
        $db = Database::pdo(); self::ensure();
        $sql = 'SELECT id, endpoint_id, event, status, attempts, last_code, last_error, duration_ms, is_test, next_attempt_at, created_at, updated_at FROM webhook_deliveries'
             . ($endpointId > 0 ? ' WHERE endpoint_id = ' . $endpointId : '') . ' ORDER BY id DESC LIMIT ' . max(1, min(200, $limit));
        return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
