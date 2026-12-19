<?php
/**
 * tests/memberpicks.test.php — the joining step in four parts, what members pick, and the
 * goal coach (lib/MemberOnboarding.php, lib/MemberPicks.php, lib/GoalCoach.php, ADR 0086).
 *
 * Pinned: a role with authority cannot be asked for; one role request at a time, locked
 * once confirmed; the project holds for the whole session; ideas are checked and capped;
 * staff never decide their own, and a decline needs a reason; confirming appoints or
 * places; the joining step checks every part before saving anything; a goal gets dated
 * steps that point only at the free list, on days the member gives time; steps are the
 * member's own; bells go once.
 */
declare(strict_types=1);

require_once AV_ROOT . '/lib/people.php';

$pdo = Database::pdo();
av_team_ensure($pdo);
MemberSetup::ensure(); MemberPicks::ensure(); GoalCoach::ensure(); VolunteerProjects::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $who) use ($pdo, $sfx): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, created_at) VALUES (?,?,'','active',?)")->execute(["$who Pick $sfx", strtolower($who) . ".$sfx@example.org", gmdate('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
};
$uid = $mk('Ada'); $staff = $mk('Staff'); $other = $mk('Bola');
$pdo->prepare("INSERT INTO vol_projects (slug, name, source, active, created_at) VALUES (?,?, 'site', 1, ?)")->execute(["pk-$sfx", "Pick Project $sfx", gmdate('Y-m-d H:i:s')]);
$pid = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO vol_projects (slug, name, source, active, created_at) VALUES (?,?, 'site', 1, ?)")->execute(["pk2-$sfx", "Other Project $sfx", gmdate('Y-m-d H:i:s')]);
$pid2 = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO vol_projects (slug, name, source, active, created_at) VALUES (?,?, 'ngg', 1, ?)")->execute(["pk3-$sfx", "NGG-ish $sfx", gmdate('Y-m-d H:i:s')]);
$pidNgg = (int) $pdo->lastInsertId();

/* ── Roles ── */
$lead = null; $vol = null;
foreach (RoleDirectory::all() as $r) { if ($r['authority'] && !$lead) $lead = $r['key']; if (!$r['authority'] && !$vol) $vol = $r['key']; }
ck('roles: only roles without authority are offered', !array_filter(MemberPicks::roleChoices(), static fn($r) => $r['authority']) && count(MemberPicks::roleChoices()) > 10);
ck('roles: a role with authority is refused', !MemberPicks::pickRole($uid, $lead)['ok']);
ck('roles: a role not in the directory is refused', !MemberPicks::pickRole($uid, 'no_such_role_' . $sfx)['ok']);
$r = MemberPicks::pickRole($uid, $vol);
ck('roles: a member asks for a role, and it waits', $r['ok'] && $r['role']['status'] === 'pending');
$keys = array_column(MemberPicks::roleChoices(), 'key');
$vol2 = $keys[1];
$r2 = MemberPicks::pickRole($uid, $vol2);
$n = $pdo->prepare("SELECT COUNT(*) FROM member_role_picks WHERE user_id = ? AND status IN ('pending','confirmed')"); $n->execute([$uid]);
ck('roles: changing a waiting request keeps one request', $r2['ok'] && $r2['role']['role_key'] === $vol2 && (int) $n->fetchColumn() === 1);

/* ── Projects ── */
ck('projects: NGG\'s are not offered', !in_array($pidNgg, array_column(MemberPicks::projectChoices(), 'id'), true) && !MemberPicks::pickProject($uid, $pidNgg)['ok']);
$p = MemberPicks::pickProject($uid, $pid);
ck('projects: a member picks one for the session', $p['ok'] && $p['project']['project_id'] === $pid && $p['project']['session_key'] !== '');
$p2 = MemberPicks::pickProject($uid, $pid2);
ck('projects: it holds until the session ends', !$p2['ok'] && $p2['code'] === 'locked' && str_contains($p2['error'], 'until'));
ck('projects: picking the same one again is fine', MemberPicks::pickProject($uid, $pid)['ok']);

