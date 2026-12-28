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
$hero = ExpressionHero::forPage(Database::pdo(), $slug, $P);
$heroPic = ExpressionHero::picture($hero['image']);
$heroAlt = avpj_img_alt($hero['image'], $P['name'] . ' — Afrovanguard');

$S         = rtrim(SITE_URL, '/');
$canonical = "$S/projects/$slug/";
$fullName  = $P['name'] . ($P['abbr'] !== $P['name'] ? ' (' . $P['abbr'] . ')' : '');
$title     = $fullName . ' — Afrovanguard';
$image     = preg_match('~^https://~i', $hero['image']) ? $hero['image'] : $S . $hero['image'];
$jsonld = ['@context' => 'https://schema.org', '@graph' => [
    schema_org(),
    ['@type' => 'CreativeWork', '@id' => $canonical . '#project',
     'name' => $fullName, 'headline' => $P['name'], 'description' => $P['d'],
     'about' => $P['tags'], 'image' => $image,
     'isPartOf' => ['@id' => $S . '/#organization'], 'publisher' => ['@id' => $S . '/#organization']],
    schema_breadcrumb([
        ['name' => 'Home', 'url' => "$S/"],
        ['name' => 'Expressions', 'url' => "$S/projects/"],
        ['name' => $P['name'], 'url' => $canonical],
    ]),
]];

$mandate = ExpressionMandate::of($slug);
$appeals = class_exists('Appeals') ? Appeals::forProject($slug, 3) : [];
/* The work under this initiative: its published project records (ADR 0042). */
$work = []; $workTotals = null;
try { $work = PublicProjects::cards(Database::pdo(), $slug, 6); $workTotals = PublicProjects::ledger(Database::pdo(), $slug); } catch (Throwable $t) { error_log('[projects] work: ' . $t->getMessage()); }

/* Partners: the organisations, schools, companies and individuals that a published record under
   this project names (PublicProjects::partnersAll). Real partners of the work: not the People
   page's Partners, and never matched to a People profile by name. */
$partners = [];
try { $partners = PublicProjects::partnersAll(Database::pdo(), $slug); } catch (Throwable $t) { error_log('[projects] partners: ' . $t->getMessage()); }
/* The team: who serves in this project's directorate on the People page, its leads first. */
$team = [];
$teamBody = AVPJ_DIRECTORATE[$slug] ?? '';
if ($teamBody !== '') {
    try {
        require_once AV_ROOT . '/lib/people.php';
        $order = array_flip(['project-director', 'deputy-director', 'patron', 'administrator', 'finance', 'volunteer-coordinator', 'communications', 'officer', 'safeguarding', 'relationship', 'volunteer', '']);
        foreach (array_map('av_team_member_dict', av_team_public_rows(Database::pdo())) as $pm) {
            $pl = av_team_placement($pm);
            if ($pl['body'] !== $teamBody) continue;
            $team[] = ['m' => $pm, 'office' => av_team_office_label($pl['body'], $pl['office']) ?: av_person_role_line($pm), 'rank' => $order[$pl['office']] ?? 99];
        }
        usort($team, static fn($a, $b) => $a['rank'] <=> $b['rank']);
    } catch (Throwable $t) { error_log('[projects] team: ' . $t->getMessage()); }
}
$teamShown = array_slice($team, 0, 8);
/* The numbers on the record, only those above zero. */
$wt = $workTotals ?? ['projects' => 0];
$stats = [];
foreach ([['projects', 'project on record', 'projects on record'], ['events', 'event held', 'events held'], ['reached', 'person reached', 'people reached'],
          ['reports', 'report published', 'reports published']] as [$wk, $wone, $wmany]) {
    if (($wt[$wk] ?? 0) > 0) $stats[] = [number_format((int) $wt[$wk]), (int) $wt[$wk] === 1 ? $wone : $wmany];
}
if ($partners) $stats[] = [number_format(count($partners)), count($partners) === 1 ? 'partner' : 'partners'];
/* On this page: only the sections that are there. */
$jump = array_filter([
    'avpj-about' => 'Overview',
    'avpj-mandate' => $mandate ? 'Mandate' : '',
    'the-work' => 'Projects',
    'avpj-programmes' => $v['programmes'] ? 'Programmes' : '',
    'avpj-team' => $team ? 'Team' : '',
    'avpj-appeals' => $appeals ? 'Appeals' : '',
    'avpj-partners' => 'Partners',
    'avpj-join' => 'Join',
]);
$initials = static function (string $name): string {
    $w = array_values(array_filter(preg_split('/\s+/u', trim($name)) ?: [], static fn($x) => $x !== '' && !in_array(mb_strtolower($x), ['of', 'the', 'and', '&'], true)));
    return mb_strtoupper(mb_substr($w[0] ?? '?', 0, 1) . (isset($w[1]) ? mb_substr($w[1], 0, 1) : ''));
};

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
  <link rel="preload" as="image" href="<?= e($heroPic['src']) ?>"<?php if ($heroPic['srcset'] !== ''): ?> imagesrcset="<?= e($heroPic['srcset']) ?>" imagesizes="100vw"<?php endif; ?> fetchpriority="high" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/av-tokens.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/avh.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/avcv.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/avpj.css')) ?>" />
  <link rel="stylesheet" href="<?= e(av_asset('/assets/site/records.css')) ?>" />
  <script src="<?= e(av_asset('/assets/site/avh.js')) ?>" defer></script>
  <?= A11y::head() ?>  <script src="/assets/site/busy.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/site/busy.js') ?>" defer></script>
