<?php
/**
 * anthem/index.php — /anthem/: the Afrovanguard Anthem ("Africa Arise") and the
 * Afrovanguard Creed.
 *
 * The words come from lib/anthem_content.php (shared with /ethos/'s creed).
 * When a recording is in assets/audio/ the page grows a player, and when its
 * line timings are there too (assets/audio/afrovanguard-anthem.lrc) the words
 * follow the music: the line being sung is lit, and any line can be pressed to
 * jump to it. See lib/Anthem.php.
 *
 *   ?format=txt  the anthem and creed as plain text
 *   ?timing=1    a tool that writes the timing file while you listen
 *
 * Styles: assets/site/avan.css (prefix avan-). Behaviour: assets/site/avan.js.
 * Without JavaScript the page is the words, with the browser's own player.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once AV_ROOT . '/partials/avh-chrome.php';
require_once AV_ROOT . '/lib/Anthem.php';

$S = rtrim(SITE_URL, '/');
$canonical = "$S/anthem/";
$c = Anthem::content();

$fmt = strtolower((string) ($_GET['format'] ?? ''));
if (in_array($fmt, ['txt', 'text', 'plain'], true)) {
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Link: <' . $canonical . '>; rel="canonical"');
    }
    echo Anthem::text($c);
    return;
}

$audio   = Anthem::audio();
$songs   = Anthem::songs();
$times   = $audio ? Anthem::timings() : null;
$timing  = ($_GET['timing'] ?? '') === '1';
$synced  = $times !== null;
/* The recording opens with music before anyone sings: say when the singing starts. */
$startsAt = ($synced && $times[0] >= 3) ? sprintf('%d:%02d', intdiv((int) $times[0], 60), ((int) $times[0]) % 60) : '';

