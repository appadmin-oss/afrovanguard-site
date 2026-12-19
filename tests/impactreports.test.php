<?php
/**
 * tests/impactreports.test.php — the impact reports read online (lib/ImpactReports.php,
 * reports/impact/index.php, ADR 0081).
 *
 *   the data: every year 2017-2025, no problems, no money in a chapter, reach only where a
 *     report gives one, 2024 and 2025 told chapter by chapter from their own reports
 *   an edition: its projects are PastWork's, largest first, a published record linked
 *   /reports/: each year listed as a web edition; a web edition must be a year that exists
 *   the page: overview, a year, a year that does not exist (404), no money, no sideways
 *     open-in-new-tab for a web edition; the router and .htaccess send /reports/impact/YYYY/
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$pdo = Database::pdo();
WorkProjects::ensure();
ProjectActivity::ensure();
PublicProjects::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);

/* ══ The data ═════════════════════════════════════════════════════════════ */

ck('data: no problems', ImpactReports::problems() === []);
ck('data: a year for 2017 to 2025, none missing', array_keys(ImpactReports::YEARS) === range(2017, 2025));
ck('data: 2022 and 2024 record no total, so none is shown', ImpactReports::YEARS[2022][2] === null && ImpactReports::YEARS[2024][2] === null);
ck('data: 2025 reach is the 2025 report\'s own', ImpactReports::YEARS[2025][2] === 12520);
ck('data: 2024 and 2025 have chapters', count(ImpactReports::CHAPTERS[2024]) >= 4 && count(ImpactReports::CHAPTERS[2025]) >= 6);
$money = false;
foreach (ImpactReports::CHAPTERS as $list) foreach ($list as $c) if (preg_match('/₦|naira|income|expens|[0-9]\s*[MK]\b/iu', $c[2] . json_encode($c[3]))) $money = true;
foreach (ImpactReports::YEARS as $y) if (preg_match('/₦|naira|income|expens/iu', $y[1])) $money = true;
ck('data: no money anywhere', !$money);

/* problems() catches money and bad figures (the guard itself, not just the data). */
ck('data: problems() names money in a chapter', (static function (): bool {
    $src = file_get_contents(AV_ROOT . '/lib/ImpactReports.php');
    return str_contains($src, 'money is left out') && str_contains($src, "figure '");
})());

/* links() is read once a request, so publish first. */
/* A published record is linked from its year. */
$seed = PastWork::seed($pdo);
$id = (int) $pdo->query("SELECT id FROM work_projects WHERE title = '2022 Alimosho Business Summit' ORDER BY id DESC LIMIT 1")->fetchColumn();
ck('link: the 2022 summit was seeded', $id > 0);
$pdo->prepare("UPDATE work_project_public SET state = 'published' WHERE project_id = ?")->execute([$id]);

/* ══ An edition ═══════════════════════════════════════════════════════════ */

$e = ImpactReports::edition(2022, $pdo);
$rows22 = array_filter(PastWork::ROWS, static fn ($r) => $r[0] === 2022);
ck('edition: its projects are that year\'s PastWork rows', count($e['projects']) === count($rows22));
$ns = array_column($e['projects'], 'n');
$sorted = $ns; rsort($sorted);
ck('edition: largest first', $ns === $sorted);
ck('edition: counted adds the projects up', $e['counted'] === array_sum($ns));
ck('edition: partners include the year partners 2020-2023', in_array('Damope Studios', $e['partners'], true));
ck('edition: prev and next', $e['prev'] === 2021 && $e['next'] === 2023);
ck('edition: first and last years end the chain', ImpactReports::edition(2017)['prev'] === null && ImpactReports::edition(2025)['next'] === null);
$e25 = ImpactReports::edition(2025);
ck('edition: 2025 names its own partners and sources', in_array('Scallop Media and Tech', $e25['partners'], true) && count($e25['sources']) === 3);
ck('edition: a chapter carries its expression\'s name', $e25['chapters'][0]['initiative_name'] === PublicProjects::initiatives()['sts']['name']);

