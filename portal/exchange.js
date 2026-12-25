/* portal/exchange.js — Exchange: post, close, answer, and filter the business directory (lib/MemberExchange.php, ADR 0127). */
(function () {
  var app = document.getElementById('exchangeApp');
  if (!app) return;
  var csrf = app.getAttribute('data-csrf') || '', msg = app.querySelector('[data-ex-msg]');
  function post(action, body) {
    return fetch('/portal/exchange.php?action=' + action, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(body)
    }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }); });
  }
  function say(el, t) { el.textContent = t; el.hidden = false; }
  function reload(t) { say(msg, t + ' Reloading…'); window.location.hash = 'exchange'; window.location.reload(); }

  var f = app.querySelector('[data-ex-new]');
  if (f) f.addEventListener('submit', function (e) {
    e.preventDefault();
    var btn = f.querySelector('button[type=submit]'); btn.disabled = true;
    post('post', { kind: f.kind.value, category: f.category.value, skill: f.skill.value, title: f.title.value, body: f.body.value }).then(function (j) {
      btn.disabled = false;
      if (!j.ok) { say(msg, j.error || 'Not sent.'); return; }
      reload('Sent. Staff will check it before members see it.');
    });
  });

  app.querySelectorAll('[data-ex-close]').forEach(function (b) {
    b.addEventListener('click', function () {
      b.disabled = true;
      post('close', { id: +b.getAttribute('data-ex-close') }).then(function (j) {
        if (!j.ok) { b.disabled = false; say(msg, j.error || 'Not closed.'); return; }
        reload('Closed.');
      });
    });
  });

  app.querySelectorAll('[data-ex-reply]').forEach(function (rf) {
    rf.addEventListener('submit', function (e) {
      e.preventDefault();
      var btn = rf.querySelector('button'), li = rf.closest('.ex-post'), note = document.createElement('p');
      note.className = 'pcard-note'; note.setAttribute('role', 'status');
      btn.disabled = true;
      post('reply', { id: +rf.getAttribute('data-ex-reply'), body: rf.body.value }).then(function (j) {
        btn.disabled = false;
        if (!j.ok) { note.textContent = j.error || 'Not sent.'; rf.appendChild(note); return; }
        note.textContent = 'Sent. They have your note.';
        rf.closest('details').replaceWith(note);
      });
    });
  });

  var sec = app.querySelector('[data-ex-sector]'), find = app.querySelector('[data-ex-find]'), none = app.querySelector('[data-ex-none]');
  function filter() {
    var s = sec.value, q = find.value.trim().toLowerCase(), shown = 0;
    app.querySelectorAll('.ex-biz li').forEach(function (li) {
      var ok = (!s || li.getAttribute('data-sector') === s) && (!q || li.getAttribute('data-text').indexOf(q) !== -1);
      li.hidden = !ok; if (ok) shown++;
    });
    none.hidden = shown > 0;
  }
  if (sec) { sec.addEventListener('change', filter); find.addEventListener('input', filter); }
})();
