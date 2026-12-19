<?php
/**
 * tests/lcasp.test.php — LCASP 2027 at /projects/sts/lcasp/ (its index.php).
 *
 *   · the address: the short /lcasp and the old LCASP page forward to /projects/sts/lcasp/, and
 *     the sitemap and the STS programme list point there;
 *   · the page renders every part, in the order a reader needs it;
 *   · the interactive parts have their hooks, and still show everything without JS;
 *   · STS colours in this site's own type (no STS font);
 *   · the budget adds up to ₦20m, and the Lead's personal pay stays off the page.
 */
declare(strict_types=1);

$lc = render_page(AV_ROOT . '/projects/sts/lcasp/index.php');
ck('lcasp: the page renders with its title', str_contains($lc, 'Lagos Community Schools Advancement Project') && str_contains($lc, '<link rel="canonical" href="https://afrovanguard.org.ng/projects/sts/lcasp/"'));

$order = ['id="about"', 'id="journey"', 'id="learn"', 'id="year"', 'id="centres"', 'id="take-part"', 'id="money"', 'id="accountability"'];
$pos = array_map(static fn(string $id): int => (int) strpos($lc, $id), $order);
ck('lcasp: sections run what it is → a child’s year → learning → the plan and centres → take part → money and accountability',
   !in_array(0, $pos, true) && $pos === array_values(array_unique($pos)) && $pos == (function ($p) { sort($p); return $p; })($pos));

ck('lcasp: a child’s year has all five stages, as tabs JS reveals', substr_count($lc, 'data-lc-panel') === 12 && str_contains($lc, 'data-lc-tablist hidden') && str_contains($lc, 'School Storm') && str_contains($lc, 'Celebration of Afrovanguard'));
ck('lcasp: the targets switch between one centre and all 10, both figures shown without JS', str_contains($lc, 'data-lc-switch hidden') && str_contains($lc, 'data-one="300"') && str_contains($lc, 'One centre: 300'));
ck('lcasp: the plan marks today’s stage “Now” and opens it', substr_count($lc, 'class="lc-now"') === 1 && preg_match('~<li class="is-now">\s*<details open~', $lc) === 1);
ck('lcasp: the sponsorship picker lists all seven packages and feeds the email button', substr_count($lc, 'name="lc-pkg"') === 7 && str_contains($lc, 'data-lc-sponsor-link'));
ck('lcasp: risks open one at a time', substr_count($lc, 'data-lc-acc="risk"') === 8);
ck('lcasp: the hero the owner approved (centred, the three-square mark, the two-colour name, Take part and See the year, four numbers)',
   str_contains($lc, '<span class="lc-hero-mark" aria-hidden="true"><i></i><i></i><i></i></span>') && str_contains($lc, '<h1>Lagos Community Schools <span class="lc-blue">Advancement Project</span></h1>')
   && str_contains($lc, '>See the year</a>') && substr_count(substr($lc, strpos($lc, '<dl class="lc-stats">'), 1200), '<dt>') === 4);
ck('lcasp: Afrovanguard’s own structure (pillar cards with a Division line, a dark closing band), not a copy of the STS site',
   substr_count($lc, '<p class="lc-tag-line">Division') === 4 && str_contains($lc, '<section class="lc-close"')
   && !preg_match('~lc-hero-media|lc-glance|lc-navy|It takes a|Every child finds one|Consistent follow-up|bought, bent or broken~', $lc));
ck('lcasp: money and accountability are four tabs (sources, budget, who answers, risks)', substr_count($lc, 'id="lc-mt-') === 4);
ck('lcasp: playful parts: the dot funnel (one dot per 30 children), the gift slider, seven value cards, the countdown',
   str_contains($lc, 'data-lc-dots') && preg_match_all('~data-lit="(\d+)"~', $lc, $lcLit) === 5 && $lcLit[1] === ['100', '50', '10', '10', '10']
   && str_contains($lc, 'data-lc-gift-range') && substr_count($lc, 'data-lc-flip') === 7);
