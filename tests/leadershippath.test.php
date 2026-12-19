<?php
/**
 * tests/leadershippath.test.php — the Circle of Influence promotion path
 * (lib/LeadershipPath.php, COI Phase 7, ADR 0019).
 *
 * ── WHAT IS WORTH PINNING HERE ──────────────────────────────────────────────
 *   • Only the member's own Lead nominates, and only on a final report that says "ready".
 *   • The reviewer is outside the member's circle chain and already holds the level.
 *   • Only a supported nomination reaches the committee, as a QuestDesk recommendation,
 *     and nobody who took part in it puts it there.
 *   • The level does not change until the required courses are finished.
 *   • A promoted Lead is deployed to a circle filled from members waiting for one.
 *   • The journey is read from records; nothing in it can be typed in.
 *
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

reset_users();
$db = Database::pdo();
LeadershipPath::ensure(); QuestDesk::ensurePromotions(); Conduct::ensure();
foreach (['circles', 'circle_members', 'circle_sessions', 'circle_checkins', 'circle_move_requests', 'mentorships', 'mentor_sessions', 'mentor_profiles',
          'influence_reports', 'circle_nominations', 'quest_promotion_recs', 'compliance_members', 'commitments'] as $t) {
    try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
}
$db->exec("DELETE FROM certificates WHERE user_id BETWEEN 950 AND 999");
$db->exec("DELETE FROM courses WHERE id IN (951, 952)");
Database::metaSet('leadership_training', '');
MemberVerification::state(1);
$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$user = function (int $id, string $name, string $level, string $role = 'member') use ($db, $dom): int {
    $db->prepare("INSERT INTO lms_users (id,name,email,password_hash,role,status,created_at) VALUES (?,?,?,?,?,'active',?)")
       ->execute([$id, $name, 'lp' . $id . '@' . $dom, 'x', $role, gmdate('Y-m-d H:i:s', time() - 86400 * (200 - ($id % 50)))]);
    Levels::set($id, $level, 'test');
    return $id;
};
$approve = function (int $uid) use ($db): void {
    Mentorship::becomeMentor($uid, ['headline' => 'Lead', 'focus' => '', 'bio' => '', 'capacity' => 10, 'accepting' => true]);
    $db->prepare("UPDATE mentor_profiles SET approval = 'approved' WHERE user_id = ?")->execute([$uid]);
};
$member = fn (int $id) => ['id' => $id, 'email' => 'lp' . $id . '@' . $dom, 'role' => 'member'];
$committee = function (int $id) use ($db): void {
    $db->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$id, 'test', gmdate('Y-m-d H:i:s')]);
};

/* The chain: Upper Lead (C) leads a circle at B with the Lead in it; the Lead (B) leads members at A. */
$UL = $user(950, 'Upper Lead', 'C', 'mentor'); $approve($UL);
$L = $user(951, 'Path Lead', 'B', 'mentor'); $approve($L);
$upper = (int) Circles::open($UL, ['name' => 'Upper Circle', 'level' => 'B'])['id'];
Circles::staffPlace($L, $upper, 'test');
$c = (int) Circles::open($L, ['name' => 'Path Circle', 'level' => 'A'])['id'];
$m1 = $user(961, 'Ada Rising', 'A'); $m2 = $user(962, 'Bola Peer', 'A'); $m3 = $user(963, 'Chi Third', 'A');
foreach ([$m1, $m2, $m3] as $who) Circles::staffPlace($who, $c, 'test');
$R = $user(970, 'Fair Reviewer', 'B'); $low = $user(971, 'Too Junior', 'A');
$C1 = $user(980, 'Committee One', 'C'); $C2 = $user(981, 'Committee Two', 'C');
$committee($C1); $committee($C2);
// Members waiting for a circle at A, for deployment.
$wB = $user(984, 'Waiting At B', 'B'); $w1 = $user(985, 'Waiting One', 'A'); $w2 = $user(986, 'Waiting Two', 'A');
foreach ([988, 989, 990, 991, 992] as $wx) $user($wx, 'Waiting ' . $wx, 'A');

