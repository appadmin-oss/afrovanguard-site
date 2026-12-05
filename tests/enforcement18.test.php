<?php
/**
 * tests/enforcement18.test.php — fairness audit, batch E: bugs in the fixes.
 *
 *   • A day was judged by the account's status today, not on that day: a
 *     member suspended next week escaped this week's absence, and one let
 *     back since was fined for days they were told to stay away.
 *   • Leaving a pause for anywhere (withdrawn, completed) was told as
 *     "your place is active again".
 *   • A promotion granted on review left a newer recommendation on the desk;
 *     a level change that failed still closed the review.
 *   • A guardian of a non-NGV member was promised a portal review that only
 *     NGV has.
 *   • The case link was replaced before the mail went: a failed send killed
 *     the link the member already held.
 *   • Saving the bracket a member is already in told them again.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e18 = Database::pdo();
Sanctions::ensure(); Conduct::ensure(); GateAttendance::ensure(); QuestMoney::ensure(); QuestDesk::ensurePromotions();
$e18User = static function (string $name, string $role = 'member') use ($e18): int {
    $e18->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p18.test', 'x', $role, 'active']);
    return (int) $e18->lastInsertId();
};
$e18Enrol = static function (int $id): void {
    NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")
        ->execute([$id, 'P' . $id, 'p' . $id . '@p18.test']);
};
$e18Told = static function (int $id, string $like) use ($e18): int {
    $st = $e18->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$id, $like]);
    return (int) $st->fetchColumn();
};
$cm = $e18User('Committee Eighteen');
$e18->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$cm, 'test', gmdate('Y-m-d H:i:s')]);
$by = ['id' => $cm, 'email' => 'c@p18.test'];

/* ── 1. A day is judged as it stood that day ─────────────────────────── */
AvRules::save(['gate.absent_fine' => '2000', 'gate.programme_days' => 'mon,tue,wed,thu,fri'], 'test');
$day = '2026-11-16';   // a Monday
$markDay = new ReflectionMethod('GateAttendance', 'markDay'); $markDay->setAccessible(true);
$absentFines = static function (int $id) use ($day): int {
    return count(array_filter(NgvLedger::charges($id), static fn($c) => (string) $c['kind'] === 'fine' && str_contains((string) ($c['period'] ?? ''), 'absent:' . $day)));
};
$suspCase = static function (int $m, string $created, array $set) use ($e18, $cm): void {
    $e18->prepare("INSERT INTO av_sanctions (kind, subject_id, proposed_by, evidence, status, created_at) VALUES ('account_suspension', ?, ?, 'Test case for batch E.', 'proposed', ?)")
        ->execute([$m, $cm, $created]);
    $id = (int) $e18->lastInsertId();
    foreach ($set as $k => $v) $e18->prepare("UPDATE av_sanctions SET $k = ? WHERE id = ?")->execute([$v, $id]);
};
GateAttendance::$todayForTests = '2026-11-30';

$later = $e18User('Later Barred Eighteen'); $e18Enrol($later);
$suspCase($later, '2026-11-20 09:00:00', ['status' => 'confirmed', 'decided_at' => '2026-11-25 09:00:00']);
$e18->prepare("UPDATE lms_users SET status = 'suspended' WHERE id = ?")->execute([$later]);
$back = $e18User('Let Back Eighteen'); $e18Enrol($back);
$suspCase($back, '2026-11-10 09:00:00', ['status' => 'confirmed', 'decided_at' => '2026-11-12 09:00:00', 'appeal_status' => 'overturned', 'heard_at' => '2026-11-26 09:00:00']);
$interim = $e18User('Interim Eighteen'); $e18Enrol($interim);
$suspCase($interim, '2026-11-13 09:00:00', ['interim' => 1]);
$merely = $e18User('Merely Raised Eighteen'); $e18Enrol($merely);
$suspCase($merely, '2026-11-13 09:00:00', []);
$over = $e18User('Overturned Earlier Eighteen'); $e18Enrol($over);
$suspCase($over, '2026-11-02 09:00:00', ['status' => 'confirmed', 'decided_at' => '2026-11-04 09:00:00', 'appeal_status' => 'overturned', 'heard_at' => '2026-11-10 09:00:00']);
$markDay->invoke(null, $day, [$later, $back, $interim, $merely, $over]);
ck('enforcement P18: suspended after the day, still answers for that day', $absentFines($later) === 1);
ck('enforcement P18: suspended on the day and let back since, not fined for it', $absentFines($back) === 0);
ck('enforcement P18: a suspension overturned before the day no longer covers it', $absentFines($over) === 1);
ck('enforcement P18: an interim suspension counts from when it was raised', $absentFines($interim) === 0);
ck('enforcement P18: a suspension only proposed is not one', $absentFines($merely) === 1);
GateAttendance::$todayForTests = null;

