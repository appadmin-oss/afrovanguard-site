<?php
/**
 * tests/projectsdirectory.test.php — the project directory and the org-wide page (ADR 0078).
 *
 * Pinned: the filters accept only what they know (an unknown expression, a bad year or status
 * is dropped; "across" means the org-wide bucket; search is cut to 80 characters); a directory
 * link leaves empty filters out; the directory lists only published, unarchived projects, counts
 * each choice with the other filters applied, pages by 24 and clamps a page past the end; a
 * record's "More from" is the same expression without itself; site search finds published
 * records and nothing else; the old addresses send people to the new pages; the pages render,
 * escape what was typed and keep filtered views out of search engines.
 */
declare(strict_types=1);

$pdo = Database::pdo();
WorkProjects::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
ProjectActivity::ensure();
PublicProjects::ensure();
$sfx = 'pd' . bin2hex(random_bytes(4));
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, role, created_at) VALUES (?,?,'','active','member',?)")
    ->execute(["Lead $sfx", "lead.$sfx@example.org", gmdate('Y-m-d H:i:s')]);
$lead = (int) $pdo->lastInsertId();

$sts = 0;
foreach (WorkProjects::parents() as $pid0 => $name) if (stripos((string) $name, 'Street') !== false) $sts = (int) $pid0;
ck('projectsdirectory: Street-To-Stardom is a parent to choose', $sts > 0);

/* A project, published (or not) straight in the table: the publishing rules are publicprojects' job. */
$make = static function (string $title, int $parent, string $start, string $state = 'published', string $status = 'active') use ($pdo, $lead): int {
    $id = (int) (WorkProjects::create($pdo, $lead, ['title' => $title, 'parent_id' => $parent, 'summary' => "Summary of $title in Ikeja.", 'starts_on' => $start, 'location' => 'Ikeja'])['id'] ?? 0);
    if ($status !== 'active') $pdo->prepare('UPDATE work_projects SET status = ? WHERE id = ?')->execute([$status, $id]);
    if ($state !== '') $pdo->prepare("INSERT INTO work_project_public (project_id, state, asked_by, asked_at) VALUES (?, ?, ?, ?)")->execute([$id, $state, $lead, gmdate('Y-m-d H:i:s')]);
    return $id;
};

/* ── filters ──────────────────────────────────────────────────────────── */
$f = PublicProjects::filters(['expression' => 'ACROSS', 'year' => '2025', 'status' => 'completed', 'q' => "  a   b  ", 'sort' => 'old', 'page' => '3']);
ck('projectsdirectory: "across" is the org-wide bucket', $f['expression'] === 'org');
ck('projectsdirectory: a good year, status, sort and page are kept; search spaces are folded', $f['year'] === '2025' && $f['status'] === 'completed' && $f['sort'] === 'old' && $f['page'] === 3 && $f['q'] === 'a b');
$f = PublicProjects::filters(['expression' => 'nope', 'year' => '25', 'status' => 'archived', 'sort' => 'x', 'page' => '-4', 'q' => str_repeat('x', 200)]);
ck('projectsdirectory: an unknown expression is dropped', $f['expression'] === '');
ck('projectsdirectory: a bad year is dropped', $f['year'] === '');
ck('projectsdirectory: "archived" is not a status anyone can list', $f['status'] === '');
ck('projectsdirectory: sort falls back to newest, page to 1', $f['sort'] === 'new' && $f['page'] === 1);
ck('projectsdirectory: search is cut to 80 characters', mb_strlen($f['q']) === 80);
$warned = false; set_error_handler(static function () use (&$warned) { $warned = true; return true; });
$fa = PublicProjects::filters(['year' => ['2025'], 'expression' => ['sts'], 'q' => ['x'], 'page' => ['2']]);
restore_error_handler();
ck('projectsdirectory: a filter sent as an array is dropped, without a warning', $fa['year'] === '' && $fa['expression'] === '' && $fa['q'] === '' && $fa['page'] === 1 && !$warned);

