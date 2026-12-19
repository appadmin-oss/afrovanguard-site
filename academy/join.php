<?php
/**
 * academy/join.php?token=… — accept an invitation to a course's teaching team.
 *
 * The link is emailed by lib/CourseInvites (it works once and expires). What
 * the page offers depends on who opens it:
 *   - the link is unknown, used, revoked or expired → say so, and who to ask;
 *   - signed in with the invited email → one button: accept;
 *   - signed in with another email → say so (sign out first);
 *   - signed out, and an account uses the invited email (or it is an
 *     organisation address, which signs in with Google) → sign in, then back here;
 *   - signed out, no account → choose a name and password; the account is
 *     created already verified (the link proved the address).
 * Accepting lands on that course's teach console with the role applied.
 * Every POST is same-origin, CSRF-checked and rate-limited.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once __DIR__ . '/_avcw.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');   // the token is in this page's address
$token = preg_replace('/[^a-f0-9]/', '', strtolower((string) ($_POST['token'] ?? $_GET['token'] ?? '')));
$self = academy_url('join.php?token=' . $token);
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    require_same_origin();
    if (!av_rate_ok('academy_join', 10, 900)) $error = 'Too many attempts. Wait a few minutes and try again.';
    elseif (!av_csrf_valid((string) ($_POST['csrf'] ?? ''))) $error = 'Your session expired. Reload the page and try again.';
    else {
        $me = LmsAuth::user();
        $invPre = CourseInvites::lookup($token);   // Phase 3: a panel examiner's invitation lands on "My panels"
        $r = $me ? CourseInvites::accept($token, (int) $me['id'])
                 : CourseInvites::acceptNew($token, (string) ($_POST['name'] ?? ''), (string) ($_POST['password'] ?? ''));
        if (!empty($r['ok'])) {
            if ($invPre && PanelReview::inviteIsForPanel((int) $invPre['id'])) { header('Location: ' . academy_url('panels.php') . '?joined=1', true, 303); exit; }
            header('Location: ' . academy_url('teach/' . $r['course']['slug'] . '/') . '?joined=1', true, 303);
            exit;
        }
        $error = (string) ($r['error'] ?? 'That did not work.');
    }
}

$inv = $token !== '' ? CourseInvites::lookup($token) : null;
$me = LmsAuth::user();
$hasAccount = $inv ? (bool) (new LmsRepository())->findUserByEmail((string) $inv['email']) : false;
$orgGoogle = $inv && GoogleAuth::configured() && LmsAuth::isOrgEmail((string) $inv['email']);

avcw_open([
    'title' => 'Join a teaching team · Afrovanguard Academy',
    'canonical' => rtrim(SITE_URL, '/') . '/academy/join.php', 'private' => true,
    'crumbs' => [['Academy', '/academy/'], ['Join a teaching team', null]],
]);
?>
<header class="avcw-head">
  <div class="avac-eyebrow">Teaching team</div>
<?php if (!$inv): ?>
  <h1 class="avcw-h1">This invitation can’t be used</h1>
  <p class="avcw-lede">The link has expired, was replaced by a newer one, was withdrawn or has already been used. Ask the course lead or an Academy admin to send it again.</p>
</header>
<?php else: $role = CourseTeam::label((string) $inv['role']); ?>
  <h1 class="avcw-h1">Join <?= e((string) $inv['course']['title']) ?></h1>
  <p class="avcw-lede">You’re invited as <strong><?= e($role) ?></strong>. <?= e(CourseTeam::ROLE_HELP[(string) $inv['role']] ?? '') ?></p>
</header>
<?php if ($error !== ''): ?><p class="avcw-msg is-err" role="alert"><?= e($error) ?></p><?php endif; ?>
<?php if ($me && strtolower((string) $me['email']) === strtolower((string) $inv['email'])): ?>
<form method="post" action="<?= e($self) ?>" class="avcw-form">
  <input type="hidden" name="csrf" value="<?= e(av_csrf_token()) ?>"><input type="hidden" name="token" value="<?= e($token) ?>">
  <p>Signed in as <?= e((string) $me['email']) ?>.</p>
  <button type="submit" class="avac-btn">Accept and open the course</button>
</form>
<?php elseif ($me): ?>
<p role="alert">This invitation is for <strong><?= e((string) $inv['email']) ?></strong>, and you are signed in as <?= e((string) $me['email']) ?>. Sign out, then open the link again.</p>
<?php elseif ($hasAccount || $orgGoogle): ?>
<p>An account <?= $orgGoogle && !$hasAccount ? 'for' : 'already uses' ?> <strong><?= e((string) $inv['email']) ?></strong><?= $orgGoogle ? ' signs in with Google' : '' ?>. Sign in, and you’ll come back here to accept.</p>
<p><a class="avac-btn" href="/login?next=<?= e(rawurlencode('/academy/join.php?token=' . $token)) ?>">Sign in to accept</a></p>
<?php else: ?>
<form method="post" action="<?= e($self) ?>" class="avcw-form">
  <input type="hidden" name="csrf" value="<?= e(av_csrf_token()) ?>"><input type="hidden" name="token" value="<?= e($token) ?>">
  <p>Create your Academy account for <strong><?= e((string) $inv['email']) ?></strong>.</p>
  <label class="avcw-field"><span>Your name</span><input name="name" required maxlength="120" autocomplete="name" value="<?= e((string) ($_POST['name'] ?? '')) ?>"></label>
  <label class="avcw-field"><span>Choose a password</span><input type="password" name="password" required minlength="8" autocomplete="new-password"></label>
  <button type="submit" class="avac-btn">Create account and join</button>
</form>
<?php endif; ?>
<?php endif; ?>
<?php avcw_close();
