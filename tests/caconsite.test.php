<?php
/**
 * tests/caconsite.test.php — only the people at CACENTRE day to day get CACENTRE work (ADR 0087).
 *
 *   • Staff set a member on site, not on site, or leave it to the gate.
 *   • The gate counts: enough days through CACENTRE's gate in two weeks is on site.
 *   • Staff "not on site" beats the gate; staff "on site" needs no gate.
 *   • Never one's own record; unknown modes and members refused; every change audited.
 *   • A CACENTRE goal's steps: never given to, taken by or shown to anybody else;
 *     the goal's owner always may. Afrovanguard goals: anybody.
 *   • The portal's CACENTRE panels and endpoints ask first.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$pdo = Database::pdo();
CacOnsite::ensure();
GateAttendance::ensure();
GoalPlanner::ensure();
CacGoals::ensure();
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $who, string $role = 'member') use ($pdo, $sfx): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at) VALUES (?,?,'x',?,'active',?)")
        ->execute(["$who $sfx", strtolower($who) . ".$sfx@afrovanguard.org.ng", $role, gmdate('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
};
$staff = $mk('Stella', 'admin');
$ada   = $mk('Ada');      // staff mark her on site
$bayo  = $mk('Bayo');     // the gate sees him
$chi   = $mk('Chi');      // nowhere near CACENTRE
$owner = $mk('Olu', 'coordinator');   // owns the CACENTRE goal
$now = time();

/* ── the class ─────────────────────────────────────────────────────────── */
ck('onsite: nobody is on site by default', !CacOnsite::is($ada) && !CacOnsite::is($chi));
$r = CacOnsite::set($ada, 'on', 'Front desk', "stella.$sfx@afrovanguard.org.ng", $staff);
ck('onsite: staff mark a member on site', $r['ok'] && CacOnsite::is($ada) && $r['state']['why'] === 'staff' && $r['state']['note'] === 'Front desk');
$r = CacOnsite::set($staff, 'on', '', "stella.$sfx@afrovanguard.org.ng", $staff);
ck('onsite: never their own record', !$r['ok'] && $r['code'] === 'own_record' && !CacOnsite::is($staff));
ck('onsite: a mode that is not one of the three is refused', !CacOnsite::set($chi, 'sometimes', '', 'x', $staff)['ok'] && !CacOnsite::is($chi));
ck('onsite: an unknown member is refused', CacOnsite::set(99999999, 'on', '', 'x', $staff)['code'] === 'not_found');
$a = $pdo->prepare("SELECT COUNT(*) FROM lms_audit WHERE action = 'cac_onsite_set' AND target = ?");
$a->execute(['user:' . $ada]);
ck('onsite: the change is audited', (int) $a->fetchColumn() === 1);

$need = CacOnsite::gateDays();
$ins = $pdo->prepare("INSERT INTO gate_attendance (member_id, day, status, created_at) VALUES (?,?,?,?)");
for ($i = 0; $i < max(1, $need) - 1; $i++) $ins->execute([$bayo, gmdate('Y-m-d', $now - $i * 86400), 'present', gmdate('Y-m-d H:i:s')]);
CacOnsite::forget();
ck('onsite: one gate day short is not on site', $need > 1 && !CacOnsite::is($bayo));
$ins->execute([$bayo, gmdate('Y-m-d', $now - 3 * 86400), 'late', gmdate('Y-m-d H:i:s')]);
$ins->execute([$bayo, gmdate('Y-m-d', $now - 40 * 86400), 'present', gmdate('Y-m-d H:i:s')]);   // too long ago to count
$ins->execute([$chi, gmdate('Y-m-d', $now), 'absent', gmdate('Y-m-d H:i:s')]);                 // absent is not there
CacOnsite::forget();
ck('onsite: enough days through the gate in two weeks is on site', CacOnsite::is($bayo) && CacOnsite::state($bayo)['why'] === 'gate');
ck('onsite: an absence at the gate is not a day there', CacOnsite::gateCount($chi) === 0);
CacOnsite::set($bayo, 'off', 'Visits only', 'x', $staff);
ck('onsite: staff "not on site" beats the gate', !CacOnsite::is($bayo));
CacOnsite::set($bayo, 'auto', '', 'x', $staff);
ck('onsite: back to the gate', CacOnsite::is($bayo));
AvRules::save(['tasks.cac_onsite_gate_days' => '0'], 'test');
CacOnsite::forget();
ck('onsite: with the gate route off, only staff decide', !CacOnsite::is($bayo) && CacOnsite::is($ada));
AvRules::reset('tasks.cac_onsite_gate_days', 'test');
CacOnsite::forget();
$names = array_column(CacOnsite::roster(), 'id');
ck('onsite: the Studio roster lists the class', in_array($ada, $names, true) && in_array($bayo, $names, true) && !in_array($chi, $names, true));

