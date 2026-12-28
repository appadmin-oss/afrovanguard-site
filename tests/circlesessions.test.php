<?php
/**
 * tests/circlesessions.test.php — the weekly Influence Session (lib/CircleSessions.php,
 * COI Phase 2, ADR 0014).
 *
 * ── WHAT IS WORTH PINNING HERE ──────────────────────────────────────────────
 *   • One circle session makes one mentor_sessions row per member, so the
 *     engines that read mentor sessions (consistency, health, promotion)
 *     count circle sessions. Attendance lands on those rows.
 *   • Every refusal: only the Lead schedules, cancels and marks; only the
 *     member or the Lead writes a commitment; only a partner checks in.
 *   • A partner sees title and date, never a miss reason, and cannot close
 *     the commitment. The Lead can (Commitments::canManage).
 *   • The mid-week nudge goes once per session, only where nobody checked in.
 *
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

reset_users();
$db = Database::pdo();
CircleSessions::ensure();
foreach (['circles', 'circle_members', 'circle_sessions', 'circle_checkins', 'mentorships', 'mentor_sessions', 'mentor_profiles'] as $t) {
    try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
}
$db->exec("DELETE FROM commitments WHERE source_kind = 'circle'");

$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$user = function (int $id, string $name, string $level) use ($db, $dom): int {
    $db->prepare('INSERT INTO lms_users (id,name,email,password_hash) VALUES (?,?,?,?)')->execute([$id, $name, 's' . $id . '@' . $dom, 'x']);
    Levels::set($id, $level, 'test');
    return $id;
};
$lead = $user(600, 'Lead Tola', 'B');
$other = $user(601, 'Other Lead', 'B');
foreach ([$lead, $other] as $l) {
    Mentorship::becomeMentor($l, ['headline' => 'Lead', 'focus' => '', 'bio' => '', 'capacity' => 10, 'accepting' => true]);
    $db->prepare("UPDATE mentor_profiles SET approval = 'approved' WHERE user_id = ?")->execute([$l]);
}
$cid = (int) (Circles::open($lead, ['name' => 'Yaba Builders', 'level' => 'A'])['id'] ?? 0);
$empty = (int) (Circles::open($other, ['name' => 'Empty Circle', 'level' => 'A'])['id'] ?? 0);
$m = [];
foreach ([1, 2, 3, 4, 5] as $i) {
    $m[$i] = $user(610 + $i, 'Vanguard ' . $i, 'A');
    Circles::ask($m[$i], $cid, '');
    $st = $db->prepare("SELECT id FROM circle_members WHERE circle_id = ? AND user_id = ? AND status = 'pending'"); $st->execute([$cid, $m[$i]]);
    Circles::respond($lead, (int) $st->fetchColumn(), true);
}
$outsider = $user(630, 'Not In Circle', 'A');

/* ── the subject library ───────────────────────────────────────────────── */
$subs = CircleSessions::subjects();
$tenets = array_values(array_filter($subs, fn($s) => $s['title'] !== CircleSessions::THEME[0]));
ck('subjects: seeded with the seven tenets', count($tenets) === 7);
ck('subjects: the 2027 theme, Substance, is a subject too (ADR 0141)', count($subs) === 8 && count(array_filter($subs, fn($s) => $s['value'] === 'Substance')) === 1);
ck('subjects: each has a prompt and a practice line', !array_filter($subs, fn($s) => $s['prompt'] === '' || $s['practice'] === ''));
ck('subjects: two-word values are matched (Communal Spirit)', count(array_filter($subs, fn($s) => $s['value'] === 'Communal Spirit')) === 1);
CircleSessions::ensure();
ck('subjects: seeding is not repeated', count(CircleSessions::subjects()) === 8);

/* ── the agenda ─────────────────────────────────────────────────────────── */
ck('agenda: the framework\'s seven items add up to 60 minutes', count(CircleSessions::AGENDA) === 7 && array_sum(array_column(CircleSessions::AGENDA, 1)) === 60);
ck('agenda: the invite text names the subject and the commitment rule', str_contains(CircleSessions::agendaText('Diligence', 'A bribe at the gate'), 'Subject of the week: Diligence') && str_contains(CircleSessions::agendaText(), 'one commitment'));

