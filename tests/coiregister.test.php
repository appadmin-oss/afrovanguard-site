<?php
/**
 * tests/coiregister.test.php — the COI register, COI 001–009 (ADR 0142):
 *   · names match an account by the same words in any order ("Van." dropped), or by part of a name
 *     when only one account fits; two or more, or none, wait for staff to choose: never guessed;
 *   · loading opens each Lead's circle under its COI name, places its five, and the Lead keeps their
 *     seat in the circle above (Continuity), so generations follow the register;
 *   · someone the site seated elsewhere moves; anyone else in these circles is given a new place;
 *   · unresolved names are skipped, not placed; loading twice changes nothing;
 *   · refused: one account matched twice, and staff who are in the register;
 *   · the daily run forms no circle until the register is loaded.
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

AvRules::save(['circles.generational' => '1', 'circles.size' => '5', 'circles.max_led' => '1', 'circles.register_auto' => '0'], 'test');   // staff load it here; coiregisterauto covers the site's own load
reset_users();
$db = Database::pdo();
Circles::ensure();
CircleSessions::ensure();
foreach (['circles', 'circle_members', 'circle_sessions', 'circle_move_requests', 'mentorships', 'mentor_sessions', 'mentor_profiles'] as $t) {
    try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
}
Database::metaSet(CoiRegister::META, '');
Database::metaSet('circles_daily_run', '');
MemberVerification::state(1);
$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$sfx = random_int(1000, 9999);
$next = 1700;
$mk = function (string $name) use ($db, $dom, $sfx, &$next): int {
    $id = $next++;
    $db->prepare("INSERT INTO lms_users (id,name,email,password_hash,role,created_at) VALUES (?,?,?,?,?,?)")
       ->execute([$id, $name, 'r' . $id . '.' . $sfx . '@' . $dom, 'x', 'member', gmdate('Y-m-d H:i:s', time() - (5000 - $id) * 60)]);
    return $id;
};

/* ── matching ─────────────────────────────────────────────────────────── */
ck('words: "Van." and case are dropped, order ignored', CoiRegister::words('Van. Ujagbe  ONOFUA') === CoiRegister::words('onofua ujagbe'));
$acc = [['id' => 1, 'name' => 'Onofua Ujagbe', 'email' => 'a'], ['id' => 2, 'name' => 'Simeon Okafor', 'email' => 'b'], ['id' => 3, 'name' => 'Joseph Ade', 'email' => 'c'], ['id' => 4, 'name' => 'Joseph Bello', 'email' => 'd']];
ck('match: same words in another order is exact', CoiRegister::match('Ujagbe Onofua', $acc)['how'] === 'exact' && CoiRegister::match('Ujagbe Onofua', $acc)['id'] === 1);
ck('match: one account holding the name is a part match to check', CoiRegister::match('Simeon', $acc)['how'] === 'part' && CoiRegister::match('Simeon', $acc)['id'] === 2);
ck('match: two accounts is never guessed', CoiRegister::match('Joseph', $acc)['how'] === 'several' && CoiRegister::match('Joseph', $acc)['id'] === 0 && count(CoiRegister::match('Joseph', $acc)['candidates']) === 2);
$dup = [['id' => 5, 'name' => 'Ada Obi', 'email' => 'e'], ['id' => 6, 'name' => 'Obi Ada', 'email' => 'f']];
ck('match: two accounts with the same name are never guessed', CoiRegister::match('Ada Obi', $dup)['how'] === 'several' && CoiRegister::match('Ada Obi', $dup)['id'] === 0 && count(CoiRegister::match('Ada Obi', $dup)['candidates']) === 2);
ck('match: no account is none', CoiRegister::match('Kehinde', $acc)['how'] === 'none');