$report = function (int $mid, string $rec, string $status = 'final') use ($db, $L, $c): void {
    $db->prepare("INSERT INTO influence_reports (member_id, lead_id, circle_id, session_id, session_label, period_from, period_to, status, recommendation, created_at, updated_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)")->execute([$mid, $L, $c, 'T' . $mid . $rec, 'Test session', '2026-01-01', '2026-03-31', $status, $rec, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
};
$stmt = 'Ada leads the weekly check-ins, kept every commitment and mentors two younger members in her street.';

/* ── nomination ─────────────────────────────────────────────────────────── */
ck('nominate: refused with no final report', !LeadershipPath::nominate($L, $m1, $stmt)['ok']);
$report($m1, 'grow');
ck('nominate: refused when the latest report says keep growing', !LeadershipPath::nominate($L, $m1, $stmt)['ok']);
$report($m1, 'ready', 'review');
ck('nominate: a report still in review does not count', !LeadershipPath::nominate($L, $m1, $stmt)['ok']);
$db->exec("UPDATE influence_reports SET status = 'final', period_to = '2026-06-30' WHERE member_id = $m1 AND recommendation = 'ready'");
ck('nominate: only the member\'s own Lead', !LeadershipPath::nominate($UL, $m1, $stmt)['ok'] && !LeadershipPath::nominate($m2, $m1, $stmt)['ok']);
ck('nominate: the Lead cannot nominate themselves', !LeadershipPath::nominate($L, $L, $stmt)['ok']);
ck('nominate: a statement is required', !LeadershipPath::nominate($L, $m1, 'Good.')['ok']);
$n = LeadershipPath::nominate($L, $m1, $stmt);
ck('nominate: the Lead nominates', !empty($n['ok']));
$nid = (int) $n['id'];
ck('nominate: for the next level only', $db->query("SELECT to_level FROM circle_nominations WHERE id = $nid")->fetchColumn() === 'B');
ck('nominate: never two at once', !LeadershipPath::nominate($L, $m1, $stmt)['ok']);
ck('byLead: the Lead sees it, without the reviewer', isset(LeadershipPath::byLead($L)[$m1]) && !isset(LeadershipPath::byLead($L)[$m1]['reviewer']));

$j = LeadershipPath::journey($m1);
$st = array_column($j['stages'], 'state', 'key');
ck('journey: eight stages', count($j['stages']) === 8);
ck('journey: formation, evaluation and nomination done; assessment current', $st['formation'] === 'done' && $st['assessment'] === 'current' && $st['evaluation'] === 'done' && $st['nomination'] === 'done');
ck('journey: no stage after the current one is marked done', (function () use ($j) { $cur = false; foreach ($j['stages'] as $s) { if ($cur && $s['state'] === 'done') return false; if ($s['state'] === 'current') $cur = true; } return true; })());
ck('journey: the member never sees the reviewer', !isset($j['nomination']['reviewer']) && !isset($j['nomination']['reviewer_id']));

/* ── the independent reviewer ───────────────────────────────────────────── */
ck('reviewer: only the committee names one', !LeadershipPath::assignReviewer($member($L), $nid, $R)['ok']);
foreach (['the member' => $m1, 'a circle peer' => $m2, 'the Lead' => $L, 'the Lead\'s Lead' => $UL] as $who => $id) {
    ck('reviewer: not ' . $who, !LeadershipPath::assignReviewer($member($C1), $nid, $id)['ok']);
}
ck('reviewer: must hold the level already', !LeadershipPath::assignReviewer($member($C1), $nid, $low)['ok']);
$cands = array_column(LeadershipPath::reviewerCandidates($nid), 'id');
ck('reviewer: candidates leave out the chain and juniors', in_array($R, $cands, true) && !array_intersect([$m1, $m2, $L, $UL, $low], $cands));
ck('reviewer: the committee names one', !empty(LeadershipPath::assignReviewer($member($C1), $nid, $R)['ok']));
ck('review: only the named reviewer, not another eligible person', !LeadershipPath::review($C2, $nid, 'support', str_repeat('Seen her lead. ', 4))['ok']);
ck('review: a written finding is required', !LeadershipPath::review($R, $nid, 'support', 'Fine.')['ok']);
ck('review: a verdict is required', !LeadershipPath::review($R, $nid, 'maybe', str_repeat('Seen her lead. ', 4))['ok']);
ck('forward: not before the review', !LeadershipPath::forward($member($C1), $nid)['ok']);
ck('review: the reviewer supports', (LeadershipPath::review($R, $nid, 'support', 'I watched her run a session on her own and settle a dispute between two members fairly.')['status'] ?? '') === 'reviewed');
ck('review: once only', !LeadershipPath::review($R, $nid, 'not_yet', str_repeat('Changed my mind. ', 4))['ok']);
ck('forYou: nothing left to review', LeadershipPath::forReviewer($R) === []);

/* ── to the committee ───────────────────────────────────────────────────── */
$committee($R);
ck('forward: not by the reviewer, even on the committee', !LeadershipPath::forward($member($R), $nid)['ok']);
$fw = LeadershipPath::forward($member($C1), $nid);
ck('forward: a committee member puts it to the committee', !empty($fw['ok']));
$rec = QuestDesk::pendingPromotion($m1);
ck('forward: it becomes a QuestDesk recommendation with the evidence', $rec && (int) $rec['id'] === (int) $fw['rec_id'] && str_contains((string) $rec['evidence'], 'nomination #' . $nid) && str_contains((string) $rec['evidence'], 'settle a dispute'));
ck('forward: once only', !LeadershipPath::forward($member($C2), $nid)['ok']);
ck('withdraw: not once it is with the committee', !LeadershipPath::withdraw($L, $nid)['ok']);

/* ── training before the level changes ──────────────────────────────────── */
$db->exec("INSERT INTO courses (id,slug,title,access_type,status) VALUES (951,'lp-ethics','Ethics and Anti-Corruption','open','published')");
$db->exec("INSERT INTO courses (id,slug,title,access_type,status) VALUES (952,'lp-leading','Leadership and Mentorship','open','published')");
ck('training: only the committee sets it', !LeadershipPath::setTraining($member($L), 'B', [951])['ok']);
ck('training: an unknown course is refused', !LeadershipPath::setTraining($member($C1), 'B', [951, 99999])['ok']);
ck('training: the committee names courses for a level', !empty(LeadershipPath::setTraining($member($C1), 'B', [951, 952])['ok']));
ck('training: the gap names what is missing', LeadershipPath::trainingGap($m1, 'B') === ['Ethics and Anti-Corruption', 'Leadership and Mentorship']);
$assess = 'Read the Lead, the reviewer and the records; all consistent.';
ck('promote: the recommender cannot assess', (QuestDesk::promote($m1, 'B', $member($C1), $assess)['code'] ?? '') === 'same_person');
$p = QuestDesk::promote($m1, 'B', $member($C2), $assess);
ck('promote: refused until the training is finished', ($p['code'] ?? '') === 'training' && Levels::of($m1) === 'A');
$db->exec("INSERT INTO certificates (user_id, course_id, serial) VALUES ($m1, 951, 'LP-951-$m1')");
ck('promote: still refused with one course left', (QuestDesk::promote($m1, 'B', $member($C2), $assess)['code'] ?? '') === 'training');
$db->exec("INSERT INTO certificates (user_id, course_id, serial) VALUES ($m1, 952, 'LP-952-$m1')");
ck('promote: a different committee member promotes once trained', !empty(QuestDesk::promote($m1, 'B', $member($C2), $assess)['ok']) && Levels::of($m1) === 'B');
ck('promote: the nomination is marked promoted', $db->query("SELECT status FROM circle_nominations WHERE id = $nid")->fetchColumn() === 'promoted');
$st = array_column(LeadershipPath::journey($m1)['stages'], 'state', 'key');
ck('journey: certification done, deployment current', $st['certification'] === 'done' && $st['deployment'] === 'current');

/* ── deployment ─────────────────────────────────────────────────────────── */
ck('deploy: only the committee', !LeadershipPath::deploy($member($L), $nid, 'Ada\'s Circle')['ok']);
ck('deploy: an unapproved mentor cannot lead yet', !LeadershipPath::deploy($member($C1), $nid, 'Ada\'s Circle')['ok']);
$approve($m1);
$d = LeadershipPath::deploy($member($C1), $nid, 'Ada\'s Circle');
ck('deploy: a circle opens at the level below the new Lead', !empty($d['ok']) && (Circles::get((int) $d['circle_id'])['level'] ?? '') === 'A' && (int) Circles::get((int) $d['circle_id'])['lead_id'] === $m1);
ck('deploy: filled from members waiting at that level, nobody else', in_array($w1, $d['placed'], true) && in_array($w2, $d['placed'], true) && !in_array($wB, $d['placed'], true)
    && !array_intersect([$m2, $m3, $R, $L, $UL], $d['placed']));
ck('deploy: everyone placed is at the circle\'s level', $d['placed'] !== [] && array_unique(array_map([Levels::class, 'of'], $d['placed'])) === ['A']);
ck('deploy: never more than a circle holds', count($d['placed']) === Circles::size());
// Review finding 6: the place in a circle for the level they left ends.
ck('deploy: the nominee leaves the circle for the level below', Circles::placeOf($m1) === null
    && (string) $db->query("SELECT status FROM circle_members WHERE user_id = $m1 AND circle_id = $c ORDER BY id DESC LIMIT 1")->fetchColumn() === 'left');
ck('deploy: the board flags the new Lead until staff give them a circle from above',
    in_array('lead_unheld', array_column(array_values(array_filter(Circles::board('org'), static fn($r) => $r['id'] === (int) $d['circle_id']))[0]['flags'] ?? [], 'key'), true));
ck('deploy: once only', !LeadershipPath::deploy($member($C1), $nid, 'Again')['ok']);
$st = array_column(LeadershipPath::journey($m1)['stages'], 'state', 'key');
ck('journey: deployment done', $st['deployment'] === 'done');
ck('journey: development waits for a circle led from above', $st['development'] === 'current');

/* ── the other ways it ends ─────────────────────────────────────────────── */
$report($m2, 'ready');
$n2 = (int) LeadershipPath::nominate($L, $m2, $stmt)['id'];
LeadershipPath::assignReviewer($member($C1), $n2, $user(972, 'Second Reviewer', 'C'));
ck('review: "not yet" ends the nomination', (LeadershipPath::review(972, $n2, 'not_yet', 'Not yet steady when leading alone; ask again after the next session.')['status'] ?? '') === 'declined');
ck('review: a "not yet" never reaches the committee', !LeadershipPath::forward($member($C1), $n2)['ok'] && QuestDesk::pendingPromotion($m2) === null);
ck('nominate: may nominate again once it has ended', !empty(LeadershipPath::nominate($L, $m2, $stmt)['ok']));
$n3 = (int) $db->query("SELECT id FROM circle_nominations WHERE member_id = $m2 AND status = 'open'")->fetchColumn();
ck('withdraw: only the nominating Lead', !LeadershipPath::withdraw($UL, $n3)['ok'] && !empty(LeadershipPath::withdraw($L, $n3)['ok']));

$report($m3, 'ready');
$n4 = (int) LeadershipPath::nominate($L, $m3, $stmt)['id'];
LeadershipPath::assignReviewer($member($C1), $n4, $R);
LeadershipPath::review($R, $n4, 'support', 'Leads the clean-up team well and keeps careful records of every session.');
LeadershipPath::forward($member($C1), $n4);
ck('decline: the committee declines, the nomination ends',
    !empty(QuestDesk::declinePromotion($m3, $member($C2), 'Needs one more session leading on their own.')['ok'])
    && $db->query("SELECT status FROM circle_nominations WHERE id = $n4")->fetchColumn() === 'declined');
ck('board: only nominations still moving or waiting to deploy', array_column(LeadershipPath::board(), 'id') === []);

Database::metaSet('leadership_training', '');
