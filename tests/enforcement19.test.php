<?php
/**
 * tests/enforcement19.test.php — fairness audit, batch F: every charge is
 * told, and can be looked at again.
 *
 *   • The member desk's "fine" posted straight to the ledger: no notice, and
 *     nothing in the portal to ask for a review. It now goes through the
 *     fines desk. A hand-posted adjustment is told and can be reviewed.
 *   • A damage record could go from reported to charged in one step, by the
 *     person who reported it, and its email switch could be flipped on one's
 *     own record without a trace. Now: assess first, somebody else charges,
 *     the switch is checked and audited, and the charge is always told.
 *   • Pay could be taken for a fine the day it was issued, before the member
 *     had a chance to ask for a review.
 *   • A training fee could be set by one person at any figure, unannounced.
 *
 * Behaviour, plus one route check. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e19 = Database::pdo();
Sanctions::ensure(); Conduct::ensure();
$e19User = static function (string $name) use ($e19): int {
    $e19->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p19.test', 'x', 'member', 'active']);
    return (int) $e19->lastInsertId();
};
$e19Enrol = static function (int $id, string $plan = ''): void {
    NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")
        ->execute([$id, 'P' . $id, 'p' . $id . '@p19.test']);
};
$e19Told = static function (int $id, string $like) use ($e19): int {
    $st = $e19->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$id, $like]);
    return (int) $st->fetchColumn();
};
$staff = $e19User('Staff Nineteen'); $other = $e19User('Other Staff Nineteen');
$cm = $e19User('Committee Nineteen');
$e19->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$cm, 'test', gmdate('Y-m-d H:i:s')]);

/* ── A desk fine is a fine; an adjustment is told and reviewable ─────── */
$src = (string) file_get_contents(AV_ROOT . '/academy/ngv/members.php');
$route = substr($src, (int) strpos($src, "if (\$act === 'charge')"), 900);
$fineBranch = (string) strstr(substr($route, (int) strpos($route, "if (\$kind === 'fine')")), '} else {', true);
ck('enforcement P19: the member desk posts a fine through the fines desk, which tells them',
   str_contains($fineBranch, '$r = NgvFines::issue(') && !str_contains($fineBranch, 'NgvLedger::charge('));

$m = $e19User('Adjusted Nineteen'); $e19Enrol($m);
ck('enforcement P19: nobody posts a charge to their own account', empty(NgvLedger::charge($m, 'adjustment', 3000, '', 'Own account test', $m)['ok']));
$adj = NgvLedger::charge($m, 'adjustment', 3000, '', 'Replacement ID card', $staff);
ck('enforcement P19: an adjustment is posted', !empty($adj['ok']));
ck('enforcement P19: …and the member is told of it', $e19Told($m, 'An adjustment on your NGV account%') === 1);
$rv = Sanctions::review($m, (int) $adj['entryId'], 'I never lost my card; it is in my wallet.');
ck('enforcement P19: …and can ask for it to be reviewed', !empty($rv['ok']));
ck('enforcement P19: it cannot be "reduced" into a fine', empty(Sanctions::hear((int) $rv['id'], ['id' => $cm, 'email' => 'c@p19.test'], 'reduced', 'Halve it.', 1500)['ok']));
$h = Sanctions::hear((int) $rv['id'], ['id' => $cm, 'email' => 'c@p19.test'], 'overturned', 'The card was found in the office.');
$live = array_filter(NgvLedger::charges($m), static fn($c) => (int) $c['id'] === (int) $adj['entryId']);
ck('enforcement P19: overturned, the adjustment is voided', !empty($h['ok']) && $live === []);

/* ── Damage: assess, then somebody else charges ──────────────────────── */
$dm = $e19User('Damaged Nineteen'); $e19Enrol($dm);
$d = NgvDamage::report($dm, ['item' => 'Projector lens', 'severity' => 'major', 'description' => 'Cracked when the stand tipped over.'], $staff);
ck('enforcement P19: a report cannot go straight to a charge', empty(NgvDamage::advance((int) $d['id'], 'charged', ['charged' => 5000], $other)['ok']));
NgvDamage::advance((int) $d['id'], 'assessing', ['assessed' => 20000], $other);
ck('enforcement P19: whoever reported it cannot charge it', (NgvDamage::advance((int) $d['id'], 'charged', ['charged' => 5000], $staff)['code'] ?? '') === 'reporter');
ck('enforcement P19: nobody switches the emails off on their own record', (NgvDamage::setNotify((int) $d['id'], false, $dm)['code'] ?? '') === 'own_account');
NgvDamage::setNotify((int) $d['id'], false, $other);
$ch = NgvDamage::advance((int) $d['id'], 'charged', ['charged' => 5000, 'outcome' => 'A quarter of the repair, agreed.'], $other);
ck('enforcement P19: somebody else can, after it is assessed', !empty($ch['ok']));
ck('enforcement P19: …and with emails off, the member is still told in the portal', $e19Told($dm, 'A fine on your%') === 1);

/* ── Pay waits for the review window ─────────────────────────────────── */
$v = $e19User('Volunteer Nineteen'); $e19Enrol($v);
$vEmail = (string) $e19->query('SELECT email FROM lms_users WHERE id = ' . $v)->fetchColumn();
$f = NgvFines::issue($v, 'late', 1500, 'Late on Monday', gmdate('Y-m-d'), false, $staff);
$owed = static fn(): int => (int) ((array) NggFineSettle::owed([$vEmail])['owing'])[$vEmail];
ck('enforcement P19: a fine issued today is not taken from pay yet', $owed() === 0);
NgvDb::pdo()->prepare('UPDATE ngv_charges SET created_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - (Sanctions::appealDays() + 1) * 86400), (int) $f['entryId']]);
ck('enforcement P19: …once the time to ask for a review has passed, it is', $owed() === 1500);

/* ── A training fee: not above the plan, and told ────────────────────── */
$t = $e19User('Trainee Nineteen'); $e19Enrol($t);
ck('enforcement P19: nobody agrees a training fee on their own account', (NgvLedger::startTrainingFee($t, 6, $t, 60000)['code'] ?? '') === 'own_account');
$tf = NgvLedger::startTrainingFee($t, 6, $staff, 60000);
ck('enforcement P19: a training fee is agreed', !empty($tf['ok']));
ck('enforcement P19: …and the member is told the total and the instalments', $e19Told($t, 'Your NGV training fee: ₦60,000%') === 1);
$fp = $e19User('Full Plan Nineteen'); $e19Enrol($fp);
NgvDb::pdo()->prepare("UPDATE ngv_participants SET plan = 'Full Programme' WHERE member_id = ?")->execute([$fp]);
$over = NgvLedger::startTrainingFee($fp, 12, $staff, 9000000);
ck('enforcement P19: a training fee above the plan’s published price is refused', ($over['code'] ?? '') === 'over_plan');
ck('enforcement P19: …the plan’s own price, or less, is not', !empty(NgvLedger::startTrainingFee($fp, 12, $staff, null)['ok']));
