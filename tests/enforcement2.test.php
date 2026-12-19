<?php
/**
 * tests/enforcement2.test.php — docs/enforcement.md, phase 2: one case process.
 *
 * Every sanction outside a mentor's Conduct case is now a case in
 * lib/Sanctions.php: the member is told and can answer, somebody with no part
 * in it decides, nothing is confirmed before the notice runs, and there is one
 * appeal to somebody new. These are the ways that went wrong before:
 *   • One NGV admin withdrew a participant, or put them on probation, alone.
 *   • An account suspension had no notice, answer or appeal.
 *   • The committee member who accepted a demotion could be the one who
 *     approved the deduction behind it.
 *   • A gate fine was posted without a word to the member, and a desk fine
 *     only if a box was ticked; neither could be challenged.
 *   • One superadmin could switch notice and appeals off for everyone.
 *   • An undecided matter waited for ever.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e2 = Database::pdo();
Sanctions::ensure(); Conduct::ensure(); GateAttendance::ensure(); QuestRecord::ensure();
Sanctions::$nowForTests = null;
$e2->exec('DELETE FROM av_sanctions');
$e2->exec('DELETE FROM compliance_members');

$e2User = static function (string $name, string $role = 'member') use ($e2): int {
    $e2->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, strtolower(str_replace(' ', '.', $name)) . '.' . bin2hex(random_bytes(3)) . '@case.test', 'x', $role, 'active']);
    return (int) $e2->lastInsertId();
};
$e2Enrol = static function (int $id): void {
    NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")
        ->execute([$id, 'P' . $id, 'p' . $id . '@case.test']);
};
$e2Committee = static function (int $id) use ($e2): array {
    $e2->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$id, 'test', gmdate('Y-m-d H:i:s')]);
    return ['id' => $id, 'email' => 'c' . $id . '@case.test'];
};
$e2Status = static fn(int $id): string => (string) (NgvMember::participant($id)['status'] ?? '');
$e2Told = static function (int $id, string $like) use ($e2): bool {
    $st = $e2->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$id, $like]);
    return (int) $st->fetchColumn() > 0;
};
/* Past the notice: the member has not answered and their days have run. */
$e2Later = static function (int $days): void { Sanctions::$nowForTests = time() + $days * 86400; };
$e2Now = static function (): void { Sanctions::$nowForTests = null; };

$kid   = $e2User('Kemi Case');      $e2Enrol($kid);
$tobi  = $e2User('Tobi Case');      $e2Enrol($tobi);
$admin = $e2User('Admin Case', 'admin');
$c1    = $e2Committee($e2User('Committee One'));
$c2    = $e2Committee($e2User('Committee Two'));
$seen  = 'Did not attend any session for six weeks and did not answer three calls from the office.';

/* ── Floors: one person cannot switch notice or appeals off ───────────── */
$floor = AvRules::save(['quest.notice_days' => '0', 'quest.appeal_days' => '1'], 'test');
ck('enforcement P2: (the rules accept a 0-day notice and a 1-day appeal)', !empty($floor['ok']) && AvRules::int('quest.notice_days') === 0 && AvRules::int('quest.appeal_days') === 1);
ck('enforcement P2: notice is still at least a day when the rule says 0', Sanctions::noticeDays() === 1);
ck('enforcement P2: an appeal is still open at least a week when the rule says 1', Sanctions::appealDays() === 7);
AvRules::reset('quest.notice_days'); AvRules::reset('quest.appeal_days');

/* ── NGV withdrawal is proposed, told, and decided by somebody else ───── */
ck('enforcement P2: a withdrawal needs what was seen', !Sanctions::propose('withdrawal', $kid, 'no', $admin)['ok']);
ck('enforcement P2: nobody raises one about themselves', !Sanctions::propose('withdrawal', $kid, $seen, $kid)['ok']);
$w = Sanctions::propose('withdrawal', $kid, $seen, $admin, ['source' => 'ngv_withdraw:' . $kid]);
ck('enforcement P2: proposing a withdrawal changes nothing yet', $w['ok'] && $e2Status($kid) === 'active');
ck('enforcement P2: the participant is told the day it is raised', $e2Told($kid, 'Something has been raised about you%'));
ck('enforcement P2: the same withdrawal is not raised twice while open', !empty(Sanctions::propose('withdrawal', $kid, $seen, $admin, ['source' => 'ngv_withdraw:' . $kid])['already']));
ck('enforcement P2: staff off the committee cannot decide it', !Sanctions::decide($w['id'], ['id' => $admin, 'role' => 'admin'], 'confirm', '')['ok']);
ck('enforcement P2: the subject cannot decide it', !Sanctions::decide($w['id'], ['id' => $kid], 'confirm', '')['ok']);
$early = Sanctions::decide($w['id'], $c1, 'confirm', '');
ck('enforcement P2: nobody confirms before the notice runs or they answer', !$early['ok'] && ($early['code'] ?? '') === 'notice' && $e2Status($kid) === 'active');
ck('enforcement P2: the participant answers once, with their side', Sanctions::respond($kid, $w['id'], 'contested', 'I was in hospital; the office had my note.')['ok']
   && !Sanctions::respond($kid, $w['id'], 'accepted', '')['ok']);
