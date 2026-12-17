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
   preg_match('/@media \(max-width:600px\)\{[^@]*\.ppl-sub>\.ppl-grid>li:nth-child\(n\+' . ($cap + 1) . '\)\{display:none\}/', $css) === 1);
ck('people/phone: …and shows the phone-only "See all" link there, hidden elsewhere',
   str_contains($css, '.ppl-seeall--phone{display:none}')
   && preg_match('/@media \(max-width:600px\)\{[^@]*\.ppl-seeall--phone\{display:block\}/', $css) === 1);
ck('people/phone: a list longer than the cap gets a link even when it fits on a desk',
   str_contains($php, 'if (count($list) <= PPL_PHONE_CAP) return \'\';')
   && str_contains($php, "count(\$list) <= PPL_LEAD_CAP ? 'ppl-seeall ppl-seeall--phone' : 'ppl-seeall'"));
