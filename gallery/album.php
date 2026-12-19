<?php
/**
 * gallery/album.php — one album's own page: /gallery/<key>-<slug>/ (ADR 0045).
 *
 * A real album, as photo services and printed photo books lay one out:
 *  • a cover: the house hero (assets/site/pagehero.css) with the album's title, its date,
 *    place and initiative, its story, and the cover photograph across the bottom;
 *  • the photographs, every one whole at its own shape (never cropped), in justified rows
 *    that fill the width (each row's photos share one height), with their captions;
 *  • any photograph opens the full-screen viewer at it (assets/site/gallery.js), with
 *    arrows, keys, swipe and a slideshow the reader starts and stops;
 *  • the albums before and after it, and the way back to the gallery.
 * Rendered on the server: without script the photographs, captions and links all work.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

$S = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$key = (string) ($_GET['k'] ?? '');
try { $all = Gallery::albums(Database::pdo()); } catch (Throwable $t) { error_log('gallery album: ' . $t->getMessage()); $all = []; }
$at = null;
foreach ($all as $i => $x) if ($x['key'] === $key) { $at = $i; break; }

if ($at === null) {
    if (!headers_sent()) http_response_code(404);
    render_head(['title' => 'Album not found · Afrovanguard', 'desc' => 'This album is not public.', 'robots' => 'noindex', 'css' => ['/assets/site/pagehero.css', '/assets/site/gallery.css']]);
    render_nav('');
    echo '<main id="main" tabindex="-1" class="gx"><header class="ph"><div class="ph-wrap"><h1>Album not found</h1><div class="ph-side"><p>It may have been taken down. Every public album is in the gallery.</p><div class="ph-btns"><a class="ph-btn" href="/gallery/">Go to the gallery</a></div></div></div></header></main>';
    render_footer();
    return;
}
$a = $all[$at];
/* One address per album: anything else (an old or shortened slug) moves to it. */
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
if ($path !== '' && $path !== $a['url'] && !headers_sent()) { header('Location: ' . $a['url'], true, 301); return; }

$when = static function (string $d): string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return '';
    $t = strtotime($d);
    return $t ? date('j F Y', $t) : '';
};
$prev = $all[$at - 1] ?? null;   // newer
$next = $all[$at + 1] ?? null;   // older
$c = $a['cover'];

/* What the viewer needs, and nothing else (no ids, no staff fields). */
$book = [[
    'key' => $a['key'], 'title' => $a['title'], 'blurb' => $a['blurb'], 'initiative' => $a['initiative']['name'],
    'date' => $when($a['date']), 'place' => $a['place'], 'record' => $a['record'],
    'cover' => $c['url'], 'project' => $a['kind'] === 'project',
    'photos' => array_map(static fn($p) => ['url' => $p['url'], 'caption' => $p['caption'], 'alt' => $p['alt']], $a['photos']),
]];
$abs = static fn(string $u): string => str_starts_with($u, 'http') ? $u : $S . $u;

render_head([
    'title' => $a['title'] . ' · Gallery · Afrovanguard',
    'desc' => $a['blurb'] !== '' ? $a['blurb'] : $a['count'] . ' photographs from ' . $a['title'] . ', ' . $a['initiative']['name'] . '.',
    'canonical' => $S . $a['url'], 'css' => ['/assets/site/pagehero.css', '/assets/site/gallery.css'],
    'image' => $abs($c['url']), 'image_alt' => $c['alt'],
    'jsonld' => [schema_org(), schema_breadcrumb([['name' => 'Home', 'url' => $S . '/'], ['name' => 'Gallery', 'url' => $S . '/gallery/'], ['name' => $a['title']]]),
        ['@context' => 'https://schema.org', '@type' => 'ImageGallery', 'name' => $a['title'], 'url' => $S . $a['url'],
         'about' => $a['initiative']['name'], 'image' => array_map(static fn($p) => ['@type' => 'ImageObject', 'contentUrl' => $abs($p['url']), 'caption' => $p['caption'] !== '' ? $p['caption'] : $p['alt']], $a['photos'])]],
]);
render_nav('');
?>
<main id="main" tabindex="-1" class="gx gx-album" data-gx>
  <header class="ph ph--imgs">
    <div class="avh-topo" data-avh-topo="light" data-seed="5" aria-hidden="true"></div>
    <div class="ph-wrap">
      <nav class="ph-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/">Home</a><span aria-hidden="true">›</span></li><li><a href="/gallery/">Gallery</a><span aria-hidden="true">›</span></li><li><span aria-current="page"><?= $e($a['title']) ?></span></li></ol></nav>
      <div class="ph-grid">
        <div>
          <p class="ph-kick"><?= $e($a['initiative']['name']) ?><?= $a['kind'] === 'project' ? ' · Project record' : '' ?></p>
          <h1<?= mb_strlen($a['title']) > 28 ? ' class="ph-h1--long"' : '' ?>><?= $e($a['title']) ?></h1>
        </div>
        <div class="ph-side">
