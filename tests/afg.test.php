<?php
/**
 * tests/afg.test.php — Africa GATES lives on its own site now.
 *
 * The page here was a demo. What matters is that every way somebody can
 * still arrive at the old address ends up at the new one, and that nothing
 * on this site sends them to the old address in the first place.
 */
declare(strict_types=1);

$AFG = 'https://afg.afrovanguard.org.ng';

/* ── Africa GATES has its page here again, and its own site (owner, 2026-12-28, ADR 0144) ── */
$stub = (string) @file_get_contents(AV_ROOT . '/projects/africa-gates/index.php');
ck('the page is the Expression template, not a redirect',
   str_contains($stub, "\$PROJECT_SLUG = 'africa-gates'") && !str_contains($stub, 'Location'));
$router = (string) @file_get_contents(AV_ROOT . '/router.php');
ck('the dev router serves the page and sends only the deeper old addresses to the GATES site',
   str_contains($router, "'~^/projects/africa-gates/(.+)$~'") && !str_contains($router, "'~^/projects/africa-gates/?(.*)$~'"));
$detail = (string) @file_get_contents(AV_ROOT . '/projects/_detail.php');
ck('the hero\'s Explore button goes to the Expression\'s own website when it has one, in a new tab, and says so',
   str_contains($detail, "if (\$v['ctaExt'])") && (bool) preg_match('~ctaHref.*target="_blank" rel="noopener".*opens in a new tab~', $detail));

/* ── Every menu and footer goes to the page here ──────────────────────── */
$chrome = (string) @file_get_contents(AV_ROOT . '/partials/avh-chrome.php');
ck('the menus and footer link to /projects/africa-gates/, not away from the site',
   substr_count($chrome, '<a href="/projects/africa-gates/">Africa GATES</a>') === 3 && !str_contains($chrome, 'href="' . $AFG . '"'));
foreach (['index.html', 'about.html', 'contact.html', 'donate.html', 'expressions/index.html'] as $page) {
    $t = (string) @file_get_contents(AV_ROOT . '/' . $page);
    ck($page . ': the menu sends Africa GATES to its page here', str_contains($t, '<a href="/projects/africa-gates/">Africa GATES</a>'));
}
ck('no page links to the old CACENTRE address', (function () {
    foreach (glob(AV_ROOT . '/{,projects/,lib/}*.{html,php}', GLOB_BRACE) ?: [] as $f) if (str_contains((string) file_get_contents($f), 'cacentre.afrovanguard.org.ng/africa-gates')) return false;
    return true;
})());

/* ── The programme links that were quietly 404ing ─────────────────────────
   CACENTRE serves its programmes at /programs/<slug>. The footer pointed
   four of five at the bare slug, and spelt Techome with an h it does not
   have, so every one of those links was a 404 on a page nobody checks. */
$partials = (string) @file_get_contents(AV_ROOT . '/lib/partials.php');
foreach (['street-to-stardom', 'techome', 'mediapro'] as $slug) {
    ck('footer: ' . $slug . ' links to /programs/' . $slug . ', which is what CACENTRE serves',
       str_contains($partials, '/programs/' . $slug));
}
ck('footer: no programme link points at a bare CACENTRE slug any more',
   !preg_match('~cacentre\.afrovanguard\.org\.ng/(street-to-stardom|tech[ho]+me|mediapro|africa-gates)~', $partials));
ck('the other sites are named once rather than typed into every link',
   str_contains($partials, "const AV_CACENTRE_URL") && str_contains($partials, "const AV_AFG_URL")
   && str_contains($partials, 'AV_VOLUNTEER_URL = AV_CACENTRE_URL')
   && str_contains($partials, 'AV_EVENTS_URL = AV_AFG_URL'));
