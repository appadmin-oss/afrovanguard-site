/* portal/wallet-account.js — turn the wallet on, change its account, or turn it off (lib/MemberWallet.php, ADR 0125). */
(function () {
  var box = document.getElementById('walletAccount');
  if (!box) return;
  var csrf = box.getAttribute('data-csrf') || '', msg = box.querySelector('[data-wa-msg]');
  function post(action, body) {
    return fetch('/portal/wallet-account.php?action=' + action, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(body)
    }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }); });
  }
  function say(t, bad) { msg.textContent = t; msg.classList.toggle('avp-wallet-bad', !!bad); }
  var f = box.querySelector('form');
  var edit = box.querySelector('[data-wa-edit]');
  if (edit && f) edit.addEventListener('click', function () { f.hidden = false; edit.hidden = true; f.bank.focus(); });
  if (f) f.addEventListener('submit', function (e) {
    e.preventDefault();
    var btn = f.querySelector('button[type=submit]'); btn.disabled = true;
    post('activate', { bank: f.bank.value, account_no: f.account_no.value, account_name: f.account_name.value, agree: f.agree.checked, terms_version: f.getAttribute('data-terms') }).then(function (j) {
      btn.disabled = false;
      if (!j.ok) { say(j.error || 'Not saved.', true); return; }
      say('Your wallet is on. Reloading…'); window.location.reload();
    });
  });
  var off = box.querySelector('[data-wa-off]');
  if (off) off.addEventListener('click', function () {
    if (!window.confirm('Turn your wallet off? Your account details are deleted.')) return;
    off.disabled = true;
    post('deactivate', {}).then(function (j) {
      if (!j.ok) { off.disabled = false; say(j.error || 'Not changed.', true); return; }
      say('Your wallet is off. Reloading…'); window.location.reload();
    });
  });
})();
