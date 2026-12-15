/* portal/commitment.js — "Issue my certificate" on Membership (portal/commitment.php). Text only. */
(function () {
  'use strict';
  var card = document.getElementById('commitmentCard'); if (!card) return;
  var b = card.querySelector('[data-cm-issue]'), msg = card.querySelector('[data-cm-msg]'); if (!b) return;
  b.addEventListener('click', function () {
    b.disabled = true;
    fetch('/portal/commitment.php?action=issue', { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': card.getAttribute('data-csrf') || '' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        msg.hidden = false;
        if (d.ok) { msg.textContent = 'Issued. Opening your certificate…'; location.href = '/certificates/commitment.php?serial=' + encodeURIComponent(d.serial); }
        else { msg.textContent = d.error || 'That did not work.'; b.disabled = false; }
      })
      .catch(function () { msg.hidden = false; msg.textContent = 'Network error. Try again.'; b.disabled = false; });
  });
})();
