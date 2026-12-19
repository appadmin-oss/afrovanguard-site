<?php
/**
 * projects/_records.php — every published project in one place (ADR 0078).
 *
 *   /projects/records/            all of them, with filters in the address:
 *                                 ?expression=<slug|across>&year=2026&status=completed&q=…&sort=old&page=2
 *   /projects/across/             the same list, fixed to "Across Afrovanguard" (work for the
 *                                 organisation as a whole), with its own heading: that bucket
 *                                 had no page before, so its records appeared nowhere.
 *
 * Rendered on the server: every view is a link that can be bookmarked, shared and indexed, and
 * it works with JavaScript off. The filters are plain links and one small GET form; the counts
 * beside each choice come from PublicProjects::directory, so an empty choice says so.
 *
 * Each page is   <?php $RECORDS_ACROSS = false; require dirname(__DIR__) . '/_records.php';
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once AV_ROOT . '/lib/avpj.php';

$across = !empty($RECORDS_ACROSS);
$S = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$pdo = Database::pdo();
$inits = PublicProjects::initiatives();

$f = PublicProjects::filters($_GET);
if ($across) $f['expression'] = 'org';
$d = ['cards' => [], 'total' => 0, 'page' => 1, 'pages' => 1, 'facets' => ['expression' => [], 'year' => [], 'status' => []]];
try { $d = PublicProjects::directory($pdo, $f); } catch (Throwable $t) { error_log('[projects] directory: ' . $t->getMessage()); }
$f['page'] = $d['page'];

/* A link to this view with one filter changed (and back to page 1). */
$base = $across ? '/projects/across/' : '/projects/records/';
$link = static function (array $change) use ($f, $across, $base): string {
    $g = array_merge($f, ['page' => 1], $change);
    if ($across) { $g['expression'] = ''; $u = PublicProjects::directoryUrl($g); return $base . (str_contains($u, '?') ? substr($u, strpos($u, '?')) : ''); }
    return PublicProjects::directoryUrl($g);
};
$filtered = $f['year'] !== '' || $f['status'] !== '' || $f['q'] !== '' || (!$across && $f['expression'] !== '');
$here = $f['expression'] !== '' ? $inits[$f['expression']] : null;

$title = $across ? 'Across Afrovanguard' : ($here ? $here['name'] . ' projects' : 'Projects');
$lead = $across
    ? (string) $inits['org']['d'] . ' Each keeps a public record of its events, partners, reports and photographs, published after review.'
    : 'Every project Afrovanguard has put on the public record, under all seven expressions and across the organisation. Each record was checked by a member of staff who is not on the project.';
$canonical = $S . ($across ? '/projects/across/' : PublicProjects::directoryUrl(['expression' => $f['expression']]));
$noindex = $f['q'] !== '' || $f['year'] !== '' || $f['status'] !== '' || $f['page'] > 1 || $f['sort'] === 'old';

$crumbs = [['Home', '/'], ['Expressions', '/expressions/']];
if ($across) $crumbs[] = ['Across Afrovanguard', ''];
elseif ($here) { $crumbs[] = ['Projects', '/projects/records/']; $crumbs[] = [$here['name'], '']; }
else $crumbs[] = ['Projects', ''];

render_head([
    'title' => $title . ($d['page'] > 1 ? ' (page ' . $d['page'] . ')' : '') . ' · Afrovanguard',
    'desc' => mb_substr($lead, 0, 155),
    'canonical' => $canonical,
    'css' => ['/assets/site/pagehero.css', '/assets/site/records.css'],
] + ($noindex ? ['robots' => 'noindex, follow'] : []) + [
    'jsonld' => [schema_org(), schema_breadcrumb(array_map(static fn($c) => ['name' => $c[0]] + ($c[1] !== '' ? ['url' => $S . $c[1]] : []), $crumbs))],
]);
render_nav('');

$statusWord = ['active' => 'Under way', 'completed' => 'Completed'];
$sumParts = [];
if ($here && !$across) $sumParts[] = 'under ' . $here['name'];
if ($f['status'] !== '') $sumParts[] = mb_strtolower($statusWord[$f['status']]);
if ($f['year'] !== '') $sumParts[] = 'from ' . $f['year'];
if ($f['q'] !== '') $sumParts[] = 'matching “' . $f['q'] . '”';
$countLine = number_format($d['total']) . ' ' . ($d['total'] === 1 ? 'project' : 'projects') . ($sumParts ? ' ' . implode(', ', $sumParts) : '');
?>
<main id="main" tabindex="-1" class="pr pd">
  <header class="ph pd-ph">
    <div class="avh-topo" data-avh-topo="light" data-seed="5" aria-hidden="true"></div>
    <div class="ph-wrap">
      <nav class="ph-crumbs" aria-label="Breadcrumb"><ol class="av-crumbs"><?php foreach ($crumbs as $ci => [$cn, $cu]): ?><li><?php if ($cu !== ''): ?><a href="<?= $e($cu) ?>"><?= $e($cn) ?></a><span aria-hidden="true">›</span><?php else: ?><span aria-current="page"><?= $e($cn) ?></span><?php endif; ?></li><?php endforeach; ?></ol></nav>
      <h1><?= $e($title) ?></h1>
      <p class="pd-lead"><?= $e($lead) ?></p>
    </div>
  </header>

  <section class="pd-body" aria-labelledby="pd-count">
    <div class="pd-in">
