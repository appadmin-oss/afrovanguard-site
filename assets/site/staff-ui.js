/* assets/site/staff-ui.js — the staff UI kit's behaviour (partials/staff-ui.php).
 *   StaffUi.toast(text, good)                → shows a short message; good === false marks it a failure
 *   StaffUi.confirm(text, {go, back, body})  → Promise<boolean>; go/back are the button labels
 *   <form data-confirm="…" data-go="…">, <button data-confirm="…">  ask first, by themselves */
(function () {
  'use strict';
  var t;
  function toast(text, good) {
    var el = document.getElementById('suiToast');
    if (!el) return;
    el.textContent = String(text == null ? '' : text);
    el.classList.toggle('bad', good === false);
    el.classList.add('on');
    clearTimeout(t);
    t = setTimeout(function () { el.classList.remove('on'); }, good === false ? 6000 : 3500);
  }
  function confirmIt(text, o) {
    o = o || {};
    var d = document.getElementById('suiConfirm');
    if (!d || typeof d.showModal !== 'function') return Promise.resolve(window.confirm(text + (o.body ? '\n\n' + o.body : '')));
    document.getElementById('suiConfirmT').textContent = text;
    document.getElementById('suiConfirmB').textContent = o.body || '';
    document.getElementById('suiConfirmGo').textContent = o.go || 'Confirm';
    document.getElementById('suiConfirmBack').textContent = o.back || 'Go back';
    var back = document.activeElement;
    return new Promise(function (resolve) {
      d.addEventListener('close', function done() {
        d.removeEventListener('close', done);
        if (back && back.focus) back.focus();
        resolve(d.returnValue === 'go');
      });
      d.returnValue = '';
      d.showModal();
      document.getElementById('suiConfirmBack').focus();
    });
  }
  /* Declarative: a form or submit button with data-confirm asks before it goes. */
  document.addEventListener('submit', function (ev) {
    var f = ev.target, b = ev.submitter;
    var src = (b && b.hasAttribute('data-confirm')) ? b : (f.hasAttribute && f.hasAttribute('data-confirm') ? f : null);
    if (!src || f.__suiOk) return;
    ev.preventDefault();
    confirmIt(src.getAttribute('data-confirm'), { go: src.getAttribute('data-go') || '' }).then(function (ok) {
      if (!ok) return;
      f.__suiOk = true;
      if (b && f.requestSubmit) f.requestSubmit(b); else f.submit();
      f.__suiOk = false;
    });
  }, true);
  window.StaffUi = { toast: toast, confirm: confirmIt };
})();
