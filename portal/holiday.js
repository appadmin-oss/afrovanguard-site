/* portal/holiday.js — claim the holiday gift on Today (lib/HolidayGift.php, ADR 0124). */
(function () {
  var box = document.getElementById('hvGift');
  if (!box) return;
  var f = document.getElementById('hvGiftForm'), change = document.getElementById('hvGiftChange');
  if (change && f) change.addEventListener('click', function () { f.hidden = false; change.hidden = true; f.querySelector('input,textarea').focus(); });
  if (!f) return;
  var addr = f.querySelector('.hv-gift-addr'), msg = f.querySelector('.hv-bday-msg'), btn = f.querySelector('button[type=submit]');
  f.addEventListener('change', function (e) { if (e.target.name === 'how') addr.hidden = e.target.value !== 'delivery'; });
  f.addEventListener('submit', function (e) {
    e.preventDefault();
    var how = (f.querySelector('input[name=how]:checked') || {}).value || '';
    var body = { how: how, phone: f.phone.value, address: f.address.value, city: f.city.value, state: f.state.value };
    btn.disabled = true; msg.textContent = '';
    fetch('/portal/holiday.php?action=claim', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': box.getAttribute('data-csrf') || '' },
      body: JSON.stringify(body)
    }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }); })
      .then(function (j) {
        btn.disabled = false;
        if (j.ok) { location.reload(); return; }   /* the card, the badge and where the gift is, all drawn by the server */
        msg.textContent = j.error || 'Could not claim it. Please try again.';
      }, function () { btn.disabled = false; msg.textContent = 'You seem to be offline. Please try again.'; });
  });
})();
