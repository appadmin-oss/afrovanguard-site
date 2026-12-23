<?php
/**
 * The README, handbook, ADRs and writing guide (audit 2026-12-05, finding 20) stay true:
 * every file they link to exists, every name they tell you to use exists in the code,
 * the ADRs are numbered and indexed, and the writing guide's banned words are the sweep's.
 */
declare(strict_types=1);
$rd = static fn(string $p) => (string) @file_get_contents(AV_ROOT . '/' . $p);

foreach (['README.md', 'CLAUDE.md', 'docs/HANDBOOK.md', 'docs/writing-guide.md', 'docs/adr/README.md'] as $doc) {
    $src = $rd($doc);
    ck("docs: $doc exists", $src !== '');
    /* Relative links resolve. */
    preg_match_all('~\]\(((?!https?:|#|mailto:)[^)#\s]+)~', $src, $m);
    $bad = array_filter(array_unique($m[1]), static fn($l) => !file_exists(dirname(AV_ROOT . '/' . $doc) . '/' . $l));
    ck("docs: every link in $doc resolves" . ($bad ? ' (missing: ' . implode(', ', $bad) . ')' : ''), !$bad);
    /* Paths named in backticks exist (files and folders that look like repository paths). */
    preg_match_all('~`((?:lib|tools|tests|partials|assets|docs|db|admin|academy|tasks|portal|\.github)/[A-Za-z0-9_./-]+?)`~', $src, $p);
    $gone = array_filter(array_unique($p[1]), static function ($x) {
        $x = preg_replace('~\{[^}]*\}.*$|<[^>]*>.*$|\*.*$~', '', $x);
        return $x !== '' && !file_exists(AV_ROOT . '/' . rtrim($x, '/')) && !str_contains($x, 'NNNN');
    });
    ck("docs: every path named in $doc exists" . ($gone ? ' (missing: ' . implode(', ', $gone) . ')' : ''), !$gone);
}

/* The names the handbook tells you to use are real. */
$code = static fn(string $f, string $needle) => str_contains($rd($f), $needle);
ck('docs: HOLD_ABOVE is ₦5,000, as the handbook says', $code('lib/NgvLedger.php', 'public const HOLD_ABOVE = 5000;') && str_contains($rd('docs/HANDBOOK.md'), '₦5,000'));
ck('docs: av_csrf_require / av_csrf_valid exist', $code('lib/security.php', 'function av_csrf_require(') && $code('lib/security.php', 'function av_csrf_valid('));
ck('docs: $managementOnly exists in admin/api.php', $code('admin/api.php', '$managementOnly = ['));
ck('docs: NgvAccess::MAP exists', $code('lib/NgvAccess.php', 'public const MAP = ['));
ck('docs: Approvals needsFor / hold / runHeld exist', $code('lib/Approvals.php', 'public static function needsFor(') && $code('lib/Approvals.php', 'public static function hold(') && $code('lib/Approvals.php', 'public static function runHeld('));
ck('docs: AdminAudit::log takes (area, action, target, detail, undo, actor, diff)', $code('lib/AdminAudit.php', 'public static function log(string $area, string $action, string $target = \'\', string $detail = \'\', ?array $undo = null, ?string $actor = null, array $diff = [])'));
ck('docs: StaffUi.confirm / toast and the PHP pieces exist', $code('assets/site/staff-ui.js', 'window.StaffUi = { toast: toast, confirm: confirmIt, reason: reasonIt }') && $code('partials/staff-ui.php', 'public static function emptyState('));
ck('docs: tools/migrate.php has "new"', $code('tools/migrate.php', "case 'new':"));

/* ADRs: numbered from 0001 without gaps, each indexed, each with Status/Context/Decision/Consequences. */
$adrs = array_map('basename', glob(AV_ROOT . '/docs/adr/[0-9][0-9][0-9][0-9]-*.md') ?: []);
sort($adrs);
$nums = array_map(static fn($f) => (int) substr($f, 0, 4), $adrs);
ck('docs: ADRs run from 0001 without a gap', $nums !== [] && $nums === range(1, count($nums)));
$idx = $rd('docs/adr/README.md');
foreach ($adrs as $f) {
    $a = $rd("docs/adr/$f");
    ck("docs: ADR $f is indexed", str_contains($idx, "]($f)"));
    ck("docs: ADR $f has status, context, decision, consequences", str_contains($a, '**Status:**') && str_contains($a, '## Context') && str_contains($a, '## Decision') && str_contains($a, '## Consequences'));
}

/* The writing guide's banned words are exactly what the sweeps refuse. */
$guide = $rd('docs/writing-guide.md');
preg_match('~banned on their own: ([a-z, ]+)\.~', $guide, $g);
$listed = array_map('trim', explode(',', $g[1] ?? ''));
preg_match("~\\\$bare = \[(.*?)\];~s", $rd('tests/staffui.test.php'), $s);
preg_match_all("~'([a-z ]+)'~", $s[1] ?? '', $sw);
$sweepSingle = array_values(array_filter($sw[1], static fn($w) => !str_contains($w, ' ')));
ck('docs: the writing guide lists the sweep\'s banned single words', $listed !== [''] && array_diff($sweepSingle, $listed) === [] && array_diff($listed, $sweepSingle) === []);
ck('docs: …and names the tests that hold it', str_contains($guide, 'tests/ngvconsole.test.php') && str_contains($guide, 'tests/staffui.test.php'));
