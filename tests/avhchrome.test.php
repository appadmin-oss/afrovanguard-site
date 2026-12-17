<?php
/**
 * tests/avhchrome.test.php — one nav and one footer for every redesigned page.
 *
 * index.html is the drop-in and keeps its own copy; partials/avh-chrome.php is
 * what every other page renders. If the two drift, a visitor sees two menus.
 * Static pages carry the markup between <!-- avh:nav/foot --> markers, kept in
 * step by tools/build-avh-chrome.php — a page that was not rebuilt fails here.
 */
declare(strict_types=1);

require_once AV_ROOT . '/partials/avh-chrome.php';

$c = avh_chrome_html();
$home = (string) file_get_contents(AV_ROOT . '/index.html');
ck('avh chrome: the shared nav is exactly the Home nav', str_contains($home, $c['nav']));
ck('avh chrome: the shared footer is exactly the Home footer', str_contains($home, $c['foot']));

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(AV_ROOT, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = $f->getPathname();
    // Match the skip list against the path below the root, so a checkout that itself sits under .claude/ (a worktree) still works.
    $sub = substr($p, strlen(AV_ROOT));
    if (!str_ends_with($p, '.html') || str_contains($sub, '/vendor/') || str_contains($sub, '/node_modules/') || str_contains($sub, '/.claude/') || str_contains($sub, '/.git/')) continue;
    $h = (string) file_get_contents($p);
    $rel = substr($p, strlen(AV_ROOT) + 1);
    // Each page's copy marks its own links aria-current="page", and nothing else differs.
    if (str_contains($h, '<!-- avh:nav -->')) ck("avh chrome: $rel nav in sync (php tools/build-avh-chrome.php)", str_contains($h, "<!-- avh:nav -->\n" . avh_mark_current($c['nav'], avh_page_path(AV_ROOT, $p)) . "\n<!-- /avh:nav -->"));
    if (str_contains($h, '<!-- avh:foot -->')) ck("avh chrome: $rel footer in sync (php tools/build-avh-chrome.php)", str_contains($h, "<!-- avh:foot -->\n" . $c['foot'] . "\n<!-- /avh:foot -->"));
}

/* The hero on phones (owner, 2026-10-11): the words take the full width, the
   hero fits the screen under the nav (svh, so the browser's bars do not make
   it jump), next/play are full-size and clear of the Chioma button, and a
   phone turned sideways still shows the headline. */
$avhCss = (string) file_get_contents(AV_ROOT . '/assets/site/avh.css');
ck('avh hero: on a phone the text and the controls stack, full width', (bool) preg_match('~@media \(max-width:639px\)\{\s*\.avh-hero\{height:auto;min-height:min\(calc\(100vh - 69px\),720px\);min-height:min\(calc\(100svh - 69px\),720px\)\}\s*\.avh-hero-in\{flex-direction:column~', $avhCss));
ck('avh hero: phone controls are 44px', str_contains($avhCss, '.avh-hero-ctrl button{width:44px;height:44px;font-size:18px}'));
ck('avh hero: a phone held sideways fits the hero to the screen', (bool) preg_match('~@media \(orientation:landscape\) and \(max-height:500px\)\{\s*\.avh-hero\{height:auto;min-height:calc\(100vh - 69px\);min-height:calc\(100svh - 69px\)\}~', $avhCss) && str_contains($avhCss, '.avh-hero-ctrl{margin-right:76px}'));

/* The phone menu (2026-12-11): the logo and search at its top, LCASP under
   Street-To-Stardom in both menus, and the floating buttons hidden while it is
   open (the Chioma button sat on Donate). */
ck('avh drawer: the logo, search and close sit at the top of the phone menu',
   str_contains($c['nav'], 'class="avh-brand avh-drawer-brand"') && str_contains($c['nav'], '<span class="avh-drawer-tools"><a class="av-st av-st--icon" href="/search.php" data-search-open>'));
