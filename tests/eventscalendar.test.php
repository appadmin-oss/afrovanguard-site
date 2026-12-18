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
ck('the page reads the month from lib/, never SQL of its own', str_contains($page, 'SiteEvents::month($viewer, $ym)') && !preg_match('/\b(SELECT|Database::pdo)\b/', $page));
ck('it only looks for a session when the sign-in hint is set', str_contains($page, "(\$_COOKIE[LmsAuth::HINT] ?? '') === '1'"));
ck('a signed-in calendar is never cached for others', str_contains($page, "'private, no-store'"));
ck('the grid is a table with weekday headers', str_contains($page, '<table class="avcal-grid">') && str_contains($page, '<th scope="col">'));
ck('an external event says it opens Africa GATES', str_contains($page, 'opens Africa GATES in a new tab') && str_contains($page, 'rel="noopener"'));
ck('the page never shows a raw error', !str_contains($page, 'getMessage()') || preg_match('/error_log\([^;]*getMessage\(\)/', $page));
$css = (string) file_get_contents(AV_ROOT . '/assets/site/avcal.css');
ck('avcal.css: no hex colour, every colour is a token', !preg_match('/#[0-9a-fA-F]{3,8}\b/', $css));
ck('on a phone the agenda replaces the grid', (bool) preg_match('/@media \(max-width:760px\)\{[^@]*\.avcal-scroll\{display:none\}/', $css));
ck('linked from /events/, the footer and the sitemap', str_contains((string) file_get_contents(AV_ROOT . '/events/index.php'), 'href="/events/calendar/"')
   && str_contains((string) file_get_contents(AV_ROOT . '/partials/avh-chrome.php'), 'href="/events/calendar/"')
   && str_contains((string) file_get_contents(AV_ROOT . '/sitemap.xml'), '<loc>https://afrovanguard.org.ng/events/calendar/</loc>')
   && str_contains((string) file_get_contents(AV_ROOT . '/lib/Sitemap.php'), "['events/calendar/', "));

foreach ([$pub, $camp, $mem, $org, $dft, $can, $early, $cal] as $ev) if (!empty($ev['id'])) Database::pdo()->prepare('DELETE FROM av_site_events WHERE id = ?')->execute([(int) $ev['id']]);
AvEvents::useFetcher(null);
@unlink($cache);
if ($keep !== null) file_put_contents($cache, $keep);
