/* portal/occasions.js — My special days on My growth (lib/MemberOccasions.php, ADR 0126). */
(function () {
  var box = document.getElementById('grDays');
  if (!box) return;
  var csrf = box.getAttribute('data-csrf') || '', msg = box.querySelector('[data-od-msg]');
  function post(action, body) {
    return fetch('/portal/occasions.php?action=' + action, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(body)
    }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }); });
  }
  function say(t) { msg.textContent = t; msg.hidden = false; }
  function reload(t) { say(t + ' Reloading…'); window.location.hash = 'growth'; window.location.reload(); }

  var bday = box.querySelector('[data-od-bday]');
  if (bday) bday.addEventListener('change', function () {
    bday.disabled = true;
    post('birthday', { share: bday.checked }).then(function (j) {
      bday.disabled = false;
      if (!j.ok) { bday.checked = !bday.checked; say(j.error || 'Not saved.'); return; }
      say(j.share ? 'Your circle, mentors and centre will celebrate your birthday with you.' : 'Your birthday is kept to yourself.');
    });
  });

  box.querySelectorAll('[data-od-share]').forEach(function (c) {
    c.addEventListener('change', function () {
      var row = JSON.parse(c.getAttribute('data-od-share'));
      row.shared = c.checked; c.disabled = true;
      post('save', row).then(function (j) {
        c.disabled = false;
        if (!j.ok) { c.checked = !c.checked; say(j.error || 'Not saved.'); return; }
        say(c.checked ? 'Shared with your circle, mentors and centre.' : 'Kept to yourself.');
      });
    });
  });

  box.querySelectorAll('[data-od-remove]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (!window.confirm('Remove this day?')) return;
      b.disabled = true;
      post('remove', { id: +b.getAttribute('data-od-remove') }).then(function (j) {
        if (!j.ok) { b.disabled = false; say(j.error || 'Not removed.'); return; }
        reload('Removed.');
      });
    });
  });

  var f = box.querySelector('form');
  if (f) f.addEventListener('submit', function (e) {
    e.preventDefault();
    var btn = f.querySelector('button[type=submit]'); btn.disabled = true;
    post('save', { kind: f.kind.value, title: f.title.value, day: +f.day.value, month: +f.month.value, year: +(f.year.value || 0), shared: f.shared.checked }).then(function (j) {
      btn.disabled = false;
      if (!j.ok) { say(j.error || 'Not saved.'); return; }
      reload('Added.');
    });
  });
})();