</head>
<body class="avh avpj avpj-d" id="top">
<a class="avh-skip" href="#main">Skip to main content</a>
<div class="avh-page">
<?php avh_nav(avh_here()); ?>
<main id="main" tabindex="-1">

<?php /* The hero: the site's own (a full-width photo, the words over it), with the photo and words staff set or the expression's defaults (lib/ExpressionHero.php, ADR 0077). The photo comes at the size shown. */ ?>
<header class="avpj-hero<?= str_contains((string) $heroPic['src'], '/expressions/art-') ? ' avpj-hero--art' : '' ?>">
  <img class="avpj-hero-img" src="<?= e($heroPic['src']) ?>"<?php if ($heroPic['srcset'] !== ''): ?> srcset="<?= e($heroPic['srcset']) ?>" sizes="100vw"<?php endif; ?> alt="<?= e($heroAlt) ?>" fetchpriority="high" decoding="async">
  <div class="avpj-hero-shade" aria-hidden="true"></div>
  <div class="avpj-hero-in avh-pad">
    <div class="avpj-hero-copy">
      <nav class="avpj-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/">Home</a><span aria-hidden="true">›</span></li><li><a href="/expressions/">Expressions</a><span aria-hidden="true">›</span></li><li><span aria-current="page"><?= e($P['abbr']) ?></span></li></ol></nav>
      <p class="avpj-hero-k"><span class="avpj-pill"><i class="avpj-dot<?= $P['selective'] ? ' avpj-dot--sel' : '' ?>" aria-hidden="true"></i><?= e($P['status']) ?></span><span><?= e($P['cat']) ?></span></p>
      <h1><?= e($hero['headline']) ?></h1>
      <p class="avpj-hero-d"><?= e($hero['intro']) ?></p>
      <div class="avpj-btns">
<?php if ($v['ctaExt']): ?>        <a class="avpj-btn avpj-btn--gold" href="<?= e($v['ctaHref']) ?>" target="_blank" rel="noopener"><?= e($v['cta']) ?> <span aria-hidden="true">↗</span><span class="av-sr"> (its own website, opens in a new tab)</span></a>
<?php else: ?>        <a class="avpj-btn avpj-btn--gold" href="<?= e($v['ctaHref']) ?>"><?= e($v['cta']) ?> <span aria-hidden="true">→</span></a>
<?php endif; ?>        <a class="avpj-btn avpj-btn--glass" href="/donate.html">Fund this expression</a>
      </div>
<?php if ($v['ctaExt']): ?>      <p class="avpj-hero-site"><span class="avpj-hero-site-d"><?= e($P['site'][1]) ?></span></p>
<?php endif; ?>    </div>
  </div>
</header>

<nav class="avpj-jump" aria-label="On this page">
  <ul class="avh-pad">
