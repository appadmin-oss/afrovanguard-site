<?php
/**
 * tests/communitypage.test.php — Team Chat on its own page, /community/.
 *
 * Org members get the chat, full screen; everyone else is sent where they
 * were sent before (the Community feed in the portal, or sign-in); the
 * portal's Team Chat link, its tab and every #chat link go to the page; and
 * the emails and @mention notices link there.
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/Community.php';
require_once AV_ROOT . '/lib/PortalNav.php';

reset_users();
$db = Database::pdo();
$db->exec("UPDATE lms_users SET email = 'ada@afrovanguard.org.ng' WHERE id = 1");
$db->exec("UPDATE lms_users SET email = 'bode@gmail.com' WHERE id = 2");

$actAs = function (?int $id) use ($db): void {
    $r = new ReflectionClass('LmsAuth');
    $u = null;
    if ($id !== null) { $st = $db->prepare('SELECT * FROM lms_users WHERE id = ?'); $st->execute([$id]); $u = $st->fetch(PDO::FETCH_ASSOC) ?: null; }
    $r->setStaticPropertyValue('checked', true);
    $r->setStaticPropertyValue('cache', $u);
};

/* ── who gets what ─────────────────────────────────────────────────────── */
$actAs(1);
$html = render_page(AV_ROOT . '/community/index.php');
ck('page: an org member gets Team Chat', str_contains($html, '<title>Team Chat') && str_contains($html, 'id="teamChat"'));
ck('page: the chat is the whole page — its own bar, not the portal shell', str_contains($html, 'class="tcp-bar"') && !str_contains($html, 'id="avpSide"') && !str_contains($html, 'id="todoPop"'));
ck('page: the chat view is shown at once (chat-panel.js starts on body.tcp)', str_contains($html, 'id="view-chat"') && !preg_match('~id="view-chat"[^>]*hidden~', $html)
   && str_contains((string) file_get_contents(AV_ROOT . '/portal/chat-panel.js'), "document.body.classList.contains('tcp')"));
ck('page: the chat\'s script, its page script and stylesheet load', str_contains($html, '/portal/chat-panel.js') && str_contains($html, '/community/chat-page.js') && str_contains($html, '/community/chat-page.css'));
ck('page: the CSRF token and the reader\'s initials reach the chat', (bool) preg_match('~id="teamChat" data-csrf="[^"]{16,}" data-me="A"~', $html));
ck('page: a way back to the portal', str_contains($html, 'href="/portal/"'));
ck('page: the message box asks plainly, "Message #general"', str_contains($html, 'data-ph="Message #general"'));
ck('page: not indexed', str_contains($html, 'noindex'));
ck('page: the top bar has the way back, one search field for the chat, and Portal', (bool) preg_match('~<header class="tcp-bar">.*?<a class="tcp-back" href="/portal/".*?<div class="tc-search tcp-search">.*?id="tcSearch".*?class="tcp-portal" href="/portal/".*?</header>~s', $html)
   && substr_count($html, 'id="tcSearch"') === 1);
ck('page: "New channel" leads the sidebar (shown to admins by the chat script)', (bool) preg_match('~<aside class="tc-rail"[^>]*>\s*<button type="button" class="tc-addch" id="tcAddChannel" hidden>~', $html) && str_contains($html, '<span>New channel</span>'));
ck('page: the member list sits behind a members button, closed to start', str_contains($html, 'id="tcMembersBtn" aria-controls="tcMembers" aria-expanded="false"')
   && str_contains($html, 'id="tcMemberCount"'));
$pjs = (string) file_get_contents(AV_ROOT . '/community/chat-page.js');
$pcss = (string) file_get_contents(AV_ROOT . '/community/chat-page.css');
ck('page: the members button opens and closes the list, and remembers it', str_contains($pjs, "body.classList.toggle('tcp-members', on)") && str_contains($pjs, "setAttribute('aria-expanded'")
   && str_contains($pjs, 'av_chat_members') && str_contains($pjs, '.tc-mem-x'));
ck('page: the member list has its own header with a Close button', str_contains((string) file_get_contents(AV_ROOT . '/portal/chat-panel.js'), 'class="tc-mem-x" aria-label="Close members"'));
ck('page: laid out like Google Chat — cards on a tinted page, list hidden until asked, newest at the bottom', str_contains($pcss, '.tcp .tc-members { display:none;')
   && str_contains($pcss, '.tcp.tcp-members .tc-members { display:block; }') && str_contains($pcss, '.tcp .tc-stream > :first-child { margin-top:auto; }')
   && str_contains($pcss, '--gc-bg:') && str_contains($pcss, '.tcp .tc-main { border-radius:20px;'));
ck('page: each channel gets its own colour tile', str_contains((string) file_get_contents(AV_ROOT . '/portal/chat-panel.js'), "style=\"--hue:'+hueOf(c.key)"));