ck('enforcement P2: somebody else cannot answer for them', !Sanctions::respond($tobi, $w['id'], 'accepted', '')['ok']);
$ok = Sanctions::decide($w['id'], $c1, 'confirm', 'The note was never received; six weeks is past the limit.');
ck('enforcement P2: the committee confirms it and only then are they withdrawn', $ok['ok'] && $e2Status($kid) === 'withdrawn');
ck('enforcement P2: a decided case is not decided twice', !Sanctions::decide($w['id'], $c2, 'reject', 'Second thoughts.')['ok']);
ck('enforcement P2: the member appeals once, on grounds', !Sanctions::appeal($kid, $w['id'], 'short')['ok']
   && Sanctions::appeal($kid, $w['id'], 'Here is the hospital letter, dated the first week I missed.')['ok']
   && !Sanctions::appeal($kid, $w['id'], 'And again, with more grounds than before.')['ok']);
ck('enforcement P2: while it is open the member is held as under appeal', Sanctions::hasOpenAppeal($kid) && Conduct::hasOpenAppeal($kid));
ck('enforcement P2: whoever decided it does not hear the appeal', !Sanctions::hear($w['id'], $c1, 'overturned', 'Letter accepted.')['ok']);
ck('enforcement P2: a withdrawal cannot be "reduced"', !Sanctions::hear($w['id'], $c2, 'reduced', 'Halfway.', 1)['ok']);
ck('enforcement P2: somebody new overturns it and they are active again', Sanctions::hear($w['id'], $c2, 'overturned', 'The letter is genuine.')['ok']
   && $e2Status($kid) === 'active' && !Sanctions::hasOpenAppeal($kid));

/* ── A rejection needs a reason, and the member reads it ─────────────── */
/* (probationFor: the by-name record. Level O is on probation by the rules anyway.) */
$p = Sanctions::propose('probation', $tobi, $seen, $admin, ['payload' => ['until' => gmdate('Y-m-d', time() + 30 * 86400)]]);
ck('enforcement P2: rejecting needs a reason', !Sanctions::decide($p['id'], $c1, 'reject', '')['ok']);
ck('enforcement P2: rejected with a reason, nothing happens to them', Sanctions::decide($p['id'], $c1, 'reject', 'Not enough on record.')['ok']
   && GateAttendance::probationFor($tobi) === null && $e2Told($tobi, 'Not confirmed:%'));
/* Probation confirmed after the notice runs, though the member never answered. */
$p2 = Sanctions::propose('probation', $tobi, $seen . ' Again.', $admin, ['payload' => ['until' => gmdate('Y-m-d', time() + 30 * 86400)]]);
$e2Later(Sanctions::noticeDays() + 1);
ck('enforcement P2: once the notice has run, an unanswered case can be confirmed', Sanctions::decide($p2['id'], $c2, 'confirm', 'Confirmed.')['ok'] && GateAttendance::probationFor($tobi) !== null);
$e2Now();
GateAttendance::liftProbation($tobi, $c1['id']);

/* ── Nothing waits for ever ───────────────────────────────────────────── */
$sa = $e2User('Super Case', 'superadmin');
$idle = Sanctions::propose('probation', $kid, $seen, $admin, ['payload' => ['until' => '']]);
$e2Later(Sanctions::noticeDays() + Sanctions::DECIDE_DAYS - 1);
ck('enforcement P2: a case is not escalated before its window', Sanctions::sweep()['escalated'] === 0);
$e2Later(Sanctions::noticeDays() + Sanctions::DECIDE_DAYS + 1);
$sw = Sanctions::sweep();
ck('enforcement P2: an undecided case goes to the superadmins', $sw['escalated'] === 1 && $e2Told($sa, 'Undecided for%'));
ck('enforcement P2: …once', Sanctions::sweep()['escalated'] === 0);
$e2Now();
Sanctions::withdraw($idle['id'], $admin, 'Raised in error.');

