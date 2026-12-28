<?php
/**
 * tests/circleform.test.php — staff form circles for everyone waiting, as one lineage (Circles::formPlan / formApply,
 * ADR 0130), with circles for every level (ADR 0132):
 *   · people fill open circles with a seat that take them first; a circle for one level takes it and up to
 *     circles.reach_below levels under it, never above;
 *   · the rest go into new circles for every level, led by approved mentors in the same pool, highest level first;
 *   · every Lead below the top, new or existing, also sits in a circle somebody else leads, and nobody sits under
 *     someone they lead; with no Lead free, people wait, with the reason; the staff member doing it is never placed
 *     nor made a Lead;
 *   · a Lead's own circle counts as their circle on the journey;
 *   · the preview saves nothing; applying goes through open() and staffPlace(), and the network counts the generations.
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

AvRules::save(['circles.reach_below' => '2'], 'test');
AvRules::save(['circles.generational' => '0'], 'test');   // this file proves the model where members open and ask (ADR 0132); generational.test.php proves ADR 0141

reset_users();
$db = Database::pdo();
CircleSessions::ensure();
foreach (['circles', 'circle_members', 'circle_sessions', 'circle_move_requests', 'mentorships', 'mentor_sessions', 'mentor_profiles'] as $t) {
    try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
}
try { $db->exec('DELETE FROM member_profiles WHERE user_id BETWEEN 930 AND 999'); } catch (Throwable $e) {}
MemberVerification::state(1);
$dom = defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng';
$user = function (int $id, string $name, string $level, string $role = 'member', bool $org = true) use ($db, $dom): int {
    $db->prepare("INSERT INTO lms_users (id,name,email,password_hash,role,created_at) VALUES (?,?,?,?,?,?)")
       ->execute([$id, $name, 'f' . $id . '@' . ($org ? $dom : 'example.com'), 'x', $role, gmdate('Y-m-d H:i:s', time() - (1000 - $id) * 60)]);
    Levels::set($id, $level, 'test');
    return $id;
};
$lead = function (int $id, string $name, string $level, bool $approved = true) use ($db, $user): int {
    $user($id, $name, $level, 'mentor');
    Mentorship::becomeMentor($id, ['headline' => 'Lead', 'focus' => '', 'bio' => '', 'capacity' => 10, 'accepting' => true]);
    $db->prepare('UPDATE mentor_profiles SET approval = ? WHERE user_id = ?')->execute([$approved ? 'approved' : 'pending', $id]);
    return $id;
};

/* Earlier accounts are preferred among Leads at the same level, so each wrong Lead is made the earliest. */
$far   = $lead(940, 'Elsewhere Lead', 'B'); $db->prepare('UPDATE lms_users SET email = ? WHERE id = ?')->execute(['f940@example.com', $far]);   // the other pool
$pend  = $lead(945, 'Pending Mentor', 'B', false);                         // not approved
$old   = $lead(950, 'Dayo Old', 'B');            // already leads an open circle for A, with seats, and sits in no circle
$bisi  = $lead(951, 'Bisi Near', 'B');
$bola  = $lead(952, 'Bola Near', 'B');
$chika = $lead(955, 'Chika Far', 'C');
$grace = $lead(957, 'Grace Top', 'G');           // the top of the ladder: leads, sits in no circle
$open  = Circles::open($old, ['name' => 'Open Already', 'level' => 'A']);
$cOld  = (int) $open['id'];
$same  = $lead(956, 'Ade Same', 'A');            // approved, free, at the members' own level, already in a circle
Circles::staffPlace($same, $cOld, 'test');
$as = [];
foreach (range(960, 971) as $i) $as[] = $user($i, 'Member A' . $i, 'A');     // twelve at A
$b1 = $user(972, 'Member B1', 'B');
$e1 = $user(975, 'Member E1', 'E');
$me = $lead(976, 'Staff Self', 'F');                                        // the staff member doing it: an approved mentor above C and E
$ext = $user(977, 'Outside A', 'A', 'member', false);

/* The level rule (ADR 0132) */
ck('fits: a circle for one level takes it and up to two levels below, never above or further', Circles::fits('C', 'C') && Circles::fits('C', 'A')
    && !Circles::fits('C', 'O') && !Circles::fits('C', 'D') && Circles::fits('', 'G') && Circles::fits('', 'O'));
