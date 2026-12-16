<?php
/**
 * people/feed.php — the People directory's data, for instant search and filters (people/people.js).
 *
 *   GET → { v, per, facets: [{k, label, parent}], people: [{id, n, u, r, d, p, i, t, f, l, h}] }
 *
 * Public and read-only. Only people the page may list (av_team_public_rows →
 * av_team_listable), and only what a directory card already shows (av_people_feed):
 * never an email, birthday, phone, bio or link. Rate-limited per visitor (the script
 * asks once per page view; a browser may reuse it for five minutes). Without script the
 * page itself pages and filters (?q=, ?g=, ?letter=, ?page=), so nothing depends on this.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/people.php';

defined('PPL_FEED_MAX') || define('PPL_FEED_MAX', 30);   // requests per visitor per minute

$send = static function (array $data, int $status, string $cache): void {
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: ' . $cache);
        header('X-Robots-Tag: noindex');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
};

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') { $send(['ok' => false, 'error' => 'Use GET.'], 405, 'no-store'); return; }
if (!av_rate_ok('people_feed', PPL_FEED_MAX, 60)) { $send(['ok' => false, 'error' => 'Too many requests. Try again in a minute.'], 429, 'no-store'); return; }

$people = array_map('av_team_member_dict', av_team_public_rows(Database::pdo()));
$send(av_people_feed($people), 200, 'public, max-age=300');
