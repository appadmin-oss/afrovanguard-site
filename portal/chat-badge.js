/* portal/chat-badge.js — the unread count on the portal's Team Chat link.
   Team Chat has its own page now (/community/); this keeps the menu telling
   a member how many channels have messages they have not read. It reads the
   same per-channel "last seen" store as portal/chat-panel.js (av_chat_seen),
   with a message-less poll of portal/chat.php every 30 seconds. */
(function () {
  'use strict';
  var links = document.querySelectorAll('a[data-view="chat"], a[data-goto="chat"]');
  if (!links.length) return;
  function seen() { try { return JSON.parse(localStorage.getItem('av_chat_seen') || '{}'); } catch (e) { return {}; } }
  function paint(n) {
    Array.prototype.forEach.call(links, function (link) {
      var b = link.querySelector('.tcb-badge');
      if (n > 0) { if (!b) { b = document.createElement('span'); b.className = 'pnav-badge tcb-badge'; link.appendChild(b); } b.textContent = n; b.hidden = false; }
      else if (b) b.hidden = true;
    });
  }
  function check() {
    if (document.hidden) return;
    fetch('/portal/chat.php?action=poll&channel=general&since=999999999', { credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) return; var s = seen();
        paint((d.channels || []).filter(function (c) { return c.last_id > (s[c.key] || 0); }).length);
      }).catch(function () {});
  }
  check(); setInterval(check, 30000);
  document.addEventListener('visibilitychange', check);
})();
