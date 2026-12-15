<?php
/**
 * tests/influencereports.test.php — the Influence Report, written together
 * (lib/InfluenceReports.php, COI Phase 5, ADR 0017).
 *
 * ── WHAT IS WORTH PINNING HERE ──────────────────────────────────────────────
 *   • Each person writes only their own part: the member, the Lead, a partner.
 *   • A partner sees nothing of the report but their own note.
 *   • Facts are counted from records over the programme session's dates, and
 *     private journal entries are never counted. Sending freezes them.
 *   • Review: 14 days, a correction goes to the Lead and holds the report open
 *     until resolved; final when the member agrees or review ends clean.
 *   • No score anywhere.
 *
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

reset_users();
$db = Database::pdo();
InfluenceReports::ensure();
foreach (['circles', 'circle_members', 'circle_sessions', 'circle_checkins', 'circle_move_requests', 'mentorships', 'mentor_sessions', 'mentor_profiles',
          'member_territories', 'influence_journal', 'influence_reports', 'influence_report_witness', 'influence_report_thread'] as $t) {
    try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
}
try { $db->exec("DELETE FROM commitments WHERE source_kind = 'circle'"); } catch (Throwable $e) {}
try { $db->exec('DELETE FROM member_profiles WHERE user_id BETWEEN 900 AND 999'); } catch (Throwable $e) {}
MemberVerification::state(1);
$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$user = function (int $id, string $name, string $level, string $role = 'member') use ($db, $dom): int {
    $db->prepare("INSERT INTO lms_users (id,name,email,password_hash,role,created_at) VALUES (?,?,?,?,?,?)")
       ->execute([$id, $name, 'r' . $id . '@' . $dom, 'x', $role, gmdate('Y-m-d H:i:s', time() - 86400 * 90)]);
    Levels::set($id, $level, 'test');
    return $id;
};
$user(900, 'Report Lead', 'B', 'mentor');
Mentorship::becomeMentor(900, ['headline' => 'Lead', 'focus' => '', 'bio' => '', 'capacity' => 10, 'accepting' => true]);
$db->prepare("UPDATE mentor_profiles SET approval = 'approved' WHERE user_id = 900")->execute();
$L = 900; $L2 = $user(901, 'Other Lead', 'B', 'mentor');
$c = (int) Circles::open($L, ['name' => 'Report Circle', 'level' => 'A'])['id'];
$m = $user(910, 'Ngozi Member', 'A'); $p = $user(911, 'Partner Pat', 'A'); $x = $user(912, 'Third Member', 'A'); $y = $user(914, 'Fourth Member', 'A'); $out = $user(913, 'Outsider', 'A');
foreach ([$m, $p, $x, $y] as $who) Circles::staffPlace($who, $c, 'test');

/* A programme session that ended yesterday, served in place of CACENTRE. */
$today = ProgrammeSessions::today();
$from = date('Y-m-d', strtotime($today . ' -40 days')); $to = date('Y-m-d', strtotime($today . ' -1 day'));
$yr = (int) substr($to, 0, 4);
$sess = ['session_id' => 'TONI-' . $yr, 'code' => 'TONI', 'year' => $yr, 'name' => 'TONI', 'start_date' => $from, 'end_date' => $to, 'theme' => '', 'cover_url' => '', 'featured' => false];
Database::metaSet('programme_sessions_cache', '');
ProgrammeSessions::useSource(fn (?int $y) => ['ok' => true, 'sessions' => [$sess]]);
ProgrammeSessions::calendar(true);

