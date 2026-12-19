<?php
/**
 * gallery/index.php — the photo albums (ADR 0042).
 *
 * The album index, under the house hero (assets/site/pagehero.css): every album as a cover,
 * newest first, filterable by initiative. The gallery's own albums (Studio) and one per
 * published project record with photos. Each cover opens the album's own page,
 * /gallery/<key>-<slug>/ (gallery/album.php), where the photographs are (ADR 0045).
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

$S = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
try { $albums = Gallery::albums(Database::pdo()); } catch (Throwable $t) { error_log('gallery: ' . $t->getMessage()); $albums = []; }

/* Filter chips: only initiatives that have an album. */
$chips = [];
foreach ($albums as $a) $chips[$a['initiative']['slug']] = $a['initiative']['name'];
$total = array_sum(array_map(static fn($a) => (int) $a['count'], $albums));
$when = static function (string $d): string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return '';
    $t = strtotime($d);
    return $t ? date('j F Y', $t) : '';
};
$year = static fn(string $d): string => preg_match('/^(\d{4})-/', $d, $m) ? $m[1] : '';

$latest = $albums[0] ?? null;
$strip = array_slice(array_map(static fn($a) => $a['cover'], $albums), 0, 3);
$cover = $albums ? $albums[0]['cover']['url'] : '/Images/summer6.jpg';
render_head([
    'title' => 'Gallery · Afrovanguard',
    'desc' => 'Photo albums of Afrovanguard at work: our expressions, our volunteers, the communities and schools we work with, and every published project.',
    'canonical' => $S . '/gallery/', 'css' => ['/assets/site/pagehero.css', '/assets/site/gallery.css'],
    'image' => (str_starts_with($cover, 'http') ? '' : $S) . $cover, 'image_alt' => 'Afrovanguard at work',
    'jsonld' => [schema_org(), schema_breadcrumb([['name' => 'Home', 'url' => $S . '/'], ['name' => 'Gallery']])],
]);
render_nav('');
?>
<main id="main" tabindex="-1" class="gx" data-gx>
  <header class="ph<?= count($strip) === 3 ? ' ph--imgs' : '' ?>">
    <div class="avh-topo" data-avh-topo="light" data-seed="5" aria-hidden="true"></div>
    <div class="ph-wrap">
      <nav class="ph-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/">Home</a><span aria-hidden="true">›</span></li><li><span aria-current="page">Gallery</span></li></ol></nav>
      <div class="ph-grid">
        <h1>Our work, in pictures</h1>
        <div class="ph-side">
          <p>Albums from our expressions, our volunteers and the schools and communities we work with, kept as they happened. Every project on the public record brings its own.</p>
          <ul class="ph-meta"><li><b><?= count($albums) ?></b>album<?= count($albums) === 1 ? '' : 's' ?></li><li><b><?= $total ?></b>photograph<?= $total === 1 ? '' : 's' ?></li></ul>
<?php if ($latest): ?>
          <div class="ph-btns"><a class="ph-btn" href="#albums">Browse the albums</a><a class="ph-btn ph-btn--line" href="<?= $e($latest['url']) ?>">Open the newest album</a></div>
<?php endif; ?>
        </div>
      </div>
<?php if (count($strip) === 3): ?>
      <div class="ph-imgs" aria-hidden="true">
<?php foreach ($strip as $k => $p): ?>        <img src="<?= $e($p['url']) ?>" alt="" width="<?= (int) $p['w'] ?>" height="<?= (int) $p['h'] ?>"<?= $k === 0 ? ' fetchpriority="high"' : ' loading="lazy"' ?> decoding="async" />
<?php endforeach; ?>      </div>
<?php endif; ?>
    </div>
  </header>

<?php if (!$albums): ?>
  <p class="gx-empty">The albums are being put together. Come back soon.</p>
<?php else: ?>
  <section class="gx-albums" id="albums" aria-labelledby="gx-albums-h">
    <div class="gx-bar">
      <h2 class="gx-h2" id="gx-albums-h">Albums</h2>
<?php if (count($chips) > 1): ?>
      <div class="gx-chips" role="group" aria-label="Show albums from">
        <button type="button" class="gx-chip" aria-pressed="true" data-gx-filter="" hidden>All</button>
<?php foreach ($chips as $slug => $name): ?>
        <button type="button" class="gx-chip" aria-pressed="false" data-gx-filter="<?= $e($slug) ?>" hidden><?= $e($name) ?></button>
<?php endforeach; ?>
      </div>
<?php endif; ?>
    </div>
    <ul class="gx-grid">
<?php foreach ($albums as $i => $a): $y = $year($a['date']); $peek = array_slice($a['photos'], 1, 2); ?>
      <li class="gx-alb" data-gx-init="<?= $e($a['initiative']['slug']) ?>">
        <a class="gx-alb-a" href="<?= $e($a['url']) ?>">
          <span class="gx-alb-pics<?= count($peek) === 2 ? ' gx-alb-pics--3' : '' ?>" aria-hidden="true">
            <img src="<?= $e($a['cover']['url']) ?>" alt="" width="<?= (int) $a['cover']['w'] ?>" height="<?= (int) $a['cover']['h'] ?>" loading="<?= $i < 3 ? 'eager' : 'lazy' ?>" decoding="async" />
<?php if (count($peek) === 2) foreach ($peek as $p): ?>            <img src="<?= $e($p['url']) ?>" alt="" loading="lazy" decoding="async" />
<?php endforeach; ?>
          </span>
          <span class="gx-alb-kick"><?= $e($a['initiative']['name']) ?><?= $y !== '' ? ' · ' . $e($y) : '' ?></span>
          <span class="gx-alb-t"><?= $e($a['title']) ?></span>
          <span class="gx-alb-n"><?= (int) $a['count'] ?> photograph<?= $a['count'] === 1 ? '' : 's' ?><?= $a['place'] !== '' ? ' · ' . $e($a['place']) : '' ?><?= $a['kind'] === 'project' ? ' · Project record' : '' ?></span>
        </a>
      </li>
<?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>

  <aside class="gx-foot">
    <p>Took photographs at one of our events? Send them to <a href="mailto:info@afrovanguard.org.ng">info@afrovanguard.org.ng</a>. We only put up a photograph of a child with their parent's consent, and we take any photograph down on request.</p>
  </aside>
</main>
<script src="<?= $e(av_asset('/assets/site/gallery.js')) ?>" defer></script>
<?php render_footer(); ?>