/* ── Account suspension: in force now, decided afterwards ─────────────── */
$r = MemberRoster::update($tobi, ['status' => 'suspended', 'reason' => 'Shared their sign-in with someone outside the programme.'], 'admin@case.test', ['studio_role' => 'admin', 'self_id' => $admin]);
$susp = Sanctions::bySource('account:' . $tobi . ':' . gmdate('YmdHis'));
$susp = $susp ?: (Sanctions::forMember($tobi)[0] ?? null);
ck('enforcement P2: a suspension at the member desk bites at once', $r['ok'] && (string) $e2->query('SELECT status FROM lms_users WHERE id = ' . $tobi)->fetchColumn() === 'suspended');
ck('enforcement P2: …and opens a case the member is told about', $susp && $susp['kind'] === 'account_suspension' && (int) $susp['interim'] === 1
   && $e2Told($tobi, 'Something has been raised about you%'));
ck('enforcement P2: the admin who suspended them cannot decide it', !Sanctions::decide((int) $susp['id'], ['id' => $admin, 'role' => 'superadmin'], 'reject', 'Never mind.')['ok']);
ck('enforcement P2: rejected, the account is active again', Sanctions::decide((int) $susp['id'], $c1, 'reject', 'They had permission; it was a family laptop.')['ok']
   && (string) $e2->query('SELECT status FROM lms_users WHERE id = ' . $tobi)->fetchColumn() === 'active');
$gone = $e2User('Departed Staff');
$before = count(Sanctions::forMember($gone));
MemberRoster::update($gone, ['status' => 'suspended'], 'Google Workspace sync', ['not_a_sanction' => true]);
ck('enforcement P2: a directory sync closing an account is not a sanction', count(Sanctions::forMember($gone)) === $before
   && (string) $e2->query('SELECT status FROM lms_users WHERE id = ' . $gone)->fetchColumn() === 'suspended');

/* ── Integrity findings: interim, and dismissed if not confirmed ───────── */
$f = QuestRecord::raiseFinding($kid, 'dishonesty', 'Signed the attendance sheet for a friend on 3 November; two staff saw it.', $c1);
ck('enforcement P2: a finding opens a case the member can answer', $f['ok'] && $f['case'] > 0 && Sanctions::get($f['case'])['kind'] === 'finding');
ck('enforcement P2: whoever raised the finding cannot decide it', !Sanctions::decide($f['case'], $c1, 'reject', 'Changed my mind.')['ok']);
ck('enforcement P2: not confirmed, the finding is dismissed', Sanctions::decide($f['case'], $c2, 'reject', 'The two accounts disagree.')['ok']
   && (string) (QuestRecord::findings($kid)[0]['status'] ?? '') === 'dismissed');

/* ── A Quest demotion: whoever approved the deduction behind it is out ── */
Levels::set($tobi, 'A', 'test');
$dem = Sanctions::propose('demotion', $tobi, $seen, $c1['id'], ['payload' => ['from' => 'A', 'to' => 'O'], 'excluded' => [$c2['id']]]);
Sanctions::respond($tobi, $dem['id'], 'accepted', '');
$c3 = $e2Committee($e2User('Committee Three'));
ck('enforcement P2: a committee member who had a part in the deduction cannot decide the demotion', !Sanctions::decide($dem['id'], $c2, 'confirm', '')['ok'] && Levels::of($tobi) === 'A');
ck('enforcement P2: somebody with no part confirms it and the level moves', Sanctions::decide($dem['id'], $c3, 'confirm', 'Agreed.')['ok'] && Levels::of($tobi) === 'O');
ck('enforcement P2: a level changed since it was raised is not applied over the top', (function () use ($tobi, $c1, $c3, $seen): bool {
    $d = Sanctions::propose('demotion', $tobi, $seen, $c1['id'], ['payload' => ['from' => 'B', 'to' => 'A']]);
    Sanctions::respond($tobi, $d['id'], 'accepted', '');
    $r = Sanctions::decide($d['id'], $c3, 'confirm', '');
    return !$r['ok'] && Sanctions::get($d['id'])['status'] === 'proposed' && Levels::of($tobi) === 'O';
})());

