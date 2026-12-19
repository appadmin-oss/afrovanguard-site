<?php
/**
 * tests/studioregistry.test.php — one list of Studio sections, and a server
 * gate that is closed by default.
 *
 * The Studio's screens were listed three times (sidebar, the screen→role table
 * in app.js, the server's gates) and had already drifted: the sidebar hid
 * Celebrations and Communities from editors while the server let an editor
 * save and delete them, because the gate was "anything not listed is an
 * editor's". The promises pinned here:
 *
 *   • The sidebar is drawn from lib/StudioSections.php; there is no second
 *     hand-written list of tabs, and no screen→role table in app.js.
 *   • Every section has a screen (#<id>View), a place in the views map and a
 *     loader in activateTab; ids are unique; every role is a real one.
 *   • Every action the Studio API answers is assigned to exactly one of
 *     editor / management / Super Admin — none is left to a default, and an
 *     unassigned one is refused below Super Admin.
 *   • Where a section is hidden from editors, the actions behind it are too.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/StudioSections.php';

$srIdx = (string) file_get_contents(AV_ROOT . '/admin/index.php');
$srJs = (string) file_get_contents(AV_ROOT . '/admin/app.js');
$srApi = (string) file_get_contents(AV_ROOT . '/admin/api.php');
$srAll = StudioSections::all();
$srIds = array_column($srAll, 'id');

ck('studio sections: ids are unique', count($srIds) === count(array_unique($srIds)) && count($srIds) > 20);
ck('studio sections: every least role is a real Studio role',
    !array_filter($srAll, static fn($s) => !isset(AdminRoles::RANK[$s['min']])));
ck('studio sections: the sidebar is drawn from the registry — no hand-written tab in the page',
    str_contains($srIdx, 'StudioSections::navHtml()') && !preg_match('/<button class="tab[^"]*" data-tab=/', $srIdx));
ck('studio sections: app.js keeps no screen→role table of its own; it reads the page\'s JSON',
    !preg_match('/TAB_MIN = \{\s*[a-z]+:/', $srJs) && str_contains($srJs, "getElementById('studioSections')") && str_contains($srIdx, 'id="studioSections"'));
ck('studio sections: …and a screen missing from it needs a Super Admin (closed, not open)', str_contains($srJs, "TAB_MIN[tab] || 'superadmin'"));

$srMissing = [];
$srFramed = array_column(StudioSections::framed(), 'id');
$srFrameHtml = StudioSections::frameViewsHtml();
foreach ($srFramed as $id) {
    /* A console of its own pages: its screen is drawn from the registry and opened by one loader. */
    if (!str_contains($srFrameHtml, 'id="' . $id . 'View"') || !str_contains($srJs, "else if (FRAMES[which]) { show(which); loadFrame(which, takeFrameKey()); }")) $srMissing[] = $id . ' (no console screen)';
}
foreach (array_diff($srIds, $srFramed) as $id) {
    $view = str_contains($srIdx, 'id="' . $id . 'View"');
    $map = (bool) preg_match('/\b' . $id . ': \$\(\'#' . $id . 'View\'\)/', $srJs);
    $loader = str_contains($srJs, "which === '" . $id . "'");
    if (!$view || !$map || !$loader) $srMissing[] = $id . ($view ? '' : ' (no view)') . ($map ? '' : ' (not in views)') . ($loader ? '' : ' (no loader)');
}
ck('studio sections: every section has a screen, a place in the views map and a loader' . ($srMissing ? ' — ' . implode(', ', $srMissing) : ''), !$srMissing);
ck('studio sections: a name that is not a section lands on the Overview, not on another screen',
    (bool) preg_match("/else if \\(which === 'inbox'\\) \\{[^}]*\\}\\s*(?:\\/\\*.*?\\*\\/\\s*)?else \\{ show\\('overview'\\); loadOverview\\(\\); \\}/s", $srJs));
$srNav = StudioSections::navHtml();
ck('studio sections: the drawn sidebar has one tab per section, the first one current',
    substr_count($srNav, 'data-tab="') === count(array_filter($srAll, static fn($s) => empty($s['parent']))) && (bool) preg_match('/^\s*<div class="nav-group">\s*<button class="tab active" data-tab="' . $srIds[0] . '" aria-current="page">/', $srNav));