<?php foreach ($jump as $href => $label): ?>    <li><a href="#<?= e($href) ?>"><?= e($label) ?></a></li>
<?php endforeach; ?>  </ul>
</nav>

<section class="avpj-sec avpj-about avh-pad" id="avpj-about" aria-labelledby="avpj-about-h">
  <div class="avpj-wrap avpj-about-in">
    <div class="avpj-about-main">
      <p class="avpj-eyebrow">Overview</p>
      <h2 class="avpj-h3" id="avpj-about-h"><?= e($P['abbr']) ?> at a glance</h2>
      <?= A11y::listen('#main', 'Listen to this page') ?>
      <ul class="avpj-tags" aria-label="Focus">
<?php foreach ($P['tags'] as $t): ?>        <li><?= e($t) ?></li>
<?php endforeach; ?>      </ul>
<?php if ($stats): ?>
      <dl class="avpj-stats" aria-label="On the public record">
<?php foreach ($stats as [$num, $lab]): ?>        <div><dt><?= e($lab) ?></dt><dd class="av-num"><?= e($num) ?></dd></div>
<?php endforeach; ?>      </dl>
      <p class="avpj-note">Counted from published project records only.</p>
<?php endif; ?>
    </div>
    <aside class="avpj-facts" aria-label="Facts about this expression">
      <dl>
<?php foreach ($v['facts'] as [$k, $val]): ?>        <div><dt><?= e($k) ?></dt><dd><?= e($val) ?></dd></div>
<?php endforeach; ?>
<?php /* The weekly meeting, from the calendar (ADR 0083): a time changed in the Studio shows here. */
      $meet = class_exists('Plan2027') ? Plan2027::meetingFor($slug) : null;
      if ($meet): ?>        <div><dt>Team meets</dt><dd><a href="<?= e($meet['url']) ?>"><?= e($meet['when']) ?></a> <span class="avpj-note">(members)</span></dd></div>
<?php endif; ?>      </dl>
      <div class="avpj-mail">
        <div>Talk to the team</div>
        <a href="mailto:<?= e($P['mail']) ?>"><?= e($P['mail']) ?></a>
      </div>
    </aside>
  </div>
</section>

<?php if ($mandate): /* What this Expression is for, from the Seven Expressions brief (lib/ExpressionMandate.php, ADR 0144). */
  $parts = ExpressionMandate::parts(avpj_projects()); ?>
<section class="avpj-sec avh-pad avpj-man" id="avpj-mandate" aria-labelledby="avpj-man-h">
  <div class="avpj-wrap">
    <div class="avpj-man-top">
      <div class="avpj-man-intro">
        <p class="avpj-eyebrow">Mandate</p>
        <h2 class="avpj-h3" id="avpj-man-h">What <?= e($P['abbr']) ?> is for</h2>
        <p class="avpj-man-lead"><?= e($mandate['mandate']) ?></p>
<?php if ($mandate['measure'] !== ''): ?>        <p class="avpj-man-measure"><?= e($mandate['measure']) ?></p>
<?php endif; ?>      </div>
      <aside class="avpj-man-goal" aria-label="<?= e($P['abbr']) ?> in 2027">
        <p class="avpj-man-k">In 2027</p>
<?php if ($mandate['target']): [$tn, $tw, $tp] = $mandate['target']; ?>        <p class="avpj-man-n av-num"><?= e($tn) ?></p>
        <p class="avpj-man-w"><strong><?= e($tw) ?></strong> <?= e($tp) ?></p>
        <p class="avpj-man-p"><?= e($P['abbr']) ?> <?= e($mandate['part']) ?>: this is its target for the year.</p>
<?php else: ?>        <p class="avpj-man-w avpj-man-w--big"><?= e($P['abbr']) ?> <?= e($mandate['part']) ?>.</p>
        <p class="avpj-man-p">Its part in what the seven Expressions set out to do together.</p>
<?php endif; ?>      </aside>
    </div>
    <div class="avpj-man-block">
      <h3 class="avpj-man-h">What it is responsible for</h3>
      <ol class="avpj-man-does">
<?php foreach ($mandate['does'] as [$dt, $dd]): ?>        <li><b><?= e($dt) ?></b><span><?= e($dd) ?></span></li>
<?php endforeach; ?>      </ol>
    </div>
    <div class="avpj-man-block">
      <h3 class="avpj-man-h">Projects and programmes</h3>
      <div class="avpj-man-groups">
