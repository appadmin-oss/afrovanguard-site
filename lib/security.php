<?php
/**
 * lib/security.php — shared hardening for all PHP-rendered pages + APIs.
 *
 *  - Security response headers (CSP, frame, referrer, permissions, HSTS)
 *  - Stateless signed admin session cookie (httpOnly) + Bearer break-glass
 *  - HMAC CSRF tokens for state-changing requests
 *  - Lightweight file-based rate limiting
 *  - Production error hiding
 */
declare(strict_types=1);

require_once __DIR__ . '/quiet.php'; // no technical text to visitors, whatever loads first (ADR 0067)

/**
 * Server secret for signing cookies + CSRF tokens.
 *
 * Prefer a DEDICATED signing key (APP_KEY / AV_APP_KEY) so the break-glass
 * ADMIN_TOKEN credential can be rotated WITHOUT invalidating every admin
 * session and outstanding CSRF token, and so one value isn't overloaded as
 * both a credential and a crypto key. Falls back to ADMIN_TOKEN when no
 * dedicated key is set, preserving existing single-secret deployments.
 */
function av_secret(): string {
    if (defined('APP_KEY') && APP_KEY) return (string) APP_KEY;
    $env = getenv('APP_KEY') ?: getenv('AV_APP_KEY');
    if ($env) return $env;
    if (defined('ADMIN_TOKEN') && ADMIN_TOKEN) return (string) ADMIN_TOKEN;
    return av_secret_generated();
}

/**
 * No APP_KEY set (common on a shared host with no shell to edit .env): the
 * signing key was '' and every signed thing failed closed — the admin could
 * READ the member desk but every save (a card title, a photo, a member edit)
 * was refused as "Session expired". A key is now made once, kept in the
 * database (app_meta) and reused, so it is the same on every request and
 * survives deploys. Setting APP_KEY still takes precedence.
 */
function av_secret_generated(): string {
    static $k = null;
    if ($k !== null) return $k;
    $k = '';
    if (!class_exists('Database')) return $k;
    try {
        $v = (string) (Database::metaGet('app_secret_v1') ?? '');
        if (strlen($v) < 32) {
            Database::metaSet('app_secret_v1', bin2hex(random_bytes(32)));
            $v = (string) (Database::metaGet('app_secret_v1') ?? '');   // re-read: a racing request's value wins
        }
        $k = strlen($v) >= 32 ? $v : '';
    } catch (Throwable $e) {
        error_log('[security] no APP_KEY and the generated key could not be kept: ' . $e->getMessage());
    }
    return $k;
}

/** Minimum acceptable length for the break-glass ADMIN_TOKEN (superadmin
 *  credential). Generate one with: php -r "echo bin2hex(random_bytes(32));" */
const AV_ADMIN_TOKEN_MIN = 32;
function av_admin_token_configured(): bool {
    return defined('ADMIN_TOKEN') && strlen((string) ADMIN_TOKEN) >= AV_ADMIN_TOKEN_MIN;
}

function av_is_prod(): bool {
    $e = getenv('APP_ENV');
    if ($e) return strtolower($e) !== 'dev' && strtolower($e) !== 'local';
    // Heuristic: localhost ⇒ dev
    $h = $_SERVER['HTTP_HOST'] ?? '';
    return !preg_match('/^(127\.0\.0\.1|localhost)(:\d+)?$/', $h);
}

function av_harden_errors(): void {
    if (av_is_prod()) { ini_set('display_errors', '0'); }
    ini_set('log_errors', '1');
    error_reporting(E_ALL);
}

/** Domains allowed to be embedded as iframes (also used by the sanitizer). */
function av_embed_hosts(): array {
    return [
        'www.youtube.com', 'youtube.com', 'www.youtube-nocookie.com', 'player.vimeo.com',
        'open.spotify.com', 'w.soundcloud.com', 'player.soundcloud.com',
        'platform.twitter.com', 'www.instagram.com', 'instagram.com',
        'www.tiktok.com', 'codepen.io', 'www.google.com', 'maps.google.com',
        'docs.google.com', 'drive.google.com', 'calendar.google.com', 'flo.uri.sh', 'public.flourish.studio',
        'www.facebook.com', 'web.facebook.com', 'anchor.fm', 'embed.music.apple.com',
        'www.canva.com', 'datawrapper.dwcdn.net',
        // Course media: screen recordings, hosted video, Office documents.
        'www.loom.com', 'fast.wistia.net', 'view.officeapps.live.com',
    ];
}

