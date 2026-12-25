<?php
/**
 * tests/impact.test.php — the member's impact, confirmed by someone near them, lives impacted,
 * value badges from mentors' observations, the year report, and the new reminders
 * (lib/MemberImpact.php, lib/Nudges.php, ADR 0128).
 *
 * Proven: every refusal on recording (signed out, lengths, links, dates, nobody helped, names
 * and a number together, too many, one's own confirmer, someone not near, someone inactive,
 * the waiting limit); only the person asked confirms, never the member, a decline needs a
 * reason, an entry is decided once, each decision is audited and the member is told; only
 * confirmed impact counts, each named person once across entries, plus group numbers, in the
 * lifetime and the last twelve months; names are kept only as fingerprints; withdrawing is
 * the member's, while it waits; the twelve steps' Legacy step reads it; a badge needs a
 * mentor's Demonstrated (2) or better, only for the mentee, and all seven give the
 * Seven-Star Distinction; the year report checks out at VerifyHub, is issued once, and is
 * replaced (the old code withdrawn) when the figures change; the next-step reminder skips
 * done steps; "we miss you" goes once, only after 30 days away.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$ip = Database::pdo();
MemberImpact::ensure(); MemberRoster::ensure(); MentorPortal::ensure(); VerifyHub::ensure(); MemberVisits::ensure();
$ib = 960000 + random_int(1, 9999) * 10;
[$M, $V, $X, $T, $Z, $O] = [$ib + 1, $ib + 2, $ib + 3, $ib + 4, $ib + 5, $ib + 6];   // member, verifier (same centre), far, mentor, inactive (same centre), other mentee
$iAll = [$M, $V, $X, $T, $Z, $O];
$iClean = static function () use ($ip, $iAll): void {
    $in = implode(',', $iAll);
    foreach (["DELETE FROM member_impact_people WHERE user_id IN ($in)", "DELETE FROM member_impact WHERE user_id IN ($in)",
              "DELETE FROM mentor_values WHERE mentorship_id IN (SELECT id FROM mentorships WHERE mentee_id IN ($in))",
              "DELETE FROM mentorships WHERE mentee_id IN ($in) OR mentor_id IN ($in)", "DELETE FROM member_profiles WHERE user_id IN ($in)",
              "DELETE FROM member_visits WHERE user_id IN ($in)", "DELETE FROM user_prefs WHERE user_id IN ($in)",
              "DELETE FROM verify_documents WHERE holder_email LIKE 'im%@example.test'",
              "DELETE FROM user_notifications WHERE user_id IN ($in)", "DELETE FROM lms_users WHERE id IN ($in)"] as $q) {
        try { $ip->exec($q); } catch (Throwable $e) {}
    }
};
$iClean();
foreach ([$M => ['Mariam Member', 'active'], $V => ['Victor Verifier', 'active'], $X => ['Xavier Far', 'active'], $T => ['Tunde Mentor', 'active'],
          $Z => ['Zainab Gone', 'suspended'], $O => ['Olu Other', 'active']] as $id => [$nm, $st]) {
    $ip->prepare('INSERT INTO lms_users (id, name, email, password_hash, role, status) VALUES (?,?,?,?,?,?)')->execute([$id, $nm, 'im' . $id . '@example.test', 'x', 'member', $st]);
}
foreach ([$M => 'Imcentre' . $ib, $V => 'Imcentre' . $ib, $X => 'Far' . $ib, $Z => 'Imcentre' . $ib, $O => 'Other' . $ib] as $id => $c) {
    $ip->prepare('INSERT INTO member_profiles (user_id, centre) VALUES (?, ?)')->execute([$id, $c]);
}
$today = Engage::hqToday();
$ago = static fn(int $days): string => date('Y-m-d', strtotime($today . ' -' . $days . ' days'));
$audit = static function (string $action, int $uid) use ($ip): int {
    $st = $ip->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?'); $st->execute([$action, 'member:' . $uid]); return (int) $st->fetchColumn();
};
$bells = static function (int $uid, string $like) use ($ip): int {
    $st = $ip->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?'); $st->execute([$uid, $like]); return (int) $st->fetchColumn();
};

/* ── Recording ───────────────────────────────────────────────────────── */
$e1 = ['title' => 'Taught neighbours to open bank accounts', 'what' => 'Two evenings at the centre.', 'happened_on' => $ago(10), 'names' => "Ada Obi\nada  obi,\nBola Ade", 'verifier' => $V];
ck('record: signed out is refused', !MemberImpact::record(0, $e1)['ok']);
ck('record: a short title is refused', !MemberImpact::record($M, ['title' => 'Help'] + $e1)['ok']);
ck('record: a long title is refused', !MemberImpact::record($M, ['title' => str_repeat('a', MemberImpact::TITLE[1] + 1)] + $e1)['ok']);
ck('record: long details are refused', !MemberImpact::record($M, ['what' => str_repeat('a', MemberImpact::WHAT_MAX + 1)] + $e1)['ok']);
ck('record: a link is refused', !MemberImpact::record($M, ['what' => 'see www.x.com'] + $e1)['ok']);
ck('record: a phone number is refused', !MemberImpact::record($M, ['what' => 'call 08012345678'] + $e1)['ok']);
ck('record: an impossible date is refused', !MemberImpact::record($M, ['happened_on' => '2026-02-30'] + $e1)['ok']);
ck('record: a future date is refused', !MemberImpact::record($M, ['happened_on' => date('Y-m-d', strtotime($today . ' +2 days'))] + $e1)['ok']);
ck('record: more than five years ago is refused', !MemberImpact::record($M, ['happened_on' => $ago(6 * 366)] + $e1)['ok']);
ck('record: nobody helped is refused', !MemberImpact::record($M, ['names' => ' , '] + $e1)['ok']);
ck('record: names and a number together are refused', !MemberImpact::record($M, ['group_size' => 4] + $e1)['ok']);
ck('record: too many names are refused', !MemberImpact::record($M, ['names' => implode("\n", array_map(static fn($i) => 'Person ' . chr(65 + $i % 26) . chr(65 + intdiv($i, 26)), range(0, MemberImpact::NAMES_MAX)))] + $e1)['ok']);
ck('record: too big a group is refused', !MemberImpact::record($M, ['names' => '', 'group_size' => MemberImpact::GROUP_MAX + 1] + $e1)['ok']);
$own = MemberImpact::record($M, ['verifier' => $M] + $e1);
ck('record: naming oneself to confirm is refused', !$own['ok'] && $own['code'] === 'own');
ck('record: someone not near is refused', !MemberImpact::record($M, ['verifier' => $X] + $e1)['ok']);
ck('record: an inactive member is refused', !MemberImpact::record($M, ['verifier' => $Z] + $e1)['ok']);
$who = array_column(MemberImpact::verifiers($M), 'id');
ck('verifiers: someone near is offered; oneself, the far and the inactive are not', in_array($V, $who, true) && !in_array($M, $who, true) && !in_array($X, $who, true) && !in_array($Z, $who, true));
$r1 = MemberImpact::record($M, $e1);
ck('record: a good entry is saved', $r1['ok'] && $r1['id'] > 0);
$fps = $ip->query('SELECT fp FROM member_impact_people WHERE impact_id = ' . (int) $r1['id'])->fetchAll(PDO::FETCH_COLUMN);
ck('record: the same name written twice counts once', count($fps) === 2);
ck('record: names are kept only as fingerprints', count(array_filter($fps, static fn($f) => preg_match('/^[0-9a-f]{64}$/', (string) $f))) === 2);
ck('record: the person asked gets a bell', $bells($V, '%asks you to confirm%') === 1);
ck('waiting: impact not yet confirmed does not count', MemberImpact::verifiedCount($M) === 0 && MemberImpact::totals($M)['lifetime']['lives'] === 0);
ck('waiting: the Legacy step is not done', empty(MemberJourney::done($M)['legacy']));
ck('to confirm: the person asked sees it', in_array($r1['id'], array_column(MemberImpact::toConfirm($V), 'id'), true));
ck('to confirm: nobody else sees it', !in_array($r1['id'], array_column(MemberImpact::toConfirm($X), 'id'), true));

