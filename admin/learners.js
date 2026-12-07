/* ============================================================
   Studio — Learners & certificates (admin/learners.js)
   One list of Academy accounts and members with their progress
   (lib/AcademyPeople.php), a person's full record, and the
   certificate register (lib/CertRegister.php).
   Runbook: docs/academy/people-and-certificates.md
   Uses window.AvAdmin (api, post, toast) from admin/app.js.
   ============================================================ */
(function () {
  'use strict';
  var A = window.AvAdmin;
  if (!A) return;
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function day(t) { if (!t) return '—'; var d = new Date(String(t).replace(' ', 'T') + (String(t).length <= 19 ? 'Z' : '')); return isNaN(d) ? esc(t) : d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }); }
  function pct(v) { return v === null || v === undefined || v === '' ? '—' : (Math.round(v * 10) / 10) + '%'; }
  var STATE = { in_progress: 'In progress', stalled: 'Stalled', not_started: 'Not started', completed: 'Completed' };

  var ready = false, peoplePage = 1, certPage = 1, openId = 0, lastFocus = null, courses = [];

  function formParams(form) {
    var p = [];
    $$('input[name], select[name]', form).forEach(function (el) { if (el.value !== '') p.push(encodeURIComponent(el.name) + '=' + encodeURIComponent(el.value)); });
    return p.join('&');
  }

  /* ── Tabs ── */
  function tab(which) {
    $$('[data-lrn-tab]').forEach(function (b) { var on = b.getAttribute('data-lrn-tab') === which; b.classList.toggle('active', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
    $$('[data-lrn-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-lrn-pane') !== which; });
    if (which === 'certs') loadCerts(); else loadPeople();
  }

  function fillSelect(sel, items, label) {
    if (!sel) return;
    var keep = sel.value, first = sel.options[0] ? sel.options[0].outerHTML : '';
    sel.innerHTML = first + items.map(function (x) { return '<option value="' + esc(x.v) + '">' + esc(x.t) + '</option>'; }).join('');
    sel.value = keep;
  }

  /* ── People ── */
  function loadPeople(meta) {
    var q = formParams($('#lrnFilters')) + '&page=' + peoplePage + '&per=25' + (meta ? '&meta=1' : '');
    $('#lrnExport').href = '/admin/api.php?action=people_export&' + formParams($('#lrnFilters'));
    A.api('people_list&' + q).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { $('#lrnRows').innerHTML = '<tr><td colspan="7">' + esc(d.error || 'Could not load the list.') + '</td></tr>'; return; }
      if (d.courses) {
        courses = d.courses;
        var cs = d.courses.map(function (c) { return { v: c.id, t: c.title }; });
        fillSelect($('#lrnCourse'), cs); fillSelect($('#cregCourse'), cs);
      }
      if (d.roles) fillSelect($('#lrnRole'), d.roles.map(function (x) { return { v: x, t: x.charAt(0).toUpperCase() + x.slice(1) }; }));
      $('#lrnCount').textContent = d.total + (d.total === 1 ? ' person' : ' people') + ' match' + (d.total === 1 ? 'es' : '') + '. Page ' + d.page + ' of ' + d.pages + '.';
      $('#lrnRows').innerHTML = d.rows.length ? d.rows.map(function (p) {
        return '<tr><th scope="row"><button type="button" class="btn-link lrn-open" data-person="' + p.id + '">' + esc(p.name) + '</button>' + (p.status === 'suspended' ? ' <span class="badge draft">suspended</span>' : '') + '</th>'
          + '<td>' + esc(p.email) + '</td><td>' + esc(p.membership) + '</td><td>' + esc(p.role) + '</td>'
          + '<td class="lrn-num">' + p.enrolled + ' / ' + p.in_progress + ' / ' + p.completed + '</td>'
          + '<td>' + day(p.last_activity) + '</td>'
          + '<td class="lrn-num">' + p.completed + (p.revoked ? ' <span class="lrn-revoked">(' + p.revoked + ' revoked)</span>' : '') + '</td></tr>';
      }).join('') : '<tr><td colspan="7" class="muted">Nobody matches these filters.</td></tr>';
      pager($('#lrnPager'), d.page, d.pages, function (n) { peoplePage = n; loadPeople(); });
    });
  }

  function pager(box, page, pages, go) {
    if (!box) return;
    if (pages <= 1) { box.innerHTML = ''; return; }
    box.innerHTML = '<button type="button" class="btn btn-outline btn-sm" data-pg="' + (page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>← Previous</button>'
      + '<span class="lrn-pg">Page ' + page + ' of ' + pages + '</span>'
      + '<button type="button" class="btn btn-outline btn-sm" data-pg="' + (page + 1) + '"' + (page >= pages ? ' disabled' : '') + '>Next →</button>';
    $$('[data-pg]', box).forEach(function (b) { b.onclick = function () { go(+b.getAttribute('data-pg')); }; });
  }

  /* ── One person ── */
  function openPerson(id) {
    openId = +id; lastFocus = document.activeElement;
    $('#lrnDTitle').textContent = 'Loading…'; $('#lrnDBody').innerHTML = '<p class="muted">Loading…</p>';
    $('#lrnDrawer').hidden = false; $('#lrnDClose').focus();
    A.api('people_get&id=' + openId).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { $('#lrnDBody').innerHTML = '<p>' + esc(d.error || 'Could not open.') + '</p>'; return; }
      drawPerson(d);
    });
  }
  function closePerson() { $('#lrnDrawer').hidden = true; openId = 0; if (lastFocus && lastFocus.focus) lastFocus.focus(); }

  function certActions(c) {
    var f = '/admin/api.php?action=creg_file&id=' + c.id;
    return '<a class="btn btn-outline btn-sm" href="' + f + '&format=png&inline=1" target="_blank" rel="noopener">View<span class="sr-only"> certificate ' + esc(c.serial) + ' (opens in a new tab)</span></a> '
      + '<a class="btn btn-outline btn-sm" href="' + f + '&format=png" download>PNG<span class="sr-only"> of ' + esc(c.serial) + '</span></a> '
      + '<a class="btn btn-outline btn-sm" href="' + f + '&format=pdf" download>PDF<span class="sr-only"> of ' + esc(c.serial) + '</span></a> '
      + (c.status === 'revoked'
        ? '<button type="button" class="btn btn-outline btn-sm" data-reinstate="' + c.id + '" data-serial="' + esc(c.serial) + '">Reinstate</button> '
        : '<button type="button" class="btn btn-outline btn-sm lrn-danger" data-revoke="' + c.id + '" data-serial="' + esc(c.serial) + '">Revoke</button> ')
      + '<button type="button" class="btn btn-outline btn-sm" data-rename="' + c.id + '" data-serial="' + esc(c.serial) + '" data-name="' + esc(c.printed_name || '') + '">Correct name</button>';
  }
  function certStatus(c) {
    return c.status === 'revoked'
      ? '<span class="lrn-pill lrn-pill--revoked">Revoked ' + day(c.revoked_at) + '</span>' + (c.revoke_reason ? '<span class="lrn-why">Reason (staff only): ' + esc(c.revoke_reason) + ' — ' + esc(c.revoked_by || '') + '</span>' : '')
      : '<span class="lrn-pill lrn-pill--valid">Valid</span>';
  }

  function drawPerson(d) {
    var u = d.user, m = d.membership || {};
    $('#lrnDTitle').textContent = u.name;
    var h = '<dl class="lrn-dl"><div><dt>Email</dt><dd>' + esc(u.email) + '</dd></div><div><dt>Academy role</dt><dd>' + esc(u.role) + (u.status !== 'active' ? ' · ' + esc(u.status) : '') + '</dd></div>'
      + '<div><dt>Account since</dt><dd>' + day(u.created_at) + '</dd></div><div><dt>Last sign-in</dt><dd>' + day(u.last_login) + '</dd></div>'
      + '<div><dt>Membership</dt><dd>' + (m.member ? 'Member' : 'Not a member') + (m.dues ? ' · dues ' + esc(m.dues.state) + (m.dues.paid_through ? ' (paid through ' + day(m.dues.paid_through) + ')' : '') : '')
      + (m.centre ? ' · ' + esc(m.centre) : '') + (m.joined_on ? ' · joined ' + esc(m.joined_on) : '') + '</dd></div></dl>';
    h += '<h3 class="lrn-h3">Courses (' + d.courses.length + ')</h3>';
    h += d.courses.length ? d.courses.map(function (c) {
      var g = '';
      if (c.graded && c.graded.length) {
        g = '<details class="lrn-graded"><summary>Graded items (' + c.graded.length + ')' + (c.standing ? ' · standing ' + pct(c.standing.grade) + ' of ' + c.standing.pass_mark + '% needed' + (c.standing.passed ? ' — passed' : '') : '') + '</summary><table class="att-table sui-table" aria-label="Graded items"><thead><tr><th scope="col">Item</th><th scope="col">Score</th><th scope="col">Status</th></tr></thead><tbody>'
          + c.graded.map(function (it) { return '<tr><td>' + esc(it.title) + ' <span class="muted tiny">' + esc(it.kind) + (it.share ? ' · ' + it.share + '% of grade' : '') + (it.tries ? ' · ' + it.tries + ' tries' : '') + '</span></td><td>' + pct(it.score) + '</td><td>' + esc(it.status) + (it.passed ? ' ✓' : '') + '</td></tr>'; }).join('')
          + '</tbody></table></details>';
      }
      return '<article class="lrn-course"><h4>' + esc(c.title) + ' <span class="lrn-pill lrn-pill--' + esc(c.state) + '">' + esc(STATE[c.state] || c.state) + '</span></h4>'
        + '<p class="lrn-meta">Lessons ' + c.lessons_done + ' / ' + c.lessons_total + ' (' + c.pct + '%) · last activity ' + day(c.last_activity) + (c.enrolled_at ? ' · enrolled ' + day(c.enrolled_at) : ' · not enrolled')
        + ' · quiz attempts ' + c.quiz.attempts + (c.quiz.quizzes ? ' on ' + c.quiz.quizzes + ' quiz' + (c.quiz.quizzes === 1 ? '' : 'zes') + ', ' + c.quiz.passed + ' passed' : '')
        + (c.final_grade !== null && c.final_grade !== undefined ? ' · <strong>final grade ' + pct(c.final_grade) + '</strong>' : '') + '</p>'
        + g
        + rulesBlock(c)
        + panelLine(c.panel)
        + (c.certificate ? '<div class="lrn-cert"><span class="av-num">' + esc(c.certificate.serial) + '</span> ' + certStatus(c.certificate) + '<div class="lrn-cert-ops">' + certActions(c.certificate) + '</div></div>'
          : '<div class="lrn-cert"><span class="muted">No certificate.</span> <button type="button" class="btn btn-outline btn-sm" data-issue-course="' + c.id + '">Issue a certificate</button></div>')
        + '</article>';
    }).join('') : '<p class="muted">Not enrolled on any course.</p>';
    if (d.events && d.events.length) {
      h += '<h3 class="lrn-h3">Certificate history</h3><ol class="lrn-trail">' + d.events.map(trailItem).join('') + '</ol>';
    }
    h += '<p class="muted tiny">Opening this record was logged. Only staff who need it should see it (Nigeria Data Protection Act 2023).</p>';
    $('#lrnDBody').innerHTML = h;
    wireCertButtons($('#lrnDBody'), function () { openPerson(openId); });
    wireRuleButtons($('#lrnDBody'), u.id, function () { openPerson(openId); });
    $$('[data-issue-course]', $('#lrnDBody')).forEach(function (b) {
      b.onclick = function () { issueFlow(u.email, +b.getAttribute('data-issue-course'), function () { openPerson(openId); }); };
    });
  }

  /* Course-taking rules (lib/CourseRules, lib/QuizEngine): the pledge,
     exceptions to lesson order / minimum time, and quiz attempts to reset.
     Runbook: docs/academy/course-taking-rules.md. */
  function rulesBlock(c) {
    var r = c.rules || {};
    if (!r.exceptions && !r.quizzes) return '';
    var live = (r.exceptions || []).filter(function (x) { return !x.revoked_at; });
    var h = '<details class="lrn-graded"><summary>Course rules · ' + (r.pledged_at ? 'pledge made ' + day(r.pledged_at) : 'no pledge yet')
      + (live.length ? ' · ' + live.length + ' exception' + (live.length === 1 ? '' : 's') : '') + '</summary>';
    h += '<p class="lrn-meta">Integrity pledge: ' + (r.pledged_at ? 'made ' + esc(r.pledged_at) + ' UTC' : 'not made yet (asked for before the first graded work)') + '</p>';
    if ((r.exceptions || []).length) {
      h += '<ul class="lrn-trail">' + r.exceptions.map(function (x) {
        return '<li><strong>' + esc(x.label) + '</strong> · granted ' + day(x.granted_at) + ' by ' + esc(x.granted_by)
          + '<span class="lrn-why">Reason: ' + esc(x.reason) + '</span>'
          + (x.revoked_at ? '<span class="lrn-why">Withdrawn ' + day(x.revoked_at) + ' by ' + esc(x.revoked_by) + ': ' + esc(x.revoke_reason) + '</span>'
            : ' <button type="button" class="btn btn-outline btn-sm" data-rule-revoke="' + x.id + '">Withdraw<span class="sr-only"> this exception</span></button>') + '</li>';
      }).join('') + '</ul>';
    }
    h += '<p><button type="button" class="btn btn-outline btn-sm" data-rule-grant="' + c.id + '" data-course-title="' + esc(c.title) + '">Grant an exception<span class="sr-only"> on ' + esc(c.title) + '</span></button></p>';
    if ((r.quizzes || []).length) {
      h += '<table class="att-table sui-table"><caption class="sr-only">Graded quizzes on ' + esc(c.title) + '</caption><thead><tr><th scope="col">Quiz</th><th scope="col">Attempts</th><th scope="col">Scores</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead><tbody>'
        + r.quizzes.map(function (q) {
          return '<tr><td>' + esc(q.title) + ' <span class="muted tiny">bank of ' + q.bank + '</span></td><td>' + q.used + ' of ' + q.max + (q.voided ? ' <span class="muted tiny">(' + q.voided + ' reset)</span>' : '') + '</td>'
            + '<td>' + (q.scores.length ? q.scores.map(function (s) { return s + '%'; }).join(', ') : '—') + (q.passed ? ' ✓ passed' : '') + '</td>'
            + '<td>' + (!q.passed && q.used > 0 ? '<button type="button" class="btn btn-outline btn-sm" data-quiz-reset="' + q.lesson_id + '" data-quiz-title="' + esc(q.title) + '">Reset attempts<span class="sr-only"> on ' + esc(q.title) + '</span></button>' : '') + '</td></tr>';
        }).join('') + '</tbody></table>';
    }
    return h + '</details>';
  }
  function wireRuleButtons(root, uid, after) {
    $$('[data-rule-grant]', root).forEach(function (b) {
      b.onclick = function () {
        var cid = +b.getAttribute('data-rule-grant');
        submitAsk(function (v) { return A.post('people_rule_grant', { user_id: uid, course_id: cid, kind: v.kind, reason: v.reason }); });
        ask({ title: 'Grant an exception on ' + b.getAttribute('data-course-title'), go: 'Grant', kind: true,
              text: 'For this learner on this course only. The reason is kept on their record and in the audit log. You can withdraw it later.' })
          .then(function (d) { if (d) { A.toast('Exception granted'); after(); } });
      };
    });
    $$('[data-rule-revoke]', root).forEach(function (b) {
      b.onclick = function () {
        var id = +b.getAttribute('data-rule-revoke');
        submitAsk(function (v) { return A.post('people_rule_revoke', { id: id, reason: v.reason }); });
        ask({ title: 'Withdraw this exception', go: 'Withdraw', text: 'The rules apply to this learner again. The exception stays on the record.' })
          .then(function (d) { if (d) { A.toast('Exception withdrawn'); after(); } });
      };
    });
    $$('[data-quiz-reset]', root).forEach(function (b) {
      b.onclick = function () {
        var lid = +b.getAttribute('data-quiz-reset');
        submitAsk(function (v) { return A.post('people_quiz_reset', { user_id: uid, lesson_id: lid, reason: v.reason }); });
        ask({ title: 'Reset attempts on ' + b.getAttribute('data-quiz-title'), go: 'Reset attempts',
              text: 'The learner gets every attempt back, starting now with no wait. Their earlier attempts are kept, marked as reset, with your reason.' })
          .then(function (d) { if (d) { A.toast('Attempts reset'); after(); } });
      };
    });
  }

  /* Phase 3: the panel presentation (lib/PanelReview::summaryFor). */
  var PANEL = { not_booked: 'not booked yet', booked: 'booked', agreed: 'result agreed, not yet released', passed: 'passed', not_passed: 'not passed' };
  function panelLine(p) {
    if (!p) return '';
    return '<p class="lrn-meta">Panel presentation' + (p.enabled ? '' : ' (now turned off for this course)') + ': <strong>' + esc(PANEL[p.state] || p.state) + '</strong>'
      + (p.session_at ? ' · session ' + day(p.session_at) : '') + (p.agreed_pct !== null && p.agreed_pct !== undefined ? ' · agreed ' + pct(p.agreed_pct) : '')
      + (p.released_at ? ' · released ' + day(p.released_at) : '') + (p.amended ? ' · amended by an admin' : '') + '</p>';
  }

  var ACT = { issued: 'Issued', issued_override: 'Issued by override', revoked: 'Revoked', reinstated: 'Reinstated', name_confirmed: 'Name confirmed by the learner', name_corrected: 'Name corrected' };
  function trailItem(e) {
    return '<li><span class="lrn-trail-when">' + day(e.created_at) + '</span> <strong>' + esc(ACT[e.action] || e.action) + '</strong> · ' + esc(e.serial)
      + (e.learner ? ' · ' + esc(e.learner) : '') + (e.course ? ' · ' + esc(e.course) : '') + ' · by ' + esc(e.actor || '—')
      + (e.reason ? '<span class="lrn-why">Reason: ' + esc(e.reason) + '</span>' : '') + (e.detail ? '<span class="lrn-why">' + esc(e.detail) + '</span>' : '') + '</li>';
  }

  /* ── Asking for a reason (and a name or an override) ── */
  var askDone = null;
  function ask(o) {
    var dlg = $('#lrnAsk');
    $('#lrnAskTitle').textContent = o.title; $('#lrnAskText').textContent = o.text || '';
    $('#lrnAskReason').value = ''; $('#lrnAskReasonLabel').textContent = o.reasonLabel || 'Reason (staff only, never shown publicly)';
    $('#lrnAskNameWrap').hidden = !o.name; $('#lrnAskName').value = o.nameValue || '';
    $('#lrnAskIssue').hidden = !o.issue; $('#lrnAskOverride').hidden = !o.override;
    $('#lrnAskKindWrap').hidden = !o.kind; $('#lrnAskKind').value = 'order';
    $('#lrnAskOv').checked = false; $('#lrnAskOvWrap').hidden = true; $('#lrnAskOvReason').value = '';
    if (o.issue) {
      $('#lrnAskEmail').value = o.email || '';
      $('#lrnAskCourse').innerHTML = courses.map(function (c) { return '<option value="' + c.id + '">' + esc(c.title) + '</option>'; }).join('');
      if (o.courseId) $('#lrnAskCourse').value = String(o.courseId);
    }
    $('#lrnAskGo').textContent = o.go || 'Confirm';
    err('');
    return new Promise(function (res) {
      askDone = res;
      if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
      (o.issue && !o.email ? $('#lrnAskEmail') : o.name ? $('#lrnAskName') : $('#lrnAskReason')).focus();
    });
  }
  function err(t) { var e = $('#lrnAskErr'); e.textContent = t; e.hidden = !t; }
  function askClose(v) { var dlg = $('#lrnAsk'); if (dlg.close) dlg.close(); else dlg.removeAttribute('open'); var f = askDone; askDone = null; if (f) f(v); }

  /* Run a change: the dialog stays open on a refusal and says why. */
  function submitAsk(send) {
    $('#lrnAskForm').onsubmit = function (ev) {
      ev.preventDefault();
      var v = { reason: $('#lrnAskReason').value.trim(), name: $('#lrnAskName').value.trim(), email: $('#lrnAskEmail').value.trim(),
                kind: $('#lrnAskKind').value, course_id: +$('#lrnAskCourse').value || 0, override: $('#lrnAskOv').checked, override_reason: $('#lrnAskOvReason').value.trim() };
      if (v.reason.length < 5) { err('Write a reason of at least 5 characters.'); $('#lrnAskReason').focus(); return; }
      $('#lrnAskGo').disabled = true;
      send(v).then(function (r) {
        $('#lrnAskGo').disabled = false;
        var d = r.data || {};
        if (!d.ok) {
          err(d.error || 'Refused.');
          if (d.code === 'requirements') { $('#lrnAskOverride').hidden = false; }
          return;
        }
        askClose(d);
      });
    };
  }

  function wireCertButtons(root, after) {
    $$('[data-revoke]', root).forEach(function (b) {
      b.onclick = function () {
        var id = +b.getAttribute('data-revoke');
        submitAsk(function (v) { return A.post('creg_revoke', { id: id, reason: v.reason }); });
        ask({ title: 'Revoke certificate ' + b.getAttribute('data-serial'), go: 'Revoke',
              text: 'The record is kept. Anyone verifying the serial will see "Revoked" and the date, never the reason. The learner can no longer download it.' })
          .then(function (d) { if (d) { A.toast('Certificate revoked'); after(); } });
      };
    });
    $$('[data-reinstate]', root).forEach(function (b) {
      b.onclick = function () {
        var id = +b.getAttribute('data-reinstate');
        submitAsk(function (v) { return A.post('creg_reinstate', { id: id, reason: v.reason }); });
        ask({ title: 'Reinstate certificate ' + b.getAttribute('data-serial'), go: 'Reinstate', text: 'It becomes valid again. The revocation stays in the history.' })
          .then(function (d) { if (d) { A.toast('Certificate reinstated'); after(); } });
      };
    });
    $$('[data-rename]', root).forEach(function (b) {
      b.onclick = function () {
        var id = +b.getAttribute('data-rename');
        submitAsk(function (v) { return A.post('creg_rename', { id: id, name: v.name, reason: v.reason }); });
        ask({ title: 'Correct the name on ' + b.getAttribute('data-serial'), go: 'Save name', name: true, nameValue: b.getAttribute('data-name'),
              text: 'The certificate will print this name from now on. The old name stays in the history.' })
          .then(function (d) { if (d) { A.toast('Name corrected'); after(); } });
      };
    });
  }

  function issueFlow(email, courseId, after) {
    submitAsk(function (v) { return A.post('creg_issue', { email: v.email, course_id: v.course_id, reason: v.reason, override: v.override, override_reason: v.override_reason }); });
    ask({ title: 'Issue a certificate', go: 'Issue', issue: true, email: email, courseId: courseId,
          text: 'By default the learner must have met the course requirements. An admin may override, with a written reason, which is recorded.' })
      .then(function (d) { if (d) { A.toast('Certificate issued' + (d.override ? ' (override recorded)' : '')); after(); } });
  }

  /* ── The register ── */
  function loadCerts() {
    A.api('creg_list&' + formParams($('#cregFilters')) + '&page=' + certPage + '&per=25' + (courses.length ? '' : '&meta=1')).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { $('#cregRows').innerHTML = '<tr><td colspan="6">' + esc(d.error || 'Could not load the register.') + '</td></tr>'; return; }
      if (d.courses) { courses = d.courses; fillSelect($('#cregCourse'), d.courses.map(function (c) { return { v: c.id, t: c.title }; })); }
      $('#cregCount').textContent = d.total + ' certificate' + (d.total === 1 ? '' : 's') + '. Page ' + d.page + ' of ' + d.pages + '.';
      $('#cregRows').innerHTML = d.rows.length ? d.rows.map(function (c) {
        return '<tr><td class="av-num">' + esc(c.serial) + '</td>'
          + '<td><button type="button" class="btn-link" data-person="' + c.user_id + '">' + esc(c.printed_name || c.learner) + '</button><span class="muted tiny lrn-block">' + esc(c.email) + '</span></td>'
          + '<td>' + esc(c.course) + (c.grade_pct !== null ? '<span class="muted tiny lrn-block">grade ' + pct(+c.grade_pct) + '</span>' : '') + '</td>'
          + '<td>' + day(c.issued_at) + (c.issued_by ? '<span class="muted tiny lrn-block">by ' + esc(c.issued_by) + '</span>' : '') + '</td>'
          + '<td>' + certStatus(c) + '</td><td class="lrn-ops">' + certActions(c) + '</td></tr>';
      }).join('') : '<tr><td colspan="6" class="muted">No certificates match.</td></tr>';
      $('#cregTrail').innerHTML = (d.recent || []).length ? d.recent.map(trailItem).join('') : '<li class="muted">Nothing yet.</li>';
      pager($('#cregPager'), d.page, d.pages, function (n) { certPage = n; loadCerts(); });
      wireCertButtons($('#cregRows'), loadCerts);
    });
  }

  /* ── The Members drawer's short version (roster_get) ── */
  function rosterSummary(m, box) {
    if (!box) return;
    var a = m && m.academy;
    if (!a) { box.hidden = true; return; }
    box.hidden = false;
    box.innerHTML = '<h3 class="mem-card-h">Academy</h3><p>' + a.enrolled + ' course' + (a.enrolled === 1 ? '' : 's') + ' enrolled · ' + a.completed + ' completed'
      + (a.revoked ? ' · ' + a.revoked + ' certificate' + (a.revoked === 1 ? '' : 's') + ' revoked' : '') + ' · last activity ' + day(a.last_activity) + '</p>'
      + '<p><button type="button" class="btn btn-outline btn-sm" data-lrn-go="' + m.id + '">Open their full Academy record</button></p>';
    var go = $('[data-lrn-go]', box);
    go.onclick = function () {
      var close = document.getElementById('mdClose'); if (close) close.click();
      var t = document.querySelector('.tab[data-tab="learners"]'); if (t) t.click();
      openPerson(+go.getAttribute('data-lrn-go'));
    };
  }

  function init() {
    if (ready) return; ready = true;
    $$('[data-lrn-tab]').forEach(function (b) { b.onclick = function () { tab(b.getAttribute('data-lrn-tab')); }; });
    $('#lrnFilters').onsubmit = function (e) { e.preventDefault(); peoplePage = 1; loadPeople(); };
    $('#cregFilters').onsubmit = function (e) { e.preventDefault(); certPage = 1; loadCerts(); };
    $('#cregIssueBtn').onclick = function () { issueFlow('', 0, loadCerts); };
    $('#lrnDClose').onclick = closePerson;
    $('#lrnDrawer').addEventListener('click', function (e) { if (e.target === this) closePerson(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !$('#lrnDrawer').hidden && !$('#lrnAsk').open) closePerson(); });
    $('#lrnAskCancel').onclick = function () { askClose(null); };
    $('#lrnAsk').addEventListener('cancel', function (e) { e.preventDefault(); askClose(null); });
    $('#lrnAskOv').onchange = function () { $('#lrnAskOvWrap').hidden = !this.checked; };
    document.getElementById('learnersView').addEventListener('click', function (e) {
      var p = e.target.closest && e.target.closest('[data-person]');
      if (p) openPerson(+p.getAttribute('data-person'));
    });
  }

  window.AvLearners = {
    open: function () { var first = !ready; init(); loadPeople(first); },
    openPerson: function (id) { init(); openPerson(id); },
    rosterSummary: rosterSummary
  };
})();