AvRules::save(['circles.reach_below' => '0'], 'test');
ck('fits: with the rule at 0, only the circle\'s own level', Circles::fits('C', 'C') && !Circles::fits('C', 'B'));
AvRules::save(['circles.reach_below' => '2'], 'test');
ck('labels: a circle for every level says so', Circles::levelLabel('') === 'Every level' && str_contains(Circles::whoMayJoin('B'), 'up to 2 levels below'));

$before = (int) $db->query('SELECT COUNT(*) FROM circle_members')->fetchColumn();
$plan = Circles::formPlan('org', $me);
$circ = static fn(int $lid) => array_values(array_filter($plan['circles'], static fn($c) => $c['lead_id'] === $lid))[0] ?? [];
$ids  = static function (array $c): array { $x = array_map(static fn($m) => $m['id'], $c['members'] ?? []); sort($x); return $x; };
$why  = static function (int $id) use (&$plan): string { foreach ($plan['waiting'] as $w) if ($w['id'] === $id) return $w['why']; return ''; };

ck('preview: nothing is saved', (int) $db->query('SELECT COUNT(*) FROM circle_members')->fetchColumn() === $before
    && (int) $db->query("SELECT COUNT(*) FROM circles WHERE status = 'open'")->fetchColumn() === 1);
$o = $circ($old);
ck('preview: the open circle is filled first, only with people it takes (A, never the B members above it)', ($o['circle_id'] ?? 0) === $cOld
    && $ids($o) === array_slice($as, 0, Circles::size() - 1));
$g = $circ($grace); $c = $circ($chika); $n = $circ($bisi);
ck('preview: new circles are for every level, named for their Lead', ($g['circle_id'] ?? -1) === 0 && $g['level'] === '' && $g['level_label'] === 'Every level' && $g['name'] === "Grace's Circle");
ck('preview: the highest mentor leads the most senior people waiting, mentors among them', $ids($g) === [$pend, $bisi, $bola, $chika, $e1]);
ck('preview: the next mentor down takes the next people, the unheld existing Lead among them', $ids($c) === [$old, $as[4], $as[5], $as[6], $b1]);
ck('preview: a mentor sitting in the first circle leads the rest', $ids($n) === array_slice($as, 7));
ck('preview: no circle is bigger than the size', max(array_map(static fn($x) => count($x['members']), $plan['circles'])) <= Circles::size());
ck('preview: never a Lead from the other pool, nor one not approved, nor one with no one left to lead', $circ($far) === [] && $circ($pend) === [] && $circ($bola) === [] && $circ($same) === []);
$placed = array_merge(...array_map($ids, $plan['circles'])); sort($placed);
$want = array_merge($as, [$pend, $old, $bisi, $bola, $chika, $b1, $e1]); sort($want);
ck('preview: everyone waiting is placed exactly once', $placed === $want, json_encode($placed));
ck('lineage: the top of the ladder leads but sits in no circle', !in_array($grace, $placed, true));
ck('lineage: generations run from the top down', ($g['generation'] ?? 0) === 1 && ($c['generation'] ?? 0) === 2 && ($n['generation'] ?? 0) === 2
    && ($o['generation'] ?? 0) === 3 && $plan['circles'][0]['lead_id'] === $grace);
$w0 = array_column($plan['waiting'], 'id');
ck('preview: only the staff member doing it waits, and is neither placed nor made a Lead by their own hand', $w0 === [$me] && str_contains($why($me), 'somebody else') && $circ($me) === []);
ck('preview: the other pool is left alone', !in_array($ext, $placed, true) && $why($ext) === '');

$r = Circles::formApply('org', 'office@av.test', $me);
ck('apply: three new circles and every person placed', $r['ok'] && $r['opened'] === 3 && $r['placed'] === count($want) && $r['refused'] === [], json_encode($r));
ck('apply: the new circles are for every level', (string) Circles::get((int) Circles::led($grace)[0]['id'])['level'] === '');
ck('apply: the members are active, so the journey step counts', (Circles::mine($as[11])['my_status'] ?? '') === 'active' && (Circles::mine($e1)['my_status'] ?? '') === 'active');
ck('apply: every Lead below the top is held', Circles::heldFromAbove($bisi) && Circles::heldFromAbove($old) && Circles::heldFromAbove($chika));
$tree = CircleNetwork::tree('org');
ck('apply: the network counts three generations under one root', count($tree['roots']) === 1 && count($tree['generations']) === 3);
ck('apply: run again, nothing more to form', Circles::formApply('org', 'office@av.test', $me)['placed'] === 0);
ck('apply: only the staff member still waits', array_column(Circles::formPlan('org', $me)['waiting'], 'id') === [$me]);

