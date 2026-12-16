<?php
/**
 * gallery/index.php — the photo albums (ADR 0042).
 *
 * A shelf of hardcover albums: the gallery's own (staff albums in Studio, seeded from the
 * site's photographs) and one per published project record with photos shown on it. Open an
 * album and it opens full screen like a photo book: a cover (photograph, title, date, place,
 * story), then each photograph whole (never cropped) over a soft blur of itself, with its
 * caption, a counter and a filmstrip; arrows, keys, a swipe or a slideshow the reader starts
 * and stops. Under the shelf, every photograph in one wall; a photograph opens the album at it.
 *
 * Rendered on the server so the albums, covers and every photo read without script; the
 * viewer is the script's addition (assets/site/gallery.js).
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

/* What the viewer needs, and nothing else (no ids, no staff fields). */
$book = array_map(static fn($a) => [
    'key' => $a['key'], 'title' => $a['title'], 'blurb' => $a['blurb'], 'initiative' => $a['initiative']['name'],
    'date' => $when($a['date']), 'place' => $a['place'], 'record' => $a['record'],
    'cover' => $a['cover']['url'], 'project' => $a['kind'] === 'project',
    'photos' => array_map(static fn($p) => ['url' => $p['url'], 'caption' => $p['caption'], 'alt' => $p['alt']], $a['photos']),
], $albums);

$cover = $albums ? $albums[0]['cover']['url'] : '/Images/summer6.jpg';
render_head([
    'title' => 'Gallery · Afrovanguard',
    'desc' => 'Albums of Afrovanguard at work: our initiatives, our volunteers, the communities and schools we work with, and photographs from every published project.',
    'canonical' => $S . '/gallery/', 'css' => ['/assets/site/gallery.css'],
    'image' => (str_starts_with($cover, 'http') ? '' : $S) . $cover, 'image_alt' => 'Afrovanguard at work',
    'jsonld' => [schema_org(), schema_breadcrumb([['name' => 'Home', 'url' => $S . '/'], ['name' => 'Gallery']])],
]);
render_nav('');
?>
<main id="main" tabindex="-1" class="gx" data-gx>
  <header class="gx-hero">
    <div class="gx-hero-in">
      <div class="avh-eyebrow">Gallery</div>
      <h1 class="gx-h1">The album</h1>
      <p class="gx-lede">Afrovanguard at work, as it happened: our initiatives, our volunteers, and the schools and communities we work with. Open an album to see each photograph full size, or browse every photograph below.</p>
      <p class="gx-tally"><b><?= count($albums) ?></b> album<?= count($albums) === 1 ? '' : 's' ?> <span aria-hidden="true">·</span> <b><?= $total ?></b> photograph<?= $total === 1 ? '' : 's' ?></p>
    </div>
<?php $fanPics = array_slice(array_map(static fn($a) => $a['cover'], $albums), 0, 3); if (count($fanPics) === 3): ?>
    <div class="gx-fan" aria-hidden="true">
<?php foreach ($fanPics as $k => $fp): ?>      <img class="gx-fan-<?= $k ?>" src="<?= $e($fp['url']) ?>" alt="" decoding="async" />
<?php endforeach; ?>    </div>
<?php endif; ?>
  </header>

<?php if (!$albums): ?>
  <p class="gx-empty">The albums are being put together. Come back soon.</p>
<?php else: ?>
  <section class="gx-shelf-sec" aria-labelledby="gx-shelf-h">
    <div class="gx-bar">
      <h2 class="gx-h2" id="gx-shelf-h">On the shelf</h2>
<?php if (count($chips) > 1): ?>
      <div class="gx-chips" role="group" aria-label="Show albums from">
        <button type="button" class="gx-chip" aria-pressed="true" data-gx-filter="">All</button>
<?php foreach ($chips as $slug => $name): ?>
        <button type="button" class="gx-chip" aria-pressed="false" data-gx-filter="<?= $e($slug) ?>"><?= $e($name) ?></button>
<?php endforeach; ?>
      </div>
<?php endif; ?>
    </div>
    <ul class="gx-shelf" data-gx-shelf>
<?php foreach ($albums as $i => $a): $y = $year($a['date']); ?>
      <li class="gx-book" data-gx-init="<?= $e($a['initiative']['slug']) ?>" style="--i:<?= $i ?>">
        <a class="gx-cover" href="#<?= $e($a['key']) ?>" data-gx-open="<?= $e($a['key']) ?>" aria-label="Open album: <?= $e($a['title']) ?>, <?= (int) $a['count'] ?> photographs">
          <span class="gx-cover-pic"><img src="<?= $e($a['cover']['url']) ?>" alt="" loading="<?= $i < 4 ? 'eager' : 'lazy' ?>" decoding="async" /></span>
          <span class="gx-cover-plate">
            <span class="gx-cover-kick"><?= $e($a['initiative']['name']) ?><?= $y !== '' ? ' · ' . $e($y) : '' ?></span>
            <span class="gx-cover-title"><?= $e($a['title']) ?></span>
            <span class="gx-cover-n"><?= (int) $a['count'] ?> photograph<?= $a['count'] === 1 ? '' : 's' ?><?= $a['kind'] === 'project' ? ' · Project record' : '' ?></span>
          </span>
        </a>
      </li>
