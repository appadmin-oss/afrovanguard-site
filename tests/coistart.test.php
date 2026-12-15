<?php
/**
 * tests/coistart.test.php — the COI getting-started page (/coi/start/).
 *
 * The page states facts the site enforces, so it must read them from the same
 * place: the seat count from Circles::size(). It sends members to the tool and
 * to the safeguarding desk, and the sitemap lists it with no /mentorship/ path
 * left after the move to /coi/ (ADR 0032).
 */
declare(strict_types=1);

$html = render_page(AV_ROOT . '/coi/start/index.php');
$seats = Circles::size();

ck('coi start: renders with its headline', str_contains($html, '<h1>Getting started in your Circle of Influence</h1>'));
ck('coi start: the circle size comes from Circles::size()',
   str_contains($html, 'A circle of ' . ($seats + 1) . '</h2>') && str_contains($html, 'up to ' . $seats . ' Vanguards'));
ck('coi start: links to the COI tool', substr_count($html, 'href="/coi/"') >= 2);
ck('coi start: concerns go to the safeguarding desk', str_contains($html, 'href="/safeguarding/"'));
ck('coi start: the 60-minute agenda adds up to 60',
   preg_match_all('~<td class="mt-num">(\d+)</td>~', $html, $m) && array_sum(array_map('intval', $m[1])) === 60);
ck('coi start: no accountability-partner wording', stripos($html, 'accountability partner') === false);
ck('coi start: /coi/ links to it', str_contains((string) file_get_contents(AV_ROOT . '/coi/index.php'), 'href="/coi/start/"'));
ck('coi start: site search finds it for "how coi works"',
   in_array('/coi/start/', array_slice(array_column(SiteSearch::query('how coi works'), 'url'), 0, 3), true));

$sm = (string) file_get_contents(AV_ROOT . '/lib/Sitemap.php');
ck('sitemap: lists coi/start/', str_contains($sm, "['coi/start/'"));
ck('sitemap: no mentorship/ path left', !preg_match("~\\['mentorship/~", $sm));