/* ── Gate and desk fines: always told, and reviewable ─────────────────── */
$e2->exec('DELETE FROM user_notifications WHERE user_id = ' . $kid);
$fine = NgvFines::issue($kid, 'conduct', 2000, 'Left the hall during the briefing', gmdate('Y-m-d'), false, $admin);
$chargeId = (int) ($fine['entryId'] ?? 0);
ck('enforcement P2: a desk fine is told to the member even with the email box unticked', $chargeId > 0 && $e2Told($kid, 'A fine on your%'));
ck('enforcement P2: nobody else asks for a review of their fine', !Sanctions::review($tobi, $chargeId, 'It was not me, I was at the front desk.')['ok']);
ck('enforcement P2: a review needs grounds', !Sanctions::review($kid, $chargeId, 'no')['ok']);
$rv = Sanctions::review($kid, $chargeId, 'I left because I was called to the office; the coordinator sent for me.');
ck('enforcement P2: the member asks for a review, once', $rv['ok'] && !Sanctions::review($kid, $chargeId, 'Asking a second time for the same fine.')['ok']);
ck('enforcement P2: while it is reviewed that fine is held, and only that fine', Sanctions::underReview($kid) === 2000 && !Conduct::hasOpenAppeal($kid));
ck('enforcement P2: whoever issued the fine does not review it', !Sanctions::hear($rv['id'], ['id' => $admin, 'role' => 'superadmin'], 'upheld', 'It stands.')['ok']);
ck('enforcement P2: a fine can be reduced on review, but only to less', !Sanctions::hear($rv['id'], $c1, 'reduced', 'Halved.', 3000)['ok']);
$red = Sanctions::hear($rv['id'], $c1, 'reduced', 'They were sent for, but did not say so.', 500);
$live = array_values(array_filter(NgvLedger::charges($kid), static fn($c) => $c['kind'] === 'fine'));
ck('enforcement P2: reduced, the old fine is voided and the smaller one stands', $red['ok'] && count($live) === 1 && (int) $live[0]['amount'] === 500
   && !Sanctions::hasOpenAppeal($kid) && $e2Told($kid, 'Your appeal reduced it%'));

/* ── Raised through a Quest suggestion: the accepter is not the decider ── */
$sid = QuestLadder::suggest($tobi, 'suspension', 'Overdue balance from the last week.', 'test:e2sus');
$acc = QuestLadder::accept($sid, $c1, '');
ck('enforcement P2: accepting a suggestion raises a case and suspends nobody yet', $acc['ok'] && !empty($acc['case']) && !QuestLadder::suspendedIn($tobi, gmdate('o\WW')));
ck('enforcement P2: …which whoever accepted it cannot confirm', !Sanctions::decide((int) $acc['case'], $c1, 'confirm', '')['ok']);

Sanctions::$nowForTests = null;

/* ── The member sees it, and can act on it, in their portal ───────────── */
$e2Fine2 = NgvFines::issue($tobi, 'conduct', 1500, 'Phone out during the session', gmdate('Y-m-d'), false, $admin);
$e2Open = Sanctions::propose('probation', $tobi, $seen . ' Once more.', $admin, ['payload' => ['until' => '']]);
$u = ['id' => $tobi, 'name' => 'Tobi Case', 'email' => 'tobi@case.test', 'role' => 'member']; $myBills = null;
ob_start();
try { require AV_ROOT . '/portal/views/bills.php'; $e2Html = (string) ob_get_clean(); }
catch (Throwable $e) { ob_end_clean(); $e2Html = 'THREW ' . $e->getMessage(); }
ck('enforcement P2: the portal lists the case with a way to answer it', str_contains($e2Html, 'Other decisions about you')
   && str_contains($e2Html, 'name="op" value="sanction_respond"') && str_contains($e2Html, 'name="sanction_id" value="' . (int) $e2Open['id'] . '"'));
ck('enforcement P2: …and the desk fine with a way to ask for its review', str_contains($e2Html, 'name="op" value="fine_review"')
   && str_contains($e2Html, 'name="charge_id" value="' . (int) $e2Fine2['entryId'] . '"'));
Sanctions::withdraw($e2Open['id'], $admin, 'Test over.');
unset($u, $myBills);