<?php foreach ($mandate['groups'] as [$gn, $gd, $gl]): ?>        <div class="avpj-man-group">
          <h4><?= e($gn) ?></h4>
          <p><?= e($gd) ?></p>
          <ul>
<?php foreach ($gl as $rn): $rl = ExpressionMandate::LINKS[$rn] ?? ''; $rx = preg_match('~^https?://~', $rl) === 1; ?>            <li><?php if ($rl !== ''): ?><a href="<?= e($rl) ?>"<?= $rx ? ' target="_blank" rel="noopener"' : '' ?>><?= e($rn) ?><?= $rx ? ' <span aria-hidden="true">↗</span><span class="av-sr"> (opens in a new tab)</span>' : ' <span aria-hidden="true">→</span>' ?></a><?php else: ?><?= e($rn) ?><?php endif; ?></li>
<?php endforeach; ?>          </ul>
        </div>
<?php endforeach; ?>      </div>
    </div>
    <div class="avpj-man-inst">
      <h3 class="avpj-man-h">One of seven Expressions</h3>
      <p class="avpj-man-inst-d"><?= e(ExpressionMandate::IDEA) ?> In 2027 each has its part:</p>
      <ul class="avpj-man-seven" aria-label="Each Expression's part in 2027">
<?php foreach ($parts as $ps => [$pa, $pp, $ph]): ?>        <li<?= $ps === $slug ? ' class="is-here" aria-current="page"' : '' ?>><?php if ($ps !== $slug && $ph !== ''): ?><a href="<?= e($ph) ?>"><b><?= e($pa) ?></b><span><?= e($pp) ?></span></a><?php else: ?><b><?= e($pa) ?></b><span><?= e($pp) ?></span><?php endif; ?></li>
<?php endforeach; ?>      </ul>
      <details class="avpj-man-owes">
        <summary>What every Expression answers for</summary>
        <ul>
<?php foreach (ExpressionMandate::OWES as $o): ?>          <li><?= e($o) ?></li>
<?php endforeach; ?>        </ul>
      </details>
      <p class="avpj-man-close"><?= e(ExpressionMandate::CLOSE) ?></p>
    </div>
  </div>
</section>
<?php endif; ?>

<?php /* The work under this initiative: its published project records (ADR 0042, records.css .rc).
   Second on the page, straight after the overview (ADR 0078): it is what people come for. */ ?>
<section class="pl" data-tone="stone" id="the-work" aria-labelledby="pl-work-h">
  <div class="pl-in">
    <div class="pl-head rv">
      <div><p class="pr-eye">The work, on the record</p><h2 class="pr-h2" id="pl-work-h">The work under <?= e($P['name']) ?></h2>
      <p class="pr-lead">Each project under <?= e($P['name']) ?> keeps a public record of its events, partners, reports and photographs, published after review.</p>
      </div>
      <a class="pr-link" href="<?= e(PublicProjects::directoryUrl(['expression' => $slug])) ?>"><?= $wt['projects'] > count($work) ? 'See all ' . number_format((int) $wt['projects']) . ' ' . e($P['abbr']) . ' projects' : 'Every project, all expressions' ?> <span aria-hidden="true">→</span></a>
    </div>
<?php if ($work): ?>
    <ul class="rc-list">
<?php foreach ($work as $wi => $wcard) echo avpj_record_card($wcard, $wi, (string) $P['img']); ?>
    </ul>
<?php else: ?>
    <div class="rc-empty rv">
      <div class="rc-empty-mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5Z"/><path d="M14 3v5h5M9 13l2 2 4-4"/></svg></div>
      <div><h3>The first <?= e($P['abbr']) ?> project records are in review</h3>
        <p>A record goes up here once a member of staff who is not on the project has checked it: its events and who came, its partners, its reports and its photographs.</p>
        <div class="pl-actions"><a class="pr-btn" href="/projects/partners/">Read our record for partners</a><a class="pr-link" href="/expressions/#accountability">See how a record is kept <span aria-hidden="true">→</span></a></div></div>
    </div>