/* ── scheduling ─────────────────────────────────────────────────────────── */
$soon = gmdate('Y-m-d H:i', time() + 2 * 86400);
ck('schedule: only the circle\'s Lead may schedule', !CircleSessions::schedule($other, $cid, ['when' => $soon])['ok']);
ck('schedule: a member cannot schedule', !CircleSessions::schedule($m[1], $cid, ['when' => $soon])['ok']);
ck('schedule: a time is required', !CircleSessions::schedule($lead, $cid, ['when' => ''])['ok']);
ck('schedule: a time in the past is refused', !CircleSessions::schedule($lead, $cid, ['when' => gmdate('Y-m-d H:i', time() - 2 * 86400)])['ok']);
ck('schedule: a circle with no members is refused', !CircleSessions::schedule($other, $empty, ['when' => $soon])['ok']);
$r = CircleSessions::schedule($lead, $cid, ['when' => $soon, 'subject_id' => $subs[4]['id'], 'dilemma' => 'A clerk asks for "something for the weekend".', 'meet_url' => 'http://insecure.example']);
ck('schedule: the Lead schedules a session', !empty($r['ok']));
$next = (int) ($r['id'] ?? 0);
$s = CircleSessions::get($next);
ck('schedule: the subject is taken from the library', ($s['subject'] ?? '') === $subs[4]['title']);
ck('schedule: an http link is not stored', ($s['meet_url'] ?? 'x') === '');
ck('schedule: the default length is 60 minutes', (int) ($s['duration_min'] ?? 0) === 60);
$rows = (int) $db->query('SELECT COUNT(*) FROM mentor_sessions WHERE circle_session_id = ' . $next)->fetchColumn();
ck('schedule: one mentor_sessions row per member', $rows === 5);
$onCircle = (int) $db->query('SELECT COUNT(*) FROM mentor_sessions s JOIN mentorships m ON m.id = s.mentorship_id WHERE s.circle_session_id = ' . $next . ' AND m.circle_id = ' . $cid . ' AND m.mentor_id = ' . $lead)->fetchColumn();
ck('schedule: each row is on that member\'s circle mentorship with the Lead', $onCircle === 5);
ck('member view: the next session shows for a member', (CircleSessions::memberView($m[2])['next']['id'] ?? 0) === $next);
ck('member view: nothing for someone outside the circle', CircleSessions::memberView($outsider)['next'] === null);
ck('attendance: cannot be marked before the session starts', !CircleSessions::markAttendance($lead, $next, [$m[1] => 'attended'])['ok']);

/* A session already held: put one in the past directly (schedule() refuses the past). */
$r2 = CircleSessions::schedule($lead, $cid, ['when' => gmdate('Y-m-d H:i', time() + 3600), 'subject' => 'Accountability']);
$held = (int) $r2['id'];
$past = gmdate('Y-m-d H:i:s', time() - 4 * 86400);
$db->prepare('UPDATE circle_sessions SET scheduled_at = ? WHERE id = ?')->execute([$past, $held]);
$db->prepare('UPDATE mentor_sessions SET scheduled_at = ? WHERE circle_session_id = ?')->execute([$past, $held]);

/* ── attendance ─────────────────────────────────────────────────────────── */
ck('attendance: only the Lead may mark it', !CircleSessions::markAttendance($m[1], $held, [$m[1] => 'attended'])['ok']);
ck('attendance: nothing valid to mark is refused', !CircleSessions::markAttendance($lead, $held, [$m[1] => 'maybe'])['ok']);
$a = CircleSessions::markAttendance($lead, $held, [$m[1] => 'attended', $m[2] => 'attended', $m[3] => 'attended', $m[4] => 'attended', $m[5] => 'missed', $outsider => 'attended']);
ck('attendance: the Lead marks the roll (an outsider is ignored)', !empty($a['ok']) && (int) $a['marked'] === 5);
ck('attendance: the session is now held', (CircleSessions::get($held)['status'] ?? '') === 'held');
$att = $db->query("SELECT COUNT(*) FROM mentor_sessions WHERE circle_session_id = $held AND attendance = 'attended' AND duration_min = 60")->fetchColumn();
ck('attendance: lands on the members\' mentor_sessions rows with the length', (int) $att === 4);
$cons = Mentorship::memberConsistency($m[1]);
ck('attendance: the member\'s consistency counts the circle session', is_array($cons) && json_encode($cons) !== '[]');

