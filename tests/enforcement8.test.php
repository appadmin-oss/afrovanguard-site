<?php
/**
 * tests/enforcement8.test.php — audit fixes, batch 1: a fine review holds only that fine.
 *
 *   • Asking for one fine to be reviewed used to count as an open appeal on
 *     everything: the gate, Quest suspensions, the overdue sweep and NGG pay
 *     deductions all stood still, and a member could keep that up by asking
 *     about each old fine in turn. Now only the fine under review is held.
 *   • A review is asked within the appeal window, like any appeal.
 *   • A fine that came out of a case (a sanction, a Quest conduct case, or a
 *     review that reduced it) was already open to appeal there: it is not
 *     reviewed a second time.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e8 = Database::pdo();
$e8User = static function (string $name) use ($e8): int {
    $e8->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, strtolower(str_replace(' ', '.', $name)) . '.' . bin2hex(random_bytes(3)) . '@p8.test', 'x', 'member', 'active']);
    return (int) $e8->lastInsertId();
};
$e8Enrol = static function (int $id): void {
    NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")
        ->execute([$id, 'P' . $id, 'p' . $id . '@p8.test']);
};
$e8Committee = static function (int $id) use ($e8): array {
    $e8->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$id, 'test', gmdate('Y-m-d H:i:s')]);
    return ['id' => $id, 'email' => 'c' . $id . '@p8.test'];
};
$e8Age = static function (int $chargeId, int $days): void {
    NgvDb::pdo()->prepare('UPDATE ngv_charges SET created_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - $days * 86400), $chargeId]);
};
$admin = $e8User('Admin Eight');
$mailWas = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_DISABLED=1');

/* ── A review holds that fine, not everything ─────────────────────────── */
$ife = $e8User('Ife Member'); $e8Enrol($ife);
$ifeEmail = (string) $e8->query('SELECT email FROM lms_users WHERE id = ' . $ife)->fetchColumn();
$x = (int) (NgvFines::issue($ife, 'conduct', 2000, 'Left the hall during the briefing', gmdate('Y-m-d'), false, $admin)['entryId'] ?? 0);
$y = (int) (NgvFines::issue($ife, 'conduct', 3000, 'Phone out during the session', gmdate('Y-m-d'), false, $admin)['entryId'] ?? 0);
$rv = Sanctions::review($ife, $x, 'I was sent for by the coordinator; ask her.');
ck('enforcement P8: a member asks for one fine to be reviewed', !empty($rv['ok']));
ck('enforcement P8: that is not an open appeal on everything', !Conduct::hasOpenAppeal($ife) && !Sanctions::hasOpenAppeal($ife));
ck('enforcement P8: the fine under review is held', Sanctions::underReview($ife) === 2000);
$e8Age($y, 30);   // past the time it could be asked to be reviewed (enforcement19 covers the window itself)
$owed = (int) ((array) NggFineSettle::owed([$ifeEmail])['owing'])[$ifeEmail];
ck('enforcement P8: NGG may take the other fine from pay, not the one under review', $owed === 3000);
$ref = 'VP-' . strtoupper(bin2hex(random_bytes(5)));
$set = (int) ((array) NggFineSettle::settle([['reference' => $ref, 'email' => $ifeEmail, 'amount' => 5000]])['settled'])[$ref];
ck('enforcement P8: …and a settlement takes no more than that', $set === 3000);

AvRules::save(['gate.block_overdue_days' => '14'], 'test');
$e8Age($x, 30); $e8Age($y, 30);
$z = (int) (NgvFines::issue($ife, 'conduct', 1500, 'Late back from break', gmdate('Y-m-d'), false, $admin)['entryId'] ?? 0);
$e8Age($z, 30);
ck('enforcement P8: an old unpaid fine not under review still keeps them out', GateAttendance::overdueFine($ife) === 1500);
AvRules::save(['gate.block_overdue_days' => '0'], 'test');

/* ── A review is asked in time ───────────────────────────────────────── */
ck('enforcement P8: a fine older than the appeal window cannot be reviewed', empty(Sanctions::review($ife, $z, 'This was months ago and I never agreed.')['ok']));
$fresh = (int) (NgvFines::issue($ife, 'conduct', 500, 'Late again', gmdate('Y-m-d'), false, $admin)['entryId'] ?? 0);
$e8Age($fresh, Sanctions::appealDays() - 1);
ck('enforcement P8: …one inside it can', !empty(Sanctions::review($ife, $fresh, 'I was at the clinic; the note is attached.')['ok']));