/* Records inside the period: two sessions (one attended), commitments, check-ins, journal. */
$mk = function (int $daysAgo) use ($L, $c, $db): int {
    $id = (int) CircleSessions::schedule($L, $c, ['when' => gmdate('Y-m-d H:i', time() + 3600), 'tz' => 'UTC'])['id'];
    $at = gmdate('Y-m-d H:i:s', time() - $daysAgo * 86400);
    $db->prepare('UPDATE circle_sessions SET scheduled_at = ? WHERE id = ?')->execute([$at, $id]);
    $db->prepare('UPDATE mentor_sessions SET scheduled_at = ? WHERE circle_session_id = ?')->execute([$at, $id]);
    return $id;
};
$s1 = $mk(20); $s2 = $mk(10);
CircleSessions::markAttendance($L, $s1, [$m => 'attended', $p => 'attended', $x => 'attended', $y => 'attended']);
CircleSessions::markAttendance($L, $s2, [$m => 'missed', $p => 'attended', $x => 'attended', $y => 'attended']);
InfluenceJournal::setTerritories($m, ['community', 'family']);
$k1 = (int) CircleSessions::commit($L, $s1, $m, 'Organise the street clean-up with neighbours', 'community')['id'];
$k2 = (int) CircleSessions::commit($L, $s2, $m, 'Read to my younger sister every evening', 'family')['id'];
$db->prepare('UPDATE commitments SET due = ? WHERE id IN (?, ?)')->execute([date('Y-m-d', strtotime($today . ' -5 days')), $k1, $k2]);
ck('setup: the partner checks in', !empty(CircleSessions::checkIn($p, $k1, 'Called her')['ok']));
Commitments::complete($k1, $m);
InfluenceJournal::write($m, ['body' => 'SHARED-ONE the clean-up happened', 'kind' => 'lead', 'territory' => 'community']);
InfluenceJournal::write($m, ['body' => 'PRIVATE-ONE I was tired', 'territory' => 'family']);
InfluenceJournal::write($m, ['body' => 'STORY-ONE twelve neighbours came', 'kind' => 'shareable', 'consent' => true, 'territory' => 'community']);
/* Everything above happened inside the session, which ended yesterday. */
$inside = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
$db->prepare('UPDATE circle_checkins SET created_at = ?')->execute([$inside]);
$db->prepare('UPDATE influence_journal SET created_at = ?')->execute([$inside]);

/* ── the seven values ───────────────────────────────────────────────────── */
$vals = InfluenceReports::values();
ck('values: the seven tenets', count($vals) === 7 && isset($vals['accountability'], $vals['individuation']));

/* ── opening ────────────────────────────────────────────────────────────── */
ck('start: only the circle\'s Lead', !InfluenceReports::openForCircle($L2, $c, $sess['session_id'])['ok']);
ck('start: an unknown session is refused', !InfluenceReports::openForCircle($L, $c, 'NOPE-2001')['ok']);
$st = InfluenceReports::openForCircle($L, $c, $sess['session_id']);
ck('start: one draft per member', !empty($st['ok']) && $st['opened'] === 4);
ck('start: again opens none', InfluenceReports::openForCircle($L, $c, $sess['session_id'])['opened'] === 0);
ck('open: someone with no circle gets none', !InfluenceReports::open($out, ProgrammeSessions::find($sess['session_id']))['ok']);
$rid = (int) $db->query("SELECT id FROM influence_reports WHERE member_id = $m")->fetchColumn();
$r = InfluenceReports::get($rid);
ck('open: it belongs to the Lead, over the session\'s dates', (int) $r['lead_id'] === $L && $r['period_from'] === $from && $r['period_to'] === $to && $r['status'] === 'draft');

/* ── who sees what ──────────────────────────────────────────────────────── */
$vm = InfluenceReports::view($rid, $m); $vl = InfluenceReports::view($rid, $L);
ck('view: the member and the Lead see it', $vm['role'] === 'member' && $vl['role'] === 'lead');
ck('view: another Lead and an outsider do not', InfluenceReports::view($rid, $L2) === null && InfluenceReports::view($rid, $out) === null);
ck('view: a circle member who is not a partner does not', InfluenceReports::view($rid, $x) === null);
$partnerOfM = array_map(fn ($q) => (int) $q['id'], Circles::partnersOf($m));
ck('setup: Pat is Ngozi\'s only partner', $partnerOfM === [$p]);
$pp = $p;
$vp = InfluenceReports::view($rid, $pp);
ck('view: a partner sees only their note box', $vp['role'] === 'partner' && !isset($vp['facts']) && !isset($vp['assessment']) && !isset($vp['thread']) && !isset($vp['reflection']));

/* ── facts from records ─────────────────────────────────────────────────── */
$f = $vm['facts'];
ck('facts: sessions attended and missed in the period', $f['sessions']['attended'] === 1 && $f['sessions']['missed'] === 1);
ck('facts: commitments kept and open', $f['commitments']['done'] === 1 && $f['commitments']['open'] === 1);
ck('facts: check-ins received', $f['checkins']['received'] === 1);
ck('facts: shared journal entries counted', $f['journal']['shared_with_lead'] === 2 && $f['journal']['stories'] === 1);
ck('facts: private entries are not counted at all', !str_contains(json_encode($f), 'PRIVATE') && array_sum(array_column($f['territories'], 'shared')) === 2);
ck('facts: territories the member picked only', array_column($f['territories'], 'label') === ['Family', 'Community']);
ck('facts: no score or percentage anywhere', !preg_match('/score|percent|index/i', json_encode($vm)));

