/* portal/engage-prefs.js — save "Messages from Afrovanguard" (portal/engage-prefs.php). */
(function () {
  'use strict';
  var card = document.getElementById('engagePrefs'); if (!card) return;
  var msg = card.querySelector('[data-ep-msg]'), btn = card.querySelector('[data-ep-save]');
  function q(n) { return card.querySelector('[name="' + n + '"]'); }
  function say(t) { msg.hidden = false; msg.textContent = t; }
  btn.addEventListener('click', function () {
    var body = {
      affirm: q('affirm').checked, affirm_at: q('affirm_at').value || '06:30',
      digest: q('digest').checked, onboarding: q('onboarding').checked,
      paused_until: q('paused_until').value || '',
      channels: Array.prototype.filter.call(card.querySelectorAll('[name="channel"]'), function (c) { return c.checked; }).map(function (c) { return c.value; })
    };
    btn.disabled = true;
    fetch('/portal/engage-prefs.php', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': card.getAttribute('data-csrf') || '' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { say(d.error || 'Not saved.'); return; }
        var p = d.prefs || {};
        say(p.paused_until ? 'Saved. Paused until the end of ' + p.paused_until + '.' : (body.channels.length || body.affirm ? 'Saved.' : 'Saved. Nothing will be sent to you; it all stays in your portal.'));
      })
      .catch(function () { say('Not saved: network error. Try again.'); })
      .finally(function () { btn.disabled = false; });
  });
})();
