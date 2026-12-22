<?php
/**
 * portal/yearletter.php — the year-end letter was read (lib/YearLetter.php, ADR 0097).
 *
 *   POST ?action=seen → { ok }
 *
 * The member's own record only (the id comes from the session); same-origin,
 * CSRF-checked and rate-limited. Only this season's letter can be marked.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
$uid = (int) $u['id'];
av_require_write($uid, 'yearletter', 20, 600);
if ((string) ($_GET['action'] ?? '') !== 'seen') json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
$ok = YearLetter::markSeen($uid, av_today_tz(av_user_tz($uid)));
json_out(['ok' => $ok] + ($ok ? [] : ['error' => 'There is no letter this season.']), $ok ? 200 : 422);