/** Send security headers. $page: 'public' | 'admin' (admin allows the editor CDN). */
function send_security_headers(string $page = 'public'): void {
    if (headers_sent()) return;
    $frame = implode(' ', array_map(fn($h) => 'https://' . $h, av_embed_hosts()));
    // Paystack (donations + dues): inline SDK, its API, and the checkout iframe.
    $paystack = 'https://js.paystack.co https://checkout.paystack.com https://api.paystack.co';
    /* Cloudflare's Web Analytics beacon, which Cloudflare adds to pages it serves. */
    $script = "'self' 'unsafe-inline' https://static.cloudflareinsights.com https://cdn.jsdelivr.net https://ajax.googleapis.com https://platform.twitter.com https://www.instagram.com https://www.tiktok.com https://platform.instagram.com https://js.paystack.co https://www.googletagmanager.com https://challenges.cloudflare.com https://translate.google.com https://translate.googleapis.com";   // Turnstile (lib/FormGuard.php); Google's translator, loaded only once a visitor picks a language (ADR 0056)
    $csp = [
        "default-src 'self'",
        "base-uri 'self'",
        "object-src 'none'",
        "frame-ancestors 'self'",
        "form-action 'self' https://cacentre.afrovanguard.org.ng https://checkout.paystack.com",
        "img-src 'self' data: blob: https:",
        "media-src 'self' https: blob:",
        "font-src 'self' https://fonts.gstatic.com data:",
        "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdn.jsdelivr.net https://www.gstatic.com https://translate.googleapis.com",
        "script-src $script",
        "connect-src 'self' https://cloudflareinsights.com https://api.cloudinary.com https://res.cloudinary.com https://api.paystack.co https://www.google-analytics.com https://*.google-analytics.com https://*.analytics.google.com https://www.googletagmanager.com https://translate.googleapis.com https://translate-pa.googleapis.com",
        "frame-src 'self' https://checkout.paystack.com https://challenges.cloudflare.com $frame",
    ];
    header('Content-Security-Policy: ' . implode('; ', $csp));
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=(), payment=(self "https://cacentre.afrovanguard.org.ng")');
    header('Cross-Origin-Opener-Policy: same-origin');
    if (av_is_prod()) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

/**
 * Fire a domain event from anywhere — including the standalone donation/contact
 * handlers that only load this file (not the full bootstrap). Lazy-loads JUST the
 * event/webhook/DB classes (no global functions ⇒ no redeclare risk on the money
 * path) and is fully guarded, so emitting can never break the caller.
 */
function av_emit_event(string $event, array $payload = []): void
{
    try {
        if (!defined('AV_ROOT'))    define('AV_ROOT', dirname(__DIR__));
        if (!defined('AV_DB_PATH')) define('AV_DB_PATH', AV_ROOT . '/db/diary.sqlite');
        if (!class_exists('Database')) require_once AV_ROOT . '/lib/Database.php';
        if (!class_exists('Events'))   require_once AV_ROOT . '/lib/Events.php';
        if (!class_exists('Webhooks')) require_once AV_ROOT . '/lib/Webhooks.php';
        Events::emit($event, $payload);
    } catch (Throwable $e) {
        error_log('[events] emit ' . $event . ' failed: ' . $e->getMessage());
    }
}

/* ── HMAC CSRF tokens (stateless) ─────────────────────────────── */
/**
 * Every value this site signs with av_secret() is MACed over a purpose label
 * ('csrf|', 'admin-cookie|', 'google-state|', …) as well as its payload. The
 * labels are what keep one signed thing from being accepted as another: a CSRF
 * token (exp.nonce.MAC) used to be byte-for-byte a "legacy" admin cookie, and
 * public pages hand CSRF tokens to anonymous visitors — so anybody could sign
 * in to the Studio as superadmin by sending a token back as av_admin. Shape is
 * not a type; the label is.
 */
function av_mac(string $purpose, string $payload, ?string $secret = null): string {
    return hash_hmac('sha256', $purpose . '|' . $payload, $secret ?? av_secret());
}
function av_csrf_token(int $ttl = 7200): string {
    $secret = av_secret(); if ($secret === '') return '';
    $exp = time() + $ttl; $nonce = bin2hex(random_bytes(8));
    $payload = $exp . '.' . $nonce;
    return $payload . '.' . av_mac('csrf', $payload, $secret);
}
function av_csrf_valid(?string $t): bool {
    $secret = av_secret(); if ($secret === '' || !$t) return false;
    $p = explode('.', $t); if (count($p) !== 3) return false;
    [$exp, $nonce, $sig] = $p;
    if (!ctype_digit($exp) || (int) $exp < time()) return false;
    return hash_equals(av_mac('csrf', $exp . '.' . $nonce, $secret), $sig);
}
function av_csrf_require(): void {
    $t = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!av_csrf_valid($t)) json_out(['ok' => false, 'error' => 'Session expired — please reload and sign in again.'], 403);
}

