/* portal/coi-requests.js — answer COI requests from the portal's Circle of Influence
   page (portal/views/mentorship.php): a request to join a circle the member leads
   (circle_respond) and a request to be someone's mentor (respond). The same calls
   /coi/ and the mentor portal make, so nobody is sent off to answer elsewhere. */
(function () {
  'use strict';
  var box = document.getElementById('coiRequests');
  if (!box) return;
  var msg = box.querySelector('.coi-req-msg');
  box.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-coi-respond], [data-mentor-respond]');
    if (!b) return;
    var mentor = b.hasAttribute('data-mentor-respond');
    var accept = b.getAttribute('data-accept') === '1';
    if (!accept && !confirm(mentor ? 'Decline this request? They are told, and can ask another mentor.'
                                   : 'Decline this request? They are told, and can ask another circle.')) return;
    var row = b.closest('.coi-req-row');
    var btns = row.querySelectorAll('button');
    Array.prototype.forEach.call(btns, function (x) { x.disabled = true; });
    var id = +b.getAttribute(mentor ? 'data-mentor-respond' : 'data-coi-respond');
    fetch('/coi/api.php?action=' + (mentor ? 'respond' : 'circle_respond'), { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: id, accept: accept }) })
      .then(function (r) { return r.json(); }, function () { return { ok: false, error: 'That did not send. Check your connection.' }; })
      .then(function (d) {
        if (d && d.ok) {
          row.remove();
          if (msg) msg.textContent = mentor ? (accept ? 'Accepted. Say hello and book your first session.' : 'Declined. They have been told.')
                                            : (accept ? 'Accepted. They are in your circle.' : 'Declined. They have been told.');
        } else {
          Array.prototype.forEach.call(btns, function (x) { x.disabled = false; });
          if (msg) msg.textContent = (d && d.error) || 'That did not work. Try again.';
        }
      });
  });
})();
