/* portal/profile.js — Your profile (ADR 0146): sends the form to /portal/profile-update.php and
   says what happened: saved, waiting for a check, or not saved and why. Text only. */
(function () {
  'use strict';
  var f = document.getElementById('profileForm');
  if (!f) return;
  var btn = f.querySelector('[data-pf-save]'), msg = f.querySelector('[data-pf-msg]'), wait = f.querySelector('[data-pf-wait]');
  function say(t, bad) { msg.textContent = t; msg.hidden = !t; msg.classList.toggle('is-bad', !!bad); }
  f.addEventListener('submit', function (e) {
    e.preventDefault();
    var body = {};
    [].forEach.call(f.elements, function (el) { if (el.name) body[el.name] = el.value; });
    btn.disabled = true; say('Checking your change…');
    fetch('/portal/profile-update.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': f.getAttribute('data-csrf') }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.ok) {
          say(d.message || 'Saved.');
          if (d.status === 'held') { wait.textContent = d.message; wait.hidden = false; }
          if (d.status === 'applied') { wait.hidden = true; }
        } else say(d.error || 'Not saved. Try again.', true);
      })
      .catch(function () { say('Not saved: the connection dropped. Try again.', true); })
      .then(function () { btn.disabled = false; });
  });
})();
