<?php
/**
 * tests/portalnav.test.php — moving between the portal's views.
 *
 * Reported twice on 2026-10-11: "I cannot move between pages" and "the URL
 * just changes, the page doesn't". What keeps it working:
 *   • the router acts first (capture phase), so another script stopping or
 *     cancelling a click cannot leave the address changed and the view not;
 *   • Back/Forward (popstate) re-sync the view, as hash changes do;
 *   • scripts and styles are never served stale after a deploy — not from the
 *     browser's cache (.htaccess: no-cache) nor the service worker's;
 *   • nothing floats over the phone tab bar (the celebrations pill is gone).
 */
declare(strict_types=1);

$avp = (string) file_get_contents(AV_ROOT . '/portal/avp.js');
ck('portal nav: the view router listens in the capture phase', (bool) preg_match("~main\\.focus\\(\\{ preventScroll: true \\}\\);\\s*\\}, true\\);~", $avp));
ck('portal nav: a click cancelled by another script still switches the view', !preg_match("~closest\\('a\\[data-view\\], \\[data-goto\\]'\\);\\s*if \\(!a \\|\\| e\\.defaultPrevented\\)~", $avp));
ck('portal nav: Back and Forward re-sync the view', str_contains($avp, "addEventListener('popstate', fromUrl)") && str_contains($avp, "addEventListener('hashchange', fromUrl)"));

$ht = (string) file_get_contents(AV_ROOT . '/.htaccess');
ck('portal nav: scripts and styles are revalidated on every load', (bool) preg_match('~<FilesMatch "\\\\\.\(js\|mjs\|css\)\$">\s*Header unset Expires\s*Header set Cache-Control "no-cache"~', $ht));

$sw = (string) file_get_contents(AV_ROOT . '/sw.js');
ck('portal nav: the service worker fetches scripts and styles from the network first', (bool) preg_match('~\\\\\.\(js\|mjs\|css\)\$/i\.test\(url\.pathname\)\) \{\s*e\.respondWith\(\s*caches\.open\(VERSION\)\.then\(function \(c\) \{\s*return fetch\(req\)~', $sw));
ck('portal nav: the service worker cache was renamed, so old copies are dropped', !str_contains($sw, "'av-pwa-v4'"));

$idx = (string) file_get_contents(AV_ROOT . '/portal/index.php');
ck('portal nav: every section and tab names a view that exists', (function () use ($idx, $avp) {
    $views = [];
    foreach (array_merge([AV_ROOT . '/portal/index.php'], glob(AV_ROOT . '/portal/views/*.php') ?: []) as $f) if (preg_match_all('~class="pview[^"]*"[^>]*data-view="([a-z-]+)"|data-view="([a-z-]+)"[^>]*class="pview~', (string) file_get_contents($f), $m)) foreach (array_merge($m[1], $m[2]) as $v) if ($v !== '') $views[$v] = true;
    /* An alias in the router (avp.js ALIAS) is a view when what it points at is one. */
    if (preg_match('~var ALIAS = \{([^}]*)\}~', $avp, $am) && preg_match_all("~([a-z-]+): '([a-z-]+)'~", $am[1], $pairs, PREG_SET_ORDER)) {
        foreach ($pairs as $pp) if (isset($views[$pp[2]])) $views[$pp[1]] = true;
    }
    $ids = array_keys(PortalNav::SECTIONS);
    foreach (PortalNav::TABS as $slot) foreach ($slot as $t) $ids[] = $t;
    /* A section with a page of its own (`href`) is not a view: the router
       sends it there (avp.js EXTERNAL), and the page must exist. */
    if (preg_match('~var EXTERNAL = \{([^}]*)\}~', $avp, $em) && preg_match_all("~([a-z-]+): '(/[a-z-]+/)'~", $em[1], $ext, PREG_SET_ORDER)) {
        foreach ($ext as $x) if ((PortalNav::SECTIONS[$x[1]]['href'] ?? '') === $x[2] && is_file(AV_ROOT . $x[2] . 'index.php')) $views[$x[1]] = true;
    }
    foreach (array_unique($ids) as $v) if (!isset($views[$v])) return false;
    foreach (PortalNav::SECTIONS as $s) if (($s['view'] !== '' || (empty($s['href']) && empty($s['in']))) && !is_file(AV_ROOT . '/portal/views/' . $s['view'] . '.php')) return false;
    return count($ids) >= 8;
})());