/* ── accounts for the register: every name, the one-word ones with a surname ── */
$id = [];
foreach (CoiRegister::CIRCLES as [$code, $gen, $lead, $members]) {
    if (!isset($id[$lead])) $id[$lead] = $mk(['Simeon Rekedei' => 'Simeon Rekedei Junior'][$lead] ?? preg_replace('/^Van\.\s+/', '', $lead));
    foreach ($members as $m) if (!isset($id[$m])) $id[$m] = $mk(['Simeon Rekedei' => 'Simeon Rekedei Junior', 'Christiana' => 'Christiana Surname'][$m] ?? $m);
}
$twin = $mk('Clara Kehinde Akanla');          // "Akanla Kehinde Clara" now has two accounts: staff must choose
$staff = $mk('Studio Staff');
$stray = $mk('Somebody Placed Earlier');      // seated by the site in a register circle; must make room
ck('setup: 46 register accounts', count($id) === 46);

$plan = CoiRegister::plan();
$keyOf = function (string $name) use ($plan): ?array { foreach ($plan['circles'] as $c) foreach (array_merge([$c['lead']], $c['members']) as $p) if ($p['name'] === $name) return $p; return null; };
ck('plan: nine circles, named by COI number', count($plan['circles']) === 9 && $plan['circles'][0]['name'] === 'COI 001 · Babatunde Adeola');
ck('plan: a full name matches exactly', ($keyOf('Ujagbe Onofua')['how'] ?? '') === 'exact');
ck('plan: a name inside one longer account name is to check', ($keyOf('Simeon Rekedei')['how'] ?? '') === 'part' && ($keyOf('Simeon Rekedei')['id'] ?? 0) === $id['Simeon Rekedei']);
ck('plan: a name matching two accounts waits for staff', ($keyOf('Akanla Kehinde Clara')['how'] ?? '') === 'several' && ($keyOf('Akanla Kehinde Clara')['id'] ?? 1) === 0);
ck('plan: one unresolved name counted', $plan['unresolved'] === 1 && $plan['problems'] === []);
ck('register: the People page\'s full names for Simeon, Joseph, Kehinde and Rhodar Ojo', str_contains(var_export(CoiRegister::CIRCLES, true), "'Simeon Rekedei'") && str_contains(var_export(CoiRegister::CIRCLES, true), "'Joseph Whensu'") && str_contains(var_export(CoiRegister::CIRCLES, true), "'Akanla Kehinde Clara'") && str_contains(var_export(CoiRegister::CIRCLES, true), "'Rhodar Ojo Aduragbemi'"));

/* one account picked twice is refused */
$bad = CoiRegister::load(['008-3' => $id['Joseph Whensu']], 'staff', $staff);
ck('load: one account matched twice is refused', empty($bad['ok']) && str_contains((string) $bad['error'], 'One account'));
ck('load: the refusal changes nothing', (int) $db->query("SELECT COUNT(*) FROM circles")->fetchColumn() === 0 && CoiRegister::waiting());

/* staff in the register are refused */
$self = CoiRegister::load([], 'staff', $id['Ujagbe Onofua']);
ck('load: refused for staff who are in the register', empty($self['ok']) && str_contains((string) $self['error'], 'another member of staff'));

/* the daily run waits for the register */
$w = Circles::daily();
ck('daily: forms nothing before the register is loaded', !empty($w['register_waiting']) && (int) $db->query("SELECT COUNT(*) FROM circles")->fetchColumn() === 0);

/* Circles formed before the register: one led by somebody off the list (Simeon sits in it, with a session
   still to come and a pending request), and one led by Ujagbe with a stray in it. The first load annuls both. */
$other = $mk('Earlier Lead');
$oc = Circles::open($other, ['name' => 'Earlier', 'level' => ''], true);
Circles::staffPlace($id['Simeon Rekedei'], (int) $oc['id'], 'test');
$db->prepare("INSERT INTO circle_sessions (circle_id, lead_id, subject, scheduled_at, status, created_at) VALUES (?,?,?,?,?,?)")->execute([(int) $oc['id'], $other, 'Coming up', gmdate('Y-m-d H:i:s', time() + 86400 * 3), 'scheduled', gmdate('Y-m-d H:i:s')]);
$asker = $mk('Pending Asker');
$db->prepare("INSERT INTO circle_members (circle_id, user_id, status, note, created_at) VALUES (?,?,?,?,?)")->execute([(int) $oc['id'], $asker, 'pending', 'please', gmdate('Y-m-d H:i:s')]);
$uc = Circles::open($id['Ujagbe Onofua'], ['name' => 'Old name', 'level' => ''], true);
Circles::staffPlace($stray, (int) $uc['id'], 'test');

