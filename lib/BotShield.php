<?php
/**
 * lib/BotShield.php — keeps automated scripts off the whole site (ADR 0041).
 *
 * Runs at the end of lib/bootstrap.php on every web request PHP serves. The same
 * rules for requests PHP never sees (static pages, WordPress) are in .htaccess.
 *
 *   1. Attack scanners (sqlmap, nikto, nuclei, wpscan, masscan, …): 403 on anything.
 *   2. Script clients posting to a public page (an empty user agent, curl, wget,
 *      python-requests, Go-http-client, headless Chrome, …): 403. A browser never
 *      looks like that; a person's form never comes from one.
 *   3. An address on the Form protection block list (Studio → Form protection, and the
 *      automatic 7-day blocks) cannot post to any public page, not only the form it spammed.
 *   4. One address posts to public pages at most POST_MAX times in POST_WINDOW seconds.
 *   5. Browser proof: /shield.php gives a signed av_pass cookie, which every page fetches in
 *      the background (assets/site/avshield.js, avh.js). FormGuard scores a form sent
 *      without it, and without the av_ms timer, so a script that posts straight at a form
 *      is held for a person instead of reaching anyone's inbox (lib/FormGuard.php).
 *
 * Machines that are meant to call us are never touched: anything under EXEMPT (webhooks,
 * integrations, cron, OAuth, MCP, the CACENTRE and NGG bridges, payment callbacks), and
 * any request that names itself with an Authorization header or a signature header.
 * GET pages stay open to everyone, search engines included; only scanners are refused.
 */
declare(strict_types=1);

final class BotShield
{
    public const POST_MAX = 40;
    public const POST_WINDOW = 600;
    public const PASS_COOKIE = 'av_pass';
    public const PASS_TTL = 14 * 86400;

    /** Paths machines call by design. Prefix match on the request path. */
    public const EXEMPT = [
        '/webhooks/', '/integrations/', '/tasks/', '/workers/', '/oauth/', '/.well-known/', '/mcp.php', '/mcp',
        '/api/', '/apps-script/', '/deploy/', '/health.php', '/indexnow.php', '/process-donation.php', '/academy/pay.php',
    ];
    /** Scanners: refused on every request. */
    public const SCANNERS = '~sqlmap|nikto|nuclei|masscan|zgrab|wpscan|acunetix|netsparker|dirbuster|gobuster|feroxbuster|\bffuf\b|nmap scripting|jaeles|commix|w3af|openvas|arachni|xsstrike|havij|zmeu|morfeus|fimap|dotdotpwn~i';
    /** Script clients: refused when they post to a public page. */
    public const SCRIPTS = '~^(?:curl|wget|libwww-perl|lwp::|php/|python|aiohttp|httpx|go-http-client|java/|okhttp|apache-httpclient|node-fetch|axios|undici|got \(|ruby|mechanize|scrapy|postmanruntime|insomnia|powershell|winhttp)|headlesschrome|phantomjs|selenium|puppeteer|playwright~i';

    /** Tests set this to run the checks outside a web server. */
    public static ?bool $web = null;