/* ── writing together ───────────────────────────────────────────────────── */
ck('member: writes their part', !empty(InfluenceReports::saveMember($m, $rid, ['reflection' => 'I learned to ask for help.', 'values' => ['accountability' => 'I owned the missed session.', 'bogus' => 'x']])['ok']));
ck('member: unknown values are dropped', !array_key_exists('bogus', json_decode((string) InfluenceReports::get($rid)['member_values_json'], true)));
ck('member: cannot write the Lead\'s part', !InfluenceReports::saveLead($m, $rid, ['assessment' => 'I am great'])['ok']);
ck('lead: cannot write the member\'s part', !InfluenceReports::saveMember($L, $rid, ['reflection' => 'x'])['ok']);
ck('lead: an unknown recommendation is refused', !InfluenceReports::saveLead($L, $rid, ['recommendation' => 'promote-now'])['ok']);
ck('partner: a short note is refused', !InfluenceReports::saveWitness($pp, $rid, 'ok')['ok']);
ck('partner: adds a note', !empty(InfluenceReports::saveWitness($pp, $rid, 'She brought twelve neighbours to the clean-up.')['ok']));
ck('partner: one note, updated not doubled', !empty(InfluenceReports::saveWitness($pp, $rid, 'She brought twelve neighbours, and thanked each one.')['ok']) && (int) $db->query("SELECT COUNT(*) FROM influence_report_witness WHERE report_id = $rid")->fetchColumn() === 1);
ck('partner: a non-partner cannot add one', !InfluenceReports::saveWitness($x, $rid, 'I saw nothing much at all.')['ok']);
ck('comment: an outsider cannot talk', !InfluenceReports::comment($out, $rid, 'hi there')['ok']);
ck('comment: a partner cannot talk in the thread', !InfluenceReports::comment($pp, $rid, 'hi there')['ok']);
ck('comment: member and Lead can', !empty(InfluenceReports::comment($m, $rid, 'Can we add the reading?')['ok']) && !empty(InfluenceReports::comment($L, $rid, 'Yes, add it under Diligence.')['ok']));
ck('correct: not while a draft', !InfluenceReports::correct($m, $rid, 'The session count is wrong')['ok']);

/* ── sending ────────────────────────────────────────────────────────────── */
ck('send: only the Lead', !InfluenceReports::send($m, $rid)['ok']);
InfluenceReports::saveLead($L, $rid, ['recommendation' => 'grow', 'assessment' => 'Too short']);
ck('send: needs an assessment of substance', !InfluenceReports::send($L, $rid)['ok']);
InfluenceReports::saveLead($L, $rid, ['assessment' => 'Ngozi led the clean-up and grew in confidence.', 'values' => ['communal' => 'Brought the street together.'], 'recommendation' => '']);
ck('send: needs a recommendation', !InfluenceReports::send($L, $rid)['ok']);
InfluenceReports::saveLead($L, $rid, ['recommendation' => 'grow']);
$t0 = time();
ck('send: the Lead sends it for review', !empty(InfluenceReports::send($L, $rid, $t0)['ok']));
$r = InfluenceReports::get($rid);
ck('send: review ends in 14 days', $r['status'] === 'review' && abs(strtotime($r['review_ends_at'] . ' UTC') - ($t0 + 14 * 86400)) < 5);
ck('send: twice is refused', !InfluenceReports::send($L, $rid)['ok']);
InfluenceJournal::write($m, ['body' => 'SHARED-TWO after sending', 'kind' => 'lead', 'territory' => 'community']);
$db->prepare("UPDATE influence_journal SET created_at = ? WHERE body LIKE 'SHARED-TWO%'")->execute([$inside]);
ck('send: facts are frozen', InfluenceReports::view($rid, $m)['facts']['journal']['shared_with_lead'] === 2);
ck('lead: an edit in review is noted in the thread', !empty(InfluenceReports::saveLead($L, $rid, ['assessment' => 'Ngozi led the clean-up and grew in confidence. She also read nightly.'])['ok'])
    && str_contains(json_encode(InfluenceReports::view($rid, $m)['thread']), 'updated their assessment'));