/* ── commitments ────────────────────────────────────────────────────────── */
ck('commit: too short to be an action is refused', !CircleSessions::commit($m[1], $held, $m[1], 'Try')['ok']);
ck('commit: someone else\'s commitment cannot be written by a member', !CircleSessions::commit($m[2], $held, $m[1], 'Read two chapters of the constitution')['ok']);
ck('commit: an outsider is not on the roll', !CircleSessions::commit($lead, $held, $outsider, 'Read two chapters of the constitution')['ok']);
$c1 = CircleSessions::commit($m[1], $held, $m[1], 'Visit two shops about the drainage levy');
ck('commit: a member writes their own', !empty($c1['ok']));
$again = CircleSessions::commit($m[1], $held, $m[1], 'Visit three shops about the drainage levy');
ck('commit: writing again updates the same commitment', !empty($again['ok']) && $again['id'] === $c1['id'] && !empty($again['updated']));
$c2 = CircleSessions::commit($lead, $held, $m[2], 'Teach my sister to open a savings account');
ck('commit: the Lead writes one for a member', !empty($c2['ok']));
$row = Commitments::get((int) $c1['id']);
ck('commit: it is an ordinary commitment owned by the member', ($row['source_kind'] ?? '') === 'circle' && (int) $row['member_id'] === $m[1] && $row['status'] === 'open');
ck('commit: due before the next session (the day before it)', substr((string) $row['due'], 0, 10) === gmdate('Y-m-d', strtotime($soon . ' UTC') - 86400));
ck('commit: the Lead answers for it on the escalation ladder', Commitments::chairOf($row) === $lead);
ck('commit: the owner can manage it', Commitments::canManage($m[1], $row));
ck('commit: the Lead can manage it', Commitments::canManage($lead, $row));
ck('commit: a partner cannot manage it', !Commitments::canManage($m[2], $row));
ck('commit: another Lead cannot manage it', !Commitments::canManage($other, $row));
$missing = array_column(CircleSessions::missingCommitments($held), 'id');
ck('missing: members who came and have no commitment are listed', $missing === array_values(array_filter([$m[3], $m[4]], fn($x) => in_array($x, $missing, true))) && count($missing) === 2);
ck('missing: a member who did not come is not listed', !in_array($m[5], $missing, true));

/* ── partners ───────────────────────────────────────────────────────────── */
$view = CircleSessions::memberView($m[2]);
$pc = $view['partners'][0]['commitments'][0] ?? [];
ck('partners: member 2 sees partner 1\'s commitment', ($view['partners'][0]['id'] ?? 0) === $m[1] && ($pc['title'] ?? '') === 'Visit three shops about the drainage levy');
ck('partners: the view carries no miss reason', !array_key_exists('miss_reason', $pc));
ck('partners: a member sees their own commitment', (CircleSessions::memberView($m[1])['mine'][0]['id'] ?? 0) === (int) $c1['id']);
ck('check-in: the owner cannot check in on themselves', !CircleSessions::checkIn($m[1], (int) $c1['id'])['ok']);
ck('check-in: someone who is not the partner is refused', !CircleSessions::checkIn($m[3], (int) $c1['id'])['ok']);
ck('check-in: an outsider is refused', !CircleSessions::checkIn($outsider, (int) $c1['id'])['ok']);
ck('check-in: the partner checks in', CircleSessions::checkIn($m[2], (int) $c1['id'], 'Called on Tuesday')['ok']);
ck('check-in: twice in a day is refused', !CircleSessions::checkIn($m[2], (int) $c1['id'])['ok']);
ck('check-in: it does not close the commitment', (Commitments::get((int) $c1['id'])['status'] ?? '') === 'open');
$v1 = CircleSessions::memberView($m[1])['mine'][0] ?? [];
ck('check-in: the owner sees who checked in', ($v1['last_checkin']['by'] ?? '') === 'Vanguard 2');
ck('check-in: the partner sees they checked in', !empty(CircleSessions::memberView($m[2])['partners'][0]['commitments'][0]['i_checked_in']));

/* ── the mid-week nudge ─────────────────────────────────────────────────── */
$sent = CircleSessions::nudgePartners();
// m1 (partner of m2) has an open commitment from m2 with no check-in → m1 is nudged once.
// m2's partner m1 has one but m2 checked in → no nudge. m3/m4/m5 have no commitments → none.
ck('nudge: one reminder, where a partner has an open commitment nobody checked in on', $sent === 1);
ck('nudge: the session is marked so it is not nudged twice', (CircleSessions::get($held)['nudged_at'] ?? '') !== '' && CircleSessions::nudgePartners() === 0);
ck('nudge: a session still to come is not nudged', (CircleSessions::get($next)['nudged_at'] ?? 'x') === '');

/* ── cancelling ─────────────────────────────────────────────────────────── */
ck('cancel: only the Lead may cancel', !CircleSessions::cancel($m[1], $next)['ok']);
ck('cancel: a held session cannot be cancelled', !CircleSessions::cancel($lead, $held)['ok']);
ck('cancel: the Lead cancels a session to come', CircleSessions::cancel($lead, $next)['ok']);
$cx = (int) $db->query("SELECT COUNT(*) FROM mentor_sessions WHERE circle_session_id = $next AND attendance = 'cancelled'")->fetchColumn();
ck('cancel: every member\'s row is cancelled with it', $cx === 5);
ck('cancel: it no longer shows as the next session', CircleSessions::memberView($m[1])['next'] === null);
ck('cancel: a cancelled session takes no commitments', !CircleSessions::commit($m[1], $next, $m[1], 'Something for a cancelled week')['ok']);
ck('lead view: forCircle lists the held session with its roll', (CircleSessions::forCircle($cid)[0]['id'] ?? 0) === $held && count(CircleSessions::forCircle($cid)[0]['members']) === 5);
