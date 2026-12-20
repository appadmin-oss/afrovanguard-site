<?php
/**
 * portal/birthday-card.php — the member's own birthday card, as a 1080px PNG (lib/BirthdayGifts.php, ADR 0093).
 * Only for the signed-in member, only on their birthday. Their first name, their own card photo and a line about who they are to us (BirthdayMessage), never their age or sign.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$u = LmsAuth::user();
$day = class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d');
if (!$u || !Birthdays::isOn((int) $u['id'], $day)) { http_response_code(404); header('Content-Type: text/plain'); echo 'Not found.'; exit; }
$png = BirthdayGifts::cardPng((string) strtok(trim((string) $u['name']), ' '), (int) substr($day, 0, 4), BirthdayGifts::cardPhoto((int) $u['id']),
    BirthdayMessage::forMember((int) $u['id'], $day)['card']);
if ($png === null) { http_response_code(503); header('Content-Type: text/plain'); echo 'The card cannot be drawn on this server.'; exit; }
header('Content-Type: image/png');
header('Cache-Control: private, max-age=3600');
header('Content-Disposition: inline; filename="afrovanguard-birthday-' . substr($day, 0, 4) . '.png"');
echo $png;
