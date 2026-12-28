/* portal/affirmation.js — Daily Alignment on Today (portal/views/today.php, lib/Alignment.php):
   "I affirm. I act. I grow.", sharing the affirmation (the phone's share sheet with the card
   picture where it can, else the share menu: WhatsApp, X, Facebook, the picture, the link),
   copying it, and the folded-away action, weekly reflection and focus. */
(function () {
  'use strict';
  var sec = document.querySelector('.hv-aff[data-csrf]');
  if (!sec) return;
  var msg = sec.querySelector('.hv-aff-msg');
  function say(t) { if (msg) msg.textContent = t; }
  function send(body) {
    return fetch('/portal/alignment.php', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': sec.getAttribute('data-csrf') || '' },
      body: JSON.stringify(body) }).then(function (r) { return r.json(); }, function () { return { ok: false, error: 'That did not save. Check your connection.' }; });
  }
  function mine() { var i = document.getElementById('hvAffMine'); return i ? i.value : ''; }

  /* "I affirm. I act. I grow.": one press, with today's action if they wrote one. */
  var ackBtn = document.getElementById('hvAffAckBtn');
  /* The one-line bar under the greeting says "Affirmed ✓" once it is done (ADR 0137). */
  function markLine() { var st = document.getElementById('hvAffState'); if (st) st.textContent = 'Affirmed ✓'; }
  if (ackBtn) ackBtn.addEventListener('click', function () {
    ackBtn.disabled = true;
    send({ op: 'ack', day: sec.getAttribute('data-day'), my_action: mine() }).then(function (j) {
      ackBtn.disabled = false;
      if (j && j.ok) { ackBtn.textContent = 'Affirmed today ✓'; ackBtn.setAttribute('aria-pressed', 'true'); markLine(); say('Affirmed. Carry it with you today, and share it if it speaks to you.'); }
      else say((j && j.error) || 'That did not save. Try again.');
    });
  });
  var ack = document.getElementById('hvAffAck');
  if (ack) ack.addEventListener('submit', function (e) {
    e.preventDefault();
    send({ op: 'ack', day: sec.getAttribute('data-day'), my_action: mine() }).then(function (j) {
      if (j && j.ok) { if (ackBtn) { ackBtn.textContent = 'Affirmed today ✓'; ackBtn.setAttribute('aria-pressed', 'true'); } markLine(); say(j.my_action ? 'Your action is saved for today.' : 'Affirmed.'); }
      else say((j && j.error) || 'That did not save. Try again.');
    });
  });

  /* Share: the share sheet first (with the picture where the phone can attach files), else the menu. */
  var shareBtn = document.getElementById('hvAffShare');
  var menu = document.getElementById('hvAffShareMenu');
  var text = sec.getAttribute('data-share-text') || '';
  var url = sec.getAttribute('data-share-url') || '';
  var card = sec.getAttribute('data-card') || '';
  function toggleMenu(open) {
    if (!menu) return;
    menu.hidden = !open;
    shareBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open) { var f = menu.querySelector('a,button'); if (f) f.focus(); }
  }
  function shareSheet() {
    if (!navigator.share) return Promise.reject(new Error('none'));
    var base = { title: 'Daily Alignment', text: text };
    if (!card || !window.File || !navigator.canShare) return navigator.share(base);
    return fetch(card, { credentials: 'same-origin' }).then(function (r) { return r.ok ? r.blob() : null; }).then(function (b) {
      if (b) {
        var f = new File([b], 'afrovanguard-alignment.png', { type: 'image/png' });
        var withFile = { title: base.title, text: text, files: [f] };
        if (navigator.canShare(withFile)) return navigator.share(withFile);
      }
      return navigator.share(base);
    }, function () { return navigator.share(base); });
  }
  if (shareBtn) shareBtn.addEventListener('click', function () {
    if (menu && !menu.hidden) { toggleMenu(false); return; }
    shareSheet().then(function () { say('Shared. Thank you for spreading it.'); }, function (err) {
      if (err && err.name === 'AbortError') return;   // they closed the sheet
      toggleMenu(true);
    });
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && menu && !menu.hidden) { toggleMenu(false); shareBtn.focus(); } });

  function copyText(t, done, fallbackEl) {
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(t).then(function () { say(done); }, function () { say('Select the words and copy them.'); });
    } else if (fallbackEl) {
      var r = document.createRange(); r.selectNodeContents(fallbackEl);
      var s = window.getSelection(); s.removeAllRanges(); s.addRange(r);
      say('Selected: press Ctrl+C (or Copy) to copy it.');
    } else { window.prompt('Copy this:', t); }
  }
  var linkBtn = document.getElementById('hvAffLink');
  if (linkBtn) linkBtn.addEventListener('click', function () { copyText(url, 'Link copied. Paste it wherever you share.'); });
  sec.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-aff-copy]'); if (!b) return;
    var src = document.getElementById(b.getAttribute('data-aff-copy')); if (!src) return;
    copyText(text || (src.innerText || src.textContent || '').trim(), 'Copied, with the link. Paste it wherever you share.', src);
  });

  var refl = document.getElementById('hvAffRefl');
  if (refl) refl.addEventListener('submit', function (e) {
    e.preventDefault();
    send({ op: 'reflect', week: refl.getAttribute('data-week'), body: document.getElementById('hvAffReflText').value }).then(function (j) {
      say(j && j.ok ? (j.saved ? 'Reflection saved. Only you can read it.' : 'Reflection cleared.') : ((j && j.error) || 'That did not save.'));
    });
  });
  var save = document.getElementById('hvAffSave');
  if (save) save.addEventListener('click', function () {
    send({ op: 'settings', focus: document.getElementById('hvAffFocus').value }).then(function (j) {
      say(j && j.ok ? 'Saved. Tomorrow’s alignment follows your focus.' : ((j && j.error) || 'That did not save.'));
    });
  });
})();