$srMin = StudioSections::minRoles();
$srNgvP = array_values(array_filter($srAll, static fn($s) => $s['id'] === 'ngv'))[0] ?? [];
/* ADR 0010: NextGen Vanguard was folded under Members, with no sidebar entry, and
   staff could not find it. It has its own entry now; Members still links to it. */
ck('studio sections: NextGen Vanguard has its own sidebar entry under People (no longer hidden under Members), and Members still opens it',
    empty($srNgvP['parent']) && ($srNgvP['group'] ?? '') === 'People' && str_contains($srNav, 'data-tab="ngv"') && str_contains($srIdx, 'data-ngv-open="members"'));
foreach ($srAll as $s) if (!empty($s['parent'])) ck('studio sections: ' . $s['id'] . '\'s parent is a section', in_array($s['parent'], $srIds, true) && empty(array_values(array_filter($srAll, static fn($x) => $x['id'] === $s['parent']))[0]['parent']));

/* ADR 0010: the sidebar is organised by job, two tiers, with labels that say the same as the screen. */
$srGroups = StudioSections::GROUPS;
$srBadGroup = array_values(array_map(static fn($s) => $s['id'] . ' (' . $s['group'] . ')', array_filter($srAll, static fn($s) => !in_array($s['group'], $srGroups, true))));
ck('studio sidebar: every section sits under one of the job headings' . ($srBadGroup ? ' — ' . implode(', ', $srBadGroup) : ''), !$srBadGroup);
ck('studio sidebar: the job headings are the agreed set, at most eight, with Overview above them and one Settings',
    $srGroups === ['', 'People', 'Programmes & learning', 'Content & messages', 'Money', 'Oversight', 'Settings', 'Help'] && count($srGroups) <= 8
    && $srAll[0]['id'] === 'overview' && $srAll[0]['group'] === '');
ck('studio sidebar: the headings are drawn in that order, and none is empty',
    array_keys(StudioSections::groups(true)) === $srGroups
    && (static function () use ($srNav, $srGroups): bool {
        $at = -1;
        foreach (array_slice($srGroups, 1) as $g) { $p = strpos($srNav, '>' . htmlspecialchars($g, ENT_QUOTES, 'UTF-8') . '<'); if ($p === false || $p < $at) return false; $at = $p; }
        return true;
    })());
$srLabels = array_column($srAll, 'label');
$srDupLabels = array_keys(array_filter(array_count_values($srLabels), static fn($n) => $n > 1));
ck('studio sidebar: no two sections share a label' . ($srDupLabels ? ' — ' . implode(', ', $srDupLabels) : ''), !$srDupLabels);
$srHidden = array_values(array_filter($srIds, static fn($id) => !str_contains($srNav, 'data-tab="' . $id . '"')));
ck('studio sidebar: every section can be reached from the sidebar (none hidden under another)' . ($srHidden ? ' — ' . implode(', ', $srHidden) : ''), !$srHidden);
ck('studio sidebar: there are two tiers only — no section has a parent now',
    !array_filter($srAll, static fn($s) => !empty($s['parent'])));
$srPlace = static fn(string $id): array => array_values(array_filter($srAll, static fn($s) => $s['id'] === $id))[0] ?? [];
ck('studio sidebar: Academy applications sit with the Academy, not under content',
    ($srPlace('inbox')['label'] ?? '') === 'Academy applications' && ($srPlace('inbox')['group'] ?? '') === 'Programmes & learning' && ($srPlace('academy')['group'] ?? '') === 'Programmes & learning');
ck('studio sidebar: the gate register and the NGV register have different names',
    ($srPlace('attendance')['label'] ?? '') === 'Gate attendance'
    && in_array('Vanguard attendance', array_column($srNgvP['frames'] ?? [], 'label'), true) && !in_array('Attendance', array_column($srNgvP['frames'] ?? [], 'label'), true));
ck('studio sidebar: Activity and AI Ops are under Oversight, not in the folded Settings',
    ($srPlace('activity')['group'] ?? '') === 'Oversight' && ($srPlace('aiops')['group'] ?? '') === 'Oversight');
