<?php
/**
 * safeguarding/index.php — report a concern, at /safeguarding/.
 *
 * Anybody: a member, a parent, a volunteer, a neighbour. Signed in or not, and
 * anonymously if they wish (Constitution Art. XVII §4). It goes to the
 * safeguarding lead and deputy — never to anybody it names — and is escalated
 * if nobody opens it within a day (lib/Safeguarding.php). A form post, not a
 * script: it must work on any phone.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$u = LmsAuth::user();
$done = ''; $err = '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!av_csrf_valid((string) ($_POST['csrf'] ?? ''))) $err = 'That form had been open a while. Please send it again.';
    elseif (!av_rate_ok('safeguarding', 10, 3600)) $err = 'Too many reports from here in the last hour. If somebody is in danger now, call 112.';
    else {
        $r = Safeguarding::report([
            'category'  => (string) ($_POST['category'] ?? ''),
            'facts'     => (string) ($_POST['facts'] ?? ''),
            'named'     => (string) ($_POST['named'] ?? ''),
            'anonymous' => !empty($_POST['anonymous']),
            'contact'   => (string) ($_POST['contact'] ?? ''),
        ], (int) ($u['id'] ?? 0), $u ? 'portal' : 'public');
        if ($r['ok']) $done = (string) $r['case_no']; else $err = (string) $r['error'];
    }
}
$csrf = av_csrf_token();
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Report a concern — Afrovanguard</title>
<style>
  * { box-sizing:border-box; }
  body { margin:0; background:#faf8f4; color:#1d1b18; font:16px/1.55 system-ui,-apple-system,Segoe UI,sans-serif; padding:16px; }
  main { max-width:34rem; margin:0 auto; }
  h1 { font-size:1.6rem; margin:.4rem 0 .6rem; }
  .danger { background:#fbe9e7; border:1px solid #e8b4ab; border-radius:10px; padding:.7rem .9rem; font-weight:600; }
  .panel { background:#fff; border:1px solid #e6e0d6; border-radius:12px; padding:14px 16px; margin-top:16px; }
  label { display:block; margin-top:.8rem; font-weight:600; font-size:.95rem; }
  .opt { font-weight:400; display:flex; gap:.5rem; align-items:flex-start; margin-top:.4rem; }
  input[type=text], textarea { width:100%; margin-top:.3rem; padding:.6rem .7rem; border:1px solid #cfc7ba; border-radius:8px; font:inherit; background:#fff; }
  small { display:block; color:#5c564d; font-weight:400; margin-top:.25rem; }
  button { margin-top:1rem; padding:.75rem 1.1rem; border:0; border-radius:10px; background:#a4282a; color:#fff; font:inherit; font-weight:700; }
  .flash { border-radius:10px; padding:.7rem .9rem; margin-top:16px; }
  .ok { background:#e7f4ec; border:1px solid #a9d4b9; } .bad { background:#fbe9e7; border:1px solid #e8b4ab; }
  .num { font:700 1.1rem ui-monospace,SFMono-Regular,Menlo,monospace; }
</style>
  <?php if (class_exists('UploadLimit')): ?><meta name="av-upload-max" content="<?= (int) UploadLimit::maxBytes() ?>"><?php endif; ?>
  <script src="/assets/site/busy.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/site/busy.js') ?>" defer></script>
</head>
<body>
<main>
  <h1>Report a concern</h1>
  <p class="danger">If somebody is in danger now, call 112 first.</p>
  <p>Tell us about anything that worries you about the safety of a child, a young person or an adult in our programmes, or about how somebody in Afrovanguard behaves. It goes to the safeguarding lead and their deputy. It is never shown to anybody it names: if it is about somebody who holds a post here, it goes to the director instead. If nobody opens it within a day, it goes further.</p>
<?php if ($done !== ''): ?>
  <section class="flash ok" role="status">
    <p><b>Sent.</b> Your case number is <span class="num"><?= e($done) ?></span>. Keep it, and quote it if you are asked about this report.</p>
    <p>Don't investigate it yourself, and don't promise anybody it will be kept secret. If you left a way to reach you, the lead will.</p>
  </section>
<?php else: ?>
<?php if ($err !== ''): ?>
  <p class="flash bad" role="alert"><?= e($err) ?></p>
<?php endif; ?>
  <form class="panel" method="post" action="/safeguarding/">
    <input type="hidden" name="csrf" value="<?= e($csrf) ?>">
    <fieldset style="border:0;margin:0;padding:0">
      <legend style="font-weight:600">What is it about?</legend>
<?php foreach (Safeguarding::CATEGORIES as $k => $label): ?>
      <label class="opt"><input type="radio" name="category" value="<?= e($k) ?>" required<?= ($_POST['category'] ?? '') === $k ? ' checked' : '' ?>> <span><?= e($label) ?></span></label>
<?php endforeach; ?>
    </fieldset>
    <label>What happened?
      <textarea name="facts" rows="7" required minlength="<?= Safeguarding::FACTS_MIN ?>"><?= e((string) ($_POST['facts'] ?? '')) ?></textarea>
      <small>What was said or done, when, where, and who was there. Their words where you remember them. Write what happened, not what you think it means.</small>
    </label>
    <label>Who is it about? (optional)
      <input type="text" name="named" value="<?= e((string) ($_POST['named'] ?? '')) ?>" autocomplete="off">
      <small>Their email or member number if you know it, separated by commas. Anybody you name here never sees this report.</small>
    </label>
<?php if ($u): ?>
    <label class="opt"><input type="checkbox" name="anonymous" value="1"<?= !empty($_POST['anonymous']) ? ' checked' : '' ?>> <span>Send it without my name. (Signed, you are protected: for <?= Safeguarding::PROTECT_DAYS ?> days, anything proposed against you is checked by the lead first.)</span></label>
<?php else: ?>
    <label>A way to reach you (optional)
      <input type="text" name="contact" value="<?= e((string) ($_POST['contact'] ?? '')) ?>" autocomplete="off">
      <small>A phone number or email, if you are happy for the lead to contact you. Leave it empty to stay anonymous.</small>
    </label>
<?php endif; ?>
    <button type="submit">Send to safeguarding</button>
  </form>
<?php endif; ?>
  <p><a href="<?= $u ? '/portal/' : '/' ?>">Back</a></p>
</main>
</body>
</html>
