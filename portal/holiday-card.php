<?php
/**
 * portal/holiday-card.php — the member's season's card, as a 1080px PNG (lib/HolidayGift.php, ADR 0124).
 * Only for the signed-in member, and only once they have claimed their holiday gift: the card is part of the gift.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$u = LmsAuth::user();
$c = $u ? HolidayGift::mine((int) $u['id']) : null;
if (!$c || $c['status'] === 'cancelled') { http_response_code(404); header('Content-Type: text/plain'); echo 'Not found.'; exit; }
$png = BirthdayGifts::cardPng((string) strtok(trim((string) $u['name']), ' '), (int) substr(HolidayGift::OPENS, 0, 4), BirthdayGifts::cardPhoto((int) $u['id']),
    HolidayGift::CARD_LINE, HolidayGift::HEADLINE);
if ($png === null) { http_response_code(503); header('Content-Type: text/plain'); echo 'The card cannot be drawn on this server.'; exit; }
header('Content-Type: image/png');
header('Cache-Control: private, max-age=3600');
header('Content-Disposition: inline; filename="afrovanguard-holidays-' . substr(HolidayGift::OPENS, 0, 4) . '.png"');
echo $png;
