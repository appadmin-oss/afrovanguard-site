<?php
/**
 * tests/onecalendar.test.php — events and projects in one calendar (ADR 0076).
 *
 * Pinned: SiteEvents::listFor() returns projects with dates beside the events, in the same
 * shape, so every list of what is coming (the /events/ list, the home rail, the portal's
 * Today and its calendar, the .ics subscription, the month page) reads one source. Who sees
 * a project is ProjectCalendar's rule (ADR 0074): a visitor only public ones. The Google
 * Calendar embed (a second calendar) is gone from /events/.
 */
declare(strict_types=1);

$pdo = Database::pdo();
WorkProjects::ensure();
PublicProjects::ensure();
ProjectCalendar::ensure();
SiteEvents::ensure();
MemberVerification::ensure();
$sfx = bin2hex(random_bytes(4));

$email = "lead.oc.$sfx@example.org";
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, role, created_at) VALUES (?,?,'','active','member',?)")->execute(["Lead $sfx", $email, gmdate('Y-m-d H:i:s')]);
$lid = (int) $pdo->lastInsertId();
$pdo->prepare('DELETE FROM member_profiles WHERE user_id = ?')->execute([$lid]);
MemberVerification::forget($lid);
$lead = $pdo->query('SELECT * FROM lms_users WHERE id = ' . $lid)->fetch(PDO::FETCH_ASSOC);
ck('onecalendar: fixture: the member may see projects', WorkProjects::allowed($lead));

$sts = 0;
foreach (WorkProjects::parents() as $id0 => $name) if (stripos((string) $name, 'Street') !== false) $sts = (int) $id0;
/* Dates relative to today (Lagos), inside the two years ahead the lists look. */
$tz = new DateTimeZone(SiteEvents::TZ);
$day = static fn(int $n): string => (new DateTimeImmutable('today', $tz))->modify(($n >= 0 ? '+' : '') . $n . ' days')->format('Y-m-d');
$mkP = static function (string $title, string $from, string $to) use ($pdo, $lid, $sts): int {
    return (int) (WorkProjects::create($pdo, $lid, ['title' => $title, 'parent_id' => $sts, 'starts_on' => $from, 'ends_on' => $to, 'location' => 'Ikotun'])['id'] ?? 0);
};
$annT = "Summer School $sfx"; $memT = "Members Drive $sfx"; $oneT = "Open Day $sfx";
$ann = $mkP($annT, $day(40), $day(80));     // announced: public
$mem = $mkP($memT, $day(45), $day(60));     // never announced: members only
$one = $mkP($oneT, $day(50), '');           // one day, announced
ck('onecalendar: fixtures: three dated projects', $ann > 0 && $mem > 0 && $one > 0);
ck('onecalendar: fixtures: two announced', ProjectCalendar::show($pdo, $ann, true, "staff.oc.$sfx@example.org")['ok'] && ProjectCalendar::show($pdo, $one, true, "staff.oc.$sfx@example.org")['ok']);

$evT = "Town Hall $sfx";
$ev = SiteEvents::save(['title' => $evT, 'starts_at' => $day(42) . ' 16:00', 'audience' => 'public', 'status' => 'published', 'category' => 'Community'], 'test');
ck('onecalendar: fixture: a public event between them', $ev['ok']);

$byTitle = static fn(array $l, string $t): ?array => array_values(array_filter($l, static fn($e) => $e['title'] === $t))[0] ?? null;
$titles = static fn(array $l): array => array_column($l, 'title');

/* ── One list: events and projects together ── */
$anon = SiteEvents::listFor(null, 'upcoming', 50);
$p = $byTitle($anon, $annT);
ck('onecalendar: a visitor\'s list has the announced project beside the events', $p !== null && $byTitle($anon, $evT) !== null);
ck('onecalendar: …but never a members-only project', $byTitle($anon, $memT) === null);
ck('onecalendar: …in date order with the events (project 40 days out, event 42)', ($i = array_search($annT, $titles($anon), true)) !== false && ($j = array_search($evT, $titles($anon), true)) !== false && $i < $j);
ck('onecalendar: a project is shaped as the lists expect', $p['source'] === 'project' && $p['category'] === 'Project' && $p['all_day'] === true
   && $p['date'] === $day(40) && $p['last'] === $day(80) && $p['time'] === '' && $p['location'] === 'Ikotun' && $p['cancelled'] === false);
