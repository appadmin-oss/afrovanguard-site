<?php
/**
 * tests/plan2027.test.php — repeating events and the 2027 plan on the calendar (ADR 0083).
 *
 *   repeating events: one event, every date worked out (lists once at its next date, the
 *     month grid and the weekly list every date, .ics and Google as one series); the
 *     Studio's refusals (unknown repeat, last date before the start, a weekly event
 *     longer than a week); a repeat taken off is gone
 *   the plan: dated days as one-off events marked proposed; spans and months as projects
 *     on the calendar, a month never pinned to an invented day; the series and the seven
 *     Expressions' meetings (members only); nothing Africa GATES already publishes;
 *     twice changes nothing; an item staff changed stays as they have it
 *   reminders: the day before for a one-off, never for a weekly meeting; the weekly list
 *     has the series' dates
 *   correct(): the first seed's guesses come off, staff changes stay; the Expression page
 *     reads its meeting from the calendar
 *   the home rail picks a mix; migrations 0045 and 0050
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$pdo = Database::pdo();
SiteEvents::ensure();
Notifications::ensure();
WorkProjects::ensure();
ProjectCalendar::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$at = static fn(string $lagos): int => (new DateTimeImmutable($lagos, new DateTimeZone('Africa/Lagos')))->getTimestamp();

/* ══ Repeating events ═════════════════════════════════════════════════════ */

$title = 'Weekly test club ' . $sfx;
$r = SiteEvents::save(['title' => $title, 'starts_at' => '2031-03-04 18:00', 'ends_at' => '2031-03-04 19:30', 'audience' => 'public',
    'status' => 'published', 'repeat' => 'weekly'], 'tester');
ck('a weekly event saves', !empty($r['ok']));
$ev = $r['event'];
ck('it keeps its rule', SiteEvents::rule($ev) !== null && SiteEvents::presetOf($ev) === 'weekly');

$occ = SiteEvents::occurrences($ev, '2031-03-01', '2031-03-31');
ck('March has its four Tuesdays', array_map(static fn($o) => $o['starts_at'], $occ) === ['2031-03-04 18:00', '2031-03-11 18:00', '2031-03-18 18:00', '2031-03-25 18:00']);
ck('each date keeps the length', $occ[2]['ends_at'] === '2031-03-18 19:30');
ck('nothing before the first date', SiteEvents::occurrences($ev, '2031-02-01', '2031-03-03') === []);

$now = $at('2031-03-12 09:00');
$mine = array_values(array_filter(SiteEvents::listFor(null, 'upcoming', 50, $now), static fn($e) => $e['title'] === $title));
ck('listed once, not once a week', count($mine) === 1);
ck('at its next date', $mine[0]['date'] === '2031-03-18');
ck('saying how it repeats', $mine[0]['repeats'] === 'Every week on Tue');
$was = array_values(array_filter(SiteEvents::listFor(null, 'past', 50, $now), static fn($e) => $e['title'] === $title));
ck('among the past, its latest date', count($was) === 1 && $was[0]['date'] === '2031-03-11');

$grid = SiteEvents::month(null, '2031-04', $at('2031-03-12 09:00'));
$days = [];
foreach ($grid['weeks'] as $w) foreach ($w as $c) foreach ($c['events'] as $x) if ($x['title'] === $title && !$x['continues']) $days[] = $c['date'];
ck('the month grid has every date', array_values(array_filter($days, static fn($d) => substr($d, 0, 7) === '2031-04')) === ['2031-04-01', '2031-04-08', '2031-04-15', '2031-04-22', '2031-04-29']);

$ics = SiteEvents::ics($now);
$block = substr($ics, (int) strpos($ics, 'UID:event-' . $ev['id'] . '@'), 600);
ck('.ics sends it once, as a series', str_contains($block, 'RRULE:FREQ=WEEKLY;BYDAY=TU') && str_contains($block, 'DTSTART;TZID=Africa/Lagos:20310304T180000'));
ck('Google adds the whole series', str_contains($mine[0]['calendar'], 'recur=RRULE') && str_contains($mine[0]['calendar'], '20310304'));

