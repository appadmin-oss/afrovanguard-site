<?php
/**
 * tests/constitution.test.php — the Constitution text, page and PDF
 * (lib/ConstitutionDoc.php, docs/governance/constitution.md).
 *
 * What is pinned:
 *   - the document control table is the one source of edition, version date
 *     and status, and a draft is never presented as in force;
 *   - every Part, Article, Schedule and Section gets a unique anchor, and the
 *     contents only point at anchors that exist;
 *   - every cross-reference in the text ("Article VII, Section 3", "Schedule D")
 *     names an Article, Section or Schedule that exists, so an edit that
 *     renumbers or removes one fails here instead of in a member's hands;
 *   - both production builds ship the Markdown the page is rendered from;
 *   - the PDF's contents carry page numbers, in reading order.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/ConstitutionDoc.php';

$md = ConstitutionDoc::markdown();
ck('constitution: the source text is present', strlen($md) > 10000);

/* ══ Document control is the one source of edition, version and status ══ */

$meta = ConstitutionDoc::meta($md);
ck('constitution: edition read from document control', ConstitutionDoc::edition($md) === '2026 Revised Edition');
ck('constitution: first adopted in November 2019', ConstitutionDoc::firstAdopted($md) === 'November 2019');
ck('constitution: version date is a real date',
    (bool) preg_match('/^\d{1,2} [A-Z][a-z]+ \d{4}$/', ConstitutionDoc::versionDate($md))
    && strtotime(ConstitutionDoc::versionDate($md)) !== false);
ck('constitution: status row present', isset($meta['status']) && $meta['status'] !== '');
ck('constitution: Schedule G blank means not in force',
    strpos($md, '| Date | ______') === false || !ConstitutionDoc::inForce($md));

$fake = static fn(string $status): string =>
    "# T\n\n| Document control | |\n|---|---|\n| Edition | E1 |\n| Version date | 1 March 2027 |\n| Status | $status |\n\n---\n\n## Part One — X\n";
ck('constitution: "Adopted on …" is in force',   ConstitutionDoc::inForce($fake('Adopted on 1 March 2027 by the General Assembly')));
ck('constitution: "In force" is in force',       ConstitutionDoc::inForce($fake('In force')));
ck('constitution: a draft is not',               !ConstitutionDoc::inForce($fake('Draft for adoption')));
ck('constitution: "Not adopted" is not',         !ConstitutionDoc::inForce($fake('Not adopted')));
ck('constitution: no status row reads as draft', !ConstitutionDoc::inForce("# T\n\n| Edition | E |\n\n---\n"));
ck('constitution: emphasis is stripped from values', ConstitutionDoc::edition("| **Edition** | **E2** |\n---\n") === 'E2');

/* ══ Anchors and contents ════════════════════════════════════════════════ */

[$html, $toc] = ConstitutionDoc::render($md);
preg_match_all('/\sid="([^"]+)"/', $html, $m);
$ids = $m[1];
ck('constitution: anchors are unique', count($ids) === count(array_unique($ids)));
$idset = array_flip($ids);

$tocIds = [];
foreach ($toc as $p) { $tocIds[] = $p['id']; foreach ($p['items'] as [$id]) $tocIds[] = $id; }
$missing = array_values(array_filter($tocIds, static fn($id) => !isset($idset[$id])));
ck('constitution: every contents entry has a target' . ($missing ? ' (missing: ' . implode(', ', $missing) . ')' : ''), !$missing);
ck('constitution: 26 Articles in the contents',
    count(array_filter($tocIds, static fn($id) => (bool) preg_match('/^article-[ivxlc]+$/', $id))) === 26);
ck('constitution: Schedules A to H in the contents',
    count(array_filter($tocIds, static fn($id) => (bool) preg_match('/^schedule-[a-h]$/', $id))) === 8);
ck('constitution: the web page links to Schedule G', isset($idset['schedule-g']));

/* ══ Every cross-reference resolves ══════════════════════════════════════ */

