<?php
/**
 * projects/record.php — one project's public record (ADR 0042): /projects/record/<id>-<slug>/
 *
 * Only a project its lead asked to publish and a member of staff (not on the project) agreed
 * to. What it shows: where the project sits (initiative), what it did (events, reports), who
 * worked with us (partners), the photographs and documents its lead chose to show with
 * consent, the people (named when they have a public People page; everyone else counted) and a
 * timeline. The footer says how the record is kept, so anyone can hold us to it.
 * Printable: "Save this record as PDF" (records.js) prints a clean copy with every report open.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once AV_ROOT . '/lib/avpj.php';

$S = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$id = (int) ($_GET['id'] ?? 0);
$pdo = Database::pdo();
$r = $id > 0 ? PublicProjects::record($pdo, $id) : null;

if (!$r) {
    if (!headers_sent()) http_response_code(404);
    render_head(['title' => 'Project record not found · Afrovanguard', 'desc' => 'This project record is not published.', 'robots' => 'noindex', 'css' => ['/assets/site/pagehero.css', '/assets/site/records.css']]);
    render_nav('');
    echo '<main id="main" tabindex="-1" class="pr"><section class="pr-missing"><h1 class="pr-h1">This record is not published</h1><p>It may have been withdrawn, or the link may be wrong.</p><p><a class="pr-link" href="/projects/records/">See every published project <span aria-hidden="true">→</span></a></p></section></main>';
    render_footer();
    return;
}

/* One address for the record: send any other slug to it. */
$want = $r['url'];
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
if ($path !== '' && $path !== $want && !str_ends_with($path, '/record.php')) { header('Location: ' . $want, true, 301); return; }

$date = static function (string $d): string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return '';
    $t = strtotime($d);
    return $t ? date('j F Y', $t) : '';
};
$i = $r['initiative_info'];
$c = $r['counts'];
$span = PublicProjects::wholeYear((string) $r['starts_on'], (string) $r['ends_on'])
    ?: trim($date($r['starts_on']) . ($r['ends_on'] !== '' && $r['ends_on'] !== $r['starts_on'] ? ' to ' . $date($r['ends_on']) : ($r['status'] === 'active' ? ', ongoing' : '')), ', ');
/* Its own photo, else its expression's cover art; never a stock photo shared by every record (owner, 2026-12-19). */
$cover = $r['cover']['url'] ?? PublicProjects::art((string) $i['slug'], 1920);
/* No empty frame: a site picture that is not on this server is left out, and one that fails to load hides itself. */
$coverOk = $cover !== '' && (preg_match('~^https?://~', $cover) || is_file(AV_ROOT . parse_url($cover, PHP_URL_PATH)));
$abs = static fn(string $u): string => str_starts_with($u, 'http') ? $u : $S . $u;

$ld = ['@context' => 'https://schema.org', '@type' => 'Project', 'name' => $r['title'], 'description' => $r['summary'], 'url' => $S . $want,
    'parentOrganization' => ['@type' => 'NGO', 'name' => 'Afrovanguard', 'url' => $S . '/'],
    'image' => $abs($cover !== '' ? $cover : '/Images/career1.png')];
if ($r['location'] !== '') $ld['location'] = ['@type' => 'Place', 'name' => $r['location']];
if ($r['partners']) $ld['sponsor'] = array_map(static fn($p) => ['@type' => 'Organization', 'name' => $p['name']] + ($p['url'] !== '' ? ['url' => $p['url']] : []), $r['partners']);

