<?php
/**
 * tests/eventscalendar.test.php — the month calendar (/events/calendar/, ADR 0071).
 *
 * SiteEvents::month() builds it: a Monday-first grid of whole weeks, every event
 * this viewer may see on every day it runs. These pin who sees what (drafts never;
 * members' and team events only for them), the spreading of a multi-day event, the
 * month a stranger can ask for, Africa GATES and the summit in the same grid, and
 * the page and its route.
 */
declare(strict_types=1);

$cache = AV_ROOT . '/data/afg-events.json';
$keep = is_file($cache) ? (string) file_get_contents($cache) : null;
@unlink($cache);
SiteEvents::ensure();
$sfx = bin2hex(random_bytes(3));
$now = (new DateTimeImmutable('2027-03-10 12:00', new DateTimeZone('Africa/Lagos')))->getTimestamp();

AvEvents::useFetcher(static fn(string $url) => json_encode(['success' => true, 'events' => str_contains($url, 'scope=past') ? [] : [[
    'id' => 9100, 'title' => "Gates Forum $sfx", 'url' => 'https://afg.afrovanguard.org.ng/events/forum',
    'starts_at' => '2027-03-20T08:00:00Z', 'ends_at' => '2027-03-21T16:00:00Z', 'timezone' => 'Africa/Lagos', 'venue' => 'Hall', 'location' => 'Lagos',
]]]));

$mk = static function (array $in) use ($sfx): array {
    $r = SiteEvents::save($in + ['status' => 'published', 'audience' => 'public'], 'test');
    ck('fixture saves: ' . $in['title'], $r['ok']);
    return $r['event'] ?? [];
};
$pub  = $mk(['title' => "Town Hall $sfx", 'starts_at' => '2027-03-12 16:00', 'ends_at' => '2027-03-12 18:00']);
$camp = $mk(['title' => "Camp $sfx", 'starts_at' => '2027-03-30', 'ends_at' => '2027-04-02', 'all_day' => 1]);
$mem  = $mk(['title' => "Members Mixer $sfx", 'starts_at' => '2027-03-15 18:00', 'audience' => 'members']);
$org  = $mk(['title' => "Team Retreat $sfx", 'starts_at' => '2027-03-16', 'all_day' => 1, 'audience' => 'org']);
$dft  = $mk(['title' => "Draft Idea $sfx", 'starts_at' => '2027-03-17 10:00', 'status' => 'draft']);
$can  = $mk(['title' => "Called Off $sfx", 'starts_at' => '2027-03-18 10:00', 'status' => 'cancelled']);
$early = $mk(['title' => "Early $sfx", 'starts_at' => '2027-03-12 09:00']);

/* Every event title on each date, for one viewer. */
$on = static function (?array $u, string $ym) use ($now): array {
    $out = [];
    foreach (SiteEvents::month($u, $ym, $now)['weeks'] as $w) foreach ($w as $d) foreach ($d['events'] as $x) $out[$d['date']][] = $x['title'];
    return $out;
};
$has = static fn(array $map, string $date, string $t): bool => in_array($t, $map[$date] ?? [], true);
$anywhere = static fn(array $map, string $t): bool => in_array($t, array_merge([], ...array_values($map)), true);

$visitor = $on(null, '2027-03');
$member  = $on(['id' => 0, 'email' => 'someone@gmail.com', 'role' => 'student'], '2027-03');
$team    = $on(['id' => 0, 'email' => 'x@afrovanguard.org.ng', 'role' => 'member'], '2027-03');

ck('a public event is on its day', $has($visitor, '2027-03-12', "Town Hall $sfx"));
ck('a visitor never sees a members\' or a team event', !$anywhere($visitor, "Members Mixer $sfx") && !$anywhere($visitor, "Team Retreat $sfx"));
ck('a member sees members\' events but not the team\'s', $has($member, '2027-03-15', "Members Mixer $sfx") && !$anywhere($member, "Team Retreat $sfx"));
ck('the team sees team events', $has($team, '2027-03-16', "Team Retreat $sfx") && $has($team, '2027-03-15', "Members Mixer $sfx"));
ck('a draft is on nobody\'s calendar', !$anywhere($visitor, "Draft Idea $sfx") && !$anywhere($team, "Draft Idea $sfx"));
ck('a cancelled event stays, marked cancelled', $has($visitor, '2027-03-18', "Called Off $sfx"));