/* ── one registry (lib/PortalNav.php) ── */
ck('portal nav: the shell draws its sidebar, views and tabs from the registry, and keeps no list of its own',
   str_contains($idx, 'PortalNav::groups($portalCtx)') && str_contains($idx, 'PortalNav::views($portalCtx)') && str_contains($idx, 'PortalNav::tabs($portalCtx)')
   && !preg_match("~require __DIR__ \. '/views/(?!meet-modal)[a-z-]+\.php'~", $idx) && !str_contains($idx, "\$nav['You'] = ["));
$guest = ['org' => false, 'ngv' => false, 'vol' => false, 'gate' => false, 'inventory' => false, 'fines' => false, 'reading' => false];
/* Every flag on at once. In the real shell `reading` and `ngv` never are —
   a vanguard's reading card is inside their Programme view, so portal/index
   computes $mayRead as "may read AND is not a vanguard" — but this context
   is for the counting assertion below, which wants every section drawn. */
$all   = ['org' => true, 'ngv' => true, 'vol' => true, 'gate' => true, 'inventory' => true, 'fines' => true, 'reading' => true];
$ids = static fn(array $ctx): array => array_merge(...array_map(static fn($g) => array_column($g, 0), array_values(PortalNav::groups($ctx))));
ck('portal nav: a learner sees the Quest, mentorship, learning and their account — not Work, the programme or the gate',
   array_values(array_intersect(['quest', 'bills', 'mentorship', 'learning', 'membership'], $ids($guest))) === ['quest', 'bills', 'mentorship', 'learning', 'membership']
   && !array_intersect(['tasks', 'meetings', 'chat', 'ngv', 'ngv-fines', 'fines', 'attendance', 'volunteer', 'inventory', 'reading'], $ids($guest))
   && PortalNav::label('membership', $guest) === 'Account');
/* A section drawn inside another (`in`: Cycles, on the Circle of Influence page) has no entry of its own. */
ck('portal nav: everything the account opens is listed exactly once', count($ids($all)) === count(array_filter(PortalNav::SECTIONS, static fn($s) => !isset($s['in']))) - count(PortalNav::FOOT) && count(array_unique($ids($all))) === count($ids($all)));
ck('portal nav: the Vanguard Quest groups the Quest with attendance; bills and fines are under You, after your profile, Membership and the wallet (ADR 0145, 0146)',
   array_column(PortalNav::groups(['gate' => true, 'fines' => true] + $guest)['Vanguard Quest'], 0) === ['quest', 'attendance']
   && array_column(PortalNav::groups(['gate' => true, 'fines' => true] + $guest)['You'], 0) === ['profile', 'membership', 'wallet', 'bills', 'fines', 'requests', 'settings']
   && !isset(PortalNav::groups(['gate' => true, 'fines' => true] + $guest)['Money']));
ck('portal nav: a vanguard gets their own programme group straight after Home — programme, year, fees, gate, fines — and the Quest keeps the rest',
   array_slice(array_keys(PortalNav::groups($all)), 0, 2) === ['Home', 'NextGen Vanguard']
   && array_column(PortalNav::groups($all)['NextGen Vanguard'], 0) === ['ngv', 'ngv-year', 'ngv-account', 'attendance', 'ngv-fines']
   && array_column(PortalNav::groups($all)['Vanguard Quest'], 0) === ['quest']
   && array_slice(array_column(PortalNav::groups($all)['You'], 0), 0, 6) === ['profile', 'membership', 'wallet', 'bills', 'fines', 'requests']
   && PortalNav::label('attendance', $all) === 'Attendance, pass & leave');
