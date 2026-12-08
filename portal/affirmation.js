/* portal/affirmation.js — Today's affirmation (portal/views/today.php): declare it, or copy it as plain text. */
(function () {
  'use strict';
  /* "I declare it": the member says the words are theirs today. Counted towards their engagement. */
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-aff-declare]'); if (!b || b.disabled) return;
    var sec = b.closest('[data-csrf]'); var msg = b.parentNode.querySelector('.hv-aff-msg');
    b.disabled = true;
    fetch('/portal/engage-prefs.php', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': sec ? sec.getAttribute('data-csrf') || '' : '' },
      body: JSON.stringify({ declare: b.getAttribute('data-aff-declare') }) })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (j && j.ok) { b.textContent = 'Declared today'; b.setAttribute('aria-pressed', 'true'); if (msg) msg.textContent = 'Declared. Carry it with you today.'; }
        else { b.disabled = false; if (msg) msg.textContent = (j && j.error) || 'That did not save. Try again.'; }
      }, function () { b.disabled = false; if (msg) msg.textContent = 'That did not save. Check your connection.'; });
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-aff-copy]'); if (!b) return;
    var src = document.getElementById(b.getAttribute('data-aff-copy')); if (!src) return;
    var text = (src.innerText || src.textContent || '').trim();
    var msg = b.parentNode.querySelector('.hv-aff-msg');
    var said = function (t) { if (msg) msg.textContent = t; };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(function () { said('Copied. Paste it wherever you share.'); }, function () { said('Select the words above and copy them.'); });
    } else {
      var r = document.createRange(); r.selectNodeContents(src);
      var s = window.getSelection(); s.removeAllRanges(); s.addRange(r);
      said('Selected: press Ctrl+C (or Copy) to copy it.');
    }
  });
})();
