<?php
/**
 * philosophy/index.php — /philosophy/: Afrovanguardism, the philosophy behind
 * the movement. The definition, the seven tenets (each with an example from a
 * member's life), who Afrovanguards are, the Afrovanguardist Creed, how to
 * live it, and one call to action: Join the Movement.
 *
 * Every word comes from lib/philosophy_content.php. ?format=txt (or Accept:
 * text/plain without text/html) returns the page as plain text.
 *
 * Built on the Ethos page's layout and styles (assets/site/aveth.css, and
 * aveth.js for the tenets' contents list), plus assets/site/avphil.css
 * (prefix avphil-) for what is new here. Home nav and footer via
 * partials/avh-chrome.php. No inline event handlers.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once AV_ROOT . '/partials/avh-chrome.php';

$S = rtrim(SITE_URL, '/');
$canonical = "$S/philosophy/";
$ogcard = "$S/assets/img/ethos-og.webp";
/* The movement's join link: the same one as "Join the Movement" in the site nav. */
$join = 'https://cacentre.afrovanguard.org.ng/volunteer';

$p = require AV_ROOT . '/lib/philosophy_content.php';

/** The whole page as plain text, for clients that ask for text and for printing. */
if (!function_exists('philosophy_to_text')) {
function philosophy_to_text(array $p): string {
    $nl = "\n"; $hr = str_repeat('=', 72);
    $w  = static fn(string $s, string $pad = ''): string => $pad . wordwrap($s, 78 - strlen($pad), $nl . $pad);
    $out  = 'AFROVANGUARDISM' . $nl . $hr . $nl . $nl;
    $out .= $w($p['definition']) . $nl . $nl . $w($p['lede']) . $nl . $nl;
    $out .= 'THE SEVEN TENETS' . $nl . str_repeat('-', 16) . $nl . $nl;
    foreach ($p['tenets'] as $i => $t) {
        $out .= ($i + 1) . '. ' . $t[0] . $nl . $w($t[1], '   ') . $nl . $nl . $w($t[2], '   ') . $nl . $nl;
        $out .= $w('In practice (' . $t[3][0] . '): ' . $t[3][1], '   ') . $nl . $nl;
    }
    $out .= 'WHO AFROVANGUARDS ARE' . $nl . str_repeat('-', 21) . $nl . $nl . $w($p['who_intro']) . $nl . $nl;
    foreach ($p['portraits'] as $i => $q) $out .= ($i + 1) . '. ' . $q[0] . $nl . $w($q[1], '   ') . $nl . $nl;
    $out .= $w($p['who_close']) . $nl . $nl;
    $out .= strtoupper($p['creed_title']) . $nl . str_repeat('-', strlen($p['creed_title'])) . $nl . $nl;
    foreach ($p['creed'] as $c) $out .= $c . $nl;
    $out .= $nl . 'LIVING AFROVANGUARDISM' . $nl . str_repeat('-', 22) . $nl . $nl . $w($p['living_intro']) . $nl . $nl;
    foreach ($p['practices'] as $q) $out .= $w('- ' . $q[0] . ': ' . $q[1], '') . $nl;
    $out .= $nl . $w($p['close']) . $nl . $nl;
    $out .= 'Join the Movement: https://cacentre.afrovanguard.org.ng/volunteer' . $nl;
    $out .= $nl . $hr . $nl . 'Source: ' . rtrim(SITE_URL, '/') . '/philosophy/' . $nl;
    return $out;
}
}

$fmt       = strtolower((string) ($_GET['format'] ?? ''));
$accept    = (string) ($_SERVER['HTTP_ACCEPT'] ?? '');
$wantsText = in_array($fmt, ['txt', 'text', 'plain'], true)
          || ($accept !== '' && stripos($accept, 'text/plain') !== false && stripos($accept, 'text/html') === false);
if ($wantsText) {
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Link: <' . $canonical . '>; rel="canonical"');
    }
    echo philosophy_to_text($p);
    return;
}

$title = 'Afrovanguardism — the philosophy of Afrovanguard';
$desc  = 'Afrovanguardism is a way of living as a force for good: seven tenets, the Afrovanguardist Creed, who Afrovanguards are, and how to live it every day.';
$jsonld = [
  schema_org(),
  ['@type' => 'Article', '@id' => $canonical . '#philosophy', 'headline' => 'Afrovanguardism',
   'description' => $p['definition'], 'image' => [$ogcard], 'inLanguage' => 'en',
   'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $canonical],
   'author' => ['@id' => $S . '/#organization'], 'publisher' => ['@id' => $S . '/#organization'],
   'about' => array_map(static fn(array $t): string => $t[0], $p['tenets'])],
  schema_breadcrumb([['name' => 'Home', 'url' => "$S/"], ['name' => 'About', 'url' => "$S/about.html"], ['name' => 'Afrovanguardism', 'url' => $canonical]]),
];
$two = static fn(int $i): string => str_pad((string) $i, 2, '0', STR_PAD_LEFT);

