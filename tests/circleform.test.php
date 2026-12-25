<?php
/**
 * tests/circleform.test.php — staff form circles for everyone waiting (Circles::formPlan / formApply, ADR 0130):
 *   · members fill open circles at their level first, then new circles;
 *   · each new circle is led by an approved mentor in the same pool, the fewest levels above, leading nothing yet;
 *   · a member picked to lead is not also placed; an unapproved mentor never leads;
 *   · with no Lead free, members wait, with the reason; the staff member doing it is never placed by their own hand;
 *   · the preview saves nothing; applying goes through open() and staffPlace(), so the journey step counts.
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);

reset_users();
$db = Database::pdo();
CircleSessions::ensure();
foreach (['circles', 'circle_members', 'circle_sessions', 'circle_move_requests', 'mentorships', 'mentor_sessions', 'mentor_profiles'] as $t) {
    try { $db->exec('DELETE FROM ' . $t); } catch (Throwable $e) {}
}
try { $db->exec('DELETE FROM member_profiles WHERE user_id BETWEEN 950 AND 999'); } catch (Throwable $e) {}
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
$old   = $lead(950, 'Dayo Old', 'B');            // already leads an open circle at A with seats, so is not free
$bisi  = $lead(951, 'Bisi Near', 'B');           // the nearest free Leads for A
$bola  = $lead(952, 'Bola Near', 'B');
$chika = $lead(955, 'Chika Far', 'C');           // free Lead for B
$open  = Circles::open($old, ['name' => 'Open Already', 'level' => 'A']);
$cOld  = (int) $open['id'];
$same  = $lead(956, 'Ade Same', 'A');            // approved, free, at the members' own level, already in a circle
Circles::staffPlace($same, $cOld, 'test');
$as = [];
foreach (range(960, 971) as $i) $as[] = $user($i, 'Member A' . $i, 'A');     // twelve at A
$b1 = $user(972, 'Member B1', 'B'); $b2 = $user(973, 'Member B2', 'B');
$e1 = $user(975, 'Member E1', 'E');                                         // nobody free above E
$me = $lead(976, 'Staff Self', 'F');                                        // the staff member doing it: an approved mentor above E
$ext = $user(977, 'Outside A', 'A', 'member', false);

$before = (int) $db->query('SELECT COUNT(*) FROM circle_members')->fetchColumn();
$plan = Circles::formPlan('org', $me);
$circ = static fn(string $lid) => array_values(array_filter($plan['circles'], static fn($c) => $c['lead_id'] === (int) $lid));
$ids  = static fn(array $c) => array_map(static fn($m) => $m['id'], $c['members'] ?? []);
$why  = static function (int $id) use (&$plan): string { foreach ($plan['waiting'] as $w) if ($w['id'] === $id) return $w['why']; return ''; };

ck('preview: nothing is saved', (int) $db->query('SELECT COUNT(*) FROM circle_members')->fetchColumn() === $before
    && (int) $db->query("SELECT COUNT(*) FROM circles WHERE status = 'open'")->fetchColumn() === 1);
$o = $circ((string) $old)[0] ?? [];
ck('preview: the open circle at their level is filled first, up to its size', ($o['circle_id'] ?? 0) === $cOld && count($o['members']) === Circles::size() - 1);
$n = $circ((string) $bisi)[0] ?? []; $n2 = $circ((string) $bola)[0] ?? [];
ck('preview: the rest go into new circles of at most the size, each led by a free Lead one level up', ($n['circle_id'] ?? -1) === 0 && $n['level'] === 'A'
    && count($n['members']) === Circles::size() && count($n2['members'] ?? []) === 12 - (Circles::size() - 1) - Circles::size() && str_contains($n['name'], 'Bisi'));
ck('preview: never a Lead at the members\' own level, nor from the other pool', $circ((string) $same) === [] && $circ((string) $far) === []);
$placed = array_merge($ids($o), $ids($n), $ids($n2));
sort($placed);
sort($placed);
ck('preview: every member at A is placed once', $placed === $as);
$b = $circ((string) $chika)[0] ?? [];
$bm = $ids($b); sort($bm);
ck('preview: B is led from C; the B mentors picked to lead A are not placed as members', $bm === [$pend, $b1, $b2]);
ck('preview: an unapproved mentor never leads', $circ((string) $pend) === []);
ck('preview: with nobody free above, a member waits, with the reason', str_contains($why($e1), 'free to lead'));
ck('preview: the staff member doing it is neither placed nor made a Lead by their own hand', str_contains($why($me), 'somebody else') && !in_array($me, $placed, true) && $circ((string) $me) === []);
ck('preview: the other pool is left alone', !in_array($ext, $placed, true) && $why($ext) === '');

$r = Circles::formApply('org', 'office@av.test', $me);
ck('apply: two new circles for A and one for B, and fifteen placed', $r['ok'] && $r['opened'] === 3 && $r['placed'] === 15 && $r['refused'] === []);
ck('apply: the members are active, so the journey step counts', (Circles::mine($as[11])['my_status'] ?? '') === 'active' && (Circles::mine($b2)['my_status'] ?? '') === 'active');
ck('apply: the Leads now lead, and are no longer waiting', Circles::led($bisi) !== [] && Circles::led($chika) !== []
    && !in_array($bisi, array_column(Circles::unplaced('org'), 'id'), true));
ck('apply: run again, nothing more to form', Circles::formApply('org', 'office@av.test', $me)['placed'] === 0);
$left = array_column(Circles::formPlan('org', $me)['waiting'], 'id'); sort($left);
ck('apply: only those with no Lead above, and the staff member, still wait', $left === [$e1, $me]);

/* The Studio */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('studio: forming is management-only, CSRF-checked and audited', (bool) preg_match("~managementOnly = \[.*'circles_form_plan', 'circles_form',.*?\];~s", $api)
    && (bool) preg_match("~\\\$writing = in_array\(\\\$action, \[[^\]]*'circles_form',~s", $api) && str_contains($api, "AdminAudit::log('mentorship', 'circles_form'"));
