<?php
/**
 * testimonials/index.php — every published testimony to Afrovanguard and every featured one
 * about our people, with Google's rating and reviews, and the form to write one (ADR 0040).
 * Rendered on the server, so it reads without script; the form needs script to send.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once AV_ROOT . '/lib/people.php';
require_once AV_ROOT . '/partials/testimony-form.php';

$S = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
$items = Testimonials::wall(60);
$g = GoogleReviews::configured() ? GoogleReviews::fetch() : ['ok' => false];
$pics = Testimonials::pictures();
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

render_head([
    'title' => 'In their own words · Afrovanguard',
    'desc' => 'What parents, learners, volunteers and partners say about Afrovanguard and our people, and how to add your own testimony.',
    'canonical' => $S . '/testimonials/', 'css' => ['/assets/site/testimonials.css'],
    'jsonld' => [schema_org(), schema_breadcrumb([['name' => 'Home', 'url' => $S . '/'], ['name' => 'Testimonies']])],
]);
render_nav('');
?>
<main id="main" tabindex="-1">
  <section class="tm-sec" aria-labelledby="tm-h">
    <div class="tm-head">
      <div class="avh-eyebrow">Testimonies</div>
      <h1 class="avh-h2" id="tm-h">In their own words</h1>
      <p>Parents, learners, volunteers and partners on what Afrovanguard and our people have done with them. Every testimony is read before it goes up.</p>
      <div class="tm-actions"><a class="tm-btn" href="#write">Write a testimony</a></div>
    </div>
    <ul class="tm-wall tm-wall--wide">
<?php if (!empty($g['ok']) && $g['count'] > 0): ?>
      <li><div class="tm-google"><span class="tm-google-n"><?= $e(number_format((float) $g['rating'], 1)) ?></span>
        <span class="tm-stars-show" role="img" aria-label="<?= (int) round($g['rating']) ?> out of 5 stars"><?= str_repeat('★', (int) round($g['rating'])) ?></span>
        <p>from <?= (int) $g['count'] ?> review<?= $g['count'] === 1 ? '' : 's' ?> on Google</p>
<?php if ($g['url'] !== ''): ?>        <a href="<?= $e($g['url']) ?>" target="_blank" rel="noopener">Read them on Google →</a>
<?php endif; ?>      </div></li>
<?php foreach ($g['reviews'] as $gr): ?>
      <li><article class="tm-card"><div class="tm-card-in">
<?php if ($gr['rating'] > 0): ?>        <span class="tm-stars-show" role="img" aria-label="<?= (int) $gr['rating'] ?> out of 5 stars"><?= str_repeat('★', (int) $gr['rating']) ?><?php if ($gr['rating'] < 5): ?><span class="tm-off"><?= str_repeat('★', 5 - (int) $gr['rating']) ?></span><?php endif; ?></span>
<?php endif; if ($gr['body'] !== ''): ?>        <blockquote class="tm-quote"><?= implode('', array_map(fn($p) => '<p>' . $e($p) . '</p>', preg_split('/\n{2,}/', $gr['body']) ?: [])) ?></blockquote>
<?php endif; ?>        <p class="tm-who"><span class="tm-ini" aria-hidden="true"><?php if ($gr['photo'] !== ''): ?><img src="<?= $e($gr['photo']) ?>" alt="" loading="lazy" referrerpolicy="no-referrer" /><?php else: echo $e(mb_strtoupper(mb_substr($gr['name'], 0, 1))); endif; ?></span><span><b><?= $e($gr['name']) ?></b><?= $gr['when'] !== '' ? 'Reviewed ' . $e($gr['when']) : '' ?></span></p>
        <p class="tm-src">Review on Google<?php if ($gr['author_url'] !== ''): ?> · <a href="<?= $e($gr['author_url']) ?>" target="_blank" rel="noopener nofollow">See <?= $e($gr['name']) ?> on Google</a><?php endif; ?></p>
      </div></article></li>
<?php endforeach; endif; ?>
<?php
/* Words first, a picture after every three. */
$n = 0; $p = 0;
foreach ($items as $t) {
    echo av_testimony_cards([$t]);
    if (++$n % 3 === 0 && isset($pics[$p])) { $pic = $pics[$p++]; ?>
      <li><figure class="tm-pic"><img src="<?= $e($pic['url']) ?>" alt="<?= $e($pic['alt'] !== '' ? $pic['alt'] : 'Afrovanguard at work') ?>" loading="lazy" decoding="async" /><?php if ($pic['caption'] !== ''): ?><figcaption><?= $e($pic['caption']) ?></figcaption><?php endif; ?></figure></li>
<?php }
}
?>
      <li><div class="tm-invite">
        <h3>Add your words</h3>
        <p><?= $items ? 'Tell us what Afrovanguard did with you and what changed. A few honest sentences are enough.' : 'Nobody has written one here yet. Yours can be the first.' ?></p>
        <a class="tm-link" href="#write">Write a testimony <span aria-hidden="true">→</span></a>
      </div></li>
    </ul>
  </section>
  <section class="tm-sec tm-sec--form" id="write" aria-labelledby="tm-w-h">
    <div class="tm-formwrap">
      <h2 class="tm-form-h" id="tm-w-h">Write a testimony about Afrovanguard</h2>
      <p class="tm-hint">To write about one of our people, open their page on <a href="/people/">Our people</a>.</p>
      <?= av_testimony_form('org', 0, 'Afrovanguard', 'tmo') ?>
      <noscript><p class="tm-empty">Sending a testimony needs JavaScript. You can also write to us on the <a href="/contact.html">contact page</a>.</p></noscript>
    </div>
  </section>
</main>
<script src="<?= $e(av_asset('/assets/site/avshield.js')) ?>" defer></script>
<script src="<?= $e(av_asset('/assets/site/testimonials.js')) ?>" defer></script>
<?php render_footer(); ?>