/* ── links ────────────────────────────────────────────────────────────── */
ck('projectsdirectory: an empty directory link is the bare page', PublicProjects::directoryUrl([]) === '/projects/records/');
ck('projectsdirectory: the org bucket is spelt "across" in a link', PublicProjects::directoryUrl(['expression' => 'org']) === '/projects/records/?expression=across');
ck('projectsdirectory: empty filters are left out, page 1 and newest too', PublicProjects::directoryUrl(['expression' => 'sts', 'year' => '', 'q' => 'a b', 'sort' => 'new', 'page' => 1]) === '/projects/records/?expression=sts&q=a+b');
ck('projectsdirectory: later pages and oldest-first are kept', PublicProjects::directoryUrl(['sort' => 'old', 'page' => 2]) === '/projects/records/?sort=old&page=2');
ck('projectsdirectory: the org bucket\'s own page is /projects/across/', PublicProjects::initiatives()['org']['href'] === '/projects/across/');

/* ── the directory ────────────────────────────────────────────────────── */
$ids = [];
for ($k = 0; $k < 22; $k++) $ids[] = $make("Sts $sfx $k", $sts, sprintf('2025-%02d-10', 1 + $k % 12));
$old = $make("Sts $sfx done", $sts, '2023-05-01', 'published', 'completed');
$org1 = $make("Org $sfx one", 0, '2024-02-01');
$org2 = $make("Org $sfx two", 0, '2024-06-01', 'published', 'completed');
$asked = $make("Asked $sfx", $sts, '2025-01-01', 'asked');
$draft = $make("Draft $sfx", $sts, '2025-01-01', '');
$arch = $make("Arch $sfx", $sts, '2025-01-01', 'published', 'archived');

$d = PublicProjects::directory($pdo, PublicProjects::filters(['q' => $sfx]));
$listed = static function (string $q, array $extra = []) use ($pdo): array {
    $all = [];
    $f = PublicProjects::filters($extra + ['q' => $q]);
    for ($p = 1; $p <= 10; $p++) { $f['page'] = $p; $x = PublicProjects::directory($pdo, $f); foreach ($x['cards'] as $c) $all[] = $c['id']; if ($p >= $x['pages']) break; }
    return $all;
};
$every = $listed($sfx);
ck('projectsdirectory: 25 published projects match', $d['total'] === 25 && count($every) === 25);
ck('projectsdirectory: one asked about is not listed', !in_array($asked, $every, true));
ck('projectsdirectory: a draft is not listed', !in_array($draft, $every, true));
ck('projectsdirectory: an archived one is not listed, even if it was published', !in_array($arch, $every, true));
ck('projectsdirectory: 24 to a page, so two pages', count($d['cards']) === 24 && $d['pages'] === 2 && $d['page'] === 1);
$p2 = PublicProjects::directory($pdo, ['page' => 2] + PublicProjects::filters(['q' => $sfx]));
ck('projectsdirectory: page two has the last one', count($p2['cards']) === 1 && $p2['page'] === 2);
$p9 = PublicProjects::directory($pdo, ['page' => 9] + PublicProjects::filters(['q' => $sfx]));
ck('projectsdirectory: a page past the end shows the last page', $p9['page'] === 2 && count($p9['cards']) === 1);
ck('projectsdirectory: newest first by start date', $d['cards'][0]['starts_on'] >= $d['cards'][1]['starts_on'] && end($every) === $old);
$o = PublicProjects::directory($pdo, PublicProjects::filters(['q' => $sfx, 'sort' => 'old']));
ck('projectsdirectory: oldest first puts the oldest first', ($o['cards'][0]['id'] ?? 0) === $old);