render_head([
    'title' => $r['title'] . ' · ' . $i['name'] . ' · Afrovanguard',
    'desc' => mb_substr($r['summary'], 0, 155),
    'canonical' => $S . $want, 'css' => ['/assets/site/avcv.css', '/assets/site/avpj.css', '/assets/site/records.css'], 'body_class' => 'avpj avpj-d',
    'image' => $abs($cover !== '' ? $cover : '/Images/career1.png'), 'image_alt' => $r['cover']['caption'] ?? $r['title'],
    'jsonld' => [schema_org(), $ld, schema_breadcrumb([['name' => 'Home', 'url' => $S . '/'], ['name' => 'Expressions', 'url' => $S . '/expressions/'],
        ['name' => $i['name'], 'url' => $S . ($i['ext'] ? PublicProjects::directoryUrl(['expression' => (string) $i['slug']]) : $i['href'])], ['name' => $r['title']]])],
]);
render_nav('');
$stats = array_values(array_filter([
    ['n' => $c['reached'], 'l' => 'people came to its events'],
    ['n' => $c['events'], 'l' => $c['events'] === 1 ? 'event held' : 'events held'],
    ['n' => $c['partners'], 'l' => $c['partners'] === 1 ? 'partner worked with us' : 'partners worked with us'],
    ['n' => $r['people_total'], 'l' => $r['people_total'] === 1 ? 'person on the team' : 'people on the team'],
    ['n' => $c['reports'], 'l' => $c['reports'] === 1 ? 'report published' : 'reports published'],
], static fn($s) => $s['n'] > 0));
$ico = [
    'when' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 3v3M17 3v3M4 9h16M5 5h14a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Z"/></svg>',
    'where' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21Zm0-9a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z"/></svg>',
    'doc' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5Z"/><path d="M14 3v5h5M9 13h6M9 17h4"/></svg>',
];
/* An expression with its own site elsewhere has no page here: its projects in the directory instead. */
$initHref = $i['ext'] ? PublicProjects::directoryUrl(['expression' => (string) $i['slug']]) : $i['href'];
/* "More from": the expression's other published projects (ADR 0078). */
$more = [];
try { $more = PublicProjects::related($pdo, $id, (string) $i['slug'], 3); } catch (Throwable $t) { error_log('[projects] more: ' . $t->getMessage()); }
$mono = static function (string $name): string {
    $w = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: [], static fn($x) => $x !== '' && !in_array(strtolower($x), ['of', 'the', 'and', '&'], true)));
    return mb_strtoupper(mb_substr($w[0] ?? '?', 0, 1) . (isset($w[1]) ? mb_substr($w[1], 0, 1) : ''));
};
$paras = preg_split('/\n{2,}/', $r['summary']) ?: [];
$others = $r['people_total'] - count($r['people']);
/* A section only when it has something to show: named people, partners or documents. A bare head count is in the numbers. */
$whoSection = (bool) ($r['partners'] || $r['people'] || $r['documents']);
$jump = ['pr-what' => 'Overview'] + ($r['events'] ? ['pr-ev' => 'Events'] : []) + ($r['reports'] ? ['pr-rep' => 'Reports'] : [])
    + ($r['photos'] ? ['pr-ph' => 'Photographs'] : [])
    + ($whoSection ? ['pr-who' => 'Partners and team'] : [])
    + ($r['timeline'] ? ['pr-tl' => 'Timeline'] : []) + ['pr-more' => 'More projects'];
?>
<?php /* The same structure as an expression's page (projects/_detail.php, avpj.css; ADR 0079):
   full-width hero, a sticky "On this page" bar, an overview with the facts beside it, then one
   section per part of the record, full width. */ ?>
<main id="main" tabindex="-1" class="pr pr-x">
<header class="avpj-hero<?= $coverOk ? '' : ' pr-hero-bare' ?>">
<?php if (!$coverOk): ?>  <div class="avh-topo" data-avh-topo="dark" data-seed="5" aria-hidden="true"></div>
<?php endif; ?>
<?php if ($coverOk): ?>  <img class="avpj-hero-img" src="<?= $e($cover) ?>" alt="<?= $e($r['cover']['caption'] ?? '') ?>" decoding="async" fetchpriority="high" onerror="this.hidden=true">
<?php endif; ?>
  <div class="avpj-hero-shade" aria-hidden="true"></div>
  <div class="avpj-hero-in avh-pad">
    <div class="avpj-hero-copy">
      <nav class="avpj-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><li><a href="/">Home</a><span aria-hidden="true">›</span></li><li><a href="/expressions/">Expressions</a><span aria-hidden="true">›</span></li><li><a href="<?= $e($initHref) ?>"><?= $e($i['name']) ?></a><span aria-hidden="true">›</span></li><li><span aria-current="page" class="av-crumb-cut"><?= $e($r['title']) ?></span></li></ol></nav>
      <p class="avpj-hero-k"><span class="avpj-pill"><i class="avpj-dot pr-dot--<?= $e($r['status']) ?>" aria-hidden="true"></i><?= $e($r['status_label']) ?></span><span><?= $e($r['type_label']) ?> project</span></p>
      <h1><?= $e($r['title']) ?></h1>
      <p class="avpj-hero-d"><?= $e(implode(' · ', array_filter([$i['name'], $span, $r['location']]))) ?></p>
      <p class="pr-verified"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 4.5 6v5.5c0 4.6 3.2 8.4 7.5 9.5 4.3-1.1 7.5-4.9 7.5-9.5V6L12 3Z"/><path d="m8.8 12.2 2.2 2.2 4.4-4.6"/></svg>Checked by staff who are not on the project<?= $date($r['published']) !== '' ? ' · published ' . $e($date($r['published'])) : '' ?></p>
      <div class="avpj-btns">
        <button type="button" class="avpj-btn avpj-btn--gold" data-pr-print>Save this record as PDF</button>
