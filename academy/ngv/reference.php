<?php
/**
 * academy/ngv/reference.php — a referee's private form (lib/NgvReferees.php).
 *
 * Reached only by the link emailed to the referee (?t=…, 48 hex characters).
 * They give the reference, or decline. No sign-in. The link closes once used,
 * or after 30 days.
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/lib/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');   // the token is in the address

$token = (string) ($_GET['t'] ?? $_POST['t'] ?? '');
$ref = NgvReferees::byToken($token);
$app = $ref ? NgvMember::application((int) $ref['application_id']) : null;
$name = $app ? (trim((string) $app['name']) ?: 'the applicant') : '';
$first = $name !== '' ? (trim(explode(' ', $name)[0]) ?: $name) : '';
$done = ''; $err = ''; $errors = []; $in = [];

if ($ref && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_same_origin();
    $ip = function_exists('av_client_ip') ? av_client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (function_exists('av_rate_ok') && !av_rate_ok('ngv_ref_' . $ip, 20, 3600)) {
        $err = 'Too many tries from here. Please wait a little and try again.';
    } elseif (($_POST['do'] ?? '') === 'decline') {
        $r = NgvReferees::decline($token, (string) ($_POST['declined_reason'] ?? ''));
        if (!empty($r['ok'])) $done = 'declined'; else $err = (string) ($r['error'] ?? 'That did not work.');
    } else {
        $in = $_POST;
        $r = NgvReferees::respond($token, $_POST, $ip);
        if (!empty($r['ok'])) $done = 'sent';
        else { $err = (string) ($r['error'] ?? 'Please check your answers.'); $errors = (array) ($r['errors'] ?? []); }
    }
}
$v = static fn(string $k): string => is_string($in[$k] ?? null) ? (string) $in[$k] : '';
$chk = static fn(string $k, string $val): string => ($in[$k] ?? '') === $val ? ' checked' : '';
$fe = static fn(string $k): string => isset($errors[$k]) ? '<p class="ferr">' . e((string) $errors[$k]) . '</p>' : '';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Reference · NextGen Vanguard</title>
<style>
:root{--red:#e4162b;--orange:#ff6a1a;--ink:#15120e;--line:#e7e9ee;--muted:#5f6874;--bg:#f5f6f8;--r:16px}
*{box-sizing:border-box}body{margin:0;font-family:'Source Sans 3',system-ui,sans-serif;background:var(--bg);color:var(--ink);line-height:1.55}
.wrap{max-width:760px;margin:0 auto;padding:24px 18px 60px}.card{background:#fff;border:1px solid var(--line);border-radius:var(--r);padding:22px;margin-top:18px}
h1{font-size:1.5rem;margin:0 0 6px}h2{font-size:1.05rem;margin:22px 0 8px}fieldset{border:0;padding:0;margin:0 0 16px}legend{font-weight:700;margin-bottom:6px}
label{display:block;font-weight:600;font-size:.92rem;margin:10px 0 4px}input[type=text],input[type=tel],input[type=number],select,textarea{width:100%;padding:10px 12px;border:1px solid #c9cdd4;border-radius:10px;font:inherit}
textarea{min-height:80px}.inline label{display:inline-flex;gap:6px;align-items:center;margin-right:16px;font-weight:500}
table{width:100%;border-collapse:collapse;font-size:.9rem}th,td{padding:6px 4px;border-bottom:1px solid var(--line);text-align:center}th:first-child,td:first-child{text-align:left}
.btn{display:inline-block;background:var(--red);color:#fff;border:0;border-radius:999px;padding:12px 22px;font-weight:700;font:inherit;cursor:pointer}
.btn.alt{background:#fff;color:var(--ink);border:1px solid var(--line)}.note{color:var(--muted);font-size:.9rem}.err,.ferr{color:#b4231a;font-weight:600}.ferr{margin:4px 0 0;font-size:.88rem}
:focus-visible{outline:3px solid var(--orange);outline-offset:2px}.scroll{overflow-x:auto}
</style>
  <?php if (class_exists('UploadLimit')): ?><meta name="av-upload-max" content="<?= (int) UploadLimit::maxBytes() ?>"><?php endif; ?>
  <script src="/assets/site/busy.js?v=<?= (int) @filemtime(__DIR__ . '/../../assets/site/busy.js') ?>" defer></script>
</head>
<body>
<main class="wrap">
<?php if ($done === 'sent'): ?>
  <div class="card" role="status"><h1>Thank you</h1><p>Your reference for <?= e($name) ?> has reached the NextGen Vanguard office. Nothing more is needed from you.</p></div>
<?php elseif ($done === 'declined'): ?>
  <div class="card" role="status"><h1>Thank you for telling us</h1><p>We will not ask you again about this application.</p></div>
<?php elseif (!$ref || !$app): ?>
  <div class="card"><h1>This link is no longer open</h1><p>It may have been used already, replaced by a newer email, or be more than <?= NgvReferees::LINK_DAYS ?> days old. If you still want to give a reference, reply to the email it came in.</p></div>
<?php else: ?>
  <h1>A reference for <?= e($name) ?></h1>
  <p class="note"><?= e($first) ?> has applied to NextGen Vanguard, Afrovanguard Academy’s one-year skills and leadership programme, and named you, <?= e((string) $ref['name']) ?>, as a referee. It takes about five minutes. Only the NextGen Vanguard office reads it.</p>
  <?php if ($err !== ''): ?><p class="err" role="alert"><?= e($err) ?></p><?php endif; ?>
  <form method="post" class="card" novalidate>
    <input type="hidden" name="t" value="<?= e($token) ?>">
    <h2>How you know them</h2>
    <label for="cap">You know them as their…</label>
    <select id="cap" name="capacity" required><option value="">— Choose —</option>
      <?php foreach (NgvReferees::CAPACITY as $k => $l): ?><option value="<?= e($k) ?>"<?= $v('capacity') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
    </select><?= $fe('capacity') ?>
    <label for="yrs">For how many years? (0 if less than one)</label>
    <input id="yrs" type="number" name="known_years" min="0" max="60" value="<?= e($v('known_years')) ?>"><?= $fe('known_years') ?>
    <fieldset class="inline"><legend>Are you related to them?</legend>
      <label><input type="radio" name="related" value="no"<?= $chk('related', 'no') ?>> No</label><label><input type="radio" name="related" value="yes"<?= $chk('related', 'yes') ?>> Yes</label><?= $fe('related') ?></fieldset>

    <h2>Character</h2>
    <fieldset class="inline"><legend>Have you found them honest and trustworthy?</legend>
      <label><input type="radio" name="honest" value="yes"<?= $chk('honest', 'yes') ?>> Yes</label><label><input type="radio" name="honest" value="no"<?= $chk('honest', 'no') ?>> No</label></fieldset>
    <label for="hd">If not, please give details</label><textarea id="hd" name="honest_detail"><?= e($v('honest_detail')) ?></textarea><?= $fe('honest') ?>
    <div class="scroll"><table><caption class="note" style="text-align:left">How would you rate them? Choose “Cannot say” where you have not seen it.</caption>
      <thead><tr><th scope="col">Quality</th><?php foreach (NgvReferees::RATINGS as $rl): ?><th scope="col"><?= e($rl) ?></th><?php endforeach; ?></tr></thead><tbody>
      <?php foreach (NgvReferees::TRAITS as $tk => $tl): ?>
        <tr><th scope="row"><?= e($tl) ?></th><?php foreach (NgvReferees::RATINGS as $rk => $rl): ?><td><input type="radio" name="rating[<?= e($tk) ?>]" value="<?= e($rk) ?>" aria-label="<?= e($tl . ': ' . $rl) ?>"<?= (is_array($in['rating'] ?? null) && ($in['rating'][$tk] ?? '') === $rk) ? ' checked' : '' ?>></td><?php endforeach; ?></tr>
        <?php if (isset($errors['rating_' . $tk])): ?><tr><td colspan="7"><?= $fe('rating_' . $tk) ?></td></tr><?php endif; ?>
      <?php endforeach; ?></tbody></table></div>
    <label for="rr">If you rated anything below average or poor, why?</label><textarea id="rr" name="ratings_reason"><?= e($v('ratings_reason')) ?></textarea><?= $fe('ratings_reason') ?>

    <h2>Safety</h2>
    <fieldset class="inline"><legend>Do you know of any reason they should not be trusted with younger children, or in a group of young people?</legend>
      <label><input type="radio" name="safeguarding" value="no"<?= $chk('safeguarding', 'no') ?>> No</label><label><input type="radio" name="safeguarding" value="yes"<?= $chk('safeguarding', 'yes') ?>> Yes</label></fieldset>
    <label for="sd">If yes, briefly what</label><textarea id="sd" name="safeguarding_detail"><?= e($v('safeguarding_detail')) ?></textarea><?= $fe('safeguarding') ?>
    <fieldset class="inline"><legend>Have they been the subject of a disciplinary matter at school or work that you know of?</legend>
      <label><input type="radio" name="disciplinary" value="no"<?= $chk('disciplinary', 'no') ?>> No</label><label><input type="radio" name="disciplinary" value="yes"<?= $chk('disciplinary', 'yes') ?>> Yes</label></fieldset>
    <label for="dd">If yes, what, and the outcome</label><textarea id="dd" name="disciplinary_detail"><?= e($v('disciplinary_detail')) ?></textarea><?= $fe('disciplinary') ?>

    <h2>Your recommendation</h2>
    <select name="recommend" aria-label="Your recommendation"><option value="">— Choose —</option>
      <?php foreach (NgvReferees::RECOMMEND as $k => $l): ?><option value="<?= e($k) ?>"<?= $v('recommend') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
    </select><?= $fe('recommend') ?>
    <label for="cm">Anything else we should know (optional)</label><textarea id="cm" name="comments"><?= e($v('comments')) ?></textarea>

    <h2>Your signature</h2>
    <label for="sn">Your full name</label><input id="sn" type="text" name="signed_name" maxlength="120" value="<?= e($v('signed_name') ?: (string) $ref['name']) ?>"><?= $fe('signed_name') ?>
    <label for="sp">Your position</label><input id="sp" type="text" name="signed_position" maxlength="120" value="<?= e($v('signed_position')) ?>">
    <label for="so">School, workplace or organisation</label><input id="so" type="text" name="signed_org" maxlength="160" value="<?= e($v('signed_org') ?: (string) $ref['organisation']) ?>">
    <label for="sph">A phone number we can call to confirm</label><input id="sph" type="tel" name="signed_phone" maxlength="40" value="<?= e($v('signed_phone') ?: (string) $ref['phone']) ?>"><?= $fe('signed_phone') ?>
    <label style="display:flex;gap:8px;align-items:flex-start;font-weight:500"><input type="checkbox" name="declaration" value="1"<?= !empty($in['declaration']) ? ' checked' : '' ?>> What I have written is true to the best of my knowledge.</label><?= $fe('declaration') ?>
    <p><button class="btn" type="submit" name="do" value="send">Send the reference</button></p>
  </form>
  <form method="post" class="card">
    <input type="hidden" name="t" value="<?= e($token) ?>">
    <h2 style="margin-top:0">Would you rather not?</h2>
    <p class="note">That is fine. Tell us, and we will not ask again. A reason helps but is not needed.</p>
    <label for="dr">Reason (optional)</label><input id="dr" type="text" name="declined_reason" maxlength="500">
    <p><button class="btn alt" type="submit" name="do" value="decline">I will not give a reference</button></p>
  </form>
<?php endif; ?>
</main>
</body>
</html>
