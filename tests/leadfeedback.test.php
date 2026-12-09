<?php
/**
 * tests/leadfeedback.test.php — confidential feedback on Circle Leads, and
 * concerns that never reach the Lead (lib/LeadFeedback.php, COI Phase 6, ADR 0018).
 *
 * ── WHAT IS WORTH PINNING HERE ──────────────────────────────────────────────
 *   • Only an active member who attended a session gives feedback, once a session.
 *   • The Lead sees nothing until the window closes, then totals only, and
 *     only from three or more members. Never a name, a date or one person's answers.
 *   • Comments reach the Lead only once staff approve them; a changed comment waits again.
 *   • A "Not yet" on feeling safe reaches staff at once, whatever the threshold.
 *   • A concern from a circle names the Lead, so the Lead cannot read it,
 *     even when the Lead is the safeguarding lead.
 *
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

reset_users();
$db = Database::pdo();
LeadFeedback::ensure(); Safeguarding::ensure();
foreach (['circles', 'circle_members', 'circle_sessions', 'circle_checkins', 'circle_move_requests', 'mentorships', 'mentor_sessions', 'mentor_profiles',
          'lead_feedback', 'safeguarding_concerns'] as $t) {
    try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
}
MemberVerification::state(1);
$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$user = function (int $id, string $name, string $level, string $role = 'member') use ($db, $dom): int {
    $db->prepare("INSERT INTO lms_users (id,name,email,password_hash,role,status,created_at) VALUES (?,?,?,?,?,'active',?)")
       ->execute([$id, $name, 'f' . $id . '@' . $dom, 'x', $role, gmdate('Y-m-d H:i:s', time() - 86400 * 90)]);
    Levels::set($id, $level, 'test');
    return $id;
};
$L = $user(920, 'Feedback Lead', 'B', 'mentor');
Mentorship::becomeMentor($L, ['headline' => 'Lead', 'focus' => '', 'bio' => '', 'capacity' => 10, 'accepting' => true]);
$db->prepare("UPDATE mentor_profiles SET approval = 'approved' WHERE user_id = ?")->execute([$L]);
$c = (int) Circles::open($L, ['name' => 'Feedback Circle', 'level' => 'A'])['id'];
$m1 = $user(931, 'Ada One', 'A'); $m2 = $user(932, 'Bayo Two', 'A'); $m3 = $user(933, 'Chi Three', 'A'); $m4 = $user(934, 'Dele Four', 'A');
$out = $user(939, 'Not In A Circle', 'A');
foreach ([$m1, $m2, $m3, $m4] as $who) Circles::staffPlace($who, $c, 'test');

/* A programme session that began 30 days ago and ends in 10. */
$today = ProgrammeSessions::today();
$sess = ['session_id' => 'FBQ-' . substr($today, 0, 4), 'code' => 'FBQ', 'year' => (int) substr($today, 0, 4), 'name' => 'FBQ',
         'start_date' => date('Y-m-d', strtotime($today . ' -30 days')), 'end_date' => date('Y-m-d', strtotime($today . ' +10 days')),
         'theme' => '', 'cover_url' => '', 'featured' => false];
Database::metaSet('programme_sessions_cache', '');
ProgrammeSessions::useSource(fn (?int $y) => ['ok' => true, 'sessions' => [$sess]]);
ProgrammeSessions::calendar(true);
$closes = date('Y-m-d', strtotime($sess['end_date'] . ' 12:00 UTC') + LeadFeedback::CLOSE_DAYS * 86400);
$afterClose = strtotime($closes . ' 12:00 UTC') + 2 * 86400;

$yes = array_fill_keys(array_keys(LeadFeedback::STATEMENTS), 'yes');

