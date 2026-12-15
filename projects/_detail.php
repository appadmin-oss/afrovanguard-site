<?php
/**
 * projects/_detail.php — one template for every project page (REPLACEMENT_MAP row 6).
 *
 * Design: design/Afrovanguard Project.dc.html. Each projects/<slug>/index.php is
 *     <?php $PROJECT_SLUG = 'techhome'; require dirname(__DIR__) . '/_detail.php';
 * Content: lib/projects_content.php (via lib/avpj.php). Styles: assets/site/avpj.css.
 * Chrome: the Home nav and footer (partials/avh-chrome.php).
 *
 * Kept from v1: the SEO head (title, description, canonical, OG/Twitter,
 * CreativeWork + breadcrumb JSON-LD) and the project's own live appeals
 * (Appeals::forProject), which render only when there are any.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/avpj.php';
require_once AV_ROOT . '/partials/avh-chrome.php';
require_once AV_ROOT . '/partials/av-cover.php';

$v = avpj_view(avpj_projects(), (string) ($PROJECT_SLUG ?? ''));
if ($v === null) {
    http_response_code(404);
    if (is_file(AV_ROOT . '/404.html')) readfile(AV_ROOT . '/404.html');
    return;
}
$P    = $v['p'];
$slug = $v['slug'];

$S         = rtrim(SITE_URL, '/');
$canonical = "$S/projects/$slug/";
$fullName  = $P['name'] . ($P['abbr'] !== $P['name'] ? ' (' . $P['abbr'] . ')' : '');
$title     = $fullName . ' — Afrovanguard';
$image     = $S . $P['img'];
$jsonld = ['@context' => 'https://schema.org', '@graph' => [
    schema_org(),
    ['@type' => 'CreativeWork', '@id' => $canonical . '#project',
     'name' => $fullName, 'headline' => $P['name'], 'description' => $P['d'],
     'about' => $P['tags'], 'image' => $image,
     'isPartOf' => ['@id' => $S . '/#organization'], 'publisher' => ['@id' => $S . '/#organization']],
    schema_breadcrumb([
        ['name' => 'Home', 'url' => "$S/"],
        ['name' => 'Projects', 'url' => "$S/projects/"],
        ['name' => $P['name'], 'url' => $canonical],
    ]),
]];

$appeals = class_exists('Appeals') ? Appeals::forProject($slug, 3) : [];
/* The work under this initiative: its published project records (ADR 0042). */
$work = []; $workTotals = null;
try { $work = PublicProjects::cards(Database::pdo(), $slug, 6); $workTotals = PublicProjects::ledger(Database::pdo(), $slug); } catch (Throwable $t) { error_log('[projects] work: ' . $t->getMessage()); }