$title = 'The Afrovanguard Anthem and Creed — Africa Arise';
$desc  = 'The words of the Afrovanguard Anthem, “Africa Arise”, and the Afrovanguard Creed: sing along, and affirm who we choose to be.';
$ogcard = "$S/assets/img/ethos-og.webp";
$jsonld = [
  schema_org(),
  ['@type' => 'CreativeWork', '@id' => $canonical . '#anthem', 'name' => $c['title'] . ': ' . $c['subtitle'],
   'genre' => 'Anthem', 'inLanguage' => 'en', 'text' => Anthem::text($c),
   'author' => ['@id' => $S . '/#organization'], 'publisher' => ['@id' => $S . '/#organization'],
   'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $canonical]]
   + ($audio ? ['audio' => ['@type' => 'AudioObject', 'contentUrl' => $S . $audio[0][0], 'encodingFormat' => $audio[0][1]]] : []),
  schema_breadcrumb([['name' => 'Home', 'url' => "$S/"], ['name' => 'About', 'url' => "$S/about.html"],
                     ['name' => 'Ethos', 'url' => "$S/ethos/"], ['name' => 'Anthem and Creed', 'url' => $canonical]]),
];

if (function_exists('send_security_headers')) send_security_headers('public');
$n = 0;
?>
<!DOCTYPE html>
<html lang="en-NG" prefix="og: https://ogp.me/ns#" class="no-js">
<head>
  <script>document.documentElement.classList.replace('no-js','js');if(/(^|; )av_si=1/.test(document.cookie))document.documentElement.classList.add('av-si');(function(n){try{var c=n.connection||{};if(c.saveData||(n.deviceMemory&&n.deviceMemory<=2)||/(^|-)2g$/.test(c.effectiveType||''))document.documentElement.classList.add('av-lite')}catch(e){}})(navigator)</script>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title><?= e($title) ?></title>
  <meta name="description" content="<?= e($desc) ?>" />
  <meta name="robots" content="<?= $timing ? 'noindex, nofollow' : 'index, follow, max-snippet:-1, max-image-preview:large' ?>" />
  <link rel="canonical" href="<?= e($canonical) ?>" />
  <link rel="alternate" type="text/plain" href="<?= e($canonical) ?>?format=txt" title="The anthem and creed as plain text" />
  <meta name="theme-color" content="rgb(17 24 39)" />
  <meta property="og:type" content="article" />
  <meta property="og:site_name" content="Afrovanguard" />
  <meta property="og:locale" content="en_NG" />
  <meta property="og:title" content="<?= e($title) ?>" />
  <meta property="og:description" content="<?= e($desc) ?>" />
  <meta property="og:url" content="<?= e($canonical) ?>" />
  <meta property="og:image" content="<?= e($ogcard) ?>" />
  <meta name="twitter:card" content="summary_large_image" />
  <meta name="twitter:site" content="@afrovanguard" />
  <script type="application/ld+json"><?= json_encode(['@context' => 'https://schema.org', '@graph' => $jsonld], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
  <link rel="icon" href="/favicon.ico" sizes="any" />
  <link rel="apple-touch-icon" href="/assets/site/icon-192.png" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/fonts.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/av-tokens.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/avh.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/avan.css')) ?>" />
  <script src="<?= e(av_asset('/assets/site/avh.js')) ?>" defer></script>
  <script src="<?= e(av_asset('/assets/site/avan.js')) ?>" defer></script>
  <script src="<?= e(av_asset('/assets/site/avplayer.js')) ?>" defer></script>
  <?= class_exists('A11y') ? A11y::head() : '' ?>
  <?php if (class_exists('UploadLimit')): ?><meta name="av-upload-max" content="<?= (int) UploadLimit::maxBytes() ?>"><?php endif; ?>
  <script src="/assets/site/busy.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/site/busy.js') ?>" defer></script>
</head>
<body class="avh" id="top">
<a class="avh-skip" href="#main">Skip to main content</a>
<div class="avh-page">
<?php avh_nav(avh_here()); ?>

<main id="main" tabindex="-1" class="avan">

<header class="avan-hero">
  <div class="avh-topo" data-avh-topo="dark" data-seed="9" aria-hidden="true"></div>
  <div class="avan-wrap">
    <nav class="avan-crumbs" aria-label="Breadcrumb"><ol><li><a href="/">Home</a><span aria-hidden="true">/</span></li><li><a href="/about.html">About</a><span aria-hidden="true">/</span></li><li><a href="/ethos/">Ethos</a><span aria-hidden="true">/</span></li><li><span aria-current="page">Anthem and Creed</span></li></ol></nav>
    <p class="avan-pill"><?= e($c['subtitle']) ?></p>
    <h1>The Afrovanguard Anthem <span>and Creed</span></h1>
    <p class="avan-lede">We sing the anthem together and affirm the creed at every gathering: the song of the land we come from, and the promise of who we choose to be.</p>
    <div class="avan-btns">
      <a class="avan-btn avan-btn--gold" href="#anthem"><?php if ($audio): ?><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M4 2.5v11l9-5.5z" fill="currentColor"/></svg>Listen and sing along<?php else: ?>Read the anthem<?php endif; ?></a>
      <a class="avan-btn avan-btn--ghost" href="#creed">Read the creed</a>
      <button type="button" class="avan-btn avan-btn--ghost" data-avan-open hidden><svg width="15" height="15" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true" focusable="false"><path d="M2 6V2h4M10 2h4v4M14 10v4h-4M6 14H2v-4"/></svg>Open full-screen view</button>
    </div>
    <p class="avan-stage-note" data-avan-open-note hidden>Full-screen view shows the words large, one line at a time, for a projector or a shared screen. The song can be on or off.</p>
  </div>
</header>

<section id="anthem" class="avan-player" aria-labelledby="avan-anthem-h"
         data-avan<?= $synced ? ' data-avan-times="' . e(json_encode($times)) . '"' : '' ?><?= $timing ? ' data-avan-timing' : '' ?>>
  <div class="avan-wrap avan-player-in">
    <div class="avan-player-head">
      <p class="avan-eyebrow avan-eyebrow--muted">The anthem</p>
      <h2 id="avan-anthem-h"><span class="avan-sr"><?= e($c['title']) ?>: </span><?= e($c['subtitle']) ?></h2>
<?php if ($audio): ?>
      <audio class="avan-audio" controls preload="metadata" data-avan-audio data-avp data-avp-title="<?= e($c['subtitle']) ?>" data-avp-length="<?= e(Anthem::length(__DIR__ . '/..' . strtok($audio[0][0], '?'))) ?>" data-avp-art="/assets/site/av-seal-256.png">
<?php foreach ($audio as [$src, $mime]): ?>
        <source src="<?= e($src) ?>" type="<?= e($mime) ?>">
<?php endforeach; ?>
        <a href="<?= e($audio[0][0]) ?>">Download the anthem recording</a>
      </audio>
<?php [$avVid, $avVsize] = Anthem::video(); if ($avVid !== ''): ?>
      <p class="avan-song-video avan-anthem-video">
        <a class="avan-song-watch" href="<?= e($avVid) ?>" target="_blank" rel="noopener">Watch the anthem video</a>
        <a class="avan-song-dl" href="<?= e($avVid) ?>" download="Africa Arise (Afrovanguard).mp4">Download for a meeting <span>(MP4, <?= e($avVsize) ?>, the sung part only)</span></a>
      </p>
<?php endif; ?>
<?php if ($startsAt !== ''): ?>
      <p class="avan-starts">The singing starts at <?= e($startsAt) ?>, after the instrumental opening.</p>
<?php endif; ?>
      <nav class="avan-parts" aria-label="Parts of the anthem">
<?php foreach ($c['anthem'] as $si => [$kind, $label]): ?>
        <a href="#avan-part-<?= $si ?>"><?= e($label) ?></a>
<?php endforeach; ?>
      </nav>
<?php if ($synced): ?>
      <p class="avan-hint" id="avan-hint">The words light up as they are sung. Press any line to jump to it. For a gathering, open the full-screen view: it shows one line at a time, large enough for a projector.</p>
<?php endif; ?>
<?php else: ?>
      <p class="avan-soon" role="note"><b>The recording is coming soon.</b> Until then, here are the words. When it arrives, they will light up line by line as the anthem plays.</p>
<?php endif; ?>
    </div>

    <div class="avan-lyrics-wrap">
      <ol class="avan-lyrics" data-avan-lines aria-label="Words of the anthem"<?= $synced ? ' aria-describedby="avan-hint"' : '' ?>>
<?php foreach ($c['anthem'] as $si => [$kind, $label, $lines]): ?>
        <li class="avan-sec avan-sec--<?= e($kind) ?>" id="avan-part-<?= $si ?>">
          <h3 class="avan-sec-label"><?= e($label) ?></h3>
          <ol>
<?php foreach ($lines as $l): ?>
            <li class="avan-line" data-avan-line="<?= $n ?>"<?= $synced ? ' data-t="' . e((string) $times[$n]) . '"' : '' ?>><span><?= e($l) ?></span></li>
<?php $n++; endforeach; ?>
          </ol>
        </li>
<?php endforeach; ?>
      </ol>
      <button type="button" class="avan-resume" data-avan-resume hidden>Back to the current line <span aria-hidden="true">↓</span></button>
    </div>

<?php if ($timing): ?>
    <div class="avan-timer" data-avan-timer>
      <h3>Time the words to the recording</h3>
      <p>This writes the timing file that makes the words light up. Nothing is saved on the website: copy the result and send it to the web team (it goes in <code><?= e(Anthem::LRC) ?></code>).</p>
      <ol>
        <li><?php if ($audio): ?>The recording above is loaded.<?php else: ?><label for="avan-file">Choose the recording on your device:</label> <input id="avan-file" type="file" accept="audio/*" data-avan-file><?php endif; ?></li>
        <li>Press <b>Start</b>, then press <b>Mark line</b> (or the <kbd>M</kbd> key) the moment each line begins to be sung.</li>
        <li>Made a mistake? <b>Undo</b> takes back the last mark; it rewinds a few seconds so you can mark it again.</li>
      </ol>
      <p class="avan-timer-next" aria-live="polite" data-avan-next></p>
      <div class="avan-btns">
        <button type="button" class="avan-btn avan-btn--gold" data-avan-start>Start</button>
        <button type="button" class="avan-btn avan-btn--gold" data-avan-mark disabled>Mark line</button>
        <button type="button" class="avan-btn avan-btn--ghost" data-avan-undo disabled>Undo</button>
      </div>
      <label for="avan-lrc" class="avan-timer-label">Timing file</label>
      <textarea id="avan-lrc" rows="8" readonly data-avan-lrc></textarea>
      <button type="button" class="avan-btn avan-btn--ghost" data-avan-copy>Copy</button>
      <span class="avan-timer-status" role="status" data-avan-copied></span>
    </div>
<?php endif; ?>
  </div>
</section>

<section id="creed" class="avan-creed" aria-labelledby="avan-creed-h">
  <div class="avan-wrap avan-creed-in">
    <p class="avan-eyebrow"><?= e($c['creed_title']) ?></p>
    <h2 id="avan-creed-h">A daily affirmation of who we choose to be</h2>
    <ol class="avan-creed-list">
<?php foreach ($c['creed'] as $ci => $l): ?>
      <li><span class="avan-creed-n" aria-hidden="true"><?= sprintf('%02d', $ci + 1) ?></span><span class="avan-creed-t"><?= e($l) ?></span></li>
<?php endforeach; ?>
    </ol>
  </div>
</section>

<?php if ($songs): ?>
<section id="songs" class="avan-songs" aria-labelledby="avan-songs-h">
  <div class="avan-wrap">
    <h2 id="avan-songs-h">More of our songs</h2>
    <ul class="avan-song-list">
<?php foreach ($songs as $si => [$src, $title, $len, $vid, $vsize]): ?>
      <li class="avan-song" data-avp-card>
        <span class="avan-song-art" aria-hidden="true"><img src="/assets/site/av-seal-96.png" alt="" width="44" height="44" loading="lazy" decoding="async"></span>
        <div class="avan-song-meta">
          <h3 class="avan-song-t" id="avan-song-<?= $si ?>"><?= e($title) ?></h3>
          <p class="avan-song-by">Afrovanguard<?php if ($len !== ''): ?> · <span class="avan-song-len"><?= e($len) ?></span><?php endif; ?></p>
        </div>
        <audio class="avan-song-audio" controls preload="none" aria-labelledby="avan-song-<?= $si ?>" data-avp data-avp-title="<?= e($title) ?>" data-avp-length="<?= e($len) ?>" data-avp-art="/assets/site/av-seal-256.png">
          <source src="<?= e($src) ?>" type="audio/mpeg">
          <a href="<?= e($src) ?>">Download <?= e($title) ?></a>
        </audio>
<?php if ($vid !== ''): ?>
        <p class="avan-song-video">
          <a class="avan-song-watch" href="<?= e($vid) ?>" target="_blank" rel="noopener">Watch the video</a>
          <a class="avan-song-dl" href="<?= e($vid) ?>" download="<?= e($title) ?> (Afrovanguard).mp4">Download for a meeting <span>(MP4, <?= e($vsize) ?>)</span></a>
        </p>
<?php endif; ?>
      </li>
<?php endforeach; ?>
    </ul>
  </div>
</section>
<?php endif; ?>

<section class="avan-more" aria-label="More">
  <div class="avan-wrap avan-more-in">
    <p>The anthem and creed belong with <a href="/ethos/">the Ethos of Afrovanguardism</a>: the nine commitments and seven values they put into words.</p>
    <p><a href="?format=txt">The anthem and creed as plain text</a>, for printing or for a screen reader.</p>
  </div>
</section>

</main>

<dialog class="avan-stage" data-avan-stage aria-labelledby="avan-stage-h">
  <h2 class="avan-sr" id="avan-stage-h">Anthem and creed, full-screen view</h2>
  <div class="avan-stage-top">
    <p class="avan-stage-label" data-stage-label></p>
    <button type="button" class="avan-stage-x" data-stage-close>Close full-screen view</button>
  </div>
  <div class="avan-stage-lines">
    <p class="avan-stage-count" data-stage-count hidden></p>
    <div class="avan-stage-dots" data-stage-dots aria-hidden="true" hidden><span></span><span></span><span></span><span></span></div>
    <p class="avan-stage-cur" data-stage-cur aria-live="polite"></p>
    <p class="avan-stage-next" data-stage-next aria-hidden="true"></p>
  </div>
  <div class="avan-stage-foot">
    <div class="avan-stage-bar" aria-hidden="true"><span data-stage-progress></span></div>
    <div class="avan-stage-controls" role="toolbar" aria-label="Full-screen controls">
      <div class="avan-stage-seg" role="group" aria-label="Show">
        <button type="button" data-stage-show="anthem" aria-pressed="true">Anthem</button>
        <button type="button" data-stage-show="creed" aria-pressed="false">Creed</button>
      </div>
      <button type="button" class="avan-stage-round" data-stage-back aria-label="Previous line"><span aria-hidden="true">‹</span></button>
      <button type="button" class="avan-stage-play" data-stage-play></button>
      <button type="button" class="avan-stage-round" data-stage-fwd aria-label="Next line"><span aria-hidden="true">›</span></button>
      <button type="button" class="avan-stage-song" data-stage-song></button>
      <button type="button" class="avan-stage-fs" data-stage-fs>Fill the screen</button>
    </div>
    <p class="avan-stage-keys" data-stage-keys></p>
  </div>
</dialog>
<?php avh_footer(); ?>
</div>
</body>
</html>