ck('onecalendar: …said as a span of days', str_contains($p['when'], ' – ') && str_ends_with($p['when'], (new DateTimeImmutable($day(80)))->format('j M Y')));
ck('onecalendar: …named for its expression', str_contains($p['host'], 'Street') && str_contains($p['excerpt'], 'project'));
ck('onecalendar: …with no Join, Reserve or Add-to-calendar a project does not have', $p['join_open'] === false && $p['rsvp'] === '' && $p['calendar'] === '');
ck('onecalendar: …and a link that goes somewhere on this site', str_starts_with($p['url'], '/'));
$o = $byTitle($anon, $oneT);
ck('onecalendar: a project with no end is one day', $o !== null && $o['last'] === $day(50) && !str_contains($o['when'], ' – '));
$memberList = SiteEvents::listFor($lead, 'upcoming', 50);
ck('onecalendar: a member\'s list has the members-only project too, marked', ($m = $byTitle($memberList, $memT)) !== null && $m['audience'] === 'members');

/* ── Running, and over ── */
$at = static fn(string $d): int => (new DateTimeImmutable($d . ' 12:00', $tz))->getTimestamp();
$mid = ProjectCalendar::listFor($pdo, null, 'upcoming', $at($day(60)));
ck('onecalendar: while it runs it is "ongoing" and still upcoming', ($x = $byTitle($mid, $annT)) !== null && $x['ongoing'] === true);
ck('onecalendar: before it starts it is not ongoing', $p['ongoing'] === false);
$after = $at($day(81));
ck('onecalendar: the day after its last it leaves "upcoming"…', $byTitle(ProjectCalendar::listFor($pdo, null, 'upcoming', $after), $annT) === null);
ck('onecalendar: …and is in "past", no longer ongoing', ($x = $byTitle(ProjectCalendar::listFor($pdo, null, 'past', $after), $annT)) !== null && $x['ongoing'] === false);
ck('onecalendar: on its last day it is still upcoming', $byTitle(ProjectCalendar::listFor($pdo, null, 'upcoming', $at($day(80))), $annT) !== null);

/* ── The portal calendar: first and last day ── */
$items = SiteEvents::calendarItems($lead, $day(0), $day(100));
$pi = array_values(array_filter($items, static fn($i) => $i['kind'] === 'project' && str_starts_with($i['title'], $annT)));
ck('onecalendar: the portal calendar has the project\'s first and last day', count($pi) === 2 && $pi[0]['title'] === "$annT starts" && $pi[0]['date'] === $day(40)
   && $pi[1]['title'] === "$annT ends" && $pi[1]['date'] === $day(80));
$po = array_values(array_filter($items, static fn($i) => $i['kind'] === 'project' && str_starts_with($i['title'], $oneT)));
ck('onecalendar: a one-day project is one entry, under its own name', count($po) === 1 && $po[0]['title'] === $oneT);
$cut = SiteEvents::calendarItems($lead, $day(70), $day(100));
ck('onecalendar: a range holding only its last day shows only "ends"', array_column(array_filter($cut, static fn($i) => str_starts_with($i['title'], $annT)), 'title') === ["$annT ends"]);
ck('onecalendar: the portal calendar gives a member the members-only project', (bool) array_filter($items, static fn($i) => $i['title'] === "$memT starts"));

/* ── The subscription (.ics) ── */
$ics = SiteEvents::ics();
$flat = str_replace("\r\n ", '', $ics);
ck('onecalendar: the .ics is "Afrovanguard calendar"', str_contains($flat, 'X-WR-CALNAME:Afrovanguard calendar'));
ck('onecalendar: the .ics carries the public project as an all-day span', str_contains($flat, "SUMMARY:$annT") && str_contains($flat, 'DTSTART;VALUE=DATE:' . str_replace('-', '', $day(40)))
   && str_contains($flat, 'DTEND;VALUE=DATE:' . str_replace('-', '', $day(81))) && str_contains($flat, 'UID:project-' . $ann . '@') && str_contains($flat, 'CATEGORIES:Project'));
ck('onecalendar: …and never a members-only project', !str_contains($flat, $memT));
ck('onecalendar: …nor one taken off the calendar', ProjectCalendar::show($pdo, $one, false, "staff.oc.$sfx@example.org")['ok'] && !str_contains(str_replace("\r\n ", '', SiteEvents::ics()), $oneT)
   && $byTitle(SiteEvents::listFor(null, 'upcoming', 50), $oneT) === null);

