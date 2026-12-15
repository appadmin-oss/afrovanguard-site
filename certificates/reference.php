<?php
/**
 * certificates/reference.php?serial=AVR-… — check an Afrovanguard reference letter
 * (lib/ReferenceLetters.php, ADR 0036). Shows whose letter it is, who it was
 * addressed to, the date and whether it still stands. Nothing from the record.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

header('Cache-Control: no-store');
$serial = strtoupper(trim((string) ($_GET['serial'] ?? '')));
$c = null;
if ($serial !== '') {
    if (!av_rate_ok('ref_letter_verify', 40, 600)) { http_response_code(429); exit('Too many checks. Try again in a few minutes.'); }
    $c = ReferenceLetters::verify($serial);
}
render_head(['title' => 'Check a reference letter · Afrovanguard', 'desc' => 'Check that an Afrovanguard reference letter is genuine.', 'robots' => 'noindex', 'css' => ['/oauth/oauth.css']]);
render_nav('');
?>
<main id="main" class="oa-wrap">
  <section class="oa-card" aria-labelledby="rl-h">
    <h1 id="rl-h">Check a reference letter</h1>
    <form method="get" action="/certificates/reference.php">
      <label for="rl-serial">Letter number</label>
      <input id="rl-serial" name="serial" value="<?= e($serial) ?>" placeholder="AVR-…" autocomplete="off" required>
      <button class="btn btn-primary" type="submit">Check letter</button>
    </form>
    <?php if ($serial !== '' && !$c): ?>
      <p class="oa-note" role="status">No letter has that number. Check it was typed exactly as printed.</p>
    <?php elseif ($c): ?>
      <div role="status">
        <p>Afrovanguard wrote a reference for <strong><?= e($c['name']) ?></strong> to <strong><?= e($c['addressed_to']) ?></strong>.</p>
        <dl>
          <dt>Status</dt><dd><?= $c['valid'] ? 'Valid' : 'Revoked on ' . e($c['revoked_on']) . '. Do not rely on it.' ?></dd>
          <dt>Issued</dt><dd><?= e($c['issued_on']) ?></dd>
        </dl>
      </div>
    <?php endif; ?>
  </section>
</main>
<?php render_footer();