$html = render_page(AV_ROOT . '/community/index.php', ['space' => 'Book-Club!']);
ck('page: a ?space= link still opens that Community space in the portal', str_contains($html, '/portal/?space=book-club#community') && !str_contains($html, 'id="teamChat"'));

$actAs(2);
$html = render_page(AV_ROOT . '/community/index.php');
ck('page: a signed-in non-member goes to the Community feed, never the chat', str_contains($html, '/portal/#community') && !str_contains($html, 'id="teamChat"'));

$actAs(null);
$html = render_page(AV_ROOT . '/community/index.php');
ck('page: signed out goes to sign-in and back to the chat', str_contains($html, '/login?next=' . rawurlencode('/community/')) && !str_contains($html, 'id="teamChat"'));

/* ── the portal points there ───────────────────────────────────────────── */
ck('portal: Team Chat links to /community/', PortalNav::href('chat') === '/community/' && PortalNav::href('tasks') === '#tasks');
ck('portal: Team Chat is no longer drawn inside the portal', !in_array('chat', PortalNav::views(['org' => true]), true) && !is_file(AV_ROOT . '/portal/views/chat.php'));
ck('portal: still in the member\'s menu and phone tabs', PortalNav::visible('chat', ['org' => true]) && in_array('chat', array_column(PortalNav::tabs(['org' => true]), 0), true));
$idx = (string) file_get_contents(AV_ROOT . '/portal/index.php');
ck('portal: menu, tabs and sheet take the section\'s own address', substr_count($idx, 'PortalNav::href($id)') >= 4 && !str_contains($idx, '/portal/chat-panel.js'));
$avp = (string) file_get_contents(AV_ROOT . '/portal/avp.js');
ck('portal: #chat (old links, the palette) goes to /community/', str_contains($avp, "var EXTERNAL = { chat: '/community/' }") && str_contains($avp, 'if (EXTERNAL[name]) { location.assign(EXTERNAL[name]); return; }'));
ck('portal: the menu still shows unread channels', str_contains($idx, '/portal/chat-badge.js') && str_contains((string) file_get_contents(AV_ROOT . '/portal/chat-badge.js'), 'av_chat_seen'));

/* ── links out ─────────────────────────────────────────────────────────── */
foreach (['lib/Community.php', 'lib/CommunityMail.php', 'community/api.php', 'lib/workspace.php'] as $f) {
    $src = (string) file_get_contents(AV_ROOT . '/' . $f);
    ck('links: ' . $f . ' sends people to /community/, not /portal/#chat', !str_contains($src, '/portal/#chat') && str_contains($src, '/community/'));
}

/* ── modelled on Slack (desktop) and WhatsApp / Slack mobile (phone) ──── */
$css = (string) file_get_contents(AV_ROOT . '/community/chat-page.css');
$pjs = (string) file_get_contents(AV_ROOT . '/community/chat-page.js');
$cjs = (string) file_get_contents(AV_ROOT . '/portal/chat-panel.js');
ck('layout: the page is the screen\'s height, so the message box sits at the bottom', str_contains($css, 'height:100dvh') && str_contains($css, '.tcp .tc { height:100%'));
ck('phone: the channel list is the home screen; a channel opens full screen', str_contains($css, '.tcp-list .tc-main { display:none; }') && str_contains($css, '.tcp:not(.tcp-list) .tc-rail')
   && str_contains($pjs, "if (PHONE.matches && !wanted()) showList();"));
ck('phone: a back arrow, and the phone\'s Back, return to the list (#c=<channel>)', str_contains($pjs, "'aria-label', 'All channels'") && str_contains($pjs, "history.pushState({ tcp: 1 }, '', '#c=' + key)") && str_contains($pjs, "window.addEventListener('popstate'"));
ck('phone: each channel shows its latest message, who sent it and when', str_contains($cjs, 'tc-ch-prev') && str_contains($cjs, 'function whenShort(') && str_contains($css, '.tcp .tc-ch-prev { display:block;'));
ck('messages: others left with a round avatar and their name in their colour, above a bubble with a tail', str_contains($css, '.tcp .tc-avatar { width:32px; height:32px; border-radius:50%;')
   && str_contains($css, 'background:var(--gc-bubble); border:0; border-radius:16px;') && str_contains($css, '.tcp .tc-msg.is-first:not(.is-me) .tc-text { border-top-left-radius:4px; }')
   && str_contains($css, '.tcp .tc-name { font-size:0.8125rem; font-weight:700; color:var(--name); }'));
