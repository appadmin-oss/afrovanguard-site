<?php
/**
 * portal/holiday.php — claim the holiday gift (lib/HolidayGift.php, ADR 0124).
 *
 *   POST ?action=claim  { how: pickup|delivery, phone?, address?, city?, state?, note? } → { ok, claim }
 *
 * The member's own claim only: the id comes from the session, never the body. Same-origin,
 * CSRF-checked and rate-limited, like every portal write.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
$uid = (int) $u['id'];
av_require_write($uid, 'holiday', 20, 600);
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];
if ((string) ($_GET['action'] ?? '') !== 'claim') json_out(['ok' => false, 'error' => 'Unknown action.'], 404);
$r = HolidayGift::claim($uid, $in);
json_out($r, !empty($r['ok']) ? 200 : (match ($r['code'] ?? '') { 'steps' => 403, 'gone' => 409, default => 422 }));