if (function_exists('send_security_headers')) send_security_headers('public');
?><!DOCTYPE html>
<html lang="en-NG" prefix="og: https://ogp.me/ns#"<?= A11y::htmlClass('no-js') ?>>
<head>
  <script>document.documentElement.classList.replace('no-js','js');if(/(^|; )av_si=1/.test(document.cookie))document.documentElement.classList.add('av-si')</script>
  <meta charset="UTF-8" />
  <link rel="icon" href="/favicon.ico" sizes="any" />
  <link rel="icon" type="image/png" sizes="192x192" href="/assets/site/icon-192.png" />
  <link rel="apple-touch-icon" href="/assets/site/icon-192.png" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />
  <title><?= e(A11y::title($title)) ?></title>
  <meta name="description" content="<?= e($P['d']) ?>" />
  <meta name="keywords" content="<?= e(implode(', ', array_merge([$P['name']], $P['abbr'] !== $P['name'] ? [$P['abbr']] : [], $P['tags'], ['Afrovanguard']))) ?>" />
  <meta name="author" content="Afrovanguard — afrovanguard.org.ng" />
  <meta name="robots" content="index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1" />
  <link rel="canonical" href="<?= e($canonical) ?>" />
  <meta name="theme-color" content="rgb(17,24,39)" />
  <meta property="og:type" content="website" />
  <meta property="og:site_name" content="Afrovanguard" />
  <meta property="og:locale" content="en_NG" />
  <meta property="og:url" content="<?= e($canonical) ?>" />
  <meta property="og:title" content="<?= e($title) ?>" />
  <meta property="og:description" content="<?= e($P['d']) ?>" />
  <meta property="og:image" content="<?= e($image) ?>" />
  <meta property="og:image:alt" content="<?= e($P['name'] . ' — Afrovanguard') ?>" />
  <meta name="twitter:card" content="summary_large_image" />
  <meta name="twitter:site" content="@afrovanguard" />
  <meta name="twitter:title" content="<?= e($title) ?>" />
  <meta name="twitter:description" content="<?= e($P['d']) ?>" />
  <meta name="twitter:image" content="<?= e($image) ?>" />
  <meta name="twitter:image:alt" content="<?= e($P['name'] . ' — Afrovanguard') ?>" />
  <script type="application/ld+json"><?= json_encode($jsonld, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?></script>
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/fonts.css')) ?>" />
  <link rel="preload" as="image" href="<?= e($P['img']) ?>" fetchpriority="high" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/av-tokens.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/avh.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/avcv.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/avpj.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/records.css')) ?>" />
  <script src="<?= e(av_asset('/assets/site/avh.js')) ?>" defer></script>
  <?= A11y::head() ?></head>
<body class="avh avpj" id="top">
<a class="avh-skip" href="#main">Skip to main content</a>
<div class="avh-page">
<?php avh_nav(avh_here()); ?>
<main id="main" tabindex="-1">

<header class="avpj-hero">
  <img class="avpj-hero-img" src="<?= e($P['img']) ?>" alt="<?= e(avpj_img_alt((string) $P['img'], (string) $P['name'])) ?>" fetchpriority="high">
  <div class="avpj-hero-shade" aria-hidden="true"></div>
  <div class="avpj-hero-in avh-pad">
    <div class="avpj-hero-copy">
      <nav class="avpj-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/projects/">Projects</a><span aria-hidden="true">›</span></li><li><span aria-current="page"><?= e($P['abbr']) ?></span></li></ol></nav>
      <h1><?= e($P['name']) ?></h1>
    </div>
    <span class="avpj-pill"><i class="avpj-dot<?= $P['selective'] ? ' avpj-dot--sel' : '' ?>" aria-hidden="true"></i><?= e($P['status']) ?></span>
  </div>
</header>

<section class="avpj-intro avh-pad" aria-label="About <?= e($P['name']) ?>">
  <div class="avpj-intro-in">
    <div class="avpj-intro-main">
      <div class="avpj-eyebrow"><?= e($P['cat']) ?> · Afrovanguard project</div>
      <?= A11y::listen('#main', 'Listen to this page') ?>
      <p class="avpj-lead"><?= e($P['d']) ?></p>
      <ul class="avpj-tags avpj-tags--lg" aria-label="Focus">
<?php foreach ($P['tags'] as $t): ?>        <li><?= e($t) ?></li>
<?php endforeach; ?>      </ul>
      <div class="avpj-btns">
        <a class="avpj-btn" href="<?= e($v['ctaHref']) ?>" target="_blank" rel="noopener"><?= e($v['cta']) ?> →<span class="av-sr"> (opens in a new tab)</span></a>
        <a class="avpj-btn avpj-btn--line" href="/donate.html">Fund this project</a>
      </div>
    </div>
    <section class="avpj-facts" aria-label="Project facts">
      <dl>
<?php foreach ($v['facts'] as [$k, $val]): ?>        <div><dt><?= e($k) ?></dt><dd><?= e($val) ?></dd></div>
<?php endforeach; ?>      </dl>
      <div class="avpj-mail">
        <div>Talk to the team</div>
        <a href="mailto:<?= e($P['mail']) ?>"><?= e($P['mail']) ?></a>
      </div>
    </section>
  </div>
</section>

<?php if ($v['programmes']): ?>
<section class="avpj-appeals avh-pad" aria-labelledby="avpj-programmes-h">
  <div class="avpj-wrap">
    <div class="avpj-eyebrow">Programmes</div>
    <h2 class="avpj-h2 avpj-h2--sm" id="avpj-programmes-h">What <?= e($P['abbr']) ?> runs</h2>
    <ul class="avpj-pgm">
<?php foreach ($v['programmes'] as [$pn, $ph, $pd]): $pext = preg_match('~^https?://~', $ph) === 1; ?>      <li><?php if ($ph === ''): ?><span class="avpj-pgm-name"><?= e($pn) ?></span><?php else: ?><a href="<?= e($ph) ?>"<?= $pext ? ' target="_blank" rel="noopener"' : '' ?>><?= e($pn) ?><?= $pext ? '<span class="av-sr"> (opens in a new tab)</span> <span aria-hidden="true">↗</span>' : ' <span aria-hidden="true">→</span>' ?></a><?php endif; ?><p><?= e($pd) ?></p></li>
<?php endforeach; ?>    </ul>
  </div>
</section>
<?php endif; ?>

<?php if ($appeals): /* Kept from v1: live appeals filed against this project, hidden when there are none. */ ?>
<section class="avpj-appeals avh-pad" aria-labelledby="avpj-appeals-h">
  <div class="avpj-wrap">
    <div class="avpj-eyebrow">Live appeals</div>
    <h2 class="avpj-h2 avpj-h2--sm" id="avpj-appeals-h">What <?= e($P['name']) ?> needs</h2>
    <p class="avpj-sub">What has been raised so far is read from the verified payment record.</p>
    <div class="avpj-others">
<?php foreach ($appeals as $a): $st = Appeals::state($a); ?>
      <a class="avpj-card" href="<?= e('/give/' . rawurlencode((string) $a['slug']) . '/') ?>">
<?php if (!empty($a['cover_url'])): ?>        <img src="<?= e((string) $a['cover_url']) ?>" alt="" loading="lazy" decoding="async" width="580" height="363">
<?php else: ?>        <?= av_cover_appeal($a, $st, '16:9', false) ?>
<?php endif; ?>        <div class="avpj-card-body">
          <div class="avpj-kicker"><?php
            if (!empty($a['urgent'])) echo 'Urgent';
            elseif ($st['ending_soon'] && !$st['ended']) echo '<span class="av-num">' . (int) $st['days_left'] . '</span> days left';
            else echo 'Appeal'; ?></div>
          <div class="avpj-card-t"><?= e((string) $a['title']) ?></div>
<?php if (!empty($a['tagline'])): ?>          <div class="avpj-card-d"><?= e(mb_strimwidth((string) $a['tagline'], 0, 116, '…')) ?></div>
<?php endif; if ($st['percent'] !== null): ?>          <div class="avpj-bar" role="progressbar" aria-valuenow="<?= (int) $st['percent'] ?>" aria-valuemin="0" aria-valuemax="100" aria-label="<?= (int) $st['percent'] ?>% raised"><span style="width:<?= (int) $st['percent'] ?>%"></span></div>
<?php endif; ?>          <div class="avpj-raised av-num"><strong><?= e(Appeals::naira($st['raised'])) ?></strong><?php if ($st['goal'] > 0): ?> of <?= e(Appeals::naira($st['goal'])) ?><?php endif; ?></div>
        </div>
      </a>
<?php endforeach; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<section class="pl" id="the-work" aria-labelledby="pl-work-h">
  <div class="pl-in">
    <div class="pl-head">
      <div><div class="avh-eyebrow">The work</div><h2 class="pl-h2" id="pl-work-h">The work under <?= e($P['name']) ?></h2>
<?php if ($workTotals && $workTotals['projects'] > 0): ?>
      <p class="pl-sub"><?= number_format($workTotals['projects']) ?> project<?= $workTotals['projects'] === 1 ? '' : 's' ?> on the public record, <?= number_format($workTotals['events']) ?> event<?= $workTotals['events'] === 1 ? '' : 's' ?>, <?= number_format($workTotals['reached']) ?> people reached and <?= number_format($workTotals['reports']) ?> report<?= $workTotals['reports'] === 1 ? '' : 's' ?> published.</p>
<?php else: ?>
      <p class="pl-sub">Each project under <?= e($P['name']) ?> keeps a public record of its events, partners, reports and photographs, published after review. The first records are in review.</p>
<?php endif; ?>
      </div>
      <a class="pr-link" href="/projects/partners/">Partner with <?= e($P['abbr']) ?> <span aria-hidden="true">→</span></a>
    </div>
<?php if ($work): ?>
    <ul class="pl-cards">
<?php foreach ($work as $c): ?>
      <li class="pl-card"><?php if ($c['cover']): ?><img src="<?= e($c['cover']['url']) ?>" alt="" loading="lazy" decoding="async" /><?php endif; ?><div class="pl-card-in">
        <span class="pl-card-kick"><?= e($c['status_label']) ?><?= $c['location'] !== '' ? ' · ' . e($c['location']) : '' ?></span>
        <h3><a href="<?= e($c['url']) ?>"><?= e($c['title']) ?></a></h3>
        <p><?= e(implode(' · ', array_filter([$c['counts']['events'] ? $c['counts']['events'] . ' event' . ($c['counts']['events'] === 1 ? '' : 's') : '', $c['counts']['reached'] ? number_format($c['counts']['reached']) . ' reached' : '', $c['counts']['reports'] ? $c['counts']['reports'] . ' report' . ($c['counts']['reports'] === 1 ? '' : 's') : '']))) ?></p>
      </div></li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
  </div>
</section>

<section class="avpj-join avh-pad" aria-labelledby="avpj-join-h">
  <div class="avh-topo" data-avh-topo="light" data-seed="7" aria-hidden="true"></div>
  <div class="avpj-join-in">
    <div class="avpj-join-head">
      <div class="avpj-eyebrow">How to join</div>
      <h2 class="avpj-h2" id="avpj-join-h">From first step to Vanguard</h2>
      <div class="avpj-gallery">
<?php foreach ($v['gallery'] as $g): ?>        <img src="<?= e($g) ?>" alt="" loading="lazy" decoding="async" width="400" height="400">
<?php endforeach; ?>      </div>
    </div>
    <ol class="avpj-steps">
<?php foreach ($v['steps'] as $i => [$t, $d]): ?>      <li><span class="avpj-step-n" aria-hidden="true"><?= $i + 1 ?></span><div><h3><?= e($t) ?></h3><p><?= e($d) ?></p></div></li>
<?php endforeach; ?>    </ol>
  </div>
</section>

<section class="avpj-more avh-pad" aria-labelledby="avpj-more-h">
  <div class="avpj-wrap">
    <div class="avpj-more-head">
      <h2 class="avpj-h2 avpj-h2--md" id="avpj-more-h">Other projects</h2>
      <a class="avpj-link" href="/projects/">All seven projects →</a>
    </div>
    <div class="avpj-others">
<?php foreach ($v['others'] as $o): ?>
      <a class="avpj-card" href="<?= e($o['href']) ?>"<?= $o['ext'] ? ' target="_blank" rel="noopener"' : '' ?>>
        <img src="<?= e($o['img']) ?>" alt="<?= e(avpj_img_alt((string) $o['img'], (string) $o['name'])) ?>" loading="lazy" decoding="async" width="580" height="363">
        <div class="avpj-card-body">
          <div class="avpj-kicker"><?= e($o['cat']) ?></div>
          <div class="avpj-card-t"><?= e($o['name']) ?><?= $o['ext'] ? '<span class="av-sr"> (opens in a new tab)</span>' : '' ?></div>
          <div class="avpj-card-d"><?= e($o['d']) ?></div>
        </div>
      </a>
<?php endforeach; ?>
    </div>
  </div>
</section>

<section class="avpj-involved avh-pad" aria-labelledby="avpj-inv-h">
  <div class="avh-topo" data-avh-topo="dark" data-seed="7" aria-hidden="true"></div>
  <div class="avpj-eyebrow avpj-eyebrow--light avpj-c">Get involved</div>
  <h2 class="avpj-h2 avpj-h2--xl avpj-c" id="avpj-inv-h">There is a place for you</h2>
  <p>Give, serve, learn or grow with us. Afrovanguard has a role for everyone who believes in Africa’s next generation.</p>
  <div class="avpj-inv-ctas">
    <a class="avpj-gold" href="/donate.html">Donate</a>
    <a href="/contact.html">Volunteer</a>
    <a href="/projects/">Join a project</a>
  </div>
</section>

</main>
<?php avh_footer(); ?>
</div>
<script src="<?= e(av_asset('/assets/site/chioma.js')) ?>" defer></script>
<script src="<?= e(av_asset('/assets/site/celebrations.js')) ?>" defer></script>
</body>
</html>