/* ── Admin session cookie (httpOnly, signed) ──────────────────── */
define('AV_ADMIN_COOKIE', 'av_admin');
/**
 * The signed cookie value. `$src` says where the session came from:
 *   't' — the break-glass token sign-in (its own credential; lives its TTL)
 *   'm' — bridged from a signed-in member listed in admin_users. Such a cookie
 *         is only honoured while that member is still signed in AND still an
 *         admin (AdminRoles::current), so signing out of the site or being
 *         removed from the admin team ends Studio access at once instead of
 *         up to 12 hours later.
 */
function av_admin_cookie_value(int $exp, string $nonce, string $role, string $src, string $secret, bool $mfa = false): string {
    $payload = $exp . '.' . $nonce . '.' . $role . '.' . $src . '.' . ($mfa ? '1' : '0');
    return $payload . '.' . av_mac('admin-cookie', $payload . '|' . av_admin_cookie_binding($src), $secret);
}
/**
 * What a cookie's MAC is additionally bound to. A token sign-in ('t') stands on
 * the break-glass ADMIN_TOKEN, so it is bound to a fingerprint of that token:
 * rotating ADMIN_TOKEN ends every token session at once rather than up to 12
 * hours later. A bridged cookie ('m') is re-checked against admin_users and the
 * member's live session on every request (AdminRoles::current), so it needs no
 * binding of its own.
 */
function av_admin_cookie_binding(string $src): string {
    if ($src !== 't') return '';
    return defined('ADMIN_TOKEN') ? substr(hash('sha256', 'admin-token-fp|' . (string) ADMIN_TOKEN), 0, 16) : '';
}
/** The admin levels a cookie may carry — AdminRoles::RANK, the one list. */
function av_admin_roles(): array {
    return class_exists('AdminRoles') ? array_keys(AdminRoles::RANK) : ['editor', 'admin', 'superadmin'];
}
/**
 * $mfa says the second factor has been passed on this session (lib/AdminMfa).
 * It is INSIDE the signed payload, so it cannot be set by whoever holds the
 * cookie, and it is false by default: a caller that has not thought about the
 * second factor does not accidentally grant it.
 */
function av_admin_cookie_issue(int $ttl = 43200, string $role = 'superadmin', string $src = 't', bool $mfa = false): void {
    $secret = av_secret(); if ($secret === '') return;
    $role = preg_replace('/[^a-z]/', '', strtolower($role)) ?: 'superadmin';
    if (!in_array($role, av_admin_roles(), true)) return;
    $src  = $src === 'm' ? 'm' : 't';
    $exp = time() + $ttl; $nonce = bin2hex(random_bytes(10));
    $val = av_admin_cookie_value($exp, $nonce, $role, $src, $secret, $mfa);   // role and factor travel inside the signed cookie
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
           || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if (!headers_sent()) setcookie(AV_ADMIN_COOKIE, $val, [
        'expires' => $exp, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax',
    ]);
    $_COOKIE[AV_ADMIN_COOKIE] = $val;
}
function av_admin_cookie_valid(): bool {
    return av_admin_cookie_role() !== '';
}
/** Role carried by a valid admin cookie ('' if none/invalid). */
function av_admin_cookie_role(): string {
    return (string) (av_admin_cookie_parse()['role'] ?? '');
}
/**
 * ['role' => string, 'src' => 't'|'m', 'mfa' => bool] for a valid cookie, else null.
 *
 * Only the current SIX-part shape is read. The five-part one (before the
 * second factor) joins the three- and four-part ones it replaced: they were
 * MACed over the bare payload, so a CSRF token (exp.nonce.sig) was a valid
 * legacy superadmin cookie and a Google sign-in state a valid four-part one.
 * A token Studio session from before this change signs in again; a bridged
 * member's is re-issued on its next request (AdminRoles::current), so the only
 * cost of the new shape is one round of signing in.
 */