/* ── Confirming ──────────────────────────────────────────────────────── */
$self = MemberImpact::decide($M, $r1['id'], true);
ck('decide: the member cannot confirm their own', !$self['ok'] && $self['code'] === 'own');
$other = MemberImpact::decide($X, $r1['id'], true);
ck('decide: someone not asked cannot', !$other['ok'] && $other['code'] === 'not_yours');
ck('decide: a decline needs a reason', !MemberImpact::decide($V, $r1['id'], false, 'no')['ok']);
ck('decide: the person asked confirms', MemberImpact::decide($V, $r1['id'], true)['ok']);
ck('decide: confirmed once only', !MemberImpact::decide($V, $r1['id'], false, 'Changed my mind')['ok']);
ck('decide: the confirmation is audited', $audit('impact_verified', $M) === 1);
ck('decide: the member is told', $bells($M, '%confirmed your impact%') === 1);
ck('confirmed: it counts', MemberImpact::verifiedCount($M) === 1);
ck('confirmed: two lives (Ada once, Bola)', MemberImpact::totals($M)['lifetime']['lives'] === 2);
ck('confirmed: the Legacy step is done', !empty(MemberJourney::done($M)['legacy']));

$r2 = MemberImpact::record($M, ['title' => 'Helped with school fees forms', 'names' => 'ADA OBI; Chidi Eze', 'group_size' => 0] + $e1);
MemberImpact::decide($V, $r2['id'], true);
ck('lives: a person helped again is counted once (Ada, Bola, Chidi)', MemberImpact::totals($M)['lifetime']['lives'] === 3);
$r3 = MemberImpact::record($M, ['title' => 'Ran a reading club for children', 'names' => '', 'group_size' => 10] + $e1);
MemberImpact::decide($V, $r3['id'], true);
ck('lives: a group adds its number', MemberImpact::totals($M)['lifetime']['lives'] === 13);
$r4 = MemberImpact::record($M, ['title' => 'Cleaned the market square', 'names' => '', 'group_size' => 5, 'happened_on' => $ago(500)] + $e1);
MemberImpact::decide($V, $r4['id'], true);
$tot = MemberImpact::totals($M);
ck('lives: older impact counts in the lifetime, not the last twelve months', $tot['lifetime']['lives'] === 18 && $tot['year']['lives'] === 13 && $tot['year']['entries'] === 3);
$r5 = MemberImpact::record($M, ['title' => 'Something that did not happen', 'names' => 'Dayo', 'group_size' => 0] + $e1);
$dec = MemberImpact::decide($V, $r5['id'], false, 'I was not there that day.');
ck('decline: saved with the reason', $dec['ok'] && $dec['status'] === 'declined');
ck('decline: audited', $audit('impact_declined', $M) === 1);
ck('decline: not counted', MemberImpact::totals($M)['lifetime']['lives'] === 18);
$mine = array_column(MemberImpact::forMember($M), null, 'id');
ck('decline: the member sees the reason', ($mine[$r5['id']]['reason'] ?? '') === 'I was not there that day.' && $mine[$r5['id']]['status'] === 'declined');

