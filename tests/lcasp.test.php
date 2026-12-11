<?php
/**
 * tests/lcasp.test.php — LCASP 2027 at /lcasp/ (lcasp/index.php).
 *
 *   · the short address: the old LCASP addresses send people to /lcasp/, and
 *     the sitemap and the STS programme list point there;
 *   · the page renders every part, in the order a reader needs it;
 *   · the interactive parts have their hooks, and still show everything without JS;
 *   · STS colours in this site's own type (no STS font);
 *   · the budget adds up to ₦20m, and the Lead's personal pay stays off the page.
 */
declare(strict_types=1);

$lc = render_page(AV_ROOT . '/lcasp/index.php');
ck('lcasp: the page renders with its title', str_contains($lc, 'Lagos Community Schools Advancement Project') && str_contains($lc, '<link rel="canonical" href="https://afrovanguard.org.ng/lcasp/"'));

$order = ['id="about"', 'id="journey"', 'id="learn"', 'id="year"', 'id="centres"', 'id="take-part"', 'id="money"', 'id="accountability"'];
$pos = array_map(static fn(string $id): int => (int) strpos($lc, $id), $order);
ck('lcasp: sections run what it is → a child’s year → learning → the plan and centres → take part → money and accountability',
   !in_array(0, $pos, true) && $pos === array_values(array_unique($pos)) && $pos == (function ($p) { sort($p); return $p; })($pos));

ck('lcasp: a child’s year has all five stages, as tabs JS reveals', substr_count($lc, 'data-lc-panel') === 9 && str_contains($lc, 'data-lc-tablist hidden') && str_contains($lc, 'School Storm') && str_contains($lc, 'Celebration of Afrovanguard'));
ck('lcasp: the targets switch between one centre and all 10, both figures shown without JS', str_contains($lc, 'data-lc-switch hidden') && str_contains($lc, 'data-one="300"') && str_contains($lc, 'One centre: 300'));
ck('lcasp: the plan marks today’s stage “Now” and opens it', substr_count($lc, 'class="lc-now"') === 1 && preg_match('~<li class="is-now">\s*<details open~', $lc) === 1);
ck('lcasp: the sponsorship picker lists all seven packages and feeds the email button', substr_count($lc, 'name="lc-pkg"') === 7 && str_contains($lc, 'data-lc-sponsor-link'));
ck('lcasp: risks open one at a time', substr_count($lc, 'data-lc-acc="risk"') === 8);
ck('lcasp: the DNS/NGV feel: a poster hero with a facts panel, no scorecard, one closing band', !str_contains($lc, 'lc-glance') && str_contains($lc, '<dl class="lc-facts">') && !str_contains($lc, 'lc-bars--score') && substr_count($lc, 'class="lc-close"') === 1);
ck('lcasp: money and accountability are four tabs (sources, budget, who answers, risks)', substr_count($lc, 'id="lc-mt-') === 4);
ck('lcasp: its script is loaded', str_contains($lc, '/lcasp/lcasp.js'));

$css = (string) file_get_contents(AV_ROOT . '/lcasp/lcasp.css');
ck('lcasp: STS colours (blue, navy, red)', str_contains($css, '#1b39e8') && str_contains($css, '#001f5f') && str_contains($css, '#e8123c'));
ck('lcasp: this site’s own type, no STS font', !preg_match('/poppins/i', $css . $lc) && str_contains($css, 'var(--av-serif'));

ck('lcasp: the budget adds up to ₦20m', preg_match('~<tfoot><tr><th scope="row">Total</th><td>₦20m</td>~u', $lc) === 1);
ck('lcasp: the Project Lead’s pay and commission stay off the public page', !preg_match('/\b(?:[Cc]ommission|[Rr]emuneration|MOU)\b|₦150,000|₦950,000/u', $lc));
ck('lcasp: no child data is offered to sponsors', str_contains($lc, 'No sponsor gets marketing access to the children'));

$ht = (string) file_get_contents(AV_ROOT . '/.htaccess');
ck('lcasp: /projects/sts/lcasp(.html) sends people to /lcasp/', str_contains($ht, 'RewriteRule ^projects/sts/lcasp(?:\.html|/)?$ /lcasp/ [R=301,L]'));
ck('lcasp: the sitemap lists /lcasp/', str_contains((string) file_get_contents(AV_ROOT . '/lib/Sitemap.php'), "['lcasp/', "));
ck('lcasp: the STS page links LCASP to /lcasp/', str_contains((string) file_get_contents(AV_ROOT . '/lib/projects_content.php'), "Project)', '/lcasp/'"));
