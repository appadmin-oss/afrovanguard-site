<?php
/**
 * tests/projectcalendar.test.php — projects on the calendar (lib/ProjectCalendar.php, ADR 0074).
 *
 * Pinned: a member or volunteer sees every live project with a start date; a visitor or a
 * signed-in non-member sees a project only once its record is published or management
 * staff announced its dates; announcing shows title, initiative, dates and place only;
 * staff never announce a project they are on; an archived project leaves the calendar;
 * every change is audited; the calendar draws a project as a band with its first and last
 * day in the agenda, and the Studio action is management-only and refuses own-record first.
 */
declare(strict_types=1);

$pdo = Database::pdo();
WorkProjects::ensure();
PublicProjects::ensure();
ProjectCalendar::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
MemberVerification::ensure();
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $who, string $role) use ($pdo, $sfx): array {
    $email = strtolower($who) . ".pc.$sfx@example.org";
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, role, created_at) VALUES (?,?,'','active',?,?)")
        ->execute(["$who $sfx", $email, $role, gmdate('Y-m-d H:i:s')]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare('DELETE FROM member_profiles WHERE user_id = ?')->execute([$id]);
    MemberVerification::forget($id);
    return $pdo->query('SELECT * FROM lms_users WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
};
$lead  = $mk('Lead', 'member');
$other = $mk('Other', 'member');
$guest = $mk('Guest', 'student');
ck('projectcalendar: fixtures: a member may see projects, a learner may not', WorkProjects::allowed($lead) && WorkProjects::allowed($other) && !WorkProjects::allowed($guest));
$staff = "staff.pc.$sfx@example.org";
$audits = static function (string $action, int $pid) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?');
    $st->execute([$action, 'project:' . $pid]);
    return (int) $st->fetchColumn();
};
$sts = 0;
foreach (WorkProjects::parents() as $id0 => $name) if (stripos((string) $name, 'Street') !== false) $sts = (int) $id0;

$mkP = static function (string $title, string $from, string $to) use ($pdo, $lead, $sts): int {
    return (int) (WorkProjects::create($pdo, (int) $lead['id'], ['title' => $title, 'parent_id' => $sts, 'starts_on' => $from, 'ends_on' => $to, 'location' => 'Ikotun'])['id'] ?? 0);
};
$up   = $mkP("LCASP 2091 $sfx", '2091-03-10', '2091-04-20');
$open = $mkP("Reading drive $sfx", '2091-03-15', '');
$none = $mkP("Undated $sfx", '', '');
ck('projectcalendar: fixtures: three projects', $up > 0 && $open > 0 && $none > 0);

$ids = static fn(array $rows): array => array_column($rows, 'id');
$see = static fn(?array $u): array => ProjectCalendar::forRange($pdo, '2091-03-01', '2091-04-30', $u);

/* ── Who sees what ── */
ck('projectcalendar: a member sees every live project with a start date, not one without', in_array($up, $ids($see($other)), true) && in_array($open, $ids($see($other)), true) && !in_array($none, $ids($see($other)), true));
ck('projectcalendar: …marked as for members, linking to the portal', ($r = array_values(array_filter($see($other), static fn($x) => $x['id'] === $up))[0]) && $r['audience'] === 'members' && $r['url'] === '/portal/#projects');
ck('projectcalendar: a visitor sees none of them before they are public', !array_intersect([$up, $open], $ids($see(null))));
ck('projectcalendar: nor does a signed-in learner who may not open projects', !array_intersect([$up, $open], $ids($see($guest))));