<?php if ($a['blurb'] !== ''): ?>          <p><?= $e($a['blurb']) ?></p>
<?php endif; ?>
          <ul class="ph-meta">
            <li><b><?= (int) $a['count'] ?></b>photograph<?= $a['count'] === 1 ? '' : 's' ?></li>
<?php if ($when($a['date']) !== ''): ?>            <li><?= $e($when($a['date'])) ?></li>
<?php endif; ?>
<?php if ($a['place'] !== ''): ?>            <li><?= $e($a['place']) ?></li>
<?php endif; ?>
          </ul>
          <div class="ph-btns">
            <a class="ph-btn" href="#photos">See the photographs</a>
<?php if ($a['record'] !== ''): ?>            <a class="ph-btn ph-btn--line" href="<?= $e($a['record']) ?>">Read the project record</a>
<?php else: ?>            <a class="ph-btn ph-btn--line" href="/gallery/">All albums</a>
<?php endif; ?>
          </div>
        </div>
      </div>
      <div class="ph-imgs ph-imgs--one">
        <img src="<?= $e($c['url']) ?>" alt="<?= $e($c['alt']) ?>" width="<?= (int) $c['w'] ?>" height="<?= (int) $c['h'] ?>" fetchpriority="high" decoding="async" />
      </div>
    </div>
  </header>

  <section class="gx-photos" id="photos" aria-labelledby="gx-photos-h">
    <div class="gx-bar">
      <h2 class="gx-h2" id="gx-photos-h">The photographs</h2>
      <button type="button" class="ph-btn ph-btn--line gx-play-all" data-gx-autoplay data-gx-open="<?= $e($a['key']) ?>" data-gx-at="0" hidden>Play as a slideshow</button>
    </div>
    <ul class="gx-rows">
<?php foreach ($a['photos'] as $pi => $p): $r = $p['h'] > 0 ? round($p['w'] / $p['h'], 4) : 1.5; ?>
      <li class="gx-ph" style="--r:<?= $r ?>">
        <figure>
          <img src="<?= $e($p['url']) ?>" alt="<?= $e($p['alt']) ?>" width="<?= (int) $p['w'] ?>" height="<?= (int) $p['h'] ?>" loading="<?= $pi < 6 ? 'eager' : 'lazy' ?>" decoding="async" />
<?php if ($p['caption'] !== ''): ?>          <figcaption><?= $e($p['caption']) ?></figcaption>
<?php endif; ?>
        </figure>
        <button type="button" class="gx-tile-open" data-gx-open="<?= $e($a['key']) ?>" data-gx-at="<?= (int) $pi ?>" aria-label="View photograph <?= (int) $pi + 1 ?> of <?= (int) $a['count'] ?> full screen: <?= $e($p['caption'] !== '' ? $p['caption'] : $p['alt']) ?>" hidden></button>
      </li>
<?php endforeach; ?>
      <li class="gx-ph-fill" aria-hidden="true"></li>
    </ul>
  </section>

  <nav class="gx-pager" aria-label="More albums">
<?php if ($prev): ?>    <a class="gx-pg gx-pg--prev" href="<?= $e($prev['url']) ?>"><img src="<?= $e($prev['cover']['url']) ?>" alt="" loading="lazy" decoding="async" /><span><span class="gx-pg-k">Newer album</span> <span class="gx-pg-t"><?= $e($prev['title']) ?></span></span></a>
<?php endif; ?>
    <a class="gx-pg gx-pg--all" href="/gallery/"><span><span class="gx-pg-k">The gallery</span> <span class="gx-pg-t">Every album</span></span></a>
<?php if ($next): ?>    <a class="gx-pg gx-pg--next" href="<?= $e($next['url']) ?>"><span><span class="gx-pg-k">Older album</span> <span class="gx-pg-t"><?= $e($next['title']) ?></span></span><img src="<?= $e($next['cover']['url']) ?>" alt="" loading="lazy" decoding="async" /></a>
<?php endif; ?>
  </nav>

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
        <button type="button" class="gx-v-btn gx-v-close" data-gx-close aria-label="Close the viewer"><svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" fill="none"/></svg></button>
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
</main>
<script src="<?= $e(av_asset('/assets/site/gallery.js')) ?>" defer></script>
<?php render_footer(); ?>
