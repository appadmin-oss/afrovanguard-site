<?php
/**
 * tests/coiregisterauto.test.php — the site loads the COI register by itself (ADR 0142 amendment 2):
 *   · before it loads, a member with no circle is told their circle is being set up from the
 *     founding list, never "within a day";
 *   · the first daily run loads it: exact names are placed, a part match ("Simeon") and a name with
 *     two accounts ("Kehinde") wait for staff; a circle whose Lead waits is not opened;
 *   · the load is audited as "the site";
 *   · with circles.register_auto at 0 the daily run waits for staff, as before;
 *   · afterwards members are told the site places them within a day.
 */
declare(strict_types=1);

AvRules::save(['circles.generational' => '1', 'circles.size' => '5', 'circles.max_led' => '1', 'circles.register_auto' => '1'], 'test');
reset_users();
$db = Database::pdo();
Circles::ensure();
CircleSessions::ensure();
foreach (['circles', 'circle_members', 'circle_sessions', 'circle_move_requests', 'mentorships', 'mentor_sessions', 'mentor_profiles'] as $t) {
    try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
}
Database::metaSet(CoiRegister::META, '');
Database::metaSet('circles_daily_run', '');
Database::metaSet('coi_register_auto_refused', '');
Database::metaSet(CoiRegister::PENDING, '');
MemberVerification::state(1);
$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$sfx = random_int(1000, 9999);
$next = 2300;
$mk = function (string $name) use ($db, $dom, $sfx, &$next): int {
    $id = $next++;
    $db->prepare("INSERT INTO lms_users (id,name,email,password_hash,role,created_at) VALUES (?,?,?,?,?,?)")
       ->execute([$id, $name, 'a' . $id . '.' . $sfx . '@' . $dom, 'x', 'member', gmdate('Y-m-d H:i:s', time() - (9000 - $id) * 60)]);
    return $id;
};
$id = [];
foreach (CoiRegister::CIRCLES as [$code, $gen, $lead, $members]) {
    $real = ['Simeon Rekedei' => 'Simeon Rekedei Junior', 'Christiana' => 'Christiana Surname'];
    if (!isset($id[$lead])) $id[$lead] = $mk($real[$lead] ?? $lead);
    foreach ($members as $m) if (!isset($id[$m])) $id[$m] = $mk($real[$m] ?? $m);
}
$twin = $mk('Clara Kehinde Akanla');     // a second account with Kehinde's words: staff must choose
/* A circle formed before the register, off the list: the site annuls it and tells its people. */
$early = $mk('Early Lead'); $earlyMember = $mk('Early Member');
$ec = Circles::open($early, ['name' => 'Early circle', 'level' => ''], true);
Circles::staffPlace($earlyMember, (int) $ec['id'], 'test');

/* ── before: honest wording ─────────────────────────────────────────── */
ck('wording: while the register waits, members are told it is being set up', str_contains(Circles::waitLine(), 'founding list') && !str_contains(Circles::waitLine(), 'within a day'));
$hub = (string) file_get_contents(AV_ROOT . '/coi/_hub.php');
ck('wording: the COI page, its next step and onboarding all use it', str_contains($hub, 'Circles::waitLine()') && !str_contains($hub, 'The site places you in a circle within a day.')
   && str_contains((string) file_get_contents(AV_ROOT . '/lib/CircleNetwork.php'), "'text' => Circles::waitLine()") && str_contains((string) file_get_contents(AV_ROOT . '/lib/CoiOnboarding.php'), 'Circles::waitLine())'));

/* ── off: the daily run waits for staff ─────────────────────────────── */
AvRules::save(['circles.register_auto' => '0'], 'test');
$w0 = Circles::daily();
ck('off: the daily run forms nothing, annuls nothing, and the register still waits', !empty($w0['register_waiting']) && CoiRegister::waiting() && (int) $db->query("SELECT COUNT(*) FROM circles")->fetchColumn() === 1 && Circles::get((int) $ec['id'])['status'] === 'open');
AvRules::save(['circles.register_auto' => '1'], 'test');

