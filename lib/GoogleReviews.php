<?php
/**
 * lib/GoogleReviews.php — Afrovanguard's Google reviews on the homepage wall (ADR 0040).
 *
 * HOW: the Places API (New) Place Details call, with GOOGLE_PLACES_KEY (a Google Cloud API
 * key restricted to the Places API) and GOOGLE_PLACE_ID (Afrovanguard's place ID, from
 * https://developers.google.com/maps/documentation/places/web-service/place-id). It answers
 * the overall rating, how many reviews, and up to five reviews Google picks. With either
 * setting blank this does nothing and the wall shows only testimonies sent on the site.
 *
 * GOOGLE'S RULES, which the wall keeps: each review shows the reviewer's name, linked to
 * their Google profile when Google gives one, and "Google" as the source; the text is not
 * edited; the block links to the reviews on Google Maps. The answer is kept for at most
 * GOOGLE_REVIEWS_CACHE_MIN minutes (default 60, 0 = never kept) only so that every
 * homepage visit is not a paid call; it is not copied into the testimonies table, and
 * nothing from Google is ever moderated or mixed into a profile.
 *
 * ALL REVIEWS, WITH REPLIES: the Business Profile API (businessprofilereviews / v4
 * accounts.locations.reviews) needs the profile owner's Google sign-in and Google's
 * approval of API access for the project. That is the next step once Google approves it;
 * see docs/adr/0040-testimonies-and-reviews-wall.md.
 */
declare(strict_types=1);

final class GoogleReviews
{
    public const ENDPOINT = 'https://places.googleapis.com/v1/places/';
    public const FIELDS = 'displayName,rating,userRatingCount,googleMapsUri,reviews';
    public const META = 'google_reviews_cache';

    /** Tests replace this: fn(string $url, array $headers): array{code:int, body:string}. */
    public static $transport = null;

    public static function configured(): bool
    {
        return self::setting('GOOGLE_PLACES_KEY') !== '' && self::placeId() !== '';
    }

    public static function placeId(): string
    {
        $id = self::setting('GOOGLE_PLACE_ID');
        return preg_match('/^[A-Za-z0-9_-]{10,300}$/', $id) ? $id : '';
    }

    /**
     * @return array{ok:bool, rating?:float, count?:int, url?:string, reviews?:list<array>, error?:string, cached?:bool}
     */
    public static function fetch(bool $fresh = false): array
    {
        if (!self::configured()) return ['ok' => false, 'error' => 'Google reviews are not set up (GOOGLE_PLACES_KEY and GOOGLE_PLACE_ID).'];
        $ttl = max(0, min(1440, (int) (self::setting('GOOGLE_REVIEWS_CACHE_MIN') !== '' ? self::setting('GOOGLE_REVIEWS_CACHE_MIN') : '60'))) * 60;
        if (!$fresh && $ttl > 0) {
            $c = json_decode((string) (Database::metaGet(self::META) ?? ''), true);
            if (is_array($c) && ($c['place'] ?? '') === self::placeId() && (int) ($c['at'] ?? 0) > time() - $ttl && is_array($c['data'] ?? null)) return $c['data'] + ['cached' => true];
        }
        $url = self::ENDPOINT . rawurlencode(self::placeId()) . '?languageCode=en';
        $headers = ['X-Goog-Api-Key: ' . self::setting('GOOGLE_PLACES_KEY'), 'X-Goog-FieldMask: ' . self::FIELDS];
        $res = is_callable(self::$transport) ? (self::$transport)($url, $headers) : self::http($url, $headers);
        $j = json_decode((string) ($res['body'] ?? ''), true);
        if ((int) ($res['code'] ?? 0) !== 200 || !is_array($j)) {
            $why = is_array($j) ? (string) ($j['error']['message'] ?? '') : '';
            error_log('[google-reviews] ' . (int) ($res['code'] ?? 0) . ' ' . mb_substr($why, 0, 200));
            return ['ok' => false, 'error' => 'Google did not answer (' . (int) ($res['code'] ?? 0) . ($why !== '' ? ': ' . mb_substr($why, 0, 160) : '') . ').'];
        }
        $data = self::shape($j);
        if ($ttl > 0) Database::metaSet(self::META, (string) json_encode(['place' => self::placeId(), 'at' => time(), 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $data;
    }

    /** Google's answer in the wall's shape. Text exactly as Google gives it, bounded. */
    public static function shape(array $j): array
    {
        $reviews = [];
        foreach (array_slice(is_array($j['reviews'] ?? null) ? $j['reviews'] : [], 0, 5) as $r) {
            if (!is_array($r)) continue;
            $text = (string) ($r['text']['text'] ?? ($r['originalText']['text'] ?? ''));
            $a = is_array($r['authorAttribution'] ?? null) ? $r['authorAttribution'] : [];
            $reviews[] = [
                'name' => mb_substr(trim((string) ($a['displayName'] ?? 'A Google user')), 0, 80),
                'author_url' => self::https((string) ($a['uri'] ?? '')),
                'photo' => self::https((string) ($a['photoUri'] ?? '')),
                'rating' => max(0, min(5, (int) ($r['rating'] ?? 0))),
                'body' => mb_substr(trim($text), 0, 1500),
                'when' => mb_substr((string) ($r['relativePublishTimeDescription'] ?? ''), 0, 40),
                'date' => substr((string) ($r['publishTime'] ?? ''), 0, 10),
                'url' => self::https((string) ($r['googleMapsUri'] ?? '')),
            ];
        }
        return [
            'ok' => true,
            'rating' => round((float) ($j['rating'] ?? 0), 1),
            'count' => (int) ($j['userRatingCount'] ?? 0),
            'url' => self::https((string) ($j['googleMapsUri'] ?? '')),
            'reviews' => array_values(array_filter($reviews, static fn($r) => $r['body'] !== '' || $r['rating'] > 0)),
        ];
    }

    /** Only https links go on the page; anything else is dropped. */
    private static function https(string $u): string
    {
        $u = trim($u);
        return preg_match('~^https://[^\s"<>]+$~', $u) ? mb_substr($u, 0, 500) : '';
    }

    private static function http(string $url, array $headers): array
    {
        if (!function_exists('curl_init')) return ['code' => 0, 'body' => ''];
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return ['code' => $code, 'body' => is_string($body) ? $body : ''];
    }

    private static function setting(string $k): string
    {
        $v = getenv($k);
        if ($v === false || $v === '') $v = $_SERVER[$k] ?? '';
        if (trim((string) $v) === '' && class_exists('AvSettings')) { try { $v = (string) AvSettings::get($k); } catch (Throwable $e) {} }
        return trim((string) $v);
    }
}
