<?php
/**
 * portal/commitment.php — a member's own commitment, CPI and certificates (lib/MeetingDiary.php, ADR 0032).
 *
 *   GET                  → { ok, current, previous, certificates, may_issue, pass }
 *   POST ?action=issue   → { ok, serial, quarter }  their own certificate for the quarter just ended, if they qualified
 *
 * Their own account only: the id comes from the session. CSRF-checked, at most 5 an hour.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
$uid = (int) $u['id'];
$today = class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d');
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') json_out(['ok' => true] + MeetingDiary::standing($uid, $today));
av_csrf_require();
if (!av_rate_ok('commit_issue_' . $uid, 5, 3600)) json_out(['ok' => false, 'error' => 'Try again in a little while.'], 429);
if ((string) ($_GET['action'] ?? '') !== 'issue') json_out(['ok' => false, 'error' => 'Unknown action.'], 422);
$r = MeetingDiary::issueOwn($uid, (string) ($u['email'] ?? ''), $today);
json_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'auth' ? 401 : (($r['code'] ?? '') === 'exists' ? 409 : 403)));