<?php endif; ?>
  </div>
  <script src="<?= e(av_asset('/assets/site/records.js')) ?>" defer></script>
</section>

<?php if ($v['programmes']): ?>
<section class="avpj-sec avh-pad" id="avpj-programmes" aria-labelledby="avpj-programmes-h">
  <div class="avpj-wrap">
    <div class="avpj-head"><div><p class="avpj-eyebrow">Programmes</p><h2 class="avpj-h3" id="avpj-programmes-h">What <?= e($P['abbr']) ?> runs</h2></div></div>
    <ul class="avpj-pgm">
<?php foreach ($v['programmes'] as [$pn, $ph, $pd]): $pext = preg_match('~^https?://~', $ph) === 1; ?>      <li><?php if ($ph === ''): ?><span class="avpj-pgm-name"><?= e($pn) ?></span><?php else: ?><a href="<?= e($ph) ?>"<?= $pext ? ' target="_blank" rel="noopener"' : '' ?>><?= e($pn) ?><?= $pext ? '<span class="av-sr"> (opens in a new tab)</span> <span aria-hidden="true">↗</span>' : ' <span aria-hidden="true">→</span>' ?></a><?php endif; ?><p><?= e($pd) ?></p></li>
<?php endforeach; ?>    </ul>
  </div>
</section>
<?php endif; ?>

<?php if ($team): ?>
<section class="avpj-sec avh-pad" id="avpj-team" aria-labelledby="avpj-team-h">
  <div class="avpj-wrap">
    <div class="avpj-head">
      <div><p class="avpj-eyebrow">The team</p><h2 class="avpj-h3" id="avpj-team-h">Who runs <?= e($P['abbr']) ?></h2></div>
      <a class="avpj-link" href="/people/#ppl-b-<?= e($teamBody) ?>"><?= count($team) > count($teamShown) ? 'All ' . count($team) . ' people' : 'On the People page' ?> <span aria-hidden="true">→</span></a>
    </div>
    <ul class="avpj-team">
<?php foreach ($teamShown as $tm): $pm = $tm['m']; ?>      <li>
        <span class="avpj-av" aria-hidden="true"><?= e($initials($pm['name'])) ?><?php if ($pm['photo'] !== ''): ?><img src="<?= e($pm['photo']) ?>" alt="" loading="lazy" decoding="async" width="56" height="56"><?php endif; ?></span>
        <div><a href="<?= e(av_person_url($pm)) ?>"><?= e($pm['name']) ?></a><p><?= e($tm['office']) ?></p></div>
      </li>
<?php endforeach; ?>    </ul>
  </div>
</section>
<?php endif; ?>

<?php if ($appeals): /* Kept from v1: live appeals filed against this project, hidden when there are none. */ ?>
<section class="avpj-sec avh-pad" id="avpj-appeals" aria-labelledby="avpj-appeals-h">
  <div class="avpj-wrap">
    <div class="avpj-head"><div><p class="avpj-eyebrow">Live appeals</p><h2 class="avpj-h3" id="avpj-appeals-h">What <?= e($P['name']) ?> needs</h2>
      <p class="avpj-sub">What has been raised so far is read from the verified payment record.</p></div></div>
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

<section class="avpj-sec avh-pad" id="avpj-partners" aria-labelledby="avpj-partners-h">
  <div class="avpj-wrap">
    <div class="avpj-head">
      <div><p class="avpj-eyebrow">Partners</p><h2 class="avpj-h3" id="avpj-partners-h">Who has partnered with <?= e($P['abbr']) ?></h2>
        <p class="avpj-sub"><?= $partners ? 'Every name here is on a published project record under ' . e($P['name']) . ', with the work they did beside it.' : 'Partners are listed here once a published project record names them.' ?></p></div>
      <a class="avpj-link" href="/projects/partners/">Partner with <?= e($P['abbr']) ?> <span aria-hidden="true">→</span></a>
    </div>
<?php if ($partners): ?>
    <ul class="avpj-ptn">
