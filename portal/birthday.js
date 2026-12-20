/* portal/birthday.js — birthday wishes, gifts and sharing on Today (lib/BirthdayGifts.php, ADR 0093). */
(function () {
  var box = document.getElementById('hvBday');
  if (!box) return;
  var csrf = box.getAttribute('data-csrf') || '';
  function post(action, body) {
    return fetch('/portal/birthday.php?action=' + action, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify(body)
    }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }); });
  }
  function say(el, text) { var m = el.querySelector('.hv-bday-msg') || box.querySelector('.hv-bday-msg'); if (m) m.textContent = text; }

  box.querySelectorAll('.hv-bday-sugg').forEach(function (row) {
    var inp = document.getElementById(row.getAttribute('data-for'));
    if (!inp) return;
    row.addEventListener('click', function (ev) {
      var b = ev.target.closest('.hv-bday-chip');
      if (!b) return;
      inp.value = b.textContent.trim(); inp.focus();
    });
  });
  box.querySelectorAll('.hv-bday-wish').forEach(function (f) {
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      var inp = f.querySelector('input'), btn = f.querySelector('button'), card = f.closest('.hv-bday-near');
      btn.disabled = true;
      post('wish', { to: +f.getAttribute('data-to'), body: inp.value }).then(function (j) {
        btn.disabled = false;
        if (j.ok) { f.hidden = true; var sg = card.querySelector('.hv-bday-sugg'); if (sg) sg.hidden = true; say(card, 'Your wish was sent.'); } else say(card, j.error || 'Could not send it.');
      });
    });
  });

  box.querySelectorAll('.hv-bday-gift').forEach(function (f) {
    var card = f.closest('.hv-bday-near'), other = f.querySelector('input[type=number]');
    function give(naira) {
      f.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
      say(card, 'Opening the payment…');
      post('gift', { to: +f.getAttribute('data-to'), naira: naira }).then(function (j) {
        if (j.ok && j.url) { window.location.href = j.url; return; }
        f.querySelectorAll('button').forEach(function (b) { b.disabled = false; });
        say(card, j.error || 'Could not start the payment.');
      });
    }
    f.querySelectorAll('.hv-bday-amt').forEach(function (b) {
      b.addEventListener('click', function () { give(+b.getAttribute('data-naira')); });
    });
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!other.value) { say(card, 'Choose an amount, or type one from ₦200.'); other.focus(); return; }
      give(+other.value);
    });
  });

  var share = document.getElementById('hvBdayShare');
  if (share) share.addEventListener('change', function () {
    post('share', { share: share.checked }).then(function (j) {
      say(share.closest('.hv-bday-share'), j.ok ? (j.share ? 'Your circle, mentors and centre can celebrate with you now.' : 'Turned off.') : (j.error || 'Could not save.'));
    });
  });
})();
