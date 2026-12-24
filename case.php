<?php
/**
 * case.php — one case about a member, opened from the link in its notice
 * (Sanctions::caseLink), for a member whose account is suspended.
 *
 * A suspended account cannot sign in, and the most common case against a
 * suspended member is the suspension itself: without this page they could
 * neither answer it nor appeal it (Art. XVII §6). The link reads and answers
 * that one case and nothing else. Answering is a POST, because mail scanners
 * open every link; same-origin and a per-IP limit, like support-person.php.
 */
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';

$cid   = (int) ($_POST['c'] ?? $_GET['c'] ?? 0);
$token = (string) ($_POST['t'] ?? $_GET['t'] ?? '');
$token = preg_match('/^[a-f0-9]{40}$/', $token) ? $token : '';
$err = ''; $ok = '';
$case = class_exists('Sanctions') ? Sanctions::byLink($cid, $token) : null;

if ($case && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_same_origin();
    $ip = function_exists('av_client_ip') ? av_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '0');
    if (function_exists('av_rate_ok') && !av_rate_ok('case_link_' . $ip, 10, 900)) {
        $err = 'Too many attempts. Please wait a little while and try again.';
    } else {
        $uid = (int) $case['subject_id'];
        $op = (string) ($_POST['op'] ?? '');
        if ($op === 'respond') {
            $r = Sanctions::respond($uid, $cid, (string) ($_POST['answer'] ?? ''), (string) ($_POST['note'] ?? ''));
            $ok = !empty($r['ok']) ? 'Your answer is with the committee. Nobody may decide it before reading it.' : '';
        } elseif ($op === 'appeal') {
            $r = Sanctions::appeal($uid, $cid, (string) ($_POST['grounds'] ?? ''));
            $ok = !empty($r['ok']) ? 'Your appeal is lodged. Somebody who had no part in the decision hears it, and you will be told.' : '';
        } else {
            $r = ['ok' => false, 'error' => 'Choose what to do.'];
        }
        if (empty($r['ok'])) $err = (string) ($r['error'] ?? 'That did not work.');
        $case = Sanctions::get($cid) ?? $case;
    }
}
$until = $case ? Sanctions::appealOpenUntil($case) : '';

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Your case · Afrovanguard</title>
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
textarea{width:100%;font:inherit;border:1px solid var(--line);border-radius:11px;padding:10px;margin:6px 0 10px}
.ok{background:#e9f7ef;color:#1d6b3a;border:1px solid #bfe5cc;border-radius:11px;padding:12px 14px;font-weight:600;margin-bottom:16px}
.evidence{white-space:pre-wrap;background:var(--bg);border-radius:11px;padding:12px}
.note{font-size:.9rem;color:var(--muted)}
</style>
  <?php if (class_exists('UploadLimit')): ?><meta name="av-upload-max" content="<?= (int) UploadLimit::maxBytes() ?>"><?php endif; ?>
  <script src="/assets/site/busy.js?v=<?= (int) @filemtime(__DIR__ . '/assets/site/busy.js') ?>" defer></script>
</head>
<body>
<header class="hero"><div class="wrap"><h1>Afrovanguard · your case</h1></div></header>
<main id="main" class="wrap">
  <div class="card">
  <?php if (!$case): ?>
    <h2>This link has expired or has been replaced</h2>
    <p>A case link works while the case can still be answered or appealed, and only the newest link sent to you works. If you think a case about you is still open, write to the office.</p>
  <?php else: ?>
    <?php if ($err !== ''): ?><div class="err" role="alert"><?= e($err) ?></div><?php endif; ?>
    <?php if ($ok !== ''): ?><div class="ok" role="status"><?= e($ok) ?></div><?php endif; ?>
    <h2><?= e(Sanctions::label($case)) ?></h2>
    <p><b>Status:</b> <?= e(Sanctions::STATUSES[$case['status']] ?? $case['status']) ?></p>
    <p><b>What was seen:</b></p>
    <p class="evidence"><?= e((string) $case['evidence']) ?></p>
    <?php if ($case['status'] === 'proposed' && (string) $case['answer'] === ''): ?>
      <p>Answer by <?= e(substr((string) $case['notice_until'], 0, 10)) ?>. Nobody may confirm it before you answer or that day passes.</p>
      <form method="post" action="/case.php">
        <input type="hidden" name="c" value="<?= (int) $cid ?>"><input type="hidden" name="t" value="<?= e($token) ?>">
        <input type="hidden" name="op" value="respond"><input type="hidden" name="answer" value="contested">
        <label>Your side — what happened, as you see it<textarea name="note" rows="5" minlength="10" required></textarea></label>
        <button class="btn" type="submit">Send my side</button>
      </form>
      <form method="post" action="/case.php" style="margin-top:14px">
        <input type="hidden" name="c" value="<?= (int) $cid ?>"><input type="hidden" name="t" value="<?= e($token) ?>">
        <input type="hidden" name="op" value="respond"><input type="hidden" name="answer" value="accepted">
        <button class="btn" type="submit">I accept it</button>
      </form>
    <?php elseif ($case['status'] === 'proposed'): ?>
      <p>You have answered. The committee decides it, and you will be told.</p>
    <?php elseif ($until !== ''): ?>
      <p>You may appeal once, until <?= e($until) ?>, to somebody who had no part in the decision.</p>
      <form method="post" action="/case.php">
        <input type="hidden" name="c" value="<?= (int) $cid ?>"><input type="hidden" name="t" value="<?= e($token) ?>">
        <input type="hidden" name="op" value="appeal">
        <label>Your grounds — why the decision was wrong<textarea name="grounds" rows="5" minlength="<?= Sanctions::GROUNDS_MIN ?>" required></textarea></label>
        <button class="btn" type="submit">Appeal</button>
      </form>
    <?php else: ?>
      <p>Your appeal is being heard. You will be told the outcome.</p>
    <?php endif; ?>
    <p class="note">A support person or a parent can help you read this and write your answer, but the answer must be yours.</p>
  <?php endif; ?>
  </div>
</main>
</body>
</html>
