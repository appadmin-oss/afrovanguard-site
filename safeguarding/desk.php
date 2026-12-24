<?php
/**
 * safeguarding/desk.php — the safeguarding lead's desk, at /safeguarding/desk.php.
 *
 * Lists only the concerns this person may read (lib/Safeguarding.php decides:
 * the lead, the deputy, the director for post-holders, never anybody a concern
 * names). Opening one is recorded. The lead and deputy can read a mentor
 * pairing's messages with a reason. A superadmin names the three roles here.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once dirname(__DIR__) . '/lib/partials.php';

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

$u = LmsAuth::user();
if (!$u) { header('Location: ' . av_login_url('/safeguarding/desk.php')); exit; }
$uid = (int) $u['id'];
$isSuper = (string) $u['role'] === 'superadmin';
$role = Safeguarding::roleOf($uid);

$flash = ''; $bad = false; $msgs = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!av_csrf_valid((string) ($_POST['csrf'] ?? ''))) { $flash = 'That page had been open a while. Try again.'; $bad = true; }
    else {
        $op = (string) ($_POST['op'] ?? '');
        $r = match ($op) {
            'act'      => Safeguarding::act((int) ($_POST['id'] ?? 0), $uid, (string) ($_POST['status'] ?? ''), (string) ($_POST['note'] ?? '')),
            'messages' => Safeguarding::messages((int) ($_POST['mentorship_id'] ?? 0), $uid, (string) ($_POST['reason'] ?? '')),
            'role'     => Safeguarding::setRole((string) ($_POST['role'] ?? ''), (int) ($_POST['user_id'] ?? 0), $u),
            default    => ['ok' => false, 'error' => 'Unknown action.'],
        };
        if ($op === 'messages' && !empty($r['ok'])) $msgs = $r;
        $flash = !empty($r['ok']) ? ['act' => 'Recorded.', 'messages' => '', 'role' => 'Saved.'][$op] ?? 'Done.' : (string) ($r['error'] ?? 'Not saved.');
        $bad = empty($r['ok']);
    }
}
$queue = Safeguarding::queueFor($uid);
$openId = (int) ($_GET['id'] ?? ($_POST['id'] ?? 0));
$open = $openId > 0 ? Safeguarding::open($openId, $uid) : null;
$roles = Safeguarding::roles();
$csrf = av_csrf_token();
$name = static function (int $id): string {
    if ($id <= 0) return '—';
    $st = Database::pdo()->prepare('SELECT name FROM lms_users WHERE id = ?'); $st->execute([$id]);
    return (string) ($st->fetchColumn() ?: ('#' . $id));
};
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Safeguarding desk — Afrovanguard</title>
<style>
  * { box-sizing:border-box; }
  body { margin:0; background:#faf8f4; color:#1d1b18; font:15px/1.55 system-ui,-apple-system,Segoe UI,sans-serif; padding:16px; }
  main { max-width:60rem; margin:0 auto; }
  h1 { font-size:1.5rem; margin:.2rem 0 .4rem; } h2 { font-size:1.1rem; margin:0 0 .5rem; }
  .panel { background:#fff; border:1px solid #e6e0d6; border-radius:12px; padding:14px 16px; margin-top:16px; }
  table { width:100%; border-collapse:collapse; } th, td { text-align:left; padding:.45rem .4rem; border-top:1px solid #eee7dc; vertical-align:top; }
  .tag { display:inline-block; padding:0 .45rem; border-radius:999px; background:#f1ece3; font-size:.8rem; }
  .tag.open { background:#fbe9e7; color:#8a1f1f; }
  label { display:block; margin-top:.6rem; font-weight:600; }
  input, select, textarea { width:100%; margin-top:.25rem; padding:.5rem .6rem; border:1px solid #cfc7ba; border-radius:8px; font:inherit; }
  button { margin-top:.6rem; padding:.55rem .9rem; border:0; border-radius:8px; background:#1d1b18; color:#fff; font:inherit; font-weight:600; }
  .row { display:flex; gap:.6rem; flex-wrap:wrap; } .row > * { flex:1; min-width:10rem; }
  .flash { border-radius:10px; padding:.6rem .8rem; margin-top:12px; } .ok { background:#e7f4ec; } .bad { background:#fbe9e7; }
  pre { white-space:pre-wrap; font:inherit; margin:0; }
  .sub { color:#5c564d; font-size:.9rem; }
</style>
  <?php if (class_exists('UploadLimit')): ?><meta name="av-upload-max" content="<?= (int) UploadLimit::maxBytes() ?>"><?php endif; ?>
  <script src="/assets/site/busy.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/site/busy.js') ?>" defer></script>
</head>
<body>
<main>
  <h1>Safeguarding desk</h1>
  <p class="sub"><?= $role !== '' ? 'You are the ' . e(strtolower(Safeguarding::ROLES[$role])) . '.' : 'You see only concerns sent to you.' ?> Every concern you open is recorded. You never see one that names you.</p>
<?php if ($flash !== ''): ?>
  <p class="flash <?= $bad ? 'bad' : 'ok' ?>" role="<?= $bad ? 'alert' : 'status' ?>"><?= e($flash) ?></p>
<?php endif; ?>

<?php if ($open): ?>
  <section class="panel" aria-labelledby="h-open">
    <h2 id="h-open"><?= e((string) $open['case_no']) ?> · <?= e(Safeguarding::CATEGORIES[(string) $open['category']] ?? '') ?></h2>
    <p class="sub">Reported <?= e(substr((string) $open['created_at'], 0, 16)) ?> UTC · <?= (int) $open['anonymous'] === 1 ? 'anonymously' : 'by ' . e($name((int) $open['reporter_id'])) ?><?= (string) $open['contact'] !== '' ? ' · reach them at ' . e((string) $open['contact']) : '' ?> · from the <?= e((string) $open['source']) ?> form<?= (string) $open['route'] === 'director' ? ' · <b>about somebody who holds a post: decide whether an outside investigator takes it</b>' : '' ?></p>
    <pre><?= e((string) $open['facts']) ?></pre>
<?php if ((string) $open['named_text'] !== ''): ?>
    <p><b>Named:</b> <?= e((string) $open['named_text']) ?></p>
<?php endif; ?>
<?php if ((int) $open['mentorship_id'] > 0): ?>
    <p class="sub">About mentor pairing #<?= (int) $open['mentorship_id'] ?>. The lead and deputy can read its messages below.</p>
<?php endif; ?>
<?php if (trim((string) $open['log']) !== ''): ?>
    <h2 style="margin-top:1rem">What has been done</h2>
    <pre class="sub"><?= e((string) $open['log']) ?></pre>
<?php endif; ?>
<?php $trail = Safeguarding::trail((int) $open['id'], $uid); if ($trail): ?>
    <details><summary class="sub">Who has opened or acted on it (<?= count($trail) ?>)</summary>
      <ul class="sub">
<?php foreach ($trail as $t): ?>        <li><?= e(substr((string) $t['created_at'], 0, 16)) ?> UTC · <?= (int) $t['actor_id'] > 0 ? e($name((int) $t['actor_id'])) : 'the system' ?> · <?= e((string) $t['detail']) ?></li>
<?php endforeach; ?>
      </ul></details>
<?php endif; ?>
    <form method="post" action="/safeguarding/desk.php?id=<?= (int) $open['id'] ?>">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="op" value="act"><input type="hidden" name="id" value="<?= (int) $open['id'] ?>">
      <div class="row">
        <label>Record <select name="status"><option value="seen">A note</option><option value="referred">Referred on (say to whom)</option><option value="closed">Closed (say the outcome)</option></select></label>
      </div>
      <label>What was done, and why <textarea name="note" rows="3" required minlength="10"></textarea></label>
      <button type="submit">Record</button>
    </form>
  </section>
<?php elseif ($openId > 0): ?>
  <p class="flash bad" role="alert">That concern is not one you may open.</p>
<?php endif; ?>

  <section class="panel" aria-labelledby="h-q">
    <h2 id="h-q">Concerns sent to you</h2>
<?php if (!$queue): ?>
    <p class="sub">None.</p>
<?php else: ?>
    <table>
      <thead><tr><th>Case</th><th>About</th><th>Reported</th><th>Status</th></tr></thead>
      <tbody>
<?php foreach ($queue as $c): ?>
        <tr><td><a href="/safeguarding/desk.php?id=<?= (int) $c['id'] ?>"><?= e((string) $c['case_no']) ?></a></td>
            <td><?= e(Safeguarding::CATEGORIES[(string) $c['category']] ?? '') ?><?= (string) $c['route'] === 'director' ? ' · post-holder' : '' ?></td>
            <td><?= e(substr((string) $c['created_at'], 0, 10)) ?><?= (string) $c['escalated_at'] !== '' ? ' · escalated' : '' ?></td>
            <td><span class="tag <?= $c['status'] === 'open' ? 'open' : '' ?>"><?= e(Safeguarding::STATUSES[(string) $c['status']] ?? (string) $c['status']) ?></span></td></tr>
<?php endforeach; ?>
      </tbody>
    </table>
<?php endif; ?>
  </section>

<?php if (in_array($role, ['lead', 'deputy'], true)): ?>
  <section class="panel" aria-labelledby="h-m">
    <h2 id="h-m">A pairing's messages</h2>
    <p class="sub">Mentors and mentees are told the safeguarding lead can read their messages. Give the pairing number and why; the read is recorded.</p>
    <form method="post" action="/safeguarding/desk.php">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="op" value="messages">
      <div class="row"><label>Pairing number <input name="mentorship_id" inputmode="numeric" required></label><label>Why <input name="reason" required minlength="10"></label></div>
      <button type="submit">Read</button>
    </form>
<?php if ($msgs): ?>
    <table style="margin-top:.8rem">
      <thead><tr><th>From</th><th>Message</th><th>When</th></tr></thead>
      <tbody>
<?php foreach ($msgs['messages'] as $m): ?>
        <tr><td><?= e($name((int) $m['sender_id'])) ?></td><td><?= e((string) $m['body']) ?></td><td><?= e(substr((string) $m['created_at'], 0, 16)) ?></td></tr>
<?php endforeach; ?>
<?php if (!$msgs['messages']): ?><tr><td colspan="3" class="sub">No messages.</td></tr><?php endif; ?>
      </tbody>
    </table>
<?php endif; ?>
  </section>
<?php endif; ?>

<?php if ($isSuper): ?>
  <section class="panel" aria-labelledby="h-r">
    <h2 id="h-r">Who takes concerns</h2>
    <p class="sub">Name a lead, a deputy and a director (who takes allegations against people who hold a post). Use the member number; 0 clears it.</p>
<?php foreach (Safeguarding::ROLES as $r => $label): ?>
    <form method="post" action="/safeguarding/desk.php" class="row" style="align-items:flex-end">
      <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="op" value="role"><input type="hidden" name="role" value="<?= e($r) ?>">
      <label><?= e($label) ?> — now <?= e($name($roles[$r])) ?> <input name="user_id" inputmode="numeric" value="<?= (int) $roles[$r] ?>"></label>
      <div style="flex:0"><button type="submit">Save</button></div>
    </form>
<?php endforeach; ?>
  </section>
<?php endif; ?>
  <p><a href="/portal/">Back to the portal</a></p>
</main>
</body>
</html>
