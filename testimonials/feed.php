<?php
/**
 * testimonials/feed.php — what the homepage wall and the profiles show (ADR 0040).
 *
 *   GET ?for=wall          → { ok, testimonies:[…], pictures:[…], google:{rating,count,url,reviews}|null }
 *   GET ?person=<team id>  → { ok, testimonies:[…], summary:{count,rated,avg} }
 *
 * Public and read-only. Only published testimonies, in the public shape (no emails, no
 * screening notes). Cached briefly by browsers; lib/GoogleReviews.php keeps Google's answer.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=300');
if (!av_rate_ok('testimony_feed', 120, 600)) json_out(['ok' => false, 'error' => 'Too many requests. Try again shortly.'], 429);

$pid = (int) ($_GET['person'] ?? 0);
if ($pid > 0) {
    if (!function_exists('av_team_public_one')) require_once AV_ROOT . '/lib/people.php';
    $pub = av_team_public_one(Database::pdo(), $pid);
    if (($pub['status'] ?? '') !== 'ok' || Testimonials::minor(Database::pdo(), $pub['member'], gmdate('Y-m-d'))) json_out(['ok' => false, 'error' => 'No such profile.'], 404);
    json_out(['ok' => true, 'testimonies' => Testimonials::forPerson($pid, 30), 'summary' => Testimonials::summary($pid)]);
}

$g = GoogleReviews::configured() ? GoogleReviews::fetch() : ['ok' => false];
json_out([
    'ok' => true,
    'testimonies' => Testimonials::wall(24),
    'pictures' => Testimonials::wallPictures(),
    'google' => !empty($g['ok']) ? ['rating' => $g['rating'], 'count' => $g['count'], 'url' => $g['url'], 'reviews' => $g['reviews']] : null,
]);