/* ── CACENTRE goal steps go only to the class ─────────────────────────── */
$cg = Goals::create($owner, "CACENTRE intake drive $sfx", '40 new learners');
$pdo->prepare('UPDATE team_goals SET cac_goal_id = ? WHERE id = ?')->execute([900000 + random_int(1, 99999), $cg]);
$ag = Goals::create($owner, "Afrovanguard newsletter $sfx");
CacOnsite::forget();
ck('work: an Afrovanguard goal is anybody\'s', CacOnsite::mayWork($chi, $ag));
ck('work: a CACENTRE goal is the on-site class\'s and its owner\'s', CacOnsite::mayWork($ada, $cg) && CacOnsite::mayWork($owner, $cg) && !CacOnsite::mayWork($chi, $cg));

$id = Collab::addTask($owner, 'Call the parents on the intake list', $chi, '', 'normal', $cg, '', 'person', true);
ck('work: a CACENTRE step is not given to somebody off site, and says why', $id === 0 && str_contains(Collab::$lastError, 'CACENTRE'));
ck('work: …but is given to somebody on site', Collab::addTask($owner, 'Call the parents on the intake list', $ada, '', 'normal', $cg, '', 'person', true) > 0);
ck('work: an Afrovanguard step still goes to anybody', Collab::addTask($owner, 'Draft the newsletter opening', $chi, '', 'normal', $ag, '', 'person', true) > 0);

$pool = Collab::addPoolTask($owner, 'Print the intake forms for Monday', '', 'normal', $cg);
ck('work: a CACENTRE pool step is not shown to somebody off site', !in_array($pool, array_column(Collab::poolTasks(200, $chi), 'id'), true)
   && in_array($pool, array_column(Collab::poolTasks(200, $ada), 'id'), true));
ck('work: …nor taken by them', Collab::claimTask($chi, $pool) === null && str_contains(Collab::$lastError, 'CACENTRE'));
ck('work: …nor handed to them from the pool', Collab::assignTask($owner, $pool, $chi, true) === null && str_contains(Collab::$lastError, 'CACENTRE'));
ck('work: somebody on site takes it', Collab::claimTask($ada, $pool) !== null);

TaskMatch::forget();
$others = array_values(array_diff(array_map('intval', array_keys(TaskMatch::profiles())), [$chi]));
ck('work: the matcher never offers somebody off site for a CACENTRE step', array_column(TaskMatch::shortlist('Print the intake forms', 50, '', $others, ['goal_id' => $cg]), 'id') === []);
ck('work: …and offers them for an Afrovanguard step', array_column(TaskMatch::shortlist('Print the intake forms', 50, '', $others, ['goal_id' => $ag]), 'id') === [$chi]);

/* ── the portal asks first ─────────────────────────────────────────────── */
$todo = (string) file_get_contents(AV_ROOT . '/lib/Todo.php');
$col  = (string) file_get_contents(AV_ROOT . '/portal/collab.php');
$idx  = (string) file_get_contents(AV_ROOT . '/portal/index.php');
$tv   = (string) file_get_contents(AV_ROOT . '/portal/views/tasks.php');
$api  = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('portal: the to-do pop-up shows CACENTRE tasks and the week only on site', str_contains($todo, 'if ($onsite && class_exists(\'CacTasks\'))') && str_contains($todo, 'if ($onsite && class_exists(\'CacWeek\')'));
ck('portal: the Tasks page reads CACENTRE tasks only on site', str_contains($idx, "class_exists('CacTasks') && (!class_exists('CacOnsite') || CacOnsite::is((int) \$u['id']))"));
ck('portal: the week panel is drawn only on site', str_contains($tv, "CacWeek::ready() && (!class_exists('CacOnsite') || CacOnsite::is((int) \$u['id']))"));
foreach (['gs_fit', 'gs_do', 'cac_count', 'cac_update'] as $c) {
    ck("portal: $c asks first", (bool) preg_match("~case '$c':\\s*\\\$cacGuard\\(\\);~", $col));
}
ck('portal: the Goalspace and the week answer "off" to somebody off site', str_contains($col, "if (class_exists('CacOnsite') && !CacOnsite::is(\$uid)) json_out(['ok' => true, 'enabled' => false")
   && str_contains($col, "if (!\$onsite) json_out(['ok' => false, 'linked' => false"));
ck('portal: the pool shown is the viewer\'s', substr_count($col, 'Collab::poolTasks(60, $uid)') === 2);
ck('studio: setting it is management-only, and its own-record refusal is a 403', (bool) preg_match("~managementOnly = \\[.*'member_onsite_set'~s", $api) && str_contains($api, "(\$r['code'] ?? '') === 'own_record' ? 403"));

$pdo->prepare('DELETE FROM collab_tasks WHERE goal_id IN (?, ?)')->execute([$cg, $ag]);
$pdo->prepare('DELETE FROM team_goals WHERE id IN (?, ?)')->execute([$cg, $ag]);
$pdo->prepare('DELETE FROM gate_attendance WHERE member_id IN (?, ?)')->execute([$bayo, $chi]);
$pdo->prepare('DELETE FROM member_cac_onsite WHERE user_id IN (?, ?, ?)')->execute([$ada, $bayo, $chi]);
CacOnsite::forget();
TaskMatch::forget();
