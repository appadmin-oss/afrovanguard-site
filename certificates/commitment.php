<?php
/**
 * certificates/commitment.php?serial=AVC-… — check a quarterly commitment
 * certificate (lib/MeetingDiary.php, ADR 0024). Shows the name, the quarter,
 * the commitment and CPI, and whether it is valid. Nothing else about the person.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

header('Cache-Control: no-store');
$serial = strtoupper(trim((string) ($_GET['serial'] ?? '')));
$c = null;
if ($serial !== '') {
    if (!av_rate_ok('commit_cert_verify', 40, 600)) { http_response_code(429); exit('Too many checks. Try again in a few minutes.'); }
    if (preg_match('/^AVC-[0-9A-F]{10}-\d{4}Q[1-4]$/', $serial)) $c = MeetingDiary::certificate($serial);
}
render_head(['title' => 'Check a commitment certificate · Afrovanguard', 'desc' => 'Check that an Afrovanguard quarterly commitment certificate is genuine.', 'robots' => 'noindex', 'css' => ['/oauth/oauth.css']]);
render_nav('');
?>
<main id="main" class="oa-wrap">
  <section class="oa-card" aria-labelledby="cc-h">
    <h1 id="cc-h">Check a commitment certificate</h1>
    <form method="get" action="/certificates/commitment.php">
      <label for="cc-serial">Certificate number</label>
      <input id="cc-serial" name="serial" value="<?= e($serial) ?>" placeholder="AVC-…" autocomplete="off" required>
      <button class="btn btn-primary" type="submit">Check certificate</button>
    </form>
    <?php if ($serial !== '' && !$c): ?>
      <p class="oa-note" role="status">No certificate has that number. Check it was typed exactly as printed.</p>
    <?php elseif ($c): ?>
      <div role="status">
        <p><strong><?= e((string) $c['name']) ?></strong> earned the Afrovanguard commitment certificate for <strong><?= e(str_replace('-', ' ', (string) $c['quarter'])) ?></strong>.</p>
        <dl>
          <dt>Commitment</dt><dd><?= (int) $c['commitment_pct'] ?>% (meetings and tasks)</dd>
          <dt>CPI</dt><dd><?= (int) $c['cpi'] ?> of 1,000, <?= e(ucfirst(MeetingDiary::tier((int) $c['cpi']))) ?> (500 is the minimum)</dd>
          <dt>Status</dt><dd><?= $c['status'] === 'valid' ? 'Valid' : 'Revoked' ?></dd>
          <dt>Issued</dt><dd><?= e(substr((string) $c['issued_at'], 0, 10)) ?></dd>
        </dl>
      </div>
    <?php endif; ?>
  </section>
</main>
<?php render_footer();
