<?php
/**
 * oauth/connections.php — your connected apps (lib/McpOAuth.php, ADR 0024).
 * Lists the apps you allowed (Claude's connector, for one) and disconnects one:
 * its tokens stop working at once.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

header('Cache-Control: no-store');
$u = LmsAuth::user();
if (!$u) { header('Location: /login/?next=' . rawurlencode('/oauth/connections.php')); exit; }
$flash = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_same_origin();
    if (!av_csrf_valid((string) ($_POST['csrf'] ?? ''))) { http_response_code(403); exit('This page expired. Reload it and try again.'); }
    $cid = (string) ($_POST['client_id'] ?? '');
    $n = McpOAuth::disconnect((int) $u['id'], $cid);
    if ($n) AdminAudit::log('meetings', 'oauth_disconnect', 'user:' . (int) $u['id'], 'Disconnected ' . $cid, null, (string) $u['email']);
    $flash = $n ? 'Disconnected. That app can no longer use your account.' : 'That app was already disconnected.';
}
$apps = McpOAuth::connections((int) $u['id']);
render_head(['title' => 'Connected apps · Afrovanguard', 'desc' => 'Apps you have allowed to use your Afrovanguard account.', 'robots' => 'noindex', 'css' => ['/oauth/oauth.css']]);
render_nav('');
?>
<main id="main" class="oa-wrap">
  <section class="oa-card" aria-labelledby="ca-h">
    <h1 id="ca-h">Connected apps</h1>
    <?php if ($flash !== ''): ?><p role="status"><?= e($flash) ?></p><?php endif; ?>
    <?php if (!$apps): ?>
      <p>No app is connected to your account.</p>
    <?php else: ?>
      <ul class="oa-apps">
      <?php foreach ($apps as $a): ?>
        <li>
          <strong><?= e((string) ($a['client_name'] ?: 'An app')) ?></strong>
          <span class="muted">connected <?= e(substr((string) $a['since'], 0, 10)) ?><?= $a['last_used'] ? ', last used ' . e(substr((string) $a['last_used'], 0, 10)) : '' ?></span>
          <form method="post" action="/oauth/connections.php">
            <input type="hidden" name="csrf" value="<?= e(av_csrf_token()) ?>">
            <input type="hidden" name="client_id" value="<?= e((string) $a['client_id']) ?>">
            <button class="btn" type="submit">Disconnect <?= e((string) ($a['client_name'] ?: 'app')) ?></button>
          </form>
        </li>
      <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>
</main>
<?php render_footer();
