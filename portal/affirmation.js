/* portal/affirmation.js — copy Today's affirmation as plain text (portal/views/today.php). */
(function () {
  'use strict';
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
