/* portal/setup-step.js — the joining step, one part at a time (portal/setup-step.php, ADR 0086).
   Each part is checked in the browser before moving on, then everything is sent once; the
   server checks it all again and names the part to fix. */
(function () {
  'use strict';
  var f = document.getElementById('avpSetup');
  if (!f) return;
  var msg = document.getElementById('avpSetupMsg');
  var parts = Array.prototype.slice.call(f.querySelectorAll('.avp-part'));
  var total = parts.length, at = 1, skipped = {};
  var names = { 1: 'Your details', 2: 'About you', 3: 'Your time and skills', 4: 'Your goal', 5: 'How you will serve' };
  var only = f.hasAttribute('data-only');
  var back = f.querySelector('[data-back]'), skip = f.querySelector('[data-skip]'), next = f.querySelector('[data-next]');

  function say(t) { msg.textContent = t; msg.hidden = !t; }
  function show(n) {
    at = n;
    parts.forEach(function (p) { p.hidden = +p.getAttribute('data-part') !== n; });
    f.querySelector('[data-part-n]').textContent = n;
    f.querySelector('[data-part-name]').textContent = names[n] || '';
    Array.prototype.forEach.call(f.querySelectorAll('[data-dot]'), function (d) { d.classList.toggle('is-on', +d.getAttribute('data-dot') <= n); });
    back.hidden = n === 1;
    if (skip) skip.hidden = n !== 3;
    next.textContent = n === total ? (total > 1 ? 'Save and finish' : 'Save my details and continue') : 'Continue';
    say('');
    var h = parts[n - 1].querySelector('h1, h2');
    if (h && n > 1) { h.setAttribute('tabindex', '-1'); h.focus(); }
  }
  function val(name) { var el = f.elements[name]; return el ? (el.value || '').trim() : ''; }
  function digits(v) { return (v || '').replace(/\D/g, ''); }
  function checked(name) { return Array.prototype.filter.call(f.querySelectorAll('input[name="' + name + '"]'), function (i) { return i.checked; }).map(function (i) { return i.value; }); }

  /* Plain checks before moving on; the server has the last word. */
  function problem(n) {
    if (n === 1) {
      if (!val('first_name')) return ['first_name', 'Add your first name.'];
      if (!val('last_name')) return ['last_name', 'Add your last name.'];
      if (!checked('gender').length) return ['gender', 'Choose Male or Female.'];
      if (!val('dob_day') || !val('dob_month') || !val('dob_year')) return [!val('dob_day') ? 'dob_day' : (!val('dob_month') ? 'dob_month' : 'dob_year'), 'Add your date of birth: the day, month and year.'];
      if (digits(val('phone')).length < 10) return ['phone', 'Add your phone number, the one you use for WhatsApp.'];
      if (val('ec_name').length < 2) return ['ec_name', 'Add your emergency contact\u2019s name.'];
      if (!val('ec_relation')) return ['ec_relation', 'Choose how your emergency contact is related to you.'];
      if (digits(val('ec_phone')).length < 10) return ['ec_phone', 'Add your emergency contact\u2019s phone number.'];
      if (digits(val('ec_phone')).slice(-10) === digits(val('phone')).slice(-10)) return ['ec_phone', 'Your emergency contact needs their own number, not yours.'];
    }
    if (n === 2) {
      if (!val('profession')) return ['profession', 'Choose what you do from the list.'];
      if (val('location').length < 2) return ['location', 'Add where you are.'];
      if (val('about').length < 20) return ['about', 'Add a few lines about you (at least 20 characters).'];
    }
    if (n === 3 && !skipped[3] && f.elements.consent && !f.elements.consent.checked) return ['consent', 'Tick the box to agree, or choose Skip this part.'];
    if (n === 4 && f.elements.goal_category) {
      if (!val('goal_category')) return ['goal_category', 'Choose what kind of goal it is.'];
      if (val('goal_text').length < 5) return ['goal_text', 'Write your goal in a few words.'];
    }
    if (n === 5) {
      if (f.elements.role && !val('role')) return ['role', 'Choose the role you would like to serve in.'];
      if (f.elements.project && !val('project')) return ['project', 'Choose the project you will volunteer for this session.'];
    }
    return null;
  }

  /* Chip groups with a limit: stop at the limit, and say so. */
  Array.prototype.forEach.call(f.querySelectorAll('.gr-chips[data-max]'), function (g) {
    g.addEventListener('change', function (e) {
      var max = +g.getAttribute('data-max');
      if (e.target.checked && g.querySelectorAll('input:checked').length > max) { e.target.checked = false; say('You can pick up to ' + max + '.'); }
    });
  });

  back.addEventListener('click', function () { if (at > 1) show(at - 1); });
  if (skip) skip.addEventListener('click', function () { skipped[3] = true; show(4); });

  f.addEventListener('submit', function (e) {
    e.preventDefault();
    var p = problem(at);
    if (p) { say(p[1]); var el = f.elements[p[0]]; if (el && el.focus) el.focus(); return; }
    if (at === 3) skipped[3] = false;
    if (at < total) { show(at + 1); return; }
    send();
  });

  /* Date of birth: the day list keeps only days that month (and year) has. */
  var bm = f.elements.dob_month, bd = f.elements.dob_day, by = f.elements.dob_year;
  function dobUpdate() {
    if (!bd || !bd.options) return;
    var m = +bm.value, y = +(by && by.value) || 2024, max = m ? new Date(y, m, 0).getDate() : 31;
    Array.prototype.forEach.call(bd.options, function (o) { if (o.value) o.hidden = o.disabled = +o.value > max; });
    if (+bd.value > max) bd.value = '';
  }
  [bm, by].forEach(function (el) { if (el && el.tagName === 'SELECT') el.addEventListener('change', dobUpdate); });

  function send() {
    next.disabled = true; say('');
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    var body = { title: val('title'), first_name: val('first_name'), last_name: val('last_name'), gender: checked('gender')[0] || '',
      dob: val('dob_year') + '-' + pad(+val('dob_month')) + '-' + pad(+val('dob_day')),
      phone: val('phone'), ec_name: val('ec_name'), ec_relation: val('ec_relation'), ec_phone: val('ec_phone') };
    if (only) body.essentials_only = true;
    else { body.profession = val('profession'); body.location = val('location'); body.about = f.elements.about.value; }
    if (total > 2) {
      if (!skipped[3] && f.elements.consent) {
        body.details = { skills: checked('skills'), interests: checked('interests'), days: checked('days'), hours: val('hours'),
          mode: val('mode'), education: val('education'), consent: f.elements.consent.checked };
      }
      if (f.elements.goal_category) body.goal = { category: val('goal_category'), text: val('goal_text'), share: f.elements.goal_share.checked ? 'mentor' : 'private' };
      if (f.elements.role) body.role = val('role');
      if (f.elements.project) body.project = +val('project') || 0;
      body.idea_title = val('idea_title'); body.idea_summary = val('idea_summary');
    }
    fetch('/portal/profile-setup.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': f.getAttribute('data-csrf') }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (d.ok && d.complete) { done(d.steps || []); return; }
        if (d.part && d.part !== at && d.part <= total) show(d.part);
        say(d.error || 'Not saved. Try again.'); next.disabled = false;
      })
      .catch(function () { say('Not saved: network error. Try again.'); next.disabled = false; });
  }

  function done(steps) {
    if (!steps.length) { location.reload(); return; }
    parts.forEach(function (p) { p.hidden = true; });
    f.querySelector('[data-nav]').hidden = true;
    f.querySelector('#avpSetupStep').hidden = true;
    var ol = f.querySelector('[data-steps]');
    steps.forEach(function (s) {
      var li = document.createElement('li'), d = new Date(s.due_on + 'T12:00:00');
      var b = document.createElement('strong'); b.textContent = s.title; li.appendChild(b);
      var m = document.createElement('span'); m.textContent = ' by ' + d.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' }); li.appendChild(m);
      if (s.resource_url) { li.appendChild(document.createTextNode(' · ')); var a = document.createElement('a'); a.href = s.resource_url; a.textContent = s.resource_label; if (/^https?:/.test(s.resource_url)) { a.target = '_blank'; a.rel = 'noopener'; } li.appendChild(a); }
      ol.appendChild(li);
    });
    var box = f.querySelector('[data-done]'); box.hidden = false; box.focus();
    f.querySelector('[data-open]').addEventListener('click', function () { location.href = '/portal/#growth'; location.reload(); });
  }

  document.getElementById('avpSetupOut').addEventListener('click', function () {
    fetch('/academy/api.php?action=logout', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: '{}' })
      .finally(function () { location.href = '/'; });
  });
  show(1);
})();