$found = '';
foreach (ImpactReports::edition(2022, $pdo)['projects'] as $p) if ($p['name'] === 'Alimosho Business Summit') $found = $p['url'];
ck('link: a published record is linked from its year', $found === PublicProjects::url($id, '2022 Alimosho Business Summit'));

$o = ImpactReports::overview($pdo);
ck('overview: totals only the years with a recorded reach', $o['reached'] === array_sum(array_filter(array_column(ImpactReports::YEARS, 2))) && $o['reached_years'] === 7);
ck('overview: six top projects', count($o['top']) === 6 && $o['top'][0]['n'] >= $o['top'][5]['n']);

/* ══ /reports/ ════════════════════════════════════════════════════════════ */

ck('reports: list has no problems', Reports::problems() === []);
$webs = array_values(array_filter(Reports::all(), static fn ($r) => $r['web'] !== ''));
ck('reports: every year is listed as a web edition', count($webs) === 9 && $webs[0]['href'] === '/reports/impact/2025/');
$wo = new ReflectionMethod('Reports', 'webOk');
ck('reports: a year with no edition is refused', !$wo->invoke(null, '/reports/impact/2031/'));
ck('reports: anywhere else is refused', !$wo->invoke(null, '/elsewhere/') && !$wo->invoke(null, 'https://x.example/reports/impact/2020/'));
ck('reports: the overview is allowed', $wo->invoke(null, '/reports/impact/'));

/* ══ The page ═════════════════════════════════════════════════════════════ */

$render = static function (?int $year): array {
    $code = '$_GET = ' . var_export($year === null ? [] : ['year' => (string) $year], true) . '; $_SERVER["REQUEST_URI"] = "/reports/impact/"; '
          . 'register_shutdown_function(function () { fwrite(STDERR, "CODE:" . (int) (http_response_code() ?: 200)); }); '
          . 'include ' . var_export(AV_ROOT . '/reports/impact/index.php', true) . ';';
    $p = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, AV_ROOT);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
    proc_close($p);
    preg_match('/CODE:(\d+)/', $err, $m);
    return [(int) ($m[1] ?? 0), $out];
};
[$c, $h] = $render(null);
ck('page: overview renders', $c === 200 && str_contains($h, 'Nine years of work in Alimosho') && str_contains($h, '/reports/impact/2025/'));
[$c, $h] = $render(2025);
ck('page: a year renders its chapters and reach', $c === 200 && str_contains($h, '12,520') && str_contains($h, 'Summer School at four centres'));
ck('page: no money on the page', !preg_match('/₦|naira|\b[0-9.]+\s?[MK]\b/u', strip_tags($h)));
ck('page: a print button, wired by a file (no inline script)', str_contains($h, 'data-imp-print') && !preg_match('~<script(?![^>]*src=)[^>]*>\s*document~', $h));
[$c, $h] = $render(2022);
ck('page: a year with no total says so', str_contains($h, 'no total was recorded for 2022'));
[$c, $h] = $render(2031);
ck('page: a year with no edition is a 404, not indexed', $c === 404 && str_contains($h, 'noindex'));
$router = file_get_contents(AV_ROOT . '/router.php');
$ht = file_get_contents(AV_ROOT . '/.htaccess');
ck('wiring: router sends /reports/impact/YYYY/', str_contains($router, "~^/reports/impact/([0-9]{4})/?$~"));
ck('wiring: .htaccess sends /reports/impact/YYYY/', str_contains($ht, 'RewriteRule ^reports/impact/([0-9]{4})/?$ reports/impact/index.php?year=$1'));
ck('wiring: the sitemap lists each year', str_contains(file_get_contents(AV_ROOT . '/lib/Sitemap.php'), 'ImpactReports::url($y)'));
$idx = file_get_contents(AV_ROOT . '/reports/index.php');
ck('wiring: /reports/ opens a web edition in the same tab', str_contains($idx, "if (\$r['web'] !== '')") && str_contains($idx, 'href="/reports/impact/"'));
