/* community/chat-page.js — the parts of /community/ that are about the page,
 * not the chat (portal/chat-panel.js is the chat). Modelled on WhatsApp and
 * Slack mobile (docs/team-chat-design.md):
 *   - on a phone the channel list is the home screen (body.tcp-list); a
 *     channel opens full screen, its header's back arrow — or the phone's own
 *     Back — returns to the list. #c=<channel> opens that channel directly;
 *   - the message box gets an Aa button: formatting is behind it on a phone;
 *   - on a touch screen a message's actions (react, reply, save…) show when
 *     the message is tapped, since there is no hover to show them.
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
  function showConv() { body.classList.remove('tcp-list'); if (stream) stream.scrollTop = stream.scrollHeight; }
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

  /* ── the members list: opens from the header's members button ─────── */
  var memBtn = document.getElementById('tcMembersBtn');
  function setMembers(on) {
    body.classList.toggle('tcp-members', on);
    if (memBtn) memBtn.setAttribute('aria-expanded', on ? 'true' : 'false');
    try { localStorage.setItem('av_chat_members', on ? '1' : '0'); } catch (e) {}
  }
  if (memBtn) memBtn.addEventListener('click', function () { setMembers(!body.classList.contains('tcp-members')); });
  document.addEventListener('click', function (e) { if (e.target.closest('.tc-mem-x')) { setMembers(false); if (memBtn) memBtn.focus(); } });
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
})();