// Only the operative text: the Explanatory Note's concordance names the old numbering.
$operative = explode('## Explanatory Note', $md, 2)[0];
$bad = [];
preg_match_all('/Article ([IVXLC]+)(?:,\s*Sections? (\d+)(?:\s*(?:to|and)\s*(\d+))?)?/', $operative, $refs, PREG_SET_ORDER);
foreach ($refs as $r) {
    $art = 'article-' . strtolower($r[1]);
    if (!isset($idset[$art])) { $bad[] = $r[0]; continue; }
    foreach (array_filter([$r[2] ?? '', $r[3] ?? ''], 'strlen') as $sec) {
        if (!isset($idset[$art . '-section-' . $sec])) $bad[] = $r[0];
    }
}
preg_match_all('/Schedule ([A-Z])\b/', $operative, $sch);
foreach (array_unique($sch[1]) as $l) if (!isset($idset['schedule-' . strtolower($l)])) $bad[] = 'Schedule ' . $l;
$bad = array_values(array_unique($bad));
ck('constitution: every cross-reference resolves' . ($bad ? ' (broken: ' . implode('; ', $bad) . ')' : ''), !$bad);

/* ══ The production builds ship the text ═════════════════════════════════ */

$pkg = (string) file_get_contents(AV_ROOT . '/tools/package-production.sh');
ck('constitution: the cPanel zip keeps docs/governance/',
    (bool) preg_match('~mv "\$stage/docs/governance" "\$stage/\.keep-docs/governance"~', $pkg));
$ignore = (string) file_get_contents(AV_ROOT . '/.dockerignore');
ck('constitution: the Docker image keeps the text',
    (bool) preg_match('~^!docs/governance/constitution\.md$~m', $ignore));

/* ══ The web is refused the raw Markdown ═════════════════════════════════ */

$ht = (string) file_get_contents(AV_ROOT . '/.htaccess');
ck('constitution: Apache refuses docs/', (bool) preg_match('~RewriteRule \^\([^)]*\bdocs\b[^)]*\)\(/\|\$\) - \[F~', $ht));
$router = (string) file_get_contents(AV_ROOT . '/router.php');
ck('constitution: the dev router refuses docs/', (bool) preg_match('~\(tools\|[^)]*\bdocs\b[^)]*\)\(/\|\$\)~', $router));

/* ══ The PDF: contents carry page numbers, in reading order ══════════════ */

if (class_exists(\Dompdf\Dompdf::class)) {
    $pages = [];
    $pdf = ConstitutionDoc::buildPdf($md, $pages);
    ck('constitution: the PDF builds', strncmp($pdf, '%PDF-', 5) === 0 && strlen($pdf) > 50000);
    ck('constitution: a page is found for every contents entry', count(array_intersect_key(array_flip($tocIds), $pages)) === count($tocIds));
    $seq = array_map(static fn($id) => $pages[$id] ?? 0, $tocIds);
    $sorted = $seq; sort($sorted);
    ck('constitution: contents page numbers run in reading order', $seq === $sorted);
    ck('constitution: the body starts after the cover and contents', ($seq[0] ?? 0) >= 3);
}

/* ══ The web page: an accessible contents rail and Schedule G ═══════════ */

$web = ConstitutionDoc::webHtml($html);
ck('constitution: no table has an empty header row', !preg_match('~<thead>\s*<tr>(\s*<th>\s*</th>)+\s*</tr>\s*</thead>~', $web));
ck('constitution: blank form lines are announced as "to be completed"', str_contains($web, 'to be completed') && !str_contains($web, '______'));
ck('constitution: wide tables are in a scrollable wrapper', str_contains($web, 'legal-table-wrap'));

$page = (string) file_get_contents(AV_ROOT . '/constitution/index.php');
ck('constitution: the rail is a labelled nav', (bool) preg_match('~<nav class="legal-toc const-toc" aria-labelledby="const-toc-h"~', $page));
ck('constitution: the rail has a skip link to the text', str_contains($page, 'href="#const-text"') && str_contains($page, 'id="const-text"'));
ck('constitution: part toggles are real buttons with aria-expanded and aria-controls',
    (bool) preg_match('~<button[^>]*class="const-toc-tog"[^>]*aria-expanded[^>]*aria-controls~', $page));
$js = (string) file_get_contents(AV_ROOT . '/assets/constitution.js');
ck('constitution: the Article being read is marked aria-current="location"', str_contains($js, "'aria-current', 'location'"));
ck('constitution: a focused rail link is scrolled into view, clear of the cookie notice', str_contains($js, 'scrollIntoView') && str_contains($js, '--av-cc-h'));
ck('constitution: the cookie notice publishes its height', str_contains((string) file_get_contents(AV_ROOT . '/assets/site/ga.js'), "'--av-cc-h'"));
