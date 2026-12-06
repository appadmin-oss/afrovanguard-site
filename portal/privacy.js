/* portal/privacy.js — the "Your data" card: download a copy, ask for a correction or erasure. */
(function () {
  var card = document.getElementById('privacyCard'); if (!card) return;
  var list = card.querySelector('[data-priv-list]'), msg = card.querySelector('[data-priv-msg]');
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function say(t) { msg.hidden = false; msg.textContent = t; }
  function load() {
    fetch('/portal/privacy.php', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) return;
      var rows = (d.requests || []).filter(function (r) { return r.kind !== 'access' || r.opened_by !== 'self'; });
      list.innerHTML = rows.map(function (r) {
        return '<li>' + esc(r.kind_label) + ' — ' + (r.status === 'open' ? 'we answer by ' + esc(r.due_at.slice(0, 10)) : esc(r.outcome === 'done' ? 'done' : 'refused') + (r.note ? ': ' + esc(r.note) : '')) + '</li>';
      }).join('');
      list.hidden = !rows.length;
    }).catch(function () {});
  }
  card.addEventListener('submit', function (e) {
    var f = e.target.closest('form[data-priv-kind]'); if (!f) return;
    e.preventDefault();
    var kind = f.getAttribute('data-priv-kind');
    if (kind === 'erase' && !confirm('Ask us to erase your account? Once it is done you cannot sign in again, and your courses, notes and history go with it. Money records stay, without your name, because the law requires them.')) return;
    var btn = f.querySelector('button'); btn.disabled = true;
    fetch('/portal/privacy.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': card.getAttribute('data-csrf') || '' },
      body: JSON.stringify({ kind: kind, detail: (f.querySelector('textarea') || {}).value || '' }) })
      .then(function (r) { return r.json(); })
      .then(function (d) { say(d.ok ? (d.existing ? 'You already have a request like this open.' : 'Sent. We answer within 30 days, and tell you here.') : (d.error || 'Not sent.')); if (d.ok) { f.reset(); load(); } })
      .catch(function () { say('Not sent: network error.'); })
      .finally(function () { btn.disabled = false; });
  });
  load();
})();