$m = SiteEvents::month(null, '2027-03', $now);
$cells = array_merge(...$m['weeks']);
$day = static function (string $date) use ($cells): array { foreach ($cells as $c) if ($c['date'] === $date) return $c; return []; };
$find = static function (string $date, string $t) use ($day): ?array { foreach ($day($date)['events'] ?? [] as $x) if ($x['title'] === $t) return $x; return null; };

ck('the grid is whole weeks of seven', $m['weeks'] && !array_filter($m['weeks'], static fn($w) => count($w) !== 7));
ck('it starts on a Monday and ends on a Sunday', date('N', strtotime($cells[0]['date'])) === '1' && date('N', strtotime(end($cells)['date'])) === '7');
ck('March 2027 runs Mon 1 Mar to Sun 4 Apr', $cells[0]['date'] === '2027-03-01' && end($cells)['date'] === '2027-04-04' && count($m['weeks']) === 5);
ck('days of the next month are in the grid, marked as outside it', $day('2027-04-01')['in_month'] === false && $day('2027-03-31')['in_month'] === true);
ck('today is marked', $day('2027-03-10')['today'] === true && $day('2027-03-11')['today'] === false && $m['today'] === '2027-03-10');
ck('label, previous and next month', $m['label'] === 'March 2027' && $m['prev'] === '2027-02' && $m['next'] === '2027-04');

$c1 = $find('2027-03-30', "Camp $sfx"); $c2 = $find('2027-03-31', "Camp $sfx"); $c3 = $find('2027-04-02', "Camp $sfx");
ck('a multi-day event is on every day it runs, into the next month\'s days', $c1 && $c2 && $c3 && !$find('2027-04-03', "Camp $sfx"));
ck('its first day starts it; the rest continue it', $c1['continues'] === false && $c2['continues'] === true && $c3['continues'] === true);
ck('it carries its whole span', $c2['starts'] === '2027-03-30' && $c2['ends'] === '2027-04-02');
$apr = SiteEvents::month(null, '2027-04', $now);
$aprCamp = null; foreach (array_merge(...$apr['weeks']) as $c) if ($c['date'] === '2027-04-01') foreach ($c['events'] as $x) if ($x['title'] === "Camp $sfx") $aprCamp = $x;
ck('April\'s grid shows it continuing from March', $aprCamp && $aprCamp['continues'] === true);

$g1 = $find('2027-03-20', "Gates Forum $sfx"); $g2 = $find('2027-03-21', "Gates Forum $sfx");
ck('Africa GATES events are in the grid, opened on their site', $g1 && $g2 && $g1['source'] === 'gates' && $g1['external'] === true
   && $g1['url'] === 'https://afg.afrovanguard.org.ng/events/forum' && $g1['time'] === '09:00' && $g2['continues'] === true);
$th = $find('2027-03-12', "Town Hall $sfx");
ck('our own events link to their page on this site', $th && $th['external'] === false && $th['source'] === 'av' && str_contains($th['url'], '/events/' . $pub['slug']));
$d12 = array_column($day('2027-03-12')['events'], 'title');
ck('a day is in time order', array_search("Early $sfx", $d12, true) < array_search("Town Hall $sfx", $d12, true));
ck('the count is events starting this month, not each day they run (town hall, early, camp, called off, Gates forum)', $m['count'] === 5);
$cnt = static fn(array $mm, string $t): int => count(array_filter(array_merge(...array_map(static fn($c) => $c['events'], array_merge(...$mm['weeks']))), static fn($x) => $x['title'] === $t && !$x['continues']));
ck('…so a four-day camp counts once', $cnt($m, "Camp $sfx") === 1);

/* The summit, from lib/Summit.php: in its own month, whenever it is. */
$sumYm = date('Y-m', Summit::startsAt());
$sm = SiteEvents::month(null, $sumYm, Summit::startsAt());
$sumDays = []; foreach (array_merge(...$sm['weeks']) as $c) foreach ($c['events'] as $x) if ($x['source'] === 'summit') $sumDays[] = $c['date'];
ck('the summit is on the calendar, on each of its days', count($sumDays) >= 2 && $sumDays[0] === date('Y-m-d', Summit::startsAt()) && end($sumDays) === (string) Summit::facts()['ends']);

