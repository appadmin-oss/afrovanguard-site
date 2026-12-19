<?php
/**
 * tests/tasksmart.test.php — tasks people can act on, on dates they can meet (ADR 0080).
 *
 *   • A drafted task needs a verb first, a specific title and a "done when" line.
 *   • A due date lands on a working day: not a weekend, not a holiday, not too soon
 *     for its size, not past MAX_DAYS, not while its holder is away, and on one of
 *     the days they said they give.
 *   • The planner's drafts: vague ones are dropped, the rest made with their outcome
 *     and a working-day date; all vague is a refusal, so the author fallback runs.
 *   • Reminders: two days before, on the day, the day after; once each; only tasks
 *     the holder has said yes to; off with tasks.due_reminders. A project of theirs
 *     starting in three days is a notice, once.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$pdo = Database::pdo();
GoalPlanner::ensure();
WorkProjects::ensure();
VolunteerProjects::ensure();
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $who) use ($pdo, $sfx): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, created_at) VALUES (?,?,'x','coordinator','active',?)")
        ->execute(["$who $sfx", strtolower($who) . ".$sfx@afrovanguard.org.ng", gmdate('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
};
$tess = $mk('Tess');
$uche = $mk('Uche');

/* ── what a task must say ──────────────────────────────────────────────── */
$ok = 'The list of 20 parents is in the shared folder';
ck('quality: a verb, a clear action and a checkable outcome pass', TaskQuality::problem('Call 20 parents to confirm Saturday attendance', $ok) === null);
ck('quality: a noun first is refused', TaskQuality::problem('Outreach to parents about Saturday', $ok) !== null);
ck('quality: an -ing word first is refused', TaskQuality::problem('Organising the Saturday parents meeting', $ok) !== null);
ck('quality: "the" first is refused', TaskQuality::problem('The parents meeting on Saturday', $ok) !== null);
ck('quality: lower case first is refused', TaskQuality::problem('call 20 parents to confirm Saturday', $ok) !== null);
ck('quality: too short to act on is refused', TaskQuality::problem('Call them', $ok) !== null);
ck('quality: "work on" leaves it open', TaskQuality::problem('Work on the parents list for Saturday', $ok) !== null);
ck('quality: "look into" leaves it open', TaskQuality::problem('Look into venues for the parents meeting', $ok) !== null);
ck('quality: "etc" leaves it open', TaskQuality::problem('Book the hall, chairs, etc for Saturday', $ok) !== null);
ck('quality: no "done when" is refused', TaskQuality::problem('Call 20 parents to confirm Saturday attendance', '') !== null);
ck('quality: a "done when" that only says done is refused', TaskQuality::problem('Call 20 parents to confirm Saturday attendance', 'When it is done properly') !== null);

/* ── dates that work ───────────────────────────────────────────────────── */
$wed = '2027-03-03';   // a Wednesday
AvRules::save(['gate.programme_days' => 'mon,tue,wed,thu,fri', 'gate.holidays' => '2027-03-08'], 'test');
TaskCalendar::forget();
ck('dates: a Saturday is not a working day, a Wednesday is', !TaskCalendar::isWorkingDay('2027-03-06') && TaskCalendar::isWorkingDay($wed));
ck('dates: a holiday is not a working day', !TaskCalendar::isWorkingDay('2027-03-08'));
ck('dates: due on Saturday moves past the weekend and the holiday to Tuesday', TaskCalendar::due('2027-03-06', $wed, 'M') === '2027-03-09');
ck('dates: an L task is never due sooner than four days out', TaskCalendar::due('2027-03-04', $wed, 'L') >= '2027-03-07' && TaskCalendar::isWorkingDay(TaskCalendar::due('2027-03-04', $wed, 'L')));
ck('dates: an S task can be due tomorrow', TaskCalendar::due('2027-03-04', $wed, 'S') === '2027-03-04');
ck('dates: a date in the past is moved forward', TaskCalendar::due('2026-01-01', $wed, 'S') === '2027-03-04');
ck('dates: nothing is set more than ' . TaskCalendar::MAX_DAYS . ' days out', TaskCalendar::due('2029-01-01', $wed, 'S') <= gmdate('Y-m-d', strtotime($wed . 'T12:00:00Z') + (TaskCalendar::MAX_DAYS + 7) * 86400));
ck('dates: no date given still gives a working day', TaskCalendar::isWorkingDay(TaskCalendar::due('', $wed, 'M')));
TaskLedger::setAway($uche, '2027-03-12');
ck('dates: nothing falls due while its holder is away', TaskCalendar::due('2027-03-05', $wed, 'S', $uche) === '2027-03-15');
TaskLedger::setAway($uche, '');
MemberDetails::save($tess, ['days' => ['thu'], 'hours' => '1-2', 'mode' => 'either', 'consent' => true, 'consent_version' => MemberDetails::CONSENT_VERSION]);
ck('dates: and it lands on a day they said they give', TaskCalendar::due('2027-03-04', $wed, 'S', $tess) === '2027-03-04' && TaskCalendar::due('2027-03-05', $wed, 'S', $tess) === '2027-03-11');
$ctx = TaskCalendar::context($wed);
ck('dates: the planner is told the working days and the holidays', str_contains($ctx, 'Working days: Mon, Tue, Wed, Thu, Fri') && str_contains($ctx, '2027-03-08'));

