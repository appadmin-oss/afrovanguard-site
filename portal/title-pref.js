/* portal/title-pref.js — "How we greet you" in Settings (portal/profile-setup.php, title_only; ADR 0137). Text only. */
(function () {
  'use strict';
  var card = document.getElementById('titleCard'); if (!card) return;
  var csrf = card.getAttribute('data-csrf') || '', msg = card.querySelector('[data-tit-msg]');
  var sel = card.querySelector('[data-tit-sel]'), btn = card.querySelector('[data-tit-save]');
  function say(t) { msg.hidden = !t; msg.textContent = t || ''; }
  btn.addEventListener('click', function () {
    btn.disabled = true; say('');
    fetch('/portal/profile-setup.php', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify({ title_only: true, title: sel.value }) })
      .then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'Network error. Try again.' }; })
      .then(function (d) { btn.disabled = false; say(d.ok ? (sel.value ? 'Saved.' : 'Saved: no title.') : (d.error || 'That did not work.')); });
  });
})();
