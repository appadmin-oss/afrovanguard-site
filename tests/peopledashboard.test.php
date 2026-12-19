<?php
/**
 * tests/peopledashboard.test.php — the two dashboards (lib/PeopleDashboard.php, framework §16, ADR 0064).
 *
 *   A  "My Afrovanguard": ten tiles, the member's own, each linking into the portal
 *   B  tiles follow the records: goals, tasks, cycles, roles
 *   C  the institution's view: counts that move with the records
 *   D  counts only: never a name, a goal or a task title
 *   E  wiring: the Today view, the Studio section, management-only access
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$db = Database::pdo();
Cycles::ensure(); Aspirations::ensure(); Appointments::ensure(); Collab::myTasks(0, 1); Notifications::ensure();
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $name) use ($db, $sfx): int {
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, email_verified) VALUES (?,?,'x','member','active',1)")
        ->execute([$name . ' ' . $sfx, strtolower(str_replace(' ', '.', $name)) . ".$sfx@example.org"]);
    return (int) $db->lastInsertId();
};
$tile = static function (int $uid, string $key): array {
    foreach (PeopleDashboard::member($uid) as $t) if ($t['key'] === $key) return $t;
    return [];
};
$ada = $mk('Ada Dash'); $giver = $mk('Giver Dash');

/* ── A: ten tiles ─────────────────────────────────────────────────────── */
$tiles = PeopleDashboard::member($ada);
ck('A: ten tiles', count($tiles) === 10);
ck('A: the framework\'s ten, in order', array_column($tiles, 'key') === ['profile', 'goals', 'cycles', 'roles', 'tasks', 'achievements', 'learning', 'opportunities', 'alignment', 'updates']);
$sections = array_keys(PortalNav::SECTIONS);
ck('A: every tile links to a portal section', !array_filter($tiles, static fn($t) => !in_array(ltrim($t['href'], '#'), $sections, true)));
ck('A: every tile has a label, a value and a hint', !array_filter($tiles, static fn($t) => $t['label'] === '' || $t['value'] === '' || $t['hint'] === ''));

/* ── B: tiles follow the records ─────────────────────────────────────── */
ck('B: no goals yet: zero, and it asks for attention', $tile($ada, 'goals')['value'] === '0' && $tile($ada, 'goals')['attention'] === true);
$g1 = Aspirations::add($ada, ['text' => "Private goal words $sfx", 'category' => 'career']);
ck('B: a goal set: one, and no longer flagged', $tile($ada, 'goals')['value'] === '1' && $tile($ada, 'goals')['attention'] === false);
ck('B: the goals tile never shows the goal\'s words', !str_contains(json_encode(PeopleDashboard::member($ada)), "Private goal words $sfx"));

$g2 = Aspirations::add($ada, ['text' => "Second goal $sfx", 'category' => 'career']);
$gid = (int) ($g2['id'] ?? $g2['aspiration']['id'] ?? 0);
$u = Aspirations::review($ada, $gid, 'Done and dusted this quarter.', 'achieved');
$tg = $tile($ada, 'goals');
ck('B: an achieved goal leaves the open count and shows as achieved', ($u['ok'] ?? false) && $tg['value'] === '1' && str_starts_with($tg['hint'], '1 achieved'));

ck('B: no tasks: nothing outstanding, nothing flagged', $tile($ada, 'tasks')['value'] === '0' && !$tile($ada, 'tasks')['attention']);
$past = gmdate('Y-m-d', strtotime(TaskReport::today() . ' 12:00 UTC') - 3 * 86400);
$late = Collab::addTask($giver, "Overdue errand $sfx", $ada, $past, mayAllocate: true);
Collab::acceptTask($ada, $late);
$tt = $tile($ada, 'tasks');
ck('B: an overdue task counts and is flagged', $tt['value'] === '1' && $tt['attention'] === true && str_contains($tt['hint'], '1 overdue'));
$wait = Collab::addTask($giver, "Waiting errand $sfx", $ada, gmdate('Y-m-d', time() + 9 * 86400), mayAllocate: true);
ck('B: a task not yet accepted is not outstanding', $tile($ada, 'tasks')['value'] === '1');
Collab::acceptTask($ada, $wait);
ck('B: accepted, two outstanding', $tile($ada, 'tasks')['value'] === '2');

ck('B: no role yet', $tile($ada, 'roles')['value'] === '0' && $tile($ada, 'roles')['hint'] === 'No appointment yet');
$ap = Appointments::appoint(['user_id' => $ada, 'department' => 'programmes', 'title' => "Volunteer lead $sfx", 'kind' => 'volunteer', 'starts_on' => gmdate('Y-m-d')], "staff.$sfx@afrovanguard.org.ng", 0);
ck('B: an appointment shows as a role', ($ap['ok'] ?? false) && $tile($ada, 'roles')['value'] === '1');

ck('B: no cycle yet', $tile($ada, 'cycles')['value'] === '0');
$staff = $mk('Staff Dash'); $co = $mk('Coord Dash');
$cy = Cycles::create(['category' => 'career', 'purpose' => 'Grow careers together this year.', 'coordinator_id' => $co], "staff.$sfx@afrovanguard.org.ng", $staff);
$cid = (int) ($cy['cycle']['id'] ?? $cy['id'] ?? 0);
ck('B: a cycle is formed', $cid > 0);
$j = Cycles::join($ada, $cid);
ck('B: joining shows on the cycles tile', ($j['ok'] ?? false) && $tile($ada, 'cycles')['value'] === '1');