ck('portal nav: the gate is open to a gate-pass holder or a vanguard, and to nobody else',
   PortalNav::visible('attendance', ['gate' => true] + $guest) && PortalNav::visible('attendance', ['ngv' => true] + $guest) && !PortalNav::visible('attendance', $guest));
ck('portal nav: each view file is drawn once, Today first', PortalNav::views($all)[0] === 'today' && count(PortalNav::views($all)) === count(array_unique(PortalNav::views($all))));
ck('portal nav: the phone bar is four tabs chosen by who is signed in, the fourth the Quest, named like its page (ADR 0096)',
   array_column(PortalNav::tabs($all), 0) === ['overview', 'tasks', 'chat', 'quest']
   && array_column(PortalNav::tabs(['ngv' => true] + $guest), 0) === ['overview', 'ngv', 'community', 'quest']
   && array_column(PortalNav::tabs($guest), 0) === ['overview', 'learning', 'community', 'quest']
   && PortalNav::tabs($guest)[3][1] === 'Quest');

/* The menu as seen on a laptop (owner, 2026-12-22: "why is the nav like this"). */
ck('portal nav: You (Membership) comes right after Home, not below the fold', PortalNav::GROUPS[1] === 'You' && array_search('You', PortalNav::GROUPS_NGV, true) <= 2);
ck('portal nav: Settings is the last page under You, and no longer in the footer (ADR 0145)', end(array_column(PortalNav::groups($all)['You'], 0)) === 'settings' && !str_contains((string) file_get_contents(AV_ROOT . '/portal/index.php'), 'class="avn-foot-a">Settings</a>'));
$pIdx = (string) file_get_contents(AV_ROOT . '/portal/index.php');
ck('portal nav: You is not in the sidebar; it opens from the photo in the top bar (ADR 0145)', str_contains($pIdx, 'if ($group === \'You\') continue;')
   && str_contains($pIdx, '<button type="button" class="avn-me" id="avnMeBtn" aria-expanded="false" aria-controls="avnMeMenu">')
   && str_contains($pIdx, '<div class="avn-me-menu" id="avnMeMenu" hidden>') && str_contains($pIdx, 'foreach ($youItems as [$id, $label, $st]):'));
ck('portal nav: the account menu closes on Esc and gives focus back to the photo', str_contains((string) file_get_contents(AV_ROOT . '/portal/shell.js'), "if (e.key === 'Escape' && !menu.hidden) { e.preventDefault(); set(false, true); }"));
$avpJs = (string) file_get_contents(AV_ROOT . '/portal/avp.js');
ck('portal nav: the highlighted item is scrolled into sight inside the menu, not the page', str_contains($avpJs, "cur.closest('.avn-nav')") && str_contains($avpJs, 'list.scrollTop +='));
ck('top bar: the site search adds no second icon to a page with its own search', str_contains((string) file_get_contents(AV_ROOT . '/assets/site/avsearch.js'), "document.querySelector('[data-search-open], [data-cmdk]')"));
ck('portal nav: the Circle of Influence sits at the top, straight under Today, for everyone (ADR 0146)',
   array_slice(array_column(PortalNav::groups($guest)['Home'], 0), 0, 2) === ['overview', 'mentorship'] && array_slice(array_column(PortalNav::groups($all)['Home'], 0), 0, 2) === ['overview', 'mentorship']);
ck('portal nav: the sidebar foot no longer carries Sign out or Accessibility (Accessibility is in Settings)', !preg_match('~<div class="avn-foot">(?:(?!</div>).)*(?:data-logout|data-a11y-open)~s', (string) file_get_contents(AV_ROOT . '/portal/index.php'))
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/views/settings.php'), 'data-a11y-open>Open accessibility settings</button>'));
