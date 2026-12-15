<?php
/**
 * portal/profile-setup.php — save one's own member profile (lib/MemberSetup.php, ADR 0030).
 *
 *   POST (JSON { profession, location, about, phone }) → { ok, profession, location, about, phone, complete, missing }
 *
 * Their own account only: the id and email come from the session, never the request.
 * CSRF-checked, and at most 20 saves an hour.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/people.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') json_out(['ok' => true] + MemberSetup::state((int) $u['id']));
av_csrf_require();
if (!av_rate_ok('member_setup_' . (int) $u['id'], 20, 3600)) json_out(['ok' => false, 'error' => 'You have saved several times in the last hour. Try again later.'], 429);
$in = json_decode((string) file_get_contents('php://input'), true);
$r = MemberSetup::save((int) $u['id'], (string) ($u['email'] ?? ''), is_array($in) ? $in : []);
json_out($r, $r['ok'] ? 200 : 422);