<?php if (!empty($r['photos'])): ?>        <a class="avpj-btn avpj-btn--glass" href="<?= $e(Gallery::albumUrl(['key' => 'p' . $id, 'title' => $r['title']])) ?>">See the album</a>
<?php else: ?>        <a class="avpj-btn avpj-btn--glass" href="mailto:<?= $e($i['mail'] ?: 'info@afrovanguard.org.ng') ?>?subject=<?= rawurlencode('About the project: ' . $r['title']) ?>">Ask about this project</a>
<?php endif; ?>
      </div>
    </div>
  </div>
</header>

<nav class="avpj-jump" aria-label="On this page">
  <ul class="avh-pad">
<?php foreach ($jump as $href => $label): ?>    <li><a href="#<?= $e($href) ?>"><?= $e($label) ?></a></li>
<?php endforeach; ?>  </ul>
</nav>

<section class="avpj-sec avpj-about avh-pad" id="pr-what" aria-labelledby="pr-what-h">
  <div class="avpj-wrap avpj-about-in">
    <div class="avpj-about-main">
      <p class="avpj-eyebrow">Overview</p>
      <h2 class="avpj-h3" id="pr-what-h">What this project is</h2>
      <?= implode('', array_map(fn($p) => '<p class="pr-lede">' . $e($p) . '</p>', $paras)) ?>
<?php if ($stats): ?>
      <dl class="avpj-stats pr-stats-x" aria-label="At a glance">
<?php foreach ($stats as $s): ?>        <div><dt><?= $e($s['l']) ?></dt><dd class="av-num"><?= number_format($s['n']) ?></dd></div>
<?php endforeach; ?>      </dl>
<?php endif; ?>
    </div>
    <aside class="avpj-facts" aria-labelledby="pr-facts">
      <h2 class="av-sr" id="pr-facts">The record</h2>
      <dl>
        <div><dt>Expression</dt><dd><a href="<?= $e($initHref) ?>"><?= $e($i['name']) ?></a></dd></div>
<?php if ($span !== ''): ?>        <div><dt>When</dt><dd><?= $e($span) ?></dd></div>
<?php endif; if ($r['location'] !== ''): ?>        <div><dt>Where</dt><dd><?= $e($r['location']) ?></dd></div>
<?php endif; ?>
        <div><dt>Published</dt><dd><?= $e($date($r['published']) ?: 'In review') ?></dd></div>
        <div><dt>Updated</dt><dd><?= $e($date($r['updated'])) ?></dd></div>
      </dl>
      <div class="avpj-mail">
        <div>Ask about this project</div>
        <a href="mailto:<?= $e($i['mail'] ?: 'info@afrovanguard.org.ng') ?>?subject=<?= rawurlencode('About the project: ' . $r['title']) ?>"><?= $e($i['mail'] ?: 'info@afrovanguard.org.ng') ?></a>
      </div>
    </aside>
  </div>
</section>

<?php $head = static fn(string $id, string $eye, string $title, string $side = ''): string =>
    '<div class="avpj-head"><div><p class="avpj-eyebrow">' . $eye . '</p><h2 class="avpj-h3" id="' . $id . '-h">' . $title . '</h2></div>' . $side . '</div>'; ?>
<?php if ($r['events']): ?>
<section class="avpj-sec avh-pad" id="pr-ev" aria-labelledby="pr-ev-h">
  <div class="avpj-wrap">
    <?= $head('pr-ev', 'What happened', 'Events') ?>
    <ol class="pr-events pr-events-grid">
<?php foreach ($r['events'] as $ev): $t = preg_match('/^\d{4}-\d{2}-\d{2}$/', $ev['date']) ? strtotime($ev['date']) : false; ?>
      <li class="rv"><?php if ($t): ?><span class="pr-ev-day" aria-hidden="true"><b><?= date('j', $t) ?></b><span><?= date('M Y', $t) ?></span></span><?php else: ?><span class="pr-ev-day" aria-hidden="true"><b>·</b></span><?php endif; ?><div>
        <p class="pr-ev-when"><?= $e(implode(' · ', array_filter([$date($ev['date']), $ev['kind'] !== 'Other' ? $ev['kind'] : '', $ev['place']]))) ?></p>
        <h3><?= $e($ev['title']) ?></h3>
