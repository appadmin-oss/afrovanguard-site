<?php
/**
 * people/impact.php — a member's impact record: /people/<id>-<slug>/impact/ (ADR 0026).
 *
 * One page a member can print, save as a PDF, or send with an application: who they
 * are at Afrovanguard and what they have done, each item with the link that proves it
 * (a project page, a certificate check, a Diary article). Read live from the record
 * (lib/PersonImpact.php), so it is always current and nobody has to write it.
 *
 * noindex: the profile is the page search engines should rank; this is its printable
 * twin. Not for anyone under 18, and not when the person has hidden their record:
 * both go back to the profile.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once AV_ROOT . '/lib/people.php';

$pdo = Database::pdo();
$pub = av_team_public_one($pdo, (int) ($_GET['id'] ?? 0));
if (($pub['status'] ?? '') !== 'ok') { http_response_code(404); require AV_ROOT . '/error.php'; exit; }
$m = $pub['member'];
$imp = PersonImpact::forMember($pdo, $m);
$profile = av_person_url($m);
if (!$imp['work']) { header('Location: ' . $profile, true, 302); exit; }

$first = $imp['first'];
$S = rtrim(SITE_URL, '/');
$today = gmdate('Y-m-d');
render_head([
    'title' => $m['name'] . ' — impact record · Afrovanguard',
    'desc'  => $m['name'] . '’s work with Afrovanguard, with a link to check each item.',
    'canonical' => $S . rtrim($profile, '/') . '/impact/', 'robots' => 'noindex, follow',
    'css' => ['/people/people.css', '/people/impact.css'],
]);
render_nav('people');
?>
<main id="main" tabindex="-1" class="imp">
  <article class="imp-doc" aria-labelledby="imp-h">
    <header class="imp-head">
      <p class="imp-org">Afrovanguard · Impact record</p>
      <h1 id="imp-h"><?= e($m['name']) ?></h1>
      <p class="imp-role"><?= e($imp['role']) ?><?= $imp['where'] !== '' && !str_contains($imp['role'], $imp['where']) ? ' · ' . e($imp['where']) : '' ?></p>
      <p class="imp-meta">As of <time datetime="<?= e($today) ?>"><?= e(date('j F Y')) ?></time> · read from Afrovanguard’s records · <a href="<?= e($profile) ?>"><?= e($S . $profile) ?></a></p>
    </header>
<?php if (trim($m['bio']) !== ''): ?>
    <section class="imp-sec" aria-labelledby="imp-about"><h2 id="imp-about">About</h2><div class="imp-bio"><?= nl2br(e($m['bio'])) ?></div></section>
<?php endif; ?>
    <section class="imp-sec" aria-labelledby="imp-what">
      <h2 id="imp-what">What <?= e($first) ?> has done</h2>
      <ul class="imp-list">
<?php foreach ($imp['statements'] as $st): ?>
        <li class="imp-i imp-i--<?= e($st['kind']) ?>"><span><?= e($st['text']) ?></span>
<?php if ($st['proof']): ?>          <span class="imp-proof"><?= implode(' · ', array_map(static fn($p) => '<a href="' . e($p['url']) . '">' . e($p['label']) . '</a><span class="imp-url"> (' . e(preg_match('~^https?://~', $p['url']) ? $p['url'] : $S . $p['url']) . ')</span>', $st['proof'])) ?></span>
<?php endif; ?>        </li>
<?php endforeach; ?>
      </ul>
    </section>
    <footer class="imp-foot">
      <p>Each item comes from Afrovanguard’s own records and changes as they do. Certificates can be checked at the links shown. Counts are of work finished on Afrovanguard’s tools.</p>
      <p class="imp-actions"><button class="ppl-btn" type="button" data-imp-print hidden>Print or save as PDF</button>
        <a class="ppl-btn ppl-btn--ghost" href="<?= e($profile) ?>">Back to <?= e($first) ?>’s profile</a></p>
    </footer>
  </article>
</main>
<script src="<?= e(av_asset('/people/impact.js')) ?>" defer></script>
<?php render_footer();
