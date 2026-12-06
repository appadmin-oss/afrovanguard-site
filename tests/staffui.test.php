<?php
/**
 * The staff UI kit (partials/staff-ui.php, audit 2026-12-05 finding 18).
 *   · each piece escapes, labels itself for screen readers, and says what "none" means;
 *   · its look is on the --afg-* tokens only;
 *   · the NGV staff pages are on it (tokens, toast, confirm dialog, filter bar, table, empty state);
 *   · no control in admin/ or mentorship/ is only a bare verb ("Save", "OK", "Cancel").
 */
declare(strict_types=1);
require_once AV_ROOT . '/partials/staff-ui.php';

/* ── table ───────────────────────────────────────────────────────── */
$t = StaffUi::table(['who' => 'Member', 'amt' => ['label' => 'Amount', 'num' => true], 'act' => ''],
    [['who' => '<b>Tunde</b>', 'amt' => '₦2,000', 'act' => StaffUi::raw('<button class="btn">Void fine</button>'), '_class' => 'bad']],
    ['label' => 'Fines on this page']);
ck('ui table: cells are escaped', str_contains($t, '&lt;b&gt;Tunde&lt;/b&gt;') && !str_contains($t, '<b>Tunde</b>'));
ck('ui table: raw() passes HTML through', str_contains($t, '<button class="btn">Void fine</button>'));
ck('ui table: says what it holds (aria-label) and scopes its headings', str_contains($t, 'aria-label="Fines on this page"') && str_contains($t, '<th scope="col" class="num">Amount</th>'));
ck('ui table: a number column is marked on its cells too', str_contains($t, '<td class="num">₦2,000</td>'));
ck('ui table: a row class is applied', str_contains($t, '<tr class="bad">'));
ck('ui table: it scrolls on a narrow screen rather than breaking the page', str_starts_with($t, '<div class="sui-scroll">'));
$none = StaffUi::table(['a' => 'A'], [], ['label' => 'x', 'empty' => 'No fines yet.']);
ck('ui table: no rows → the empty state, not an empty grid', str_contains($none, 'sui-empty') && str_contains($none, 'No fines yet.') && !str_contains($none, '<table'));
ck('ui table: a ready-made empty state is used as given', StaffUi::table(['a' => 'A'], [], ['empty' => StaffUi::raw('<p id="e">x</p>')]) === '<p id="e">x</p>');

/* ── filter bar ──────────────────────────────────────────────────── */
$fields = [['name' => 'q', 'label' => 'Search', 'placeholder' => 'Name or email', 'wide' => true],
           ['name' => 'st', 'label' => 'Standing', 'type' => 'select', 'options' => ['open' => 'Still owing', 'paid' => 'Paid']],
           ['name' => 'from', 'label' => 'From', 'type' => 'date'],
           ['name' => 'imp', 'label' => 'Imported', 'type' => 'check', 'value' => 'import']];
$fb = StaffUi::filterBar($fields, ['label' => 'Filter fines', 'submit' => 'Show fines', 'action' => '#list', 'values' => ['q' => 'a"b', 'st' => 'paid', 'imp' => 'import']]);
ck('ui filter: a GET form with a name', str_contains($fb, 'method="get"') && str_contains($fb, 'aria-label="Filter fines"'));
ck('ui filter: values come back, escaped', str_contains($fb, 'value="a&quot;b"'));
ck('ui filter: the chosen option is selected, and "Any" is offered', str_contains($fb, '<option value="paid" selected>Paid</option>') && str_contains($fb, '<option value="">Any</option>'));
ck('ui filter: a ticked box stays ticked', (bool) preg_match('~name="imp" value="import" checked~', $fb));
ck('ui filter: the submit says what it does', str_contains($fb, '<button class="btn" type="submit">Show fines</button>'));
ck('ui filter: "Clear filters" appears once something is set, keeping the anchor', str_contains($fb, '<a class="btn" href="?#list">Clear filters</a>'));
ck('ui filter: …and not before', !str_contains(StaffUi::filterBar($fields, ['label' => 'x', 'submit' => 'Show fines', 'values' => []]), 'Clear filters'));
ck('ui filter: a date field is a date input', str_contains($fb, '<input type="date" name="from"'));