<?php if ($ev['summary'] !== ''): ?>        <p><?= $e($ev['summary']) ?></p>
<?php endif; if ($ev['attendance'] > 0): ?>        <p class="pr-ev-n"><b><?= number_format($ev['attendance']) ?></b> came</p>
<?php endif; ?>      </div></li>
<?php endforeach; ?>
    </ol>
  </div>
</section>
<?php endif; ?>

<?php if ($r['reports']): ?>
<section class="avpj-sec avh-pad" id="pr-rep" aria-labelledby="pr-rep-h">
  <div class="avpj-wrap">
    <?= $head('pr-rep', 'In the team’s words', 'Reports') ?>
<?php foreach ($r['reports'] as $k => $rep): ?>
    <details class="pr-report" id="report-<?= (int) $rep['id'] ?>"<?= $k === 0 ? ' open' : '' ?>>
      <summary><span class="pr-rep-ic" aria-hidden="true"><?= $ico['doc'] ?></span><span class="pr-rep-t"><?= $e($rep['title']) ?></span><span class="pr-rep-date">Published <?= $e($date($rep['date'])) ?></span></summary>
      <div class="pr-rep-body"><?= implode('', array_map(fn($p) => '<p>' . nl2br($e($p)) . '</p>', preg_split('/\n{2,}/', $rep['body']) ?: [])) ?></div>
    </details>
<?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php if ($r['photos']): ?>
<section class="avpj-sec avh-pad" id="pr-ph" aria-labelledby="pr-ph-h">
  <div class="avpj-wrap">
    <?= $head('pr-ph', 'Shown with consent', 'Photographs', '<a class="pr-link" href="' . $e(Gallery::albumUrl(['key' => 'p' . $id, 'title' => $r['title']])) . '">See them in the album <span aria-hidden="true">→</span></a>') ?>
    <ul class="pr-photos">
<?php foreach ($r['photos'] as $ph): ?>
      <li><figure><img src="<?= $e($ph['url']) ?>" alt="<?= $e($ph['caption'] !== '' ? $ph['caption'] : 'A photograph from ' . $r['title']) ?>" loading="lazy" decoding="async" /><?php if ($ph['caption'] !== ''): ?><figcaption><?= $e($ph['caption']) ?></figcaption><?php endif; ?></figure></li>
<?php endforeach; ?>
    </ul>
  </div>
</section>
<?php endif; ?>

<?php if ($whoSection): ?>
<section class="avpj-sec avh-pad" id="pr-who" aria-labelledby="pr-who-h">
  <div class="avpj-wrap">
    <?= $head('pr-who', 'Who was involved', 'Partners and team') ?>
    <div class="pr-who">
<?php if ($r['partners']): ?>
      <div class="pr-card" id="pr-pa-box"><h3 id="pr-pa">Who worked with us</h3>
        <ul class="pr-partners">
<?php /* Those who gave something specific first, then the rest; each group in the order added. */
$pas = $r['partners']; usort($pas, static fn($a, $b) => ($a['contribution'] === '') <=> ($b['contribution'] === ''));
foreach ($pas as $pa): ?>
          <li><?php if (($pa['logo'] ?? '') !== ''): ?><img class="pc-logo" src="<?= $e($pa['logo']) ?>" alt="" width="40" height="40" loading="lazy" decoding="async"><?php else: ?><span class="pc-mono" aria-hidden="true"><?= $e($mono($pa['name'])) ?></span><?php endif; ?><div><b><?php if ($pa['url'] !== ''): ?><a href="<?= $e($pa['url']) ?>" rel="noopener nofollow" target="_blank"><?= $e($pa['name']) ?><span class="av-sr"> (opens in a new tab)</span></a><?php else: echo $e($pa['name']); endif; ?></b><?php if ($pa['kind'] !== ''): ?> <span><?= $e($pa['kind']) ?></span><?php endif; ?><?php if ($pa['contribution'] !== ''): ?><p><?= $e($pa['contribution']) ?></p><?php endif; ?></div></li>
<?php endforeach; ?>
        </ul>
      </div>
<?php endif; ?>
<?php if ($r['people'] || $others > 0): ?>
      <div class="pr-card"><h3 id="pr-pe">The team</h3>
<?php if ($r['people']): ?>
        <ul class="pr-people">
<?php foreach ($r['people'] as $pp): ?>          <li><i aria-hidden="true"><?= $e($mono($pp['name'])) ?></i><div><a href="<?= $e($pp['url']) ?>"><?= $e($pp['name']) ?></a> <span><?= $e($pp['role']) ?></span></div></li>
<?php endforeach; ?>        </ul>
<?php endif; ?>
<?php if ($others > 0): ?>
        <p class="pr-note"><?= $r['people'] ? 'And ' . $others . ' more' : $others . ($others === 1 ? ' person' : ' people') ?> without a public People page, so not named here.</p>
