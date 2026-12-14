<?php
/**
 * lib/IndexNow.php — tell Bing, Yandex, Naver, Seznam and Yep the moment a page
 * changes (https://www.indexnow.org). One request to api.indexnow.org reaches all of
 * them. Google does not take part: it reads the sitemap (lib/Sitemap.php). ADR 0026.
 *
 *   key()          the site's key: AV_INDEXNOW_KEY if set, else made once and kept in
 *                  meta. Served at /indexnow.txt (indexnow.php), named in every request.
 *   syncPeople()   the cron job: works out which profile URLs changed since last time
 *                  (new, edited, gone or dropped from search) and submits only those.
 *   submit($urls)  one POST, at most 10,000 URLs, same host only.
 *
 * Off unless SITE_URL is a public https address, so a test or a laptop never pings the
 * engines. AV_INDEXNOW=0 turns it off on a live site too.
 */
declare(strict_types=1);

final class IndexNow
{
    public const ENDPOINT = 'https://api.indexnow.org/indexnow';
    private const META_KEY = 'indexnow_key';
    private const META_SEEN = 'indexnow_people';

    /** Tests replace this: fn(string $url, string $json): int (HTTP status) */
    public static $send = null;

    public static function enabled(): bool
    {
        if (is_callable(self::$send)) return true;   // a test's stand-in: nothing leaves the machine
        $flag = getenv('AV_INDEXNOW');
        if ($flag === false || $flag === '') $flag = defined('AV_INDEXNOW') ? (string) constant('AV_INDEXNOW') : '1';
        if ((string) $flag === '0') return false;    // tests/run.php sets this: the suite never pings the engines
        $host = strtolower((string) parse_url(self::site(), PHP_URL_HOST));
        return str_starts_with(self::site(), 'https://') && $host !== '' && !in_array($host, ['localhost', '127.0.0.1'], true) && !str_ends_with($host, '.test');
    }

    public static function site(): string { return rtrim(defined('SITE_URL') ? SITE_URL : '', '/'); }

    public static function key(): string
    {
        $k = (string) (getenv('AV_INDEXNOW_KEY') ?: (defined('AV_INDEXNOW_KEY') ? constant('AV_INDEXNOW_KEY') : ''));
        if (preg_match('/^[A-Za-z0-9-]{8,128}$/', $k)) return $k;
        $k = (string) (Database::metaGet(self::META_KEY) ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/', $k)) { $k = bin2hex(random_bytes(16)); Database::metaSet(self::META_KEY, $k); }
        return $k;
    }

    /** Submit URLs on this site. Returns ['ok', 'status', 'sent']. */
    public static function submit(array $urls): array
    {
        if (!self::enabled()) return ['ok' => false, 'status' => 0, 'sent' => 0, 'error' => 'IndexNow is off here.'];
        $site = self::site();
        $urls = array_values(array_unique(array_filter($urls, static fn($u) => is_string($u) && str_starts_with($u, $site . '/'))));
        if (!$urls) return ['ok' => true, 'status' => 0, 'sent' => 0];
        $urls = array_slice($urls, 0, 10000);
        $json = json_encode(['host' => (string) parse_url($site, PHP_URL_HOST), 'key' => self::key(), 'keyLocation' => $site . '/indexnow.txt', 'urlList' => $urls], JSON_UNESCAPED_SLASHES);
        $status = is_callable(self::$send) ? (int) (self::$send)(self::ENDPOINT, $json) : self::post($json);
        /* 200 OK and 202 Accepted both mean received; anything else is kept for next time by the caller. */
        return ['ok' => in_array($status, [200, 202], true), 'status' => $status, 'sent' => count($urls)];
    }

    /**
     * The cron job. Compares each profile's signature with the last run's and submits what
     * changed, including a profile that left search (hidden, deleted, under 18 or too thin):
     * the engines then re-read it and find it gone or noindex. Also the directory itself
     * when anything changed. Only remembers the new state once the engines accepted it.
     */
    public static function syncPeople(PDO $pdo): array
    {
        if (!self::enabled()) return ['skipped' => 'off'];
        $now = [];
        foreach (PersonImpact::indexableUrls($pdo, self::site()) as $u) $now[$u['loc']] = $u['sig'];
        $before = json_decode((string) (Database::metaGet(self::META_SEEN) ?? ''), true);
        $first = !is_array($before);
        $before = is_array($before) ? $before : [];
        $changed = [];
        foreach ($now as $loc => $sig) if (($before[$loc] ?? '') !== $sig) $changed[] = $loc;
        foreach (array_keys($before) as $loc) if (!isset($now[$loc])) $changed[] = $loc;
        if (!$changed) return ['changed' => 0];
        $changed[] = self::site() . '/people/';
        $r = self::submit($changed);
        if ($r['ok'] || $first && $r['status'] === 0) Database::metaSet(self::META_SEEN, json_encode($now, JSON_UNESCAPED_SLASHES));
        return ['changed' => count($changed) - 1, 'status' => $r['status'], 'ok' => $r['ok']];
    }

    private static function post(string $json): int
    {
        if (!function_exists('curl_init')) return 0;
        $ch = curl_init(self::ENDPOINT);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8']]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $code;
    }
}