/* ── Ideas ── */
ck('ideas: too short is refused', !MemberPicks::proposeIdea($uid, ['title' => 'Hi', 'summary' => 'short'])['ok']);
$idea = ['title' => 'Reading club for Ayobo', 'summary' => 'A weekly reading hour for children at the Ayobo centre, run by volunteers.'];
$i1 = MemberPicks::proposeIdea($uid, $idea);
MemberPicks::proposeIdea($uid, $idea); MemberPicks::proposeIdea($uid, $idea);
ck('ideas: at most ' . MemberPicks::IDEA_OPEN . ' waiting', $i1['ok'] && !MemberPicks::proposeIdea($uid, $idea)['ok']);

/* ── Staff decide ── */
$q = MemberPicks::queue();
$roleRow = array_values(array_filter($q['roles'], static fn($x) => $x['member']['email'] === "ada.$sfx@example.org"))[0] ?? null;
$projRow = array_values(array_filter($q['projects'], static fn($x) => $x['member']['email'] === "ada.$sfx@example.org"))[0] ?? null;
ck('queue: staff see the waiting role and project, with who asked', $roleRow && $projRow);
$own = MemberPicks::decide('role', $roleRow['id'], true, '', 'staff@example.org', $uid);
ck('decide: nobody decides their own request', !$own['ok'] && $own['code'] === 'own_record');
$ownIdea = MemberPicks::decide('idea', (int) $i1['id'], true, '', 'ada@example.org', $uid);
ck('decide: …an idea included, where nothing else would stop it', !$ownIdea['ok'] && $ownIdea['code'] === 'own_record');
ck('decide: a decline needs a reason', !MemberPicks::decide('role', $roleRow['id'], false, 'no', 'staff@example.org', $staff)['ok']);
ck('decide: an unknown kind is refused', !MemberPicks::decide('cake', $roleRow['id'], true, '', 'staff@example.org', $staff)['ok']);
ck('decide: confirming a project needs a type from the list', !MemberPicks::decide('project', $projRow['id'], true, '', 'staff@example.org', $staff, 'astronaut')['ok']);
$ok = MemberPicks::decide('role', $roleRow['id'], true, '', 'staff@example.org', $staff);
$ap = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE user_id = ? AND role_key = ?"); $ap->execute([$uid, $vol2]);
ck('decide: confirming a role appoints them to it', $ok['ok'] && $ok['status'] === 'confirmed' && (int) $ap->fetchColumn() >= 1);
ck('decide: it cannot be decided twice', !MemberPicks::decide('role', $roleRow['id'], false, 'changed my mind', 'staff@example.org', $staff)['ok']);
ck('roles: a confirmed role is locked for the member', MemberPicks::pickRole($uid, $vol)['code'] === 'locked');
$okp = MemberPicks::decide('project', $projRow['id'], true, '', 'staff@example.org', $staff, 'general');
$va = $pdo->prepare("SELECT COUNT(*) FROM vol_assignments WHERE user_id = ? AND project_id = ? AND status = 'active'"); $va->execute([$uid, $pid]);
ck('decide: confirming a project places them on it', $okp['ok'] && (int) $va->fetchColumn() === 1);
$au = $pdo->prepare("SELECT COUNT(*) FROM lms_audit WHERE target = ? AND action IN ('role_confirmed','project_confirmed','role_pick','project_pick')"); $au->execute(['member:' . $uid]);
ck('audit: picks and decisions are audited', (int) $au->fetchColumn() >= 4);
$ideaRow = array_values(array_filter(MemberPicks::queue()['ideas'], static fn($x) => (int) $x['id'] === $i1['id']))[0] ?? null;
$dec = MemberPicks::decide('idea', (int) $ideaRow['id'], false, 'We run this already at Egbeda.', 'staff@example.org', $staff);
$mine = MemberPicks::forMember($uid);
ck('decide: a declined idea shows the member why', $dec['ok'] && in_array('We run this already at Egbeda.', array_column($mine['ideas'], 'reason'), true));