/* ── who may answer ─────────────────────────────────────────────────────── */
ck('eligible: not before attending a session', !LeadFeedback::give($m1, $yes)['ok']);
$sid = (int) CircleSessions::schedule($L, $c, ['when' => gmdate('Y-m-d H:i', time() + 3600), 'tz' => 'UTC'])['id'];
$at = gmdate('Y-m-d H:i:s', time() - 5 * 86400);
$db->prepare('UPDATE circle_sessions SET scheduled_at = ? WHERE id = ?')->execute([$at, $sid]);
$db->prepare('UPDATE mentor_sessions SET scheduled_at = ? WHERE circle_session_id = ?')->execute([$at, $sid]);
CircleSessions::markAttendance($L, $sid, [$m1 => 'attended', $m2 => 'attended', $m3 => 'attended', $m4 => 'missed']);
ck('eligible: a member who missed every session cannot', !LeadFeedback::give($m4, $yes)['ok']);
ck('eligible: someone with no circle cannot', !LeadFeedback::give($out, $yes)['ok']);
ck('eligible: the Lead cannot rate themselves', !LeadFeedback::give($L, $yes)['ok']);
ck('mine: the form says when it closes', LeadFeedback::mine($m1)['can'] === true && LeadFeedback::mine($m1)['closes_on'] === $closes);

/* ── answering ──────────────────────────────────────────────────────────── */
ck('give: every statement needs an answer', !LeadFeedback::give($m1, ['listens' => 'yes'])['ok']);
ck('give: an unknown answer is refused', !LeadFeedback::give($m1, ['safe' => 'great'] + $yes)['ok']);
ck('give: a member answers', !empty(LeadFeedback::give($m1, $yes, 'Our Lead makes time for each of us.')['ok']));
ck('give: again changes it, never doubles', !empty(LeadFeedback::give($m1, ['growth' => 'mostly'] + $yes, 'Our Lead makes time for each of us.')['ok'])
    && (int) $db->query("SELECT COUNT(*) FROM lead_feedback WHERE member_id = $m1")->fetchColumn() === 1);
ck('give: a comment waits for staff', $db->query("SELECT comment_status FROM lead_feedback WHERE member_id = $m1")->fetchColumn() === 'pending');
$r2 = LeadFeedback::give($m2, ['safe' => 'not_yet'] + $yes);
ck('give: a "Not yet" on feeling safe points to the safeguarding desk', !empty($r2['ok']) && $r2['safety_prompt'] === true);
ck('give: no comment, nothing to moderate', $db->query("SELECT comment_status FROM lead_feedback WHERE member_id = $m2")->fetchColumn() === 'none');

/* ── what the Lead sees ─────────────────────────────────────────────────── */
$fl = LeadFeedback::forLead($L);
ck('lead: nothing while the window is open', count($fl) === 1 && $fl[0]['released'] === false && $fl[0]['why'] === 'collecting' && !isset($fl[0]['totals']) && !isset($fl[0]['count']));
$fl = LeadFeedback::forLead($L, $afterClose);
ck('lead: under three answers, nothing even after it closes', $fl[0]['released'] === false && $fl[0]['why'] === 'too_few' && !isset($fl[0]['totals']));

/* ── staff ──────────────────────────────────────────────────────────────── */
$sb = LeadFeedback::staffBoard();
ck('staff: a safety "Not yet" shows at once, under the threshold', $sb['leads'][0]['safety_flags'] === 1 && $sb['leads'][0]['totals'] === null);
ck('staff: never who answered', !preg_match('/Ada|Bayo|Chi Three|member_id|93[1-4]/', json_encode($sb)));
$pend = $sb['pending'];
ck('staff: the comment to moderate, without its author', count($pend) === 1 && $pend[0]['comment'] === 'Our Lead makes time for each of us.' && !isset($pend[0]['member_id']));
ck('moderate: hiding needs a reason', !LeadFeedback::moderate($pend[0]['id'], 'hide', '', 'staff')['ok']);
ck('moderate: the Lead cannot decide feedback about them', !LeadFeedback::moderate($pend[0]['id'], 'approve', '', 'staff', $L)['ok']);
ck('moderate: staff approve it', !empty(LeadFeedback::moderate($pend[0]['id'], 'approve', '', 'staff')['ok']));
ck('moderate: twice is refused', !LeadFeedback::moderate($pend[0]['id'], 'approve', '', 'staff')['ok']);

