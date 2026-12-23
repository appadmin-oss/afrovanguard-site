<?php
/**
 * tests/readprogress.test.php — the reading bar only on long reads; a project's tabs below the header.
 *
 * The owner: "remove the scroll progress tracker from ALL parts of the site. You may keep it on
 * the diary pages and other places where people would read." And the project tabs stuck at
 * top:0, on top of the sticky header, which showed through them. Run via tests/run.php.
 */
declare(strict_types=1);

require_once AV_ROOT . '/lib/partials.php';
$head = static function (array $o): string { ob_start(); render_head($o + ['title' => 'Test']); return (string) ob_get_clean(); };
ck('reading bar: a page that does not ask for it has none', !str_contains($head([]), 'id="read-progress"') && !str_contains($head(['site' => true]), 'id="read-progress"'));
ck('reading bar: a long read that asks for it has it', str_contains($head(['read_progress' => true]), 'id="read-progress"') && str_contains($head(['read_progress' => true, 'site' => true]), 'id="read-progress"'));

$asks = static fn(string $f) => (bool) preg_match("/'read_progress'\s*=>\s*true/", (string) file_get_contents(AV_ROOT . '/' . $f));
$reads = ['diary/article.php', 'diary/shared.php', 'diary/notebook.php', 'constitution/index.php', 'privacy-policy/index.php', 'terms/index.php', 'accessibility/index.php', 'blueprint.php'];
ck('reading bar: the diary entries and the long documents keep it', !array_filter($reads, static fn($f) => !$asks($f)));
$others = array_diff(array_map(static fn($f) => substr($f, strlen(AV_ROOT) + 1), array_merge(glob(AV_ROOT . '/*/index.php') ?: [], glob(AV_ROOT . '/projects/*.php') ?: [], glob(AV_ROOT . '/diary/*.php') ?: [])), $reads);
ck('reading bar: no other page asks for it', !array_filter($others, $asks));

$css = (string) file_get_contents(AV_ROOT . '/assets/site/avpj.css');
ck('project tabs: they stick below the header, not on it', (bool) preg_match('/\.avpj-jump\{position:sticky;top:var\(--avh-head-h/', $css));
ck('project tabs: on a solid background, so nothing shows through', (bool) preg_match('/\.avpj-jump\{[^}]*background:var\(--av-white/', $css) && !preg_match('/\.avpj-jump\{[^}]*rgba\(255,255,255,\.9/', $css));
ck('project tabs: a section opened from a tab lands below both bars', str_contains($css, 'scroll-margin-top:calc(var(--avh-head-h'));
ck('project tabs: the site script measures the header for them', str_contains((string) file_get_contents(AV_ROOT . '/assets/site/avh.js'), "setProperty('--avh-head-h'"));
