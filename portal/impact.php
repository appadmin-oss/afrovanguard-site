<?php
/**
 * portal/impact.php — the member's impact, what they were asked to confirm, and their
 * year report (lib/MemberImpact.php, ADR 0128).
 *
 *   POST ?action=record    { title, what, happened_on, names | group_size, verifier } → { ok, id }
 *   POST ?action=withdraw  { id }                    → { ok }
 *   POST ?action=decide    { id, yes, reason }       → { ok, status }   (only the person asked)
 *   POST ?action=report    { year }                  → { ok, serial, url, title }
 *
 * The member's id always comes from the session, never the body. Same-origin,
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
av_require_write($uid, 'impact', 20, 600);
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];
$r = match ((string) ($_GET['action'] ?? '')) {
    'record' => MemberImpact::record($uid, $in),
    'withdraw' => MemberImpact::withdraw($uid, (int) ($in['id'] ?? 0)),
    'decide' => MemberImpact::decide($uid, (int) ($in['id'] ?? 0), !empty($in['yes']), (string) ($in['reason'] ?? '')),
    'report' => MemberImpact::yearReport($uid, (int) ($in['year'] ?? 0)),
    default => null,
};
if ($r === null) json_out(['ok' => false, 'error' => 'Unknown action.'], 404);
json_out($r, !empty($r['ok']) ? 200 : 422);
