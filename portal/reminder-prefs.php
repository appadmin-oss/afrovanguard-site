<?php
/**
 * portal/reminder-prefs.php — which reminders a member gets by email (lib/Nudges.php).
 *
 *   GET            → their settings
 *   POST (JSON)    → { kind, email: true|false }
 *
 * The bell always rings. Deadline reminders are always emailed.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
$uid = (int) $u['id'];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') json_out(['ok' => true, 'prefs' => Nudges::prefs($uid)]);
av_require_write($uid, 'nudge_prefs', 30, 600);
$in = json_decode((string) file_get_contents('php://input'), true);
$r = Nudges::setPref($uid, (string) ($in['kind'] ?? ''), !empty($in['email']));
json_out($r, empty($r['ok']) ? 422 : 200);