$between = SiteEvents::between(['public'], '2031-03-17', '2031-03-23');
ck('the weekly list reads its date', in_array('2031-03-18 18:00', array_map(static fn($o) => $o['title'] === $title ? $o['starts_at'] : '', $between), true));

/* The Studio's refusals. */
$bad = SiteEvents::save(['title' => 'x ' . $sfx, 'starts_at' => '2031-03-04 18:00', 'repeat' => 'hourly'], 'tester');
ck('refuses a repeat not on the list', empty($bad['ok']) && str_contains((string) $bad['error'], 'repeats'));
$bad = SiteEvents::save(['title' => 'x ' . $sfx, 'starts_at' => '2031-03-04 18:00', 'repeat' => 'weekly', 'repeat_until' => '2031-03-01'], 'tester');
ck('refuses a last date before the start', empty($bad['ok']) && str_contains((string) $bad['error'], 'last date'));
$bad = SiteEvents::save(['title' => 'x ' . $sfx, 'starts_at' => '2031-03-04 18:00', 'ends_at' => '2031-03-12 18:00', 'repeat' => 'weekly'], 'tester');
ck('refuses a weekly event longer than a week', empty($bad['ok']) && str_contains((string) $bad['error'], 'within the week'));

$u = SiteEvents::save(['id' => $ev['id'], 'repeat' => 'weekly', 'repeat_until' => '2031-03-18'], 'tester');
ck('a last date ends the series', !empty($u['ok']) && count(SiteEvents::occurrences($u['event'], '2031-03-01', '2031-04-30')) === 3);
$u = SiteEvents::save(['id' => $ev['id'], 'title' => $title], 'tester');
ck('saving without "repeat" keeps the rule', SiteEvents::rule($u['event']) !== null);
$u = SiteEvents::save(['id' => $ev['id'], 'repeat' => ''], 'tester');
ck('"Does not repeat" takes it off', SiteEvents::rule($u['event']) === null && count(SiteEvents::occurrences($u['event'], '2031-03-01', '2031-04-30')) === 1);

$m = SiteEvents::save(['title' => 'Monthly test ' . $sfx, 'starts_at' => '2031-01-31 18:00', 'status' => 'published', 'repeat' => 'monthly_last'], 'tester');
ck('the last Friday of each month', array_map(static fn($o) => $o['occurs'], SiteEvents::occurrences($m['event'], '2031-02-01', '2031-04-30')) === ['2031-02-28', '2031-03-28', '2031-04-25']);

/* ══ The 2027 plan ════════════════════════════════════════════════════════ */

