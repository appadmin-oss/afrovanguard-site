/* ============================================================
   portal/cycles.js — My cycles (portal/views/cycles.php, portal/cycles.php, ADR 0063, 0065).

   The Cycles of Influence the member is in or invited to, the ones open to join,
   and, for a coordinator, recording the cycle's meetings and assignments.
   Only the member's own membership: there is no other person's id to send.
   ============================================================ */
(function () {
  'use strict';
  var app = document.getElementById('cyclesApp');
  if (!app) return;
  var API = '/portal/cycles.php', CSRF = app.getAttribute('data-csrf') || '', KINDS = {};
  function $(s) { return app.querySelector(s); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function say(t, bad) { var m = $('[data-cy-msg]'); m.textContent = t; m.hidden = !t; m.classList.toggle('is-bad', !!bad); }
  function call(action, body) {
    return fetch(API + '?action=' + action, body ? { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF }, body: JSON.stringify(body) }
      : { credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'Could not reach the portal. Check the connection.' }; });
  }
  function about(c) {
    return '<p class="cy-purpose">' + esc(c.purpose) + '</p>'
      + '<p class="pcard-note">' + esc(c.category_label) + ' · ' + c.members + (c.members === 1 ? ' person' : ' people')
      + ((c.circles || []).length ? ' · ' + c.circles.length + ((c.circles.length === 1) ? ' COI circle' : ' COI circles') : '')
      + (c.coordinator_name ? ' · coordinated by ' + esc(c.coordinator_name) : '') + (c.meets ? ' · meets ' + esc(c.meets) : '') + '</p>'
      + (c.objectives ? '<details class="cy-more"><summary>What we aim to learn</summary><p>' + esc(c.objectives) + '</p></details>' : '')
      + (c.resources ? '<details class="cy-more"><summary>Courses and reading</summary><p>' + esc(c.resources) + '</p></details>' : '');
  }
  function when(iso) { try { return new Date(iso.replace(' ', 'T') + 'Z').toLocaleString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' }); } catch (e) { return iso; } }
  function circles(c) {
    var list = c.circles || [];
    if (!list.length) return '<p class="pcard-note">No COI circle is part of this cycle yet. When one is, you can ask to join it here.</p>';
    var asks = {}; (c.can_ask || []).forEach(function (x) { asks[x.id] = true; });
    return '<ul class="cy-circles">' + list.map(function (ci) {
      var mine = c.my_circle === ci.id;
      return '<li' + (mine ? ' class="is-mine"' : '') + '><div><b>' + esc(ci.name) + '</b>' + (mine ? ' <span class="cy-badge">Your circle</span>' : '')
        + '<br><span class="pcard-note">Lead ' + esc(ci.lead_name || '—') + ' · ' + esc(ci.level_label) + ' · ' + ci.taken + ' of ' + ci.size + ' seats'
        + (ci.next_session ? ' · next session ' + esc(when(ci.next_session)) : (ci.meets ? ' · meets ' + esc(ci.meets) : '')) + '</span></div>'
        + (asks[ci.id] ? '<button type="button" class="btn btn-outline" data-cy="ask" data-circle="' + ci.id + '">Ask to join circle</button>' : '') + '</li>';
    }).join('') + '</ul>';
  }
  function activityForm(c) {
    return '<details class="cy-more"><summary>Record for the cycle (coordinator)</summary><form class="gr-form cy-act" data-cy-act="' + c.id + '" novalidate>'
      + '<label>Kind <select name="kind">' + Object.keys(KINDS).map(function (k) { return '<option value="' + esc(k) + '">' + esc(KINDS[k]) + '</option>'; }).join('') + '</select></label>'
      + '<label>Day <input type="date" name="on_day" /></label>'
      + '<label class="gr-wide">Title <input name="title" maxlength="160" required placeholder="e.g. Workshop 3: pitching to a funder" /></label>'
      + '<label class="gr-wide">Notes (optional) <textarea name="body" rows="2" maxlength="1500"></textarea></label>'
      + '<p class="gr-wide"><button type="submit" class="btn btn-primary">Record activity</button></p></form></details>';
  }
  function acts(c) {
    var a = c.activities || [];
    if (!a.length) return '';
    var row = function (x) { return '<li><b>' + esc(x.kind_label) + '</b> · ' + esc(x.on_day) + ' · ' + esc(x.title) + (x.body ? '<br><span class="pcard-note">' + esc(x.body) + '</span>' : '') + '</li>'; };
    return '<h4 class="cy-sub">Latest in the cycle</h4><ul class="cy-acts">' + a.slice(0, 4).map(row).join('') + '</ul>'
      + (a.length > 4 ? '<details class="cy-more"><summary>All ' + a.length + ' records</summary><ul class="cy-acts">' + a.slice(4).map(row).join('') + '</ul></details>' : '');
  }
  function render(d) {
    KINDS = d.activities || {};
    var mine = d.mine || [];
    $('[data-cy-mine]').innerHTML = mine.length ? mine.map(function (c) {
      var joined = c.my_status === 'joined';
      var badge = !joined ? ' <span class="cy-badge">Invitation</span>' : (c.coordinating ? ' <span class="cy-badge">You coordinate</span>' : (c.through_circle ? ' <span class="cy-badge">Through your COI circle</span>' : ''));
      return '<article class="cy-card" data-cy-id="' + c.id + '"><h3 class="gr-h3">' + esc(c.name) + badge + '</h3>'
        + about(c)
        + (joined ? '<h4 class="cy-sub">COI circles in this cycle</h4>' + circles(c) : '')
        + (joined ? acts(c) : '')
        + (joined && c.member_list && c.member_list.length ? '<details class="cy-more"><summary>People in the cycle (' + c.member_list.length + ')</summary><p class="pcard-note">' + c.member_list.map(function (m) { return esc(m.name); }).join(', ') + '</p></details>' : '')
        + (c.coordinating ? activityForm(c) : '')
        + '<p class="cy-btns">' + (joined ? '' : '<button type="button" class="btn btn-primary" data-cy="join">Join cycle</button> ')
        + (c.coordinating || c.through_circle ? '' : '<button type="button" class="btn btn-outline" data-cy="leave">' + (joined ? 'Leave cycle' : 'Decline invitation') + '</button>') + '</p></article>';
    }).join('') : '<p class="pcard-note">You are not in a cycle yet. Join one below, or add goals under My growth: when enough members share a direction, a cycle is formed and you are invited. If your COI circle is part of a cycle, you are in it already.</p>';
    var open = d.open || [];
    $('[data-cy-open]').innerHTML = open.length ? open.map(function (c) {
      return '<article class="cy-card" data-cy-id="' + c.id + '"><h3 class="gr-h3">' + esc(c.name) + '</h3>' + about(c) + '<p class="cy-btns"><button type="button" class="btn btn-primary" data-cy="join">Join cycle</button></p></article>';
    }).join('') : '<p class="pcard-note">No other cycle is open right now.</p>';
    var past = d.past || [];
    $('[data-cy-pastwrap]').hidden = !past.length;
    $('[data-cy-past]').innerHTML = past.map(function (c) { return '<p><b>' + esc(c.name) + '</b> · closed ' + esc(c.closed_on) + (c.outcome ? '<br><span class="pcard-note">' + esc(c.outcome) + '</span>' : '') + '</p>'; }).join('');
  }
  function load() { call('load').then(function (d) { if (d && d.ok) render(d); else say((d && d.error) || 'Could not load your cycles.', true); }); }
  app.addEventListener('click', function (e) {
    var b = e.target.closest('[data-cy]'); if (!b) return;
    var id = +b.closest('[data-cy-id]').getAttribute('data-cy-id'), op = b.getAttribute('data-cy');
    b.disabled = true;
    call(op, op === 'ask' ? { id: id, circle_id: +b.getAttribute('data-circle') } : { id: id }).then(function (d) {
      b.disabled = false;
      if (d && d.ok) { say(op === 'join' ? 'You joined. Ask to join one of its COI circles to meet weekly with a Lead.' : op === 'ask' ? 'Asked. The circle’s Lead will accept or decline.' : 'Done.'); load(); } else say((d && d.error) || 'That did not work.', true);
    });
  });
  app.addEventListener('submit', function (e) {
    var f = e.target.closest('[data-cy-act]'); if (!f) return;
    e.preventDefault();
    call('activity', { id: +f.getAttribute('data-cy-act'), kind: f.kind.value, on_day: f.on_day.value, title: f.title.value, body: f.body.value }).then(function (d) {
      if (d && d.ok) { say('Recorded. Members hear about meetings and assignments.'); load(); } else say((d && d.error) || 'That did not save.', true);
    });
  });
  load();
})();