ck('lcasp: the gift slider’s sums come from the budget (₦3m ÷ 3,000, ₦3m ÷ 1,500, ₦2.5m ÷ 300)', str_contains($lc, '{&quot;storm&quot;:1000,&quot;summer&quot;:2000,&quot;camp&quot;:8333}'));
ck('lcasp: each value’s meaning is the ethos’s own', str_contains($lc, e('A consistent commitment to excellence, discipline, and productivity.')));
ck('lcasp: its script is loaded', str_contains($lc, '/projects/sts/lcasp/lcasp.js'));

$css = (string) file_get_contents(AV_ROOT . '/projects/sts/lcasp/lcasp.css');
ck('lcasp: STS colours (blue, navy, red)', str_contains($css, '#1b39e8') && str_contains($css, '#001f5f') && str_contains($css, '#e8123c'));
ck('lcasp: this site’s own type, no STS font', !preg_match('/poppins/i', $css . $lc) && str_contains($css, 'var(--av-serif'));

ck('lcasp: the budget adds up to ₦20m', preg_match('~<tfoot><tr><th scope="row">Total</th><td>₦20m</td>~u', $lc) === 1);
ck('lcasp: the Project Lead’s pay and commission stay off the public page', !preg_match('/\b(?:[Cc]ommission|[Rr]emuneration|MOU)\b|₦150,000|₦950,000/u', $lc));
ck('lcasp: no child data is offered to sponsors', str_contains($lc, 'No sponsor gets marketing access to the children'));

$ht = (string) file_get_contents(AV_ROOT . '/.htaccess');
ck('lcasp: the short /lcasp and the old lcasp.html forward to /projects/sts/lcasp/', str_contains($ht, 'RewriteRule ^lcasp/?$ /projects/sts/lcasp/ [R=301,L]') && str_contains($ht, 'RewriteRule ^projects/sts/lcasp\.html$ /projects/sts/lcasp/ [R=301,L]'));
ck('lcasp: the sitemap lists /projects/sts/lcasp/', str_contains((string) file_get_contents(AV_ROOT . '/lib/Sitemap.php'), "['projects/sts/lcasp/', "));
ck('lcasp: the STS page links LCASP to /projects/sts/lcasp/', str_contains((string) file_get_contents(AV_ROOT . '/lib/projects_content.php'), "Project)', '/projects/sts/lcasp/'"));
ck('lcasp: phones get their own layout (sticky section chips, swipeable rails), not a scaled copy',
   str_contains($lc, 'data-lc-jump') && str_contains($css, '.lc-pillars{display:flex;gap:14px;overflow-x:auto;scroll-snap-type:x mandatory')
   && str_contains($css, '.lc-flips{display:flex;gap:10px;overflow-x:auto;scroll-snap-type:x mandatory'));
ck('lcasp: on phones, long parts fold until asked for (Read more, Show all targets) and still show in full without JS',
   substr_count($lc, 'data-lc-more aria-expanded="false" hidden') === 2 && str_contains($css, '.js .lc-targets.is-folded:not(.is-open) .lc-tiles>div:nth-child(n+5){display:none}'));
ck('lcasp: the short and old addresses forward even where the .htaccess rule is missing (lcasp/ and lcasp.html forward on their own)',
   str_contains((string) file_get_contents(AV_ROOT . '/projects/sts/lcasp.html'), '<meta http-equiv="refresh" content="0; url=/projects/sts/lcasp/">')
   && str_contains((string) file_get_contents(AV_ROOT . '/lcasp/index.php'), "header('Location: /projects/sts/lcasp/', true, 301);"));
ck('lcasp: no hedging on the page (not yet approved, working plan, indicative)', !preg_match('/not yet|working plan|working budget|indicative|final, approved/i', $lc));