/* ── the first daily run loads it ───────────────────────────────────── */
$w = Circles::daily();
ck('daily: the register loads itself', empty($w['register_waiting']) && !CoiRegister::waiting() && !empty($w['register']['ok']));
ck('daily: with founding names waiting for staff, nobody else is placed: their seats stay free', !empty($w['register_holding']) && CoiRegister::holding() && !Circles::placeOf($twin) && (Circles::placeOf($id['Simeon Rekedei'])['status'] ?? '') !== 'active' && (Circles::placeOf($earlyMember)['status'] ?? '') !== 'active');
ck('daily: the circle formed before the register is annulled', Circles::get((int) $ec['id'])['status'] === 'closed' && ($w['register']['annulled'] ?? 0) === 1);
$cidOf = fn(string $lead) => (int) $db->query("SELECT id FROM circles WHERE lead_id = " . $id[$lead] . " AND status = 'open' AND name LIKE 'COI %'")->fetchColumn();
$in = fn(string $who, string $lead) => (int) (Circles::placeOf($id[$who])['circle_id'] ?? 0) === $cidOf($lead) && (Circles::placeOf($id[$who])['status'] ?? '') === 'active';
ck('daily: exact names are placed in their founding circle', $in('Ujagbe Onofua', 'Babatunde Adeola') && $in('Modinat Tijani', 'Ujagbe Onofua') && $in('Victory Monjolajesu Thomas', 'Gbemisola Jaiyesimi'));
ck('daily: a part match is not placed by the site ("Simeon Rekedei" against "Simeon Rekedei Junior")', !$in('Simeon Rekedei', 'Ujagbe Onofua'));
ck('daily: a circle whose Lead waits for staff is not opened (COI 008)', (int) $db->query("SELECT COUNT(*) FROM circles WHERE name LIKE 'COI 008%'")->fetchColumn() === 0);
ck('daily: the waiting names are reported, members of an unopened circle too', (bool) array_filter($w['register']['skipped'], fn($x) => str_contains($x, 'Kehinde')) && (bool) array_filter($w['register']['skipped'], fn($x) => str_contains($x, 'Christiana')));
ck('daily: audited as the site', (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'coi_register_load' AND detail LIKE 'The site loaded the COI register%'")->fetchColumn() > 0);
ck('wording: while founding names wait, members are still told it is being set up', str_contains(Circles::waitLine(), 'founding list'));
ck('hold: ends after the hold days even if staff do nothing', !CoiRegister::holding(time() + (CoiRegister::HOLD_DAYS + 1) * 86400));

/* ── staff resolve the rest and load again: the hold ends, then the site places everyone else ── */
$r2 = CoiRegister::load(['002-5' => $id['Simeon Rekedei'], '008-L' => $id['Simeon Rekedei'], '008-3' => $id['Akanla Kehinde Clara'], '009-4' => $id['Christiana']], 'staff', 0);
ck('staff: loading again places what waited and opens COI 008', !empty($r2['ok']) && $r2['skipped'] === [] && $in('Simeon Rekedei', 'Ujagbe Onofua') && $in('Akanla Kehinde Clara', 'Simeon Rekedei') && $in('Joseph Whensu', 'Simeon Rekedei') && $r2['annulled'] === 0 && $in('Christiana', 'Gbemisola Jaiyesimi'));
ck('staff: with nothing left, the hold ends and the wording says within a day', !CoiRegister::holding() && str_contains(Circles::waitLine(), 'within a day'));
Database::metaSet('circles_daily_run', '');
$w3 = Circles::daily();
ck('daily: the next run places the people off the list, outside the founding circles', !empty($w3['ran']) && (Circles::placeOf($twin)['status'] ?? '') === 'active' && (Circles::placeOf($earlyMember)['status'] ?? '') === 'active'
   && !str_starts_with((string) (Circles::get((int) Circles::placeOf($twin)['circle_id'])['name'] ?? ''), 'COI 0'));

AvRules::save(['circles.generational' => '0', 'circles.register_auto' => '1'], 'test');
