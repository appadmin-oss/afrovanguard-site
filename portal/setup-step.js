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
  var names = { 1: 'About you', 2: 'Your time and skills', 3: 'Your goal', 4: 'How you will serve' };
  var back = f.querySelector('[data-back]'), skip = f.querySelector('[data-skip]'), next = f.querySelector('[data-next]');

  function say(t) { msg.textContent = t; msg.hidden = !t; }
  function show(n) {
    at = n;
    parts.forEach(function (p) { p.hidden = +p.getAttribute('data-part') !== n; });
    f.querySelector('[data-part-n]').textContent = n;
    f.querySelector('[data-part-name]').textContent = names[n] || '';
    Array.prototype.forEach.call(f.querySelectorAll('[data-dot]'), function (d) { d.classList.toggle('is-on', +d.getAttribute('data-dot') <= n); });
    back.hidden = n === 1;
    if (skip) skip.hidden = n !== 2;
    next.textContent = n === total ? (total > 1 ? 'Save and finish' : 'Save my profile and continue') : 'Continue';
    say('');
    var h = parts[n - 1].querySelector('h1, h2');
    if (h && n > 1) { h.setAttribute('tabindex', '-1'); h.focus(); }
  }
  function val(name) { var el = f.elements[name]; return el ? (el.value || '').trim() : ''; }
  function checked(name) { return Array.prototype.filter.call(f.querySelectorAll('input[name="' + name + '"]'), function (i) { return i.checked; }).map(function (i) { return i.value; }); }

  /* Plain checks before moving on; the server has the last word. */
  function problem(n) {
    if (n === 1) {
      if (!val('profession')) return ['profession', 'Choose what you do from the list.'];
      if (val('location').length < 2) return ['location', 'Add where you are.'];
      if (val('about').length < 20) return ['about', 'Add a few lines about you (at least 20 characters).'];
    }
    if (n === 2 && !skipped[2] && f.elements.consent && !f.elements.consent.checked) return ['consent', 'Tick the box to agree, or choose Skip this part.'];
    if (n === 3 && f.elements.goal_category) {
      if (!val('goal_category')) return ['goal_category', 'Choose what kind of goal it is.'];
      if (val('goal_text').length < 5) return ['goal_text', 'Write your goal in a few words.'];
    }
    if (n === 4) {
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
  if (skip) skip.addEventListener('click', function () { skipped[2] = true; show(3); });

  f.addEventListener('submit', function (e) {
    e.preventDefault();
    var p = problem(at);
    if (p) { say(p[1]); var el = f.elements[p[0]]; if (el && el.focus) el.focus(); return; }
    if (at === 2) skipped[2] = false;
    if (at < total) { show(at + 1); return; }
    send();
  });

  /* Birthday: month first; the day list keeps only days that month has; the date said back in words. */
  var bm = f.elements.birth_month, bd = f.elements.birth_day, bsay = f.querySelector('[data-bday-say]');
  var MONTHS = ['January','February','March','April','May','June','July','August','September','October','November','December'];
  function bdayUpdate() {
    var m = +bm.value, d = +bd.value, max = m ? new Date(2024, m, 0).getDate() : 31;
    Array.prototype.forEach.call(bd.options, function (o) { if (o.value) o.hidden = o.disabled = +o.value > max; });
    if (d > max) { bd.value = ''; d = 0; }
    var both = m && d;
    bsay.hidden = !(m || d);
    bsay.textContent = both ? 'We’ll celebrate you on ' + d + ' ' + MONTHS[m - 1] + '. To change it later, ask the office.' : (m ? 'Now choose the day.' : 'Now choose the month.');
    bsay.classList.toggle('is-done', !!both);
  }
  if (bm && bd && bsay) { bm.addEventListener('change', bdayUpdate); bd.addEventListener('change', bdayUpdate); }

  function send() {
    next.disabled = true; say('');
    var body = { profession: val('profession'), location: val('location'), about: f.elements.about.value, phone: val('phone') };
    if (f.elements.birth_day) { body.birth_day = +val('birth_day') || 0; body.birth_month = +val('birth_month') || 0; }
    if (total > 1) {
      if (!skipped[2] && f.elements.consent) {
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
