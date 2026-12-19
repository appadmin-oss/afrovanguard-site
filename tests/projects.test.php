<?php
/**
 * tests/projects.test.php — the project pages (REPLACEMENT_MAP row 6).
 *
 * One data file (lib/projects_content.php) drives the detail template and is
 * mirrored by the static index. These pin the design's rules (lib/avpj.php)
 * and that every project URL still has something behind it.
 */
declare(strict_types=1);

require_once AV_ROOT . '/lib/avpj.php';
$all = avpj_projects();
$idx = (string) @file_get_contents(AV_ROOT . '/projects/index.html');

ck('projects: seven, in the design order (owner, 2026-11-05)',
   array_keys($all) === ['sts', 'techhome', 'mediapro', 'kap', 'africa-gates', 'bec', 'career-hub']);
ck('projects: filter counts (7 · 2 · 1 · 1 · 2 · 1)',
   array_values(avpj_filters($all)) === [7, 2, 1, 1, 2, 1]);
ck('projects: NGG and LCASP are Street-To-Stardom programmes, not projects',
   !isset($all['ngg']) && !isset($all['ngv'])
   && array_column($all['sts']['programmes'], 0) === ['Next Generation Genius', 'LCASP — Lagos Community Advancement School Project']
   && $all['sts']['programmes'][0][1] === 'https://next.afrovanguard.org.ng/' && $all['sts']['programmes'][1][1] === '');
ck('projects: the STS page lists its programmes', avpj_view($all, 'sts')['programmes'] === $all['sts']['programmes']);

/* Every local project has a page, every external one keeps its own site. */
foreach ($all as $slug => $p) {
    if ($p['local']) {
        ck("projects: /projects/$slug/ has a page", is_file(AV_ROOT . "/projects/$slug/index.php"));
        ck("projects: $slug links to its page", $p['href'] === "/projects/$slug/");
    } else {
        ck("projects: $slug has no detail view here", avpj_view($all, $slug) === null);
    }
}
ck('projects: Africa GATES keeps its external site',
   $all['africa-gates']['href'] === 'https://afg.afrovanguard.org.ng' && $all['africa-gates']['ext']);
ck('projects: an unknown slug has no view', avpj_view($all, 'nope') === null);

/* projectVals(): selective entry changes the facts, step 1 and the CTA. */
$open = avpj_view($all, 'sts');
$sel  = avpj_view($all, 'kap');
ck('projects: open entry → Register free, Open registration',
   $open['cta'] === 'Register free' && $open['facts'][2] === ['Entry', 'Open registration'] && $open['steps'][0][0] === 'Register');
ck('projects: selective entry → Apply now, Application',
   $sel['cta'] === 'Apply now' && $sel['facts'][2] === ['Entry', 'Application'] && $sel['steps'][0][0] === 'Apply');
ck('projects: a local project’s CTA goes to the volunteer form', $open['ctaHref'] === AVPJ_VOLUNTEER_URL);
ck('projects: other projects are every other one, starting after this one',
   array_keys($open['others']) === ['techhome', 'mediapro', 'kap', 'africa-gates', 'bec', 'career-hub']
   && array_keys(avpj_view($all, 'career-hub')['others']) === ['sts', 'techhome', 'mediapro', 'kap', 'africa-gates', 'bec']);
foreach (array_keys($all) as $s) {
    if (empty($all[$s]['local'])) continue;
    ck("projects: /projects/$s/ links every other project", count(avpj_view($all, $s)['others']) === count($all) - 1);
}
ck('projects index: a directory links straight to every project',
   str_contains($idx, 'class="avpj-dir"')
   && array_reduce(array_values($all), static fn (bool $ok, array $p): bool => $ok && str_contains($idx, '<li><a href="' . htmlspecialchars($p['href'], ENT_QUOTES) . '"'), true));
ck('projects detail: a switcher names every project',
   str_contains((string) file_get_contents(AV_ROOT . '/projects/_detail.php'), '<nav class="avpj-switch" aria-label="All projects">'));
ck('projects: the How to join images never repeat the hero',
   count($open['gallery']) === 2 && !in_array($all['sts']['img'], $open['gallery'], true));

/* The static index mirrors the data file. */
$idx = (string) @file_get_contents(AV_ROOT . '/projects/index.html');
foreach ($all as $slug => $p) {
    ck("projects index: card for $slug (title, link, status) matches the data",
       str_contains($idx, 'href="' . htmlspecialchars($p['href'], ENT_QUOTES) . '" data-cat="' . htmlspecialchars($p['cat'], ENT_QUOTES) . '"')
       && str_contains($idx, '<h3>' . htmlspecialchars($p['name'], ENT_QUOTES) . '</h3>')
       && str_contains($idx, htmlspecialchars($p['status'], ENT_QUOTES) . '</div></div>'));
}
ck('projects index: keeps its canonical', str_contains($idx, '<link rel="canonical" href="https://afrovanguard.org.ng/projects/" />'));
ck('projects index: no-JS shows every program (filters hidden, no card pre-hidden)',
   str_contains((string) @file_get_contents(AV_ROOT . '/assets/site/avpj.css'), '.no-js .avpj-filters{display:none}')
   && !str_contains($idx, 'class="avpj-prog" hidden'));

/* Appeals may only be filed against a programme whose page can show them. */
ck('appeals: external programmes are not offered',
   !isset(Appeals::projects()['africa-gates']) && !isset(Appeals::projects()['ngg']) && isset(Appeals::projects()['sts']));

/* The STS pages this site still serves (the rest is sts.afrovanguard.org.ng). */
ck('projects: the STS sub-pages are untouched',
   is_file(AV_ROOT . '/projects/sts/lcasp.html')
   && !is_file(AV_ROOT . '/projects/sts/index.html'));