ck('projectsdirectory: counts per expression', ($d['facets']['expression']['sts'] ?? 0) === 23 && ($d['facets']['expression']['org'] ?? 0) === 2);
ck('projectsdirectory: counts per year, newest year first', ($d['facets']['year']['2025'] ?? 0) === 22 && ($d['facets']['year']['2024'] ?? 0) === 2 && (string) array_key_first($d['facets']['year']) === '2025');
ck('projectsdirectory: counts per status', ($d['facets']['status']['active'] ?? 0) === 23 && ($d['facets']['status']['completed'] ?? 0) === 2);

$a = PublicProjects::directory($pdo, PublicProjects::filters(['q' => $sfx, 'expression' => 'across']));
ck('projectsdirectory: "across" lists the org-wide projects only', $a['total'] === 2 && array_column($a['cards'], 'id') === [$org2, $org1]);
ck('projectsdirectory: an expression\'s own count ignores itself, so the others still show', ($a['facets']['expression']['sts'] ?? 0) === 23);
ck('projectsdirectory: …but year counts follow the chosen expression', ($a['facets']['year'] ?? []) === ['2024' => 2]);
$c = PublicProjects::directory($pdo, PublicProjects::filters(['q' => $sfx, 'status' => 'completed', 'year' => '2023']));
ck('projectsdirectory: status and year together', $c['total'] === 1 && $c['cards'][0]['id'] === $old);
ck('projectsdirectory: search matches the summary and place too', PublicProjects::directory($pdo, PublicProjects::filters(['q' => "Org $sfx two in Ikeja"]))['total'] === 1
   && PublicProjects::directory($pdo, PublicProjects::filters(['q' => "$sfx", 'expression' => 'sts']))['total'] === 23);
ck('projectsdirectory: nothing matching is an empty page, not an error', ($e = PublicProjects::directory($pdo, PublicProjects::filters(['q' => "zz$sfx"])))['total'] === 0 && $e['cards'] === [] && $e['pages'] === 1);

/* ── "More from" ──────────────────────────────────────────────────────── */
$rel = PublicProjects::related($pdo, $org1, 'org', 3);
$relIds = array_column($rel, 'id');
ck('projectsdirectory: "More from" leaves the record itself out', !in_array($org1, $relIds, true));
ck('projectsdirectory: "More from" stays in the same expression', in_array($org2, $relIds, true) && !array_diff(array_column(array_column($rel, 'initiative'), 'slug'), ['org']));
ck('projectsdirectory: "More from" shows at most three', count(PublicProjects::related($pdo, $ids[0], 'sts', 3)) === 3 && !in_array($ids[0], array_column(PublicProjects::related($pdo, $ids[0], 'sts', 3), 'id'), true));

/* ── site search ──────────────────────────────────────────────────────── */
$titles = array_column(PublicProjects::searchable($pdo, 1000), 'title');
ck('projectsdirectory: search reads published records', in_array("Org $sfx one", $titles, true));
ck('projectsdirectory: search does not read ones asked about, drafts or archived ones', !array_intersect(["Asked $sfx", "Draft $sfx", "Arch $sfx"], $titles));
$hits = SiteSearch::query("Org $sfx two", 12);
$hit = array_values(array_filter($hits, static fn($h) => $h['title'] === "Org $sfx two"))[0] ?? [];
ck('projectsdirectory: site search finds a record, linked to its page, under its expression', ($hit['url'] ?? '') === PublicProjects::url($org2, "Org $sfx two") && ($hit['crumb'] ?? '') === 'Projects · Across Afrovanguard');
ck('projectsdirectory: site search does not find an archived one', !array_filter(SiteSearch::query("Arch $sfx", 12), static fn($h) => $h['title'] === "Arch $sfx"));