<?php foreach (array_slice($partners, 0, 12) as $pt): ?>
      <li>
        <div class="avpj-ptn-top">
          <span class="avpj-av avpj-av--sq" aria-hidden="true"><?= e($initials($pt['name'])) ?></span>
          <div>
            <h3><?php if ($pt['url'] !== ''): ?><a href="<?= e($pt['url']) ?>" target="_blank" rel="noopener nofollow"><?= e($pt['name']) ?><span class="av-sr"> (opens in a new tab)</span></a><?php else: ?><?= e($pt['name']) ?><?php endif; ?></h3>
            <p class="avpj-ptn-k"><?= e($pt['kind'] !== '' ? $pt['kind'] : 'Partner') ?></p>
          </div>
        </div>
<?php if ($pt['contribution'] !== ''): ?>        <p class="avpj-ptn-c"><?= e(mb_strimwidth($pt['contribution'], 0, 160, '…')) ?></p>
<?php endif; ?>        <p class="avpj-ptn-on">On <?php foreach (array_slice($pt['projects'], 0, 2) as $j => $pp): ?><?= $j ? ', ' : '' ?><a href="<?= e($pp['url']) ?>"><?= e($pp['title']) ?></a><?php endforeach; ?><?= count($pt['projects']) > 2 ? ' and ' . (count($pt['projects']) - 2) . ' more' : '' ?></p>
      </li>
<?php endforeach; ?>
    </ul>
<?php if (count($partners) > 12): ?>    <p class="avpj-more-l"><a class="avpj-link" href="/projects/partners/#who">See all <?= count($partners) ?> partners →</a></p>
<?php endif; ?>
<?php else: ?>
    <div class="avpj-empty"><p>No partner is on a published <?= e($P['abbr']) ?> record yet. Organisations, schools, companies and people who want to back this work can start with a conversation.</p>
      <a class="avpj-btn avpj-btn--line" href="/partner/?initiative=<?= e(rawurlencode($slug)) ?>">Ask to partner with <?= e($P['abbr']) ?></a></div>
<?php endif; ?>
  </div>
</section>

<section class="avpj-join avh-pad" id="avpj-join" aria-labelledby="avpj-join-h">
  <div class="avh-topo" data-avh-topo="light" data-seed="7" aria-hidden="true"></div>
  <div class="avpj-join-in">
    <div class="avpj-join-head">
      <div class="avpj-eyebrow">How to join</div>
      <h2 class="avpj-h2" id="avpj-join-h">From first step to Vanguard</h2>
      <div class="avpj-btns"><a class="avpj-btn" href="<?= e($v['joinHref']) ?>" target="_blank" rel="noopener"><?= e($v['joinCta']) ?> →<span class="av-sr"> (opens in a new tab)</span></a></div>
    </div>
    <ol class="avpj-steps">
<?php foreach ($v['steps'] as $i => [$t, $d]): ?>      <li><span class="avpj-step-n" aria-hidden="true"><?= $i + 1 ?></span><div><h3><?= e($t) ?></h3><p><?= e($d) ?></p></div></li>
<?php endforeach; ?>    </ol>
  </div>
</section>

<section class="avpj-more avh-pad" aria-labelledby="avpj-more-h">
  <div class="avpj-wrap">
    <div class="avpj-more-head">
      <h2 class="avpj-h3" id="avpj-more-h">Other expressions</h2>
      <a class="avpj-link" href="/expressions/">All seven expressions →</a>
    </div>
    <div class="avpj-others">
<?php foreach ($v['others'] as $o): ?>
      <a class="avpj-card" href="<?= e($o['href']) ?>"<?= $o['ext'] ? ' target="_blank" rel="noopener"' : '' ?>>
        <?php $oart = (string) ($o['art'] ?? $o['img']); ?><img src="<?= e(Thumbs::url($oart, 640) ?: $oart) ?>"<?php $oss = Thumbs::srcset($oart, [640, 960, 1280]); if ($oss !== ''): ?> srcset="<?= e($oss) ?>" sizes="(min-width: 900px) 33vw, 100vw"<?php endif; ?> alt="" loading="lazy" decoding="async" width="580" height="363">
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
    <a href="/projects/partners/">Partner with us</a>
  </div>
</section>

</main>
<?php avh_footer(); ?>
</div>
<script src="<?= e(av_asset('/assets/site/chioma.js')) ?>" defer></script>
<script src="<?= e(av_asset('/assets/site/celebrations.js')) ?>" defer></script>
</body>
</html>
