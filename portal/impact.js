/* portal/impact.js — My impact on My growth (lib/MemberImpact.php, ADR 0128). */
(function () {
  var box = document.getElementById('grImpact');
  if (!box) return;
  var csrf = box.getAttribute('data-csrf') || '', msg = box.querySelector('[data-im-msg]');
  function post(action, body) {
    return fetch('/portal/impact.php?action=' + action, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(body)
    }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }); });
  }
  function say(t) { msg.textContent = t; msg.hidden = false; }
  function reload(t) { say(t + ' Reloading…'); window.location.hash = 'growth'; window.location.reload(); }

  box.querySelectorAll('[data-im-ask]').forEach(function (li) {
    var id = +li.getAttribute('data-im-ask'), yes = li.querySelector('[data-im-yes]'), no = li.querySelector('[data-im-no]');
    function decide(ok, reason) {
      yes.disabled = no.disabled = true;
      post('decide', { id: id, yes: ok, reason: reason || '' }).then(function (j) {
        if (!j.ok) { yes.disabled = no.disabled = false; say(j.error || 'Not saved.'); return; }
        reload(ok ? 'Confirmed. Thank you.' : 'Declined. They will see your reason.');
      });
    }
    yes.addEventListener('click', function () { decide(true); });
    no.addEventListener('click', function () {
      var r = window.prompt('Why can you not confirm it? They will see this.');
      if (r === null) return;
      decide(false, r);
    });
  });

  box.querySelectorAll('[data-im-withdraw]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (!window.confirm('Withdraw this entry?')) return;
      b.disabled = true;
      post('withdraw', { id: +b.getAttribute('data-im-withdraw') }).then(function (j) {
        if (!j.ok) { b.disabled = false; say(j.error || 'Not withdrawn.'); return; }
        reload('Withdrawn.');
      });
    });
  });

  var f = box.querySelector('form');
  if (f) f.addEventListener('submit', function (e) {
    e.preventDefault();
    var btn = f.querySelector('button[type=submit]'); btn.disabled = true;
    post('record', { title: f.title.value, what: f.what.value, happened_on: f.happened_on.value, verifier: +f.verifier.value,
                     names: f.names.value, group_size: +(f.group_size.value || 0) }).then(function (j) {
      btn.disabled = false;
      if (!j.ok) { say(j.error || 'Not saved.'); return; }
      reload('Sent. They have been asked to confirm it.');
    });
  });

  var rep = box.querySelector('[data-im-report]');
  if (rep) rep.addEventListener('click', function () {
    var y = +rep.getAttribute('data-im-report'); rep.disabled = true; say('Preparing your report…');
    post('report', { year: y }).then(function (j) {
      rep.disabled = false;
      if (!j.ok) { say(j.error || 'The report could not be prepared.'); return; }
      say('Your report is ready. Its code is ' + j.serial + '.');
      window.location.href = '/portal/year-report.php?year=' + y;
    });
  });
})();
