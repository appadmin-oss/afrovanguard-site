<?php
/**
 * projects/partners/index.php — the record for brands, funders and organisations who want to
 * partner (ADR 0042). One printable page: what we run, what the published record adds up to
 * by initiative, who has worked with us, completed projects with their reports, how a record
 * is kept, and whom to write to. Counted from published project records only.
 */
declare(strict_types=1);
require_once dirname(dirname(__DIR__)) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

$S = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$pdo = Database::pdo();
$ledger = PublicProjects::ledger($pdo);
$by = PublicProjects::byInitiative($pdo);
$partners = PublicProjects::partnersAll($pdo);
$done = array_values(array_filter(PublicProjects::cards($pdo, '', 200), static fn($c) => $c['status'] === 'completed' && $c['counts']['reports'] > 0));
$albums = 0;
try { $albums = count(Gallery::albums($pdo, false)); } catch (Throwable $t) {}

render_head([
    'title' => 'For partners: our record · Afrovanguard',
    'desc' => 'What Afrovanguard runs, what our published project record adds up to, who has worked with us and how each record is kept. For brands, funders and organisations who want to partner.',
    'canonical' => $S . '/projects/partners/', 'css' => ['/assets/site/records.css'],
    'jsonld' => [schema_org(), schema_breadcrumb([['name' => 'Home', 'url' => $S . '/'], ['name' => 'Projects', 'url' => $S . '/projects/'], ['name' => 'For partners']])],
]);
render_nav('');
$rows = [
    ['projects', 'projects on the record'], ['completed', 'completed'], ['events', 'events held'],
    ['reached', 'people came to them'], ['reports', 'reports published'], ['partners', 'partners worked with'],
];
?>
<main id="main" tabindex="-1" class="pr">
  <section class="pl pl--ink" aria-labelledby="pd-h">
    <div class="pl-in">
      <div class="pl-head">
        <div><div class="avh-eyebrow">For partners</div>
          <h1 class="pl-h2" id="pd-h">Partner with a record you can check</h1>
          <p class="pl-sub">Afrovanguard is a movement of young Africans building leaders, creatives and technologists, rooted in Alimosho, Lagos since 2017. We run seven initiatives. Every project under them keeps a public record: what happened, who came, who worked with us, what we reported and the photographs to show it.</p>
        </div>
      </div>
<?php if ($ledger['projects'] > 0): ?>
      <dl class="pl-ledger">
<?php foreach ($rows as [$k, $l]): ?>        <div><dt><?= $e($l) ?></dt><dd><?= number_format($ledger[$k]) ?></dd></div>
<?php endforeach; ?>      </dl>
<?php else: ?>
      <p class="pl-sub">The first project records are in review. The totals appear here, counted, as each one is published.</p>
<?php endif; ?>
      <div class="pl-actions">
        <a class="pr-btn" href="mailto:info@afrovanguard.org.ng?subject=<?= rawurlencode('Partnering with Afrovanguard') ?>">Write to us about partnering</a>
        <button type="button" class="pr-btn pr-btn--ghost" data-pr-print>Save this page as PDF</button>
      </div>
    </div>
  </section>

  <section class="pl" aria-labelledby="pd-by">
    <div class="pl-in">
      <div class="pl-head"><div><div class="avh-eyebrow">By initiative</div><h2 class="pl-h2" id="pd-by">Where the work sits</h2></div></div>
      <div class="pd-wrap">
        <table class="pd-table">
          <caption class="av-sr">Published projects by initiative</caption>
          <thead><tr><th scope="col">Initiative</th><th scope="col">What it does</th><th scope="col" class="n">Projects</th><th scope="col" class="n">Events</th><th scope="col" class="n">People reached</th><th scope="col" class="n">Reports</th><th scope="col">Write to</th></tr></thead>
          <tbody>
<?php foreach ($by as $slug => $x): $i = $x['initiative']; $t = $x['totals']; ?>
            <tr><th scope="row"><a class="pr-link" href="<?= $e($i['href']) ?>"<?= $i['ext'] ? ' target="_blank" rel="noopener"' : '' ?>><?= $e($i['name']) ?></a></th><td><?= $e($i['d']) ?></td>
              <td class="n"><?= number_format($t['projects']) ?></td><td class="n"><?= number_format($t['events']) ?></td><td class="n"><?= number_format($t['reached']) ?></td><td class="n"><?= number_format($t['reports']) ?></td>
              <td><?php if ($i['mail'] !== ''): ?><a class="pr-link" href="mailto:<?= $e($i['mail']) ?>"><?= $e($i['mail']) ?></a><?php endif; ?></td></tr>