ck('avh nav: LCASP 2027 is listed under Street-To-Stardom, on desktop and in the phone menu',
   substr_count($c['nav'], '<a href="/projects/sts/">Street-To-Stardom</a><a class="avh-child" href="/projects/sts/lcasp/">LCASP 2027</a>') === 2);
$avhJs = (string) file_get_contents(AV_ROOT . '/assets/site/avh.js');
ck('avh drawer: opening it hides the floating buttons, closing it brings them back',
   str_contains($avhJs, "classList.add('avh-drawer-on')") && str_contains($avhJs, "classList.remove('avh-drawer-on')")
   && str_contains($avhCss, '.avh-drawer-on .chioma-root,.avh-drawer-on .av-a11y-fab{display:none!important}'));
ck('avh drawer: searching from it closes it first', str_contains($avhJs, "\$('[data-search-open]', drawer)?.addEventListener('click', () => close(false), true);"));
/* The phone menu (2026-12-11, second design): full screen and dark, five
   section names; a section opens as its own screen with "All sections" to go
   back; the menu reopens on the five; no section lists one address twice. */
ck('avh drawer: five sections, each with its "All sections" way back', substr_count($c['nav'], '<span class="avh-acc-back" aria-hidden="true">All sections</span>') === 5);
ck('avh drawer: a section opens as its own screen', str_contains($avhCss, '.avh-drawer-body:has([data-avh-acc][aria-expanded="true"]) .avh-acc:not(:has([aria-expanded="true"])){display:none}'));
ck('avh drawer: it reopens on the five sections', str_contains((string) file_get_contents(AV_ROOT . '/assets/site/avh.js'), "// Next time it opens on the five sections, not inside the last one."));
preg_match_all('~<div class="avh-acc-links" id="avh-acc-\w+" hidden>(.*?)</div>~s', $c['nav'], $avhAcc);
$avhDup = array_filter($avhAcc[1], static function (string $links): bool { preg_match_all('~href="([^"]+)"~', $links, $h); return count($h[1]) !== count(array_unique($h[1])); });
ck('avh drawer: no section lists the same address twice', count($avhAcc[1]) === 5 && $avhDup === []);

/* P46: the phone drawer and the desk menus are one menu. Each drawer section lists
   exactly the links of its desk panel's columns, in the same order, and no link sits
   in two panels. */
$avhPanels = [];
foreach (['about', 'academy', 'projects', 'involved', 'diary'] as $avhP) {
    preg_match('~<div class="avh-mega" id="avh-mega-' . $avhP . '".*?\n  </div>~s', $c['nav'], $avhM);
    preg_match_all('~<div class="avh-mega-col">(.*?)</div>~s', preg_replace('~<div>[^<]*</div>~', '', $avhM[0] ?? ''), $avhCols);
    preg_match_all('~href="([^"]+)"~', implode('', $avhCols[1]), $avhMh);
    preg_match('~<div class="avh-acc-links" id="avh-acc-' . $avhP . '" hidden>(.*?)</div>~s', $c['nav'], $avhD);
    preg_match_all('~href="([^"]+)"~', $avhD[1] ?? '', $avhDh);
    $avhPanels[$avhP] = $avhMh[1];
    ck("avh nav: the drawer's {$avhP} section matches its desk menu", $avhMh[1] !== [] && $avhMh[1] === $avhDh[1]);
}
$avhAll = array_merge(...array_values($avhPanels));
$avhTwice = array_diff(array_keys(array_filter(array_count_values($avhAll), static fn(int $n): bool => $n > 1)), ['/academy/#membership', '/partner/']);
ck('avh nav: a link sits in one menu only (joining and partnering are offered under both their homes)', $avhTwice === []);
ck('avh nav: the Diary menu holds only the Diary', array_filter($avhPanels['diary'], static fn(string $h): bool => !str_contains($h, '/diary')) === []);

