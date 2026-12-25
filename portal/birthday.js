/* portal/birthday.js — birthday and other shared days' wishes, gifts and sharing on Today (lib/BirthdayGifts.php, ADR 0093, 0126). */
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

  box.querySelectorAll('.hv-bday-wish').forEach(function (f) {
    var inp = f.querySelector('textarea'), send = f.querySelector('button[type=submit]'), next = f.querySelector('.hv-bday-next'), card = f.closest('.hv-bday-near');
    var ideas = []; try { ideas = JSON.parse(inp.getAttribute('data-sugg') || '[]'); } catch (e) {}
    var at = 0;
    if (next) next.addEventListener('click', function () {
      if (!ideas.length) return;
      at = (at + 1) % ideas.length; inp.value = ideas[at]; inp.focus();
    });
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      send.disabled = true;
      post('wish', { to: +f.getAttribute('data-to'), occasion: +(f.getAttribute('data-occ') || 0), body: inp.value }).then(function (j) {
        send.disabled = false;
        if (j.ok) {
          f.hidden = true;
          say(card, j.status === 'released' ? 'Thank you. Your wish has reached them.'
            : j.status === 'declined' ? 'This wish cannot be passed on. Please keep wishes kind, and leave out links and numbers.'
            : 'Thank you. Your wish is being checked and reaches them shortly.');
        } else say(card, j.error || 'Could not send it.');
      });
    });
  });

  box.querySelectorAll('.hv-bday-gift').forEach(function (f) {
    var card = f.closest('.hv-bday-near'), other = f.querySelector('input[type=number]');
    function give(naira) {
      f.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
      say(card, 'Opening the payment…');
      post('gift', { to: +f.getAttribute('data-to'), occasion: +(f.getAttribute('data-occ') || 0), naira: naira }).then(function (j) {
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