<?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>

<?php if ($done): ?>
  <section class="pl" data-tone="stone" aria-labelledby="pd-done">
    <div class="pl-in">
      <div class="pl-head"><div><div class="avh-eyebrow">Delivered</div><h2 class="pl-h2" id="pd-done">Completed projects, with their reports</h2></div></div>
      <ul class="pl-cards">
<?php foreach (array_slice($done, 0, 12) as $c): ?>
        <li class="pl-card"><?php if ($c['cover']): ?><img src="<?= $e($c['cover']['url']) ?>" alt="" loading="lazy" decoding="async" /><?php endif; ?><div class="pl-card-in">
          <span class="pl-card-kick"><?= $e($c['initiative']['name']) ?></span>
          <h3><a href="<?= $e($c['url']) ?>"><?= $e($c['title']) ?></a></h3>
          <p><?= $e(implode(' · ', array_filter([$c['counts']['events'] ? $c['counts']['events'] . ' events' : '', $c['counts']['reached'] ? number_format($c['counts']['reached']) . ' reached' : '', $c['counts']['reports'] . ' report' . ($c['counts']['reports'] === 1 ? '' : 's')]))) ?></p>
        </div></li>
<?php endforeach; ?>
      </ul>
    </div>
  </section>
<?php endif; ?>

<?php if ($partners): ?>
  <section class="pl" aria-labelledby="pd-pa">
    <div class="pl-in">
      <div class="pl-head"><div><div class="avh-eyebrow">In good company</div><h2 class="pl-h2" id="pd-pa">Who has worked with us</h2></div></div>
      <ul class="pd-partners">
<?php foreach ($partners as $p): ?>
        <li><b><?php if ($p['url'] !== ''): ?><a class="pr-link" href="<?= $e($p['url']) ?>" target="_blank" rel="noopener nofollow"><?= $e($p['name']) ?></a><?php else: echo $e($p['name']); endif; ?></b>
          <span><?= $e(implode(', ', array_filter([$p['kind'], implode(', ', array_map(static fn($x) => $x['title'], $p['projects']))]))) ?></span></li>
<?php endforeach; ?>
      </ul>
    </div>
  </section>
<?php endif; ?>

  <section class="pl" data-tone="stone" aria-labelledby="pd-how">
    <div class="pl-in">
      <div class="pl-head"><div><div class="avh-eyebrow">How the record is kept</div><h2 class="pl-h2" id="pd-how">Documented as it happens</h2>
        <p class="pl-sub">This is what a partner can expect from every project they support.</p></div></div>
      <ol class="pd-steps">
        <li><b>Opened under an initiative</b>A member opens the project under the initiative it serves, with its dates, place and a plain summary.</li>
        <li><b>Recorded as it runs</b>The team logs each event and how many came, the partners and what each brought, photographs and documents, and written reports.</li>
        <li><b>Reviewed before it is public</b>The project's lead asks to publish. A member of staff who is not on the project checks it and publishes it, or sends it back with a note.</li>
        <li><b>Kept in the open</b>Every change is written to our audit trail and counted on the record. A record that comes down says why to its team.</li>
        <li><b>Consent first</b>People are shown only with their consent, children only with a parent's, and nobody under 18 is named.</li>
      </ol>
      <div class="pl-actions">
        <a class="pr-link" href="/projects/#the-work">See the work under each initiative <span aria-hidden="true">→</span></a>
        <a class="pr-link" href="/gallery/">Browse <?= $albums > 0 ? $albums . ' photo album' . ($albums === 1 ? '' : 's') : 'the photo albums' ?> <span aria-hidden="true">→</span></a>
        <a class="pr-link" href="/reports/">Read our organisational reports <span aria-hidden="true">→</span></a>
        <a class="pr-link" href="/testimonials/">Read what people say <span aria-hidden="true">→</span></a>
      </div>
    </div>
  </section>
</main>
<script>
document.querySelectorAll('[data-pr-print]').forEach(function (b) { b.addEventListener('click', function () { window.print(); }); });
</script>
<?php render_footer(); ?>