/* ── old addresses ────────────────────────────────────────────────────── */
$router = (string) file_get_contents(AV_ROOT . '/router.php');
preg_match('~function av_project_alias\(string \$uri\): \?string\s*\{.*?\n\}~s', $router, $fm);
ck('projectsdirectory: the router has its alias function', !empty($fm[0]));
/* router.php runs on include, so its alias function is lifted out of our own source under another name (repo code only, never input). */
if (!function_exists('pd_alias')) eval(str_replace('function av_project_alias(', 'function pd_alias(', $fm[0] ?? 'function pd_alias(string $u): ?string { return null; }'));
ck('projectsdirectory: /projects/record/ goes to the directory', pd_alias('/projects/record/') === '/projects/records/' && pd_alias('/projects/record') === '/projects/records/');
ck('projectsdirectory: /projects/org/ and the long name go to Across Afrovanguard', pd_alias('/projects/org/') === '/projects/across/' && pd_alias('/projects/across-afrovanguard') === '/projects/across/');
ck('projectsdirectory: a record\'s own address is left alone', pd_alias('/projects/record/12-x/') === null);
ck('projectsdirectory: the directory and Across pages are left alone', pd_alias('/projects/records/') === null && pd_alias('/projects/across/') === null);
ck('projectsdirectory: the old long names still work', pd_alias('/projects/street-to-stardom/') === '/projects/sts/');
$four = (string) file_get_contents(AV_ROOT . '/404.html');
foreach (['the static 404' => $four, 'its source, lib/errors.php' => (string) file_get_contents(AV_ROOT . '/lib/errors.php')] as $where => $src)
    ck("projectsdirectory: $where sends the same old addresses on", str_contains($src, "'record':'/projects/records/'") && str_contains($src, "'org':'/projects/across/'") && str_contains($src, "'across-afrovanguard':'/projects/across/'"));

/* ── pages ────────────────────────────────────────────────────────────── */
$html = render_page(AV_ROOT . '/projects/records/index.php', ['q' => $sfx]);
ck('projectsdirectory: the directory renders its count', str_contains($html, 'id="pd-count"') && str_contains($html, '25 projects'));
ck('projectsdirectory: it links to the next page with the search kept', str_contains($html, 'href="/projects/records/?q=' . $sfx . '&amp;page=2"'));
ck('projectsdirectory: a searched view is kept out of search engines', str_contains($html, 'noindex'));
ck('projectsdirectory: each project heading is an h2 under the page\'s h1', substr_count($html, '<h1') === 1 && str_contains($html, "<h2><a href=\"/projects/record/$ids[0]-"));
$bare = render_page(AV_ROOT . '/projects/records/index.php', []);
ck('projectsdirectory: the bare directory may be indexed', !str_contains($bare, 'noindex') && str_contains($bare, 'rel="canonical" href="https://afrovanguard.org.ng/projects/records/"'));
$x = render_page(AV_ROOT . '/projects/records/index.php', ['q' => '<script>x</script>']);
ck('projectsdirectory: what was typed is escaped', !str_contains($x, '<script>x</script>') && str_contains($x, '&lt;script&gt;x&lt;/script&gt;'));
$across = render_page(AV_ROOT . '/projects/across/index.php', ['q' => $sfx]);
ck('projectsdirectory: the Across page lists the org-wide projects only', str_contains($across, "Org $sfx one") && !str_contains($across, "Sts $sfx 1<"));
ck('projectsdirectory: the Across page has no expression chips', !str_contains($across, 'class="pd-chips"'));
$keepUri = $_SERVER['REQUEST_URI'] ?? null;
$_SERVER['REQUEST_URI'] = PublicProjects::url($org1, "Org $sfx one");
$rec = render_page(AV_ROOT . '/projects/record.php', ['id' => (string) $org1]);
if ($keepUri === null) unset($_SERVER['REQUEST_URI']); else $_SERVER['REQUEST_URI'] = $keepUri;
$relTitles = array_column(PublicProjects::related($pdo, $org1, 'org', 3), 'title');
ck('projectsdirectory: a record\'s breadcrumb starts at Home and links its expression page', str_contains($rec, '<li><a href="/">Home</a>') && str_contains($rec, 'href="/projects/across/">Across Afrovanguard</a>'));
ck('projectsdirectory: a record shows "More from" its expression, with a link to all of them', str_contains($rec, 'id="pr-more-h"') && $relTitles && !array_filter($relTitles, static fn($t) => !str_contains($rec, htmlspecialchars($t, ENT_QUOTES))) && str_contains($rec, 'href="/projects/records/?expression=across"'));