/* The month a stranger may ask for. */
ck('a good month is kept', SiteEvents::monthOf('2027-06', $now) === '2027-06');
foreach (['', '2027-13', '2027-00', '27-03', '2027-3', '2019-12', '2031-01', "2027-03'--", '2027-03-01', '../2027'] as $bad) {
    ck("'$bad' falls back to this month", SiteEvents::monthOf($bad, $now) === '2027-03');
}
ck('three years ahead is allowed, four is not', SiteEvents::monthOf('2030-12', $now) === '2030-12' && SiteEvents::monthOf('2031-01', $now) === '2027-03');
ck('no "next" past the last month allowed', SiteEvents::month(null, '2030-12', $now)['next'] === '' && SiteEvents::month(null, '2020-01', $now)['prev'] === '');

/* No event can take the slug "calendar". */
$cal = $mk(['title' => 'calendar', 'starts_at' => '2027-03-25 10:00']);
ck('an event called "calendar" gets a dated slug', ($cal['slug'] ?? '') !== 'calendar' && preg_match('/-\d{8}$/', (string) ($cal['slug'] ?? '')));

/* The page and its route. */
$view = (string) file_get_contents(AV_ROOT . '/events/view.php');
ck('view.php hands /events/calendar/ to the calendar before looking up an event',
   preg_match("~if \(\\\$slug === 'calendar'\) \{\s*require AV_ROOT \. '/events/calendar\.php';\s*exit;~", $view)
   && strpos($view, "'calendar'") < strpos($view, 'SiteEvents::bySlug'));
$page = (string) file_get_contents(AV_ROOT . '/events/calendar.php');
ck('the page reads the month from lib/, never SQL of its own', str_contains($page, 'EventsCalendar::month($viewer, $ym)') && !preg_match('/\b(SELECT|Database::pdo)\b/', $page));
ck('it only looks for a session when the sign-in hint is set', str_contains($page, "(\$_COOKIE[LmsAuth::HINT] ?? '') === '1'"));
ck('a signed-in calendar is never cached for others', str_contains($page, "'private, no-store'"));
ck('the grid is a table with weekday headers', str_contains($page, '<table class="avcal-grid">') && str_contains($page, '<th scope="col">'));
ck('an external event says it opens Africa GATES', str_contains($page, 'opens Africa GATES in a new tab') && str_contains($page, 'rel="noopener"'));
ck('the page never shows a raw error', !str_contains($page, 'getMessage()') || preg_match('/error_log\([^;]*getMessage\(\)/', $page));
$css = (string) file_get_contents(AV_ROOT . '/assets/site/avcal.css');
ck('avcal.css: no hex colour, every colour is a token', !preg_match('/#[0-9a-fA-F]{3,8}\b/', $css));
ck('on a phone a compact grid (numbers and dots) sits above the day (ADR 0078)', (bool) preg_match('/@media \(max-width:760px\)\{[^@]*\.avcal-evrow,\.avcal-bandrow,\.avcal-wki\{display:none\}/', $css) && !preg_match('/@media \(max-width:760px\)\{[^@]*\.avcal-scroll\{display:none\}/', $css));
ck('linked from /events/, the footer and the sitemap', str_contains((string) file_get_contents(AV_ROOT . '/events/index.php'), 'href="/events/calendar/"')
   && str_contains((string) file_get_contents(AV_ROOT . '/partials/avh-chrome.php'), 'href="/events/calendar/"')
   && str_contains((string) file_get_contents(AV_ROOT . '/sitemap.xml'), '<loc>https://afrovanguard.org.ng/events/calendar/</loc>')
   && str_contains((string) file_get_contents(AV_ROOT . '/lib/Sitemap.php'), "['events/calendar/', "));