/* ── A fine from a case is appealed in the case, once ───────────────── */
$c1 = $e8Committee($e8User('Committee Eight A'));
$c2 = $e8Committee($e8User('Committee Eight B'));
$seen = 'Was seen taking the sign-in sheet home three weeks running, by two staff.';
$lf = Sanctions::propose('ladder_fine', $ife, $seen, $c1['id'], ['payload' => ['amount' => 1000]]);
Sanctions::respond($ife, (int) ($lf['id'] ?? 0), 'accepted', '');
$dec = Sanctions::decide((int) ($lf['id'] ?? 0), $c2, 'confirm', 'Agreed.');
$caseCharge = preg_match('/ngv_charge:(\d+)/', (string) ($dec['effect'] ?? ''), $m) ? (int) $m[1] : 0;
ck('enforcement P8: a fine from a sanction case cannot be reviewed again', $caseCharge > 0 && empty(Sanctions::review($ife, $caseCharge, 'Asking about it a second time.')['ok']));

$hear = Sanctions::hear((int) $rv['id'], $c1, 'reduced', 'Sent for, but did not say so.', 1000);
$reissued = (int) (preg_match('/ngv_charge:(\d+)/', (string) (Sanctions::get((int) $rv['id'])['effect'] ?? ''), $m) ? $m[1] : 0);
ck('enforcement P8: a fine reduced on review is not reviewed again', !empty($hear['ok']) && $reissued > 0 && $reissued !== $x
   && empty(Sanctions::review($ife, $reissued, 'Still think it is wrong, asking again.')['ok']));
ck('enforcement P8: once heard, nothing is held for it', Sanctions::underReview($ife) === 500);

/* The Quest overdue sweep: a fine under review is not counted, the rest is. */
$moneyWas = AvRules::bool('quest.money_enabled');
QuestMoney::ensure();
AvRules::save(['quest.money_enabled' => '1'], 'test');
$e8Rec = static function (int $m) use ($e8): int {
    $e8->prepare("INSERT INTO quest_reconciliations (month, member_id, status, due_on, balance, created_at) VALUES ('2026-09', ?, 'open', '2026-10-01', 2000, ?)")
       ->execute([$m, gmdate('Y-m-d H:i:s')]);
    return (int) $e8->lastInsertId();
};
$e8RecStatus = static fn(int $id): string => (string) $e8->query('SELECT status FROM quest_reconciliations WHERE id = ' . $id)->fetchColumn();
$only = $e8User('Only Reviewed'); $e8Enrol($only);
$of = (int) (NgvFines::issue($only, 'conduct', 2000, 'Left early', gmdate('Y-m-d'), false, $admin)['entryId'] ?? 0);
Sanctions::review($only, $of, 'I was sent home sick by the nurse that day.');
$both = $e8User('Two Fines'); $e8Enrol($both);
$bf = (int) (NgvFines::issue($both, 'conduct', 2000, 'Left early', gmdate('Y-m-d'), false, $admin)['entryId'] ?? 0);
NgvFines::issue($both, 'conduct', 700, 'Phone out', gmdate('Y-m-d'), false, $admin);
Sanctions::review($both, $bf, 'I was sent home sick by the nurse that day.');
$r1 = $e8Rec($only); $r2 = $e8Rec($both);
QuestMoney::sweep(true);
ck('enforcement P8: the Quest sweep waits for the hearing when the reviewed fine is all that is owed', $e8RecStatus($r1) === 'open');
ck('enforcement P8: …but a fine not under review still makes the balance overdue', $e8RecStatus($r2) === 'overdue');
$e8Why = (string) $e8->query("SELECT reason FROM quest_suggestions WHERE member_id = {$both} AND kind = 'suspension' ORDER BY id DESC LIMIT 1")->fetchColumn();
ck('enforcement P8: …and the committee is told only that fine is still owed', str_contains($e8Why, '₦700 in fines'));
AvRules::save(['quest.money_enabled' => $moneyWas ? '1' : '0'], 'test');

/* The portal offers a review only where one is allowed. */
$u = ['id' => $ife, 'name' => 'Ife Member', 'email' => $ifeEmail, 'role' => 'member']; $myBills = null;
ob_start();
try { require AV_ROOT . '/portal/views/bills.php'; $e8Html = (string) ob_get_clean(); }
catch (Throwable $e) { ob_end_clean(); $e8Html = 'THREW ' . $e->getMessage(); }
ck('enforcement P8: the portal does not offer a review of a case fine', !str_contains($e8Html, 'name="charge_id" value="' . $caseCharge . '"')
   && !str_contains($e8Html, 'name="charge_id" value="' . $reissued . '"') && !str_contains($e8Html, 'THREW'));

if ($mailWas === false) putenv('AV_MAIL_DISABLED'); else putenv('AV_MAIL_DISABLED=' . $mailWas);