// Review finding 1: a change in review gives the member the full period again.
// As if it were day 13: one day left on the clock, then the Lead changes their part.
$db->prepare('UPDATE influence_reports SET review_ends_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() + 86400), $rid]);
InfluenceReports::saveLead($L, $rid, ['recommendation' => 'support']);
ck('lead: an edit in review restarts the 14 days', strtotime(InfluenceReports::get($rid)['review_ends_at'] . ' UTC') >= time() + 14 * 86400 - 5);
ck('sweep: the old deadline no longer finalises a changed report', InfluenceReports::sweep(time() + 2 * 86400)['finalised'] === 0 && InfluenceReports::get($rid)['status'] === 'review');
$before = InfluenceReports::get($rid)['review_ends_at'];
ck('lead: an unchanged save in review leaves the deadline alone', !empty(InfluenceReports::saveLead($L, $rid, [])['ok']) && InfluenceReports::get($rid)['review_ends_at'] === $before);
InfluenceReports::saveLead($L, $rid, ['recommendation' => 'grow']);

/* ── corrections ────────────────────────────────────────────────────────── */
ck('correct: only the member', !InfluenceReports::correct($L, $rid, 'The session count is wrong')['ok']);
ck('correct: too short is refused', !InfluenceReports::correct($m, $rid, 'wrong')['ok']);
$cr = InfluenceReports::correct($m, $rid, 'I was at the second session, I came late.');
ck('correct: the member raises one', !empty($cr['ok']));
ck('correct: staff see it', count(InfluenceReports::staffSummary()['corrections']) === 1);
ck('agree: refused while a correction is open', !InfluenceReports::agree($m, $rid)['ok']);
ck('sweep: an open correction holds it past 14 days', InfluenceReports::sweep($t0 + 15 * 86400)['finalised'] === 0 && InfluenceReports::get($rid)['status'] === 'review');
ck('resolve: not by another Lead', !InfluenceReports::resolve($L2, (int) $cr['id'], 'Fixed it')['ok']);
ck('resolve: needs a note', !InfluenceReports::resolve($L, (int) $cr['id'], '')['ok']);
// Review finding 7: staff never resolve a correction on a report they are part of.
ck('resolve: staff who are the report\'s Lead are refused', !InfluenceReports::resolve(0, (int) $cr['id'], 'Fixed it from the Studio', 'staff', $L)['ok']);
ck('resolve: staff who are the member are refused', !InfluenceReports::resolve(0, (int) $cr['id'], 'Fixed it from the Studio', 'staff', $m)['ok']);
$db->prepare("UPDATE mentor_sessions SET attendance = 'attended' WHERE circle_session_id = ? AND mentorship_id IN (SELECT id FROM mentorships WHERE mentee_id = ?)")->execute([$s2, $m]);
ck('resolve: the Lead resolves it', !empty(InfluenceReports::resolve($L, (int) $cr['id'], 'Marked you present for the second session.')['ok']));
ck('resolve: the facts are counted again', InfluenceReports::view($rid, $m)['facts']['sessions']['attended'] === 2);
ck('resolve: twice is refused', !InfluenceReports::resolve($L, (int) $cr['id'], 'Again')['ok']);
ck('resolve: staff no longer see it', count(InfluenceReports::staffSummary()['corrections']) === 0);

/* ── final ──────────────────────────────────────────────────────────────── */
ck('agree: only the member', !InfluenceReports::agree($L, $rid)['ok']);
ck('agree: the member agrees and it is final', !empty(InfluenceReports::agree($m, $rid)['ok']) && InfluenceReports::get($rid)['status'] === 'final' && InfluenceReports::get($rid)['finalised_how'] === 'agreed');
ck('final: nobody edits any more', !InfluenceReports::saveMember($m, $rid, ['reflection' => 'x'])['ok'] && !InfluenceReports::saveLead($L, $rid, ['assessment' => 'x'])['ok']
    && !InfluenceReports::saveWitness($pp, $rid, 'A late note from the partner.')['ok'] && !InfluenceReports::comment($m, $rid, 'late')['ok']);
ck('final: can flags are all off', !array_filter(InfluenceReports::view($rid, $m)['can']));

/* ── a partner who leaves the circle loses the report ─────────────────── */
Mentorship::becomeMentor($L2, ['headline' => 'Lead', 'focus' => '', 'bio' => '', 'capacity' => 10, 'accepting' => true]);
$db->prepare("UPDATE mentor_profiles SET approval = 'approved' WHERE user_id = ?")->execute([$L2]);
$c2 = (int) Circles::open($L2, ['name' => 'Other Circle', 'level' => 'A'])['id'];
ck('setup: Pat moves circles', !empty(Circles::staffMove($p, $c2, 'Moved for the test', 'test')['ok']));
ck('partner: after moving circles, sees nothing', InfluenceReports::view($rid, $p) === null);
$ridY = (int) $db->query("SELECT id FROM influence_reports WHERE member_id = $y")->fetchColumn();
ck('setup: the fourth member moves to Pat\'s new circle', !empty(Circles::staffMove($y, $c2, 'Moved for the test', 'test')['ok']));
// Review finding 2: a report not yet final follows the member; the old Lead loses it.
ck('move: the old Lead loses a report still open', InfluenceReports::view($ridY, $L) === null
    && !InfluenceReports::saveLead($L, $ridY, ['assessment' => 'Written after the member moved away.'])['ok'] && !InfluenceReports::send($L, $ridY)['ok']);
ck('move: the new Lead takes it over, back to draft, with no Lead part', ($vy = InfluenceReports::view($ridY, $L2)) !== null && $vy['role'] === 'lead'
    && $vy['status'] === 'draft' && $vy['assessment'] === '' && $vy['recommendation'] === '' && (int) InfluenceReports::get($ridY)['circle_id'] === $c2);
ck('move: the member still sees their own part', (InfluenceReports::view($ridY, $y)['role'] ?? '') === 'member');
ck('move: the old Lead keeps a final report for the record', (InfluenceReports::view($rid, $L)['role'] ?? '') === 'lead');
ck('partner: the new partner in the new circle may add a note', (InfluenceReports::view($ridY, $p)['role'] ?? '') === 'partner');

/* ── the cron ───────────────────────────────────────────────────────────── */
$rid2 = (int) $db->query("SELECT id FROM influence_reports WHERE member_id = $x")->fetchColumn();
InfluenceReports::saveLead($L, $rid2, ['assessment' => 'Steady and present throughout the session.', 'recommendation' => 'ready']);
InfluenceReports::send($L, $rid2, $t0);
ck('sweep: not before 14 days', InfluenceReports::sweep($t0 + 13 * 86400)['finalised'] === 0);
ck('sweep: final after 14 days with no correction', InfluenceReports::sweep($t0 + 15 * 86400)['finalised'] === 1 && InfluenceReports::get($rid2)['finalised_how'] === 'expired');
$db->exec('DELETE FROM influence_reports'); $db->exec('DELETE FROM influence_report_thread'); $db->exec('DELETE FROM influence_report_witness');
ck('sweep: opens drafts after a session ends', InfluenceReports::sweep()['opened'] === 4);
ck('sweep: and not again', InfluenceReports::sweep()['opened'] === 0);
ck('list: the Lead sees all three, the member their own', count(InfluenceReports::forUser($L)) === 2 && count(InfluenceReports::forUser($L2)) === 2 && count(array_filter(InfluenceReports::forUser($m), fn ($q) => $q['role'] === 'member')) === 1);
ck('list: a partner sees the report to add a note to', in_array('Ngozi Member', array_map(fn ($q) => $q['member'], array_filter(InfluenceReports::forUser($x), fn ($q) => $q['role'] === 'partner')), true));
// Finding 2: a member who leaves takes their open report out of the old Lead's hands.
$ridX = (int) $db->query("SELECT id FROM influence_reports WHERE member_id = $x AND status = 'draft'")->fetchColumn();
ck('leave: the Lead reads the open report while the member is in the circle', $ridX > 0 && (InfluenceReports::view($ridX, $L)['role'] ?? '') === 'lead');
Circles::leave($x, 'Moving away');
ck('leave: once the member has left, the old Lead cannot read or write it', InfluenceReports::view($ridX, $L) === null
    && !InfluenceReports::saveLead($L, $ridX, ['assessment' => 'Written after the member left the circle.'])['ok']);
ProgrammeSessions::useSource(null);
Database::metaSet('programme_sessions_cache', '');