/* ── The pages read the one list ── */
$read = static fn(string $f): string => (string) file_get_contents(AV_ROOT . '/' . $f);
$evp = $read('events/index.php');
ck('onecalendar: /events/ has no second (Google) calendar', !str_contains($evp, '<iframe') && !str_contains($evp, 'av_workspace_embeds'));
ck('onecalendar: /events/ filters the one list by Projects too', str_contains($evp, 'data-v="Project">Projects<') && str_contains($evp, 'Events and projects, in one calendar.'));
$avev = $read('assets/site/avev.js');
ck('onecalendar: the /events/ list knows the Project category', str_contains($avev, "'Community', 'Project']"));
ck('onecalendar: a project card opens on this site, not a new tab', str_contains($avev, "own: x.source === 'av' || x.source === 'project'"));
ck('onecalendar: the home rail tags a project "Project"', str_contains($read('assets/site/avh.js'), "proj ? 'Project' : 'Event'"));
ck('onecalendar: Today lists them in its one list, as "Coming up"', str_contains($read('portal/views/today.php'), '<ol class="hv-list" aria-labelledby="hvEvH">'));
ck('onecalendar: …and the week strip leaves projects to that list', str_contains($read('portal/home.js'), 'project: 1'));
ck('onecalendar: the portal agenda gives projects a colour', str_contains($read('portal/avp.js'), "project: 'indigo'"));
ck('onecalendar: the month page is "Calendar", not "Events calendar"', str_contains($read('events/calendar.php'), "\$title       = 'Calendar · '"));
require_once AV_ROOT . '/partials/avh-chrome.php';
ck('onecalendar: the footer links "Calendar"', str_contains(avh_chrome_html()['foot'], '<a href="/events/calendar/">Calendar</a>'));

/* ── Cover photos ── */
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$staff = "staff.oc.$sfx@example.org";
$audits = static function (string $action, int $pid) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?');
    $st->execute([$action, 'project:' . $pid]);
    return (int) $st->fetchColumn();
};
$img = static fn(int $pid): string => (string) ($byTitle(ProjectCalendar::listFor($pdo, $lead, 'upcoming'), [$ann => $annT, $mem => $memT, $one => $oneT][$pid])['image'] ?? 'missing');
ck('onecalendar: a project with no photo shows none (the date panel)', $img($ann) === '');
$r = ProjectCalendar::setCover($pdo, $ann, '/uploads/projects/cover.jpg', $email);
ck('onecalendar: somebody on the project never sets its cover (own_record)', !$r['ok'] && $r['code'] === 'own_record' && ProjectCalendar::coverSet($pdo, $ann) === '');
ck('onecalendar: nor on a project that does not exist', ProjectCalendar::setCover($pdo, 999999999, '/x.jpg', $staff)['code'] === 'not_found');
foreach (['http://insecure.example/a.jpg', 'javascript:alert(1)', '//evil.example/a.jpg', '/a b.jpg', "/a\".jpg"] as $bad)
    ck("onecalendar: a cover link like '$bad' is refused", ProjectCalendar::setCover($pdo, $ann, $bad, $staff)['code'] === 'invalid' && ProjectCalendar::coverSet($pdo, $ann) === '');
$r = ProjectCalendar::setCover($pdo, $ann, '/uploads/projects/cover.jpg', $staff);
ck('onecalendar: staff set the cover, audited', $r['ok'] && ProjectCalendar::coverSet($pdo, $ann) === '/uploads/projects/cover.jpg' && $audits('project_cover_set', $ann) === 1);
ck('onecalendar: setting the same cover again changes nothing and logs nothing', ProjectCalendar::setCover($pdo, $ann, '/uploads/projects/cover.jpg', $staff)['unchanged'] === true && $audits('project_cover_set', $ann) === 1);
ck('onecalendar: the list shows the project with its cover', $img($ann) === '/uploads/projects/cover.jpg');
ck('onecalendar: …for a visitor too', ($byTitle(SiteEvents::listFor(null, 'upcoming', 50), $annT)['image'] ?? '') === '/uploads/projects/cover.jpg');
ck('onecalendar: an https:// link is a cover too', ProjectCalendar::setCover($pdo, $mem, 'https://images.example.org/a.jpg', $staff)['ok'] && $img($mem) === 'https://images.example.org/a.jpg');