/* Third member, with a comment that names someone: staff hide it. */
LeadFeedback::give($m3, ['followup' => 'not_yet'] + $yes, 'Bayo told me the Lead shouts. I am Chi.');
$p3 = LeadFeedback::staffBoard()['pending'][0]['id'];
ck('moderate: staff hide an identifying comment', !empty(LeadFeedback::moderate($p3, 'hide', 'identifying', 'staff')['ok']));
LeadFeedback::give($m3, ['followup' => 'not_yet'] + $yes, 'Bayo told me the Lead shouts. I am Chi.');
ck('give: an unchanged comment keeps its decision', $db->query("SELECT comment_status FROM lead_feedback WHERE member_id = $m3")->fetchColumn() === 'hidden');
LeadFeedback::give($m3, ['followup' => 'not_yet'] + $yes, 'Sessions run long.');
ck('give: a changed comment waits for staff again', $db->query("SELECT comment_status FROM lead_feedback WHERE member_id = $m3")->fetchColumn() === 'pending');
LeadFeedback::give($m1, $yes, 'Our Lead makes time for each of us, always.');
ck('give: an approved comment that changes waits again', $db->query("SELECT comment_status FROM lead_feedback WHERE member_id = $m1")->fetchColumn() === 'pending');
foreach (LeadFeedback::staffBoard()['pending'] as $pp) LeadFeedback::moderate($pp['id'], 'approve', '', 'staff');
LeadFeedback::give($m2, ['safe' => 'not_yet'] + $yes, 'STILL-WAITING for staff');

/* ── released ───────────────────────────────────────────────────────────── */
ck('lead: still nothing before the window closes, with three', LeadFeedback::forLead($L)[0]['released'] === false);
ck('give: refused after the window closes', !LeadFeedback::give($m1, $yes, '', $afterClose)['ok']);
$fl = LeadFeedback::forLead($L, $afterClose)[0];
ck('lead: after it closes, totals from three', $fl['released'] === true && $fl['count'] === 3);
ck('lead: totals add up', $fl['totals']['safe']['not_yet'] === 1 && $fl['totals']['safe']['yes'] === 2 && $fl['totals']['followup']['not_yet'] === 1);
ck('lead: approved comments only', count($fl['comments']) === 2 && in_array('Sessions run long.', $fl['comments'], true) && !str_contains(json_encode($fl), 'STILL-WAITING'));
ck('lead: no names, ids or dates', !preg_match('/Ada|Bayo|Chi|member|created|updated|93[1-4]/', json_encode($fl)));
ck('lead: another Lead sees none of it', LeadFeedback::forLead($out, $afterClose) === []);

/* ── concerns ───────────────────────────────────────────────────────────── */
ck('concern: someone with no circle uses the public page', !LeadFeedback::concern($out, ['category' => 'conduct', 'facts' => 'Something happened at the session.'])['ok']);
Safeguarding::setRole('lead', $L, ['id' => 1, 'role' => 'superadmin']);
$cr = LeadFeedback::concern($m2, ['category' => 'harm', 'facts' => 'Our Lead made a member stand outside in the rain as punishment.', 'anonymous' => true]);
ck('concern: it reaches the safeguarding desk', !empty($cr['ok']) && $cr['case_no'] !== '');
$case = Safeguarding::get((int) $cr['id']);
ck('concern: the Lead is named in it, whatever it is about', in_array((string) $L, explode(',', (string) $case['named_ids']), true));
ck('concern: the Lead cannot read it, even as safeguarding lead', !Safeguarding::canRead($case, $L) && Safeguarding::queueFor($L) === []);
ck('concern: anonymous keeps no account', (int) $case['reporter_id'] === 0 && $case['source'] === 'circle');
Safeguarding::setRole('lead', 0, ['id' => 1, 'role' => 'superadmin']);

ProgrammeSessions::useSource(null);
Database::metaSet('programme_sessions_cache', '');