function av_admin_cookie_parse(): ?array {
    $secret = av_secret(); if ($secret === '') return null;
    $v = $_COOKIE[AV_ADMIN_COOKIE] ?? ''; if (!is_string($v) || $v === '') return null;
    $p = explode('.', $v);
    if (count($p) !== 6) return null;
    [$exp, $nonce, $role, $src, $mfa, $sig] = $p;
    if (!ctype_digit($exp) || (int) $exp < time() || ($src !== 't' && $src !== 'm')) return null;
    if ($mfa !== '0' && $mfa !== '1') return null;
    if (!in_array($role, av_admin_roles(), true)) return null;
    if ($src === 't' && av_admin_cookie_binding('t') === '') return null;   // no ADMIN_TOKEN, no token session
    $want = av_mac('admin-cookie', $exp . '.' . $nonce . '.' . $role . '.' . $src . '.' . $mfa . '|' . av_admin_cookie_binding($src), $secret);
    return hash_equals($want, $sig) ? ['role' => $role, 'src' => $src, 'mfa' => $mfa === '1'] : null;
}
function av_admin_cookie_clear(): void {
    if (!headers_sent()) setcookie(AV_ADMIN_COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    unset($_COOKIE[AV_ADMIN_COOKIE]);
}

/**
 * Does $token match the break-glass ADMIN_TOKEN? For the legacy endpoints that
 * take the token in a body or query (donor dashboard, contact inbox). They
 * compared against ADMIN_TOKEN whatever its length — config.php can define a
 * short one, which the Studio refuses (AV_ADMIN_TOKEN_MIN) — with no limit on
 * guesses. Now: a token too short to be the Studio's is never accepted, and
 * attempts are counted per IP.
 */
function av_admin_token_matches(string $token): bool {
    if (!av_admin_token_configured()) return false;
    if (function_exists('av_rate_ok') && defined('AV_ROOT') && !av_rate_ok('admin_token_check', 30, 900)) return false;
    return $token !== '' && hash_equals((string) ADMIN_TOKEN, $token);
}

/** True if the request carries a valid Bearer admin token. */
function av_admin_bearer_ok(): bool {
    if (!av_admin_token_configured()) return false;
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $token = str_starts_with($auth, 'Bearer ') ? trim(substr($auth, 7)) : trim($_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '');
    return $token !== '' && hash_equals((string) ADMIN_TOKEN, $token);
}

/**
 * Absolute path for a PRIVATE data store (donor/contact PII, etc.).
 *
 * PII must never live directly in the web root behind only a by-name .htaccess
 * deny — during the WordPress-coexistence transition a replaced root .htaccess
 * could briefly expose it. Store it where the server denies access with
 * defense-in-depth instead:
 *   • AV_PRIVATE_DIR (env) — set this to a directory ABOVE the web root (best).
 *   • else <root>/db/private — db/ is denied by BOTH the root .htaccess
 *     (RewriteRule ^db/ - [F,L]) and db/.htaccess, and is already off-limits.
 *
 * On first use this transparently MIGRATES a legacy web-root file
 * (<root>/<name>) into the private dir so existing donations.json / contacts.json
 * history is preserved and the world-readable copy is removed.
 */
function av_private_path(string $name): string {
    if (!defined('AV_ROOT')) define('AV_ROOT', dirname(__DIR__));
    $name = basename($name);
    $dir  = (string) getenv('AV_PRIVATE_DIR');
    if ($dir === '') $dir = AV_ROOT . '/db/private';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
    // Harden the default in-webroot location with its own deny + no index.
    if (strpos($dir, AV_ROOT) === 0) {
        $ht = $dir . '/.htaccess';
        if (!is_file($ht)) @file_put_contents($ht, "Require all denied\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\nOptions -Indexes\n");
    }
    $target = $dir . '/' . $name;
    // One-time migration of a legacy web-root file into the private store.
    $legacy = AV_ROOT . '/' . $name;
    if (!is_file($target) && is_file($legacy)) {
        if (@rename($legacy, $target)) { @chmod($target, 0600); }
        else { if (@copy($legacy, $target)) { @chmod($target, 0600); @unlink($legacy); } }
    }
    return $target;
}

/* ── File-based rate limiting ─────────────────────────────────── */
function av_cidr_match(string $ip, string $cidr): bool {
    if (strpos($cidr, '/') === false) return $ip === $cidr;
    [$subnet, $bits] = explode('/', $cidr, 2); $bits = (int) $bits;
    $ipB = @inet_pton($ip); $snB = @inet_pton($subnet);
    if ($ipB === false || $snB === false || strlen($ipB) !== strlen($snB)) return false;
    $bytes = intdiv($bits, 8); $rem = $bits % 8;
    if ($bytes > 0 && strncmp($ipB, $snB, $bytes) !== 0) return false;
    if ($rem === 0) return true;
    $mask = chr(0xFF << (8 - $rem) & 0xFF);
    return (($ipB[$bytes] ^ $snB[$bytes]) & $mask) === "\0";
}
/** Cloudflare's published edge ranges (cloudflare.com/ips). */
function av_cloudflare_ranges(): array {
    static $cf = [
        '173.245.48.0/20','103.21.244.0/22','103.22.200.0/22','103.31.4.0/22',
        '141.101.64.0/18','108.162.192.0/18','190.93.240.0/20','188.114.96.0/20',
        '197.234.240.0/22','198.41.128.0/17','162.158.0.0/15','104.16.0.0/13',
        '104.24.0.0/14','172.64.0.0/13','131.0.72.0/22',
        '2400:cb00::/32','2606:4700::/32','2803:f800::/32','2405:b500::/32',
        '2405:8100::/32','2a06:98c0::/29','2c0f:f248::/32',
    ];
    return $cf;
}
/**
 * Is $remote (REMOTE_ADDR) one of the proxies whose headers we believe: Cloudflare, or a
 * range in AV_TRUSTED_PROXIES? Headers such as CF-Connecting-IP and CF-IPCountry are only
 * true when the request came through one; sent straight to the origin, anyone can type them.
 */
function av_peer_is_proxy(string $remote, ?array $cf = null): bool {
    if ($remote === '') return false;
    $trusted = $cf ?? av_cloudflare_ranges();
    foreach (explode(',', (string) getenv('AV_TRUSTED_PROXIES')) as $c) { $c = trim($c); if ($c !== '') $trusted[] = $c; }
    foreach ($trusted as $cidr) { if (av_cidr_match($remote, $cidr)) return true; }
    return false;
}
/**
 * Real client IP. CF-Connecting-IP / X-Forwarded-For are honoured ONLY when the
 * direct peer (REMOTE_ADDR) is a Cloudflare edge or an operator-listed proxy
 * (AV_TRUSTED_PROXIES, comma CIDRs). Otherwise those headers are attacker-
 * controlled — trusting them would let anyone reset every rate limit and forge
 * the IP bound to a session. Refresh CF ranges from cloudflare.com/ips.
 */
function av_client_ip(): string {
    $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if ($remote === '') return 'cli';
    $cf = av_cloudflare_ranges();
    if (av_peer_is_proxy($remote, $cf)) {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR'] as $h) {
            if (!empty($_SERVER[$h])) {
                $ip = trim(explode(',', (string) $_SERVER[$h])[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
            }
        }
    }
    return $remote;
}
/**
 * Count one hit in a bucket file and say whether it is within $max per $window.
 * ATOMIC: the file is locked from the read to the write. Reading, then writing
 * with LOCK_EX only on the write, let parallel requests (a login or OTP burst)
 * all read the same count and all pass — the limit held one at a time only.
 */
function av_rate_hit(string $key, int $max, int $window): bool {
    $fh = @fopen($key, 'c+');
    if (!$fh) return true;                        // the cache is unwritable: fail open, as before, rather than lock everyone out
    try {
        if (!flock($fh, LOCK_EX)) return true;
        $now = time();
        $hits = json_decode((string) stream_get_contents($fh), true) ?: [];
        $hits = array_values(array_filter((array) $hits, fn($t) => is_int($t) && $t > $now - $window));
        if (count($hits) >= $max) return false;
        $hits[] = $now;
        ftruncate($fh, 0); rewind($fh);
        fwrite($fh, json_encode($hits));
        fflush($fh);
        return true;
    } finally {
        @flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function av_rate_ok(string $bucket, int $max, int $window): bool {
    $dir = AV_ROOT . '/db/cache/rl'; if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $key = $dir . '/' . preg_replace('/[^a-z0-9_]/i', '_', $bucket . '_' . av_client_ip()) . '.json';
    $now = time();
    if (!av_rate_hit($key, $max, $window)) return false;
    // Opportunistic prune (~1% of calls) so stale buckets don't accumulate.
    if (($now % 97) === 0) { foreach ((array) @glob($dir . '/*.json') as $f) { if (@filemtime($f) < $now - 86400) @unlink($f); } }
    return true;
}

/**
 * The same limit, counted per PERSON rather than per address: $who is a stable
 * id (e.g. 'u42'). av_rate_ok() keys on the client IP, so one learner moving
 * between Wi-Fi and mobile data got a fresh allowance each time, and a whole
 * school behind one address shared one. Use both where a model call is paid for.
 */
/**
 * The key the web-cron needs (tasks/cron.php). AV_CRON_KEY when set; otherwise
 * one derived from the site's own secret. Never the admin token: a cron key
 * travels in scheduler commands and server logs, and the admin token is a
 * superadmin login. Shown to superadmins in the Studio (admin/recorder.php).
 */
function av_cron_key(): array {
    $env = trim((string) getenv('AV_CRON_KEY'));
    if (strlen($env) >= 8) return ['key' => $env, 'source' => 'env'];
    $secret = function_exists('av_secret') ? av_secret() : '';
    if ($secret === '') return ['key' => '', 'source' => 'none'];
    return ['key' => substr(hash_hmac('sha256', 'av-cron-key-v1', $secret), 0, 32), 'source' => 'derived'];
}

function av_rate_ok_for(string $bucket, string $who, int $max, int $window): bool {
    $dir = AV_ROOT . '/db/cache/rl'; if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $key = $dir . '/' . preg_replace('/[^a-z0-9_]/i', '_', 'who_' . $bucket . '_' . $who) . '.json';
    return av_rate_hit($key, $max, $window);
}

/**
 * Is this bucket already full for this client? Reads, never counts. For pages
 * that count only FAILED guesses (a receipt, a certificate): without this, a
 * client past the limit still got a matching guess served, so the limit slowed
 * the misses and let the hit through — the opposite of what it is for.
 */
function av_rate_spent(string $bucket, int $max, int $window): bool {
    $key = AV_ROOT . '/db/cache/rl/' . preg_replace('/[^a-z0-9_]/i', '_', $bucket . '_' . av_client_ip()) . '.json';
    if (!is_file($key)) return false;
    $now = time();
    $hits = array_filter(json_decode((string) @file_get_contents($key), true) ?: [], fn($t) => $t > $now - $window);
    return count($hits) >= $max;
}

/**
 * The token a Diary unsubscribe link carries for $email. Unsubscribing used to
 * need only the address, so anybody could take anybody off the list; a link a
 * mailing puts in an email should be built with this.
 */
function av_unsubscribe_token(string $email): string {
    $secret = av_secret(); if ($secret === '') return '';
    return substr(hash_hmac('sha256', 'diary-unsub|' . strtolower(trim($email)), $secret), 0, 32);
}