/* ── the first load (Kehinde unresolved) ───────────────────────────────── */
$r = CoiRegister::load([], 'staff', $staff);
ck('load: runs', !empty($r['ok']));
ck('annul: the first load annuls every earlier circle, its record kept', $r['annulled'] === 2 && Circles::get((int) $oc['id'])['status'] === 'closed' && Circles::get((int) $uc['id'])['status'] === 'closed' && Circles::get((int) $uc['id'])['name'] === 'Old name');
ck('annul: its session still to come is cancelled, the pending request declined', (string) $db->query("SELECT status FROM circle_sessions WHERE circle_id = " . (int) $oc['id'])->fetchColumn() === 'cancelled'
   && (string) $db->query("SELECT status FROM circle_members WHERE user_id = $asker")->fetchColumn() === 'declined');
ck('annul: the earlier Lead and the stray have no place', !Circles::led($other) && (Circles::placeOf($stray)['status'] ?? '') !== 'active');
ck('annul: in the audit log', (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'circles_annul'")->fetchColumn() > 0);
ck('load: nine founding circles opened fresh', $r['opened'] === 9 && $r['reused'] === 0);
ck('load: the unresolved name is skipped, not placed', count($r['skipped']) === 1 && str_contains($r['skipped'][0], 'Kehinde') && $r['refused'] === []);
ck('load: 44 placed (45 members less the unresolved one)', $r['placed'] === 44 && $r['moved'] === 0 && $r['released'] === 0);
$cidOf = fn(string $lead) => (int) $db->query("SELECT id FROM circles WHERE lead_id = " . $id[$lead] . " AND status = 'open'")->fetchColumn();
$in = fn(string $who, string $lead) => (int) (Circles::placeOf($id[$who])['circle_id'] ?? 0) === $cidOf($lead) && (Circles::placeOf($id[$who])['status'] ?? '') === 'active';
ck('load: COI 001 holds the five foundational leaders', $in('Ujagbe Onofua', 'Babatunde Adeola') && $in('Olufunmilayo Agbeniyi', 'Babatunde Adeola'));
ck('load: Continuity: a Generation 1 Lead keeps their seat in COI 001', Circles::heldFromAbove($id['Anuoluwapo Ogunbanjo']) && $in('Anuoluwapo Ogunbanjo', 'Babatunde Adeola'));
ck('load: Simeon, out of the annulled circle, sits in COI 002', $in('Simeon Rekedei', 'Ujagbe Onofua'));
ck('load: COI 009 sits under Anuoluwapo through Gbemisola', $in('Gbemisola Jaiyesimi', 'Anuoluwapo Ogunbanjo') && $in('Victory Monjolajesu Thomas', 'Gbemisola Jaiyesimi'));
ck('load: COI 005 places Omolola and Olajumoke', $in('Omolola Adefuye', 'Esther Nkechukwuyerem Sodade') && $in('Olajumoke Valentina Olaosebikan', 'Esther Nkechukwuyerem Sodade'));
$tree = CircleNetwork::tree('org');
$gen = function (string $lead) use ($tree, $cidOf): int { return (int) ($tree['circles'][$cidOf($lead)]['generation'] ?? 0); };
ck('network: COI 001 is the first generation, 002 the second, 009 the third', $gen('Babatunde Adeola') === 1 && $gen('Ujagbe Onofua') === 2 && $gen('Gbemisola Jaiyesimi') === 3 && $gen('Simeon Rekedei') === 3);
ck('load: the daily run may now form circles', !CoiRegister::waiting());

/* ── staff choose Kehinde; loading again places only what differs, and annuls nothing ── */
$r2 = CoiRegister::load(['008-3' => $id['Akanla Kehinde Clara']], 'staff', $staff);
ck('load again: only the chosen name is placed, nothing annulled', !empty($r2['ok']) && $r2['annulled'] === 0 && $r2['opened'] === 0 && $r2['reused'] === 9 && $r2['placed'] === 1 && $r2['moved'] === 0 && $r2['released'] === 0 && $r2['refused'] === [] && $r2['skipped'] === []);
ck('load again: Kehinde in COI 008, the other account untouched', $in('Akanla Kehinde Clara', 'Simeon Rekedei') && !Circles::placeOf($twin));
ck('load again: every register circle is full', array_sum(array_map(fn($c) => count(Circles::members($cidOf(preg_replace('/^Van\.\s+/', '', $c[2])))), CoiRegister::CIRCLES)) === 45);

/* ── patrons stand outside the circles ──────────────────────────────── */
av_team_ensure($db);
$patron = $mk('Patron Person');
$plain = $mk('Plain Newcomer');
$pe = (string) $db->query("SELECT email FROM lms_users WHERE id = $patron")->fetchColumn();
$db->prepare("INSERT INTO team (name, role, tier, body, office, email, grp, synced, active, position, created_at) VALUES (?,?,?,?,?,?,?,0,1,999,?)")
   ->execute(['Patron Person', 'Patron, Test', 'patron', 'test', 'patron', strtoupper($pe), '', gmdate('Y-m-d H:i:s')]);
Circles::patronsChanged();
ck('patron: recognised by their People-page row, any letter case', Circles::isPatron($patron) && !Circles::isPatron($plain));
$wait = array_column(Circles::unplaced('org', 5000), 'id');
ck('patron: never waiting, so never placed', !in_array($patron, $wait, true) && in_array($plain, $wait, true));
Mentorship::becomeMentor($patron, ['headline' => 'P', 'focus' => '', 'bio' => '', 'capacity' => 5, 'accepting' => true]);
$db->prepare("UPDATE mentor_profiles SET approval = 'approved' WHERE user_id = ?")->execute([$patron]);
Database::metaSet('circles_daily_run', '');
Circles::daily();
ck('patron: the daily run places the newcomer, not the patron', (Circles::placeOf($plain)['status'] ?? '') === 'active' && !Circles::placeOf($patron));
ck('patron: never made a Lead, even as an approved mentor', !Circles::led($patron));
$ob = CoiOnboarding::forMember($patron);
ck('patron: onboarding has only their own steps', $ob['role'] === 'patron' && array_column($ob['steps'], 'key') === ['profile', 'charter']);
ck('patron: a member still has every step', CoiOnboarding::forMember($plain)['role'] === 'member');
$hub = (string) file_get_contents(dirname(__DIR__) . '/coi/_hub.php');
ck('patron: the COI page tells them', str_contains($hub, 'Circles::isPatron((int) $u[\'id\'])') && str_contains($hub, 'As a patron, you stand outside the circles'));
$db->exec("DELETE FROM team WHERE office = 'patron' AND body = 'test'");
Circles::patronsChanged();

/* ── the Studio action ────────────────────────────────────────────────── */
$api = (string) file_get_contents(dirname(__DIR__) . '/admin/api.php');
ck('studio: load is CSRF-checked (in $writing)', (bool) preg_match("/\\\$writing = in_array\(\\\$action, \[[^\]]*'coi_register_load'/s", $api));
ck('studio: management-only', (bool) preg_match("/\\\$managementOnly\s*=\s*\[[^\]]*'coi_register_load'/s", $api));
ck('studio: passes the actor (own-record refusal) and audits', str_contains($api, "CoiRegister::load(\$pick, av_admin_actor(), (int) (\$me['id'] ?? 0))") && str_contains($api, "AdminAudit::log('mentorship', 'coi_register_load'"));
AvRules::save(['circles.generational' => '0', 'circles.register_auto' => '1'], 'test');