Plan2027::seed($pdo);
Plan2027::correct($pdo);   /* a shared test database may hold the first seed's guesses */
$again = Plan2027::seed($pdo);
$pj = static function (string $title, string $from, string $to, int $by) use ($pdo): int {
    $now = gmdate('Y-m-d H:i:s');
    $pdo->prepare('INSERT INTO work_projects (title, summary, status, starts_on, ends_on, kind, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$title, 'x', 'active', $from, $to, 'general', $by, $now, $now]);
    return (int) $pdo->lastInsertId();
};
$oldP = $pj('Training the Trainers 2027', '2027-04-01', '2027-06-30', 0);
$staffP = $pj('Training the Trainers 2027', '2027-04-05', '2027-06-30', 0);
$ownP = $pj('Training the Trainers 2027', '2027-04-01', '2027-06-30', 7);
$fixP = Plan2027::correct($pdo);
$dates = static fn(int $id) => $pdo->query('SELECT starts_on, ends_on FROM work_projects WHERE id = ' . $id)->fetch(PDO::FETCH_NUM);
ck('correct() moves a month-long project onto its session', $dates($oldP) === ['2027-04-19', '2027-07-11'] && $fixP['projects'] >= 1);
ck('…but not dates staff set', $dates($staffP) === ['2027-04-05', '2027-06-30']);
ck('…nor a project staff made themselves', $dates($ownP) === ['2027-04-01', '2027-06-30']);
$pdo->exec("DELETE FROM work_projects WHERE id IN ($oldP, $staffP, $ownP)");
ck('twice changes nothing', $again['events'] === 0 && $again['series'] === 0 && $again['projects'] === 0);

$row = static function (string $t) use ($pdo): ?array {
    $st = $pdo->prepare('SELECT * FROM av_site_events WHERE title = ? ORDER BY id LIMIT 1');
    $st->execute([$t]);
    $x = $st->fetch(PDO::FETCH_ASSOC);
    return $x ? SiteEvents::find((int) $x['id']) : null;
};
$show = $row('Family and CACENTRE Showcase');
ck('a dated day is a one-off event', $show && $show['starts_at'] === '2027-02-27' && $show['all_day'] === 1 && SiteEvents::rule($show) === null);
ck('marked as a proposed date', $show && str_contains($show['summary'], 'Proposed date'));
ck('no time made up', $show && strlen($show['starts_at']) === 10);

$sts = $row('STS (Street to Stardom) weekly meeting');
ck('the Expressions meet weekly', $sts && SiteEvents::presetOf($sts) === 'weekly' && substr($sts['starts_at'], 0, 10) === '2027-01-05');
ck('for members only', $sts && $sts['audience'] === 'members');
$pub = array_column(SiteEvents::listFor(null, 'upcoming', 50, $at('2027-01-04 09:00')), 'title');
ck('a visitor does not see the meetings', !in_array('STS (Street to Stardom) weekly meeting', $pub, true));
ck('no time made up for a meeting', $sts && $sts['all_day'] === 1 && $sts['starts_at'] === '2027-01-05');
ck('the Expression page reads it from the calendar', Plan2027::meetingFor('sts') === ['when' => 'Every week on Tue, online', 'url' => '/events/' . $sts['slug'] . '/']);
ck('…and says nothing for one it does not know', Plan2027::meetingFor('nope') === null);
$days = [];
foreach (Plan2027::MEETINGS as $mt) $days[] = (new DateTimeImmutable($mt[0]))->format('D');
ck('each on the day the plan gives', $days === ['Tue', 'Wed', 'Thu', 'Thu', 'Fri', 'Sun', 'Sun']);
ck('no series with a guessed day', !defined('Plan2027::SERIES'));
foreach (Plan2027::GUESSED as $g) if ($r0 = $row($g)) ck("guessed '$g' is gone unless staff changed it", $r0['created_by'] !== Plan2027::ACTOR || $r0['updated_at'] !== $r0['created_at']);
$back = $pdo->query("SELECT * FROM work_projects WHERE title = 'Back to School and Academic Excellence Campaign 2027' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ck('a session project runs over its session', $back && $back['starts_on'] === '2027-07-19' && $back['ends_on'] === '2027-09-12');
$spans = array_map(static fn($x) => $x[0] . '/' . $x[1], array_values(Plan2027::SESSIONS));
$bySession = array_filter(Plan2027::PROJECTS, static fn($x) => !$x[5] && $x[2] !== 'Summer Impact School 2027' && $x[2] !== 'Community Voting and Awards Assessment 2027');
ck('every session project is on a published session', count($bySession) === 10 && !array_filter($bySession, static fn($x) => !in_array($x[0] . '/' . $x[1], $spans, true)));
ck('the sessions are CACENTRE\'s 2027 dates', Plan2027::SESSIONS['Toni'] === ['2027-01-11', '2027-04-04'] && Plan2027::SESSIONS['Domi'] === ['2027-09-20', '2027-12-26']);
ck('named days keep their days', in_array(['2027-08-02', '2027-08-27'], array_map(static fn($x) => [$x[0], $x[1]], Plan2027::PROJECTS), true));

/* correct(): what the first seed guessed goes; what staff changed stays. */
$g1 = SiteEvents::save(['title' => 'Community Movie Night', 'starts_at' => '2032-01-30 18:00', 'status' => 'published', 'repeat' => 'monthly_last'], Plan2027::ACTOR)['event'];
$g2 = SiteEvents::save(['title' => 'Community Movie Night', 'starts_at' => '2032-02-27 18:00', 'status' => 'published', 'repeat' => 'monthly_last'], Plan2027::ACTOR)['event'];
$pdo->prepare("UPDATE av_site_events SET summary = 'Staff set this one', updated_at = '2099-01-01 00:00:00' WHERE id = ?")->execute([$g2['id']]);
$m0 = SiteEvents::save(['title' => 'Techome weekly meeting', 'starts_at' => '2032-01-01 18:00', 'ends_at' => '2032-01-01 19:00', 'status' => 'published', 'repeat' => 'weekly', 'audience' => 'members'], Plan2027::ACTOR)['event'];
$fix = Plan2027::correct($pdo);
ck('correct() takes off a guessed series', SiteEvents::find($g1['id']) === null && $fix['removed'] >= 1);
ck('…but not one staff changed', SiteEvents::find($g2['id']) !== null);
$m1 = SiteEvents::find($m0['id']);
ck('…and drops a guessed meeting time', $m1 && $m1['all_day'] === 1 && $m1['starts_at'] === '2027-01-07' && SiteEvents::presetOf($m1) === 'weekly');
ck('twice changes nothing', Plan2027::correct($pdo) === ['removed' => 0, 'meetings' => 0, 'projects' => 0]);
SiteEvents::delete($g2['id'], 'tester'); SiteEvents::delete($m0['id'], 'tester');

ck('nothing Africa GATES publishes', !$row('Business and Innovation Summit and Toni Awards')
    && !in_array('alimosho carol concert and awards 2027', array_map('strtolower', array_column(Plan2027::PROJECTS, 2)), true));

$p = $pdo->query("SELECT * FROM work_projects WHERE title = 'Love Exchange Outreach 2027' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ck('a month-only item is a project over the month', $p && $p['starts_on'] === '2027-12-01' && $p['ends_on'] === '2027-12-31');
ck('saying the day will be announced', $p && str_contains((string) $p['summary'], 'December 2027: the day will be announced'));
ck('announced on the calendar', $p && ProjectCalendar::isShown($pdo, (int) $p['id']));
$visitor = array_column(ProjectCalendar::listFor($pdo, null, 'upcoming', $at('2027-07-01 09:00')), 'title');
ck('a visitor sees the summer school', in_array('Summer Impact School 2027', $visitor, true));

/* Staff change one; the seed leaves it as they have it. */
$pdo->prepare("UPDATE av_site_events SET summary = 'Changed by staff' WHERE id = ?")->execute([$show['id']]);
Plan2027::seed($pdo);
ck('a staff change stays', SiteEvents::find((int) $show['id'])['summary'] === 'Changed by staff');
ck('and is not added twice', (int) $pdo->query("SELECT COUNT(*) FROM av_site_events WHERE title = 'Family and CACENTRE Showcase'")->fetchColumn() === 1);
$pdo->prepare('UPDATE av_site_events SET summary = ? WHERE id = ?')->execute([$show['summary'], $show['id']]);

/* ══ Reminders ════════════════════════════════════════════════════════════ */

$uid = (int) $pdo->query("SELECT id FROM lms_users WHERE status = 'active' ORDER BY id LIMIT 1")->fetchColumn();
if ($uid <= 0) {
    $pdo->prepare("INSERT INTO lms_users (email, name, status, password_hash, created_at) VALUES (?, 'Plan tester', 'active', '', ?)")->execute(['plan' . $sfx . '@example.test', gmdate('Y-m-d H:i:s')]);
    $uid = (int) $pdo->lastInsertId();
}
$keys = static function () use ($pdo, $uid): array {
    $st = $pdo->prepare('SELECT dedupe_key FROM user_notifications WHERE user_id = ?');
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
};
Nudges::$nowForTests = $at('2027-02-26 08:00');
Nudges::eventsTomorrow();
ck('the day before a one-off, a reminder', in_array('nudge:event-tomorrow:' . $show['id'] . ':2027-02-27', $keys(), true));
Nudges::$nowForTests = $at('2027-01-04 08:00');   /* tomorrow is Tuesday: the STS meeting */
Nudges::eventsTomorrow();
ck('never for a repeating one', !in_array('nudge:event-tomorrow:' . $sts['id'] . ':2027-01-05', $keys(), true));
Nudges::eventsTomorrow();
ck('once, however often the tick runs', count(array_filter($keys(), static fn($k) => str_starts_with($k, 'nudge:event-tomorrow:' . $show['id']))) === 1);
Nudges::$nowForTests = $at('2027-01-04 08:00');
Nudges::eventsWeekly();
$st = $pdo->prepare("SELECT body FROM user_notifications WHERE user_id = ? AND dedupe_key = 'nudge:events-week:2027W01'");
$st->execute([$uid]);
$body = (string) $st->fetchColumn();
ck('the weekly list has the series\' dates', str_contains($body, 'STS (Street to Stardom) weekly meeting'));
Nudges::$nowForTests = null;

/* ══ Wiring ═══════════════════════════════════════════════════════════════ */

$mig = require AV_ROOT . '/db/migrations/0045_plan_2027_calendar.php';
ck('migration 0045 is a migration', is_array($mig) && is_callable($mig['up'] ?? null));
$mig51 = require AV_ROOT . '/db/migrations/0051_plan_2027_sessions.php';
ck('migration 0051 runs correct()', is_callable($mig51['up'] ?? null) && str_contains((string) file_get_contents(AV_ROOT . '/db/migrations/0051_plan_2027_sessions.php'), 'Plan2027::correct($main)'));
$mig = require AV_ROOT . '/db/migrations/0050_plan_2027_cleanup.php';
ck('migration 0050 runs correct()', is_callable($mig['up'] ?? null) && str_contains((string) file_get_contents(AV_ROOT . '/db/migrations/0050_plan_2027_cleanup.php'), 'Plan2027::correct($main)'));
$js = (string) file_get_contents(AV_ROOT . '/assets/site/avh.js');
ck('the home rail keeps one repeating event at most', str_contains($js, 'rep.slice(0, 4 - Math.min(once.length'));
$home = (string) file_get_contents(AV_ROOT . '/index.html');
ck('the home title names projects too', str_contains($home, 'Coming up: events and projects'));
$feed = SiteEvents::listFor(null, 'upcoming', 24, $at('2027-01-04 09:00'));
ck('the feed carries the plan\'s projects', in_array('project', array_column($feed, 'source'), true));
ck('…and no members\' meeting', !in_array('STS (Street to Stardom) weekly meeting', array_column($feed, 'title'), true));
$detail = (string) file_get_contents(AV_ROOT . '/projects/_detail.php');
ck('each Expression page shows its weekly meeting', str_contains($detail, '$meet = class_exists(\'Plan2027\') ? Plan2027::meetingFor($slug) : null;') && str_contains($detail, 'Team meets'));
$exp = (string) file_get_contents(AV_ROOT . '/expressions/index.html');
ck('no "Expression, project, academy" section (owner, 2026-12-19)', !str_contains($exp, 'avpj-what'));
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('the Studio lists the repeats', str_contains($api, "'repeats' => SiteEvents::REPEATS"));

/* ══ Regular activities and the day filter (owner, 2026-12-19) ═════════ */

ck('regular activities start with 2027', Plan2027::regularFor('2026-12') === [] && count(Plan2027::regularFor('2027-03')) === count(Plan2027::REGULAR));
ck('…the community series are listed again', in_array('Community movie night', array_column(Plan2027::REGULAR, 1), true) && in_array('Community Advancement Forum', array_column(Plan2027::REGULAR, 1), true));
ck('…with how often, never a guessed day', !array_filter(Plan2027::REGULAR, static fn($r) => preg_match('/(mon|tues|wednes|thurs|fri|satur|sun)day|\d:\d\d/i', $r[0])));
$cal = (string) file_get_contents(AV_ROOT . '/events/calendar.php');
ck('the calendar page shows the regular list', str_contains($cal, 'Plan2027::regularFor($cal[\'ym\'])') && str_contains($cal, 'Regular activities'));
ck('the day view has a filter row', str_contains($cal, 'class="avcal-filter" role="group"') && str_contains($cal, "'proj' => 'Projects'") && str_contains($cal, 'data-f="<?= e($fk) ?>"'));
ck('…"Members only" for signed-in members alone', (bool) preg_match('/if \\(\\$viewer\\): \\?>\\s*<button[^>]*data-only="private"/', $cal));
$cjs = (string) file_get_contents(AV_ROOT . '/assets/site/avcal.js');
ck('the filter is remembered and announced', str_contains($cjs, "'avcal-filter'") && str_contains($cjs, 'Showing everything.'));
$css = (string) file_get_contents(AV_ROOT . '/assets/site/avcal.css');
ck('each filter hides its kind', str_contains($css, '.avcal-hide-proj') && str_contains($css, '.avcal-hide-av') && str_contains($css, '.avcal-only-private'));

/* ══ The Shutdown Retreat: members only, Thursday to Saturday of week 7 of the Toni session ══ */
$rt = 'Afrovanguard 3-day Shutdown Retreat';
$pdo->prepare('DELETE FROM av_site_events WHERE title = ?')->execute([$rt]);
ck('retreat: week 7 of the Toni session is its Thursday to Saturday', (static function (): bool {
    $wk7 = (new DateTimeImmutable(Plan2027::SESSIONS['Toni'][0]))->modify('+6 weeks');
    return Plan2027::MEMBER_DAYS[0][0] === $wk7->modify('+3 days')->format('Y-m-d') && Plan2027::MEMBER_DAYS[0][1] === $wk7->modify('+5 days')->format('Y-m-d')
        && (new DateTimeImmutable(Plan2027::MEMBER_DAYS[0][0]))->format('D') === 'Thu' && (new DateTimeImmutable(Plan2027::MEMBER_DAYS[0][1]))->format('D') === 'Sat';
})());
ck('retreat: added once, however often the migration runs', Plan2027::seedMemberDays($pdo) === 1 && Plan2027::seedMemberDays($pdo) === 0
    && (int) $pdo->query("SELECT COUNT(*) FROM av_site_events WHERE title = '$rt'")->fetchColumn() === 1);
$ev = $pdo->query("SELECT * FROM av_site_events WHERE title = '$rt'")->fetch(PDO::FETCH_ASSOC);
ck('retreat: all day, 25 to 27 February, for members, published', $ev['audience'] === 'members' && $ev['status'] === 'published' && (int) $ev['all_day'] === 1
    && substr($ev['starts_at'], 0, 10) === '2027-02-25' && substr((string) $ev['ends_at'], 0, 10) === '2027-02-27');
$onDays = static function (?array $u) use ($rt): array {
    $days = [];
    foreach (EventsCalendar::month($u, '2027-02', strtotime('2027-01-15 12:00 UTC'))['weeks'] as $w) foreach ($w as $c)
        foreach ($c['items'] ?? $c['events'] ?? [] as $it) if (($it['title'] ?? '') === $rt) $days[] = $c['date'];
    return $days;
};
$memberU = ['id' => 1, 'role' => 'member', 'name' => 'Test Member', 'email' => 'tm@example.com'];
ck('retreat: a signed-in member sees it on Thursday, Friday and Saturday', $onDays($memberU) === ['2027-02-25', '2027-02-26', '2027-02-27'], json_encode($onDays($memberU)));
ck('retreat: the public calendar does not show it', $onDays(null) === []);
ck('retreat: the migration puts it on', str_contains((string) file_get_contents(AV_ROOT . '/db/migrations/0071_shutdown_retreat.php'), 'Plan2027::seedMemberDays($main)'));
$pdo->prepare('DELETE FROM av_site_events WHERE title = ?')->execute([$rt]);

$pdo->prepare('DELETE FROM av_site_events WHERE title IN (?, ?)')->execute([$title, 'Monthly test ' . $sfx]);
