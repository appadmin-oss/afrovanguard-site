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
  var API = '/portal/growth.php', CSRF = app.getAttribute('data-csrf') || '', opts = null, open = {}, byId = {};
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
  /* My goals (ADR 0133): a progress bar from the steps, the deadline, the next step to tick, and "how is it going?". */
  function gsay(t, bad) { var m = $('[data-gr-gmsg]'); m.textContent = t || ''; m.hidden = !t; m.classList.toggle('is-bad', !!bad); }
  function day(d, o) { return new Date(d + 'T12:00:00').toLocaleDateString(undefined, o || { day: 'numeric', month: 'short', year: 'numeric' }); }
  function left(d) {
    var n = Math.round((new Date(d + 'T12:00:00') - new Date(opts.today + 'T12:00:00')) / 86400000);
    if (n < 0) return 'past its date';
    if (n === 0) return 'today';
    if (n < 14) return n + ' day' + (n === 1 ? '' : 's') + ' left';
    if (n < 70) return Math.round(n / 7) + ' weeks left';
    return Math.round(n / 30) + ' months left';
  }
  function goals(list) {
    var box = $('[data-gr-goals]'), sum = $('[data-gr-sum]');
    byId = {}; list.forEach(function (a) { byId[a.id] = a; });
    var rank = { open: 0, achieved: 1, dropped: 2 };
    var year = list.filter(function (a) { return a.year === opts.year || a.status === 'open'; })
      .sort(function (a, b) { return (rank[a.status] - rank[b.status]) || (a.deadline < b.deadline ? -1 : a.deadline > b.deadline ? 1 : a.id - b.id); });
    var openGoals = year.filter(function (a) { return a.status === 'open'; });
    $('[data-gr-new]').open = !openGoals.length;
    if (!year.length) { sum.hidden = true; box.innerHTML = '<p class="pcard-note">No goals for ' + opts.year + ' yet. Start with one thing you would be proud of by December.</p>'; return; }
    var done = 0, all = 0, next = null;
    openGoals.forEach(function (a) { (a.steps || []).forEach(function (s) { all++; if (s.done) done++; else if (!next || s.due_on < next.due_on) next = s; }); });
    var won = year.filter(function (a) { return a.status === 'achieved'; }).length;
    sum.innerHTML = '<b>' + openGoals.length + '</b> goal' + (openGoals.length === 1 ? '' : 's') + ' in progress' + (won ? ' · <b>' + won + '</b> achieved' : '') +
      (all ? ' · ' + done + ' of ' + all + ' steps done' : '') + (next ? '<br>Next: <b>' + esc(next.title) + '</b>, ' + esc(day(next.due_on, { weekday: 'short', day: 'numeric', month: 'short' })) : '');
    sum.hidden = false;
    box.innerHTML = '<ul class="gr-goals">' + year.map(goal).join('') + '</ul>';
  }
  function goal(a) {
    var list = a.steps || [], n = list.filter(function (s) { return s.done; }).length;
    var pct = a.status === 'achieved' ? 100 : (list.length ? Math.round(100 * n / list.length) : 0);
    var meta = [a.category_label, (a.status === 'open' ? 'By ' + day(a.deadline) + ' (' + left(a.deadline) + ')' : a.status_label), a.share === 'mentor' ? 'Shared with my mentors' : 'Private'];
    if (a.checkin) meta.push(a.checkin_label + ' · ' + day(a.checkin_at.slice(0, 10), { day: 'numeric', month: 'short' }));
    var h = '<li class="gr-goal is-' + esc(a.status) + '" id="goal-' + a.id + '">' +
      '<p class="gr-goal-text">' + esc(a.text) + '</p>' +
      '<div class="gr-bar" role="progressbar" aria-label="Progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + pct + '"><span style="width:' + pct + '%"></span></div>' +
      '<p class="gr-meta">' + (list.length ? n + ' of ' + list.length + ' steps · ' : '') + meta.map(esc).join(' · ') + '</p>' +
      (a.done_when ? '<p class="pcard-note">Done when: ' + esc(a.done_when) + '</p>' : '') +
      (a.progress ? '<p class="pcard-note">Last note: ' + esc(a.progress) + '</p>' : '');
    if (a.status === 'achieved') return h + '<p class="gr-won">Achieved. Well done.</p><p class="gr-acts"><button type="button" class="btn btn-ghost btn-sm" data-gr-status="open" data-id="' + a.id + '">Reopen goal</button></p></li>';
    if (a.status === 'dropped') return h + '<p class="gr-acts"><button type="button" class="btn btn-ghost btn-sm" data-gr-status="open" data-id="' + a.id + '">Reopen goal</button></p></li>';
    var o = open[a.id] || '';
    h += steps(a) +
      '<p class="gr-acts"><button type="button" class="btn btn-outline btn-sm" data-gr-panel="c" data-id="' + a.id + '" aria-expanded="' + (o === 'c') + '">Say how it is going</button>' +
      '<button type="button" class="btn btn-ghost btn-sm" data-gr-panel="e" data-id="' + a.id + '" aria-expanded="' + (o === 'e') + '">Edit goal</button>' +
      '<button type="button" class="btn btn-ghost btn-sm" data-gr-status="achieved" data-id="' + a.id + '">Mark achieved</button>' +
      '<button type="button" class="btn btn-ghost btn-sm" data-gr-status="dropped" data-id="' + a.id + '">Set aside</button></p>';
    if (o === 'c') h += '<form class="gr-form gr-panel" data-gr-checkin="' + a.id + '">' +
      '<label class="gr-wide">A line on what moved <span class="pcard-note">(optional)</span><textarea name="note" rows="2" maxlength="600"></textarea></label>' +
      '<p class="gr-wide gr-how"><button type="submit" class="btn btn-primary btn-sm" value="on_track">I am on track</button>' +
      '<button type="submit" class="btn btn-outline btn-sm" value="stuck">I am stuck</button>' +
      '<button type="submit" class="btn btn-outline btn-sm" value="help">Ask my mentor for help</button></p>' +
      '<p class="gr-wide pcard-note">"Ask my mentor for help" tells your mentors and circle lead that you asked' + (a.share === 'mentor' ? ', with this goal.' : '. The goal stays private: they only learn that you asked.') + '</p></form>';
    if (o === 'e') h += '<form class="gr-form gr-panel" data-gr-edit="' + a.id + '">' +
      '<label class="gr-wide">The goal <textarea name="text" rows="2" maxlength="600" required>' + esc(a.text) + '</textarea></label>' +
      '<label>By when <input type="date" name="target_on" value="' + esc(a.target_on) + '"></label>' +
      '<label>Kind of goal <select name="category">' + Object.keys(opts.categories).map(function (k) { return '<option value="' + esc(k) + '"' + (k === a.category ? ' selected' : '') + '>' + esc(opts.categories[k]) + '</option>'; }).join('') + '</select></label>' +
      '<label class="gr-wide">How will you know it is done? <input name="done_when" maxlength="300" value="' + esc(a.done_when) + '"></label>' +
      '<label class="gr-check gr-wide"><input type="checkbox" name="share" value="mentor"' + (a.share === 'mentor' ? ' checked' : '') + '> Let my mentors and circle lead see it</label>' +
      '<p class="gr-wide"><button type="submit" class="btn btn-primary btn-sm">Save goal</button></p></form>';
    return h + '</li>';
  }
  /* A goal's dated steps (lib/GoalCoach.php): the next one first with one tap to finish it; all of them, the member's own included, below. */
  function steps(a) {
    var list = a.steps || [];
    if (!list.length) return '<p><button type="button" class="btn btn-outline btn-sm" data-gr-plan="' + a.id + '">Plan steps for this goal</button></p>';
    var next = list.filter(function (s) { return !s.done; })[0];
    var item = function (s) {
      var late = !s.done && s.due_on < opts.today;
      return '<li class="gr-step' + (s.done ? ' is-done' : '') + (late ? ' is-late' : '') + '"><label class="gr-step-chk"><input type="checkbox" data-gr-step="' + s.id + '"' + (s.done ? ' checked' : '') + '> <span>' + esc(s.title) + '</span></label>' +
        '<span class="pcard-note">' + (s.done ? 'Done' : (late ? 'Was due ' : 'By ') + esc(day(s.due_on, { weekday: 'short', day: 'numeric', month: 'short' }))) + '</span>' +
        (!s.done ? ' <button type="button" class="gr-x" data-gr-rm="' + s.id + '" aria-label="Remove step: ' + esc(s.title) + '">Remove</button>' : '') + '</li>';
    };
    var h = '';
    if (next) {
      var late = next.due_on < opts.today;
      h += '<div class="gr-next' + (late ? ' is-late' : '') + '"><p class="gr-next-h">Next step</p><p class="gr-next-t">' + esc(next.title) + '</p>' +
        '<p class="pcard-note">' + (late ? 'Was due ' : 'By ') + esc(day(next.due_on, { weekday: 'long', day: 'numeric', month: 'short' })) + (next.done_when ? ' · Done when: ' + esc(next.done_when) : '') +
        (next.resource_url ? ' · <a href="' + esc(next.resource_url) + '"' + (/^https?:/.test(next.resource_url) ? ' target="_blank" rel="noopener"' : '') + '>' + esc(next.resource_label) + '</a>' : '') + '</p>' +
        '<p class="gr-acts"><button type="button" class="btn btn-primary btn-sm" data-gr-done="' + next.id + '">Mark step done</button>' +
        '<label class="gr-step-move">Move it to <input type="date" data-gr-move="' + next.id + '" min="' + esc(opts.today) + '" value="' + esc(next.due_on) + '"></label></p></div>';
    } else h += '<p class="gr-won">Every step is done. Mark the goal achieved, or add a step.</p>';
    h += '<details class="gr-all"' + (open['s' + a.id] ? ' open' : '') + ' data-gr-all="' + a.id + '"><summary>All steps (' + list.length + ')</summary><ol class="gr-steps">' + list.map(item).join('') + '</ol>' +
      (list.length < opts.max_steps ? '<form class="gr-form gr-addstep" data-gr-addstep="' + a.id + '"><label>A step of my own <input name="title" maxlength="200" required placeholder="e.g. Ask two people for feedback"></label>' +
        '<label>By <input type="date" name="date" min="' + esc(opts.today) + '" required></label><p><button type="submit" class="btn btn-outline btn-sm">Add step</button></p></form>' : '') +
      '<p><button type="button" class="btn btn-ghost btn-sm" data-gr-plan="' + a.id + '">Plan the open steps again</button></p></details>';
    return h;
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
      app.querySelectorAll('[data-gr-all]').forEach(function (d) { if (d.open) open['s' + d.getAttribute('data-gr-all')] = true; else delete open['s' + d.getAttribute('data-gr-all')]; });
      if (!opts) {
        opts = r.options;
        $('[data-gr-year]').textContent = opts.year;
        options($('[data-gr-cats]'), opts.categories, 'Choose for me');
        $('[data-gr-target]').min = opts.today;
        $('[data-gr-examples]').innerHTML = '<span class="pcard-note">Need a start? Tap one:</span> ' + Object.keys(opts.examples).map(function (k) {
          return '<button type="button" class="gr-ex" data-gr-ex="' + esc(k) + '">' + esc(opts.examples[k]) + '</button>';
        }).join('');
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
  function after(r, ok) { if (!r.ok) { gsay(r.error || 'Not saved.', true); return; } gsay(ok || ''); load(); }
  app.addEventListener('click', function (e) {
    var t = e.target.closest('[data-gr-panel],[data-gr-clear],[data-gr-plan],[data-gr-done],[data-gr-rm],[data-gr-status],[data-gr-ex]');
    if (!t) return;
    if (t.hasAttribute('data-gr-ex')) {
      var f = $('[data-gr-add]'), k = t.getAttribute('data-gr-ex');
      f.elements.text.value = opts.examples[k]; f.elements.category.value = k; f.elements.text.focus(); return;
    }
    if (t.hasAttribute('data-gr-plan')) {
      t.disabled = true; t.textContent = 'Planning…';
      call('plan', { id: +t.getAttribute('data-gr-plan') }).then(function (r) { after(r, 'Your steps are planned. Move any date that does not suit you.'); });
      return;
    }
    if (t.hasAttribute('data-gr-done')) { t.disabled = true; call('step', { id: +t.getAttribute('data-gr-done'), done: true }).then(function (r) { after(r, 'Step done. Keep going.'); }); return; }
    if (t.hasAttribute('data-gr-rm')) {
      if (!window.confirm('Remove this step?')) return;
      call('step_remove', { id: +t.getAttribute('data-gr-rm') }).then(function (r) { after(r, 'Step removed.'); }); return;
    }
    if (t.hasAttribute('data-gr-status')) {
      var id = +t.getAttribute('data-id'), st = t.getAttribute('data-gr-status');
      if (st === 'dropped' && !window.confirm('Set this goal aside? You can reopen it later.')) return;
      call('review', { id: id, progress: (byId[id] || {}).progress || '', status: st }).then(function (r) { after(r, st === 'achieved' ? 'Goal achieved. Well done.' : st === 'dropped' ? 'Goal set aside.' : 'Goal reopened.'); });
      return;
    }
    if (t.hasAttribute('data-gr-panel')) { var gid = t.getAttribute('data-id'), p = t.getAttribute('data-gr-panel'); open[gid] = open[gid] === p ? '' : p; load(); return; }
    if (!window.confirm('Clear your education, availability, experience and skills? Your goals stay.')) return;
    call('clear', {}).then(function (r) { r.ok ? (say('Your details are cleared.'), load()) : say(r.error || 'Could not clear them.', true); });
  });
  app.addEventListener('change', function (e) {
    var t = e.target;
    if (t.hasAttribute('data-gr-step')) call('step', { id: +t.getAttribute('data-gr-step'), done: t.checked }).then(function (r) { after(r); });
    else if (t.hasAttribute('data-gr-move') && t.value) call('step_move', { id: +t.getAttribute('data-gr-move'), date: t.value }).then(function (r) { after(r, 'Step moved.'); });
  });
  app.addEventListener('submit', function (e) {
    var f = e.target;
    if (f.hasAttribute('data-gr-role')) { e.preventDefault(); call('pick_role', { role: f.elements.role.value }).then(function (r) { pickSay(r, 'Sent. Staff will confirm your role.'); }); return; }
    if (f.hasAttribute('data-gr-project')) { e.preventDefault(); call('pick_project', { project: +f.elements.project.value }).then(function (r) { pickSay(r, 'Sent. Staff will confirm your project.'); }); return; }
    if (f.hasAttribute('data-gr-idea')) { e.preventDefault(); call('idea', { kind: f.elements.kind.value, title: f.elements.title.value, summary: f.elements.summary.value }).then(function (r) { if (r.ok) f.reset(); pickSay(r, 'Thank you. Staff will look at your idea.'); }); return; }
    if (f.hasAttribute('data-gr-add')) {
      e.preventDefault();
      call('add', { year: opts.year, text: f.elements.text.value, category: f.elements.category.value, target_on: f.elements.target_on.value,
                    done_when: f.elements.done_when.value, share: f.elements.share.checked ? 'mentor' : 'private' }).then(function (r) {
        if (!r.ok) { gsay(r.error || 'Could not add it.', true); return; }
        f.reset(); gsay('Goal added' + (r.steps && r.steps.length ? ', with ' + r.steps.length + ' first steps planned. Tick each one as you go.' : '.')); load();
      });
    } else if (f.hasAttribute('data-gr-checkin')) {
      e.preventDefault();
      var how = (e.submitter && e.submitter.value) || 'on_track';
      call('checkin', { id: +f.getAttribute('data-gr-checkin'), how: how, note: f.elements.note.value }).then(function (r) {
        if (r.ok) open[f.getAttribute('data-gr-checkin')] = '';
        after(r, how === 'help' ? (r.told ? 'Sent. ' + r.told + (r.told === 1 ? ' person who walks' : ' people who walk') + ' with you will get in touch.' : 'Noted. You have no mentor or circle lead yet: find one under Mentorship.')
          : how === 'stuck' ? 'Noted. Try making the next step smaller, or ask your mentor for help.' : 'Noted. Keep going.');
      });
    } else if (f.hasAttribute('data-gr-edit')) {
      e.preventDefault();
      var gid = f.getAttribute('data-gr-edit');
      call('update', { id: +gid, text: f.elements.text.value, category: f.elements.category.value, target_on: f.elements.target_on.value,
                       done_when: f.elements.done_when.value, share: f.elements.share.checked ? 'mentor' : 'private' }).then(function (r) { if (r.ok) open[gid] = ''; after(r, 'Goal saved.'); });
    } else if (f.hasAttribute('data-gr-addstep')) {
      e.preventDefault();
      var sid = f.getAttribute('data-gr-addstep'); open['s' + sid] = true;
      call('step_add', { id: +sid, title: f.elements.title.value, date: f.elements.date.value }).then(function (r) { after(r, 'Step added.'); });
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
