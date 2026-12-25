/* ============================================================
   portal/growth.js — My growth (portal/views/growth.php, portal/growth.php, ADR 0060).

   The member's goals for the year (private unless shared with mentors),
   the roles they hold, and the details that help match them to work.
   Everything here is the member's own: there is no other person's id to send.
   ============================================================ */
(function () {
  'use strict';
  var app = document.getElementById('growthApp');
  if (!app) return;
  var API = '/portal/growth.php', CSRF = app.getAttribute('data-csrf') || '', opts = null, open = {};
  function $(s) { return app.querySelector(s); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function say(t, bad) { var m = $('[data-gr-msg]'); m.textContent = t; m.hidden = !t; m.classList.toggle('is-bad', !!bad); }
  function call(action, body) {
    return fetch(API + '?action=' + action, body ? { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF }, body: JSON.stringify(body) }
      : { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'Could not reach the portal. Check the connection.' }; });
  }
  function options(sel, map, blank) {
    sel.innerHTML = (blank ? '<option value="">' + esc(blank) + '</option>' : '') + Object.keys(map).map(function (k) { return '<option value="' + esc(k) + '">' + esc(map[k]) + '</option>'; }).join('');
  }
  function chips(box, name, map, chosen) {
    box.innerHTML = Object.keys(map).map(function (k) {
      return '<label class="gr-chip"><input type="checkbox" name="' + name + '" value="' + esc(k) + '"' + (chosen.indexOf(k) >= 0 ? ' checked' : '') + ' /> <span>' + esc(map[k]) + '</span></label>';
    }).join('');
  }
  function goals(list) {
    var box = $('[data-gr-goals]');
    var year = list.filter(function (a) { return a.year === opts.year; });
    if (!year.length) { box.innerHTML = '<p class="pcard-note">No goals for ' + opts.year + ' yet. Start with one thing you would be proud of by December.</p>'; return; }
    box.innerHTML = '<ul class="gr-goals">' + year.map(function (a) {
      var st = Object.keys(opts.statuses).map(function (k) { return '<option value="' + k + '"' + (k === a.status ? ' selected' : '') + '>' + esc(opts.statuses[k]) + '</option>'; }).join('');
      return '<li class="gr-goal is-' + esc(a.status) + '">' +
        '<div class="gr-goal-top"><span class="gr-tag">' + esc(a.category_label) + '</span> <span class="gr-tag">' + esc(a.status_label) + '</span>' +
        (a.share === 'mentor' ? ' <span class="gr-tag">Shared with mentors</span>' : ' <span class="gr-tag">Private</span>') + (a.review_due ? ' <span class="gr-tag is-due">Time to look back</span>' : '') + '</div>' +
        '<p class="gr-goal-text">' + esc(a.text) + '</p>' + (a.progress ? '<p class="pcard-note">Progress: ' + esc(a.progress) + '</p>' : '') +
        steps(a) +
        '<button type="button" class="btn btn-outline btn-sm" data-gr-open="' + a.id + '" aria-expanded="' + (open[a.id] ? 'true' : 'false') + '">Update progress</button>' +
        '<form class="gr-form" data-gr-review="' + a.id + '"' + (open[a.id] ? '' : ' hidden') + '>' +
        '<label class="gr-wide">What has moved? <textarea name="progress" rows="2" maxlength="600">' + esc(a.progress) + '</textarea></label>' +
        '<label>Where it stands <select name="status">' + st + '</select></label>' +
        '<p class="gr-wide"><button type="submit" class="btn btn-primary btn-sm">Save progress</button></p></form></li>';
    }).join('') + '</ul>';
  }
  /* A goal's dated steps (lib/GoalCoach.php): the next one first, one tap to tick or move it. */
  function steps(a) {
    if (a.status !== 'open') return '';
    var list = a.steps || [];
    if (!list.length) return '<p><button type="button" class="btn btn-outline btn-sm" data-gr-plan="' + a.id + '">Plan steps for this goal</button></p>';
    var left = list.filter(function (s) { return !s.done; }).length;
    var today = new Date().toISOString().slice(0, 10);
    var next = list.filter(function (s) { return !s.done; })[0];
    var item = function (s, focus) {
      var late = !s.done && s.due_on < today;
      var when = new Date(s.due_on + 'T12:00:00').toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', month: 'short' });
      return '<li class="gr-step' + (s.done ? ' is-done' : '') + (focus ? ' is-next' : '') + '"><label class="gr-step-chk"><input type="checkbox" data-gr-step="' + s.id + '"' + (s.done ? ' checked' : '') + '> <span>' + esc(s.title) + '</span></label>' +
        '<span class="pcard-note">' + (s.done ? 'Done' : (late ? 'Planned for ' : 'By ') + esc(when)) + (s.done_when ? ' · Done when: ' + esc(s.done_when) : '') + '</span>' +
        (s.resource_url ? ' <a href="' + esc(s.resource_url) + '"' + (/^https?:/.test(s.resource_url) ? ' target="_blank" rel="noopener"' : '') + '>' + esc(s.resource_label) + '</a>' : '') +
        (focus ? ' <label class="gr-step-move">Move it to <input type="date" data-gr-move="' + s.id + '" min="' + today + '" value="' + esc(s.due_on) + '"></label>' : '') + '</li>';
    };
    var rest = list.filter(function (s) { return s !== next; });
    return '<p class="pcard-note">' + (list.length - left) + ' of ' + list.length + ' steps done' + (left ? '. Your next step:' : '. Well done.') + '</p>' +
      (next ? '<ol class="gr-steps">' + item(next, true) + '</ol>' : '') +
      (rest.length ? '<details class="gr-all"><summary>See all ' + list.length + ' steps</summary><ol class="gr-steps">' + rest.map(function (s) { return item(s, false); }).join('') + '</ol>' +
        '<p><button type="button" class="btn btn-ghost btn-sm" data-gr-plan="' + a.id + '">Plan the open steps again</button></p></details>' : '');
  }
  function picks(p, o) {
    var box = $('[data-gr-picks]'), h = '';
    if (p.role && p.role.status === 'confirmed') h += '<p>Your role: <b>' + esc(p.role.title) + '</b> · Confirmed</p>';
    else {
      var groups = {};
      o.roles.forEach(function (r) { (groups[r.section] = groups[r.section] || []).push(r); });
      h += '<form class="gr-form" data-gr-role><label class="gr-wide">The role I would like' + (p.role ? ' <span class="gr-tag">' + esc(p.role.status_label) + '</span>' : '') +
        '<select name="role" required><option value="">Choose a role</option>' + Object.keys(groups).map(function (g) {
          return '<optgroup label="' + esc(g) + '">' + groups[g].map(function (r) { return '<option value="' + esc(r.key) + '"' + (p.role && p.role.role_key === r.key ? ' selected' : '') + '>' + esc(r.title) + ': ' + esc(r.duties) + '</option>'; }).join('') + '</optgroup>';
        }).join('') + '</select></label><p class="gr-wide"><button type="submit" class="btn btn-primary btn-sm">' + (p.role ? 'Change my request' : 'Ask for this role') + '</button></p></form>';
    }
    if (p.project) h += '<p>This session (' + esc(p.session.label) + ') you volunteer for <b>' + esc(p.project.project_name) + '</b> · ' + esc(p.project.status_label) + '</p>';
    else if (o.projects.length) h += '<form class="gr-form" data-gr-project><label class="gr-wide">My project for ' + esc(p.session.label) + '<select name="project" required><option value="">Choose a project</option>' +
      o.projects.map(function (x) { return '<option value="' + x.id + '">' + esc(x.name) + '</option>'; }).join('') + '</select></label><p class="gr-wide"><button type="submit" class="btn btn-primary btn-sm">Volunteer for this project</button></p></form>';
    if (p.ideas && p.ideas.length) h += '<h3 class="gr-h3">My ideas</h3><ul class="gr-roles">' + p.ideas.map(function (i) {
      return '<li><b>' + esc(i.title) + '</b> · ' + esc(i.status_label) + (i.reason ? '<br><span class="pcard-note">' + esc(i.reason) + '</span>' : '') + '</li>';
    }).join('') + '</ul>';
    box.innerHTML = h;
  }
  function pickSay(r, ok) { var m = $('[data-gr-pickmsg]'); m.textContent = r.ok ? ok : (r.error || 'Not saved.'); m.hidden = false; if (r.ok) load(); }
  function roles(list, status) {
    $('[data-gr-roles]').innerHTML = '<p class="pcard-note">Membership: <b>' + esc(status) + '</b></p>' + (list.length ? '<ul class="gr-roles">' + list.map(function (r) {
      return '<li><b>' + esc(r.title) + '</b> · ' + esc(r.kind_label) + '<br><span class="pcard-note">' + esc(r.department_label) + ' · ' + esc(r.project_name) +
        (r.reports_to_name ? ' · you report to ' + esc(r.reports_to_name) : '') + (r.starts_on ? ' · since ' + esc(r.starts_on) : '') + '</span>' + (r.duties ? '<br>' + esc(r.duties) : '') + '</li>';
    }).join('') + '</ul>' : '<p class="pcard-note">You hold no role yet. Ask for one under How I serve.</p>');
  }
  function details(d, pct) {
    var f = $('[data-gr-details]');
    f.elements.education.value = d.education; f.elements.history.value = d.history;
    f.elements.hours.value = d.hours; f.elements.mode.value = d.mode; f.elements.birthday_show.value = d.birthday_show;
    chips($('[data-gr-days]'), 'days', { mon: 'Mon', tue: 'Tue', wed: 'Wed', thu: 'Thu', fri: 'Fri', sat: 'Sat', sun: 'Sun' }, d.days);
    chips($('[data-gr-skills]'), 'skills', opts.skills, d.skills);
    chips($('[data-gr-interests]'), 'interests', opts.categories, d.interests);
    f.elements.vision.value = d.vision || ''; f.elements.qualifications.value = d.qualifications || '';
    f.elements.business_name.value = d.business_name || ''; f.elements.business_sector.value = d.business_sector || '';
    f.elements.business_about.value = d.business_about || ''; f.elements.business_listed.checked = !!d.business_listed;
    if (d.business_name) $('[data-gr-biz]').open = true;
    chips($('[data-gr-strengths]'), 'strengths', opts.strengths, d.strengths || []);
    chips($('[data-gr-develop]'), 'develop', opts.strengths, d.develop || []);
    $('[data-gr-consent]').hidden = d.consented;
    $('[data-gr-complete]').textContent = d.consented ? 'Your details are ' + pct + '% complete.' : 'Add these once, and the office can match you to roles and projects that fit.';
  }
  function load() {
    call('load').then(function (r) {
      if (!r.ok) { $('[data-gr-goals]').innerHTML = '<p class="pcard-note">' + esc(r.error || 'Could not load.') + '</p>'; return; }
      if (!opts) {
        opts = r.options;
        $('[data-gr-year]').textContent = opts.year;
        options($('[data-gr-cats]'), opts.categories);
        options($('[data-gr-hours]'), opts.hours, 'Choose');
        options($('[data-gr-modes]'), opts.modes, 'Choose');
        options($('[data-gr-bday]'), opts.birthday_show);
        options($('[data-gr-sector]'), opts.sectors, 'Choose');
        $('[data-gr-consent-text]').textContent = opts.consent_text;
        $('[data-gr-skillmax]').textContent = '(up to ' + opts.skills_max + ')';
      }
      goals(r.aspirations); roles(r.roles, r.status); details(r.details, r.completeness); picks(r.picks, r.pick_options);
    });
  }
  app.addEventListener('click', function (e) {
    var t = e.target.closest('[data-gr-open],[data-gr-clear],[data-gr-plan]');
    if (!t) return;
    if (t.hasAttribute('data-gr-plan')) {
      t.disabled = true; t.textContent = 'Planning…';
      call('plan', { id: +t.getAttribute('data-gr-plan') }).then(function (r) { if (!r.ok) window.alert(r.error || 'Could not plan it.'); load(); });
      return;
    }
    if (t.hasAttribute('data-gr-open')) { var id = t.getAttribute('data-gr-open'); open[id] = !open[id]; load(); return; }
    if (!window.confirm('Clear your education, availability, experience and skills? Your goals stay.')) return;
    call('clear', {}).then(function (r) { r.ok ? (say('Your details are cleared.'), load()) : say(r.error || 'Could not clear them.', true); });
  });
  app.addEventListener('change', function (e) {
    var t = e.target;
    if (t.hasAttribute('data-gr-step')) call('step', { id: +t.getAttribute('data-gr-step'), done: t.checked }).then(function (r) { if (!r.ok) window.alert(r.error || 'Not saved.'); load(); });
    else if (t.hasAttribute('data-gr-move') && t.value) call('step_move', { id: +t.getAttribute('data-gr-move'), date: t.value }).then(function (r) { if (!r.ok) window.alert(r.error || 'Not moved.'); load(); });
  });
  app.addEventListener('submit', function (e) {
    var f = e.target;
    if (f.hasAttribute('data-gr-role')) { e.preventDefault(); call('pick_role', { role: f.elements.role.value }).then(function (r) { pickSay(r, 'Sent. Staff will confirm your role.'); }); return; }
    if (f.hasAttribute('data-gr-project')) { e.preventDefault(); call('pick_project', { project: +f.elements.project.value }).then(function (r) { pickSay(r, 'Sent. Staff will confirm your project.'); }); return; }
    if (f.hasAttribute('data-gr-idea')) { e.preventDefault(); call('idea', { kind: f.elements.kind.value, title: f.elements.title.value, summary: f.elements.summary.value }).then(function (r) { if (r.ok) f.reset(); pickSay(r, 'Thank you. Staff will look at your idea.'); }); return; }
    if (f.hasAttribute('data-gr-add')) {
      e.preventDefault();
      call('add', { year: opts.year, text: f.elements.text.value, category: f.elements.category.value, share: f.elements.share.value }).then(function (r) {
        if (!r.ok) { window.alert(r.error || 'Could not add it.'); return; }
        f.reset(); load();
      });
    } else if (f.hasAttribute('data-gr-review')) {
      e.preventDefault();
      var id = +f.getAttribute('data-gr-review');
      call('review', { id: id, progress: f.elements.progress.value, status: f.elements.status.value }).then(function (r) {
        if (!r.ok) { window.alert(r.error || 'Could not save it.'); return; }
        open[id] = false; load();
      });
    } else if (f.hasAttribute('data-gr-details')) {
      e.preventDefault();
      var picked = function (n) { return Array.prototype.map.call(f.querySelectorAll('input[name="' + n + '"]:checked'), function (i) { return i.value; }); };
      call('details', {
        education: f.elements.education.value, history: f.elements.history.value, hours: f.elements.hours.value, mode: f.elements.mode.value,
        birthday_show: f.elements.birthday_show.value, days: picked('days'), skills: picked('skills'), interests: picked('interests'),
        vision: f.elements.vision.value, qualifications: f.elements.qualifications.value, strengths: picked('strengths'), develop: picked('develop'),
        business_name: f.elements.business_name.value, business_sector: f.elements.business_sector.value,
        business_about: f.elements.business_about.value, business_listed: f.elements.business_listed.checked,
        consent: f.elements.consent.checked, consent_version: opts.consent_version
      }).then(function (r) { r.ok ? (say('Saved.'), load()) : say(r.error || 'Could not save.', true); });
    }
  });
  load();
})();
