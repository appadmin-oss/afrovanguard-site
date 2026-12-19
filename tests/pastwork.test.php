<?php
/**
 * tests/pastwork.test.php — Afrovanguard's work from 2017 to 2025, from the Annual Report
 * (lib/PastWork.php), and evidence on a published record by default (ADR 0080).
 *
 *   the rows: each publishable as it stands, under a real expression, no money, the
 *     owner's 2020-2023 partners on exactly those years
 *   the seed: new records wait for review; existing ones get their gaps filled, never
 *     overwritten, and keep their state; twice changes nothing
 *   a record known only by its year shows as the year
 *   evidence: shown when a record is published and when added to a published one; a
 *     hidden one stays hidden; staff show and hide from the Studio, never on their own
 *     project, a photo only with consent confirmed
 *   the wiring: migrations 0040 and 0041, the Studio's action and button
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$pdo = Database::pdo();
Notifications::ensure();
WorkProjects::ensure();
ProjectActivity::ensure();
PublicProjects::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$sfx = bin2hex(random_bytes(4));

/* ══ The rows ═════════════════════════════════════════════════════════════ */

$slugs = array_column((new ReflectionClassConstant('VolunteerProjects', 'SEED'))->getValue(), 0);
$bad = [];
foreach (PastWork::ROWS as $r) {
    if ($r[0] < 2017 || $r[0] > 2025) $bad[] = "year {$r[1]}";
    if (!in_array($r[2], $slugs, true)) $bad[] = "parent {$r[1]}";
    if (!isset(ProjectActivity::EVENT_KINDS[$r[3]])) $bad[] = "kind {$r[1]}";
    if (mb_strlen($r[5]) < PublicProjects::SUMMARY_MIN) $bad[] = "summary {$r[1]}";
    if (preg_match('/[$₦]|\bnaira\b|\bspent\b|\bgenerated\b/iu', $r[5])) $bad[] = "money {$r[1]}";
    foreach (PastWork::partners($r) as $p) if (!isset(ProjectActivity::PARTNER_KINDS[$p[1]])) $bad[] = "partner {$p[0]}";
    if (isset($r[6]['on']) && !preg_match('/^' . $r[0] . '-\d{2}-\d{2}$/', $r[6]['on'])) $bad[] = "date {$r[1]}";
}
ck('rows: every one is publishable as it stands, under a real expression, in 2017-2025, with no money', !$bad, implode(', ', $bad));
$keys = array_map(static fn($r) => PastWork::key(PastWork::title($r)), PastWork::ROWS);
ck('rows: no project-year is listed twice', count($keys) === count(array_unique($keys)));
$names = static fn(array $r): array => array_column(PastWork::partners($r), 0);
$yr = static fn(int $y): array => array_values(array_filter(PastWork::ROWS, static fn($r) => $r[0] === $y));
ck('rows: Damope Studios and Dogman Pet World partner every project from 2020 to 2023',
   (bool) array_filter(PastWork::ROWS, static fn($r) => $r[0] >= 2020 && $r[0] <= 2023)
   && !array_filter(PastWork::ROWS, static fn($r) => $r[0] >= 2020 && $r[0] <= 2023 && (!in_array('Damope Studios', $names($r), true) || !in_array('Dogman Pet World', $names($r), true))));
ck('rows: and no project outside those years',
   !array_filter(PastWork::ROWS, static fn($r) => ($r[0] < 2020 || $r[0] > 2023) && array_intersect(['Damope Studios', 'Dogman Pet World'], $names($r))));
ck('rows: a known day is kept (Business Summit, 17 December 2022)', (bool) array_filter($yr(2022), static fn($r) => ($r[6]['on'] ?? '') === '2022-12-17'));
ck('key: year and name in any order are one record',
   PastWork::key('Alimosho Festival 2018') === PastWork::key('2018 alimosho-festival') && PastWork::key('2019 Refresh Alimosho') !== PastWork::key('2020 Refresh Alimosho'));

/* ══ The seed ════════════════════════════════════════════════════════════ */