/* ── the planner's drafts ─────────────────────────────────────────────── */
$g = Goals::create($tess, "Fill the Saturday class $sfx", '20 parents confirmed');
$r = Collab::planFromDrafts($tess, $g, [
    ['title' => 'Call 20 parents to confirm Saturday attendance', 'done_when' => '20 names are ticked on the attendance sheet', 'due' => '2027-03-06', 'size' => 'M', 'priority' => 'high'],
    ['title' => 'Work on outreach', 'done_when' => 'Outreach is done', 'due' => '2027-03-05'],
    ['title' => 'Print 30 copies of the class timetable', 'due' => '2027-03-05'],
], false, $wed);
$made = $r['created'][0] ?? [];
ck('drafts: the vague and the unfinished are dropped, with why', $r['ok'] && count($r['created']) === 1 && count($r['refused']) === 2);
ck('drafts: the one made keeps its "done when" and moves to a working day', ($made['outcome'] ?? '') === '20 names are ticked on the attendance sheet' && ($made['due'] ?? '') === '2027-03-09');
$r = Collab::planFromDrafts($tess, $g, [['title' => 'Planning', 'done_when' => 'x']], false, $wed);
ck('drafts: all vague is a refusal, so the planner falls back to the author', !$r['ok'] && $r['created'] === [] && count($r['refused']) === 1);
$col = (string) file_get_contents(AV_ROOT . '/lib/Collab.php');
ck('drafts: the planner is given the calendar and asked for "done_when" and a working-day "due"', str_contains($col, 'TaskCalendar::context($today)') && str_contains($col, '"done_when\\"') !== false && str_contains($col, 'return $r + [\'suggested\' => count($items), \'via\' => $via];'));
AvRules::reset('gate.programme_days', 'test');
AvRules::reset('gate.holidays', 'test');
TaskCalendar::forget();

/* ── reminders ─────────────────────────────────────────────────────────── */
Nudges::$nowForTests = strtotime('2027-03-03T09:00:00Z');
$today = '2027-03-03';
$t1 = Collab::addTask($uche, "Send the venue deposit $sfx", $uche, '2027-03-05', 'normal', 0, '', 'person', true, 'The receipt is in the finance folder');
$t2 = Collab::addTask($uche, "Collect the chairs $sfx", $uche, $today, 'normal', 0, '', 'person', true);
$t3 = Collab::addTask($uche, "Book the projector $sfx", $uche, '2027-03-02', 'normal', 0, '', 'person', true);
$t4 = Collab::addTask($tess, "Write the thank-you note $sfx", $uche, $today, 'normal', 0, '', 'person', true);   // given, not yet accepted
$bell = $pdo->prepare("SELECT title FROM user_notifications WHERE user_id = ? AND dedupe_key LIKE ?");
$sent = Nudges::tasksDue();
$bell->execute([$uche, 'nudge:task-%']);
$titles = $bell->fetchAll(PDO::FETCH_COLUMN);
$has = static fn(string $needle): bool => (bool) array_filter($titles, static fn($t) => str_contains((string) $t, $needle));
ck('reminders: two days before, on the day and the day after', $has('Due Fri 5 Mar: Send the venue deposit') && $has('Due today: Collect the chairs') && $has('Missed yesterday: Book the projector'));
ck('reminders: not for a task they have not said yes to', !$has('thank-you note'));
ck('reminders: once each', Nudges::tasksDue() === 0 && $sent >= 3);
$pdo->prepare("UPDATE collab_tasks SET due = '2027-03-05' WHERE id = ?")->execute([$t2]);   // a new date is a new reminder
AvRules::save(['tasks.due_reminders' => '0'], 'test');
ck('reminders: off with the rule', Nudges::tasksDue() === 0);
AvRules::reset('tasks.due_reminders', 'test');
ck('reminders: …and a moved date is reminded again once it is back on', Nudges::tasksDue() === 1);

$pdo->prepare("INSERT INTO work_projects (title, summary, status, starts_on, created_by, created_at, updated_at) VALUES (?, '', 'active', '2027-03-06', 0, ?, ?)")->execute(["Saturday class $sfx", gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$wp = (int) $pdo->lastInsertId();
$pdo->prepare("INSERT INTO work_project_people (project_id, user_id, role, source, created_at) VALUES (?, ?, 'member', 'manual', ?)")->execute([$wp, $tess, gmdate('Y-m-d H:i:s')]);
$n = Nudges::projectsAhead();
$bell->execute([$tess, 'nudge:project-ahead:' . $wp . ':%']);
ck('notices: a project of theirs starting in three days, once', $n >= 1 && count($bell->fetchAll(PDO::FETCH_COLUMN)) === 1 && Nudges::projectsAhead() === 0);
$bell->execute([$uche, 'nudge:project-ahead:' . $wp . ':%']);
ck('notices: not to people who are not on it', $bell->fetchAll(PDO::FETCH_COLUMN) === []);
ck('notices: a member\'s projects are the ones they are on', array_column(TaskCalendar::projectsFor($tess, '2027-03-06', '2027-03-06'), 'id') === [$wp] && TaskCalendar::projectsFor($uche, '2027-03-06', '2027-03-06') === []);
ck('reminders: run from the cron with the rest', str_contains((string) file_get_contents(AV_ROOT . '/lib/Nudges.php'), "'tasksDue', 'projectsAhead', 'queueEscalation'"));
Nudges::$nowForTests = null;

$pdo->prepare('DELETE FROM collab_tasks WHERE id IN (?, ?, ?, ?) OR goal_id = ?')->execute([$t1, $t2, $t3, $t4, $g]);
$pdo->prepare('DELETE FROM team_goals WHERE id = ?')->execute([$g]);
$pdo->prepare('DELETE FROM work_project_people WHERE project_id = ?')->execute([$wp]);
$pdo->prepare('DELETE FROM work_projects WHERE id = ?')->execute([$wp]);
