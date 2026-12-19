<?php
/**
 * lib/LoveExchangeFeed.php — Love Exchange needs from Africa GATES, for the weekly
 * newsletter (lib/Engage.php gather()), to bring helpers and donors to them (ADR 0033).
 *
 * Love Exchange is Africa GATES' neighbour-to-neighbour giving: a need is checked in
 * person by a Love Station before it is public, and only its short summary, kind and
 * station are ever shown (GATES src/LoveExchange/Needs.php). Afrovanguard never reads the
 * GATES database: it reads the public JSON feed at LOVEX_SITE_URL/love-exchange/needs.json,
 * and shows only needs that are open for help (status "checked").
 *
 * Trust nothing in the feed:
 *   ref      must be an LX reference (LX- and six letters from the GATES alphabet);
 *   link     built here from LOVEX_SITE_URL and the ref, never taken from the feed;
 *   text     tags stripped, one line, the summary cut at 160, the station at 80;
 *   kind     one of the GATES categories, else dropped.
 * The feed is read at most every six hours and cached; a feed that is down, slow or
 * wrong gives no section, never an error in the newsletter.
 */
declare(strict_types=1);

final class LoveExchangeFeed
{
    public const KINDS = ['food' => 'Food', 'clothing' => 'Clothing', 'education' => 'Education', 'health' => 'Health',
        'shelter' => 'Shelter', 'livelihood' => 'Livelihood', 'services' => 'Services'];
    public const CACHE_SECONDS = 21600;
    public const MAX = 3;

    /** The GATES site, https only; '' when not set. */
    public static function site(): string
    {
        $u = rtrim(trim((string) (getenv('LOVEX_SITE_URL') ?: (defined('LOVEX_SITE_URL') ? LOVEX_SITE_URL : ''))), '/');
        return preg_match('~^https://[a-z0-9.-]+(:\d+)?$~i', $u) ? $u : '';
    }

    /**
     * Needs open for help, newest first, at most $max: [{ref, title, kind, station, url}].
     * $fetch(string $url): ?string is for tests; it defaults to an HTTP GET with a short timeout.
     */
    public static function open(int $max = self::MAX, ?callable $fetch = null, bool $fresh = false): array
    {
        $site = self::site();
        if ($site === '') return [];
        $raw = null;
        $cached = $fresh ? null : Database::metaGet('lovex_feed');
        if ($cached !== null && ($c = json_decode($cached, true)) && is_array($c) && ($c['site'] ?? '') === $site && (int) ($c['at'] ?? 0) > time() - self::CACHE_SECONDS) {
            $raw = (string) ($c['body'] ?? '');
        } else {
            $raw = ($fetch ?? [self::class, 'get'])($site . '/love-exchange/needs.json');
            if ($raw === null) return [];
            Database::metaSet('lovex_feed', (string) json_encode(['site' => $site, 'at' => time(), 'body' => mb_substr($raw, 0, 200000)]));
        }
        return array_slice(self::parse($raw, $site), 0, max(0, $max));
    }

    /** The feed's needs, checked one by one. */
    public static function parse(string $raw, string $site): array
    {
        $d = json_decode($raw, true);
        $rows = is_array($d) ? ($d['needs'] ?? (array_is_list($d) ? $d : [])) : [];
        $out = [];
        foreach ($rows as $r) {
            if (!is_array($r)) continue;
            $ref = (string) ($r['ref'] ?? '');
            if (!preg_match('/^LX-[2-9A-HJ-NP-Z]{6}$/', $ref) || isset($out[$ref])) continue;
            if ((string) ($r['status'] ?? 'checked') !== 'checked') continue;
            $kind = (string) ($r['kind'] ?? '');
            if (!isset(self::KINDS[$kind])) continue;
            $title = self::line((string) ($r['summary'] ?? ''), 160);
            if (mb_strlen($title) < 3) continue;
            $out[$ref] = ['ref' => $ref, 'title' => $title, 'kind' => self::KINDS[$kind], 'station' => self::line((string) ($r['station'] ?? ''), 80),
                'url' => $site . '/love-exchange/needs/' . $ref];
        }
        return array_values($out);
    }

    /** The newsletter section, or null when there is nothing open. */
    public static function section(?callable $fetch = null): ?array
    {
        $needs = self::open(self::MAX, $fetch);
        if (!$needs) return null;
        $items = array_map(static fn($n) => ['title' => $n['title'], 'note' => trim($n['kind'] . ($n['station'] !== '' ? ' · ' . $n['station'] . ' Love Station' : '')), 'url' => $n['url']], $needs);
        $items[] = ['title' => 'See every open need, or give what you have', 'note' => 'Love Exchange', 'url' => self::site() . '/love-exchange/needs'];
        return ['heading' => 'Neighbours asking for help (Love Exchange)', 'items' => $items];
    }

    private static function line(string $s, int $max): string
    {
        $s = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        return mb_substr($s, 0, $max);
    }

    private static function get(string $url): ?string
    {
        $ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true, 'header' => "Accept: application/json\r\nUser-Agent: Afrovanguard newsletter\r\n"]]);
        $body = @file_get_contents($url, false, $ctx, 0, 200000);
        $ok = false;
        foreach ($http_response_header ?? [] as $h) if (preg_match('~^HTTP/\S+ 200~', $h)) $ok = true;
        return ($ok && is_string($body)) ? $body : null;
    }
}