/* ── The joining step ── */
$good = ['profession' => 'Health and care', 'location' => 'Ibadan', 'about' => 'I nurse at a clinic and like teaching first aid.'];
$c = MemberOnboarding::check($other, $good, true);
ck('onboarding: a member must give a goal (part 3)', $c && $c['part'] === 3);
$withGoal = $good + ['goal' => ['category' => 'career', 'text' => 'Become a nurse educator by December']];
$c = MemberOnboarding::check($other, $withGoal, true);
ck('onboarding: …and a role (part 4)', $c && $c['part'] === 4 && str_contains($c['error'], 'role'));
$c = MemberOnboarding::check($other, $withGoal + ['role' => $lead, 'project' => $pid], true);
ck('onboarding: a role with authority is refused there too', $c && $c['part'] === 4);
$c = MemberOnboarding::check($other, $withGoal + ['role' => $vol, 'project' => $pid, 'details' => ['skills' => ['teaching']]], true);
ck('onboarding: details without agreement are refused (part 2)', $c && $c['part'] === 2);
$c = MemberOnboarding::check($other, ['profession' => 'Nurse'] + $withGoal + ['role' => $vol, 'project' => $pid], true);
ck('onboarding: a profession off the list is refused (part 1)', $c && $c['part'] === 1);
$c = MemberOnboarding::check($other, $good + ['birth_day' => 31, 'birth_month' => 2], false);
ck('onboarding: an impossible birthday is refused (part 1)', $c && $c['part'] === 1 && str_contains($c['error'], 'real date'));
$c = MemberOnboarding::check($other, $good + ['birth_day' => 14], false);
ck('onboarding: a birthday needs the day and the month', $c && $c['part'] === 1 && str_contains($c['error'], 'both the day and the month'));
$bad = MemberOnboarding::submit($other, "bola.$sfx@example.org", $withGoal + ['role' => $vol, 'birth_day' => 14, 'birth_month' => 7], true);
ck('onboarding: a refusal saves no birthday either', Birthdays::of($other) === null);
ck('onboarding: a refusal saves nothing', !$bad['ok'] && !MemberSetup::complete($other) && Aspirations::mine($other) === []);
ck('onboarding: a learner gives part 1 only', MemberOnboarding::check($other, $good, false) === null);
$full = MemberOnboarding::submit($other, "bola.$sfx@example.org", $withGoal + ['role' => $vol, 'project' => $pid, 'birth_day' => 14, 'birth_month' => 7,
    'details' => ['skills' => ['teaching', 'health'], 'interests' => ['career'], 'days' => ['sat'], 'hours' => '3-5', 'mode' => 'either', 'consent' => true]], true);
$fm = MemberPicks::forMember($other);
ck('onboarding: all four parts are saved', $full['ok'] && MemberSetup::complete($other) && count(Aspirations::mine($other)) === 1
    && MemberDetails::of($other)['skills'] === ['health', 'teaching'] && $fm['role'] && $fm['project']);
ck('onboarding: the birthday is saved, day and month only', (Birthdays::of($other) ?? []) === ['birthday' => '07-14', 'year' => 0]);
ck('onboarding: the goal comes back as dated steps', count($full['steps'] ?? []) >= GoalCoach::STEPS[0]);
ck('coach: steps fall on a day they give time (Saturday)', !array_filter($full['steps'], static fn($s) => date('D', strtotime($s['due_on'])) !== 'Sat'));