/* A Lead's own circle is their circle */
ck('journey: the top Lead, in no circle but leading one, has the accountability step', !Circles::placeOf($grace) && !empty(MemberJourney::done($grace)['accountability']));
ck('journey: a member with no circle and leading none does not', empty(MemberJourney::done($ext)['accountability']));

/* Never under someone you lead */
$db->prepare("UPDATE mentor_profiles SET approval = 'pending' WHERE user_id IN (?, ?)")->execute([$bola, $same]);
Circles::leave($bisi, 'test');
$y = $user(978, 'Member Y', 'A'); Circles::staffPlace($y, (int) Circles::led($grace)[0]['id'], 'test');
$bisiC = (int) Circles::led($bisi)[0]['id'];
Circles::leave($as[11], 'test');
$kemi = $lead(980, 'Kemi Line', 'A'); Circles::staffPlace($kemi, $bisiC, 'test');
$plan = Circles::formPlan('org', $me);
$circ = static fn(int $lid) => array_values(array_filter($plan['circles'], static fn($c) => $c['lead_id'] === $lid))[0] ?? [];
ck('line: a free mentor under a Lead never leads that Lead', $circ($kemi) !== [] && !in_array($bisi, $ids($circ($kemi)), true) && $ids($circ($kemi)) === [$as[11]]);
ck('line: that Lead waits, with the reason', str_contains($why($bisi), 'sits under them'));
$db->prepare("UPDATE mentor_profiles SET approval = 'pending' WHERE user_id = ?")->execute([$kemi]);
$plan = Circles::formPlan('org', $me);
ck('line: a member waiting with nobody free is told so', str_contains($why($as[11]), 'No approved mentor is free'));

/* Joining and placing by level */
$dee = $lead(983, 'Dee Lead', 'D');
$bc = Circles::open($dee, ['name' => 'For B', 'level' => 'B']);
$o0 = $user(981, 'Member O', 'O'); $z = $user(982, 'Member Z', 'O');
ck('join: a member two levels below finds a circle for B, and may ask', in_array((int) $bc['id'], array_column(Circles::findFor($o0), 'id'), true)
    && !in_array((int) $bc['id'], array_column(Circles::othersFor($o0), 'id'), true));
$hi = $user(984, 'Member High', 'C');
ck('join: a member above it neither finds it nor may ask', !in_array((int) $bc['id'], array_column(Circles::findFor($hi), 'id'), true)
    && !Circles::ask($hi, (int) $bc['id'], '')['ok'] && !empty(Circles::ask($z, (int) $bc['id'], 'hello')['ok']));
Circles::leave($z, 'test');
ck('place: staff can place a member two levels below a circle\'s level', !empty(Circles::staffPlace($o0, (int) $bc['id'], 'test')['ok']));
ck('place: never above it', !Circles::staffPlace($e1, (int) $bc['id'], 'test')['ok']);
AvRules::save(['circles.reach_below' => '0'], 'test');
ck('place: with the rule at 0, a level below is refused', !Circles::staffPlace($z, (int) $bc['id'], 'test')['ok']);
AvRules::save(['circles.reach_below' => '2'], 'test');
Levels::set($e1, 'F', 'test');
ck('promotion: a place in a circle for every level is never outgrown', !Circles::endOutgrownPlace($e1, 'test') && (Circles::placeOf($e1)['status'] ?? '') === 'active');
Levels::set($o0, 'E', 'test');
ck('promotion: a place in a circle for a level below is still ended', Circles::endOutgrownPlace($o0, 'test'));

/* The Studio */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('studio: forming is management-only, CSRF-checked and audited', (bool) preg_match("~managementOnly = \[.*'circles_form_plan', 'circles_form',.*?\];~s", $api)
    && (bool) preg_match("~\\\$writing = in_array\(\\\$action, \[[^\]]*'circles_form',~s", $api) && str_contains($api, "AdminAudit::log('mentorship', 'circles_form'"));