/* ── Announcing ── */
$r = ProjectCalendar::show($pdo, $up, true, (string) $lead['email']);
ck('projectcalendar: somebody on the project never announces it (own_record)', !$r['ok'] && $r['code'] === 'own_record' && !ProjectCalendar::isShown($pdo, $up));
$r = ProjectCalendar::show($pdo, $none, true, $staff);
ck('projectcalendar: a project with no start date cannot be announced', !$r['ok'] && $r['code'] === 'invalid' && str_contains($r['error'], 'start date'));
$r = ProjectCalendar::show($pdo, 999999999, true, $staff);
ck('projectcalendar: nor one that does not exist', !$r['ok'] && $r['code'] === 'not_found');
$r = ProjectCalendar::show($pdo, $up, true, $staff);
ck('projectcalendar: staff announce it', $r['ok'] && $r['shown'] === true && ProjectCalendar::isShown($pdo, $up) && $audits('project_calendar_show', $up) === 1);
ck('projectcalendar: announcing twice changes nothing and logs nothing', ProjectCalendar::show($pdo, $up, true, $staff)['unchanged'] === true && $audits('project_calendar_show', $up) === 1);
$pub = array_values(array_filter($see(null), static fn($x) => $x['id'] === $up));
ck('projectcalendar: now everyone sees it, as public', count($pub) === 1 && $pub[0]['audience'] === 'public' && $pub[0]['starts_on'] === '2091-03-10' && $pub[0]['ends_on'] === '2091-04-20');
ck('projectcalendar: …with its title, initiative, dates and place only', array_keys($pub[0]) === ['id', 'title', 'initiative', 'starts_on', 'ends_on', 'location', 'url', 'audience']
   && str_contains($pub[0]['initiative'], 'Street') && $pub[0]['location'] === 'Ikotun');
ck('projectcalendar: …linking a visitor to its initiative, never the portal or an unpublished record', $pub[0]['url'] !== '/portal/#projects' && !str_contains($pub[0]['url'], '/projects/record/'));
ck('projectcalendar: a member sees it as public too', array_values(array_filter($see($other), static fn($x) => $x['id'] === $up))[0]['audience'] === 'public');
ck('projectcalendar: the other project is still members only', !in_array($open, $ids($see(null)), true));

$pdo->prepare("INSERT INTO work_project_public (project_id, state, decided_by, decided_at) VALUES (?, 'published', ?, ?)")->execute([$open, $staff, gmdate('Y-m-d H:i:s')]);
$rec = array_values(array_filter($see(null), static fn($x) => $x['id'] === $open));
ck('projectcalendar: a project with a published record is public without being announced, linking to its record', count($rec) === 1 && $rec[0]['audience'] === 'public'
   && $rec[0]['url'] === PublicProjects::url($open, "Reading drive $sfx"));
$pdo->prepare('DELETE FROM work_project_public WHERE project_id = ?')->execute([$open]);

/* ── Ranges ── */
ck('projectcalendar: a project shows in a month it runs through', in_array($up, $ids(ProjectCalendar::forRange($pdo, '2091-04-01', '2091-04-05', null)), true));
ck('projectcalendar: not after it ends, nor before it starts', !in_array($up, $ids(ProjectCalendar::forRange($pdo, '2091-04-21', '2091-05-31', null)), true)
   && !in_array($up, $ids(ProjectCalendar::forRange($pdo, '2091-02-01', '2091-03-09', null)), true));
ck('projectcalendar: one with no end touches only its first day', in_array($open, $ids(ProjectCalendar::forRange($pdo, '2091-03-15', '2091-03-15', $other)), true)
   && !in_array($open, $ids(ProjectCalendar::forRange($pdo, '2091-03-16', '2091-04-30', $other)), true));

/* ── The month ── */
$m = EventsCalendar::month(null, '2091-03', strtotime('2091-03-01 12:00:00'));
$days = []; foreach (array_merge(...$m['weeks']) as $c) $days[$c['date']] = $c;
$proj = []; foreach ($m['bands'] as $w => $bs) foreach ($bs as $b) if ($b['kind'] === 'project' && $b['title'] === "LCASP 2091 $sfx") $proj[$w] = $b;
ck('projectcalendar: the month draws it as a band across each week it runs', count($proj) >= 4 && reset($proj)['starts'] === true && reset($proj)['from'] === 5 && end($proj)['ends'] === false);
$titles = static fn(string $d): array => array_column(array_filter($days[$d]['events'] ?? [], static fn($x) => $x['source'] === 'project'), 'title');
ck('projectcalendar: its first day is in the agenda, not repeated in the grid', in_array("LCASP 2091 $sfx starts", $titles('2091-03-10'), true)
   && array_values(array_filter($days['2091-03-10']['events'], static fn($x) => $x['source'] === 'project'))[0]['grid'] === false && $titles('2091-03-20') === []);
