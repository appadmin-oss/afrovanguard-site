<?php
/**
 * oauth/authorize.php — "Allow this app to use your Afrovanguard account?"
 * (lib/McpOAuth.php, ADR 0024).
 *
 *   GET   checks the request, sends a signed-out visitor to sign in and back,
 *         then shows which app is asking and where it will send them.
 *   POST  (CSRF, same origin) Allow → a one-use code back to the app; Cancel →
 *         access_denied back to the app.
 * Framing is refused by the site's CSP (frame-ancestors 'self').
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$q = $post ? $_POST : $_GET;
$keys = ['response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope', 'resource'];
$params = array_intersect_key(array_map('strval', array_filter($q, 'is_scalar')), array_flip($keys));
$req = McpOAuth::checkRequest($params);

/* Back to the app after the form. Not a 302: the site's CSP (form-action 'self' …) applies to where a
   form's redirect lands, and the browser refuses to land on claude.ai. A page that moves on by itself
   is a plain navigation, which form-action does not govern (ADR 0167). */
$back = static function (string $url): void {
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    header('Referrer-Policy: no-referrer');
    $h = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex">',
         '<meta http-equiv="refresh" content="0;url=', $h, '"><title>Returning to the app</title></head>',
         '<body style="font-family:system-ui,sans-serif;max-width:32rem;margin:15vh auto;padding:0 1rem">',
         '<p>Returning you to the app…</p><p><a href="', $h, '">Continue</a> if nothing happens.</p></body></html>';
    exit;
};
$fail = static function (string $msg): void {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg, "\n";
    exit;
};
if (!$req['ok']) {
    if (empty($req['redirect'])) $fail($req['error']);
    header('Location: ' . McpOAuth::redirectWith($req['redirect_uri'], ['error' => $req['error'], 'state' => $req['state']]));
    exit;
}

$u = LmsAuth::user();
if (!$u) {
    header('Location: /login/?next=' . rawurlencode('/oauth/authorize.php?' . http_build_query($params)));
    exit;
}

if ($post) {
    require_same_origin();
    if (!av_csrf_valid((string) ($_POST['csrf'] ?? ''))) $fail('This page expired. Go back to the app and connect again.');
    if (!av_rate_ok_for('oauth_allow', (string) $u['id'], 30, 3600)) $fail('Too many connections in the last hour. Try again later.');
    if ((string) ($_POST['decision'] ?? '') !== 'allow') $back(McpOAuth::redirectWith($req['redirect_uri'], ['error' => 'access_denied', 'state' => $req['state']]));
    $code = McpOAuth::issueCode((int) $u['id'], (string) $req['client']['client_id'], $req['redirect_uri'], $req['challenge']);
    AdminAudit::log('meetings', 'oauth_connect', 'user:' . (int) $u['id'], 'Connected ' . $req['client']['client_name'] . ' (' . parse_url($req['redirect_uri'], PHP_URL_HOST) . ')', null, (string) $u['email']);
    $back(McpOAuth::redirectWith($req['redirect_uri'], ['code' => $code, 'state' => $req['state']]));
}

$host = (string) parse_url($req['redirect_uri'], PHP_URL_HOST);
$canPost = MeetingDiary::canPost($u);
$canWrite = MeetingDiary::canWrite($u);
render_head(['title' => 'Connect an app · Afrovanguard', 'desc' => 'Allow an app to use your Afrovanguard account.', 'robots' => 'noindex, nofollow', 'css' => ['/oauth/oauth.css']]);
render_nav('');
?>
<main id="main" class="oa-wrap">
  <section class="oa-card" aria-labelledby="oa-h">
    <h1 id="oa-h">Allow <?= e($req['client']['client_name']) ?> to use your account?</h1>
    <p>You are signed in as <strong><?= e((string) $u['name']) ?></strong> (<?= e((string) $u['email']) ?>).</p>
    <p>It will be able to, as you:</p>
    <ul>
      <li>post meeting diaries to your Diary, file them by type and year, and share them with the people who attended;</li>
      <li>record who attended<?= $canPost ? '' : ' the meetings you post' ?>, and turn their action items into tasks for the people named;</li>
      <li>add corrections and follow-ups to <?= $canPost ? 'meetings already posted' : 'the meetings you posted' ?>;</li>
      <li>look up members by name<?= $canPost ? ' or email' : '' ?>;</li>
      <li>read <?= $canPost ? 'every meeting' : 'the meetings you posted or attended' ?> and their open action items.</li>
    </ul>
    <?php if (!$canWrite): ?>
    <p class="oa-note">You can connect and read the meetings you attended. Posting needs an @afrovanguard.org.ng address with a confirmed email, or a membership an admin has verified.</p>
    <?php elseif (!$canPost): ?>
    <p class="oa-note">Attendance you record is kept, and counts toward commitment once the secretariat records it too.</p>
    <?php endif; ?>
    <p>After you allow it, you go back to <strong><?= e($host) ?></strong>. You can disconnect it any time from <a href="/oauth/connections.php">Connected apps</a>.</p>
    <form method="post" action="/oauth/authorize.php" class="oa-actions">
      <input type="hidden" name="csrf" value="<?= e(av_csrf_token()) ?>">
      <?php foreach ($params as $k => $v): ?><input type="hidden" name="<?= e($k) ?>" value="<?= e($v) ?>"><?php endforeach; ?>
      <button class="btn btn-primary" type="submit" name="decision" value="allow">Allow access</button>
      <button class="btn" type="submit" name="decision" value="deny">Cancel connection</button>
    </form>
  </section>
</main>
<?php render_footer();