/* A record's own photograph: only once the record is published, and only when staff set none. */
$pdo->prepare('INSERT INTO work_project_evidence (project_id, kind, url, caption, uploaded_by, created_at) VALUES (?,?,?,?,?,?)')->execute([$one, 'photo', '/uploads/projects/record.jpg', 'Group', $lid, gmdate('Y-m-d H:i:s')]);
$eid = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO work_evidence_public (evidence_id, shown_by, shown_at) VALUES (?,?,?)')->execute([$eid, $lid, gmdate('Y-m-d H:i:s')]);
$pdo->prepare('INSERT INTO work_project_evidence (project_id, kind, url, caption, uploaded_by, created_at) VALUES (?,?,?,?,?,?)')->execute([$one, 'photo', '/uploads/projects/later.jpg', 'Later', $lid, gmdate('Y-m-d H:i:s')]);
$eid2 = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO work_evidence_public (evidence_id, shown_by, shown_at) VALUES (?,?,?)')->execute([$eid2, $lid, gmdate('Y-m-d H:i:s')]);
ProjectCalendar::show($pdo, $one, true, $staff);
ck('onecalendar: an unpublished record\'s photo is never the cover', (ProjectCalendar::covers($pdo, [$one])[$one] ?? '') === '');
$pdo->prepare("INSERT INTO work_project_public (project_id, state, decided_by, decided_at) VALUES (?, 'published', ?, ?)")->execute([$one, $staff, gmdate('Y-m-d H:i:s')]);
ck('onecalendar: a published record\'s first public photo is its cover', (ProjectCalendar::covers($pdo, [$one])[$one] ?? '') === '/uploads/projects/record.jpg');
ProjectCalendar::setCover($pdo, $one, '/uploads/projects/chosen.jpg', $staff);
ck('onecalendar: …but the photo staff set comes first', ProjectCalendar::covers($pdo, [$one])[$one] === '/uploads/projects/chosen.jpg');
$r = ProjectCalendar::setCover($pdo, $one, '', $staff);
ck('onecalendar: removing the cover is audited, and the record\'s photo shows again', $r['ok'] && $audits('project_cover_remove', $one) === 1 && ProjectCalendar::covers($pdo, [$one])[$one] === '/uploads/projects/record.jpg');
$pdo->prepare('DELETE FROM work_project_public WHERE project_id = ?')->execute([$one]);
foreach ([$eid, $eid2] as $x) { $pdo->prepare('DELETE FROM work_evidence_public WHERE evidence_id = ?')->execute([$x]); $pdo->prepare('DELETE FROM work_project_evidence WHERE id = ?')->execute([$x]); }
ck('onecalendar: the Studio queue says which cover staff set', (static function () use ($pdo, $ann): bool {
    foreach (PublicProjects::queue($pdo, 'draft') as $q) if ((int) $q['id'] === $ann) return $q['cover_url'] === '/uploads/projects/cover.jpg';
    return false; })());

/* The Studio action: management only, own record refused before it acts, then the page draws it. */
$api = $read('admin/api.php');
ck('onecalendar: project_cover is management-only', (bool) preg_match("~managementOnly = \[[^\]]*'project_cover'~s", $api));
ck('onecalendar: …refuses an own record before it changes anything', (bool) preg_match("~case 'project_cover':.{0,400}ownBlocks.{0,300}ProjectCalendar::setCover~s", $api));
$app = $read('admin/app.js');
ck('onecalendar: the Studio row offers Add, Change and Remove cover photo', str_contains($app, "'Change cover photo' : 'Add cover photo'") && str_contains($app, '>Remove cover photo<') && str_contains($app, "post('project_cover', { id: id, url: url })"));
ck('onecalendar: …and asks before removing it', str_contains($app, "ask('Remove this project\\'s cover photo?'"));
ck('onecalendar: the public card shows the cover photo when there is one', str_contains($avev, "e.image ? ' avev-pc--photo' : ''") && str_contains($read('assets/site/avev.css'), '.avev-pc--photo>.avev-pc-img{'));
ck('onecalendar: the date panel uses lining numerals, not Cormorant\'s old-style ones', str_contains($read('assets/site/avev.css'), 'font-variant-numeric:lining-nums'));

/* ── Tidy ── */
foreach ([$ann, $mem, $one] as $id) foreach (['DELETE FROM work_project_cover WHERE project_id = ?', 'DELETE FROM work_project_calendar WHERE project_id = ?', 'DELETE FROM work_project_people WHERE project_id = ?', 'DELETE FROM work_projects WHERE id = ?'] as $sql) $pdo->prepare($sql)->execute([$id]);
if (!empty($ev['event']['id'])) $pdo->prepare('DELETE FROM av_site_events WHERE id = ?')->execute([(int) $ev['event']['id']]);

/* ── A clean list (the owner: "This is not clean") ── */
$css = $read('assets/site/avev.css');
ck('onecalendar: a card\'s "Hosted by" line is its own class, never the big "Host with us" section', str_contains($read('assets/site/avev.js'), "el('span', 'avev-hosted', 'Hosted by '")
   && str_contains($css, '.avev-hosted{margin-top:6px;') && !str_contains($css, '.avev-host{margin-top:6px;'));
ck('onecalendar: on a phone the categories are one row that scrolls, not a ragged wrap', str_contains($css, '.avev-chips{flex-wrap:nowrap;overflow-x:auto;'));
ck('onecalendar: …inside a bar that cannot be pushed wider than the screen', str_contains($css, '.avev-bar{display:grid;grid-template-columns:minmax(0,1fr);'));
ck('onecalendar: /events/ has two links above the list, not three', substr_count($evp, 'class="avev-full"') === 2 && str_contains($evp, '>View by month<') && str_contains($evp, '>Subscribe to the calendar<'));
