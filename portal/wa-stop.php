<?php
/**
 * portal/wa-stop.php — the stop link in WhatsApp messages to People-page contacts with no account (ADR 0166).
 *
 * No sign-in: the link carries a key signed for that person's number (EngageContacts::token).
 * Opening it (GET) only shows a button, because link previews open links by themselves and must
 * not stop anybody. Pressing it (POST) stops every WhatsApp to that number.
 *
 *   ?t=<team id>.<key>
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$t = (string) ($_GET['t'] ?? $_POST['t'] ?? '');
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$state = 'ask';
if (!preg_match('/^\d{1,9}\.[a-f0-9]{32}$/', $t)) $state = 'bad';
elseif ($post) {
    if (function_exists('av_rate_ok') && !av_rate_ok('wa_stop', 20, 600)) { http_response_code(429); $state = 'slow'; }
    else $state = EngageContacts::stop($t) ? 'done' : 'bad';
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
<title>Stop WhatsApp messages · Afrovanguard</title>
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
</head>
<body>
<main>
<?php if ($state === 'done'): ?>
  <h1>Done</h1>
  <p role="status">We will not send this number any more WhatsApp messages.</p>
  <p>Changed your mind, or want messages by email instead? Write to us from <a href="/contact.html">our contact page</a>.</p>
<?php elseif ($state === 'slow'): ?>
  <h1>Nothing changed</h1>
  <p role="alert">Too many tries. Wait a few minutes and try again.</p>
<?php elseif ($state === 'bad'): ?>
  <h1>This link is not complete</h1>
  <p role="alert">Open the link from the WhatsApp message again, or write to us from <a href="/contact.html">our contact page</a> and we will stop them.</p>
<?php else: ?>
  <h1>Stop WhatsApp messages?</h1>
  <p>You get the daily affirmation and a birthday greeting from Afrovanguard on WhatsApp. Press the button to stop them.</p>
  <form method="post" action="/portal/wa-stop.php"><input type="hidden" name="t" value="<?= $e($t) ?>"><button type="submit">Stop WhatsApp messages</button></form>
<?php endif; ?>
</main>
</body>
</html>