<?php endif; ?>
      </div>
<?php endif; ?>
<?php if ($r['documents']): ?>
      <div class="pr-card"><h3 id="pr-doc">Documents</h3>
        <ul class="pr-docs">
<?php foreach ($r['documents'] as $d): ?>          <li><a href="<?= $e($d['url']) ?>" rel="noopener" target="_blank"><?= $e($d['title']) ?><span class="av-sr"> (opens in a new tab)</span></a> <span><?= $e($d['kind']) ?></span></li>
<?php endforeach; ?>        </ul>
      </div>
<?php endif; ?>
    </div>
  </div>
</section>
<?php endif; ?>

<?php if ($r['timeline']): ?>
<section class="avpj-sec avh-pad" id="pr-tl" aria-labelledby="pr-tl-h">
  <div class="avpj-wrap">
    <?= $head('pr-tl', 'Every step, dated', 'Timeline') ?>
    <ol class="pr-tl">
<?php foreach (array_slice($r['timeline'], 0, 30) as $t): ?>      <li class="pr-tl--<?= $e($t['kind']) ?>"><time datetime="<?= $e($t['date']) ?>"><?= $e($date($t['date'])) ?></time> <?= $e($t['text']) ?></li>
<?php endforeach; ?>    </ol>
  </div>
</section>
<?php endif; ?>

<footer class="pr-account" id="pr-acc-sec" aria-labelledby="pr-acc">
  <div class="pr-account-in">
    <div><p class="pr-eye">Accountability</p><h2 id="pr-acc">How this record is kept</h2></div>
    <ul>
      <li><b>Opened by the team</b>on <?= $e($date($r['opened'])) ?>, under <?= $e($i['name']) ?>.</li>
      <li><b>Reviewed before it went public</b>Published on <?= $e($date($r['published']) ?: 'review') ?> by a member of staff who is not on the project.</li>
      <li><b>Nothing edited out</b><?= number_format($r['changes']) ?> change<?= $r['changes'] === 1 ? '' : 's' ?> to this project <?= $r['changes'] === 1 ? 'is' : 'are' ?> kept in our audit trail.</li>
      <li><b>Consent first</b>People are named only when they have a public People page. Everyone recognisable in a photograph agreed to it, and a parent or guardian for any child.</li>
    </ul>
    <p class="pr-actions">
      <button type="button" class="pr-btn" data-pr-print>Save this record as PDF</button>
      <a class="pr-link" href="/projects/partners/">Partner with <?= $e($i['name']) ?> <span aria-hidden="true">→</span></a>
      <a class="pr-link" href="mailto:<?= $e($i['mail'] ?: 'info@afrovanguard.org.ng') ?>?subject=<?= rawurlencode('About the project: ' . $r['title']) ?>">Ask about this project <span aria-hidden="true">→</span></a>
    </p>
  </div>
</footer>

<section class="avpj-sec avh-pad pr-more-x" id="pr-more" aria-labelledby="pr-more-h">
  <div class="avpj-wrap">
<?php if ($more): ?>
    <?= $head('pr-more', 'More from ' . $e($i['name']), 'Other projects under ' . $e($i['name']), '<a class="pr-link" href="' . $e(PublicProjects::directoryUrl(['expression' => (string) $i['slug']])) . '">See all ' . $e($i['name']) . ' projects <span aria-hidden="true">→</span></a>') ?>
    <ul class="rc-list rc-list--grid">
<?php foreach ($more as $mi => $mc) echo avpj_record_card($mc, $mi, (string) $i['img']); ?>
    </ul>
<?php else: ?>
    <p class="pr-more-none"><a class="pr-link" href="/projects/records/">See every project on the record <span aria-hidden="true">→</span></a></p>
<?php endif; ?>
    <div class="pr-next">
      <div><h2 class="avpj-h3" id="pr-next-h">Be part of the next one</h2>
        <p><?= $e($i['name']) ?> runs projects like this through the year. Join in, or help fund the next.</p></div>
      <div class="pr-next-btns">
        <a class="avpj-btn avpj-btn--gold" href="<?= $e($initHref) ?>">See <?= $e($i['name']) ?></a>
        <a class="avpj-btn pr-btn-line" href="/donate.html">Fund this work</a>
      </div>
    </div>
  </div>
</section>
</main>
<script src="<?= $e(av_asset('/assets/site/records.js')) ?>" defer></script>
<?php render_footer(); ?>
