/* coi/coi.js — the Circle of Influence hub (coi/_hub.php), inside the portal.
   Moved from the inline script of /coi/ (ADR 0095). Every listener is on the
   document, so each one first checks the event came from the hub
   ([data-coi-hub]): the portal has many other views, and names such as
   data-end or data-respond must never post to the COI API from them. */
(function () {
  'use strict';
  var API = '/coi/api.php';
  function inHub(e) { return !!(e.target && e.target.closest && e.target.closest('[data-coi-hub]')); }
  function post(action, payload) {
    return fetch(API + '?action=' + action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin', body: JSON.stringify(payload || {}) })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Server error.' }; }); });
  }
  function reloadSoon() { setTimeout(function () { location.reload(); }, 350); }

  /* Nominate a member (ADR 0019): a small dialog, so the Lead writes a real statement. */
  function lpOpen(mid, name) {
    var dlg = document.getElementById('lpNominate');
    if (!dlg) return;
    dlg.querySelector('[data-lp-name]').textContent = name;
    dlg.querySelector('[name=member_id]').value = mid;
    dlg.querySelector('textarea').value = '';
    dlg.querySelector('.mn-formmsg').textContent = '';
    dlg.showModal(); dlg.querySelector('textarea').focus();
  }
  document.addEventListener('submit', function (e) {
    if (!inHub(e)) return;
    var f = e.target;
    if (f.id === 'lpNominateForm') {
      e.preventDefault();
      if (e.submitter && e.submitter.value === 'cancel') { f.closest('dialog').close(); return; }
      var m = f.querySelector('.mn-formmsg'), b = f.querySelector('[type=submit][value=send]');
      b.disabled = true; m.className = 'mn-formmsg'; m.textContent = 'Sending…';
      post('lp_nominate', { member_id: +f.member_id.value, statement: f.statement.value }).then(function (d) {
        if (d.ok) { m.className = 'mn-formmsg ok'; m.textContent = 'Nominated. The committee names an independent reviewer next.'; reloadSoon(); }
        else { b.disabled = false; m.className = 'mn-formmsg err'; m.textContent = d.error || 'Could not send it.'; }
      });
      return;
    }
    if (f.hasAttribute('data-lp-review')) {
      e.preventDefault();
      var msg = f.querySelector('.mn-formmsg'), btn = f.querySelector('[type=submit]'), v = f.querySelector('[name=verdict]:checked');
      btn.disabled = true; msg.className = 'mn-formmsg'; msg.textContent = 'Sending…';
      post('lp_review', { id: +f.getAttribute('data-lp-review'), verdict: v ? v.value : '', note: f.note.value }).then(function (d) {
        if (d.ok) { msg.className = 'mn-formmsg ok'; msg.textContent = 'Thank you. The committee has your review.'; setTimeout(function () { f.remove(); }, 900); }
        else { btn.disabled = false; msg.className = 'mn-formmsg err'; msg.textContent = d.error || 'Could not send it.'; }
      });
    }
  });

  document.addEventListener('click', function (e) {
    if (!inHub(e)) return;
    var ask = e.target.closest('[data-circle-ask]');
    if (ask) {
      var why = prompt('Tell the Lead why you want to join (optional):') || '';
      ask.disabled = true; ask.textContent = 'Sending request…';
      post('circle_ask', { circle_id: +ask.getAttribute('data-circle-ask'), note: why }).then(function (d) {
        if (d.ok) { ask.textContent = 'Request sent'; reloadSoon(); }
        else { ask.disabled = false; ask.textContent = 'Ask to join'; alert(d.error || 'Could not send the request.'); }
      }); return;
    }
    var cr = e.target.closest('[data-circle-respond]');
    if (cr) {
      cr.disabled = true;
      post('circle_respond', { id: +cr.getAttribute('data-circle-respond'), accept: cr.getAttribute('data-accept') === '1' })
        .then(function (d) { if (d.ok) reloadSoon(); else { cr.disabled = false; alert(d.error || 'Could not answer the request.'); } });
      return;
    }
    var lv = e.target.closest('[data-circle-leave]');
    if (lv) {
      var pending = lv.hasAttribute('data-pending');
      if (!confirm(pending ? 'Withdraw your request to join?' : 'Leave this circle? Your Lead is told, and your partner is re-paired.')) return;
      var reason = pending ? '' : (prompt('Tell your Lead why you are leaving (optional):') || '');
      lv.disabled = true;
      post('circle_leave', { reason: reason }).then(function (d) { if (d.ok) reloadSoon(); else { lv.disabled = false; alert(d.error || 'Could not leave the circle.'); } });
      return;
    }
    var mvq = e.target.closest('[data-circle-move]');
    if (mvq) {
      var why = prompt('Why would you like another circle? Only staff read this. Your Lead is not told the reason. (optional)');
      if (why === null) return;
      mvq.disabled = true;
      post('circle_move_request', { reason: why }).then(function (d) {
        if (d.ok) mvq.outerHTML = '<span class="mn-have">Staff have your request to move</span>';
        else { mvq.disabled = false; alert(d.error || 'Could not send the request.'); }
      });
      return;
    }
    var nom = e.target.closest('[data-lp-nominate]');
    if (nom) { lpOpen(+nom.getAttribute('data-lp-nominate'), nom.getAttribute('data-name') || ''); return; }
    var wd = e.target.closest('[data-lp-withdraw]');
    if (wd) {
      if (!confirm('Withdraw this nomination? You can nominate them again later.')) return;
      wd.disabled = true;
      post('lp_withdraw', { id: +wd.getAttribute('data-lp-withdraw') }).then(function (d) { if (d.ok) reloadSoon(); else { wd.disabled = false; alert(d.error || 'Could not withdraw it.'); } });
      return;
    }
    var rm = e.target.closest('[data-circle-remove]');
    if (rm) {
      var r = prompt('Why are you removing this member? They will see this reason and can appeal it.');
      if (r === null) return;
      rm.disabled = true;
      post('circle_remove', { circle_id: +rm.getAttribute('data-circle'), member_id: +rm.getAttribute('data-circle-remove'), reason: r })
        .then(function (d) { if (d.ok) reloadSoon(); else { rm.disabled = false; alert(d.error || 'Could not remove the member.'); } });
      return;
    }
    var cl = e.target.closest('[data-circle-close]');
    if (cl) {
      if (!confirm('Close this circle? Every member\'s place ends and they are told.')) return;
      var cr2 = prompt('Tell the members why (optional):') || '';
      cl.disabled = true;
      post('circle_close', { circle_id: +cl.getAttribute('data-circle-close'), reason: cr2 })
        .then(function (d) { if (d.ok) reloadSoon(); else { cl.disabled = false; alert(d.error || 'Could not close the circle.'); } });
      return;
    }
  });

  document.addEventListener('submit', function (e) {
    if (!inHub(e)) return;
    if (e.target.id !== 'mnCircle') return;
    e.preventDefault();
    var f = e.target, msg = f.querySelector('.mn-formmsg');
    msg.textContent = 'Starting the circle…'; msg.className = 'mn-formmsg';
    post('circle_open', { name: f.name.value, level: f.level.value, meets: f.meets.value, focus: f.focus.value, about: f.about.value }).then(function (d) {
      if (d.ok) { msg.textContent = 'Circle started.'; msg.className = 'mn-formmsg ok'; reloadSoon(); }
      else { msg.textContent = d.error || 'Could not start the circle.'; msg.className = 'mn-formmsg err'; }
    });
  });

  document.addEventListener('click', function (e) {
    if (!inHub(e)) return;
    var req = e.target.closest('[data-request]');
    if (req) {
      var note = prompt('Add a short note for this mentor (optional):') || '';
      req.disabled = true; req.textContent = 'Requesting…';
      post('request', { mentor_id: +req.getAttribute('data-request'), message: note }).then(function (d) {
        if (d.ok) { req.textContent = 'Requested ✓'; reloadSoon(); }
        else { req.disabled = false; req.textContent = 'Request'; alert(d.error || 'Could not request.'); }
      }); return;
    }
    var resp = e.target.closest('[data-respond]');
    if (resp) {
      resp.disabled = true;
      post('respond', { id: +resp.getAttribute('data-respond'), accept: resp.getAttribute('data-accept') === '1' })
        .then(function (d) { if (d.ok) reloadSoon(); else { resp.disabled = false; alert(d.error || 'Failed.'); } });
      return;
    }
    var end = e.target.closest('[data-end]');
    if (end) {
      if (!confirm('End this COI pairing?')) return;
      end.disabled = true;
      post('end', { id: +end.getAttribute('data-end') }).then(function (d) { if (d.ok) reloadSoon(); else { end.disabled = false; alert(d.error || 'Failed.'); } });
      return;
    }
  });

  document.addEventListener('submit', function (e) {
    if (!inHub(e)) return;
    if (e.target.id === 'mnBecome') {
      e.preventDefault();
      var f = e.target, msg = f.querySelector('.mn-formmsg');
      msg.textContent = 'Saving…'; msg.className = 'mn-formmsg';
      post('become', {
        headline: f.headline.value, focus: f.focus.value, bio: f.bio.value,
        capacity: f.capacity.value, accepting: f.accepting.checked,
      }).then(function (d) {
        if (d.ok) { msg.textContent = 'Saved.'; msg.className = 'mn-formmsg ok'; reloadSoon(); }
        else { msg.textContent = d.error || 'Could not save.'; msg.className = 'mn-formmsg err'; }
      }).catch(function () { msg.textContent = 'Network error.'; msg.className = 'mn-formmsg err'; });
    }
  });

  /* ── Influence Sessions (lib/CircleSessions.php) ── */
  var TZ = 'Africa/Lagos';
  try { TZ = Intl.DateTimeFormat().resolvedOptions().timeZone || TZ; } catch (_) {}
  document.addEventListener('submit', function (e) {
    if (!inHub(e)) return;
    var sf = e.target.closest('[data-cs-schedule]');
    if (sf) {
      e.preventDefault();
      var msg = sf.querySelector('.mn-formmsg');
      msg.textContent = 'Scheduling…'; msg.className = 'mn-formmsg';
      post('cs_schedule', { circle_id: +sf.getAttribute('data-cs-schedule'), when: sf.when.value, tz: TZ, duration_min: +sf.duration_min.value,
        subject_id: +sf.subject_id.value, dilemma: sf.dilemma.value, meet_url: sf.meet_url.value }).then(function (d) {
        if (d.ok) { msg.textContent = 'Scheduled. Every member has been told.'; msg.className = 'mn-formmsg ok'; reloadSoon(); }
        else { msg.textContent = d.error || 'Could not schedule the session.'; msg.className = 'mn-formmsg err'; }
      }).catch(function () { msg.textContent = 'Network error.'; msg.className = 'mn-formmsg err'; });
      return;
    }
    var rf = e.target.closest('[data-cs-roll]');
    if (rf) {
      e.preventDefault();
      var id = +rf.getAttribute('data-cs-roll'), m2 = rf.querySelector('.mn-formmsg'), marks = {};
      rf.querySelectorAll('input[type=radio]:checked').forEach(function (r) { marks[r.name.slice(1)] = r.value; });
      var tsel = function (inp) { return rf.querySelector('[data-member-t="' + inp.getAttribute('data-member') + '"]'); };
      var tchanged = function (s) { return s && !s.disabled && !s.options[s.selectedIndex].defaultSelected; };
      var cms = [].slice.call(rf.querySelectorAll('.cs-cm')).filter(function (i) { return !i.disabled && i.value.trim() !== '' && (i.value !== i.defaultValue || tchanged(tsel(i))); });
      m2.textContent = 'Saving…'; m2.className = 'mn-formmsg';
      var first = Object.keys(marks).length ? post('cs_attendance', { id: id, marks: marks }) : Promise.resolve({ ok: true });
      first.then(function (d) {
        if (!d.ok) throw new Error(d.error || 'Could not save attendance.');
        return cms.reduce(function (p, inp) {
          var ts = tsel(inp), payload = { id: id, member_id: +inp.getAttribute('data-member'), title: inp.value };
          if (ts && !ts.disabled) payload.territory = ts.value;
          return p.then(function () { return post('cs_commit', payload).then(function (r) { if (!r.ok) throw new Error(r.error); }); });
        }, Promise.resolve());
      }).then(function () { m2.textContent = 'Saved.'; m2.className = 'mn-formmsg ok'; reloadSoon(); })
        .catch(function (err) { m2.textContent = err.message || 'Could not save.'; m2.className = 'mn-formmsg err'; });
    }
  });
  document.addEventListener('submit', function (e) {
    if (!inHub(e)) return;
    var lf = e.target.closest('[data-lf-form]'), cf = e.target.closest('[data-lf-concern-form]');
    if (!lf && !cf) return;
    e.preventDefault();
    var f = lf || cf, msg = f.querySelector('.mn-formmsg'), btn = f.querySelector('button[type=submit]');
    btn.disabled = true; msg.textContent = 'Sending…'; msg.className = 'mn-formmsg';
    var p;
    if (lf) {
      var answers = {};
      f.querySelectorAll('input[type=radio]:checked').forEach(function (r) { answers[r.name] = r.value; });
      p = post('lead_feedback_give', { answers: answers, comment: f.querySelector('textarea').value });
    } else {
      p = post('circle_concern', { category: f.querySelector('select').value, facts: f.querySelector('textarea').value, anonymous: f.querySelector('input[name=anonymous]').checked });
    }
    p.then(function (d) {
      btn.disabled = false;
      if (!d.ok) { msg.textContent = d.error || 'Could not send.'; msg.className = 'mn-formmsg err'; return; }
      if (lf) {
        msg.textContent = 'Thank you. Your Lead will never see who answered.'; msg.className = 'mn-formmsg ok'; btn.textContent = 'Update my feedback';
        if (d.safety_prompt) { var cfm = document.querySelector('[data-lf-concern-form]'); if (cfm) { cfm.hidden = false; document.getElementById('concern').scrollIntoView({ behavior: 'smooth', block: 'center' }); } }
      } else {
        f.innerHTML = '<p class="mn-formmsg ok">Sent to the safeguarding desk. Your case number is <b>' + (d.case_no || '') + '</b>. Keep it if you want to follow up. Your Lead cannot see it.</p>';
      }
    });
  });
  document.addEventListener('click', function (e) {
    if (!inHub(e)) return;
    var b = e.target.closest('[data-lf-concern]');
    if (!b) return;
    var cfm = document.querySelector('[data-lf-concern-form]'); if (cfm) { cfm.hidden = false; cfm.querySelector('select').focus(); }
  });
  document.addEventListener('click', function (e) {
    if (!inHub(e)) return;
    var rs = e.target.closest('[data-rep-start]');
    if (!rs) return;
    rs.disabled = true;
    post('report_start', { circle_id: +rs.getAttribute('data-rep-start'), session_id: rs.getAttribute('data-session') }).then(function (d) {
      if (d.ok) { rs.textContent = d.opened ? 'Started ' + d.opened + ' report' + (d.opened === 1 ? '' : 's') + '. Members have been told.' : 'Every member already has a report.'; reloadSoon(); }
      else { rs.disabled = false; alert(d.error || 'Could not start the reports.'); }
    });
  });
  document.addEventListener('change', function (e) {
    if (!inHub(e)) return;
    var tg = e.target.closest('[data-cm-tag]');
    if (!tg) return;
    tg.disabled = true;
    post('commitment_tag', { commitment_id: +tg.getAttribute('data-cm-tag'), territory: tg.value }).then(function (d) {
      tg.disabled = false;
      if (!d.ok) { alert(d.error || 'Could not save the territory.'); tg.value = tg.querySelector('option[selected]') ? tg.querySelector('option[selected]').value : ''; }
      else { [].forEach.call(tg.options, function (o) { o.defaultSelected = o.selected; }); }
    });
  });
  document.addEventListener('click', function (e) {
    if (!inHub(e)) return;
    var ck = e.target.closest('[data-cs-checkin]');
    if (ck) {
      var note = prompt('How is ' + (ck.getAttribute('data-name') || 'your partner') + ' getting on? A short note (optional)');
      if (note === null) return;
      ck.disabled = true;
      post('cs_checkin', { commitment_id: +ck.getAttribute('data-cs-checkin'), note: note }).then(function (d) {
        if (d.ok) { ck.outerHTML = '<span class="cs-chk">You checked in</span>'; }
        else { ck.disabled = false; alert(d.error || 'Could not record the check-in.'); }
      });
      return;
    }
    var cx = e.target.closest('[data-cs-cancel]');
    if (cx) {
      if (!confirm('Cancel this session? Every member is told.')) return;
      cx.disabled = true;
      post('cs_cancel', { id: +cx.getAttribute('data-cs-cancel') }).then(function (d) { if (d.ok) reloadSoon(); else { cx.disabled = false; alert(d.error || 'Could not cancel.'); } });
    }
  });
})();
