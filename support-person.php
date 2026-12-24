<?php
/**
 * support-person.php — somebody a member named as their support person agrees,
 * or does nothing (lib/SupportPerson.php).
 *
 * The link only SHOWS who asked: agreeing is a button that POSTs, because mail
 * scanners and previewers open every link in a message, and an agreement made
 * by opening the link would be a machine's. The token is single use, expires
 * after SupportPerson::LINK_DAYS, and only its hash is stored. Same-origin and
 * a per-IP limit, like the guardian page.
 */
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';

$mid   = (int) ($_POST['m'] ?? $_GET['m'] ?? 0);
$token = (string) ($_POST['t'] ?? $_GET['t'] ?? '');
$token = preg_match('/^[a-f0-9]{40}$/', $token) ? $token : '';
$done = false; $err = ''; $inv = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_same_origin();
    $ip = function_exists('av_client_ip') ? av_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '0');
    if (function_exists('av_rate_ok') && !av_rate_ok('support_person_' . $ip, 10, 900)) {
        $err = 'Too many attempts. Please wait a little while and try again.';
    } else {
        $r = SupportPerson::confirm($mid, $token);
        if (!empty($r['ok'])) { $done = true; $inv = ['member_name' => (string) $r['member_name'], 'name' => '']; }
        else $err = (string) $r['error'];
    }
}
$inv = $inv ?? SupportPerson::invitation($mid, $token);
$who = $inv ? (trim($inv['member_name']) ?: 'A member') : '';
$first = $who !== '' ? explode(' ', $who)[0] : '';

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Be a support person · Afrovanguard</title>
<link href="<?= e(av_asset('/assets/site/fonts.css')) ?>" rel="stylesheet" />
<style>
:root{--red:#e4162b;--orange:#ff6a1a;--ink:#15120e;--line:#e7e9ee;--muted:#5f6874;--bg:#f5f6f8;--card:#fff;--grad:linear-gradient(100deg,#e4162b,#ff6a1a 55%,#ffb703);--r:16px}
*{box-sizing:border-box}
body{margin:0;font-family:'Source Sans 3',system-ui,sans-serif;background:var(--bg);color:var(--ink);line-height:1.55}
a{color:var(--red)}
:focus-visible{outline:3px solid var(--orange);outline-offset:2px}
.wrap{max-width:640px;margin:0 auto;padding:0 18px}
.hero{background:var(--grad);color:#fff;padding:30px 0}
.hero h1{margin:0;font-size:1.7rem;line-height:1.15}
.card{background:var(--card);border:1px solid var(--line);border-radius:var(--r);margin:22px 0 40px;padding:22px}
.card h2{margin:0 0 10px;font-size:1.2rem}
ul{padding-left:20px;margin:0 0 16px}
.btn{border:0;border-radius:11px;padding:14px 22px;font:inherit;font-weight:800;cursor:pointer;background:var(--grad);color:#fff;font-size:1rem;min-height:44px}
.err{background:#fdecec;color:#c0322b;border:1px solid #f6c9c6;border-radius:11px;padding:12px 14px;font-weight:600;margin-bottom:16px}
.note{font-size:.9rem;color:var(--muted)}
</style>
  <?php if (class_exists('UploadLimit')): ?><meta name="av-upload-max" content="<?= (int) UploadLimit::maxBytes() ?>"><?php endif; ?>
  <script src="/assets/site/busy.js?v=<?= (int) @filemtime(__DIR__ . '/assets/site/busy.js') ?>" defer></script>
</head>
<body>
<header class="hero"><div class="wrap"><h1>Afrovanguard · a support person</h1></div></header>
<main id="main" class="wrap">
  <div class="card">
  <?php if ($done): ?>
    <div role="status">
      <h2>Thank you. You are now <?= e($first) ?>’s support person.</h2>
      <p>From now on you will get a copy of any notice about their fines, damage records, conduct cases or sanctions. Each copy says what it is about; <?= e($first) ?> can show you the details in their portal. They can stop the copies at any time, and you will be told if they do.</p>
    </div>
  <?php elseif (!$inv): ?>
    <h2>This link has expired or has already been used</h2>
    <p>Links work for <?= (int) SupportPerson::LINK_DAYS ?> days and only once. If you still want to be their support person, ask them to name you again from their portal.</p>
  <?php else: ?>
    <?php if ($err !== ''): ?><div class="err" role="alert"><?= e($err) ?></div><?php endif; ?>
    <h2><?= e($who) ?> has asked you to be their support person</h2>
    <p>Facing a fine or a decision about you is easier with somebody beside you. If you agree:</p>
    <ul>
      <li>you will get a copy of any notice about <?= e($first) ?>’s fines, damage records, conduct cases or sanctions;</li>
      <li>you can help them read it and answer it, but you cannot answer, accept or appeal for them;</li>
      <li>only <?= e($first) ?> can stop the copies, and you will be told when they do.</li>
    </ul>
    <form method="post" action="/support-person.php">
      <input type="hidden" name="m" value="<?= (int) $mid ?>">
      <input type="hidden" name="t" value="<?= e($token) ?>">
      <button class="btn" type="submit">I agree</button>
    </form>
    <p class="note">If you do not know them or do not want this, close this page. Nothing will be sent to you, and the link stops working in <?= (int) SupportPerson::LINK_DAYS ?> days.</p>
  <?php endif; ?>
  </div>
</main>
</body>
</html>