/* ── 2. Out of a pause, told where they went ─────────────────────────── */
$p = $e18User('Paused Eighteen');
NgvMember::ensureParticipant($p, ['name' => 'Paused Eighteen', 'email' => 'paused18@p18.test']);
NgvMember::setAdmin($p, ['status' => 'active']);
NgvMember::setAdmin($p, ['status' => 'paused']);
NgvMember::setAdmin($p, ['status' => 'withdrawn']);
ck('enforcement P18: paused then withdrawn is not told as "active again"', $e18Told($p, 'Your NextGen Vanguard place is active again%') === 0);
$p2 = $e18User('Paused Again Eighteen');
NgvMember::ensureParticipant($p2, ['name' => 'Paused Again Eighteen', 'email' => 'paused18b@p18.test']);
NgvMember::setAdmin($p2, ['status' => 'active']);
NgvMember::setAdmin($p2, ['status' => 'paused']);
NgvMember::setAdmin($p2, ['status' => 'active']);
ck('enforcement P18: …while paused then active still is', $e18Told($p2, 'Your NextGen Vanguard place is active again%') === 1);

/* ── 3. A promotion on review clears what it made spent ──────────────── */
$m = $e18User('Promoted Eighteen');
$rec1 = $e18User('Recommender Eighteen'); $ass = $e18User('Assessor Eighteen'); $judge = $e18User('Judge Eighteen');
$e18->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$judge, 'test', gmdate('Y-m-d H:i:s')]);
$from = Levels::of($m); $order = Levels::order(); $to = $order[array_search($from, $order, true) + 1];
$ins = $e18->prepare("INSERT INTO quest_promotion_recs (member_id, from_level, to_level, recommended_by, assessed_by, evidence, status, created_at, decided_at) VALUES (?,?,?,?,?,?,?,?,?)");
$ins->execute([$m, $from, $to, $rec1, $ass, 'Did the work for batch E.', 'declined', gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$old = (int) $e18->lastInsertId();
$e18->prepare("UPDATE quest_promotion_recs SET review_status = 'open', review_grounds = 'I met every requirement.', review_asked_at = ? WHERE id = ?")->execute([gmdate('Y-m-d H:i:s'), $old]);
$ins->execute([$m, $from, $to, $rec1, 0, 'Recommended again while the review waited.', 'pending', gmdate('Y-m-d H:i:s'), '']);
$newer = (int) $e18->lastInsertId();
$r = QuestDesk::hearPromotionReview($old, ['id' => $judge, 'email' => 'j@p18.test'], 'promoted', 'Checked the record: every requirement was met.');
$stOf = static fn(int $id): string => (string) $e18->query("SELECT status FROM quest_promotion_recs WHERE id = $id")->fetchColumn();
ck('enforcement P18: a review can promote', !empty($r['ok']) && Levels::of($m) === $to);
ck('enforcement P18: …and the newer recommendation is closed, not left asking again', $stOf($newer) === 'superseded');

/* ── 4. A guardian is told the route that exists ─────────────────────── */
$sent = [];
$cap = static function (array $mm) use (&$sent): bool { $sent[] = $mm; return true; };
$mailWas = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_DISABLED=0');
Mailer::fakeRoads(['smtp' => $cap, 'resend' => $cap, 'relay' => $cap, 'host' => $cap]);
$to = static function (string $addr) use (&$sent): array {
    return array_values(array_filter($sent, static fn($mm) => str_contains(strtolower(json_encode($mm['to'] ?? '')), strtolower($addr))));
};
$avm = $e18User('Not NGV Eighteen');   // an Afrovanguard member, not on NGV
SupportPerson::set($avm, 'Friend Eighteen', 'friend18@p18.test');
preg_match('/support-person\.php\?m=(\d+)&(?:amp;)?t=([a-f0-9]{40})/', stripslashes(json_encode($to('friend18@p18.test'), JSON_UNESCAPED_SLASHES)), $mm);
SupportPerson::confirm((int) ($mm[1] ?? 0), (string) ($mm[2] ?? ''));
$sent = [];
NgvFines::issue($avm, 'conduct', 1200, 'Late to the meeting', gmdate('Y-m-d'), false, $cm);
$copy = json_encode($to('friend18@p18.test'));
ck('enforcement P18: the support person of a non-NGV member is told of the fine', str_contains($copy, '1,200'));
ck('enforcement P18: …and sent to the office, not to a portal review that does not exist', str_contains($copy, 'tell the office') && !str_contains($copy, 'ask for a review'));

/* ── 5. A failed send does not kill the link already held ────────────── */
$sus = $e18User('Linked Eighteen');
$sent = [];
$c = Sanctions::propose('account_suspension', $sus, 'Struck a member at the gate, seen by two stewards.', $cm, ['interim' => 1]);
$e18->prepare("UPDATE lms_users SET status = 'suspended' WHERE id = ?")->execute([$sus]);
$held = Sanctions::caseLink((int) $c['id']);
parse_str((string) parse_url($held, PHP_URL_QUERY), $q);
$fail = static function (array $mm): bool { return false; };
Mailer::fakeRoads(['smtp' => $fail, 'resend' => $fail, 'relay' => $fail, 'host' => $fail]);
Sanctions::$nowForTests = time() + (Sanctions::noticeDays() + 1) * 86400;
$d = Sanctions::decide((int) $c['id'], ['id' => $judge, 'email' => 'j@p18.test'], 'confirm', 'Two stewards saw it; the member did not answer.');
ck('enforcement P18: the case is confirmed, so a fresh notice with a link is due', !empty($d['ok']));
ck('enforcement P18: a notice that fails to send leaves the earlier link working', Sanctions::byLink((int) $c['id'], (string) $q['t']) !== null);
Mailer::fakeRoads(['smtp' => $cap, 'resend' => $cap, 'relay' => $cap, 'host' => $cap]);
$sent = [];
Sanctions::withdraw((int) $c['id'], $cm, 'Withdrawn: test only.');
$c2 = Sanctions::propose('account_suspension', $sus, 'Struck a member again, seen by the gate steward.', $cm, ['interim' => 1]);
preg_match('/case\.php\?c=(\d+)&(?:amp;)?t=([a-f0-9]{40})/', stripslashes(json_encode($sent, JSON_UNESCAPED_SLASHES)), $lk);
ck('enforcement P18: a notice that does go carries a link that works', ($lk[1] ?? '') === (string) $c2['id'] && Sanctions::byLink((int) $c2['id'], (string) ($lk[2] ?? '')) !== null);
Sanctions::$nowForTests = null;

/* ── 6. The same bracket again changes nothing ───────────────────────── */
$b = QuestMoney::saveBracket(['label' => 'Mid Eighteen', 'min_income' => '100000', 'point_value' => '20', 'fine_pct' => '150'], $by);
$bm = $e18User('Bracketed Eighteen');
QuestMoney::setMemberBracket($bm, (int) $b['id'], $by);
$r6 = QuestMoney::setMemberBracket($bm, (int) $b['id'], $by);
ck('enforcement P18: saving the bracket they are in tells them nothing new', $e18Told($bm, 'Your Quest income bracket: Mid Eighteen%') === 1 && !empty($r6['unchanged']));

Mailer::fakeRoads(null);
putenv($mailWas === false ? 'AV_MAIL_DISABLED' : 'AV_MAIL_DISABLED=' . $mailWas);
