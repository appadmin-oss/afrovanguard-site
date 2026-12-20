/* portal/coi-requests.js — answer a circle join request from the portal's Circle of
   Influence page (portal/views/mentorship.php). The same call /coi/ makes. */
(function () {
  'use strict';
  var box = document.getElementById('coiRequests');
  if (!box) return;
  var msg = box.querySelector('.coi-req-msg');
  box.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-coi-respond]');
    if (!b) return;
    var accept = b.getAttribute('data-accept') === '1';
    if (!accept && !confirm('Decline this request? They are told, and can ask another circle.')) return;
    var row = b.closest('.coi-req-row');
    Array.prototype.forEach.call(row.querySelectorAll('button'), function (x) { x.disabled = true; });
    fetch('/coi/api.php?action=circle_respond', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: +b.getAttribute('data-coi-respond'), accept: accept }) })
      .then(function (r) { return r.json(); }, function () { return { ok: false, error: 'That did not send. Check your connection.' }; })
      .then(function (d) {
        if (d && d.ok) { row.remove(); if (msg) msg.textContent = accept ? 'Accepted. They are in your circle.' : 'Declined. They have been told.'; }
        else { Array.prototype.forEach.call(row.querySelectorAll('button'), function (x) { x.disabled = false; }); if (msg) msg.textContent = (d && d.error) || 'That did not work. Try again.'; }
      });
  });
})();
