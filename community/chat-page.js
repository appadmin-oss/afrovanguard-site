/* community/chat-page.js — the parts of /community/ that are about the page,
 * not the chat (portal/chat-panel.js is the chat). Modelled on WhatsApp and
 * Slack mobile (docs/team-chat-design.md):
 *   - on a phone the channel list is the home screen (body.tcp-list); a
 *     channel opens full screen, its header's back arrow — or the phone's own
 *     Back — returns to the list. #c=<channel> opens that channel directly;
 *   - the message box gets an Aa button: formatting is behind it on a phone;
 *   - on a touch screen a message's actions (react, reply, save…) show when
 *     the message is tapped, since there is no hover to show them;
 *   - swipe a message to the right to reply to it (WhatsApp's gesture).
 */
(function () {
  'use strict';
  var body = document.body,
      list = document.getElementById('tcChannels'), stream = document.getElementById('tcStream'),
      topbar = document.querySelector('#teamChat .tc-topbar'), form = document.getElementById('tcCompose'),
      input = document.getElementById('tcInput');
  var PHONE = window.matchMedia ? window.matchMedia('(max-width: 720px)') : { matches: false };

  /* ── list ⇄ conversation (phone) ─────────────────────────────────────── */
  function wanted() { var m = /^#c=([a-z0-9-]+)$/.exec(location.hash || ''); return m ? m[1] : ''; }
  function showList() { body.classList.add('tcp-list'); }
  function showConv() {
    var was = body.classList.contains('tcp-list');
    body.classList.remove('tcp-list');
    if (was) { try { document.dispatchEvent(new Event('tcp:view')); } catch (e) {} }
    if (!stream) return;
    /* Land where the member stopped reading (the "unread" bar), or at the end. */
    var nd = document.getElementById('tcNewDiv');
    if (nd) stream.scrollTop += nd.getBoundingClientRect().top - stream.getBoundingClientRect().top - 8;
    else stream.scrollTop = stream.scrollHeight;
  }
  function openChannel(key, push) {
    var b = list && list.querySelector('.tc-channel[data-ch="' + key + '"]');
    if (b && !b.classList.contains('is-on')) b.click();
    if (push && location.hash !== '#c=' + key) { try { history.pushState({ tcp: 1 }, '', '#c=' + key); } catch (e) {} }
    showConv();
  }
  if (topbar) {
    var back = document.createElement('button');
    back.type = 'button'; back.className = 'tc-convback'; back.setAttribute('aria-label', 'All channels');
    back.innerHTML = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 18l-6-6 6-6"/></svg>';
    back.addEventListener('click', function () {
      if (history.state && history.state.tcp) history.back();
      else { try { history.replaceState(null, '', location.pathname); } catch (e) {} showList(); }
    });
    topbar.insertBefore(back, topbar.firstChild);
  }
  if (list) list.addEventListener('click', function (e) {
    var b = e.target.closest('.tc-channel'); if (!b) return;
    if (PHONE.matches) openChannel(b.getAttribute('data-ch'), true);
  });
  /* A search hit or a saved item's Jump opens the conversation too. */
  document.addEventListener('click', function (e) {
    if (PHONE.matches && e.target.closest('.tc-sr, [data-jump]')) setTimeout(showConv, 0);
  });
  window.addEventListener('popstate', function () { var k = wanted(); if (k) openChannel(k, false); else if (PHONE.matches) showList(); });
  if (PHONE.matches && !wanted()) showList();
  if (wanted() && list) {   // the channel buttons arrive with the first load
    var tries = 0, t = setInterval(function () {
      if (list.querySelector('.tc-channel') || ++tries > 40) { clearInterval(t); openChannel(wanted(), false); }
    }, 150);
  }
  if (PHONE.addEventListener) PHONE.addEventListener('change', function () { if (!PHONE.matches) showConv(); });

  /* ── phone home screen: All / Unread chips above the channel list ───── */
  var rail = document.getElementById('tcpRail');
  if (rail && list) {
    var chips = document.createElement('div'); chips.className = 'tcp-chips'; chips.setAttribute('role', 'group'); chips.setAttribute('aria-label', 'Show');
    chips.innerHTML = '<button type="button" class="tcp-chip" data-f="all" aria-pressed="true">All</button>'
      + '<button type="button" class="tcp-chip" data-f="unread" aria-pressed="false">Unread</button>';
    rail.insertBefore(chips, rail.firstChild);
    var none = document.createElement('p'); none.className = 'tcp-empty-unread'; none.textContent = 'You’re all caught up.';
    rail.appendChild(none);
    chips.addEventListener('click', function (e) {
      var b = e.target.closest('.tcp-chip'); if (!b) return;
      var unread = b.getAttribute('data-f') === 'unread';
      body.classList.toggle('tcp-only-unread', unread);
      Array.prototype.forEach.call(chips.children, function (c) { c.setAttribute('aria-pressed', c === b ? 'true' : 'false'); });
    });
  }

  /* ── the members list: opens from the header's members button ─────── */
  var memBtn = document.getElementById('tcMembersBtn');
  function setMembers(on) {
    body.classList.toggle('tcp-members', on);
    if (memBtn) memBtn.setAttribute('aria-expanded', on ? 'true' : 'false');
    try { localStorage.setItem('av_chat_members', on ? '1' : '0'); } catch (e) {}
  }
  if (memBtn) memBtn.addEventListener('click', function () { setMembers(!body.classList.contains('tcp-members')); });
  document.addEventListener('click', function (e) { if (e.target.closest('.tc-mem-x')) { setMembers(false); if (memBtn) memBtn.focus(); } });
  document.addEventListener('click', function (e) { if (e.target.closest('[data-open-members]')) setMembers(true); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && body.classList.contains('tcp-members') && PHONE.matches) setMembers(false); });
  try { if (!PHONE.matches && localStorage.getItem('av_chat_members') === '1') setMembers(true); } catch (e) {}

  /* ── the Aa button ──────────────────────────────────────────────────── */
  if (form) {
    var aa = document.createElement('button');
    aa.type = 'button'; aa.className = 'tc-aa'; aa.textContent = 'Aa';
    aa.setAttribute('aria-label', 'Formatting'); aa.setAttribute('aria-pressed', 'false');
    aa.addEventListener('click', function () {
      var on = !form.classList.contains('is-fmt');
      form.classList.toggle('is-fmt', on); aa.setAttribute('aria-pressed', on ? 'true' : 'false');
      if (input) input.focus();
    });
    form.insertBefore(aa, form.firstChild);
  }

  /* ── tap to show a message's actions (touch) ────────────────────────── */
  var TOUCH = window.matchMedia && window.matchMedia('(hover: none)').matches;
  if (TOUCH && stream) stream.addEventListener('click', function (e) {
    if (e.target.closest('a, button, input, textarea, [contenteditable="true"]')) return;
    var m = e.target.closest('.tc-msg'); if (!m || m.classList.contains('is-deleted')) return;
    var was = m.classList.contains('is-tapped');
    Array.prototype.forEach.call(stream.querySelectorAll('.tc-msg.is-tapped'), function (x) { x.classList.remove('is-tapped'); });
    if (!was) m.classList.add('is-tapped');
  });

  /* ── swipe right to reply (touch) ───────────────────────────────────────
     The message follows the finger (up to 72px) with a reply arrow behind it;
     let go past 56px and its thread opens, as WhatsApp's swipe-to-reply does.
     A mostly vertical move is a scroll and is left alone. */
  if (TOUCH && stream) {
    var sw = null, FIRE = 56, MAX = 72;
    stream.addEventListener('touchstart', function (e) {
      var m = e.target.closest('.tc-msg');
      if (!m || e.touches.length !== 1 || m.classList.contains('is-deleted') || !m.querySelector('[data-act="reply"]')) { sw = null; return; }
      sw = { m: m, x: e.touches[0].clientX, y: e.touches[0].clientY, dx: 0, on: false };
    }, { passive: true });
    stream.addEventListener('touchmove', function (e) {
      if (!sw) return;
      var dx = e.touches[0].clientX - sw.x, dy = e.touches[0].clientY - sw.y;
      if (!sw.on) {
        if (Math.abs(dy) > 10 && Math.abs(dy) > Math.abs(dx)) { sw = null; return; }   // a scroll
        if (dx < 10) return;
        sw.on = true; sw.m.classList.add('is-swiping');
      }
      sw.dx = Math.max(0, Math.min(MAX, dx));
      sw.m.style.transform = 'translateX(' + sw.dx + 'px)';
      sw.m.classList.toggle('is-swipe-armed', sw.dx >= FIRE);
    }, { passive: true });
    function endSwipe() {
      if (!sw) return;
      var m = sw.m, fire = sw.on && sw.dx >= FIRE; sw = null;
      m.classList.remove('is-swiping', 'is-swipe-armed'); m.style.transform = '';
      if (fire) {
        if (navigator.vibrate) { try { navigator.vibrate(12); } catch (e) {} }
        var r = m.querySelector('[data-act="reply"]'); if (r) r.click();
      }
    }
    stream.addEventListener('touchend', endSwipe);
    stream.addEventListener('touchcancel', endSwipe);
  }
})();