/* ══ Not just events (ADR 0072): programme sessions, the anniversary, the member's own, birthdays ══ */
require_once AV_ROOT . '/lib/Reminders.php';
$psKeep = Database::metaGet('programme_sessions_cache');
Database::metaSet('programme_sessions_cache', '');
$ps = static fn(string $c, string $a, string $b, string $t) => ['session_id' => "$c-2027", 'code' => $c, 'year' => 2027, 'name' => $c, 'start_date' => $a, 'end_date' => $b, 'theme' => $t, 'cover_url' => '', 'featured' => false];
ProgrammeSessions::useSource(fn (?int $y) => ['ok' => true, 'sessions' => [
    $ps('TONI', '2027-01-11', '2027-04-04', ''),
    $ps('MEDI', '2027-04-19', '2027-07-11', 'Train the trainers'),
    $ps('SUMMER', '2027-07-19', '2027-09-12', ''),
], 'year_sessions' => []]);
ck('only the sessions that touch the dates asked for', array_column(EventsCalendar::sessions('2027-03-29', '2027-05-02', $now), 'title') === ['Toni 2027', 'Medi 2027']
   && array_column(EventsCalendar::sessions('2027-08-01', '2027-08-31', $now), 'title') === ['Summer 2027']);

$apr = EventsCalendar::month(null, '2027-04', $now);
$aprDays = []; foreach (array_merge(...$apr['weeks']) as $c) $aprDays[$c['date']] = $c;
$titlesOn = static fn(array $days, string $d): array => array_column($days[$d]['events'] ?? [], 'title');
ck('the month\'s place in the programme year: session, break, session, named as people say them', array_column($apr['sessions'], 'title') === ['Toni 2027', 'Break', 'Medi 2027']
   && array_column($apr['sessions'], 'kind') === ['session', 'break', 'session'] && $apr['sessions'][0]['weeks'] === 12
   && $apr['sessions'][1]['start_date'] === '2027-04-05' && $apr['sessions'][1]['end_date'] === '2027-04-18' && $apr['sessions'][1]['weeks'] === 2);
ck('a band runs across each week a session covers', count($apr['bands']) === count($apr['weeks'])
   && $apr['bands'][0][0]['title'] === 'Toni 2027' && $apr['bands'][0][0]['week'] === 12 && $apr['bands'][0][0]['of'] === 12
   && $apr['bands'][0][0]['from'] === 0 && $apr['bands'][0][0]['to'] === 6 && $apr['bands'][0][0]['ends'] === true);
ck('the fortnight between sessions is a break band, not a session', count($apr['bands'][1]) === 1 && $apr['bands'][1][0]['kind'] === 'break' && $apr['bands'][1][0]['of'] === 2
   && $apr['bands'][2][0]['kind'] === 'break' && $apr['bands'][2][0]['ends'] === true && $apr['bands'][0][0]['kind'] === 'session' && count($apr['bands'][0]) === 1);
ck('the break ends the day before the next session, not on it', count($apr['bands'][3]) === 1 && $apr['bands'][3][0]['kind'] === 'session');
$aug = EventsCalendar::month(null, '2027-08', $now);
ck('a month inside one session shows only that session, no break', array_column($aug['sessions'], 'title') === ['Summer 2027']);
$oct = EventsCalendar::month(null, '2027-10', $now);
ck('after the last session known, no break is invented', $oct['sessions'] === [] && !array_filter($oct['bands']));
ck('Medi starts its band in its first week', $apr['bands'][3][0]['title'] === 'Medi 2027' && $apr['bands'][3][0]['week'] === 1 && $apr['bands'][3][0]['starts'] === true);
$jan = EventsCalendar::month(null, '2027-01', $now);
$janWk = []; foreach ($jan['bands'] as $row) foreach ($row as $b) if ($b['title'] === 'Toni 2027') $janWk[] = $b['week'];
ck('each row of a session shows its own week number, never the same twice', count($janWk) === 3 && $janWk === array_values(array_unique($janWk)) && $janWk[0] === 1 && $janWk[1] === 2);
ck('the calendar page says projects are on it', str_contains((string) file_get_contents(AV_ROOT . '/events/calendar.php'), 'projects such as LCASP'));
ck('a session\'s last and first day are in the agenda', in_array('Toni 2027 ends', $titlesOn($aprDays, '2027-04-04'), true) && in_array('Medi 2027 begins', $titlesOn($aprDays, '2027-04-19'), true));
$mb = array_values(array_filter($aprDays['2027-04-19']['events'], static fn($x) => $x['title'] === 'Medi 2027 begins'))[0];
ck('…marked as programme, with its weeks and dates, and no description', $mb['source'] === 'programme' && $mb['tag'] === 'Programme' && $mb['note'] === '12 weeks · 19 Apr – 11 Jul');
ck('…in the agenda only: the band already shows it in the grid', $mb['grid'] === false && $aprDays['2027-04-15']['events'] === []);
ProgrammeSessions::useSource(fn (?int $y) => ['ok' => true, 'sessions' => [$ps('TONI', '2027-01-11', '2027-01-31', ''), $ps('MEDI', '2027-04-05', '2027-06-27', '')], 'year_sessions' => []]);
Database::metaSet('programme_sessions_cache', '');
$mar = EventsCalendar::month(null, '2027-03', $now);
ck('a month that falls wholly between two sessions shows the break', array_column($mar['sessions'], 'kind') === ['break'] && $mar['sessions'][0]['start_date'] === '2027-02-01'
   && $mar['bands'][1][0]['kind'] === 'break');