/* ── Withdrawing and the limit ───────────────────────────────────────── */
$w = MemberImpact::record($M, ['title' => 'Mentored a new volunteer'] + $e1);
ck('withdraw: someone else cannot', !MemberImpact::withdraw($V, $w['id'])['ok']);
ck('withdraw: a decided entry cannot be', !MemberImpact::withdraw($M, $r1['id'])['ok']);
ck('withdraw: the member withdraws one waiting', MemberImpact::withdraw($M, $w['id'])['ok'] && !isset(array_column(MemberImpact::forMember($M), null, 'id')[$w['id']]));
for ($i = 0; $i < MemberImpact::PENDING_MAX; $i++) MemberImpact::record($M, ['title' => 'Waiting entry number ' . $i] + $e1);
$lim = MemberImpact::record($M, ['title' => 'One entry too many'] + $e1);
ck('limit: no more than ' . MemberImpact::PENDING_MAX . ' waiting', !$lim['ok'] && $lim['code'] === 'limit');

/* ── Value badges ────────────────────────────────────────────────────── */
$ip->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status, message, created_at, updated_at) VALUES (?,?,'active','',?,?)")->execute([$T, $M, $today, $today]);
$pair = (int) $ip->lastInsertId();
$ip->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status, message, created_at, updated_at) VALUES (?,?,'active','',?,?)")->execute([$T, $O, $today, $today]);
$pairO = (int) $ip->lastInsertId();
$val = static function (int $pair, string $k, int $lv, string $at) use ($ip): void {
    $ip->prepare('INSERT INTO mentor_values (mentorship_id, value_key, level, evidence, month_key, observed_at) VALUES (?,?,?,?,?,?)')->execute([$pair, $k, $lv, 'Did it.', substr($at, 0, 7), $at . ' 10:00:00']);
};
ck('badges: none before a mentor records any', MemberImpact::badges($M)['badges'] === []);
$val($pair, 'faith', 1, $today);
$val($pair, 'diligence', 2, $ago(40));
$val($pair, 'diligence', 3, $today);
$val($pairO, 'communal', 3, $today);
$b = MemberImpact::badges($M);
ck('badges: Demonstrated earns one, dated from the first time', array_column($b['badges'], 'badge') === ['Finisher'] && $b['badges'][0]['since'] === $ago(40));
ck('badges: below Demonstrated earns none', !in_array('Pioneer', array_column($b['badges'], 'badge'), true));
ck('badges: another mentee\'s values are not theirs', !in_array('Community Builder', array_column($b['badges'], 'badge'), true) && !$b['seven']);
foreach (array_keys(MentorPortal::VALUES) as $k) $val($pair, $k, 2, $today);
$b = MemberImpact::badges($M);
ck('badges: all seven give the Seven-Star Distinction', count($b['badges']) === 7 && $b['seven']);
ck('badges: every value has a badge', count(MemberImpact::BADGES) === count(MentorPortal::VALUES) && array_diff_key(MentorPortal::VALUES, MemberImpact::BADGES) === []);

