<?php
/**
 * tests/expressionreach.test.php — the Expressions' mandates on their pages, Lives Reached as the
 * Expressions' reach added up, and the School Storm correction (ADR 0144).
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/avpj.php';

$all = avpj_projects();
$pdo = Database::pdo();
$sfx = bin2hex(random_bytes(4));

/* ── Every Expression has its mandate, complete and in plain copy ───────── */
ck('mandate: one for each of the seven Expressions, none extra', array_keys(ExpressionMandate::ALL) === array_keys($all));
foreach (array_keys(ExpressionMandate::ALL) as $slug) {
    $m = ExpressionMandate::of($slug);
    ck("mandate: $slug is complete (mandate, part, at least six titled responsibilities, at least eight projects in groups)",
       strlen($m['mandate']) > 80 && $m['part'] !== '' && count($m['does']) >= 6 && count($m['runs']) >= 8 && count($m['groups']) >= 3
       && array_filter($m['does'], static fn($d) => trim($d[0]) === '' || !str_ends_with($d[1], '.')) === []
       && array_filter($m['groups'], static fn($g) => $g[0] === '' || !str_ends_with($g[1], '.') || $g[2] === []) === []);
    ck("mandate: $slug lists each project once", count($m['runs']) === count(array_unique($m['runs'])));
    $copy = json_encode($m, JSON_UNESCAPED_UNICODE);
    ck("mandate: $slug has no dashes as connectors", !preg_match('/[—–]| -- /u', $copy));
    ck("mandate: $slug leaves the weekly meetings and minutes off the public page", !preg_match('/\b(weekly|meetings?|minutes)\b/i', $copy));
}
$shared = implode(' ', array_merge([ExpressionMandate::IDEA, ExpressionMandate::CLOSE], ExpressionMandate::OWES));
ck('mandate: what every Expression answers for leaves out the meetings too', !preg_match('/\b(weekly|meetings?|minutes)\b/i', $shared) && !preg_match('/[—–]/u', $shared));
ck('mandate: the targets the brief sets: 1,500 children for STS, 10 NGOs for Techome',
   ExpressionMandate::of('sts')['target'][0] === '1,500' && ExpressionMandate::of('techhome')['target'][0] === '10'
   && ExpressionMandate::of('mediapro')['target'] === null);
ck('mandate: Africa GATES runs the Awards; the Carol Concert is not put down as its own (owner, 2026-12-28)',
   in_array('Africa GATES Awards', ExpressionMandate::of('africa-gates')['runs'], true)
   && !str_contains(json_encode(ExpressionMandate::ALL) . file_get_contents(AV_ROOT . '/lib/projects_content.php') . file_get_contents(AV_ROOT . '/expressions/index.html'), 'Carol Concert'));
ck('mandate: unknown slug has none', ExpressionMandate::of('nope') === null);
ck('mandate: linked programmes link to real pages', is_file(AV_ROOT . '/projects/sts/lcasp/index.php') || is_file(AV_ROOT . '/projects/sts/lcasp/index.html') || is_dir(AV_ROOT . '/projects/sts/lcasp'));

$detail = (string) file_get_contents(AV_ROOT . '/projects/_detail.php');
ck('page: the Mandate section is printed when the Expression has one, and is in the jump bar',
   str_contains($detail, 'id="avpj-mandate"') && str_contains($detail, "'avpj-mandate' => \$mandate ? 'Mandate' : ''")
   && str_contains($detail, "foreach (\$mandate['groups'] as") && str_contains($detail, '<summary>What every Expression answers for</summary>'));
ck('page: the Mandate section comes straight after the overview, before the work',
   strpos($detail, 'id="avpj-about"') < strpos($detail, 'id="avpj-mandate"') && strpos($detail, 'id="avpj-mandate"') < strpos($detail, 'id="the-work"'));
ck('page: Africa GATES has a view here, with its site for the hero',
   ($gv = avpj_view($all, 'africa-gates')) !== null && $gv['p']['site'][0] === 'https://afg.afrovanguard.org.ng');

/* ── School Storm: 3,000 in 2023 and 2,000 in 2024 (owner, 2026-12-28) ─── */
$storm = [];
foreach (ImpactReports::overview(null)['years'] as $y) foreach ($y['projects'] as $p) if (str_contains((string) ($p['title'] ?? $p['name'] ?? ''), 'School Storm')) $storm[(int) $y['year']] = (int) $p['n'];
ck('storm: the reports count 3,000 in 2023 and 2,000 in 2024: ' . json_encode($storm), ($storm[2023] ?? 0) === 3000 && ($storm[2024] ?? 0) === 2000);
ck('storm: no text on the record still says 30,000 or 32,000 students',
   !str_contains(var_export(PastWork::ROWS ?? [], true), '30,000 students') && !str_contains(var_export(PastWork::ROWS ?? [], true), '32,000 students'));

