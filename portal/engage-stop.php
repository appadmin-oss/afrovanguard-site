<?php
/**
 * portal/engage-stop.php — the stop link in every member message email (lib/Engage.php).
 *
 * No sign-in: the link carries the member's own key. Opening it (GET) only shows a
 * button, because mail scanners open links by themselves and must not unsubscribe
 * anybody. Pressing it, or a mail app's one-click unsubscribe (POST, RFC 8058), stops it.
 *
 *   ?t=<uid>.<key>&what=affirm|digest|onboarding|email|whatsapp
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$t = (string) ($_GET['t'] ?? $_POST['t'] ?? '');
$what = (string) ($_GET['what'] ?? $_POST['what'] ?? '');
$labels = ['affirm' => 'the daily affirmation', 'digest' => 'the weekly digest', 'onboarding' => 'the welcome messages', 'email' => 'all of these emails', 'whatsapp' => 'WhatsApp messages'];
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$result = null;
if ($post) {
    if (function_exists('av_rate_ok') && !av_rate_ok('engage_stop', 20, 600)) { http_response_code(429); $result = ['ok' => false, 'error' => 'Too many tries. Wait a few minutes and try again.']; }
    else $result = Engage::stop($t, $what);
    /* A mail app's one-click unsubscribe wants a plain 200 and nothing else. */
    if (($_POST['List-Unsubscribe'] ?? '') === 'One-Click') { http_response_code(!empty($result['ok']) ? 200 : 400); header('Content-Type: text/plain; charset=utf-8'); echo !empty($result['ok']) ? 'Unsubscribed.' : 'Not changed.'; exit; }
}
if (function_exists('send_security_headers')) send_security_headers('private');
header('X-Robots-Tag: noindex');
$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Stop messages · Afrovanguard</title>
<link rel="stylesheet" href="<?= $e(av_asset('/assets/site/fonts.css')) ?>">
<link rel="stylesheet" href="<?= $e(av_asset('/assets/site/av-tokens.css')) ?>">
<style>
body{margin:0;font-family:var(--av-sans);background:var(--av-sand);color:var(--av-ink)}
main{max-width:520px;margin:12vh auto;padding:36px 28px;background:var(--av-white);border-radius:16px;box-sizing:border-box}
h1{font-family:var(--av-serif);font-weight:500;font-size:34px;line-height:1.1;margin:0 0 14px}
p{font-size:17px;line-height:1.6;margin:0 0 18px;color:var(--av-copy-0)}
button{font:inherit;font-weight:600;font-size:16px;min-height:48px;padding:0 24px;border-radius:999px;border:1px solid var(--av-ink);background:var(--av-ink);color:var(--av-white);cursor:pointer}
button:focus-visible,a:focus-visible{outline:3px solid var(--av-focus);outline-offset:3px}
a{color:var(--av-ink)}
</style>
  <?php if (class_exists('UploadLimit')): ?><meta name="av-upload-max" content="<?= (int) UploadLimit::maxBytes() ?>"><?php endif; ?>
  <script src="/assets/site/busy.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/site/busy.js') ?>" defer></script>
</head>
<body>
<main>
<?php if ($result && !empty($result['ok'])): ?>
  <h1>Done</h1>
  <p role="status"><?= $e((string) $result['message']) ?></p>
  <p>You can change this, or turn things back on, in <a href="/portal/#membership">your message settings</a>.</p>
<?php elseif ($result): ?>
  <h1>Nothing changed</h1>
  <p role="alert"><?= $e((string) $result['error']) ?></p>
  <p><a href="/portal/#membership">Open your message settings</a> to change what you get.</p>
<?php elseif (!isset($labels[$what]) || !preg_match('/^\d+\.[a-f0-9]{32}$/', $t)): ?>
  <h1>This link is not complete</h1>
  <p>Copy the whole link from the message, or change what you get in <a href="/portal/#membership">your message settings</a>.</p>
<?php else: ?>
  <h1>Stop <?= $e($labels[$what]) ?>?</h1>
  <p><?= $what === 'email' ? 'You will still see everything in your portal; nothing more will be emailed.' : ($what === 'whatsapp' ? 'You will still see everything in your portal, and by email; nothing more will come on WhatsApp.' : 'It stays in your portal; it will no longer be sent to you.') ?></p>
  <form method="post">
    <input type="hidden" name="t" value="<?= $e($t) ?>">
    <input type="hidden" name="what" value="<?= $e($what) ?>">
    <button type="submit">Stop <?= $e($labels[$what]) ?></button>
  </form>
<?php endif; ?>
</main>
</body>
</html>
