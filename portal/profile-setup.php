<?php
/**
 * portal/profile-setup.php — the joining step: one's own profile, and for an Afrovanguard
 * member their time and skills, a goal, a role and a project (lib/MemberOnboarding.php,
 * ADRs 0030 and 0079).
 *
 *   POST (JSON { first_name, last_name, gender, dob, phone, ec_name, ec_relation, ec_phone,
 *               profession, location, about, details?, goal?, role?, project?,
 *               idea_title?, idea_summary? }) → { ok, complete, missing, steps? }
 *                                              | { ok: false, part, error }
 *   POST (JSON { essentials_only: true, first_name … ec_phone }): an account whose older
 *               profile is done gives only the essentials (ADR 0107)
 *   POST (JSON { title_only: true, title }): set or clear one's own title (ADR 0137)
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
$in = is_array($in) ? $in : [];
if (!empty($in['title_only'])) {
    $r = MemberSetup::setTitle((int) $u['id'], (string) ($in['title'] ?? ''));
    json_out($r, $r['ok'] ? 200 : 422);
}
/* An account that finished the older profile gives only the essentials it lacks (ADR 0107). */
$r = !empty($in['essentials_only']) && MemberSetup::state((int) $u['id'])['profile_done']
    ? MemberSetup::saveEssentials((int) $u['id'], (string) ($u['email'] ?? ''), $in)
    : MemberOnboarding::submit((int) $u['id'], (string) ($u['email'] ?? ''), $in, LmsAuth::isOrgMember($u));
json_out($r, $r['ok'] ? 200 : 422);
