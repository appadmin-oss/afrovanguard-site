/* portal/wallet-gifts.js — withdraw birthday gift money (lib/BirthdayGifts.php, ADR 0093). */
(function () {
  var box = document.getElementById('walletGifts');
  if (!box) return;
  var csrf = box.getAttribute('data-csrf') || '', msg = document.getElementById('walletGiftMsg');
  function post(action, body) {
    return fetch('/portal/birthday.php?action=' + action, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(body)
    }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }); });
  }
  var f = document.getElementById('walletGiftOut');
  if (f) f.addEventListener('submit', function (e) {
    e.preventDefault();
    var bad = f.querySelector('.avp-wallet-bad'), btn = f.querySelector('button[type=submit]');
    bad.hidden = true; btn.disabled = true;
    post('withdraw', { naira: +f.naira.value, bank: f.bank.value, account_no: f.account_no.value, account_name: f.account_name.value }).then(function (j) {
      btn.disabled = false;
      if (!j.ok) { bad.textContent = j.error || 'Could not send it.'; bad.hidden = false; return; }
      f.hidden = true; msg.textContent = 'Asked. The office will pay it to your account and let you know.';
    });
  });
  box.querySelectorAll('[data-gift-cancel]').forEach(function (b) {
    b.addEventListener('click', function () {
      b.disabled = true;
      post('cancel', { id: +b.getAttribute('data-gift-cancel') }).then(function (j) {
        if (j.ok) { b.remove(); msg.textContent = 'Cancelled. The money is back in your gift balance.'; } else { b.disabled = false; msg.textContent = j.error || 'Could not cancel it.'; }
      });
    });
  });
})();