/* ── form row ────────────────────────────────────────────────────── */
$fr = StaffUi::formRow('Amount (₦)', '<input id="amt" name="amt">', 'Blank takes the usual amount.', 'amt');
ck('ui form row: the label points at its control', str_contains($fr, '<label for="amt">Amount (₦)</label>'));
ck('ui form row: the help is tied to the control', str_contains($fr, 'aria-describedby="amt-help"') && str_contains($fr, '<p class="sui-help" id="amt-help">Blank takes the usual amount.</p>'));
ck('ui form row: no help, no dangling describedby', !str_contains(StaffUi::formRow('A', '<input id="a">', '', 'a'), 'aria-describedby'));

/* ── empty state ─────────────────────────────────────────────────── */
$es = StaffUi::emptyState('No fines yet.', 'Issue one above.', ['href' => '#issue', 'label' => 'Issue a fine']);
ck('ui empty: announced, with a title, a line and a way to act', str_contains($es, 'role="status"') && str_contains($es, 'No fines yet.') && str_contains($es, '<a class="btn" href="#issue">Issue a fine</a>'));
ck('ui empty: escapes', str_contains(StaffUi::emptyState('<x>'), '&lt;x&gt;'));

/* ── foot: confirm dialog + toast ────────────────────────────────── */
$ft = StaffUi::foot();
ck('ui foot: one confirm dialog, labelled by its question', str_contains($ft, '<dialog class="sui-confirm" id="suiConfirm" aria-labelledby="suiConfirmT">'));
ck('ui foot: going back is the safe default, and both buttons say what they do', str_contains($ft, 'id="suiConfirmBack">Go back<') && str_contains($ft, 'id="suiConfirmGo">Confirm<'));
ck('ui foot: the toast is a live region', str_contains($ft, 'id="suiToast" role="status" aria-live="polite"'));
$head = StaffUi::head();
ck('ui head: loads the tokens, then the kit, each cache-busted', strpos($head, 'tokens.css?v=') < strpos($head, 'staff-ui.css?v=') && str_contains($head, 'staff-ui.js?v=') && str_contains($head, ' defer'));

/* ── on the tokens only ──────────────────────────────────────────── */
$css = (string) file_get_contents(AV_ROOT . '/assets/site/staff-ui.css');
ck('ui css: no colour of its own — every colour is an --afg token', !preg_match('/#[0-9a-f]{3,8}\b/i', $css));
ck('ui css: radius, space and type come from tokens', str_contains($css, 'var(--afg-radius-md)') && str_contains($css, 'var(--afg-space-') && str_contains($css, 'var(--afg-text-sm)'));
ck('ui css: the toast honours reduced motion', str_contains($css, 'prefers-reduced-motion'));
$js = (string) file_get_contents(AV_ROOT . '/assets/site/staff-ui.js');
ck('ui js: StaffUi.toast and StaffUi.confirm', str_contains($js, 'window.StaffUi = { toast: toast, confirm: confirmIt }'));
ck('ui js: confirm resolves true only for the go button', str_contains($js, "resolve(d.returnValue === 'go')"));
ck('ui js: focus starts on going back, and returns where it was', str_contains($js, "getElementById('suiConfirmBack').focus()") && str_contains($js, 'back.focus()'));
ck('ui js: data-confirm forms and buttons ask first', str_contains($js, "hasAttribute('data-confirm')") && str_contains($js, 'ev.preventDefault()'));
ck('ui js: without <dialog>, the browser confirm still asks', str_contains($js, 'window.confirm('));

/* ── the NGV staff pages are on it ───────────────────────────────── */
$style = (string) file_get_contents(AV_ROOT . '/academy/ngv/_staff-style.php');
ck('ngv staff: the shared chrome loads the kit', str_contains($style, "require_once dirname(__DIR__, 2) . '/partials/staff-ui.php'") && str_contains($style, 'echo StaffUi::head();'));
ck('ngv staff: its colours, type, radius and focus are tokens', str_contains($style, '--ink:var(--afg-ink)') && str_contains($style, '--line:var(--afg-border)')
    && str_contains($style, '--r:var(--afg-radius-md)') && str_contains($style, 'font-family:var(--afg-font-body)') && str_contains($style, 'var(--afg-focus)'));
