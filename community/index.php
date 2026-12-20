<?php
/**
 * community/index.php — Team Chat, on a page of its own.
 *
 * The chat used to be one view inside the member portal, in a box under a
 * heading, with the portal's menu, To-do pill and tab bar around it; on a
 * phone the message box sat below the fold and the To-do pill covered Send.
 * Here it has the whole screen: a slim bar (back to the portal, the title,
 * on a phone the channel list is the home screen), then the chat filling
 * the rest, so the message box is always at the bottom of the screen.
 *
 * Who gets what:
 *   - org members (an @afrovanguard.org.ng account, Community::canChat) get
 *     the chat;
 *   - anyone else signed in, and any ?space= link (a Community space, not a
 *     chat channel), goes to the Community feed in the portal, as this
 *     address did before;
 *   - nobody signed in goes to sign-in, and comes back here.
 *
 * The markup is partials/team-chat.php, the script portal/chat-panel.js and
 * the API portal/chat.php — the ones the portal view used.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/partials.php';
require_once AV_ROOT . '/lib/Community.php';

$space = ($_GET['space'] ?? '') !== '' ? preg_replace('/[^a-z0-9\-]/', '', strtolower((string) $_GET['space'])) : '';
$feed  = '/portal/' . ($space !== '' ? '?space=' . rawurlencode($space) : '') . '#community';

$u = LmsAuth::user();
$go = null;
if (!$u) $go = '/login?next=' . rawurlencode($space !== '' ? $feed : '/community/');
elseif ($space !== '' || !Community::canChat((int) $u['id'])) $go = $feed;
if ($go !== null) {
    if (!headers_sent()) header('Location: ' . $go, true, 302);
    echo '<!doctype html><meta charset="utf-8"><title>Community — Afrovanguard</title>'
       . '<meta http-equiv="refresh" content="0;url=' . e($go) . '">'
       . '<p style="font-family:system-ui;margin:3rem"><a href="' . e($go) . '">Continue →</a></p>';
    return;
}
MemberVisits::touch((int) $u['id'], 'chat');   // lib/MemberVisits.php

$collabCsrf = av_csrf_token();
$parts      = preg_split('/\s+/', trim((string) $u['name'])) ?: [];
$pInitials  = strtoupper(substr((string) ($parts[0] ?? 'A'), 0, 1) . substr((string) ($parts[1] ?? ''), 0, 1)) ?: 'A';
$ptheme     = (string) ($_COOKIE['av_portal_theme'] ?? 'light');
if (!in_array($ptheme, ['light', 'dark', 'auto'], true)) $ptheme = 'light';

render_head([
    'title'      => 'Team Chat — Afrovanguard',
    'desc'       => 'Afrovanguard Team Chat: channels, threads and @mentions for the team.',
    'canonical'  => rtrim(SITE_URL, '/') . '/community/',
    'robots'     => 'noindex, nofollow',
    'chrome'     => 'app', /* its own shell, like the portal; not the site's menu */
    'body_class' => 'portal-app tcp' . ($ptheme === 'dark' ? ' is-dark' : ($ptheme === 'auto' ? ' is-auto' : '')),
    'css'        => ['/assets/site/av-tokens.css', '/portal/portal.css', '/community/chat-page.css'],
]);
?>
<?php if ($ptheme === 'auto'): ?>
<script>if (window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches) document.body.classList.add('is-dark');</script>
<?php endif; ?>
<div class="tcp-app">
  <header class="tcp-bar">
    <a class="tcp-back" href="/portal/" aria-label="Back to your portal" title="Back to your portal">
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>
      <img src="/assets/site/av-seal-96.png" alt="" width="32" height="32">
    </a>
    <h1 class="tcp-title">Team Chat</h1>
    <div class="tc-search tcp-search">
      <svg class="tc-search-ico" width="15" height="15" viewBox="0 0 24 24" fill="none"><circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="1.9"/><path d="m20 20-3.5-3.5" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/></svg>
      <input type="search" id="tcSearch" placeholder="Search in Team Chat" aria-label="Search messages" autocomplete="off">
      <div class="tc-search-results" id="tcSearchResults" hidden></div>
    </div>
    <a class="tcp-portal" href="/portal/">Portal</a>
    <span class="tcp-me" aria-hidden="true"><?= e($pInitials) ?></span>
  </header>
  <main class="tcp-main" id="main-content" tabindex="-1">
    <div id="view-chat" data-view="chat" class="tcp-view">
<?php require AV_ROOT . '/partials/team-chat.php'; ?>
    </div>
  </main>
</div>
<script src="<?= e(av_asset('/portal/chat-panel.js')) ?>" defer></script>
<script src="<?= e(av_asset('/community/chat-page.js')) ?>" defer></script>
</body>
</html>
