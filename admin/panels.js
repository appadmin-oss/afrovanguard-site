/* ============================================================
   Studio — Presentations (admin/panels.js)
   The end-of-course presentation judged by an independent panel
   (lib/PanelReview.php): per-course settings, sessions, the panel,
   bookings, conflicts, agreement, amendment and release, and the
   audit trail. Panellists score from /academy/panels.php, not here.
   Runbook: docs/academy/panel-presentations.md
   Uses window.AvAdmin (api, post, toast) from admin/app.js.
   Every action is a <form data-pn-act="…">: no inline handlers.
   ============================================================ */
(function () {
  'use strict';
  var A = window.AvAdmin;
  if (!A) return;
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function when(t) {
    if (!t) return '—';
    var d = new Date(String(t).replace(' ', 'T') + 'Z');
    return isNaN(d) ? esc(t) : d.toLocaleString('en-GB', { timeZone: 'Africa/Lagos', weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) + ' (Lagos)';
  }
  function pct(v) { return v === null || v === undefined || v === '' ? '—' : (Math.round(v * 10) / 10) + '%'; }
  var STANDING = { undeclared: 'Not declared', clear: 'No conflict', accepted: 'Conflict accepted', pending: 'Conflict: decision needed', excluded: 'Excluded (conflict)' };
  var ROLE = { lead: 'Course lead', instructor: 'Instructor', assistant: 'Assistant', examiner: 'External examiner' };

  var ready = false, courseId = 0, uid = 0;
  function id(p) { uid += 1; return 'pn' + p + uid; }

  /* ── A small labelled field ── */
  function field(label, html, hint) {
    var fid = id('f');
    return '<div class="pn-field"><label for="' + fid + '">' + esc(label) + '</label>' + html.replace('{id}', fid) +
      (hint ? '<span class="pn-hint">' + esc(hint) + '</span>' : '') + '</div>';
  }
  function hidden(o) { return Object.keys(o).map(function (k) { return '<input type="hidden" name="' + esc(k) + '" value="' + esc(o[k]) + '" />'; }).join(''); }
  function form(act, hid, inner, button, cls) {
    return '<form class="pn-form ' + (cls || '') + '" data-pn-act="' + esc(act) + '">' + hidden(hid) + inner +
      '<button class="btn ' + (/cancel|remove|unbook|exclude/i.test(button) ? 'btn-outline' : 'btn-primary') + ' btn-sm" type="submit">' + esc(button) + '</button></form>';
  }
  function reason(label) { return field(label || 'Reason (logged)', '<input type="text" id="{id}" name="reason" required minlength="5" maxlength="500" />'); }

  /* ── Overview: every course ── */
  function loadOverview() {
    var box = $('#pnOverview');
    box.innerHTML = '<p class="muted">Loading…</p>';
    A.api('panel_overview').then(function (r) {
      if (!r.data || !r.data.ok) { box.innerHTML = '<p class="pn-err" role="alert">' + esc((r.data && r.data.error) || 'Could not load the courses.') + '</p>'; return; }
      var rows = r.data.courses || [];
      if (!rows.length) { box.innerHTML = A.emptyHtml('No courses yet.'); return; }
      box.innerHTML = '<table class="table pn-table sui-table"><caption class="sr-only">Courses and their presentation</caption><thead><tr><th scope="col">Course</th><th scope="col">Presentation</th><th scope="col">Sessions scheduled</th><th scope="col">Learners booked</th><th scope="col">Results to release</th></tr></thead><tbody>' +
        rows.map(function (c) {
          return '<tr><th scope="row"><button type="button" class="btn-link" data-pn-open="' + c.id + '">' + esc(c.title) + '</button>' + (c.status !== 'published' ? ' <span class="pn-pill">' + esc(c.status) + '</span>' : '') + '</th>' +
            '<td>' + (c.enabled ? '<span class="pn-pill pn-pill--on">On</span>' : '<span class="pn-pill">Off</span>') + '</td>' +
            '<td>' + c.sessions + '</td><td>' + c.booked + '</td><td>' + (c.awaiting_release ? '<strong>' + c.awaiting_release + '</strong>' : '0') + '</td></tr>';
        }).join('') + '</tbody></table>';
    });
  }

  /* ── One course ── */
  function openCourse(cid) {
    courseId = cid;
    $('#pnList').hidden = true;
    var box = $('#pnCourse');
    box.hidden = false;
    box.innerHTML = '<p class="muted">Loading…</p>';
    A.api('panel_course&course_id=' + cid).then(function (r) {
      if (!r.data || !r.data.ok) { box.innerHTML = '<p class="pn-err" role="alert">' + esc((r.data && r.data.error) || 'Could not load the course.') + '</p>'; return; }
      box.innerHTML = drawCourse(r.data);
      var h = $('#pnCourseH', box); if (h) h.focus();
    });
  }
  function back() { courseId = 0; $('#pnCourse').hidden = true; $('#pnList').hidden = false; loadOverview(); var b = $('[data-pn-open]'); if (b) b.focus(); }

  function drawCourse(d) {
    var s = d.settings, c = d.course;
    var h = '<p class="studio-crumb"><button type="button" class="btn-link" data-pn-back="1"><span aria-hidden="true">←</span> All courses</button></p>' +
      '<h2 id="pnCourseH" tabindex="-1">' + esc(c.title) + '</h2>' +
      '<p class="muted">Pass mark ' + s.pass_mark + '% (the course\'s own, set by its lead). ' + (s.enabled ? 'The certificate needs a released, passing panel result. Nobody can override that.' : 'Off: the certificate works as it always has. Turning it on revokes every certificate held without a passing presentation; each comes back once its learner passes.') +
      ' <a href="/academy/presentation.php?course=' + encodeURIComponent(c.slug) + '">Learner page</a></p>';

    /* Settings */
    h += '<section class="pn-sec" aria-labelledby="pnSetH"><h3 id="pnSetH">Settings</h3>' +
      '<form class="pn-form pn-form--wide" data-pn-act="panel_settings_save">' + hidden({ course_id: c.id }) +
      (s.required ? '<p class="pn-field"><strong>Required on every course.</strong> The presentation cannot be turned off; the certificate needs a released, passing result.</p><input type="hidden" name="enabled" value="1" />'
                  : '<div class="pn-field pn-check"><input type="checkbox" id="pnEn" name="enabled" value="1"' + (s.enabled ? ' checked' : '') + ' /><label for="pnEn">Presentation is on for this course</label></div>') +
      field('Brief for learners', '<textarea id="{id}" name="brief" rows="12" required>' + esc(s.brief) + '</textarea>', 'Generated from the course\'s outcomes and lessons. Edit it, or regenerate below.') +
      '<p><button type="button" class="btn btn-outline btn-sm" data-pn-regen="1">Regenerate the brief from the course</button></p>' +
      field('Rubric (one criterion a line: Name | max points | 0: level; 15: level; …)', '<textarea id="{id}" name="rubric" rows="6" required>' + esc(s.rubric_text) + '</textarea>', 'Out of ' + s.max_points + ' points now.') +
      '<div class="pn-row">' +
      field('Disagreement threshold (points)', '<input type="number" id="{id}" name="threshold" min="1" max="100" value="' + s.threshold + '" required />', 'A spread over this needs a reconciliation note.') +
      field('Presentation length (minutes)', '<input type="number" id="{id}" name="duration_min" min="5" max="180" value="' + s.duration_min + '" required />') +
      '</div>' +
      (s.enabled && !s.required ? field('Reason, if turning it off (logged)', '<input type="text" id="{id}" name="reason" maxlength="500" />') : '') +
      '<button class="btn btn-primary btn-sm" type="submit">Save settings</button>' +
      (s.updated_at ? ' <span class="pn-hint">Last saved by ' + esc(s.updated_by) + ', ' + when(s.updated_at) + '</span>' : '') +
      '</form></section>';

    /* Sessions */
    h += '<section class="pn-sec" aria-labelledby="pnSesH"><h3 id="pnSesH">Sessions</h3>';
    if (!s.enabled) h += '<p class="muted">Turn the presentation on to schedule sessions.</p>';
    else {
      h += '<details class="pn-add"><summary>Schedule a session</summary>' +
        form('panel_session_save', { course_id: c.id },
          '<div class="pn-row">' +
          field('Starts (Lagos time)', '<input type="datetime-local" id="{id}" name="starts" required />') +
          field('Ends (optional)', '<input type="datetime-local" id="{id}" name="ends" />', 'Empty: two hours.') +
          field('Capacity', '<input type="number" id="{id}" name="capacity" min="1" max="60" value="8" required />') + '</div>' +
          field('Venue', '<input type="text" id="{id}" name="venue" maxlength="300" />') +
          field('Online link (https://)', '<input type="url" id="{id}" name="link" maxlength="500" />', 'A venue, a link, or both.') +
          field('Notes for the panel', '<textarea id="{id}" name="notes" rows="2" maxlength="2000"></textarea>'),
          'Schedule') + '</details>';
    }
    var sess = d.sessions || [];
    if (!sess.length) h += A.emptyHtml('No sessions yet.');
    sess.forEach(function (x) { h += drawSession(x, s); });
    h += '</section>';

    /* Audit trail */
    var ev = d.events || [];
    h += '<section class="pn-sec" aria-labelledby="pnEvH"><h3 id="pnEvH">Audit trail</h3>' + (ev.length
      ? '<table class="table pn-table sui-table"><caption class="sr-only">The latest 60 changes, newest first</caption><thead><tr><th scope="col">When</th><th scope="col">What</th><th scope="col">Detail</th><th scope="col">By</th></tr></thead><tbody>' +
        ev.map(function (e) { return '<tr><td class="pn-nowrap">' + when(e.created_at) + '</td><td>' + esc(e.action) + '</td><td>' + esc(e.detail) + '</td><td>' + esc(e.actor) + '</td></tr>'; }).join('') + '</tbody></table>'
      : A.emptyHtml('Nothing yet.')) + '</section>';
    return h;
  }

  function drawSession(x, s) {
    var live = x.status === 'scheduled';
    var h = '<article class="pn-session" aria-labelledby="pnS' + x.id + '"><h4 id="pnS' + x.id + '">' + when(x.starts_at) +
      (live ? '' : ' <span class="pn-pill pn-pill--bad">Cancelled</span>') + '</h4>' +
      '<p class="pn-meta">' + esc(x.venue || '') + (x.venue && x.link ? ' · ' : '') + (x.link ? '<a href="' + esc(x.link) + '" rel="noopener">' + esc(x.link) + '</a>' : '') +
      ' · capacity ' + x.capacity + (x.cancel_reason ? ' · cancelled: ' + esc(x.cancel_reason) : '') + '</p>';

    /* Panel */
    h += '<h5>Panel</h5>';
    if (live) h += x.check.ok ? '<p class="pn-ok">Panel ready: ' + x.check.size + ' panellists, ' + x.check.independent + ' independent.</p>'
      : '<ul class="pn-err" role="status">' + x.check.errors.map(function (e) { return '<li>' + esc(e) + '</li>'; }).join('') + '</ul>';
    h += '<ul class="pn-people">' + (x.panel || []).map(function (m) {
      return '<li><span>' + esc(m.name) + ' <span class="pn-hint">' + esc(m.email) + '</span> ' +
        (m.team_role ? '<span class="pn-pill">' + esc(ROLE[m.team_role] || m.team_role) + '</span> ' : '') +
        (m.independent ? '<span class="pn-pill pn-pill--on">Independent</span>' : '<span class="pn-pill">Teaches on the course</span>') + '</span>' +
        (live ? '<details class="pn-inline"><summary>Remove</summary>' + form('panel_member_remove', { id: m.id }, reason(), 'Remove from panel') + '</details>' : '') + '</li>';
    }).join('') + (x.invited || []).map(function (i) {
      return '<li><span>' + esc(i.email) + ' <span class="pn-pill">External examiner, invitation pending</span></span></li>';
    }).join('') + '</ul>';
    if (live) {
      h += '<div class="pn-row">' +
        form('panel_member_add', { session_id: x.id }, field('Add a panellist (Academy account email)', '<input type="email" id="{id}" name="email" required autocomplete="off" />'), 'Add to panel') +
        form('panel_examiner_invite', { session_id: x.id }, field('Invite an outside examiner (email)', '<input type="email" id="{id}" name="email" required autocomplete="off" />', 'Sent through the course invitations; they join as the course\'s External examiner.'), 'Invite') +
        '</div>';
    }

    /* Bookings */
    h += '<h5>Learners</h5>';
    var bks = x.bookings || [];
    if (!bks.length) h += A.emptyHtml('Nobody booked.');
    bks.forEach(function (b) { h += drawBooking(b, x, s); });
    if (live) {
      h += form('panel_book', { session_id: x.id }, field('Book a learner (email)', '<input type="email" id="{id}" name="email" required autocomplete="off" />', 'Their coursework must be complete.'), 'Book');
      h += '<details class="pn-inline"><summary>Cancel this session</summary>' + form('panel_session_cancel', { id: x.id }, reason(), 'Cancel session') + '</details>';
    }
    return h + '</article>';
  }

  function drawBooking(b, x, s) {
    var r = b.result, st = b.state;
    var h = '<div class="pn-booking"><p class="pn-learner"><strong>' + esc(b.learner) + '</strong> <span class="pn-hint">' + esc(b.email) + '</span> ';
    if (b.status !== 'booked') return h + '<span class="pn-pill">' + esc(b.status) + '</span>' + (b.cancel_reason ? ' <span class="pn-hint">' + esc(b.cancel_reason) + '</span>' : '') + '</p></div>';
    h += r ? (r.released_at ? '<span class="pn-pill ' + (+r.passed ? 'pn-pill--on' : 'pn-pill--bad') + '">Released: ' + pct(r.agreed_pct) + (+r.passed ? ' pass' : ' not passed') + '</span>'
                            : '<span class="pn-pill pn-pill--warn">Agreed ' + pct(r.agreed_pct) + ', not released</span>')
           : '<span class="pn-pill">Awaiting result</span>';
    h += b.slides ? ' <a href="/admin/api.php?action=panel_slides&amp;booking_id=' + b.id + '">Slides</a>' : ' <span class="pn-hint">No slides</span>';
    h += '</p>';

    /* Declarations */
    h += '<ul class="pn-decl">' + (b.declarations || []).map(function (d) {
      var line = '<li>' + esc(d.name) + ': <span class="pn-pill pn-st--' + esc(d.standing) + '">' + esc(STANDING[d.standing] || d.standing) + '</span>' +
        (d.detail ? ' <span class="pn-hint">“' + esc(d.detail) + '”</span>' : '') + (d.decision_reason ? ' <span class="pn-hint">Decided by ' + esc(d.decided_by) + ': ' + esc(d.decision_reason) + '</span>' : '');
      if (d.standing === 'pending' && d.decl_id) {
        line += '<div class="pn-row">' +
          form('panel_conflict_decide', { id: d.decl_id, decision: 'accepted' }, reason('Why they may still score'), 'Accept, may score') +
          form('panel_conflict_decide', { id: d.decl_id, decision: 'excluded' }, reason('Reason'), 'Exclude for this learner') + '</div>';
      }
      return line + '</li>';
    }).join('') + '</ul>';

    /* Scores */
    if ((b.scores || []).length) {
      h += '<table class="table pn-table sui-table"><caption class="sr-only">Submitted scores for ' + esc(b.learner) + '</caption><thead><tr><th scope="col">Panellist</th><th scope="col">Score</th><th scope="col">Comments</th></tr></thead><tbody>' +
        b.scores.map(function (sc) { return '<tr><td>' + esc(sc.name) + '</td><td>' + pct(sc.pct) + '</td><td>' + esc(sc.comments) + '</td></tr>'; }).join('') + '</tbody></table>';
    }

    if (!r && st) {
      if (st.blockers && st.blockers.length) h += '<ul class="pn-err" role="status">' + st.blockers.map(function (e) { return '<li>' + esc(e) + '</li>'; }).join('') + '</ul>';
      else {
        h += '<p class="pn-meta">Scores ' + pct(st.low) + ' to ' + pct(st.high) + ', spread ' + st.spread + ' points (threshold ' + st.threshold + '). Suggested ' + pct(st.suggested) + ' (' + (st.submitted >= 3 ? 'median' : 'mean') + ').' + (st.needs_note ? ' <strong>A reconciliation note is required' + (st.split && st.split.length ? ': the panel split on ' + esc(st.split.join(', ')) : '') + '.</strong>' : '') + '</p>';
        if ((st.criteria || []).length) {
          h += '<table class="table pn-table sui-table"><caption>Criterion by criterion (panel mean)</caption><thead><tr><th scope="col">Criterion</th><th scope="col">Mean</th><th scope="col">Share</th><th scope="col">Spread</th><th scope="col">Standing</th></tr></thead><tbody>' +
            st.criteria.map(function (c) { return '<tr><td>' + esc(c.name) + '</td><td>' + c.mean + ' / ' + c.max + '</td><td>' + pct(c.pct) + '</td><td>' + c.spread + '</td><td>' + (c.weak ? '<strong>Below ' + st.floor + '%</strong>' : (c.divergent ? 'Panel split' : 'Met')) + '</td></tr>'; }).join('') + '</tbody></table>';
          if ((st.weak || []).length) h += '<p class="pn-err" role="alert">Below ' + st.floor + '% on ' + esc(st.weak.join(', ')) + ': not a pass whatever the total.</p>';
        }
        h += form('panel_agree', { booking_id: b.id },
          '<div class="pn-row">' + field('Agreed result (%)', '<input type="number" id="{id}" name="pct" min="0" max="100" step="0.1" value="' + (st.suggested == null ? '' : st.suggested) + '" required />', 'Pass mark ' + st.pass_mark + '%.') + '</div>' +
          field('Reconciliation note' + (st.needs_note ? ' (required)' : ''), '<textarea id="{id}" name="note" rows="2"' + (st.needs_note ? ' required' : '') + '></textarea>') +
          field('Feedback for the learner', '<textarea id="{id}" name="feedback" rows="3" required></textarea>'),
          'Agree and lock the result');
      }
      h += '<details class="pn-inline"><summary>Cancel this booking</summary>' + form('panel_unbook', { id: b.id }, reason(), 'Cancel booking') + '</details>';
    }
    if (r) {
      h += '<p class="pn-meta">Agreed by ' + esc(r.agreed_by) + ' ' + when(r.agreed_at) + ' · mean ' + pct(r.mean_pct) + ', spread ' + r.spread +
        (r.reconcile_note ? ' · note: ' + esc(r.reconcile_note) : '') + (r.amended_at ? ' · amended by ' + esc(r.amended_by) + ': ' + esc(r.amend_reason) : '') + '</p>';
      if (!r.released_at) h += form('panel_release', { booking_id: b.id, session_id: 0 }, '', 'Release to the learner');
      h += '<details class="pn-inline"><summary>Amend the agreed result (admin, logged)</summary>' +
        form('panel_amend', { booking_id: b.id },
          '<div class="pn-row">' + field('New result (%)', '<input type="number" id="{id}" name="pct" min="0" max="100" step="0.1" value="' + esc(r.agreed_pct) + '" required />') + '</div>' +
          field('Feedback (leave as is to keep)', '<textarea id="{id}" name="feedback" rows="2">' + esc(r.feedback) + '</textarea>') + reason(), 'Amend') + '</details>';
    }
    return h + '</div>';
  }

  /* ── Submitting any action form ── */
  function payload(f) {
    var o = {};
    $$('input[name], textarea[name], select[name]', f).forEach(function (el) {
      if (el.type === 'checkbox') o[el.name] = el.checked ? 1 : 0;
      else o[el.name] = el.value;
    });
    if (o.starts) o.starts = o.starts.replace('T', ' ');
    if (o.ends) o.ends = o.ends.replace('T', ' ');
    return o;
  }
  function onSubmit(e) {
    var f = e.target.closest('form[data-pn-act]');
    if (!f) return;
    e.preventDefault();
    var btn = $('button[type="submit"]', f); if (btn) btn.disabled = true;
    A.post(f.getAttribute('data-pn-act'), payload(f)).then(function (r) {
      if (btn) btn.disabled = false;
      var d = r.data || {};
      if (!d.ok) { A.toast(d.error || 'That did not work.', 'error'); return; }
      A.toast(d.revoked ? 'Saved. ' + d.revoked + ' certificate' + (d.revoked === 1 ? ' was' : 's were') + ' revoked: held without the presentation.'
        : (d.sent === false && d.message ? d.message : 'Saved.'));
      openCourse(courseId);
    });
  }
  function onClick(e) {
    var o = e.target.closest('[data-pn-open]');
    if (o) { openCourse(+o.getAttribute('data-pn-open')); return; }
    if (e.target.closest('[data-pn-back]')) { back(); return; }
    var g = e.target.closest('[data-pn-regen]');
    if (g) {
      var f = g.closest('form'), mins = $('[name="duration_min"]', f).value || 20;
      A.api('panel_brief&course_id=' + courseId + '&minutes=' + encodeURIComponent(mins)).then(function (r) {
        if (r.data && r.data.ok) { $('[name="brief"]', f).value = r.data.brief; A.toast('Brief regenerated. Save to keep it.'); }
        else A.toast((r.data && r.data.error) || 'Could not generate the brief.', 'error');
      });
    }
  }

  function open() {
    var v = $('#panelsView');
    if (!v) return;
    if (!ready) { v.addEventListener('submit', onSubmit); v.addEventListener('click', onClick); ready = true; }
    if (courseId) openCourse(courseId); else loadOverview();
  }
  window.AvPanels = { open: open };
})();