ck('messages: the time sits inside the bubble, WhatsApp-style', str_contains($cjs, "'<span class=\"tc-stamp\">'") && str_contains($css, '.tcp .tc-stamp { float:right;'));
ck('identity: the brand serif for titles, one icon per channel, gold dot paper behind the messages', str_contains($css, '--gc-serif:var(--av-serif') && str_contains($cjs, 'function chIcon(key, priv)')
   && str_contains($css, 'background-image:radial-gradient(var(--gc-dot)'));
ck('phone: All / Unread chips; a channel loaded behind the list is not marked read until opened', str_contains($pjs, "data-f=\"unread\"") && str_contains($css, '.tcp-only-unread .tc-channels li:not(:has(.has-unread)) { display:none; }')
   && str_contains($cjs, "function viewing(){ return !document.body.classList.contains('tcp-list'); }") && str_contains($pjs, "new Event('tcp:view')"));
ck('yours on the right in a warm tint, with no name or avatar', str_contains($css, '.tcp .tc-msg.is-me { flex-direction:row-reverse; }') && str_contains($css, '.tcp .tc-msg.is-me .tc-msg-l, .tcp .tc-msg.is-me .tc-msg-h { display:none; }')
   && str_contains($css, '.tcp .tc-msg.is-me .tc-text { background:var(--gc-mine); }'));
ck('message box: one rounded field — Aa, text, Send; formatting behind Aa', str_contains($pjs, "aa.className = 'tc-aa'") && str_contains($css, '.tcp .tc-compose--float.is-fmt .tc-fmtbar { display:flex; }') && str_contains($css, 'border-radius:50%; justify-content:center;'));
ck('message box: Send is gold, and dims until there is something to send', str_contains($css, ':has(.tc-rte.is-empty):not(.is-editing) .tc-send { background:var(--gc-field); color:var(--muted-2);'));
ck('message box: clears the phone\'s home bar', str_contains($css, 'env(safe-area-inset-bottom)'));
ck('a plain centred date line between days, as Google Chat', str_contains($css, '.tcp .tc-divider { position:static;'));
ck('touch: a tapped message shows its actions; a sticky hover does not', str_contains($css, '.tcp .tc-msg.is-tapped .tc-actions { opacity:1;') && str_contains($pjs, "classList.add('is-tapped')"));
ck('WhatsApp: an "N unread messages" bar where the member stopped reading, and the channel opens there',
   str_contains($cjs, "'<div class=\"tc-newdiv\" id=\"tcNewDiv\">") && str_contains($cjs, "render('boot')") && str_contains($pjs, "getElementById('tcNewDiv')"));
ck('WhatsApp: new messages do not yank a member who is reading back; a jump button counts them',
   str_contains($cjs, 'if(away) AWAY+=added;') && str_contains($cjs, "jumpBtn.className='tc-jump'") && str_contains($css, '.tc-jump-n {'));
ck('WhatsApp: your own message always takes you to the bottom', str_contains($cjs, "if(mine) render('bottom');"));
ck('WhatsApp: swipe a message right to reply; a vertical move is a scroll', str_contains($pjs, "var sw = null, FIRE = 56, MAX = 72;") && str_contains($pjs, 'Math.abs(dy) > Math.abs(dx)')
   && str_contains($css, '.tcp .tc-msg.is-swipe-armed::before'));
ck('polish: line icons on the message actions, not emoji', str_contains($cjs, 'function actIco(k, filled)') && !str_contains($cjs, '>💬</button>') && !str_contains($cjs, '🗑'));
ck('polish: an empty channel gets a welcome, with its icon and topic', str_contains($cjs, "'<div class=\"tc-intro\">") && str_contains($css, '.tcp .tc-intro-h {'));
ck('polish: a thread closes when the channel changes', str_contains($cjs, 'function switchChannel(ch){ if(ch===CHANNEL) return; closeThread();'));
ck('polish: the thread\'s reply box is a full-width field with a gold Reply', str_contains($css, '.tcp .tc-thread-compose { display:flex; flex-direction:column; align-items:stretch;'));
ck('polish: who is online, under the channels', str_contains($cjs, "onl.id='tcOnlineNow'") && str_contains($css, '.tcp .tc-onlinenow {'));
ck('a hidden pin or settings button stays hidden', str_contains($css, '.tcp .tc-pinbtn[hidden] { display:none; }'));

/* ── the channel list's previews (lib/Community.php chatChannels) ──────── */
Community::ensure();
$db->exec("DELETE FROM community_chat");
Community::chatSend(1, "**Hello** team, the [agenda](https://example.org) is up", 'general');
$gen = array_values(array_filter(Community::chatChannels(1), fn($c) => $c['key'] === 'general'))[0] ?? [];
ck('preview: the latest message, plain text, with the sender\'s first name', ($gen['last']['who'] ?? '') === 'Ada' && ($gen['last']['text'] ?? '') === 'Hello team, the agenda is up' && ($gen['last']['at'] ?? '') !== '');

$actAs(null);
