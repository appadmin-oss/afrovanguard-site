<?php
/**
 * portal/break.php — take a break, or come back (lib/MemberBreak.php, ADR 0034).
 *
 *   GET                                        → { ok, break, steps, max_until }
 *   POST ?action=take (JSON { until, note })   → { ok, break }
 *   POST ?action=end                           → { ok }
 *
 * Their own account only: the id and email come from the session, never the request.
 * CSRF-checked, and at most 10 changes an hour.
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
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') json_out(['ok' => true] + MemberBreak::state($uid, $today));
av_csrf_require();
if (!av_rate_ok('member_break_' . $uid, 10, 3600)) json_out(['ok' => false, 'error' => 'That is several changes in an hour. Try again later.'], 429);
$in = json_decode((string) file_get_contents('php://input'), true);
$in = is_array($in) ? $in : [];
$r = match ((string) ($_GET['action'] ?? '')) {
    'take' => MemberBreak::take($uid, (string) ($u['email'] ?? ''), (string) ($in['until'] ?? ''), (string) ($in['note'] ?? ''), $today),
    'end' => MemberBreak::end($uid, (string) ($u['email'] ?? ''), $today),
    default => ['ok' => false, 'code' => 'invalid', 'error' => 'Unknown action.'],
};
json_out($r, $r['ok'] ? 200 : MemberBreak::status($r));
