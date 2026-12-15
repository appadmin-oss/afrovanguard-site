/* portal/break.js — "Taking a break" on Membership (portal/break.php, lib/MemberBreak.php). Text only. */
(function () {
  'use strict';
  var card = document.getElementById('breakCard'); if (!card) return;
  var csrf = card.getAttribute('data-csrf') || '', msg = card.querySelector('[data-br-msg]');
  function say(t) { msg.hidden = !t; msg.textContent = t || ''; }
  function post(action, body) {
    return fetch('/portal/break.php?action=' + action, { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(body || {}) })
      .then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'Network error. Try again.' }; });
  }
  var take = card.querySelector('[data-br-take]'), end = card.querySelector('[data-br-end]');
  if (take) take.addEventListener('click', function () {
    var until = card.querySelector('[name="br_until"]').value || '', note = card.querySelector('[name="br_note"]').value || '';
    take.disabled = true;
    post('take', { until: until, note: note }).then(function (d) {
      if (d.ok) { say('Done. Enjoy your break; come back whenever you are ready.'); setTimeout(function () { location.reload(); }, 900); }
      else { say(d.error || 'That did not work.'); take.disabled = false; }
    });
  });
  if (end) end.addEventListener('click', function () {
    end.disabled = true;
    post('end').then(function (d) {
      if (d.ok) { say('Welcome back. Pick one small step below to start.'); setTimeout(function () { location.reload(); }, 900); }
      else { say(d.error || 'That did not work.'); end.disabled = false; }
    });
  });
})();