/* Each sidebar label is the screen's own <h1>, word for word, so a person knows they arrived. */
$srNoMatch = [];
foreach ($srAll as $s) {
    if (!empty($s['frames'])) { if (!str_contains($srFrameHtml, '<h1>' . htmlspecialchars($s['label'], ENT_QUOTES, 'UTF-8') . '</h1>')) $srNoMatch[] = $s['id']; continue; }
    $p = strpos($srIdx, 'id="' . $s['id'] . 'View"');
    $h1 = ($p !== false && preg_match('~<h1[^>]*>(.*?)</h1>~s', $srIdx, $m, 0, $p)) ? html_entity_decode(trim(strip_tags($m[1])), ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
    if ($h1 !== $s['label']) $srNoMatch[] = $s['id'] . ' ("' . $s['label'] . '" vs "' . (string) $h1 . '")';
}
ck('studio sidebar: every label matches its screen\'s heading' . ($srNoMatch ? ' — ' . implode(', ', $srNoMatch) : ''), !$srNoMatch);
ck('studio sidebar: the headings aligned in ADR 0010 say what the sidebar says',
    str_contains($srIdx, '<h1>Team directory</h1>') && str_contains($srIdx, '<h1>Academy applications</h1>') && str_contains($srIdx, '<h1>Gate attendance</h1>')
    && str_contains($srIdx, '<h1>Design</h1>') && !str_contains($srIdx, '<h1>Design studio</h1>') && !str_contains($srIdx, '<h1>Inbox</h1>'));
/* NGV staff pages send a signed-out person to the Studio's sign-in, not the Academy Studio. */
$srNgvOut = [];
foreach (['members', 'desk', 'attendance', 'fines', 'books', 'courses', 'edit'] as $pg) {
    $src = (string) file_get_contents(AV_ROOT . '/academy/ngv/' . $pg . '.php');
    if (str_contains($src, 'Sign in at the Academy Studio') || !str_contains($src, 'href="/admin/"') || !str_contains($src, 'Sign in to the Studio')) $srNgvOut[] = $pg;
}
ck('ngv pages: signed out, they point to the Studio sign-in (/admin/)' . ($srNgvOut ? ' — ' . implode(', ', $srNgvOut) : ''), !$srNgvOut);
ck('studio sections: old names still open their screen (homepage, pages → site)', ($srMin['homepage'] ?? '') === $srMin['site'] && ($srMin['pages'] ?? '') === $srMin['site']);

/* The server: every action assigned, exactly once. */
$srList = static function (string $name) use ($srApi): array {
    if (!preg_match('/\$' . $name . ' = \[(.*?)\n    \];/s', $srApi, $m)) return [];
    $body = (string) preg_replace('~//[^\n]*|/\*.*?\*/~s', '', $m[1]);
    preg_match_all("/'([a-z0-9_]+)'/", $body, $mm);
    return $mm[1];
};
$srSuper = $srList('superadminOnly'); $srMgmt = $srList('managementOnly'); $srEd = $srList('editorAllowed');
$srSwitch = substr($srApi, (int) strpos($srApi, 'switch ($action)'));
preg_match_all("/case '([a-z0-9_]+)':/", $srSwitch, $srCases);
$srCases = array_values(array_unique($srCases[1]));
$srUnassigned = array_values(array_diff($srCases, $srSuper, $srMgmt, $srEd));
ck('studio api: every action is assigned to editor, management or Super Admin' . ($srUnassigned ? ' — unassigned: ' . implode(', ', $srUnassigned) : ''), !$srUnassigned && count($srCases) > 200);
$srTwice = array_values(array_intersect($srEd, array_merge($srSuper, $srMgmt)));
ck('studio api: no action is both an editor\'s and restricted' . ($srTwice ? ' — ' . implode(', ', $srTwice) : ''), !$srTwice);
ck('studio api: an unassigned action is refused below Super Admin, and logged',
    str_contains($srApi, "if (\$needs === '') {") && str_contains($srApi, "\$needs = 'superadmin';") && str_contains($srApi, 'unlisted action'));

/* Where the sidebar hides a section from editors, its actions are hidden too. */
$srBehind = ['celebrations' => ['cel_list', 'cel_save', 'cel_delete'], 'communities' => ['comm_list', 'comm_save', 'comm_delete'],
             'gifts' => ['gifts_list', 'gifts_submit', 'gifts_decide']];
$srLeak = [];
foreach ($srBehind as $sec => $acts) {
    if (($srMin[$sec] ?? 'editor') === 'editor') continue;
    foreach ($acts as $a) if (in_array($a, $srEd, true) || !in_array($a, array_merge($srMgmt, $srSuper), true)) $srLeak[] = $a;
}
ck('studio api: a section hidden from editors is closed to them on the server too' . ($srLeak ? ' — ' . implode(', ', $srLeak) : ''), !$srLeak);

/* The screen is in the address, and one search reaches everything. */
ck('studio links: opening a screen writes it to the address, and Back/Forward reopen it',
    str_contains($srJs, 'history.pushState(null') && str_contains($srJs, "window.addEventListener('popstate'") && str_contains($srJs, 'function openFromHash()'));
ck('studio links: a member-desk pane is in the address too (#members/offline)', str_contains($srJs, "setHash('members', which, true)"));
ck('studio links: a screen the role may not open is dropped from the address, not shown under its name',
    (bool) preg_match('/if \(location\.hash\) \{ try \{ history\.replaceState\(null, \'\', location\.pathname/', $srJs));
$srPage = StudioSections::forPage();
ck('studio search: the page carries every section and the other staff consoles for Ctrl+K',
    count($srPage['sections']) === count($srIds) && count($srPage['consoles']) > 0
    && !array_filter($srPage['consoles'], static fn($c) => !isset(AdminRoles::RANK[$c['min']]) || !str_starts_with($c['url'], '/')));
ck('studio search: it is a labelled dialog that Escape closes, giving focus back',
    str_contains($srIdx, 'role="dialog" aria-modal="true" aria-labelledby="findTitle"') && str_contains($srJs, "if (e.key === 'Escape') { e.preventDefault(); findClose(true); }")
    && str_contains($srJs, 'findTrigger.focus()'));

/* Consoles that were their own pages are inside the Studio now. */
$srNgv = array_values(array_filter($srAll, static fn($s) => $s['id'] === 'ngv'))[0] ?? [];
$srNgvUrls = array_column($srNgv['frames'] ?? [], 'url');
ck('studio consoles: NextGen Vanguard is one section, its staff pages tabs inside it',
    in_array('/academy/ngv/members.php', $srNgvUrls, true) && in_array('/academy/ngv/fines.php', $srNgvUrls, true) && in_array('/academy/ngv/desk.php', $srNgvUrls, true) && ($srNgv['min'] ?? '') === 'admin');
$srOwnNav = [];
foreach (StudioSections::framed() as $s) foreach ($s['frames'] as $f) {
    $file = AV_ROOT . rtrim($f['url'], '/') ; if (is_dir($file)) $file .= '/index.php';
    $src = is_file($file) ? (string) file_get_contents($file) : '';
    if ($src === '' || !str_contains($src, '_in-studio.php')) $srOwnNav[] = $f['url'];
}
ck('studio consoles: every page opened inside the Studio drops its own navigation there' . ($srOwnNav ? ' — ' . implode(', ', $srOwnNav) : ''), !$srOwnNav);
$srIn = (string) file_get_contents(AV_ROOT . '/academy/ngv/_in-studio.php');
ck('studio consoles: …but keeps its own buttons and status line, and is unchanged on its own',
    str_contains($srIn, "window.top !== window.self") && !preg_match('/\.in-studio \.top \{ display: none/', $srIn) && str_contains($srIn, '.in-studio .top .msg:empty'));
ck('studio consoles: the pages they replace are no longer listed as separate consoles',
    !array_filter(StudioSections::CONSOLES, static fn($c) => in_array($c['url'], $srNgvUrls, true) || $c['url'] === '/give/manage.php'));
ck('studio sidebar: the settings start folded, and open themselves when one of their screens is opened',
    in_array('Settings', StudioSections::FOLDED, true) && str_contains($srNav, 'class="nav-group-h nav-fold" aria-expanded="false"') && str_contains($srJs, 'if (fold && fold.hidden) setFold(fold, true);'));

/* The Control Room skin: the Studio's own, self-hosted, licensed. */
$srCss = (string) file_get_contents(AV_ROOT . '/admin/admin.css');
ck('studio skin: Geist is served from this site, with its licence beside it (no third-party font host)',
    is_file(AV_ROOT . '/assets/site/fonts/geist-variable.woff2') && is_file(AV_ROOT . '/assets/site/fonts/licenses/geist-OFL.txt')
    && str_contains($srCss, 'url("/assets/site/fonts/geist-variable.woff2")'));
ck('studio skin: its tokens are scoped to the Studio (body.studio), so the public site keeps its own look',
    (bool) preg_match('/body\.studio \{\s*--bg: #fafaf9;/', $srCss) && (bool) preg_match('/:root\[data-theme="dark"\] body\.studio \{/', $srCss));
ck('studio skin: no !important was needed for it', !preg_match('/Control Room skin[\s\S]*!important/', $srCss));
