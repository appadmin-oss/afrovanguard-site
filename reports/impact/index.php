<?php
/**
 * reports/impact/index.php — Afrovanguard's impact reports, read online.
 *
 *   /reports/impact/        the whole period, 2017 to 2025
 *   /reports/impact/YYYY/   one year's edition (router.php and .htaccess pass ?year=)
 *
 * The data is lib/ImpactReports.php (from lib/PastWork.php and each year's own report); this
 * page only lays it out. Order follows how a funder or a parent reads a report: what the year
 * was about and how many it reached, then the work behind the number, who worked with us, and
 * where the figures come from. Money is left out (ADR 0081).
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

$S    = rtrim(SITE_URL, '/');
$year = isset($_GET['year']) ? (int) $_GET['year'] : null;
if ($year !== null && !ImpactReports::has($year)) {
    http_response_code(404);
    $year = null;
    $missing = true;
}
$pdo = null;
try { $pdo = Database::pdo(); } catch (Throwable $e) { error_log('[impact] db: ' . $e->getMessage()); }
$n   = static fn (int $v): string => number_format($v);
$all = ImpactReports::overview($pdo);
$ed  = $year !== null ? ImpactReports::edition($year, $pdo) : null;

$title = $ed ? "Impact Report {$ed['year']}: {$ed['theme']} — Afrovanguard" : 'Impact Reports 2017–2025 — Afrovanguard';
$desc  = $ed ? mb_substr($ed['story'], 0, 155) : 'Nine years of Afrovanguard’s work in Alimosho, Lagos: who each year reached, the projects behind the numbers and the partners who made them possible.';
render_head([
    'title'     => $title,
    'desc'      => $desc,
    'canonical' => $S . ImpactReports::url($year),
    'robots'    => empty($missing) ? 'index, follow' : 'noindex',
    'css'       => ['/assets/legal.css', '/assets/impact.css'],
]);
render_nav('');
$maxReach = max(array_map(static fn ($y) => (int) ($y['reached'] ?? $y['counted']), $all['years'])) ?: 1;
?>
  <main id="main" tabindex="-1" class="legal-main imp">
    <header class="avh-mhero">
      <div class="avh-topo" data-avh-topo="light" data-seed="<?= $ed ? (int) $ed['year'] % 7 : 5 ?>" aria-hidden="true"></div>
      <div class="avh-mhero-in">
        <nav class="avh-mhero-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/">Home</a><span aria-hidden="true">›</span></li><li><a href="/reports/">Reports</a><span aria-hidden="true">›</span></li><?php if ($ed): ?><li><a href="/reports/impact/">Impact</a><span aria-hidden="true">›</span></li><li><span aria-current="page"><?= (int) $ed['year'] ?></span></li><?php else: ?><li><span aria-current="page">Impact</span></li><?php endif; ?></ol></nav>
        <div class="avh-mhero-grid">
<?php if ($ed): ?>
          <h1><span class="imp-kicker">Impact Report <?= (int) $ed['year'] ?></span><?= e($ed['theme']) ?></h1>
          <div class="avh-mhero-side">
            <p><?= e($ed['story']) ?></p>
            <div class="avh-mhero-btns">
              <a class="avh-mhero-btn" href="#work">See the work</a>
              <button type="button" class="avh-mhero-btn avh-mhero-btn--line imp-print" data-imp-print>Print this report</button>
            </div>
          </div>
<?php else: ?>
          <h1><?= !empty($missing) ? 'We have no report for that year' : 'Nine years of work in Alimosho' ?></h1>
          <div class="avh-mhero-side">
            <p>Every year since 2017: who our work reached, the projects behind the numbers, and the partners who made them possible.</p>
            <div class="avh-mhero-btns">
              <a class="avh-mhero-btn" href="<?= e(ImpactReports::url(ImpactReports::LAST)) ?>">Read the <?= ImpactReports::LAST ?> report</a>
              <a class="avh-mhero-btn avh-mhero-btn--line" href="#years">Choose a year</a>
            </div>
          </div>
<?php endif; ?>
        </div>
      </div>
    </header>

    <nav class="imp-years" aria-label="Impact reports by year">
      <a href="/reports/impact/"<?= $ed ? '' : ' aria-current="page"' ?>>All years</a>
<?php foreach ($all['years'] as $y): ?>      <a href="<?= e(ImpactReports::url($y['year'])) ?>"<?= $ed && $ed['year'] === $y['year'] ? ' aria-current="page"' : '' ?>><?= (int) $y['year'] ?></a>
<?php endforeach; ?>    </nav>

    <div class="imp-body">
<?php if ($ed): ?>
      <section class="imp-stats" aria-label="<?= (int) $ed['year'] ?> at a glance">
        <div class="imp-stat imp-stat--lead">
<?php if ($ed['reached'] !== null): ?>          <b><?= $n($ed['reached']) ?></b><span>people reached</span>
<?php else: ?>          <b><?= $n($ed['counted']) ?></b><span>counted by the year’s projects <small>(no total was recorded for <?= (int) $ed['year'] ?>)</small></span>
<?php endif; ?>        </div>
        <div class="imp-stat"><b><?= count($ed['projects']) ?></b><span>projects</span></div>
<?php if ($ed['partners']): ?>        <div class="imp-stat"><b><?= count($ed['partners']) ?></b><span>partners</span></div>
<?php endif; ?>
        <div class="imp-stat"><b><?= count($ed['expressions']) ?></b><span>expressions</span></div>
      </section>

<?php if ($ed['chapters']): ?>
      <section class="imp-sec" aria-labelledby="ch-h">
        <h2 id="ch-h">The year, chapter by chapter</h2>
        <div class="imp-chapters">
<?php foreach ($ed['chapters'] as $i => $c): ?>
          <article class="imp-ch">
            <div class="imp-ch-head">
<?php if ($c['art']): ?>              <img src="<?= e($c['art']) ?>" alt="" width="64" height="64" loading="lazy" decoding="async">
<?php endif; ?>              <div><span class="imp-tag"><?= e($c['initiative_name']) ?></span><h3><?= e($c['heading']) ?></h3></div>
            </div>
            <p><?= e($c['text']) ?></p>
<?php if ($c['figures']): ?>            <dl class="imp-figs">
<?php foreach ($c['figures'] as [$v, $l]): ?>              <div><dt><?= e($l) ?></dt><dd><?= e($v) ?></dd></div>
<?php endforeach; ?>            </dl>
<?php endif; ?>          </article>
<?php endforeach; ?>
        </div>
      </section>
<?php endif; ?>

      <section class="imp-sec" id="work" aria-labelledby="work-h">
        <h2 id="work-h">The projects</h2>
        <p class="imp-lede">Largest first, by the people each one counted.<?php if (array_filter(array_column($ed['projects'], 'url'))): ?> A project with a public record links to its evidence.<?php endif; ?></p>
        <ol class="imp-projects">
<?php foreach ($ed['projects'] as $p): ?>
          <li class="imp-pj">
<?php if ($p['art']): ?>            <img src="<?= e($p['art']) ?>" alt="" width="320" height="180" loading="lazy" decoding="async">
<?php endif; ?>            <div class="imp-pj-in">
              <span class="imp-tag"><?= e($p['initiative_name']) ?></span>
              <h3><?php if ($p['url']): ?><a href="<?= e($p['url']) ?>"><?= e($p['name']) ?></a><?php else: ?><?= e($p['name']) ?><?php endif; ?></h3>
              <p><?= e($p['summary']) ?></p>
              <p class="imp-pj-meta"><?php if ($p['n'] > 0): ?><b><?= $n($p['n']) ?></b> reached<?php endif; ?><?php if ($p['on']): ?> · <?= e(date('j F Y', strtotime($p['on']))) ?><?php endif; ?><?php if ($p['place']): ?> · <?= e($p['place']) ?><?php endif; ?></p>
            </div>
          </li>
<?php endforeach; ?>
        </ol>
      </section>

<?php if ($ed['partners']): ?>
      <section class="imp-sec" aria-labelledby="pt-h">
        <h2 id="pt-h">Who worked with us</h2>
        <ul class="imp-partners">
<?php foreach ($ed['partners'] as $p): ?>          <li><?= e($p) ?></li>
<?php endforeach; ?>        </ul>
      </section>
<?php endif; ?>

      <section class="imp-sec imp-method" aria-labelledby="m-h">
        <h2 id="m-h">Where these figures come from</h2>
        <p>From <?= e(implode(', ', array_slice($ed['sources'], 0, -1)) . (count($ed['sources']) > 1 ? ' and ' : '') . end($ed['sources'])) ?>. “Reached” counts the people each project recorded at its events and through its outreach; one person can be counted by more than one project. Income and spending, personal details and the names of children are left out. The full figures are available to partners and funders on request.</p>
        <p><a class="imp-link" href="/contact/?purpose=general&amp;subject=<?= rawurlencode('Impact Report ' . $ed['year']) ?>#contact-form">Ask about the <?= (int) $ed['year'] ?> figures</a></p>
      </section>

      <nav class="imp-pn" aria-label="Other years">
<?php if ($ed['prev']): ?>        <a class="imp-pn-prev" href="<?= e(ImpactReports::url($ed['prev'])) ?>"><span>Previous year</span><?= (int) $ed['prev'] ?></a>
<?php endif; if ($ed['next']): ?>        <a class="imp-pn-next" href="<?= e(ImpactReports::url($ed['next'])) ?>"><span>Next year</span><?= (int) $ed['next'] ?></a>
<?php endif; ?>      </nav>
<?php else: ?>
      <section class="imp-stats" aria-label="2017 to 2025 at a glance">
        <div class="imp-stat imp-stat--lead"><b><?= $n($all['reached']) ?>+</b><span>people reached <small>(the <?= (int) $all['reached_years'] ?> years with a recorded total)</small></span></div>
        <div class="imp-stat"><b><?= (int) $all['projects'] ?></b><span>projects</span></div>
        <div class="imp-stat"><b><?= (int) $all['partners'] ?></b><span>partners</span></div>
        <div class="imp-stat"><b><?= count($all['years']) ?></b><span>years</span></div>
      </section>

      <section class="imp-sec" aria-labelledby="g-h">
        <h2 id="g-h">Reach, year by year</h2>
        <ol class="imp-bars">
<?php foreach ($all['years'] as $y): $v = $y['reached'] ?? $y['counted']; ?>
          <li><a href="<?= e(ImpactReports::url($y['year'])) ?>"><span class="imp-bar-y"><?= (int) $y['year'] ?></span><span class="imp-bar"><i class="<?= $y['reached'] === null ? 'is-counted' : '' ?>" style="width:<?= max(2, (int) round($v / $maxReach * 100)) ?>%"></i></span><span class="imp-bar-v"><?= $n($v) ?><?= $y['reached'] === null ? '*' : '' ?></span></a></li>
<?php endforeach; ?>
        </ol>
        <p class="imp-note">* No total was recorded for that year; the bar adds up what its projects counted.</p>
      </section>

      <section class="imp-sec" id="years" aria-labelledby="y-h">
        <h2 id="y-h">Each year’s report</h2>
        <div class="imp-cards">
<?php foreach (array_reverse($all['years']) as $y): $art = (string) (array_values(array_filter(array_column($y['projects'], 'art')))[0] ?? ''); ?>
          <a class="imp-card" href="<?= e(ImpactReports::url($y['year'])) ?>">
<?php if ($art): ?>            <img src="<?= e($art) ?>" alt="" width="320" height="180" loading="lazy" decoding="async">
<?php else: ?>            <span class="imp-card-art" aria-hidden="true"><?= (int) $y['year'] ?></span>
<?php endif; ?>            <span class="imp-card-in">
              <span class="imp-card-y"><?= (int) $y['year'] ?></span>
              <b><?= e($y['theme']) ?></b>
              <span class="imp-card-m"><?= count($y['projects']) ?> projects · <?= $y['reached'] !== null ? $n($y['reached']) . ' reached' : $n($y['counted']) . ' counted' ?></span>
            </span>
          </a>
<?php endforeach; ?>
        </div>
      </section>

      <section class="imp-sec" aria-labelledby="t-h">
        <h2 id="t-h">The projects that reached the most people</h2>
        <ol class="imp-top">
<?php foreach ($all['top'] as $p): ?>          <li><b><?= $n($p['n']) ?></b><span><?php if ($p['url']): ?><a href="<?= e($p['url']) ?>"><?= e($p['name']) ?></a><?php else: ?><?= e($p['name']) ?><?php endif; ?> <small><?= (int) $p['year'] ?> · <?= e($p['initiative_name']) ?></small></span></li>
<?php endforeach; ?>        </ol>
      </section>

      <section class="imp-sec imp-method" aria-labelledby="m-h">
        <h2 id="m-h">Where these figures come from</h2>
        <p>From the <?= e(ImpactReports::SOURCE) ?> and each year’s own reports. Totals are the figures those reports give; years without one are not added in. Income and spending, personal details and the names of children are left out. The full reports are available to partners and funders on request.</p>
        <p><a class="imp-link" href="/reports/">All reports and documents</a></p>
      </section>
<?php endif; ?>
    </div>
  </main>
  <script src="<?= e(av_asset('/assets/site/impact.js')) ?>" defer></script>
<?php render_footer(); ?>
