<?php
/**
 * tests/peoplephone.test.php — P46: the people page on a phone.
 *
 * A long name ran past the edge of its trustee card, because the name was
 * held to one line. On a phone the page also showed up to sixteen names for
 * each directorate before the full directory repeated them all.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$css = (string) file_get_contents(AV_ROOT . '/people/people.css');
$php = (string) file_get_contents(AV_ROOT . '/people/index.php');

ck('people/phone: a leader\'s name is never held to one line',
   !preg_match('/\.ppl-lead-n\s*\{[^}]*white-space\s*:\s*nowrap/', $css)
   && preg_match('/\.ppl-lead-n\s*\{[^}]*white-space\s*:\s*normal[^}]*overflow-wrap\s*:\s*break-word/', $css) === 1);

preg_match("/define\('PPL_PHONE_CAP',\s*(\d+)\)/", $php, $cap);
$cap = (int) ($cap[1] ?? 0);
ck('people/phone: the phone cap is set', $cap > 0 && $cap < 16);
ck('people/phone: the CSS hides exactly the names past the cap',
   preg_match('/@media \(max-width:600px\)\{[^@]*\.ppl-sub>\.ppl-grid:not\(\.ppl-grid--all\)>li:nth-child\(n\+' . ($cap + 1) . '\)\{display:none\}/', $css) === 1);
ck('people/phone: …and shows the phone-only "See all" link there, hidden elsewhere',
   str_contains($css, '.ppl-seeall--phone{display:none}')
   && preg_match('/@media \(max-width:600px\)\{[^@]*\.ppl-seeall--phone\{display:block\}/', $css) === 1);
ck('people/phone: a list longer than the cap gets a link even when it fits on a desk',
   str_contains($php, 'if (count($list) <= PPL_PHONE_CAP) return \'\';')
   && str_contains($php, "count(\$list) <= PPL_LEAD_CAP ? 'ppl-seeall ppl-seeall--phone' : 'ppl-seeall'"));

/* ── P47: "See all" on a phone shows the whole team ─────────────────────── */
$js = (string) file_get_contents(AV_ROOT . '/people/people.js');
ck('people/phone: opening a team in place lifts the six-name cap',
   str_contains($js, "ul.classList.add('ppl-grid--all');"));

/* ── P47: every name on the page is sized the same smart way ───────────── */
require_once AV_ROOT . '/lib/people.php';
ck('names: a short name keeps its full size', av_name_step('Yemi Osho') === [0, false]);
ck('names: a longer name steps down once', av_name_step('Anuoluwapo Ogunbanjo')[0] === 1);
ck('names: a long name steps down twice', av_name_step('Olajumoke Valentina Ola')[0] === 2);
ck('names: a very long name steps down three times', av_name_step('Babasola Adenike Oluwaremilekun Akintoye')[0] === 3);
ck('names: a 13-letter word is flagged and steps down at least twice', av_name_step('Esther Nkechukwuyerem')  === [2, true]);
ck('names: the markup carries the step and escapes the name',
   av_name_html('Ada <b>') === '<span class="nm notranslate" data-nm="0">Ada &lt;b&gt;</span>');
$php = (string) file_get_contents(AV_ROOT . '/people/index.php');
ck('names: every card on the people page uses it (card, leader, patron, partner, volunteer of the month, profile)',
   substr_count($php, 'av_name_html(') === 6 && !preg_match('/class="ppl-(card|lead|pat|ptn|votm)-n"><a href="[^"]*"><\?= e\(/', $php));
ck('names: cards drawn in the browser use the same numbers',
   str_contains($js, 'var NM_STEPS = [' . implode(', ', AV_NAME_STEPS) . '], NM_LONG_WORD = ' . AV_NAME_LONG_WORD . ';')
   && str_contains($js, 'a.appendChild(nm)'));
preg_match_all('/\.nm\[data-nm="(\d)"\]\{font-size:([.\d]+)em/', $css, $nmCss);
$nmMap = array_combine($nmCss[1], $nmCss[2]);
ck('names: the browser fit starts from the CSS step sizes',
   str_contains($js, 'var NM_SIZE = [1, ' . (float) ($nmMap['1'] ?? 9) . ', ' . (float) ($nmMap['2'] ?? 9) . ', ' . (float) ($nmMap['3'] ?? 9) . '];'));
ck('names: a name never breaks inside a word, except a flagged long word',
   str_contains($css, '.nm{overflow-wrap:normal;word-break:normal}') && str_contains($css, '.nm[data-nm-word]{overflow-wrap:anywhere}'));

/* ── P47: the phone layout is built for a phone ─────────────────────────── */
ck('phone: the tiers are swipe rows that snap, with the next card peeking in',
   preg_match('/@media \(max-width:600px\)\{[^@]*\.ppl-lead-grid,\.ppl-pat-grid,\.ppl-ptn-grid,[^{]*\{[^}]*grid-auto-flow:column[^}]*overflow-x:auto[^}]*scroll-snap-type:x mandatory/', $css) === 1);
ck('phone: the teams open with a tap, from a real button that says whether it is open',
   str_contains($js, "b.type = 'button'; b.className = 'ppl-acc';") && str_contains($js, "b.setAttribute('aria-expanded', 'false'); b.setAttribute('aria-controls', grid.id);")
   && str_contains($css, '.ppl-group .ppl-sub.is-shut>:not(.ppl-sub-h){display:none}'));
ck('phone: …only on a phone, and they open again on a wider screen',
   str_contains($js, "window.matchMedia('(max-width:600px)')") && str_contains($js, "sub.classList.remove('is-acc', 'is-shut');"));
ck('phone: a link to a team opens it', str_contains($js, 'function openFromHash()'));
ck('phone: "On this page" sticks under the header and marks the section in view',
   str_contains($css, '.ppl-jump{position:sticky;top:var(--ppl-head,64px);z-index:10}') && str_contains($js, "a.setAttribute('aria-current', 'true');")
   && str_contains($css, '.ppl-jump-l a[aria-current]{'));
ck('phone: the directory is a dense list, not boxes',
   preg_match('/@media \(max-width:600px\)\{[^@]*\.ppl-dgrid \.ppl-card\{border:0;border-bottom:1px solid/', $css) === 1);