if (function_exists('send_security_headers')) send_security_headers('public');
?>
<!DOCTYPE html>
<html lang="en-NG" prefix="og: https://ogp.me/ns#"<?= A11y::htmlClass('no-js') ?>>
<head>
  <script>document.documentElement.classList.replace('no-js','js');if(/(^|; )av_si=1/.test(document.cookie))document.documentElement.classList.add('av-si');(function(n){try{var c=n.connection||{};if(c.saveData||(n.deviceMemory&&n.deviceMemory<=2)||/(^|-)2g$/.test(c.effectiveType||''))document.documentElement.classList.add('av-lite')}catch(e){}})(navigator)</script>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title><?= e(A11y::title($title)) ?></title>
  <meta name="description" content="<?= e($desc) ?>" />
  <meta name="author" content="Afrovanguard — afrovanguard.org.ng" />
  <meta name="robots" content="index, follow, max-snippet:-1, max-image-preview:large" />
  <link rel="canonical" href="<?= e($canonical) ?>" />
  <link rel="alternate" type="text/plain" href="<?= e($canonical) ?>?format=txt" title="Afrovanguardism as plain text" />
  <meta name="theme-color" content="rgb(243 180 22)" />
  <meta property="og:type" content="article" />
  <meta property="og:site_name" content="Afrovanguard" />
  <meta property="og:locale" content="en_NG" />
  <meta property="og:title" content="<?= e($title) ?>" />
  <meta property="og:description" content="<?= e($desc) ?>" />
  <meta property="og:url" content="<?= e($canonical) ?>" />
  <meta property="og:image" content="<?= e($ogcard) ?>" />
  <meta property="og:image:alt" content="Afrovanguardism" />
  <meta name="twitter:card" content="summary_large_image" />
  <meta name="twitter:site" content="@afrovanguard" />
  <meta name="twitter:title" content="<?= e($title) ?>" />
  <meta name="twitter:description" content="<?= e($desc) ?>" />
  <meta name="twitter:image" content="<?= e($ogcard) ?>" />
  <script type="application/ld+json"><?= json_encode(['@context' => 'https://schema.org', '@graph' => $jsonld], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
  <link rel="icon" href="/favicon.ico" sizes="any" />
  <link rel="icon" type="image/png" sizes="192x192" href="/assets/site/icon-192.png" />
  <link rel="apple-touch-icon" href="/assets/site/icon-192.png" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/fonts.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/av-tokens.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/avh.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/aveth.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/avphil.css')) ?>" />
  <script src="<?= e(av_asset('/assets/site/avh.js')) ?>" defer></script>
  <script src="<?= e(av_asset('/assets/site/aveth.js')) ?>" defer></script>
  <?= A11y::head() ?>  <script src="/assets/site/busy.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/site/busy.js') ?>" defer></script>
</head>
<body class="avh" id="top">
<a class="avh-skip" href="#main">Skip to main content</a>
<div class="avh-page">
<?php avh_nav(avh_here()); ?>

<main id="main" tabindex="-1" class="aveth avphil">

<header class="aveth-hero">
  <div class="avh-topo" data-avh-topo="light" data-seed="5" aria-hidden="true"></div>
  <div class="aveth-wrap">
    <nav class="aveth-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/">Home</a><span aria-hidden="true">›</span></li><li><a href="/about.html">About</a><span aria-hidden="true">›</span></li><li><span aria-current="page">Afrovanguardism</span></li></ol></nav>
    <div class="avphil-hero-grid">
      <h1>Afrovanguardism</h1>
      <div class="avphil-hero-side">
        <p><?= e($p['definition']) ?></p>
        <div class="aveth-btns">
          <a class="aveth-btn" href="#tenets">Read the seven tenets</a>
          <a class="aveth-btn aveth-btn--line" href="#living">See how to live it</a>
        </div>
      </div>
    </div>
    <p class="avphil-lede"><?= e($p['lede']) ?></p>
  </div>
</header>

<section id="tenets" class="aveth-commit" aria-labelledby="avphil-tenets-h">
  <div class="avh-topo" data-avh-topo="light" data-seed="11" aria-hidden="true"></div>
  <div class="aveth-wrap">
    <div class="aveth-split">
      <div><div class="aveth-eyebrow">The seven tenets</div><h2 class="aveth-h2" id="avphil-tenets-h">What we hold to, and what it looks like</h2></div>
      <p>The tenets are <a href="/ethos/#values">the seven core values of our ethos</a>, put to work. Each has one idea at its centre and shows up in ordinary moments of a member’s life.</p>
    </div>
    <div class="aveth-commit-layout">
      <nav class="aveth-toc" aria-label="The seven tenets" data-aveth-toc>
<?php foreach ($p['tenets'] as $i => $t): ?>
        <a href="#tenet-<?= $i + 1 ?>" data-aveth-toc-link="<?= $i ?>"<?= $i === 0 ? ' aria-current="true"' : '' ?>><span class="av-num"><?= $two($i + 1) ?></span><span><?= e($t[0]) ?></span></a>
<?php endforeach; ?>
      </nav>
      <div class="aveth-commit-list">
<?php foreach ($p['tenets'] as $i => $t): ?>
        <article id="tenet-<?= $i + 1 ?>" class="aveth-c" data-aveth-commit="<?= $i ?>" aria-labelledby="avphil-t<?= $i + 1 ?>">
          <div class="aveth-c-n" aria-hidden="true"><?= $two($i + 1) ?></div>
          <div class="aveth-c-b">
            <h3 id="avphil-t<?= $i + 1 ?>"><?= e($t[0]) ?></h3>
            <p class="aveth-c-motto"><?= e($t[1]) ?></p>
            <p><?= e($t[2]) ?></p>
            <div class="avphil-eg"><p class="avphil-eg-k">In practice <span>· <?= e($t[3][0]) ?></span></p><p><?= e($t[3][1]) ?></p></div>
          </div>
        </article>
<?php endforeach; ?>
      </div>
    </div>
  </div>
</section>

<section id="afrovanguards" class="aveth-lead" aria-labelledby="avphil-who-h">
  <div class="avh-topo" data-avh-topo="dark" data-seed="15" aria-hidden="true"></div>
  <div class="aveth-wrap">
    <div class="aveth-split aveth-split--ink">
      <div><div class="aveth-eyebrow aveth-eyebrow--light">Who Afrovanguards are</div><h2 class="aveth-h2" id="avphil-who-h">Pioneers of Africa’s renaissance</h2></div>
      <p><?= e($p['who_intro']) ?></p>
    </div>
    <ol class="aveth-marks avphil-portraits">
<?php foreach ($p['portraits'] as $i => $q): ?>
      <li><span class="av-num"><?= $two($i + 1) ?></span><h3><?= e($q[0]) ?></h3><p><?= e($q[1]) ?></p></li>
<?php endforeach; ?>
    </ol>
    <p class="avphil-who-close"><?= e($p['who_close']) ?></p>
  </div>
</section>

<section id="creed" class="aveth-creed avphil-creed" aria-labelledby="avphil-creed-h">
  <div class="aveth-wrap aveth-creed-in">
    <div class="aveth-eyebrow"><?= e($p['creed_title']) ?></div>
    <h2 id="avphil-creed-h">What we stand for, in four lines</h2>
    <ol>
<?php foreach ($p['creed'] as $c): ?>
      <li><?= e($c) ?></li>
<?php endforeach; ?>
    </ol>
    <p class="aveth-docmeta">Members also affirm <a href="/anthem/#creed">the Afrovanguard Creed</a>, said with the anthem at every gathering.</p>
  </div>
</section>

<section id="living" class="aveth-sec" aria-labelledby="avphil-living-h">
  <div class="aveth-wrap aveth-values">
    <div class="aveth-values-head">
      <div class="aveth-eyebrow">Living Afrovanguardism</div>
      <h2 class="aveth-h2" id="avphil-living-h">Seven habits to start today</h2>
      <p><?= e($p['living_intro']) ?></p>
    </div>
    <ol class="aveth-values-list">
<?php foreach ($p['practices'] as $n => $q): ?>
      <li><span class="aveth-v-n"><?= $n + 1 ?></span><span><b><?= e($q[0]) ?></b><span><?= e($q[1]) ?></span></span></li>
<?php endforeach; ?>
    </ol>
  </div>
</section>

<section class="avphil-cta" aria-labelledby="avphil-cta-h">
  <div class="avh-topo" data-avh-topo="dark" data-seed="19" aria-hidden="true"></div>
  <div class="aveth-wrap avphil-cta-in">
    <p class="avphil-close"><?= e($p['close']) ?></p>
    <h2 id="avphil-cta-h">Build it with us</h2>
    <p>Afrovanguards learn, serve and lead together in their communities. Sign up to volunteer and put the tenets to work alongside other members.</p>
    <a class="avphil-join" href="<?= e($join) ?>">Join the Movement <span aria-hidden="true">→</span></a>
  </div>
</section>

<section class="avphil-more" aria-label="More">
  <div class="aveth-wrap">
    <p>Afrovanguardism sits beside <a href="/ethos/">the Ethos of Afrovanguardism</a>, its nine commitments and seven core values, and <a href="/anthem/">the anthem and creed</a>. <a href="?format=txt">Read this page as plain text</a>, for printing or a screen reader.</p>
  </div>
</section>

</main>
<?php avh_footer(); ?>
</div>
<script src="<?= e(av_asset('/assets/site/chioma.js')) ?>" defer></script>
<script src="<?= e(av_asset('/assets/site/celebrations.js')) ?>" defer></script>
</body>
</html>
