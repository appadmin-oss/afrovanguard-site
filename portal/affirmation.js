/* portal/affirmation.js — Daily Alignment on Today (portal/views/today.php, lib/Alignment.php):
   "I affirm. I act. I grow." with the member's own action, the week's reflection, their focus and
   their zodiac line (opt-in), and copying the affirmation as plain text. */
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
  /* "I affirm. I act. I grow.": the words are theirs today, with what they will do. */
  var ack = document.getElementById('hvAffAck');
  if (ack) ack.addEventListener('submit', function (e) {
    e.preventDefault();
    var b = ack.querySelector('button[type=submit]'); b.disabled = true;
    send({ op: 'ack', day: sec.getAttribute('data-day'), my_action: document.getElementById('hvAffMine').value }).then(function (j) {
      b.disabled = false;
      if (j && j.ok) { b.textContent = 'Update my action'; b.setAttribute('aria-pressed', 'true'); say(j.my_action ? 'Affirmed. Your action is saved for today.' : 'Affirmed. Carry it with you today.'); }
      else say((j && j.error) || 'That did not save. Try again.');
    });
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
    send({ op: 'settings', focus: document.getElementById('hvAffFocus').value, zodiac: document.getElementById('hvAffSign').value }).then(function (j) {
      say(j && j.ok ? 'Saved. Tomorrow’s alignment follows your choices.' : ((j && j.error) || 'That did not save.'));
    });
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-aff-copy]'); if (!b) return;
    var src = document.getElementById(b.getAttribute('data-aff-copy')); if (!src) return;
    var text = (src.innerText || src.textContent || '').trim();
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(function () { say('Copied. Paste it wherever you share.'); }, function () { say('Select the words above and copy them.'); });
    } else {
      var r = document.createRange(); r.selectNodeContents(src);
      var s = window.getSelection(); s.removeAllRanges(); s.addRange(r);
      say('Selected: press Ctrl+C (or Copy) to copy it.');
    }
  });
})();
