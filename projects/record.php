<?php
/**
 * projects/record.php — one project's public record (ADR 0042): /projects/record/<id>-<slug>/
 *
 * Only a project its lead asked to publish and a member of staff (not on the project) agreed
 * to. What it shows: where the project sits (initiative), what it did (events, reports), who
 * worked with us (partners), the photographs and documents its lead chose to show with
 * consent, the people (adults with a public page by name; everyone else counted) and a
 * timeline. The footer says how the record is kept, so anyone can hold us to it.
 * Printable: "Save this record as PDF" prints a clean copy.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

$S = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$id = (int) ($_GET['id'] ?? 0);
$pdo = Database::pdo();
$r = $id > 0 ? PublicProjects::record($pdo, $id) : null;

if (!$r) {
    if (!headers_sent()) http_response_code(404);
    render_head(['title' => 'Project record not found · Afrovanguard', 'desc' => 'This project record is not published.', 'robots' => 'noindex', 'css' => ['/assets/site/records.css']]);
    render_nav('');
    echo '<main id="main" tabindex="-1" class="pr"><section class="pr-missing"><h1 class="pr-h1">This record is not published</h1><p>It may have been withdrawn, or the link may be wrong.</p><p><a class="pr-link" href="/projects/">See every published project <span aria-hidden="true">→</span></a></p></section></main>';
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
$span = trim($date($r['starts_on']) . ($r['ends_on'] !== '' ? ' to ' . $date($r['ends_on']) : ($r['status'] === 'active' ? ', ongoing' : '')), ', ');
$cover = $r['cover']['url'] ?? ($i['img'] ?: '/Images/career1.png');
$abs = static fn(string $u): string => str_starts_with($u, 'http') ? $u : $S . $u;

$ld = ['@context' => 'https://schema.org', '@type' => 'Project', 'name' => $r['title'], 'description' => $r['summary'], 'url' => $S . $want,
    'parentOrganization' => ['@type' => 'NGO', 'name' => 'Afrovanguard', 'url' => $S . '/'],
    'image' => $abs($cover)];
if ($r['location'] !== '') $ld['location'] = ['@type' => 'Place', 'name' => $r['location']];
if ($r['partners']) $ld['sponsor'] = array_map(static fn($p) => ['@type' => 'Organization', 'name' => $p['name']] + ($p['url'] !== '' ? ['url' => $p['url']] : []), $r['partners']);

render_head([
    'title' => $r['title'] . ' · ' . $i['name'] . ' · Afrovanguard',
    'desc' => mb_substr($r['summary'], 0, 155),
    'canonical' => $S . $want, 'css' => ['/assets/site/records.css'],
    'image' => $abs($cover), 'image_alt' => $r['cover']['caption'] ?? $r['title'],
    'jsonld' => [schema_org(), $ld, schema_breadcrumb([['name' => 'Home', 'url' => $S . '/'], ['name' => 'Projects', 'url' => $S . '/projects/'],
        ['name' => $i['name'], 'url' => $S . ($i['ext'] ? '/projects/' : $i['href'])], ['name' => $r['title']]])],
]);
render_nav('');
$stats = array_filter([
    ['n' => $c['events'], 'l' => $c['events'] === 1 ? 'event held' : 'events held'],
    ['n' => $c['reached'], 'l' => 'people came to them'],
    ['n' => $r['people_total'], 'l' => $r['people_total'] === 1 ? 'person on the team' : 'people on the team'],
    ['n' => $c['partners'], 'l' => $c['partners'] === 1 ? 'partner' : 'partners'],
    ['n' => $c['reports'], 'l' => $c['reports'] === 1 ? 'report published' : 'reports published'],
], static fn($s) => $s['n'] > 0);
?>
<main id="main" tabindex="-1" class="pr">
  <header class="pr-hero">
    <div class="pr-hero-pic"><img src="<?= $e($cover) ?>" alt="" decoding="async" /></div>
    <div class="pr-hero-in">
      <nav class="pr-crumbs" aria-label="Where this project sits"><a href="/projects/">Projects</a> <span aria-hidden="true">/</span> <a href="<?= $e($i['ext'] ? '/projects/#' . $i['slug'] : $i['href']) ?>"><?= $e($i['name']) ?></a></nav>
      <h1 class="pr-h1"><?= $e($r['title']) ?></h1>
      <p class="pr-meta"><span class="pr-status pr-status--<?= $e($r['status']) ?>"><?= $e($r['status_label']) ?></span><?php if ($span !== ''): ?> <span><?= $e($span) ?></span><?php endif; ?><?php if ($r['location'] !== ''): ?> <span><?= $e($r['location']) ?></span><?php endif; ?></p>
    </div>
  </header>

<?php if ($stats): ?>
  <section class="pr-stats" aria-label="At a glance">
    <dl>
<?php foreach ($stats as $s): ?>      <div><dt><?= $e($s['l']) ?></dt><dd><?= number_format($s['n']) ?></dd></div>
<?php endforeach; ?>    </dl>
  </section>
<?php endif; ?>

  <div class="pr-body">
    <article class="pr-main">
      <section class="pr-sec" aria-labelledby="pr-what">
        <h2 id="pr-what">What this project is</h2>
        <?= implode('', array_map(fn($p) => '<p class="pr-lede">' . $e($p) . '</p>', preg_split('/\n{2,}/', $r['summary']) ?: [])) ?>
      </section>

<?php if ($r['events']): ?>
      <section class="pr-sec" aria-labelledby="pr-ev">
        <h2 id="pr-ev">Events</h2>
        <ol class="pr-events">
<?php foreach ($r['events'] as $ev): ?>
          <li><p class="pr-ev-when"><?= $e(implode(' · ', array_filter([$date($ev['date']), $ev['kind'], $ev['place']]))) ?></p>
            <h3><?= $e($ev['title']) ?></h3>
<?php if ($ev['summary'] !== ''): ?>            <p><?= $e($ev['summary']) ?></p>
<?php endif; if ($ev['attendance'] > 0): ?>            <p class="pr-ev-n"><?= number_format($ev['attendance']) ?> came</p>
<?php endif; ?>          </li>
<?php endforeach; ?>
        </ol>
      </section>
<?php endif; ?>

<?php if ($r['reports']): ?>
      <section class="pr-sec" aria-labelledby="pr-rep">
        <h2 id="pr-rep">Reports</h2>
<?php foreach ($r['reports'] as $rep): ?>
        <details class="pr-report" id="report-<?= (int) $rep['id'] ?>">
          <summary><span class="pr-rep-date"><?= $e($date($rep['date'])) ?></span> <span class="pr-rep-t"><?= $e($rep['title']) ?></span></summary>
          <div class="pr-rep-body"><?= implode('', array_map(fn($p) => '<p>' . nl2br($e($p)) . '</p>', preg_split('/\n{2,}/', $rep['body']) ?: [])) ?></div>
        </details>
<?php endforeach; ?>
      </section>
<?php endif; ?>

<?php if ($r['photos']): ?>
      <section class="pr-sec" aria-labelledby="pr-ph">
        <h2 id="pr-ph">Photographs</h2>
        <ul class="pr-photos">
<?php foreach ($r['photos'] as $ph): ?>
          <li><figure><img src="<?= $e($ph['url']) ?>" alt="<?= $e($ph['caption'] !== '' ? $ph['caption'] : 'A photograph from ' . $r['title']) ?>" loading="lazy" decoding="async" /><?php if ($ph['caption'] !== ''): ?><figcaption><?= $e($ph['caption']) ?></figcaption><?php endif; ?></figure></li>
<?php endforeach; ?>
        </ul>
        <p class="pr-note"><a class="pr-link" href="/gallery/#p<?= (int) $r['id'] ?>">See them in the gallery <span aria-hidden="true">→</span></a></p>
      </section>
<?php endif; ?>
    </article>

    <aside class="pr-side">
<?php if ($r['partners']): ?>
      <section class="pr-card" aria-labelledby="pr-pa">
        <h2 id="pr-pa">Who worked with us</h2>
        <ul class="pr-partners">
<?php foreach ($r['partners'] as $pa): ?>
          <li><b><?php if ($pa['url'] !== ''): ?><a href="<?= $e($pa['url']) ?>" rel="noopener nofollow" target="_blank"><?= $e($pa['name']) ?></a><?php else: echo $e($pa['name']); endif; ?></b><?php if ($pa['kind'] !== ''): ?> <span><?= $e($pa['kind']) ?></span><?php endif; ?><?php if ($pa['contribution'] !== ''): ?><p><?= $e($pa['contribution']) ?></p><?php endif; ?></li>
<?php endforeach; ?>
        </ul>
      </section>
<?php endif; ?>

      <section class="pr-card" aria-labelledby="pr-pe">
        <h2 id="pr-pe">The team</h2>
<?php if ($r['people']): ?>
        <ul class="pr-people">
<?php foreach ($r['people'] as $pp): ?>          <li><a href="<?= $e($pp['url']) ?>"><?= $e($pp['name']) ?></a> <span><?= $e($pp['role']) ?></span></li>
<?php endforeach; ?>        </ul>
<?php endif; ?>
<?php $others = $r['people_total'] - count($r['people']); if ($others > 0): ?>
        <p class="pr-note"><?= $r['people'] ? 'And ' . $others . ' more' : $others . ($others === 1 ? ' person' : ' people') ?> <?= $others === 1 ? 'who keeps their name off public pages, or is under 18.' : 'who keep their names off public pages, or are under 18.' ?></p>
<?php endif; ?>
      </section>

<?php if ($r['documents']): ?>
      <section class="pr-card" aria-labelledby="pr-doc">
        <h2 id="pr-doc">Documents</h2>
        <ul class="pr-docs">
<?php foreach ($r['documents'] as $d): ?>          <li><a href="<?= $e($d['url']) ?>" rel="noopener" target="_blank"><?= $e($d['title']) ?></a> <span><?= $e($d['kind']) ?></span></li>
<?php endforeach; ?>        </ul>
      </section>
<?php endif; ?>

<?php if ($r['timeline']): ?>
      <section class="pr-card" aria-labelledby="pr-tl">
        <h2 id="pr-tl">Timeline</h2>
        <ol class="pr-timeline">
<?php foreach (array_slice($r['timeline'], 0, 30) as $t): ?>          <li class="pr-tl--<?= $e($t['kind']) ?>"><time datetime="<?= $e($t['date']) ?>"><?= $e($date($t['date'])) ?></time> <?= $e($t['text']) ?></li>
<?php endforeach; ?>        </ol>
      </section>
<?php endif; ?>
    </aside>
  </div>

  <footer class="pr-account" aria-labelledby="pr-acc">
    <div class="pr-account-in">
      <h2 id="pr-acc">How this record is kept</h2>
      <ul>
        <li>Opened by the project team on <?= $e($date($r['opened'])) ?>.</li>
        <li>Published on <?= $e($date($r['published']) ?: 'review') ?> after review by a member of staff who is not on the project.</li>
        <li><?= number_format($r['changes']) ?> change<?= $r['changes'] === 1 ? '' : 's' ?> to this project are kept in our audit trail. Nothing is edited out of it.</li>
        <li>Photographs of people are shown only with their consent, and of children only with a parent's. Nobody under 18 is named.</li>
        <li>Last updated <?= $e($date($r['updated'])) ?>.</li>
      </ul>
      <p class="pr-actions">
        <button type="button" class="pr-btn" data-pr-print>Save this record as PDF</button>
        <a class="pr-link" href="/projects/partners/">Partner with <?= $e($i['name']) ?> <span aria-hidden="true">→</span></a>
        <a class="pr-link" href="mailto:<?= $e($i['mail'] ?: 'info@afrovanguard.org.ng') ?>?subject=<?= rawurlencode('About the project: ' . $r['title']) ?>">Ask about this project <span aria-hidden="true">→</span></a>
      </p>
    </div>
  </footer>
</main>
<script>
/* Print: open every report first, so the PDF holds them all. */
document.querySelectorAll('[data-pr-print]').forEach(function (b) { b.addEventListener('click', function () { window.print(); }); });
addEventListener('beforeprint', function () { document.querySelectorAll('.pr details').forEach(function (d) { d.open = true; }); });
</script>
<?php render_footer(); ?>