ProgrammeSessions::useSource(fn (?int $y) => ['ok' => true, 'sessions' => [
    $ps('TONI', '2027-01-11', '2027-04-04', ''), $ps('MEDI', '2027-04-19', '2027-07-11', 'Train the trainers'), $ps('SUMMER', '2027-07-19', '2027-09-12', ''),
], 'year_sessions' => []]);
Database::metaSet('programme_sessions_cache', '');
$jun = EventsCalendar::month(null, '2027-06', $now);
ck('a session is not marked as beginning on every day it runs', !array_filter(array_merge(...array_map(static fn($c) => $c['events'], array_merge(...$jun['weeks']))), static fn($x) => $x['source'] === 'programme'));
ProgrammeSessions::useSource(fn (?int $y) => null);
Database::metaSet('programme_sessions_cache', '');
ck('with CACENTRE unreachable the calendar still draws, without sessions', EventsCalendar::month(null, '2027-04', $now)['sessions'] === []);

$nov = EventsCalendar::month(null, '2027-11', $now);
$novDays = []; foreach (array_merge(...$nov['weeks']) as $c) $novDays[$c['date']] = $c;
$ann = array_values(array_filter($novDays['2027-11-09']['events'], static fn($x) => $x['source'] === 'anniversary'));
ck('the anniversary is on 9 November, for everyone', count($ann) === 1 && $ann[0]['title'] === 'Afrovanguard Anniversary' && $ann[0]['note'] === '10 years since 2017');
$allNov = array_merge(...array_map(static fn($c) => $c['events'], array_merge(...$nov['weeks'])));
$sources = [];
foreach (['2027-01', '2027-10', '2027-11', '2027-12'] as $hm) foreach (EventsCalendar::month(null, $hm, $now)['weeks'] as $w) foreach ($w as $d) foreach ($d['events'] as $x) $sources[$x['source']] = true;
ck('of the holidays, only the anniversary (no New Year, Independence Day or Christmas)', !array_diff(array_keys($sources), ['anniversary', 'av', 'gates', 'summit', 'programme']));