<?php if (!$across): /* The expressions as one row of links; a choice with nothing under it is not a link. */ ?>
      <nav class="pd-chips" aria-label="Filter by expression">
        <a href="<?= $e($link(['expression' => ''])) ?>"<?= $f['expression'] === '' ? ' aria-current="true"' : '' ?>>All</a>
<?php foreach ($inits as $slug => $in): $n = (int) ($d['facets']['expression'][$slug] ?? 0); $on = $f['expression'] === $slug; ?>
<?php if ($n > 0 || $on): ?>        <a href="<?= $e($link(['expression' => $slug])) ?>"<?= $on ? ' aria-current="true"' : '' ?>><?= $e($in['abbr'] === 'Afrovanguard' ? 'Across Afrovanguard' : $in['name']) ?> <span class="av-num"><?= $n ?></span></a>
<?php endif; endforeach; ?>
      </nav>
<?php endif; ?>
      <form class="pd-form" method="get" action="<?= $e($base) ?>" role="search" aria-label="Find a project">
<?php if (!$across && $f['expression'] !== ''): ?>        <input type="hidden" name="expression" value="<?= $e(PublicProjects::publicSlug($f['expression'])) ?>">
<?php endif; ?>
        <label class="pd-q"><span>Search</span><input type="search" name="q" value="<?= $e($f['q']) ?>" placeholder="A title, a place" maxlength="80"></label>
        <label><span>Year</span><select name="year"><option value="">Any year</option><?php foreach ($d['facets']['year'] as $y => $n): ?><option value="<?= $e((string) $y) ?>"<?= (string) $y === $f['year'] ? ' selected' : '' ?>><?= $e((string) $y) ?> (<?= (int) $n ?>)</option><?php endforeach; ?><?php if ($f['year'] !== '' && !isset($d['facets']['year'][$f['year']])): ?><option value="<?= $e($f['year']) ?>" selected><?= $e($f['year']) ?> (0)</option><?php endif; ?></select></label>
        <label><span>Status</span><select name="status"><option value="">Any status</option><?php foreach ($statusWord as $sk => $sl): ?><option value="<?= $sk ?>"<?= $sk === $f['status'] ? ' selected' : '' ?>><?= $e($sl) ?> (<?= (int) ($d['facets']['status'][$sk] ?? 0) ?>)</option><?php endforeach; ?></select></label>
        <button type="submit" class="pr-btn">Show projects</button>
      </form>

      <div class="pd-bar">
        <p id="pd-count" class="pd-count" role="status"><?= $e($countLine) ?></p>
        <p class="pd-tools">
<?php if ($filtered): ?>          <a href="<?= $e($across ? $base : '/projects/records/') ?>">Clear filters</a>
<?php endif; ?>
<?php if ($d['total'] > 1): ?>          <span class="pd-sort">Sort: <?php if ($f['sort'] === 'new'): ?><b>Newest</b> · <a href="<?= $e($link(['sort' => 'old'])) ?>">Oldest</a><?php else: ?><a href="<?= $e($link(['sort' => 'new'])) ?>">Newest</a> · <b>Oldest</b><?php endif; ?></span>
<?php endif; ?>
        </p>
      </div>

<?php if ($d['cards']): ?>
      <ul class="rc-list rc-list--grid">
<?php foreach ($d['cards'] as $ci => $card) echo avpj_record_card($card, $ci, (string) ($inits[$card['initiative']['slug']]['img'] ?? ''), 'h2'); ?>
      </ul>
<?php if ($d['pages'] > 1): ?>
      <nav class="pd-pages" aria-label="Pages">
<?php if ($d['page'] > 1): ?>        <a rel="prev" href="<?= $e($link(['page' => $d['page'] - 1])) ?>">← Previous</a>
<?php endif; ?>
        <span>Page <?= (int) $d['page'] ?> of <?= (int) $d['pages'] ?></span>
<?php if ($d['page'] < $d['pages']): ?>        <a rel="next" href="<?= $e($link(['page' => $d['page'] + 1])) ?>">Next →</a>
<?php endif; ?>
      </nav>
<?php endif; ?>
<?php else: ?>
      <div class="rc-empty">
        <div class="rc-empty-mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5Z"/><path d="M14 3v5h5M9 13l2 2 4-4"/></svg></div>
        <div><h2><?= $filtered ? 'No project matches these filters' : 'The first records are in review' ?></h2>
          <p><?= $filtered ? 'Try another year or status, or clear the filters.' : 'A record goes up here once a member of staff who is not on the project has checked it.' ?></p>
          <div class="pl-actions"><?php if ($filtered): ?><a class="pr-btn" href="<?= $e($base) ?>">Clear filters</a><?php endif; ?><a class="pr-link" href="/projects/partners/">Read our record for partners <span aria-hidden="true">→</span></a></div></div>
      </div>
<?php endif; ?>

      <p class="pd-foot"><?php if ($across): ?><a class="pr-link" href="/projects/records/">Every project, all expressions <span aria-hidden="true">→</span></a> <?php endif; ?><a class="pr-link" href="/expressions/#accountability">How a record is kept <span aria-hidden="true">→</span></a></p>
    </div>
  </section>
</main>
<script src="<?= $e(av_asset('/assets/site/records.js')) ?>" defer></script>
<?php render_footer(); ?>