/* ── The year report ─────────────────────────────────────────────────── */
$year = (int) substr($today, 0, 4);
ck('report: a year to come is refused', !MemberImpact::yearReport($M, $year + 1)['ok']);
ck('report: signed out is refused', !MemberImpact::yearReport(0, $year)['ok']);
$rep = MemberImpact::yearReport($M, $year);
ck('report: issued with a register code', $rep['ok'] && preg_match(VerifyHub::REGISTER_RE, $rep['serial']));
$chk = VerifyHub::check($rep['serial'], false);
ck('report: anyone can check it, and it states the figures', ($chk['status'] ?? '') === 'valid' && str_contains((string) json_encode($chk), 'lives impacted'));
ck('report: the figures come from the records', $rep['figures']['lives'] === MemberImpact::window($M, $year . '-01-01', $year . '-12-31')['lives'] && $rep['figures']['badges'] === 7);
ck('report: asking again gives the same code', MemberImpact::yearReport($M, $year)['serial'] === $rep['serial']);
$ip->exec("DELETE FROM member_impact WHERE user_id = $M AND status = 'pending'");
$r6 = MemberImpact::record($M, ['title' => 'Taught a coding class', 'names' => '', 'group_size' => 3, 'happened_on' => $today] + $e1);
MemberImpact::decide($V, $r6['id'], true);
$rep2 = MemberImpact::yearReport($M, $year);
ck('report: new figures give a new code', $rep2['ok'] && $rep2['serial'] !== $rep['serial']);
ck('report: the old code is withdrawn, not deleted', (VerifyHub::registered($rep['serial'])['status'] ?? '') === 'revoked');

/* ── Reminders ───────────────────────────────────────────────────────── */
$next = Nudges::journeyNext($X);
ck('next step: a member with nothing done is asked to turn the wallet on first', $next === 'wallet');
ck('next step: every reminder names a step of the twelve, or the business', array_diff(array_keys(Nudges::JOURNEY_NUDGES), array_merge(array_keys(MemberJourney::STEPS), ['business'])) === []);
ck('next step: no religious words', !preg_match('/\b(amen|pray|prayer|blessed|bless|god|lord)\b/i', (string) json_encode(Nudges::JOURNEY_NUDGES)));
ck('next step: legacy is not asked of a member whose impact is confirmed', Nudges::journeyNext($M) !== 'legacy');
Database::metaSet('nudge_journey_day', gmdate('Y-m-d', time() + 3600));
ck('next step: sent at most once a day', Nudges::journeySteps() === 0);
$ip->prepare('INSERT INTO member_visits (user_id, day, first_at, last_at, hits) VALUES (?,?,?,?,1)')->execute([$X, $ago(35), $ago(35), $ago(35)]);
$ip->prepare('INSERT INTO member_visits (user_id, day, first_at, last_at, hits) VALUES (?,?,?,?,1)')->execute([$V, $ago(10), $ago(10), $ago(10)]);
Nudges::awayMonth();
ck('away: a member gone 30 days hears from us', $bells($X, 'We have not seen you%') === 1);
ck('away: a member seen 10 days ago does not', $bells($V, 'We have not seen you%') === 0);
Nudges::awayMonth();
ck('away: once only', $bells($X, 'We have not seen you%') === 1);

$iClean();