<?php endforeach; ?>
    </ul>
  </section>

  <section class="gx-all-sec" aria-labelledby="gx-all-h">
    <div class="gx-bar"><h2 class="gx-h2" id="gx-all-h">Every photograph</h2></div>
<?php foreach ($albums as $a): ?>
    <section class="gx-set" id="<?= $e($a['key']) ?>" data-gx-init="<?= $e($a['initiative']['slug']) ?>" aria-labelledby="<?= $e($a['key']) ?>-h">
      <div class="gx-set-head">
        <h3 id="<?= $e($a['key']) ?>-h"><?= $e($a['title']) ?></h3>
        <p><?= $e(implode(' · ', array_filter([$a['initiative']['name'], $when($a['date']), $a['place']]))) ?></p>
<?php if ($a['blurb'] !== ''): ?>        <p class="gx-set-blurb"><?= $e($a['blurb']) ?></p>
<?php endif; ?>
        <p class="gx-set-links"><button type="button" class="gx-link" data-gx-open="<?= $e($a['key']) ?>" hidden>Open this album</button><?php if ($a['record'] !== ''): ?> <a class="gx-link" href="<?= $e($a['record']) ?>">Read the project record <span aria-hidden="true">→</span></a><?php endif; ?></p>
      </div>
      <ul class="gx-wall">
<?php foreach ($a['photos'] as $pi => $p): ?>
        <li><figure><img src="<?= $e($p['url']) ?>" alt="<?= $e($p['alt']) ?>" loading="lazy" decoding="async" /><?php if ($p['caption'] !== ''): ?><figcaption><?= $e($p['caption']) ?></figcaption><?php endif; ?></figure><button type="button" class="gx-tile-open" data-gx-open="<?= $e($a['key']) ?>" data-gx-at="<?= (int) $pi ?>" aria-label="View photo <?= (int) $pi + 1 ?> of <?= (int) $a['count'] ?> full size: <?= $e($p['caption'] !== '' ? $p['caption'] : $p['alt']) ?>" hidden></button></li>
<?php endforeach; ?>
      </ul>
    </section>
<?php endforeach; ?>
  </section>

  <dialog class="gx-view" data-gx-dialog aria-labelledby="gx-dlg-h">
    <div class="gx-v-bg" data-gx-bg aria-hidden="true"></div>
    <div class="gx-v-top">
      <div class="gx-v-id">
        <p class="gx-v-kick" data-gx-kick></p>
        <h2 class="gx-v-h" id="gx-dlg-h" data-gx-dlg-title></h2>
      </div>
      <div class="gx-v-tools">
        <span class="gx-v-count" data-gx-count></span>
        <button type="button" class="gx-v-btn gx-v-play" data-gx-play aria-pressed="false" hidden><span class="gx-v-play-ico" aria-hidden="true"></span><span data-gx-play-label>Play slideshow</span></button>
        <button type="button" class="gx-v-btn gx-v-close" data-gx-close aria-label="Close album"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" fill="none"/></svg></button>
      </div>
    </div>
    <div class="gx-v-stage" data-gx-stage>
      <button type="button" class="gx-v-arrow gx-v-prev" data-gx-prev aria-label="Previous photo"><svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M15 5l-7 7 7 7" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" fill="none"/></svg></button>
      <button type="button" class="gx-v-arrow gx-v-next" data-gx-next aria-label="Next photo"><svg viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path d="M9 5l7 7-7 7" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" fill="none"/></svg></button>
    </div>
    <div class="gx-v-foot">
      <div class="gx-v-progress" aria-hidden="true"><span data-gx-progress></span></div>
      <p class="gx-v-cap" data-gx-cap></p>
      <div class="gx-v-strip" data-gx-strip role="group" aria-label="Photos in this album"></div>
    </div>
    <p class="gx-sr" data-gx-live aria-live="polite"></p>
  </dialog>
  <script type="application/json" id="gx-data"><?= json_encode($book, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>
<?php endif; ?>

  <aside class="gx-foot">
    <p>Took photographs at one of our events? Send them to <a href="mailto:info@afrovanguard.org.ng">info@afrovanguard.org.ng</a>. We only put up a photograph of a child with their parent's consent, and we take any photograph down on request.</p>
  </aside>
</main>
<script src="<?= $e(av_asset('/assets/site/gallery.js')) ?>" defer></script>
<?php render_footer(); ?>
