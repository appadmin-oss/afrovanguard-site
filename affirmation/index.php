<?php
/**
 * affirmation/index.php?d=YYYY-MM-DD — a published day's Daily Alignment, for sharing
 * (lib/AffirmationCard.php). The link a member shares opens here; WhatsApp and X show
 * its words and card. Only what was already published to members; nothing about anyone.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$ed = AffirmationCard::published((string) ($_GET['d'] ?? ''));
if (!$ed) http_response_code(404);
$S = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';

render_head([
    'title' => $ed ? '“' . mb_strimwidth($ed['body'], 0, 90, '…') . '” · Daily Alignment' : 'Daily Alignment · Afrovanguard',
    'desc' => $ed ? $ed['body'] . ' I affirm. I act. I grow.' : 'The Daily Alignment: one declaration a day for Afrovanguard members.',
    'canonical' => $ed ? AffirmationCard::pageUrl($ed['day']) : $S . '/affirmation/',
    'image' => $ed ? AffirmationCard::imageUrl($ed['day']) : null,
    'image_alt' => $ed ? 'The Daily Alignment for ' . $ed['date_label'] . ': ' . $ed['body'] : null,
    'robots' => 'noindex, follow',
]);
render_nav('');
?>
<main id="main" tabindex="-1" style="max-width:760px;margin:0 auto;padding:56px 22px 72px">
<?php if ($ed): ?>
  <p class="avh-eyebrow">Daily Alignment · <?= $e($ed['date_label']) ?><?= $ed['theme'] !== '' ? ' · ' . $e($ed['theme']) : '' ?></p>
  <h1 class="avh-h2" style="font-size:clamp(1.8rem,4.5vw,2.8rem);line-height:1.25;margin:14px 0 22px">“<?= $e($ed['body']) ?>”</h1>
  <p style="font-weight:700;margin:0 0 28px">I affirm. I act. I grow.</p>
  <img src="<?= $e('/affirmation/card.php?d=' . rawurlencode($ed['day'])) ?>" alt="The same words as a picture to share" width="540" height="540" style="max-width:100%;height:auto;border-radius:14px;box-shadow:0 8px 28px rgba(20,23,28,.12)" loading="lazy" decoding="async">
  <p style="margin:28px 0 0">Every morning, Afrovanguard members start the day with one declaration, a question to reflect on and one thing to do. <a href="/login/">Sign in to your portal</a> for today's, or <a href="https://cacentre.afrovanguard.org.ng/volunteer" target="_blank" rel="noopener">volunteer with us</a>.</p>
<?php else: ?>
  <h1 class="avh-h2">No affirmation for that day</h1>
  <p>Members find the Daily Alignment on Today in their portal. <a href="/login/">Sign in</a>.</p>
<?php endif; ?>
</main>
<?php render_footer(); ?>