$row = static fn(int $y, string $t, int $n = 40, array $x = []): array => [$y, "$t $sfx", 'mediapro', 'workshop', $n, "A test row for $t, long enough to be published on the public record as it stands.", $x];
$rows = [
    $row(2021, 'Seed new', 150),
    $row(2022, 'Seed dated', 70, ['on' => '2022-12-17', 'place' => 'Lagos Theatre, Igando', 'partners' => [['Test Bank', 'company', 'Loans']]]),
    $row(2019, 'Seed existing', 7200),
    $row(2018, 'Seed kept', 10),
];
/* Two records already on the system, as staff typed them: one bare, one complete and published. */
$bare = WorkProjects::create($pdo, 0 + 1, ['title' => "Seed existing $sfx 2019", 'summary' => 'Short.', 'kind' => 'general']);
$pdo->prepare('UPDATE work_projects SET created_by = 0 WHERE id = ?')->execute([$bare['id']]);
$pdo->prepare('DELETE FROM work_project_people WHERE project_id = ?')->execute([$bare['id']]);
$pdo->prepare("INSERT INTO work_projects (title, summary, parent_id, status, starts_on, ends_on, location, kind, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)")
    ->execute(["2018 Seed kept $sfx", str_repeat('Written by staff and kept as it is. ', 3), 0, 'completed', '2018-05-17', '2018-05-17', 'Ikotun', 'collaborative', 0, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s')]);
$kept = (int) $pdo->lastInsertId();
ProjectActivity::ensure();
$pdo->prepare('INSERT INTO work_project_events (project_id, title, kind, on_date, place, summary, attendance, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?)')->execute([$kept, 'The day', 'other', '2018-05-17', 'Ikotun', '', 300, 0, gmdate('Y-m-d H:i:s')]);
$pdo->prepare('INSERT INTO work_project_partners (project_id, name, kind, contribution, url, added_by, created_at) VALUES (?,?,?,?,?,?,?)')->execute([$kept, 'Test Bank', 'company', '', '', 0, gmdate('Y-m-d H:i:s')]);
$pdo->prepare("INSERT INTO work_project_public (project_id, state, decided_by, decided_at) VALUES (?, 'published', 'staff', ?)")->execute([$kept, gmdate('Y-m-d H:i:s')]);
$rows[3][6] = ['partners' => [['Test Bank', 'company', 'Loans'], ['Second Partner', 'organisation', 'Help']]];

$res = PastWork::seed($pdo, $rows);
ck('seed: two added, two existing ones filled in', $res === ['added' => 2, 'updated' => 2, 'unchanged' => 0], json_encode($res));
$byTitle = static function (string $t) use ($pdo): array { $s = $pdo->prepare('SELECT * FROM work_projects WHERE title = ?'); $s->execute([$t]); return $s->fetch(PDO::FETCH_ASSOC) ?: []; };
$new = $byTitle("2021 Seed new $sfx");
ck('seed: a new record is completed, dated to its year, in Alimosho, under its expression',
   $new && $new['status'] === 'completed' && $new['starts_on'] === '2021-01-01' && $new['ends_on'] === '2021-12-31'
   && $new['location'] === PastWork::PLACE && PublicProjects::initiativeOf((int) $new['parent_id']) === 'mediapro');
ck('seed: a 2021 record carries the year\'s partners, so it is collaborative', $new['kind'] === 'collaborative' && PublicProjects::counts($pdo, (int) $new['id'])['partners'] === 2);
ck('seed: it waits for review, not published (staff check it first)', PublicProjects::state($pdo, (int) $new['id'])['state'] === 'asked');
ck('seed: and is ready to publish as it stands', PublicProjects::readiness($pdo, (int) $new['id']) === null);
$c = PublicProjects::counts($pdo, (int) $new['id']);
ck('seed: its event carries the number reached', $c['events'] === 1 && $c['reached'] === 150);
$dated = $byTitle("2022 Seed dated $sfx");
$dc = PublicProjects::counts($pdo, (int) $dated['id']);
ck('seed: a known day and place are used, with its partners and the year\'s, and it is collaborative',
   $dated['starts_on'] === '2022-12-17' && $dated['ends_on'] === '2022-12-17' && $dated['location'] === 'Lagos Theatre, Igando' && $dc['partners'] === 3 && $dated['kind'] === 'collaborative');
$ex = WorkProjects::get($pdo, (int) $bare['id']);
ck('seed: an existing record gets the summary it lacked, kept ahead of the new one', str_starts_with($ex['summary'], 'Short.') && str_contains($ex['summary'], 'A test row for Seed existing'));
ck('seed: and its expression, year and place', PublicProjects::initiativeOf((int) $ex['parent_id']) === 'mediapro' && $ex['starts_on'] === '2019-01-01' && $ex['location'] === PastWork::PLACE);
ck('seed: and the event it lacked', PublicProjects::counts($pdo, (int) $bare['id'])['reached'] === 7200);
ck('seed: and the fill is in the audit trail', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE target = 'project:" . (int) $bare['id'] . "' AND action = 'project_fill_seed'")->fetchColumn() === 1);
$k = WorkProjects::get($pdo, $kept);
$kc = PublicProjects::counts($pdo, $kept);
ck('seed: what staff wrote is never overwritten: summary, dates, place, event', str_starts_with($k['summary'], 'Written by staff') && !str_contains($k['summary'], 'test row')
   && $k['starts_on'] === '2018-05-17' && $k['location'] === 'Ikotun' && $kc['events'] === 1 && $kc['reached'] === 300);
ck('seed: a partner already listed is not listed twice; a missing one is added', $kc['partners'] === 2);
ck('seed: a published record stays published', PublicProjects::state($pdo, $kept)['state'] === 'published');
ck('seed: twice changes nothing', PastWork::seed($pdo, $rows) === ['added' => 0, 'updated' => 0, 'unchanged' => 4]);

/* ══ Shown as the year ═══════════════════════════════════════════════════ */

ck('year: 1 January to 31 December of one year is that year', PublicProjects::wholeYear('2021-01-01', '2021-12-31') === '2021');
ck('year: anything else is not', PublicProjects::wholeYear('2021-01-01', '2022-12-31') === '' && PublicProjects::wholeYear('2021-01-02', '2021-12-31') === '' && PublicProjects::wholeYear('', '') === '');
require_once AV_ROOT . '/lib/avpj.php';
$pdo->prepare("UPDATE work_project_public SET state = 'published' WHERE project_id = ?")->execute([(int) $new['id']]);
$card = array_values(array_filter(PublicProjects::cards($pdo, 'mediapro', 500), static fn($c) => (int) $c['id'] === (int) $new['id']))[0] ?? [];
$html = $card ? avpj_record_card($card) : '';
ck('year: a card shows "2021", not "Jan 2021 to Dec 2021"', str_contains($html, '<span>2021</span>') && !str_contains($html, 'Jan 2021'));
$rec = PublicProjects::record($pdo, (int) $new['id']);
ck('year: its timeline has no invented start or end day', $rec && !array_filter($rec['timeline'], static fn($t) => in_array($t['kind'], ['start', 'end'], true)));
$src = (string) file_get_contents(AV_ROOT . '/projects/record.php');
ck('year: the record page says the year', str_contains($src, 'PublicProjects::wholeYear('));

/* ══ Evidence on the public record by default ════════════════════════════ */

$mk = static function (string $who) use ($pdo, $sfx): array {
    $email = strtolower($who) . ".pw.$sfx@example.org";
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, role, created_at) VALUES (?,?,'','active','member',?)")->execute(["$who $sfx", $email, gmdate('Y-m-d H:i:s')]);
    return ['id' => (int) $pdo->lastInsertId(), 'email' => $email];
};
$lead = $mk('Lead'); $staff = $mk('Staff');
$p = WorkProjects::create($pdo, $lead['id'], ['title' => "Evidence project $sfx", 'summary' => str_repeat('What the project did, for the public record. ', 2), 'kind' => 'general']);
$pid = (int) $p['id'];
$pdo->prepare('INSERT INTO work_project_events (project_id, title, kind, on_date, place, summary, attendance, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?)')->execute([$pid, 'Open day', 'other', '2024-05-01', '', '', 20, $lead['id'], gmdate('Y-m-d H:i:s')]);
$ev = static function (string $kind) use ($pdo, $pid, $lead): int {
    $pdo->prepare('INSERT INTO work_project_evidence (project_id, kind, url, caption, uploaded_by, created_at) VALUES (?,?,?,?,?,?)')
        ->execute([$pid, $kind, $kind === 'link' ? 'https://example.org/x' : '/uploads/projects/x.jpg', ucfirst($kind), $lead['id'], gmdate('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
};
$photo = $ev('photo'); $hiddenOne = $ev('link');
ck('default: nothing shows while the record is not published', PublicProjects::showByDefault($pdo, $pid, 0) === 0 && PublicProjects::shownIds($pdo, $pid) === []);
PublicProjects::showEvidence($pdo, $hiddenOne, $lead['id'], false, false);   // the lead keeps this one off
$d = PublicProjects::decide($pdo, $pid, 'publish', '', $staff['email']);
$shown = PublicProjects::shownIds($pdo, $pid);
ck('default: publishing puts the evidence on the record', $d['ok'] && in_array($photo, $shown, true));
ck('default: but not what someone took off it', !in_array($hiddenOne, $shown, true));
ck('default: and it is in the audit trail', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE target = 'project:$pid' AND action = 'evidence_show_default'")->fetchColumn() === 1);
$link = WorkProjects::addEvidence($pdo, $pid, $lead['id'], 'link', null, 'https://example.org/later', 'Later');
ck('default: evidence added to a published record shows', $link['ok'] && in_array((int) $link['id'], PublicProjects::shownIds($pdo, $pid), true));
ck('default: the record counts the photo', PublicProjects::counts($pdo, $pid)['photos'] === 1);

/* Staff, from the Studio. */
$r = ProjectReview::showEvidence($pdo, $pid, $photo, $staff['id'], false, false, false);
ck('studio: staff take a photo off the public record', $r['ok'] && !in_array($photo, PublicProjects::shownIds($pdo, $pid), true));
ck('studio: and the default does not bring it back', PublicProjects::showByDefault($pdo, $pid, 0) === 0 && !in_array($photo, PublicProjects::shownIds($pdo, $pid), true));
ck('studio: showing a photo needs consent confirmed', ProjectReview::showEvidence($pdo, $pid, $photo, $staff['id'], true, false, false)['code'] === 'no_consent');
$r = ProjectReview::showEvidence($pdo, $pid, $photo, $staff['id'], true, true, false);
ck('studio: with consent it shows again', $r['ok'] && in_array($photo, PublicProjects::shownIds($pdo, $pid), true));
ck('studio: under the staff member\'s name in the audit trail', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE target = 'project:$pid' AND action = 'evidence_show_public'")->fetchColumn() >= 1);
ck('studio: never on a project you are on (own record)', ProjectReview::showEvidence($pdo, $pid, $photo, $lead['id'], false, false, false)['code'] === 'own_record');
ck('studio: never evidence of another project', ProjectReview::showEvidence($pdo, (int) $new['id'], $photo, $staff['id'], false, false, false)['code'] === 'not_found');
ck('lead: a member who is not the lead still cannot', PublicProjects::showEvidence($pdo, $photo, $staff['id'], false, false)['code'] === 'not_lead');

/* ══ The wiring ══════════════════════════════════════════════════════════ */

$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('wiring: the Studio action is management-only and goes through ProjectReview',
   (bool) preg_match("/'project_staff_event_remove', 'project_staff_evidence',/", $api) && str_contains($api, "'project_staff_evidence' => ProjectReview::showEvidence("));
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('wiring: the Studio button says what it does', str_contains($js, 'Show on the public record') && str_contains($js, 'Take off the public record') && str_contains($js, "post('project_staff_evidence'"));
$m40 = (string) file_get_contents(AV_ROOT . '/db/migrations/0040_past_work.php');
$m41 = (string) file_get_contents(AV_ROOT . '/db/migrations/0041_evidence_default.php');
ck('wiring: migration 0040 runs the seed, 0041 shows the evidence of every published record',
   str_contains($m40, 'PastWork::seed($main)') && str_contains($m41, 'PublicProjects::showByDefault($main') && str_contains($m41, "state = 'published'"));
ck('wiring: evidence added from the portal goes through the default', str_contains((string) file_get_contents(AV_ROOT . '/lib/WorkProjects.php'), 'PublicProjects::showByDefault($pdo, $pid, $uid)'));

/* ══ Corrections (migration 0042) ═════════════════════════════════════════ */

$wrong = PastWork::WRONG_PARTNERS[2022];
$inRows = false;
foreach (PastWork::ROWS as $r) foreach (PastWork::partners($r) as $p) if (in_array($p[0], $wrong, true)) $inRows = true;
ck('fix: the rows no longer name the wrong partners', !$inRows);
$filler = false;
foreach (PastWork::ROWS as $r) foreach (PastWork::partners($r) as $p) if ($p[2] === 'Partner organisation') $filler = true;
ck('fix: no filler contribution', !$filler);

PastWork::seed($pdo);
$sid = (int) $pdo->query("SELECT id FROM work_projects WHERE title = '2022 Alimosho Business Summit' AND created_by = 0 ORDER BY id DESC LIMIT 1")->fetchColumn();
$ins = $pdo->prepare('INSERT INTO work_project_partners (project_id, name, kind, contribution, url, added_by, created_at) VALUES (?,?,?,?,?,?,?)');
$ins->execute([$sid, 'Sterling Bank', 'company', 'Instant loans', '', 0, gmdate('Y-m-d H:i:s')]);
$ins->execute([$sid, 'WeCare Foundation', 'organisation', 'Summit partner', '', 7, gmdate('Y-m-d H:i:s')]);
$ins->execute([$sid, 'Dogman Pet World ' . $sfx, 'organisation', 'Partner organisation', '', 0, gmdate('Y-m-d H:i:s')]);
$pdo->prepare('UPDATE work_projects SET summary = ? WHERE id = ?')->execute(['A summit for local businesses on 17 December 2022 at Lagos Theatre, Igando, with mentoring, grants and loans. More.', $sid]);
$fx = PastWork::correct($pdo);
$names = $pdo->prepare('SELECT name, contribution FROM work_project_partners WHERE project_id = ?');
$names->execute([$sid]);
$left = array_column($names->fetchAll(PDO::FETCH_ASSOC), 'contribution', 'name');
ck('fix: a partner the seed added wrongly is removed', !isset($left['Sterling Bank']) && $fx['removed'] >= 1);
ck('fix: the same name added by staff stays', isset($left['WeCare Foundation']));
ck('fix: the partners the owner confirmed stay', isset($left['Afrostrength Ltd'], $left['AlimoshoToday.com'], $left['AlimoshoTv.com']));
ck('fix: filler text is emptied', ($left['Dogman Pet World ' . $sfx] ?? 'x') === '');
ck('fix: the summary loses what the report does not say', !str_contains((string) WorkProjects::get($pdo, $sid)['summary'], 'grants and loans'));
ck('fix: twice changes nothing', PastWork::correct($pdo) === ['removed' => 0, 'changed' => 0]);
ck('fix: migration 0042 runs it', str_contains((string) file_get_contents(AV_ROOT . '/db/migrations/0042_past_work_partners.php'), 'PastWork::correct($main)'));
$pdo->prepare("UPDATE work_project_public SET state = 'published' WHERE project_id = ?")->execute([$sid]);
$tl = implode(' | ', array_column(PublicProjects::record($pdo, $sid)['timeline'] ?? [], 'text'));
ck('fix: an event of kind Other is not labelled "Other:"', str_contains($tl, 'Alimosho Business Summit') && !str_contains($tl, 'Other:'));
$plain = true;
foreach (PastWork::ROWS as $r) if (preg_match('/\bthe report (counts|puts)\b/i', $r[5])) $plain = false;
ck('fix: summaries speak to the reader, not about the report', $plain);

/* 2025 filled in from the 2025 report (migration 0043): an old seeded summary and a missing count are put right. */
$bcu = (int) $pdo->query("SELECT id FROM work_projects WHERE title = '2025 Alimosho Careers BCU training' AND created_by = 0 ORDER BY id DESC LIMIT 1")->fetchColumn();
$pdo->prepare('UPDATE work_projects SET summary = ? WHERE id = ?')->execute(['BCU training for entrepreneurs and career professionals in Google Workspace, data analysis, project management and digital marketing.', $bcu]);
$ss = (int) $pdo->query("SELECT id FROM work_projects WHERE title = '2025 Alimosho Summer School' AND created_by = 0 ORDER BY id DESC LIMIT 1")->fetchColumn();
$pdo->prepare('UPDATE work_project_events SET attendance = 0 WHERE project_id = ?')->execute([$ss]);
PastWork::correct($pdo);
ck('2025: an old summary takes the report\'s fuller text', str_starts_with((string) WorkProjects::get($pdo, $bcu)['summary'], 'The Business and Career Upgrade (BCU)'));
ck('2025: a missing count is filled in', (int) $pdo->query("SELECT attendance FROM work_project_events WHERE project_id = $ss")->fetchColumn() === 86);
$pdo->prepare('UPDATE work_project_events SET attendance = 40 WHERE project_id = ?')->execute([$ss]);
PastWork::correct($pdo);
ck('2025: a count staff set is not overwritten', (int) $pdo->query("SELECT attendance FROM work_project_events WHERE project_id = $ss")->fetchColumn() === 40);
$titles = array_map([PastWork::class, 'title'], PastWork::ROWS);
ck('2025: the report\'s missing projects are rows', !array_diff(['2025 Alimosho School Storm', '2025 MediaPro online training', '2025 Techome online training', '2025 Green Root Naija'], $titles));
ck('2025: migration 0043 corrects then seeds', (bool) preg_match('/correct\(\$main\);\s*PastWork::seed\(\$main\)/', (string) file_get_contents(AV_ROOT . '/db/migrations/0043_past_work_2025.php')));