/* People: a viewer, and members who chose who sees their birthday. */
$pdo = Database::pdo();
MemberDetails::ensure(); Birthdays::ensure();
$mkU = static function (string $name, string $bday, string $show, string $role = 'student') use ($pdo, $sfx): int {
    $em = strtolower(preg_replace('/\W+/', '', $name)) . ".$sfx@example.test";
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, birthday) VALUES (?,?,'x',?,'active',?)")->execute([$name, $em, $role, $bday]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO member_details (user_id, birthday_show, updated_at) VALUES (?,?,?)')->execute([$id, $show, date('c')]);
    /* The database is shared: a row another test left for a reused id must not make this person team. */
    MemberVerification::ensure();
    $pdo->prepare('DELETE FROM member_profiles WHERE user_id = ?')->execute([$id]);
    MemberVerification::forget($id);
    ck("fixture $name is team only by role", LmsAuth::isOrgMember($pdo->query('SELECT * FROM lms_users WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC)) === ($role === 'member'));
    return $id;
};
$vId = $mkU("Viewer $sfx Ade", '11-20', 'office');
$aId = $mkU("Adaeze $sfx Okafor", '11-12', 'community');
$tId = $mkU("Tunde $sfx Bello", '11-13', 'team');
$oId = $mkU("Ola $sfx Private", '11-14', 'office');
$lId = $mkU("Leap $sfx Born", '02-29', 'community');
$wId = $mkU("Worker $sfx Staff", '', 'office', 'member');
av_team_ensure($pdo);
$pdo->prepare('INSERT INTO team (name, email, birthday, active) VALUES (?,?,?,1)')->execute(["Teammate $sfx Directory", "teamdir.$sfx@example.test", '11-15']);
$pdo->prepare('INSERT INTO team (name, email, birthday, active) VALUES (?,?,?,1)')->execute(["Adaeze $sfx Okafor", "adaeze{$sfx}okafor.$sfx@example.test", '11-12']);
$row = static fn(int $id): array => $pdo->query('SELECT * FROM lms_users WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
$bdays = static function (?array $u, string $ym) use ($now): array {
    $out = [];
    foreach (EventsCalendar::month($u, $ym, $now)['weeks'] as $w) foreach ($w as $d) foreach ($d['events'] as $x) if ($x['source'] === 'birthday') $out[] = $d['date'] . ' ' . $x['title'];
    return $out;
};
$vis = $bdays(null, '2027-11');
$mem = $bdays($row($vId), '2027-11');
$team = $bdays($row($wId), '2027-11');
ck('a visitor sees no birthdays', $vis === []);
ck('a member sees their own birthday', in_array('2027-11-20 Your birthday', $mem, true));
ck('…and one shared with the whole community, as first name and initial', in_array("2027-11-12 Adaeze O.’s birthday", $mem, true));
ck('…but not one shared only with the team, nor one kept to the office', !preg_grep("/Tunde $sfx|Ola $sfx/", $mem) && !preg_grep('/^2027-11-1[34] /', $mem));
ck('…nor the Team directory\'s', !preg_grep('/Teammate/', $mem));
ck('the team sees the team-only birthday and the Team directory\'s', in_array('2027-11-13 Tunde B.’s birthday', $team, true) && in_array('2027-11-15 Teammate D.’s birthday', $team, true));
ck('a birthday kept to the office is shown to nobody but its owner', !preg_grep('/2027-11-14 /', $team) && in_array('2027-11-14 Your birthday', $bdays($row($oId), '2027-11'), true));
ck('someone in both the members and the Team directory is shown once', count(preg_grep('/Adaeze/', $team)) === 1);
ck('29 February is kept on the 28th in other years', in_array("2027-02-28 Leap B.’s birthday", $bdays($row($vId), '2027-02'), true));
$linked = 0; foreach (EventsCalendar::month($row($vId), '2027-11', $now)['weeks'] as $w) foreach ($w as $d) foreach ($d['events'] as $x) if ($x['source'] === 'birthday' && $x['url'] !== '') $linked++;
ck('a birthday is not a link', $linked === 0);

/* The member's own schedule. */
$rid = Reminders::add($vId, "Send the volunteer list $sfx", '2027-03-15 10:00');
$mine = []; foreach (EventsCalendar::month($row($vId), '2027-03', $now)['weeks'] as $w) foreach ($w as $d) foreach ($d['events'] as $x) if (str_contains($x['title'], "volunteer list $sfx")) $mine[] = $x + ['on' => $d['date']];
ck('a member\'s reminder is on their calendar, on its day and time', count($mine) === 1 && $mine[0]['on'] === '2027-03-15' && $mine[0]['time'] === '10:00');
ck('…marked as theirs alone, and opening in their portal', $mine[0]['source'] === 'mine' && $mine[0]['audience'] === 'mine' && $mine[0]['tag'] === 'Reminder' && $mine[0]['url'] === '/portal/#tools');
$seen = static function (?array $u) use ($now, $sfx): bool { foreach (EventsCalendar::month($u, '2027-03', $now)['weeks'] as $w) foreach ($w as $d) foreach ($d['events'] as $x) if (str_contains($x['title'], "volunteer list $sfx")) return true; return false; };
ck('nobody else sees it: not a visitor, not another member, not the team', !$seen(null) && !$seen($row($aId)) && !$seen($row($wId)));
$th = 0; foreach (EventsCalendar::month($row($vId), '2027-03', $now)['weeks'] as $w) foreach ($w as $d) foreach ($d['events'] as $x) if ($x['title'] === "Town Hall $sfx") $th++;
ck('an event is shown once to a signed-in member, though their own feed carries it too', $th === 1);
ck('short names', EventsCalendar::shortName('Adaeze Ngozi Okafor') === 'Adaeze O.' && EventsCalendar::shortName('Cher') === 'Cher' && EventsCalendar::shortName('  ') === 'A member');

/* ── The 2027 calendar's dated items, as events the office can edit (migration 0036) ── */
$m36 = (require AV_ROOT . '/db/migrations/0036_summer_2027_dated_events.php')['up'];
$s36 = static fn() => $pdo->query("SELECT id, title, starts_at, ends_at, all_day, status, audience FROM av_site_events WHERE starts_at LIKE '2027-08-%' AND created_by = 'migration 0036' ORDER BY starts_at")->fetchAll(PDO::FETCH_ASSOC);
$keep36 = array_column($s36(), 'id');
$m36($pdo, $pdo, 'sqlite');
$m36($pdo, $pdo, 'sqlite');
$got = $s36();
ck('0036 adds the summer training and the 28 August awards once, however often it runs', count($got) === 2
   && $got[0]['title'] === 'Children’s Summer Training' && substr($got[0]['starts_at'], 0, 10) === '2027-08-02' && substr((string) $got[0]['ends_at'], 0, 10) === '2027-08-27'
   && substr($got[1]['starts_at'], 0, 10) === '2027-08-28' && str_contains($got[1]['title'], 'Incorruptible Child Award'));
ck('…published, public and all day, so everyone sees them', !array_filter($got, static fn($r) => $r['status'] !== 'published' || $r['audience'] !== 'public' || (int) $r['all_day'] !== 1));
$aug27 = []; foreach (EventsCalendar::month(null, '2027-08', $now)['weeks'] as $w) foreach ($w as $d) foreach ($d['events'] as $x) if ($x['source'] === 'av') $aug27[$d['date']][] = $x['title'];
ck('…and on the calendar: the training on each of its days, the awards on the 28th', in_array('Children’s Summer Training', $aug27['2027-08-16'] ?? [], true)
   && !in_array('Children’s Summer Training', $aug27['2027-08-28'] ?? [], true) && count(array_filter($aug27['2027-08-28'] ?? [], static fn($t) => str_contains($t, 'Principal Awards'))) === 1);
foreach ($got as $r) if (!in_array($r['id'], $keep36)) $pdo->prepare('DELETE FROM av_site_events WHERE id = ?')->execute([$r['id']]);

$page = (string) file_get_contents(AV_ROOT . '/events/calendar.php');
ck('the page draws the bands, one line for the programme year, and the new kinds in its key', str_contains($page, 'class="avcal-bandrow"') && str_contains($page, 'class="avcal-overview"') && !str_contains($page, 'avcal-sessions')
   && str_contains($page, "' avcal-band--' . \$b['kind']") && substr_count($page, "static fn(\$x) => \$x['grid'] ?? true") === 2
   && str_contains($page, "foreach (array_slice(\$inCell, 0,")
   && str_contains($page, 'avcal-key--prog') && str_contains($page, 'avcal-key--mine') && str_contains($page, 'avcal-key--bday'));
ck('the key shows "Yours" and "Birthday" only to someone signed in', (bool) preg_match('~<\?php if \(\$viewer\): \?>\s*<li><span class="avcal-key avcal-key--mine"~', $page));
ck('an item with nowhere to go is plain text, not a link', str_contains($page, "'<span class=\"' . \$cls . '\">'"));

$pdo->prepare('DELETE FROM user_reminders WHERE id = ?')->execute([$rid]);
foreach ([$vId, $aId, $tId, $oId, $lId, $wId] as $id) { foreach (['DELETE FROM member_details WHERE user_id = ?', 'DELETE FROM lms_users WHERE id = ?'] as $q) $pdo->prepare($q)->execute([$id]); }
$pdo->prepare('DELETE FROM team WHERE email IN (?, ?)')->execute(["teamdir.$sfx@example.test", "adaeze{$sfx}okafor.$sfx@example.test"]);
ProgrammeSessions::useSource(null);
Database::metaSet('programme_sessions_cache', (string) ($psKeep ?? ''));

foreach ([$pub, $camp, $mem, $org, $dft, $can, $early, $cal] as $ev) if (!empty($ev['id'])) Database::pdo()->prepare('DELETE FROM av_site_events WHERE id = ?')->execute([(int) $ev['id']]);
AvEvents::useFetcher(null);
@unlink($cache);
if ($keep !== null) file_put_contents($cache, $keep);