/* ── The goal coach ── */
$asp = Aspirations::mine($other)[0];
$res = GoalCoach::resourcesFor('technology');
ck('coach: resources come from the free list, by kind of goal, the most specific first', isset($res['fcc']) && !isset($res['tef']) && in_array(array_key_first($res), ['fcc', 'cs50'], true));
foreach (GoalCoach::steps($other, (int) $asp['id']) as $s) if ($s['resource_url'] !== '') $urls[] = $s['resource_url'];
$free = array_map(static fn($r) => $r[1], GoalCoach::FREE);
ck('coach: every step\'s link is on the free list', ($urls ?? []) !== [] && !array_diff($urls, $free));
$ai = GoalCoach::checkAi('[{"title":"Sign up at https://evil.example","res":"","days":3},{"title":"Finish lesson one on freeCodeCamp","done_when":"Lesson one ticked","res":"fcc","days":7},{"title":"Build a one-page site","res":"made-up","days":30},{"title":"Show it to a mentor","res":"mentor","days":40}]', $res);
ck('coach: an AI step with a link in it is dropped, an unknown resource is cleared', $ai && count($ai) === 3 && $ai[1]['res'] === '' && $ai[0]['res'] === 'fcc');
ck('coach: too few good AI steps fall back to the plan', GoalCoach::checkAi('[{"title":"Do it","days":1}]', $res) === null && GoalCoach::checkAi('not json', $res) === null);
ck('coach: no Sunday when they gave no days', date('D', strtotime(GoalCoach::dueOn('2027-01-02', 1, []))) === 'Mon');
$again = GoalCoach::plan($other, (int) $asp['id']);
ck('coach: re-planning within a week is refused', !$again['ok'] && $again['code'] === 'too_soon');
ck('coach: someone else\'s goal cannot be planned', !GoalCoach::plan($uid, (int) $asp['id'])['ok']);
$sid = (int) $full['steps'][0]['id'];
ck('coach: someone else\'s step cannot be ticked or moved', !GoalCoach::tick($uid, $sid)['ok'] && !GoalCoach::move($uid, $sid, gmdate('Y-m-d', time() + 86400 * 5))['ok']);
ck('coach: a date in the past is refused', !GoalCoach::move($other, $sid, '2001-01-01')['ok']);
$due = $full['steps'][0]['due_on'];
$pdo->prepare('DELETE FROM user_notifications WHERE user_id = ?')->execute([$other]);
$sent = GoalCoach::nudge($due);
ck('coach: a bell on the day a step is due, once', $sent >= 1 && GoalCoach::nudge($due) === 0);
$pdo->prepare('UPDATE aspiration_steps SET due_on = ? WHERE user_id = ?')->execute(['2031-03-04', $other]);
$pdo->prepare('DELETE FROM user_notifications WHERE user_id = ?')->execute([$other]);
GoalCoach::nudge('2031-03-04');
$bells = $pdo->prepare("SELECT COUNT(*) FROM user_notifications WHERE user_id = ?"); $bells->execute([$other]);
ck('coach: one bell a day, however many steps fall due', (int) $bells->fetchColumn() === 1);
$pdo->prepare('UPDATE aspiration_steps SET due_on = ? WHERE id = ?')->execute([$due, $sid]);
ck('coach: a ticked step is done', GoalCoach::tick($other, $sid)['ok'] && GoalCoach::steps($other, (int) $asp['id'])[0]['done']);

/* ── Pages ── */
$ep = (string) file_get_contents(AV_ROOT . '/portal/growth.php');
ck('endpoint: My growth stays the member\'s own, CSRF and rate-limited', str_contains($ep, "av_require_write(\$uid, 'growth'") && str_contains($ep, 'MemberPicks::pickRole($uid,') && str_contains($ep, 'GoalCoach::tick($uid,') && !preg_match('~\$_(POST|REQUEST)\[~', $ep));
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('studio: deciding picks is management-only, by a named person, never one\'s own', preg_match("~managementOnly = \[.*'member_picks', 'member_pick_decide'~s", $api) === 1
    && preg_match("~case 'member_pick_decide':.*?av_named_staff_required\(\);.*?\\\$memberCtx\(\)\['self_id'\]~s", $api) === 1);
$form = (string) file_get_contents(AV_ROOT . '/portal/setup-step.php');
ck('form: profession is a list with no Other', str_contains($form, 'MemberSetup::PROFESSIONS') && stripos($form, '>Other<') === false);

/* The birthday fields: month first, the day list follows the month, the date said back. */
$ss = (string) file_get_contents(dirname(__DIR__) . '/portal/setup-step.php'); $sj = (string) file_get_contents(dirname(__DIR__) . '/portal/setup-step.js');
ck('birthday form: month before day, optional, never the year', strpos($ss, 'name="birth_month"') < strpos($ss, 'name="birth_day"') && str_contains($ss, '<span class="avp-opt">Optional</span>') && !str_contains($ss, 'birth_year'));
ck('birthday form: only days the month has, and the date said back with who changes it', str_contains($sj, 'new Date(2024, m, 0).getDate()') && str_contains($sj, 'To change it later, ask the office.'));
