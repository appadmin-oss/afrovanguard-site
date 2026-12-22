<?php
/**
 * portal/wrapped-card.php — the member's own Afrovanguard Wrapped card, a 1080 × 1920 PNG
 * (lib/YearWrapped.php, ADR 0097). Only for the signed-in member, about their own year,
 * only in the letter's season. ?dl=1 asks the browser to save it.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$u = LmsAuth::user();
$uid = $u ? (int) $u['id'] : 0;
$year = $uid > 0 ? YearLetter::yearFor(av_today_tz(av_user_tz($uid))) : null;
if ($uid <= 0 || $year === null) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo "Not found.\n"; exit; }

$f = YearLetter::facts($uid, $year);
$photo = null;
try { if (class_exists('BirthdayGifts')) $photo = BirthdayGifts::cardPhoto($uid); } catch (Throwable $e) {}
$png = YearWrapped::png((string) strtok(trim((string) $u['name']), ' '), $year, YearLetter::word($f), YearLetter::stats($f, 4), YearLetter::together($year), $photo);
if ($png === null) { http_response_code(503); header('Content-Type: text/plain; charset=utf-8'); echo "The card cannot be drawn on this server.\n"; exit; }
header('Content-Type: image/png');
header('Cache-Control: private, max-age=600');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: ' . (($_GET['dl'] ?? '') === '1' ? 'attachment' : 'inline') . '; filename="my-' . $year . '-with-afrovanguard.png"');
echo $png;