/* CACENTRE's tasks: shown apart, only to a member CACENTRE gives tasks to, never added in (ADR 0065). */
$memo = new ReflectionProperty('CacTasks', 'memo');
$memo->setValue(null, [$ada => ['ok' => true, 'tasks' => [['status' => 'open'], ['status' => 'open'], ['status' => 'done']], 'error' => '', 'url' => '']]);
$tc = $tile($ada, 'tasks');
ck('B: CACENTRE\'s open tasks are named apart, for the member who has them', str_contains($tc['hint'], '2 more at CACENTRE'));
ck('B: and never added into the portal number', $tc['value'] === '2');
ck('B: a member CACENTRE gives no tasks to sees nothing of CACENTRE', !str_contains($tile($giver, 'tasks')['hint'], 'CACENTRE'));
$memo->setValue(null, []);

/* ── C: the institution's view ───────────────────────────────────────── */
$before = PeopleDashboard::institution();
$keys = ['members', 'roles', 'cycles', 'goals', 'opportunities', 'tasks', 'training', 'volunteering', 'alignment'];
ck('C: the nine areas', array_keys($before) === $keys);
$bob = $mk('Bob Dash');
Aspirations::add($bob, ['text' => "Another private goal $sfx", 'category' => 'career']);
Collab::addTask($giver, "Late two $sfx", $bob, $past, mayAllocate: true);
Appointments::appoint(['user_id' => $bob, 'department' => 'programmes', 'title' => "Helper $sfx", 'kind' => 'volunteer', 'starts_on' => gmdate('Y-m-d')], "staff.$sfx@afrovanguard.org.ng", 0);
$inv = Cycles::inviteByGoals($cid, "staff.$sfx@afrovanguard.org.ng");
$tb = $tile($bob, 'cycles');
ck('B: an invitation is not membership, and it asks for attention', ($inv['ok'] ?? false) && $tb['value'] === '0' && $tb['attention'] === true && str_contains($tb['hint'], '1 invitation waiting'));
$after = PeopleDashboard::institution();
ck('C: a new member is counted', $after['members']['total'] === $before['members']['total'] + 1 && $after['members']['new_30'] === $before['members']['new_30'] + 1);
ck('C: a new goal-setter is counted', $after['goals']['members'] === $before['goals']['members'] + 1);
ck('C: a goal is counted by area', $after['goals']['by_category']['career'] === $before['goals']['by_category']['career'] + 1);
ck('C: an open task and an overdue one are counted', $after['tasks']['open'] === $before['tasks']['open'] + 1 && $after['tasks']['overdue'] === $before['tasks']['overdue'] + 1);
ck('C: the on-time rate is a percentage', $after['tasks']['on_time_rate'] >= 0 && $after['tasks']['on_time_rate'] <= 100);
ck('C: a role is counted by department', $after['roles']['by_department']['programmes'] === $before['roles']['by_department']['programmes'] + 1 && $after['roles']['people'] === $before['roles']['people'] + 1);
ck('C: vacant directory roles never exceed the catalogue', $after['roles']['vacant_roles'] <= $after['roles']['catalogue'] && $after['roles']['catalogue'] === count(RoleDirectory::ROLES));
ck('C: the open cycle is counted with its members', $after['cycles']['open'] >= 1 && $after['cycles']['members'] >= 1);

/* ── D: counts only ──────────────────────────────────────────────────── */
$json = json_encode($after);
ck('D: no member name', !str_contains($json, "Bob Dash $sfx") && !str_contains($json, "Ada Dash $sfx"));
ck('D: no goal words', !str_contains($json, 'private goal'));
ck('D: no task title', !str_contains($json, "Late two $sfx") && !str_contains($json, "Overdue errand $sfx"));
ck('D: no email', !str_contains($json, '@'));
ck('D: no role title', !str_contains($json, "Helper $sfx"));
ck('D: CACENTRE\'s tasks are not counted into the institution\'s', !str_contains((string) file_get_contents(AV_ROOT . '/lib/PeopleDashboard.php'), 'CacTasks::openFor($uid)) +') && str_contains((string) file_get_contents(AV_ROOT . '/admin/app.js'), 'they span several organisations'));
ck('D: COI is counted: circles, circles in cycles, Vanguards placed, and areas needing a cycle', isset($after['cycles']['circles'], $after['cycles']['circles_in_cycles'], $after['cycles']['vanguards_placed'], $after['cycles']['needed']));

/* ── E: wiring ───────────────────────────────────────────────────────── */
$root = dirname(__DIR__);
$today = (string) file_get_contents("$root/portal/views/today.php");
ck('E: Today shows My Afrovanguard from PeopleDashboard::member', str_contains($today, 'PeopleDashboard::member(') && str_contains($today, 'My Afrovanguard'));
ck('E: a tile links only where the section is visible', str_contains($today, 'PortalNav::visible('));
$api = (string) file_get_contents("$root/admin/api.php");
ck('E: people_dashboard is management-only', (bool) preg_match("~managementOnly = \\[[^;]*'people_dashboard'~s", $api));
ck('E: the action returns the institution view', (bool) preg_match("/case 'people_dashboard':[^;]*PeopleDashboard::institution\(\)/", $api));
require_once AV_ROOT . '/lib/StudioSections.php';
$ids = array_column(StudioSections::all(), 'id');
ck('E: the Studio section is listed', in_array('peopledash', $ids, true));
$js = (string) file_get_contents("$root/admin/app.js");
ck('E: the Studio loads it', str_contains($js, "api('people_dashboard')") && str_contains($js, "which === 'peopledash'"));
ck('E: the view exists', str_contains((string) file_get_contents("$root/admin/index.php"), 'id="peopledashView"'));

/* clean up */
$db->prepare('DELETE FROM collab_tasks WHERE creator_id = ?')->execute([$giver]);