foreach (['fines', 'books', 'courses', 'reading-review'] as $pg) {
    $src = (string) file_get_contents(AV_ROOT . "/academy/ngv/$pg.php");
    ck("ngv staff: $pg.php uses the shared chrome, light, with the kit's dialog and toast",
        str_contains($src, "require __DIR__ . '/_staff-style.php'") && str_contains($src, '<html lang="en" data-theme="light">') && str_contains($src, '<?= StaffUi::foot() ?>'));
    if ($pg !== 'reading-review') {
        ck("ngv staff: $pg.php asks through the kit, never the browser's confirm()", !preg_match('/(?<![.\w])confirm\(/', $src) && str_contains($src, 'StaffUi.confirm('));
        ck("ngv staff: $pg.php's messages go through the kit's toast", str_contains($src, 'function toast(t, good) { StaffUi.toast(t, good); }'));
    }
}
$fines = (string) file_get_contents(AV_ROOT . '/academy/ngv/fines.php');
ck('ngv staff: the fines filter is the kit\'s filter bar', str_contains($fines, 'StaffUi::filterBar(') && str_contains($fines, "'submit' => 'Show fines'"));
ck('ngv staff: recent imports is the kit\'s table', str_contains($fines, "['label' => 'Recent fine imports']"));
ck('ngv staff: no fines, or none matching, is the kit\'s empty state with a way on', str_contains($fines, "StaffUi::emptyState('No fines yet.'") && str_contains($fines, "StaffUi::emptyState('No fine matches these filters.'"));
ck('ngv staff: the import confirm names what it does', str_contains($fines, "label = 'Charge ' + n + ' fine'") && str_contains($fines, '{ go: label,'));
$rr = (string) file_get_contents(AV_ROOT . '/academy/ngv/_reading-review.php');
ck('ngv staff: the review desk uses the kit\'s toast where its host has one', str_contains($rr, "window.StaffUi && document.getElementById('suiToast')"));

/* ── No bare-verb controls, now in admin/ and mentorship/ too ─────── */
$vagueSweep = static function (string $src): array {
    $bare = ['review', 'view', 'open', 'details', 'more', 'manage', 'ok', 'continue', 'submit', 'go', 'save', 'edit',
             'show', 'find', 'filter', 'send', 'send it', 'post it', 'record it', 'report it', 'reject', 'void', 'waive',
             'revoke', 'attach', 'receipt', 'preview', 'reset', 'lift', 'excuse', 'decline', 'clear', 'enrol', 'cancel'];
    $hits = [];
    $src = (string) preg_replace('~<\?(?:=|php)?.*?\?>~s', "\x01", $src);
    if (preg_match_all('~<(a|button)\b[^>]*>(.*?)</\1>~si', $src, $m)) {
        foreach ($m[2] as $inner) {
            if (str_contains($inner, "\x01")) continue;
            $tx = mb_strtolower(trim(preg_replace('~[\s→↗›‹×]+~u', ' ', strip_tags($inner))));
            if (in_array($tx, $bare, true)) $hits[] = $tx;
        }
    }
    return $hits;
};
ck('labels: the sweep names a bare verb (planted)', $vagueSweep('<button id="x">Save</button><a href="#">Preview ↗</a><button>Save event</button>') === ['save', 'preview']);
$swept = array_merge(glob(AV_ROOT . '/admin/*.php') ?: [], glob(AV_ROOT . '/mentorship/*.php') ?: []);
ck('labels: admin/ and mentorship/ are swept', count($swept) >= 5);
foreach ($swept as $file) {
    $hits = $vagueSweep((string) file_get_contents($file));
    ck('labels: no control in ' . substr($file, strlen(AV_ROOT) + 1) . ' is only a bare verb' . ($hits ? ' (found: ' . implode(', ', array_unique($hits)) . ')' : ''), !$hits);
}
ck('labels: the kit\'s own controls pass', !$vagueSweep($ft) && !$vagueSweep($fb) && !$vagueSweep($es));
ck('labels: the workflow dialog\'s fallback is "Confirm", not "OK"', str_contains((string) file_get_contents(AV_ROOT . '/admin/site.js'), "o.go || 'Confirm'"));