    /** Called once per request from lib/bootstrap.php. Ends the request when it refuses. */
    public static function guard(): void
    {
        if (!(self::$web ?? (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg'))) return;
        $r = self::decide($_SERVER);
        if ($r === null) return;
        self::note($r);
        http_response_code(403);
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        $json = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'json') || str_ends_with(self::path($_SERVER), '.php');
        if ($json) { header('Content-Type: application/json; charset=utf-8'); echo '{"ok":false,"success":false,"error":"Refused."}'; }
        else { header('Content-Type: text/plain; charset=utf-8'); echo "Forbidden.\n"; }
        exit;
    }

    /**
     * Whether to refuse this request, and why. Pure on $srv except the block list and the
     * post counter. @return array{why:string, kind:string}|null
     */
    public static function decide(array $srv, ?array $cookie = null): ?array
    {
        $cookie ??= $_COOKIE;
        $ua = trim((string) ($srv['HTTP_USER_AGENT'] ?? ''));
        if ($ua !== '' && preg_match(self::SCANNERS, $ua)) return ['why' => 'scanner: ' . mb_substr($ua, 0, 80), 'kind' => 'scanner'];

        $method = strtoupper((string) ($srv['REQUEST_METHOD'] ?? 'GET'));
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) return null;
        if (self::machine($srv)) return null;

        if ($ua === '') return ['why' => 'a post with no user agent', 'kind' => 'script'];
        if (preg_match(self::SCRIPTS, $ua)) return ['why' => 'script client: ' . mb_substr($ua, 0, 80), 'kind' => 'script'];

        $path = self::path($srv);
        $signedIn = str_starts_with($path, '/admin/') || str_starts_with($path, '/portal/');
        if (!$signedIn && class_exists('FormGuard')) {
            try {
                $hit = FormGuard::blockedBy([]);
                if ($hit && $hit['kind'] === 'ip') return ['why' => 'address on the block list (' . $hit['value'] . ')', 'kind' => 'blocked'];
            } catch (Throwable $e) { /* no table yet: carry on */ }
        }
        /* The cap is for anonymous callers only. A browser holding its proof, or a signed-in learner, is a
           person: many share one carrier address (CGNAT), and one learner's quiz can post dozens of times. */
        $person = self::passValid((string) ($cookie[self::PASS_COOKIE] ?? ''))
            || (!empty($cookie[LmsAuth::COOKIE]) && class_exists('LmsAuth') && LmsAuth::user() !== null);
        if (!$signedIn && !$person && function_exists('av_rate_ok') && !av_rate_ok('botshield_post', self::POST_MAX, self::POST_WINDOW)) {
            return ['why' => 'more than ' . self::POST_MAX . ' posts in ' . (self::POST_WINDOW / 60) . ' minutes', 'kind' => 'rate'];
        }
        return null;
    }

    /** A caller that names itself (a token or a signature), or a path machines call by design. */
    public static function machine(array $srv): bool
    {
        if (trim((string) ($srv['HTTP_AUTHORIZATION'] ?? ($srv['REDIRECT_HTTP_AUTHORIZATION'] ?? ''))) !== '') return true;
        foreach ($srv as $k => $v) {
            if (is_string($k) && str_starts_with($k, 'HTTP_') && preg_match('/SIGNATURE|_HMAC|HUB_SIGNATURE|PAYSTACK|FLUTTERWAVE|VERIF_HASH|GOOG_CHANNEL|NGG_TIMESTAMP|AV_SIGN|CRON_KEY/', $k) && trim((string) $v) !== '') return true;
        }
        $path = self::path($srv);
        foreach (self::EXEMPT as $p) if ($path === rtrim($p, '/') || str_starts_with($path, $p)) return true;
        return false;
    }

    public static function path(array $srv): string
    {
        $p = (string) parse_url((string) ($srv['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        return $p === '' ? '/' : preg_replace('~/{2,}~', '/', $p);
    }

    /* ── Browser proof ─────────────────────────────────────────────────── */

    /** A fresh av_pass value: "<issued>.<mac>". */
    public static function passValue(?int $now = null): string
    {
        $t = (string) ($now ?? time());
        return $t . '.' . substr(av_mac('bot-pass', $t), 0, 32);
    }

    public static function passValid(string $v, ?int $now = null): bool
    {
        if (!preg_match('/^(\d{9,11})\.([a-f0-9]{32})$/', $v, $m)) return false;
        $now = $now ?? time();
        if ((int) $m[1] > $now + 60 || (int) $m[1] < $now - self::PASS_TTL) return false;
        return hash_equals(substr(av_mac('bot-pass', $m[1]), 0, 32), $m[2]);
    }

    /** Did this request come from a browser that ran our script? */
    public static function passOk(): bool
    {
        return self::passValid((string) ($_COOKIE[self::PASS_COOKIE] ?? ''));
    }

    /** Give the browser its proof (shield.php). Refreshed when it is half way to expiry. */
    public static function issuePass(): void
    {
        $cur = (string) ($_COOKIE[self::PASS_COOKIE] ?? '');
        if (self::passValid($cur) && (int) strtok($cur, '.') > time() - self::PASS_TTL / 2) return;
        $secure = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        setcookie(self::PASS_COOKIE, self::passValue(), ['expires' => time() + self::PASS_TTL, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    }

    /** Refusals go to Studio → Form protection, at most one line per address per 10 minutes. */
    private static function note(array $r): void
    {
        try {
            if (function_exists('av_rate_ok') && !av_rate_ok('botshield_log', 1, 600)) return;
            if (class_exists('FormGuard')) FormGuard::note('site', 'blocked', 'botshield: ' . $r['why'] . ' · ' . self::path($_SERVER));
        } catch (Throwable $e) { /* never let logging break the refusal */ }
    }
}
