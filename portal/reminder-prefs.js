/* portal/reminder-prefs.js — save which reminders are emailed, as each box changes. */
(function () {
  var card = document.getElementById('reminderPrefs'); if (!card) return;
  var msg = card.querySelector('[data-nudge-msg]');
  card.addEventListener('change', function (e) {
    var box = e.target.closest('[data-nudge]'); if (!box) return;
    box.disabled = true;
    fetch('/portal/reminder-prefs.php', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': card.getAttribute('data-csrf') || '' },
      body: JSON.stringify({ kind: box.getAttribute('data-nudge'), email: box.checked }) })
      .then(function (r) { return r.json(); })
      .then(function (d) { msg.hidden = false; msg.textContent = d.ok ? 'Saved.' : (d.error || 'Not saved.'); if (!d.ok) box.checked = !box.checked; })
      .catch(function () { msg.hidden = false; msg.textContent = 'Not saved: network error.'; box.checked = !box.checked; })
      .finally(function () { box.disabled = false; });
  });
})();