/* A record seeded with the wrong number is corrected; one staff changed is left alone. */
WorkProjects::ensure();
$now = gmdate('Y-m-d H:i:s');
$mk = static function (string $title, int $n) use ($pdo, $now): int {
    $pdo->prepare("INSERT INTO work_projects (title, status, created_by, created_at, updated_at) VALUES (?, 'completed', 0, ?, ?)")->execute([$title, $now, $now]);
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare("INSERT INTO work_project_events (project_id, title, kind, on_date, place, summary, attendance, created_by, created_at) VALUES (?, ?, 'outreach', '', '', '', ?, 0, ?)")->execute([$id, $title, $n, $now]);
    return $id;
};
$att = static fn(int $id): int => (int) $pdo->query('SELECT attendance FROM work_project_events WHERE project_id = ' . $id)->fetchColumn();
$wrong = $mk('2023 Alimosho School Storm', 30000);
$edited = $mk('2024 Alimosho School Storm', 31500);
PastWork::correct($pdo);
ck('storm: a seeded 30,000 becomes 3,000', $att($wrong) === 3000);
ck('storm: a number staff changed is left alone', $att($edited) === 31500);
ck('storm: the change is in the audit log', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'project_fix_seed' AND detail LIKE '%30,000 to 3,000%'")->fetchColumn() > 0);
PastWork::correct($pdo);
ck('storm: twice changes nothing more', $att($wrong) === 3000);
foreach ([$wrong, $edited] as $id) { $pdo->exec("DELETE FROM work_project_events WHERE project_id = $id"); $pdo->exec("DELETE FROM work_projects WHERE id = $id"); }

/* ── Lives Reached is the Expressions' reach added up ────────────────────── */
$by = ExpressionReach::byExpression($pdo);
ck('reach: one figure for each Expression, no general work', array_keys($by) === array_keys($all));
$reports = array_fill_keys(array_keys($all), 0);
foreach (ImpactReports::overview(null)['years'] as $y) foreach ($y['projects'] as $p) if (isset($reports[$p['initiative']])) $reports[$p['initiative']] += (int) $p['n'];
ck('reach: at least what the impact reports count for each Expression', array_filter($by, static fn($n, $s) => $n < $reports[$s], ARRAY_FILTER_USE_BOTH) === []);

/* A record staff publish adds its people; a record the reports seeded is not counted twice. */
$parent = 0;
foreach (VolunteerProjects::projects(false) as $vp) if (PublicProjects::initiativeOf((int) $vp['id']) === 'kap') { $parent = (int) $vp['id']; break; }
if ($parent > 0) {
    $pub = static function (int $by, int $n) use ($pdo, $now, $parent, $sfx): int {
        $pdo->prepare("INSERT INTO work_projects (title, status, parent_id, created_by, created_at, updated_at) VALUES (?, 'completed', ?, ?, ?, ?)")->execute(["Reach $sfx $by", $parent, $by, $now, $now]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare("INSERT INTO work_project_events (project_id, title, kind, on_date, place, summary, attendance, created_by, created_at) VALUES (?, 'Day', 'workshop', '', '', '', ?, ?, ?)")->execute([$id, $n, $by, $now]);
        $pdo->prepare("INSERT INTO work_project_public (project_id, state, decided_by, decided_at) VALUES (?, 'published', 1, ?)")->execute([$id, $now]);
        return $id;
    };
    $before = $by['kap'];
    $staff = $pub(4242, 137);
    $seeded = $pub(0, 900);
    $after = ExpressionReach::byExpression($pdo)['kap'];
    ck('reach: a record staff published adds its 137 people to KAP', $after === $before + 137);
    $pdo->prepare("UPDATE work_project_public SET state = 'asked' WHERE project_id = ?")->execute([$staff]);
    ck('reach: an unpublished record adds nobody', ExpressionReach::byExpression($pdo)['kap'] === $before);
    foreach ([$staff, $seeded] as $id) { foreach (['work_project_public', 'work_project_events'] as $t) $pdo->exec("DELETE FROM $t WHERE project_id = $id"); $pdo->exec("DELETE FROM work_projects WHERE id = $id"); }
} else {
    ck('reach: a KAP parent project exists to test with', false);
}

ck('reach: rounded down to the thousand', ExpressionReach::label(12195) === '12,000+' && ExpressionReach::label(999) === '999' && ExpressionReach::label(13000) === '13,000+');
$sample = '<div class="avh-stat-n av-num" data-avh-count="10,000+">10,000+</div><div class="avh-stat-l">Lives Reached</div>'
        . '<li data-cms="index-li-1">10,000+ Lives Reached</li><dd class="av-num" data-cms="donate-dd-1">10,000+</dd>'
        . '<div class="avh-stat-n" data-avh-count="1,500+">1,500+</div><div class="avh-stat-l">Teens</div>';
$out = ExpressionReach::apply($sample, '12,000+');
ck('reach: stamping changes every Lives Reached figure and nothing else',
   substr_count($out, '12,000+') === 4 && !str_contains($out, '10,000+') && str_contains($out, 'data-avh-count="1,500+">1,500+'));

/* The static pages show today's figure: run php tools/stamp-reach.php when this fails. */
$label = ExpressionReach::label(ExpressionReach::total($pdo));
foreach (ExpressionReach::shown() as $page => $figs) {
    ck("reach: $page shows Lives Reached as $label (" . implode(', ', array_unique($figs)) . ')', $figs !== [] && array_unique($figs) === [$label]);
}
$idx = (string) file_get_contents(AV_ROOT . '/index.html');
ck('reach: the home page says where the figure comes from', str_contains($idx, '<div class="avh-stat-s">Across the seven Expressions</div>'));
ck('storm: the 2024 impact report\'s Summer School reaches 2,000 people, not 30,000 (owner, 2026-12-28)',
   str_contains((string) file_get_contents(AV_ROOT . '/lib/ImpactReports.php'), "['86', 'participants'], ['2,000', 'people reached']")
   && !str_contains((string) file_get_contents(AV_ROOT . '/lib/ImpactReports.php'), "'30,000'"));
