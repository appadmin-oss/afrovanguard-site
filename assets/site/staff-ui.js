/* assets/site/staff-ui.js — the staff UI kit's behaviour (partials/staff-ui.php).
 *   StaffUi.toast(text, good)                → shows a short message; good === false marks it a failure
 *   StaffUi.confirm(text, {go, back, body})  → Promise<boolean>; go/back are the button labels
 *   StaffUi.reason(text, {go, back, body, label, min}) → Promise<string|null>: the same dialog with a
 *                                              written reason of at least `min` characters; null on Go back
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
  function reasonIt(text, o) {
    o = o || {};
    var min = o.min || 10;
    var d = document.getElementById('suiConfirm'), l = document.getElementById('suiConfirmL');
    if (!d || !l || typeof d.showModal !== 'function') {
      var w = window.prompt(text + (o.body ? '\n\n' + o.body : ''));
      return Promise.resolve(w === null ? null : (w.trim().length >= min ? w.trim() : null));
    }
    var box = document.getElementById('suiConfirmIn'), err = document.getElementById('suiConfirmE'), go = document.getElementById('suiConfirmGo');
    document.getElementById('suiConfirmLt').textContent = o.label || 'Reason';
    box.value = ''; err.textContent = ''; l.hidden = false;
    /* Go stays shut until the reason is long enough, and says why. */
    function check(ev) {
      if (d.returnValue !== 'go' && !(ev && ev.submitter && ev.submitter.value === 'go')) return;
      if (box.value.trim().length < min) { ev && ev.preventDefault(); err.textContent = 'Write at least ' + min + ' characters.'; box.focus(); }
    }
    d.querySelector('form').addEventListener('submit', check);
    var p = confirmIt(text, o);
    setTimeout(function () { box.focus(); }, 0);
    return p.then(function (ok) {
      d.querySelector('form').removeEventListener('submit', check);
      l.hidden = true;
      var v = box.value.trim();
      return ok && v.length >= min ? v : null;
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
  window.StaffUi = { toast: toast, confirm: confirmIt, reason: reasonIt };
})();
