/* community/chat-page.js — the parts of /community/ that are about the page,
 * not the chat (portal/chat-panel.js is the chat):
 *   - on a phone the channel list is a drawer: the bar's Channels button opens
 *     it, choosing a channel, the scrim or Esc closes it, focus goes back;
 *   - the Channels button shows a dot while another channel has unread messages;
 *   - on a touch screen a message's actions (react, reply, save…) show when the
 *     message is tapped, since there is no hover to show them.
 */
(function () {
  'use strict';
  var body = document.body, btn = document.getElementById('tcpChannelsBtn'),
      rail = document.getElementById('tcpRail'), scrim = document.getElementById('tcpScrim'),
      dot = document.getElementById('tcpUnreadDot'), list = document.getElementById('tcChannels'),
      stream = document.getElementById('tcStream');
  var PHONE = window.matchMedia ? window.matchMedia('(max-width: 720px)') : { matches: false };

  function open() {
    if (!rail || !PHONE.matches) return;
    body.classList.add('tcp-rail-open'); if (scrim) scrim.hidden = false;
    if (btn) btn.setAttribute('aria-expanded', 'true');
    var first = rail.querySelector('.tc-channel.is-on') || rail.querySelector('.tc-channel, input');
    if (first) try { first.focus({ preventScroll: true }); } catch (e) {}
  }
  function close(back) {
    if (!body.classList.contains('tcp-rail-open')) return;
    body.classList.remove('tcp-rail-open'); if (scrim) scrim.hidden = true;
    if (btn) { btn.setAttribute('aria-expanded', 'false'); if (back) btn.focus(); }
  }
  if (btn) btn.addEventListener('click', function () { body.classList.contains('tcp-rail-open') ? close(true) : open(); });
  if (scrim) scrim.addEventListener('click', function () { close(true); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(true); });
  if (rail) rail.addEventListener('click', function (e) {
    if (e.target.closest('.tc-channel, .tc-sr, #tcSavedBtn, #tcCatchup')) setTimeout(function () { close(false); }, 0);
  });
  if (PHONE.addEventListener) PHONE.addEventListener('change', function () { if (!PHONE.matches) close(false); });

  /* The unread dot: chat-panel.js marks a channel with .tc-unread. */
  if (list && dot && window.MutationObserver) {
    var sync = function () { dot.hidden = !list.querySelector('.tc-unread'); };
    new MutationObserver(sync).observe(list, { childList: true, subtree: true }); sync();
  }

  /* Tap to show a message's actions on a touch screen. */
  var TOUCH = window.matchMedia && window.matchMedia('(hover: none)').matches;
  if (TOUCH && stream) stream.addEventListener('click', function (e) {
    if (e.target.closest('a, button, input, textarea, [contenteditable="true"]')) return;
    var m = e.target.closest('.tc-msg'); if (!m || m.classList.contains('is-deleted')) return;
    var was = m.classList.contains('is-tapped');
    Array.prototype.forEach.call(stream.querySelectorAll('.tc-msg.is-tapped'), function (x) { x.classList.remove('is-tapped'); });
    if (!was) m.classList.add('is-tapped');
  });
})();