/* ── the record laid out like an expression's page; the hub at /expressions/ (ADR 0079) ── */
ck('projectsdirectory: a record has the expression page\'s hero and "On this page" bar', str_contains($rec, '<header class="avpj-hero') && str_contains($rec, '<nav class="avpj-jump" aria-label="On this page">'));
preg_match_all('~<li><a href="#([a-z-]+)">~', (string) (explode('</nav>', (string) strstr($rec, 'class="avpj-jump"'))[0] ?? ''), $jm);
$missing = array_filter($jm[1] ?? [], static fn($id) => !str_contains($rec, 'id="' . $id . '"'));
ck('projectsdirectory: every link in the bar has its section', ($jm[1] ?? []) !== [] && !$missing);
ck('projectsdirectory: the review is said up front, in the hero', (bool) preg_match('~<header class="avpj-hero.*?Checked by staff who are not on the project.*?</header>~s', $rec));
ck('projectsdirectory: a head count with nobody named, no partner and no document is not a section of its own', !str_contains($rec, 'id="pr-who"') && !in_array('pr-who', $jm[1] ?? [], true));
ck('projectsdirectory: the record ends with a next step: the expression and giving', str_contains($rec, 'id="pr-next-h"') && str_contains($rec, 'href="/projects/across/">See Across Afrovanguard</a>') && str_contains($rec, 'href="/donate.html">Fund this work</a>'));
ck('projectsdirectory: a record\'s breadcrumb goes to the hub at /expressions/', str_contains($rec, '<a href="/expressions/">Expressions</a>'));
ck('projectsdirectory: /projects/ and /project go to /expressions/', pd_alias('/projects/') === '/expressions/' && pd_alias('/projects') === '/expressions/' && pd_alias('/project') === '/expressions/');
ck('projectsdirectory: the hub lives at /expressions/ with its canonical, and /projects/index.html only forwards', is_file(AV_ROOT . '/expressions/index.html')
   && str_contains((string) file_get_contents(AV_ROOT . '/expressions/index.html'), '<link rel="canonical" href="https://afrovanguard.org.ng/expressions/" />')
   && str_contains((string) file_get_contents(AV_ROOT . '/projects/index.html'), "location.replace('/expressions/'"));
$ht = (string) file_get_contents(AV_ROOT . '/.htaccess');
$guard = strpos($ht, "RewriteCond %{REQUEST_FILENAME} -f [OR]");
foreach (['RewriteRule ^projects/?$ /expressions/ [R=301,L]', 'RewriteRule ^projects/record/?$ /projects/records/ [R=301,L]', 'RewriteRule ^projects/(org|across-afrovanguard)/?$ /projects/across/ [R=301,L]', 'RewriteRule ^project/?$ /expressions/ [R=301,L,NC]'] as $rule)
    ck("projectsdirectory: .htaccess has \"$rule\" above the real-file guard", ($p = strpos($ht, $rule)) !== false && $guard !== false && $p < $guard);
$nav = (string) file_get_contents(AV_ROOT . '/partials/avh-chrome.php');
ck('projectsdirectory: no menu link to the old hub is left', !str_contains($nav, 'href="/projects/"') && str_contains($nav, 'href="/expressions/"'));

/* ── tidy ─────────────────────────────────────────────────────────────── */
$all = array_merge($ids, [$old, $org1, $org2, $asked, $draft, $arch]);
$in = implode(',', array_map('intval', $all));
$pdo->exec("DELETE FROM work_project_public WHERE project_id IN ($in)");
$pdo->exec("UPDATE work_projects SET status = 'archived' WHERE id IN ($in)");