ck('projectcalendar: the month lists it under the programme line', in_array("LCASP 2091 $sfx", array_column($m['projects'], 'title'), true) && !in_array("Reading drive $sfx", array_column($m['projects'], 'title'), true));
$apr = EventsCalendar::month(null, '2091-04', strtotime('2091-04-01 12:00:00'));
$aprDays = []; foreach (array_merge(...$apr['weeks']) as $c) $aprDays[$c['date']] = $c;
ck('projectcalendar: its last day is in the next month\'s agenda', in_array("LCASP 2091 $sfx ends", array_column($aprDays['2091-04-20']['events'], 'title'), true));
$mm = EventsCalendar::month($other, '2091-03', strtotime('2091-03-01 12:00:00'));
$mmDays = []; foreach (array_merge(...$mm['weeks']) as $c) $mmDays[$c['date']] = $c;
$rd = array_values(array_filter($mmDays['2091-03-15']['events'], static fn($x) => $x['title'] === "Reading drive $sfx starts"));
ck('projectcalendar: a member sees an open-ended project marked on its first day, as members only', count($rd) === 1 && $rd[0]['audience'] === 'members' && ($rd[0]['grid'] ?? true) === true);

/* ── Taking it off, archiving ── */
$r = ProjectCalendar::show($pdo, $up, false, (string) $lead['email']);
ck('projectcalendar: somebody on it cannot take it off either', !$r['ok'] && $r['code'] === 'own_record' && ProjectCalendar::isShown($pdo, $up));
$r = ProjectCalendar::show($pdo, $up, false, $staff);
ck('projectcalendar: staff take it off, audited', $r['ok'] && !ProjectCalendar::isShown($pdo, $up) && !in_array($up, $ids($see(null)), true) && $audits('project_calendar_hide', $up) === 1);
ProjectCalendar::show($pdo, $up, true, $staff);
$pdo->prepare("UPDATE work_projects SET status = 'archived' WHERE id = ?")->execute([$up]);
ck('projectcalendar: an archived project leaves the calendar, announced or not', !in_array($up, $ids($see(null)), true) && !in_array($up, $ids($see($other)), true));
$r = ProjectCalendar::show($pdo, $up, false, $staff);
$r2 = ProjectCalendar::show($pdo, $up, true, $staff);
ck('projectcalendar: and cannot be announced again', $r['ok'] && !$r2['ok'] && $r2['code'] === 'invalid');

/* ── The Studio ── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
preg_match('/\$managementOnly = \[(.*?)\];/s', $api, $mo);
ck('projectcalendar: project_calendar is management-only in the Studio', str_contains($mo[1] ?? '', "'project_calendar'"));
$case = substr($api, (int) strpos($api, "case 'project_calendar':"), 900);
ck('projectcalendar: the Studio refuses own-record before announcing, and only on POST', strpos($case, "\$method !== 'POST'") !== false
   && strpos($case, 'PublicProjects::ownBlocks(') !== false && strpos($case, 'PublicProjects::ownBlocks(') < strpos($case, 'ProjectCalendar::show('));
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('projectcalendar: the Studio button says what it does, and asks first', str_contains($js, '>Show dates on calendar</button>') && str_contains($js, '>Take off calendar</button>')
   && str_contains($js, "post('project_calendar'") && str_contains($js, 'Its people, summary and evidence stay private'));
$q = array_values(array_filter(PublicProjects::queue($pdo, 'draft'), static fn($x) => $x['id'] === $open));
ck('projectcalendar: the Studio list carries the dates and whether it is announced', count($q) === 1 && $q[0]['starts_on'] === '2091-03-15' && $q[0]['on_calendar'] === false);

$page = (string) file_get_contents(AV_ROOT . '/events/calendar.php');
ck('projectcalendar: the page has a Project key, project bands and the projects line', str_contains($page, 'avcal-key--proj') && str_contains($page, "\$b['kind'] === 'project'") && str_contains($page, 'id="avcal-projects"'));
ck('projectcalendar: at most three projects a week in the grid, the rest counted', str_contains($page, 'if (++$projN > 3) { $projMore++; continue; }') && str_contains($page, 'more <?= $projMore === 1'));

foreach ([$up, $open, $none] as $id) {
    foreach (['DELETE FROM work_project_calendar WHERE project_id = ?', 'DELETE FROM work_project_people WHERE project_id = ?', 'DELETE FROM work_projects WHERE id = ?'] as $sql) $pdo->prepare($sql)->execute([$id]);
}
foreach ([$lead, $other, $guest] as $u) $pdo->prepare('DELETE FROM lms_users WHERE id = ?')->execute([$u['id']]);
