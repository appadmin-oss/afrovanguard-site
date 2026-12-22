/* ============================================================
   portal/tools.js — Afrovanguard first-party productivity tools.
   Self-contained, offline, private-to-you (localStorage, keyed by
   user id). Notes · Focus timer · Habits · Countdown.
   ============================================================ */
(function () {
  'use strict';
  var root = document.getElementById('view-tools');
  if (!root) return;
  var uid = root.getAttribute('data-uid') || '0';
  var NS = 'av.tools.' + uid + '.';
  function load(k, d) { try { var v = localStorage.getItem(NS + k); return v == null ? d : JSON.parse(v); } catch (e) { return d; } }
  function save(k, v) { try { localStorage.setItem(NS + k, JSON.stringify(v)); } catch (e) {} }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function todayKey() { var d = new Date(); return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }

  /* ---- App launcher: open one app at a time, with a back button ---- */
  (function () {
    var home = document.getElementById('suiteHome'), open = document.getElementById('suiteOpen'),
        stage = document.getElementById('suiteStage'), titleEl = document.getElementById('suiteOpenTitle'),
        back = document.getElementById('suiteBack');
    if (!home || !open || !stage) return;
    var NAMES = { cal: 'Calendar', notes: 'Notes', focus: 'Focus timer', habits: 'Habits', countdown: 'Countdown',
      rem: 'Reminders', meet: 'Meetings', board: 'Team board', polls: 'Team polls', standup: 'Daily standup', goals: 'Goals & OKRs', links: 'Team links' };
    var panels = stage.querySelectorAll('.suite-app');
    /* The page's own heading names what is on it: "Meetings" when the meetings app
       is open, "Suite" on the launcher (it said "Suite" above the meetings app). */
    var h1 = root.querySelector('.view-head h1'), sub = root.querySelector('.view-head .view-sub');
    function heading(t) { if (h1) h1.textContent = t; if (sub) sub.hidden = t !== 'Suite'; }
    function toHome() {
      heading('Suite');
      open.hidden = true; home.hidden = false;
      [].forEach.call(panels, function (p) { p.hidden = true; });
      try { window.scrollTo(0, 0); } catch (e) {}
    }
    function openApp(key) {
      var found = false;
      [].forEach.call(panels, function (p) { var m = p.getAttribute('data-app') === key; p.hidden = !m; if (m) found = true; });
      if (!found) return;
      titleEl.textContent = NAMES[key] || 'App';
      heading(NAMES[key] || 'Suite');
      home.hidden = true; open.hidden = false;
      // Nudge the just-opened app to refresh its data, if it exposes a loader.
      if (window.__suiteRefresh && window.__suiteRefresh[key]) { try { window.__suiteRefresh[key](); } catch (e) {} }
      try { window.scrollTo(0, 0); } catch (e) {}
    }
    home.addEventListener('click', function (e) { var t = e.target.closest('[data-app]'); if (t) openApp(t.getAttribute('data-app')); });
    back.addEventListener('click', toHome);
    /* /portal/?app=goals#tools opens that app — how the to-do pop-up sends an owner to check in. */
    try { var want = new URLSearchParams(location.search).get('app'); if (want) setTimeout(function () { openApp(want); }, 0); } catch (e) {}
    // Reset to the launcher only when the Suite NAV LINK is clicked (the whole
    // view carries data-view="tools", so scope to the sidebar link itself).
    document.addEventListener('click', function (e) { if (e.target.closest('a.pnav-link[data-view="tools"]')) setTimeout(toHome, 0); });
    /* Meetings has its own place in the menu: it is this Suite's meetings app. */
    document.addEventListener('portal:view', function (e) { if (e.detail && e.detail.asked === 'meetings') openApp('meet'); });
    if ((location.hash || '') === '#meetings') setTimeout(function () { openApp('meet'); }, 0);
  })();

  // Apps register a refresh fn here so opening a tile re-pulls fresh data.
  window.__suiteRefresh = window.__suiteRefresh || {};

  /* ---- Notes ---- */
  (function () {
    var area = document.getElementById('tlNotesArea'), count = document.getElementById('tlNotesCount'),
        meta = document.getElementById('tlNotesMeta'), clear = document.getElementById('tlNotesClear');
    if (!area) return;
    area.value = load('notes', '') || '';
    function words(s) { s = String(s || '').trim(); return s ? s.split(/\s+/).length : 0; }
    function refresh() { var w = words(area.value); if (count) count.textContent = w + ' word' + (w === 1 ? '' : 's'); }
    refresh();
    var t;
    area.addEventListener('input', function () {
      refresh();
      clearTimeout(t); t = setTimeout(function () { save('notes', area.value); if (meta) { meta.textContent = 'Saved'; setTimeout(function () { meta.textContent = 'Autosaves'; }, 1200); } }, 350);
    });
    clear && clear.addEventListener('click', function () { if (!area.value || confirm('Clear this note?')) { area.value = ''; save('notes', ''); refresh(); area.focus(); } });
  })();

  /* ---- Focus timer (Pomodoro) ---- */
  (function () {
    var clock = document.getElementById('tlFocusClock'), startBtn = document.getElementById('tlFocusStart'),
        resetBtn = document.getElementById('tlFocusReset'), modeWrap = document.getElementById('tlFocusMode'),
        sessEl = document.getElementById('tlFocusSessions');
    if (!clock) return;
    var mins = 25, mode = 'Focus', remaining = mins * 60, running = false, tick = null;
    var sess = load('focus', { date: todayKey(), n: 0 });
    if (sess.date !== todayKey()) { sess = { date: todayKey(), n: 0 }; save('focus', sess); }
    if (sessEl) sessEl.textContent = sess.n;
    function fmt(s) { var m = Math.floor(s / 60), r = s % 60; return m + ':' + ('0' + r).slice(-2); }
    function paint() { clock.textContent = fmt(remaining); }
    function setMode(btn) {
      [].forEach.call(modeWrap.querySelectorAll('.fm-btn'), function (b) { b.classList.toggle('is-on', b === btn); });
      mins = +btn.getAttribute('data-min') || 25; mode = btn.getAttribute('data-mode') || 'Focus';
      stop(); remaining = mins * 60; paint();
    }
    function beep() {
      try {
        var Ac = window.AudioContext || window.webkitAudioContext; if (!Ac) return;
        var ac = new Ac(), o = ac.createOscillator(), g = ac.createGain();
        o.type = 'sine'; o.frequency.value = 660; o.connect(g); g.connect(ac.destination);
        g.gain.setValueAtTime(0.0001, ac.currentTime); g.gain.exponentialRampToValueAtTime(0.3, ac.currentTime + 0.02);
        g.gain.exponentialRampToValueAtTime(0.0001, ac.currentTime + 0.9);
        o.start(); o.stop(ac.currentTime + 0.9);
      } catch (e) {}
    }
    function stop() { running = false; clearInterval(tick); tick = null; if (startBtn) startBtn.textContent = 'Start'; clock.classList.remove('is-running'); }
    function done() {
      stop(); remaining = 0; paint(); beep();
      if (mode === 'Focus') { sess.n++; save('focus', sess); if (sessEl) sessEl.textContent = sess.n; }
      try { if (window.Notification && Notification.permission === 'granted') new Notification('Afrovanguard Focus', { body: mode + ' complete.' }); } catch (e) {}
      setTimeout(function () { remaining = mins * 60; paint(); }, 1200);
    }
    function start() {
      if (running) { stop(); return; }
      if (remaining <= 0) remaining = mins * 60;
      running = true; startBtn.textContent = 'Pause'; clock.classList.add('is-running');
      try { if (window.Notification && Notification.permission === 'default') Notification.requestPermission(); } catch (e) {}
      tick = setInterval(function () { remaining--; if (remaining <= 0) { done(); return; } paint(); }, 1000);
    }
    modeWrap && modeWrap.addEventListener('click', function (e) { var b = e.target.closest('.fm-btn'); if (b) setMode(b); });
    startBtn && startBtn.addEventListener('click', start);
    resetBtn && resetBtn.addEventListener('click', function () { stop(); remaining = mins * 60; paint(); });
    paint();
  })();

  /* ---- Habits (daily, with streaks) ---- */
  (function () {
    var listEl = document.getElementById('tlHabitList'), form = document.getElementById('tlHabitAdd'),
        input = document.getElementById('tlHabitInput'), meta = document.getElementById('tlHabitsMeta');
    if (!listEl) return;
    var habits = load('habits', []);
    function streak(h) {
      var n = 0, d = new Date();
      for (;;) { var k = d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
        if (h.days && h.days[k]) { n++; d.setDate(d.getDate() - 1); } else break; }
      return n;
    }
    function last7(h) {
      var out = '', d = new Date(); var arr = [];
      for (var i = 6; i >= 0; i--) { var t = new Date(); t.setDate(d.getDate() - i);
        var k = t.getFullYear() + '-' + ('0' + (t.getMonth() + 1)).slice(-2) + '-' + ('0' + t.getDate()).slice(-2);
        arr.push('<span class="hb-dot' + (h.days && h.days[k] ? ' on' : '') + '"></span>'); }
      return arr.join('');
    }
    function render() {
      var tk = todayKey();
      listEl.innerHTML = habits.length ? habits.map(function (h, i) {
        var on = h.days && h.days[tk], s = streak(h);
        return '<li class="habit' + (on ? ' is-done' : '') + '" data-i="' + i + '">'
          + '<button type="button" class="hb-check" aria-pressed="' + (on ? 'true' : 'false') + '">' + (on ? '✓' : '') + '</button>'
          + '<span class="hb-name">' + esc(h.name) + '</span>'
          + '<span class="hb-7">' + last7(h) + '</span>'
          + '<span class="hb-streak" title="Current streak">' + (s ? '🔥 ' + s : '—') + '</span>'
          + '<button type="button" class="hb-del" aria-label="Remove habit">✕</button></li>';
      }).join('') : '<li class="tool-empty">No habits yet — add one to start a streak.</li>';
      if (meta) { var doneN = habits.filter(function (h) { return h.days && h.days[tk]; }).length; meta.textContent = habits.length ? (doneN + '/' + habits.length + ' today') : ''; }
    }
    form && form.addEventListener('submit', function (e) {
      e.preventDefault(); var v = (input.value || '').trim(); if (!v) return;
      habits.push({ name: v, days: {} }); save('habits', habits); input.value = ''; render();
    });
    listEl.addEventListener('click', function (e) {
      var li = e.target.closest('.habit'); if (!li) return; var i = +li.getAttribute('data-i'); var h = habits[i]; if (!h) return;
      if (e.target.closest('.hb-check')) { var tk = todayKey(); h.days = h.days || {}; if (h.days[tk]) delete h.days[tk]; else h.days[tk] = 1; save('habits', habits); render(); }
      else if (e.target.closest('.hb-del')) { if (confirm('Remove “' + h.name + '”?')) { habits.splice(i, 1); save('habits', habits); render(); } }
    });
    render();
  })();

  /* ---- Countdown ---- */
  (function () {
    var setBox = document.getElementById('tlCdSet'), view = document.getElementById('tlCdView'),
        label = document.getElementById('tlCdLabel'), date = document.getElementById('tlCdDate'),
        saveBtn = document.getElementById('tlCdSave'), clearBtn = document.getElementById('tlCdClear'),
        num = document.getElementById('tlCdNum'), unit = document.getElementById('tlCdUnit'), show = document.getElementById('tlCdShow');
    if (!setBox) return;
    var cd = load('countdown', null);
    function refresh() {
      if (!cd || !cd.date) { setBox.hidden = false; view.hidden = true; return; }
      setBox.hidden = true; view.hidden = false;
      var target = new Date(cd.date + 'T00:00:00'); var now = new Date();
      var ms = target - now; var days = Math.floor(ms / 86400000);
      if (ms <= 0 && days > -1) { num.textContent = '🎉'; unit.textContent = 'today'; }
      else if (days < 0) { num.textContent = Math.abs(days); unit.textContent = 'days ago'; }
      else if (days === 0) { var hrs = Math.max(0, Math.floor(ms / 3600000)); num.textContent = hrs; unit.textContent = 'hours'; }
      else { num.textContent = days; unit.textContent = 'day' + (days === 1 ? '' : 's'); }
      show.textContent = cd.label || 'Your countdown';
    }
    saveBtn && saveBtn.addEventListener('click', function () {
      if (!date.value) { date.focus(); return; }
      cd = { label: (label.value || '').trim(), date: date.value }; save('countdown', cd); refresh();
    });
    clearBtn && clearBtn.addEventListener('click', function () { cd = null; save('countdown', null); label.value = ''; date.value = ''; refresh(); });
    refresh();
    setInterval(refresh, 60000);
  })();

  /* ---- Team Polls (enterprise, org-shared, DB-backed) ---- */
  (function () {
    var card = document.getElementById('tlPolls');
    if (!card) return;                       // org-only (server-gated)
    var csrf = card.getAttribute('data-csrf') || '';
    var form = document.getElementById('tlPollForm'), qEl = document.getElementById('tlPollQ'),
        optsWrap = document.getElementById('tlPollOpts'), addOpt = document.getElementById('tlPollAddOpt'),
        listEl = document.getElementById('tlPollList'), msg = document.getElementById('tlPollMsg');
    function post(action, b) {
      return fetch('/portal/polls.php?action=' + action, { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(b || {}) }).then(function (r) { return r.json(); });
    }
    function say(t, k) { if (msg) { msg.textContent = t || ''; msg.className = 'poll-msg' + (k ? ' is-' + k : ''); } }

    function pollHTML(p) {
      var voted = p.my_vote >= 0, showResults = voted || p.closed;
      var opts = p.options.map(function (o, i) {
        var on = p.my_vote === i;
        if (showResults) {
          return '<button type="button" class="poll-o poll-o--res' + (on ? ' is-mine' : '') + '" data-poll="' + p.id + '" data-idx="' + i + '"' + (p.closed ? ' disabled' : '') + '>'
            + '<span class="poll-o-bar" style="width:' + o.pct + '%"></span>'
            + '<span class="poll-o-txt">' + esc(o.text) + (on ? ' ✓' : '') + '</span>'
            + '<span class="poll-o-pct">' + o.pct + '%</span></button>';
        }
        return '<button type="button" class="poll-o" data-poll="' + p.id + '" data-idx="' + i + '">' + esc(o.text) + '</button>';
      }).join('');
      var admin = p.mine ? '<button type="button" class="poll-x" data-del="' + p.id + '">Delete</button>'
        + (p.closed ? '' : '<button type="button" class="poll-close" data-close="' + p.id + '">Close</button>') : '';
      return '<article class="poll' + (p.closed ? ' is-closed' : '') + '" data-id="' + p.id + '">'
        + '<div class="poll-top"><h3 class="poll-question">' + esc(p.question) + '</h3>' + (p.closed ? '<span class="poll-tag">Closed</span>' : '') + '</div>'
        + '<div class="poll-o-list">' + opts + '</div>'
        + '<div class="poll-foot"><span>' + esc(p.author) + ' · ' + esc(p.ago) + ' · ' + p.total + ' vote' + (p.total === 1 ? '' : 's') + '</span><span class="poll-admin">' + admin + '</span></div>'
        + '</article>';
    }
    function render(polls) {
      listEl.innerHTML = polls && polls.length ? polls.map(pollHTML).join('')
        : '<p class="pc-empty">No polls yet — ask the team something above.</p>';
    }
    function load() { fetch('/portal/polls.php?action=list', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) { if (d && d.ok) render(d.polls); }).catch(function () {}); }

    addOpt && addOpt.addEventListener('click', function () {
      var n = optsWrap.querySelectorAll('.poll-opt').length;
      if (n >= 6) { say('Up to 6 options.', 'err'); return; }
      var i = document.createElement('input'); i.className = 'poll-opt'; i.placeholder = 'Option ' + (n + 1); i.maxLength = 120;
      optsWrap.appendChild(i); i.focus();
    });
    form && form.addEventListener('submit', function (e) {
      e.preventDefault();
      var q = (qEl.value || '').trim();
      var options = [].map.call(optsWrap.querySelectorAll('.poll-opt'), function (x) { return x.value.trim(); }).filter(Boolean);
      if (!q || options.length < 2) { say('Add a question and at least two options.', 'err'); return; }
      say('Creating…');
      post('create', { question: q, options: options }).then(function (d) {
        if (!d.ok) { say(d.error || 'Could not create.', 'err'); return; }
        qEl.value = ''; optsWrap.innerHTML = '<input class="poll-opt" placeholder="Option 1" maxlength="120"><input class="poll-opt" placeholder="Option 2" maxlength="120">';
        say('Poll posted.', 'ok'); setTimeout(function () { say(''); }, 2000); load();
      }).catch(function () { say('Network error.', 'err'); });
    });
    listEl.addEventListener('click', function (e) {
      var o = e.target.closest('[data-idx]');
      if (o) { post('vote', { id: +o.getAttribute('data-poll'), idx: +o.getAttribute('data-idx') }).then(function (d) { if (d.ok) load(); }); return; }
      var cl = e.target.closest('[data-close]');
      if (cl) { post('close', { id: +cl.getAttribute('data-close') }).then(function (d) { if (d.ok) load(); }); return; }
      var dl = e.target.closest('[data-del]');
      if (dl) { if (confirm('Delete this poll?')) post('delete', { id: +dl.getAttribute('data-del') }).then(function (d) { if (d.ok) load(); }); }
    });

    // Load when the Tools tab is opened (and on boot if already there).
    function maybeLoad() { if (!document.getElementById('view-tools').hidden) load(); }
    document.addEventListener('click', function (e) { if (e.target.closest('[data-view="tools"]')) setTimeout(maybeLoad, 80); });
    window.addEventListener('hashchange', function () { if (location.hash === '#tools') setTimeout(maybeLoad, 80); });
    window.__suiteRefresh['polls'] = load;
    maybeLoad();
  })();

  /* ---- Async daily standup (enterprise, org-shared, DB-backed) ---- */
  (function () {
    var card = document.getElementById('tlStandup');
    if (!card) return;                       // org-only (server-gated)
    var csrf = card.getAttribute('data-csrf') || '';
    var form = document.getElementById('tlSuForm'),
        doneEl = document.getElementById('tlSuDone'), nextEl = document.getElementById('tlSuNext'), blkEl = document.getElementById('tlSuBlk'),
        clearBtn = document.getElementById('tlSuClear'), boardEl = document.getElementById('tlSuBoard'), msg = document.getElementById('tlSuMsg');
    function post(action, b) {
      return fetch('/portal/standup.php?action=' + action, { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(b || {}) }).then(function (r) { return r.json(); });
    }
    function say(t, k) { if (msg) { msg.textContent = t || ''; msg.className = 'poll-msg' + (k ? ' is-' + k : ''); } }

    function line(icon, cls, text) {
      return text ? '<p class="su-line ' + cls + '"><span class="su-ic">' + icon + '</span>' + esc(text).replace(/\n/g, '<br>') + '</p>' : '';
    }
    function entryHTML(s) {
      return '<article class="su-entry' + (s.mine ? ' is-mine' : '') + (s.blockers ? ' has-blk' : '') + '">'
        + '<div class="su-e-head"><b>' + esc(s.author) + (s.mine ? ' <span class="su-you">you</span>' : '') + '</b><span class="su-ago">' + esc(s.ago) + '</span></div>'
        + line('✅', 'su-done', s.done) + line('▶', 'su-next', s.next) + line('⛔', 'su-blk', s.blockers)
        + '</article>';
    }
    function render(board, mine) {
      boardEl.innerHTML = board && board.length ? board.map(entryHTML).join('')
        : '<p class="pc-empty">No check-ins yet today — be the first above.</p>';
      if (mine) {
        doneEl.value = mine.done || ''; nextEl.value = mine.next || ''; blkEl.value = mine.blockers || '';
        clearBtn.hidden = false; document.getElementById('tlSuSave').textContent = 'Update';
      } else { clearBtn.hidden = true; document.getElementById('tlSuSave').textContent = 'Post update'; }
    }
    function load() {
      fetch('/portal/standup.php?action=board', { credentials: 'same-origin' }).then(function (r) { return r.json(); })
        .then(function (d) { if (d && d.ok) render(d.board, d.mine); }).catch(function () {});
    }

    form && form.addEventListener('submit', function (e) {
      e.preventDefault();
      var b = { done: doneEl.value.trim(), next: nextEl.value.trim(), blockers: blkEl.value.trim() };
      if (!b.done && !b.next && !b.blockers) { say('Add at least one field.', 'err'); return; }
      say('Posting…');
      post('post', b).then(function (d) {
        if (!d.ok) { say(d.error || 'Could not post.', 'err'); return; }
        say('Posted.', 'ok'); setTimeout(function () { say(''); }, 2000); load();
      }).catch(function () { say('Network error.', 'err'); });
    });
    clearBtn && clearBtn.addEventListener('click', function () {
      if (!confirm('Remove your standup for today?')) return;
      post('delete', {}).then(function (d) { if (d.ok) { doneEl.value = nextEl.value = blkEl.value = ''; say('Cleared.', 'ok'); setTimeout(function () { say(''); }, 2000); load(); } });
    });

    function maybeLoad() { if (!document.getElementById('view-tools').hidden) load(); }
    document.addEventListener('click', function (e) { if (e.target.closest('[data-view="tools"]')) setTimeout(maybeLoad, 90); });
    window.addEventListener('hashchange', function () { if (location.hash === '#tools') setTimeout(maybeLoad, 90); });
    window.__suiteRefresh['standup'] = load;
    maybeLoad();
  })();

  /* ---- shared helpers for the DB-backed suite apps ---- */
  function suitePost(url, action, csrf, b) {
    return fetch(url + '?action=' + action, { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: JSON.stringify(b || {}) }).then(function (r) { return r.json(); });
  }
  function suiteGet(url, action) {
    return fetch(url + '?action=' + action, { credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }
  function onToolsOpen(fn) {
    /* The Suite's nav link, not the view: the whole view carries data-view="tools", so
       matching it reloaded every app on every click inside the Suite — and a reload
       sent with a save could land after it and paint the old answer back. */
    document.addEventListener('click', function (e) { if (e.target.closest('a[data-view="tools"], button[data-view="tools"]')) setTimeout(function () { if (!document.getElementById('view-tools').hidden) fn(); }, 90); });
    window.addEventListener('hashchange', function () { if (location.hash === '#tools') setTimeout(function () { if (!document.getElementById('view-tools').hidden) fn(); }, 90); });
    if (!document.getElementById('view-tools').hidden) fn();
  }

  /* ---- Reminders (personal, DB-backed, syncs across devices) ---- */
  (function () {
    var card = document.getElementById('tlRem');
    if (!card) return;
    var csrf = card.getAttribute('data-csrf') || '';
    var form = document.getElementById('tlRemForm'), textEl = document.getElementById('tlRemText'),
        dueEl = document.getElementById('tlRemDue'), listEl = document.getElementById('tlRemList'),
        meta = document.getElementById('tlRemMeta'), msg = document.getElementById('tlRemMsg');
    function say(t, k) { if (msg) { msg.textContent = t || ''; msg.className = 'poll-msg' + (k ? ' is-' + k : ''); } }
    function itemHTML(r) {
      return '<li class="rem' + (r.done ? ' is-done' : '') + (r.overdue ? ' is-over' : '') + '" data-id="' + r.id + '">'
        + '<button type="button" class="rem-check" data-toggle="' + r.id + '" aria-label="Toggle done">' + (r.done ? '✓' : '') + '</button>'
        + '<span class="rem-body"><span class="rem-text">' + esc(r.text) + '</span>'
        + (r.due_label ? '<span class="rem-due-tag">' + esc(r.due_label) + '</span>' : '') + '</span>'
        + '<button type="button" class="rem-del" data-edit="' + r.id + '" aria-label="Edit">✎</button>'
        + '<button type="button" class="rem-del" data-del="' + r.id + '" aria-label="Delete">✕</button></li>';
    }
    var DATA = [];
    function findR(id) { for (var i = 0; i < DATA.length; i++) if (DATA[i].id === id) return DATA[i]; return null; }
    function render(items) {
      DATA = items || [];
      listEl.innerHTML = items && items.length ? items.map(itemHTML).join('')
        : '<li class="tool-empty">Nothing due — add a reminder above.</li>';
      if (meta) { var open = (items || []).filter(function (x) { return !x.done; }).length; meta.textContent = open ? open + ' open' : ''; }
    }
    function load() { suiteGet('/portal/reminders.php', 'list').then(function (d) { if (d && d.ok) render(d.reminders); }).catch(function () {}); }
    form && form.addEventListener('submit', function (e) {
      e.preventDefault();
      var t = (textEl.value || '').trim();
      if (!t) { say('Add a reminder.', 'err'); return; }
      suitePost('/portal/reminders.php', 'add', csrf, { text: t, due: dueEl.value || '' }).then(function (d) {
        if (!d.ok) { say(d.error || 'Could not add.', 'err'); return; }
        textEl.value = ''; dueEl.value = ''; say(''); load();
      }).catch(function () { say('Network error.', 'err'); });
    });
    listEl.addEventListener('click', function (e) {
      var tg = e.target.closest('[data-toggle]');
      if (tg) { suitePost('/portal/reminders.php', 'toggle', csrf, { id: +tg.getAttribute('data-toggle') }).then(function (d) { if (d.ok) load(); }); return; }
      var ed = e.target.closest('[data-edit]');
      if (ed) {
        var r = findR(+ed.getAttribute('data-edit')); if (!r) return;
        var nt = prompt('Reminder:', r.text); if (nt === null || !nt.trim()) return;
        var nd = prompt('Due (YYYY-MM-DD HH:MM, blank for none):', (r.due || '').replace('T', ' ')); if (nd === null) nd = r.due || '';
        suitePost('/portal/reminders.php', 'edit', csrf, { id: r.id, text: nt, due: nd.trim() }).then(function (d) { if (d.ok) load(); }); return;
      }
      var dl = e.target.closest('[data-del]');
      if (dl) { suitePost('/portal/reminders.php', 'delete', csrf, { id: +dl.getAttribute('data-del') }).then(function (d) { if (d.ok) load(); }); }
    });
    var tzSel = document.getElementById('tlRemTz');
    tzSel && tzSel.addEventListener('change', function () {
      fetch('/portal/prefs.php?action=set_tz', { method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': tzSel.getAttribute('data-csrf') || '' },
        body: JSON.stringify({ tz: tzSel.value }) }).then(function (r) { return r.json(); })
        .then(function (d) { if (d && d.ok) load(); }).catch(function () {});
    });
    onToolsOpen(load); window.__suiteRefresh['rem'] = load;
  })();

  /* ---- Team board (Kanban, org-shared, DB-backed) ---- */
  (function () {
    var card = document.getElementById('tlBoard');
    if (!card) return;                       // org-only (server-gated)
    var csrf = card.getAttribute('data-csrf') || '';
    var wrap = document.getElementById('tlBoardCols');
    var COLS = [{ key: 'todo', label: 'To do' }, { key: 'doing', label: 'Doing' }, { key: 'done', label: 'Done' }];
    function cardHTML(c) {
      return '<li class="bcard" draggable="true" data-id="' + c.id + '">'
        + '<span class="bcard-txt">' + esc(c.title) + '</span>'
        + '<span class="bcard-by">' + esc(c.author) + '</span>'
        + (c.mine ? '<button type="button" class="bcard-x" data-del="' + c.id + '" aria-label="Delete">✕</button>' : '') + '</li>';
    }
    function colHTML(col) {
      return '<div class="bcol" data-col="' + col.key + '">'
        + '<div class="bcol-head"><span>' + esc(col.label) + '</span><span class="bcol-n">' + col.cards.length + '</span></div>'
        + '<ul class="bcol-list">' + col.cards.map(cardHTML).join('') + '</ul>'
        + '<form class="bcol-add" data-col="' + col.key + '"><input placeholder="+ Add card" maxlength="300"></form>'
        + '</div>';
    }
    function render(cols) { wrap.innerHTML = cols.map(colHTML).join(''); bindDnD(); }
    function load() { suiteGet('/portal/boards.php', 'board').then(function (d) { if (d && d.ok) render(d.cols); }).catch(function () {}); }

    wrap.addEventListener('submit', function (e) {
      var f = e.target.closest('.bcol-add'); if (!f) return;
      e.preventDefault();
      var inp = f.querySelector('input'), t = (inp.value || '').trim();
      if (!t) return;
      suitePost('/portal/boards.php', 'add', csrf, { title: t, col: f.getAttribute('data-col') }).then(function (d) { if (d.ok) load(); });
    });
    wrap.addEventListener('click', function (e) {
      var dl = e.target.closest('[data-del]');
      if (dl) { suitePost('/portal/boards.php', 'delete', csrf, { id: +dl.getAttribute('data-del') }).then(function (d) { if (d.ok) load(); }); }
    });
    function bindDnD() {
      var dragId = null;
      [].forEach.call(wrap.querySelectorAll('.bcard'), function (el) {
        el.addEventListener('dragstart', function () { dragId = el.getAttribute('data-id'); el.classList.add('is-drag'); });
        el.addEventListener('dragend', function () { el.classList.remove('is-drag'); });
      });
      [].forEach.call(wrap.querySelectorAll('.bcol'), function (col) {
        col.addEventListener('dragover', function (e) { e.preventDefault(); col.classList.add('is-over'); });
        col.addEventListener('dragleave', function () { col.classList.remove('is-over'); });
        col.addEventListener('drop', function (e) {
          e.preventDefault(); col.classList.remove('is-over');
          if (!dragId) return;
          suitePost('/portal/boards.php', 'move', csrf, { id: +dragId, col: col.getAttribute('data-col') }).then(function (d) { if (d.ok) load(); });
          dragId = null;
        });
      });
    }
    onToolsOpen(load); window.__suiteRefresh['board'] = load;
  })();

  /* ---- Goals & OKRs (org-shared, DB-backed) ----
     A goal says what it measures; its owner checks in weekly (the number,
     confidence 1–10, what changed, what is in the way); health is progress
     against time gone; the forecast is drawn from what actually got done
     (lib/GoalTrack.php). Progress is never typed. */
  (function () {
    var card = document.getElementById('tlGoals');
    if (!card) return;                       // org-only (server-gated)
    var csrf = card.getAttribute('data-csrf') || '';
    var $id = function (i) { return document.getElementById(i); };
    var form = $id('tlGoalForm'), listEl = $id('tlGoalList'), msg = $id('tlGoalMsg');
    var F = { title: $id('tlGoalTitle'), purpose: $id('tlGoalPurpose'), unit: $id('tlGoalUnit'), baseline: $id('tlGoalBase'),
              target_value: $id('tlGoalTo'), direction: $id('tlGoalDir'), start_on: $id('tlGoalStart'), due_on: $id('tlGoalDue'),
              done_when: $id('tlGoalDone'), context: $id('tlGoalBg'), audience: $id('tlGoalAud'), scope: $id('tlGoalScope'),
              constraints: $id('tlGoalCons'), risks: $id('tlGoalRisk'), resources: $id('tlGoalRes'), skills: $id('tlGoalSkills'), links: $id('tlGoalLinks') };
    var CTX = ['done_when', 'context', 'audience', 'scope', 'constraints', 'risks', 'resources', 'skills', 'links'];
    var CTX_LABEL = { done_when: 'Done when', context: 'Background', audience: 'Who it serves', scope: 'Scope', constraints: 'Constraints',
                      risks: 'Risks', resources: 'Resources', skills: 'Skills needed', links: 'References' };
    function ctxHTML(g) {
      var c = g.context || {}, rows = CTX.filter(function (k) { return c[k]; });
      var f = g.foundation;
      var meter = f && !g.mirror && !g.closed ? '<span class="goal-found' + (f.score < 50 ? ' is-thin' : '') + '" title="' + esc(f.missing.length ? 'Would help: ' + f.missing.join(', ') : 'The planner has what it needs') + '">Planner context ' + f.score + '%</span>' : '';
      if (!rows.length) return meter ? '<p class="goal-meta">' + meter + '</p>' : '';
      return '<details class="goal-ctxv"><summary>Context' + (meter ? ' · ' + meter : '') + '</summary><dl>'
        + rows.map(function (k) {
            var v = k === 'links'
              ? c[k].split(/\n+/).map(function (l) { l = l.trim(); return /^https?:\/\//i.test(l) ? '<a href="' + esc(l) + '" target="_blank" rel="noopener noreferrer">' + esc(l) + '</a>' : esc(l); }).join('<br>')
              : esc(c[k]).replace(/\n/g, '<br>');
            return '<dt>' + CTX_LABEL[k] + '</dt><dd>' + v + '</dd>';
          }).join('') + '</dl></details>';
    }
    var DATA = [], EDITING = 0, OPEN = {};
    var HEALTH = { on_track: ['On track', 'ok'], at_risk: ['At risk', 'warn'], behind: ['Behind', 'bad'], completed: ['Target reached', 'ok'],
                   not_started: ['Not started', ''], no_date: ['No due date', ''], unmeasured: ['No progress yet', ''], closed: ['Closed', ''] };
    function say(t, k) { if (msg) { msg.textContent = t || ''; msg.className = 'poll-msg' + (k ? ' is-' + k : ''); } }
    function num(v) { if (v === null || v === undefined) return '—'; var r = Math.round(v * 100) / 100; return r.toLocaleString(); }
    function day(d) { if (!d) return ''; var x = new Date(d.replace(' ', 'T') + (d.length > 10 ? 'Z' : 'T00:00:00')); return isNaN(x) ? d : x.toLocaleDateString(undefined, { day: 'numeric', month: 'short' }); }
    function ago(d) { if (!d) return ''; var x = new Date(d.replace(' ', 'T') + 'Z'); var n = Math.floor((Date.now() - x) / 86400000); return n <= 0 ? 'today' : n === 1 ? 'yesterday' : n + ' days ago'; }
    function goalHTML(g) {
      var h = HEALTH[(g.health && g.health.state) || 'unmeasured'] || ['', ''];
      if (g.closed) h = [g.status === 'abandoned' ? 'Dropped' : 'Achieved', g.status === 'abandoned' ? '' : 'ok'];
      var pct = g.pct == null ? 0 : g.pct, fill = Math.min(100, pct);
      var exp = g.health && g.health.expected != null && !g.closed ? Math.round(g.health.expected * 100) : null;
      var st = g.steps || { total: 0, done: 0 };
      var measure = g.measured
        ? '<p class="goal-num"><b>' + num(g.current_value != null ? g.current_value : g.baseline) + '</b> of ' + num(g.target_value) + ' ' + esc(g.unit)
          + (g.baseline != null ? ' <span>from ' + num(g.baseline) + (g.direction === 'decrease' ? ', lower is better' : g.direction === 'maintain' ? ', held steady' : '') + '</span>' : '') + '</p>'
        : (g.target ? '<p class="goal-target">🎯 ' + esc(g.target) + '</p>' : '<p class="goal-num goal-num--steps">Tracked by its steps</p>');
      var stepsLine = st.total ? '<span>Steps ' + st.done + ' of ' + st.total + ' done' + (st.doing ? ' · ' + st.doing + ' doing' : '') + (st.blocked ? ' · <em class="is-bad">' + st.blocked + ' blocked</em>' : '') + '</span>' : '<span>No steps yet</span>';
      var meta = [];
      if (g.due_on) meta.push('Due ' + esc(day(g.due_on)));
      if (g.forecast && g.forecast.date) meta.push('Likely ' + esc(day(g.forecast.date)) + (g.forecast.late_days > 3 ? ' <em class="is-bad">(' + g.forecast.late_days + ' days late)</em>' : g.forecast.late_days < -3 ? ' (early)' : ''));
      if (g.confidence) meta.push('Confidence <b>' + g.confidence + '</b>/10');
      if (g.checked_in_at) meta.push('Checked in ' + esc(ago(g.checked_in_at)));
      var lc = g.last_checkin && (g.last_checkin.note || g.last_checkin.blocker)
        ? '<blockquote class="goal-ci">' + (g.last_checkin.note ? esc(g.last_checkin.note) : '') + (g.last_checkin.blocker ? '<span class="goal-ci-b">In the way: ' + esc(g.last_checkin.blocker) + '</span>' : '') + '<cite>' + esc(g.last_checkin.by || '') + '</cite></blockquote>' : '';
      var warns = (g.warnings || []).slice(0, 3).map(function (w) { return '<li class="goal-w goal-w--' + esc(w.kind) + '">' + esc(w.text) + '</li>'; }).join('');
      var own = g.mine && !g.closed && !g.mirror;
      var acts = own ? '<div class="goal-ctrl">'
          + '<button type="button" class="pbtn pbtn-gold goal-act" data-ci="' + g.id + '" aria-expanded="' + (OPEN[g.id] === 'ci') + '">' + (g.checkin_due ? 'Check in — due' : 'Check in') + '</button>'
          + '<button type="button" class="goal-step" data-edit="' + g.id + '">Edit</button>'
          + '<button type="button" class="goal-step" data-close="' + g.id + '" aria-expanded="' + (OPEN[g.id] === 'close') + '">Close</button>'
          + '<button type="button" class="goal-x" data-del="' + g.id + '">Delete</button></div>'
        : (g.mine && !g.mirror ? '<div class="goal-ctrl"><button type="button" class="goal-x" data-del="' + g.id + '">Delete</button></div>' : '');
      var who = g.mirror ? 'From CACENTRE' + (g.code ? ' · ' + esc(g.code) : '') + ' — measured there' : esc(g.author);
      return '<article class="goal goal--' + esc(h[1] || 'none') + (g.closed ? ' is-done' : '') + '" data-id="' + g.id + '">'
        + '<div class="goal-top"><h3>' + esc(g.title) + '</h3><span class="goal-health goal-health--' + esc(h[1] || 'none') + '">' + esc(h[0]) + '</span></div>'
        + (g.purpose ? '<p class="goal-why">' + esc(g.purpose) + '</p>' : '')
        + (g.context && g.context.done_when ? '<p class="goal-why"><b>Done when:</b> ' + esc(g.context.done_when) + '</p>' : '')
        + measure
        + '<div class="goal-bar" role="img" aria-label="' + pct + '% done' + (exp != null ? ', ' + exp + '% expected by today' : '') + '"><span style="width:' + fill + '%"></span>'
        + (exp != null && exp > 0 && exp < 100 ? '<i class="goal-pace" style="left:' + exp + '%" title="Where it should be by today"></i>' : '') + '</div>'
        + '<div class="goal-line"><span class="goal-pct">' + (g.pct == null ? '—' : pct + '%') + '</span>' + stepsLine + '</div>'
        + (meta.length ? '<p class="goal-meta">' + meta.join(' · ') + '</p>' : '')
        + ctxHTML(g)
        + lc + (warns && !g.closed ? '<ul class="goal-warns">' + warns + '</ul>' : '')
        + (g.closed && g.closed_note ? '<p class="goal-why">' + esc(g.closed_note) + '</p>' : '')
        + '<div class="goal-foot"><span>' + who + '</span>' + acts + '</div>'
        + (OPEN[g.id] === 'ci' ? checkinForm(g) : '') + (OPEN[g.id] === 'close' ? closeForm(g) : '')
        + '</article>';
    }
    function checkinForm(g) {
      var conf = '';
      for (var i = 1; i <= 10; i++) conf += '<label class="goal-conf"><input type="radio" name="conf' + g.id + '" value="' + i + '"' + (i === (g.confidence || 0) ? ' checked' : '') + '><span>' + i + '</span></label>';
      return '<form class="goal-sub" data-ciform="' + g.id + '">'
        + (g.measured ? '<label class="goal-lbl">The number now (' + esc(g.unit || 'value') + ')<input name="value" class="goal-in goal-in--sm" inputmode="decimal" value="' + (g.current_value != null ? g.current_value : '') + '" required></label>' : '')
        + '<fieldset class="goal-conf-set"><legend>How sure are you of hitting it? <span class="goal-opt">10 = certain</span></legend>' + conf + '</fieldset>'
        + '<label class="goal-lbl">What changed this week<input name="note" class="goal-in goal-in--sm" maxlength="500"></label>'
        + '<label class="goal-lbl">What is in the way <span class="goal-opt">optional — the next steps are planned around it</span><input name="blocker" class="goal-in goal-in--sm" maxlength="300"></label>'
        + '<div class="goal-row goal-row--end"><span class="poll-msg" role="status" aria-live="polite"></span><button type="button" class="goal-step" data-cancel="' + g.id + '">Cancel</button><button type="submit" class="pbtn pbtn-gold">Save check-in</button></div></form>';
    }
    function closeForm(g) {
      return '<form class="goal-sub" data-closeform="' + g.id + '">'
        + '<fieldset class="goal-conf-set"><legend>How did it end?</legend>'
        + '<label class="goal-radio"><input type="radio" name="st' + g.id + '" value="achieved" checked> Achieved</label>'
        + '<label class="goal-radio"><input type="radio" name="st' + g.id + '" value="abandoned"> Dropped</label></fieldset>'
        + '<label class="goal-lbl">How it went <span class="goal-opt">the line anybody reads a year from now</span><input name="note" class="goal-in goal-in--sm" maxlength="300"></label>'
        + '<p class="goal-opt">Its unclaimed steps are removed; steps people hold stay theirs.</p>'
        + '<div class="goal-row goal-row--end"><button type="button" class="goal-step" data-cancel="' + g.id + '">Cancel</button><button type="submit" class="pbtn pbtn-gold">Close goal</button></div></form>';
    }
    function render(goals) {
      DATA = goals || [];
      /* A refresh must not wipe a check-in being typed: keep what is in any
         open form, and the focus, across the redraw. */
      var kept = {}, focus = document.activeElement && listEl.contains(document.activeElement) ? document.activeElement : null, fName = '', fForm = '';
      [].forEach.call(listEl.querySelectorAll('form.goal-sub'), function (f) {
        var k = f.getAttribute('data-ciform') ? 'ci' + f.getAttribute('data-ciform') : 'cl' + f.getAttribute('data-closeform'), v = {};
        [].forEach.call(f.elements, function (el) { if (!el.name) return; if (el.type === 'radio') { if (el.checked) v[el.name] = el.value; } else v[el.name] = el.value; });
        kept[k] = v;
        if (focus && f.contains(focus)) { fName = focus.name; fForm = k; }
      });
      listEl.innerHTML = DATA.length ? DATA.map(goalHTML).join('')
        : '<p class="pc-empty">No goals yet — set an objective above, and say how you will know it is done.</p>';
      [].forEach.call(listEl.querySelectorAll('form.goal-sub'), function (f) {
        var k = f.getAttribute('data-ciform') ? 'ci' + f.getAttribute('data-ciform') : 'cl' + f.getAttribute('data-closeform'), v = kept[k];
        if (!v) return;
        [].forEach.call(f.elements, function (el) { if (!el.name || !(el.name in v)) return; if (el.type === 'radio') el.checked = el.value === v[el.name]; else el.value = v[el.name]; });
        if (fForm === k && fName && f.elements[fName] && f.elements[fName].focus) { try { (f.elements[fName].length && !f.elements[fName].tagName ? f.elements[fName][0] : f.elements[fName]).focus(); } catch (e) {} }
      });
    }
    /* Only the newest answer is drawn: replies can arrive out of order. */
    var seq = 0;
    function load() { var my = ++seq; suiteGet('/portal/goals.php', 'list').then(function (d) { if (my === seq && d && d.ok) render(d.goals); }).catch(function () {}); }
    function findG(id) { for (var i = 0; i < DATA.length; i++) if (DATA[i].id === id) return DATA[i]; return null; }
    function payload() {
      var b = {}; Object.keys(F).forEach(function (k) { if (F[k]) b[k] = (F[k].value || '').trim(); }); b.target = ''; return b;
    }
    function resetForm() {
      Object.keys(F).forEach(function (k) { if (F[k]) F[k].value = k === 'direction' ? 'increase' : ''; });
      EDITING = 0; var btn = form.querySelector('[type=submit]'); if (btn) btn.textContent = 'Add goal';
      var det = $id('tlGoalCtx'); if (det) det.open = false;
    }
    form && form.addEventListener('submit', function (e) {
      e.preventDefault();
      var b = payload();
      if (!b.title) { say('Add an objective.', 'err'); F.title.focus(); return; }
      if (b.target_value && !b.unit) { say('Say what the number counts — members, naira, sessions…', 'err'); F.unit.focus(); return; }
      if (EDITING) b.id = EDITING;
      suitePost('/portal/goals.php', EDITING ? 'edit' : 'create', csrf, b).then(function (d) {
        if (!d.ok) { say(d.error || 'Could not save.', 'err'); return; }
        say(EDITING ? 'Saved.' : (d.steps ? 'Added — ' + d.steps + ' first step' + (d.steps === 1 ? '' : 's') + ' drawn.' : 'Added.'), 'ok');
        resetForm(); load();
      }).catch(function () { say('Network error.', 'err'); });
    });
    listEl.addEventListener('click', function (e) {
      var b;
      if ((b = e.target.closest('[data-ci]'))) { var i = +b.getAttribute('data-ci'); OPEN[i] = OPEN[i] === 'ci' ? '' : 'ci'; render(DATA); var f = listEl.querySelector('[data-ciform="' + i + '"] input'); if (f) f.focus(); return; }
      if ((b = e.target.closest('[data-close]'))) { var c = +b.getAttribute('data-close'); OPEN[c] = OPEN[c] === 'close' ? '' : 'close'; render(DATA); return; }
      if ((b = e.target.closest('[data-cancel]'))) { OPEN[+b.getAttribute('data-cancel')] = ''; render(DATA); return; }
      if ((b = e.target.closest('[data-edit]'))) {
        var g = findG(+b.getAttribute('data-edit')); if (!g) return;
        EDITING = g.id;
        F.title.value = g.title || ''; F.purpose.value = g.purpose || ''; F.unit.value = g.unit || '';
        F.baseline.value = g.baseline != null ? g.baseline : ''; F.target_value.value = g.target_value != null ? g.target_value : '';
        F.direction.value = g.direction || 'increase'; F.start_on.value = g.start_on || ''; F.due_on.value = g.due_on || '';
        var cx = g.context || {};
        CTX.forEach(function (k) { if (F[k]) F[k].value = cx[k] || ''; });
        var det = $id('tlGoalCtx'); if (det) det.open = true;
        var btn = form.querySelector('[type=submit]'); if (btn) btn.textContent = 'Save goal';
        say('Editing “' + g.title + '”.'); F.title.focus(); form.scrollIntoView({ block: 'nearest' }); return;
      }
      if ((b = e.target.closest('[data-del]'))) { if (confirm('Delete this goal? Its check-ins go with it.')) suitePost('/portal/goals.php', 'delete', csrf, { id: +b.getAttribute('data-del') }).then(function (d) { if (d.ok) load(); }); }
    });
    listEl.addEventListener('submit', function (e) {
      var f = e.target, id;
      if ((id = +f.getAttribute('data-ciform'))) {
        e.preventDefault();
        var c = f.querySelector('input[type=radio]:checked'), out = f.querySelector('.poll-msg');
        if (!c) { if (out) out.textContent = 'How sure are you, 1 to 10?'; return; }
        suitePost('/portal/goals.php', 'checkin', csrf, { id: id, value: f.elements.value ? f.elements.value.value : '', confidence: +c.value, note: f.elements.note.value, blocker: f.elements.blocker.value }).then(function (d) {
          if (!d.ok) { if (out) out.textContent = d.error || 'Could not save.'; return; }
          OPEN[id] = ''; load();
        });
      } else if ((id = +f.getAttribute('data-closeform'))) {
        e.preventDefault();
        var s2 = f.querySelector('input[type=radio]:checked');
        suitePost('/portal/goals.php', 'close', csrf, { id: id, status: s2 ? s2.value : 'achieved', note: f.elements.note.value }).then(function (d) { if (d.ok) { OPEN[id] = ''; load(); } });
      }
    });
    onToolsOpen(load); window.__suiteRefresh['goals'] = load;
  })();

  /* ---- Team links (org-shared bookmark hub, DB-backed) ---- */
  (function () {
    var card = document.getElementById('tlLinks');
    if (!card) return;                       // org-only (server-gated)
    var csrf = card.getAttribute('data-csrf') || '';
    var form = document.getElementById('tlLinkForm'), urlEl = document.getElementById('tlLinkUrl'),
        titleEl = document.getElementById('tlLinkTitle'), noteEl = document.getElementById('tlLinkNote'),
        listEl = document.getElementById('tlLinkList'), msg = document.getElementById('tlLinkMsg');
    function say(t, k) { if (msg) { msg.textContent = t || ''; msg.className = 'poll-msg' + (k ? ' is-' + k : ''); } }
    function linkHTML(l) {
      return '<article class="tlink" data-id="' + l.id + '">'
        + '<a class="tlink-main" href="' + esc(l.url) + '" target="_blank" rel="noopener noreferrer">'
        + '<span class="tlink-title">' + esc(l.title) + '</span>'
        + '<span class="tlink-host">' + esc(l.host) + '</span></a>'
        + (l.note ? '<p class="tlink-note">' + esc(l.note) + '</p>' : '')
        + '<div class="tlink-foot"><span>' + esc(l.author) + '</span>'
        + (l.mine ? '<span class="tlink-admin"><button type="button" class="goal-x" data-edit="' + l.id + '">Edit</button><button type="button" class="goal-x" data-del="' + l.id + '">Remove</button></span>' : '') + '</div>'
        + '</article>';
    }
    var DATA = [];
    function findL(id) { for (var i = 0; i < DATA.length; i++) if (DATA[i].id === id) return DATA[i]; return null; }
    function render(links) {
      DATA = links || [];
      listEl.innerHTML = links && links.length ? links.map(linkHTML).join('')
        : '<p class="pc-empty">No links yet — save a useful resource above.</p>';
    }
    function load() { suiteGet('/portal/bookmarks.php', 'list').then(function (d) { if (d && d.ok) render(d.links); }).catch(function () {}); }
    form && form.addEventListener('submit', function (e) {
      e.preventDefault();
      var url = (urlEl.value || '').trim();
      if (!url) { say('Paste a URL.', 'err'); return; }
      suitePost('/portal/bookmarks.php', 'add', csrf, { url: url, title: titleEl.value || '', note: noteEl.value || '' }).then(function (d) {
        if (!d.ok) { say(d.error || 'Could not save.', 'err'); return; }
        urlEl.value = titleEl.value = noteEl.value = ''; say(''); load();
      }).catch(function () { say('Network error.', 'err'); });
    });
    listEl.addEventListener('click', function (e) {
      var ed = e.target.closest('[data-edit]');
      if (ed) {
        var l = findL(+ed.getAttribute('data-edit')); if (!l) return;
        var nu = prompt('URL:', l.url); if (nu === null) return;
        var nt = prompt('Title:', l.title); if (nt === null) nt = l.title;
        var nn = prompt('Note (optional):', l.note || ''); if (nn === null) nn = l.note || '';
        if (!nu.trim()) return;
        suitePost('/portal/bookmarks.php', 'edit', csrf, { id: l.id, url: nu, title: nt, note: nn }).then(function (d) { if (d.ok) load(); }); return;
      }
      var dl = e.target.closest('[data-del]');
      if (dl) { if (confirm('Remove this link?')) suitePost('/portal/bookmarks.php', 'delete', csrf, { id: +dl.getAttribute('data-del') }).then(function (d) { if (d.ok) load(); }); }
    });
    onToolsOpen(load); window.__suiteRefresh['links'] = load;
  })();

  /* ---- Integrated Calendar (team events + AFG + sessions + tasks + reminders) ---- */
  (function () {
    var card = document.getElementById('tlCal');
    if (!card) return;
    var csrf = card.getAttribute('data-csrf') || '', isOrg = card.getAttribute('data-org') === '1';
    var gridEl = document.getElementById('tlCalGrid'), monthEl = document.getElementById('tlCalMonth'),
        agendaEl = document.getElementById('tlCalAgenda'), agendaTitle = document.getElementById('tlCalAgendaTitle'),
        msg = document.getElementById('tlCalMsg');
    var MON = ['January','February','March','April','May','June','July','August','September','October','November','December'];
    var DOW = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function ymd(d) { return d.getUTCFullYear() + '-' + pad(d.getUTCMonth() + 1) + '-' + pad(d.getUTCDate()); }
    function utc(y, m, day) { return new Date(Date.UTC(y, m, day || 1)); }
    var now = new Date(), today = ymd(new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate())));
    var viewY = now.getUTCFullYear(), viewM = now.getUTCMonth();   // month shown
    var sel = today;                                              // selected day
    var byDate = {};                                             // 'Y-m-d' -> [items]

    function gridStart(y, m) { var d1 = utc(y, m, 1); var mi = (d1.getUTCDay() + 6) % 7; return utc(y, m, 1 - mi); }
    function say(t, k) { if (msg) { msg.textContent = t || ''; msg.className = 'poll-msg' + (k ? ' is-' + k : ''); } }

    function load() {
      var gs = gridStart(viewY, viewM), ge = new Date(gs.getTime() + 41 * 86400000);
      monthEl.textContent = MON[viewM] + ' ' + viewY;
      suiteGet('/portal/calendar.php', 'feed&from=' + ymd(gs) + '&to=' + ymd(ge)).then(function (d) {
        byDate = {};
        if (d && d.ok) (d.items || []).forEach(function (it) { (byDate[it.date] = byDate[it.date] || []).push(it); });
        renderGrid(gs); renderAgenda();
      }).catch(function () { gridEl.innerHTML = '<p class="pc-empty">Could not load the calendar.</p>'; });
    }

    function renderGrid(gs) {
      var html = '';
      for (var i = 0; i < 42; i++) {
        var d = new Date(gs.getTime() + i * 86400000), key = ymd(d), items = byDate[key] || [];
        var out = d.getUTCMonth() !== viewM;
        var pills = items.slice(0, 3).map(function (it) {
          return '<span class="cal-pill cal-pill--' + it.kind + (it.done ? ' is-done' : '') + '" title="' + esc(it.title) + '">'
            + (it.time ? '<b>' + esc(it.time) + '</b> ' : '') + esc(it.title) + '</span>';
        }).join('');
        var more = items.length > 3 ? '<span class="cal-more">+' + (items.length - 3) + '</span>' : '';
        html += '<button type="button" class="cal-cell' + (out ? ' is-out' : '') + (key === today ? ' is-today' : '')
          + (key === sel ? ' is-sel' : '') + (items.length ? ' has-ev' : '') + '" data-day="' + key + '">'
          + '<span class="cal-dnum">' + d.getUTCDate() + '</span>'
          + '<span class="cal-pills">' + pills + more + '</span></button>';
      }
      gridEl.innerHTML = html;
    }

    function humanDay(key) {
      if (key === today) return 'Today';
      var t = new Date(today + 'T00:00:00Z'), d = new Date(key + 'T00:00:00Z');
      var diff = Math.round((d - t) / 86400000);
      if (diff === 1) return 'Tomorrow';
      if (diff === -1) return 'Yesterday';
      return DOW[d.getUTCDay()] + ', ' + d.getUTCDate() + ' ' + MON[d.getUTCMonth()].slice(0, 3);
    }
    function itemHTML(it) {
      var meet = it.url ? '<a class="cal-ev-link" href="' + esc(it.url) + '" target="_blank" rel="noopener noreferrer">'
        + (it.kind === 'session' ? 'Join' : 'Open') + ' ↗</a>' : '';
      var edit = (it.can_delete && it.kind === 'event') ? '<button type="button" class="cal-ev-del" data-edit="' + it.id + '" aria-label="Edit">✎</button>' : '';
      var del = it.can_delete ? '<button type="button" class="cal-ev-del" data-del="' + it.id + '" aria-label="Delete">✕</button>' : '';
      var meta = [];
      if (it.location) meta.push('📍 ' + esc(it.location));
      if (it.who && it.kind !== 'reminder') meta.push(esc(it.who));
      return '<div class="cal-ev cal-ev--' + it.kind + (it.done ? ' is-done' : '') + '">'
        + '<span class="cal-ev-when">' + (it.all_day || !it.time ? 'All day' : esc(it.time) + (it.end ? '–' + esc(it.end) : '')) + '</span>'
        + '<div class="cal-ev-body"><span class="cal-ev-title">' + esc(it.title) + '</span>'
        + (it.note ? '<span class="cal-ev-note">' + esc(it.note) + '</span>' : '')
        + (meta.length ? '<span class="cal-ev-meta">' + meta.join(' · ') + '</span>' : '')
        + '</div>' + meet + edit + del + '</div>';
    }
    function renderAgenda() {
      agendaTitle.textContent = humanDay(sel);
      var items = byDate[sel] || [];
      agendaEl.innerHTML = items.length ? items.map(itemHTML).join('')
        : '<p class="pc-empty">Nothing scheduled.</p>';
    }

    function syncFormDate() { var di = document.getElementById('tlCalDate'); if (di) di.value = sel; }
    gridEl.addEventListener('click', function (e) {
      var cell = e.target.closest('[data-day]'); if (!cell) return;
      sel = cell.getAttribute('data-day'); syncFormDate();
      var d = new Date(sel + 'T00:00:00Z');
      if (d.getUTCMonth() !== viewM || d.getUTCFullYear() !== viewY) { viewY = d.getUTCFullYear(); viewM = d.getUTCMonth(); load(); }
      else { [].forEach.call(gridEl.querySelectorAll('.cal-cell'), function (c) { c.classList.toggle('is-sel', c.getAttribute('data-day') === sel); }); renderAgenda(); }
    });
    function findEv(id) { var a = byDate[sel] || []; for (var i = 0; i < a.length; i++) if (a[i].id === id && a[i].kind === 'event') return a[i]; return null; }
    agendaEl.addEventListener('click', function (e) {
      var ed = e.target.closest('[data-edit]');
      if (ed) {
        var it = findEv(+ed.getAttribute('data-edit')); if (!it) return;
        var nt = prompt('Event title:', it.title); if (nt === null || !nt.trim()) return;
        var ns = prompt('Start time (HH:MM, blank for all-day):', it.time || ''); if (ns === null) ns = it.time || '';
        var ne = prompt('End time (HH:MM, optional):', it.end || ''); if (ne === null) ne = it.end || '';
        var nl = prompt('Location (optional):', it.location || ''); if (nl === null) nl = it.location || '';
        var nn = prompt('Note (optional):', it.note || ''); if (nn === null) nn = it.note || '';
        suitePost('/portal/calendar.php', 'update', csrf, { id: it.id, title: nt, date: it.date, start: ns.trim(), end: ne.trim(), location: nl, note: nn }).then(function (d) { if (d.ok) load(); }); return;
      }
      var dl = e.target.closest('[data-del]');
      if (dl) { if (confirm('Delete this event?')) suitePost('/portal/calendar.php', 'delete', csrf, { id: +dl.getAttribute('data-del') }).then(function (d) { if (d.ok) load(); }); }
    });
    document.getElementById('tlCalPrev').addEventListener('click', function () { viewM--; if (viewM < 0) { viewM = 11; viewY--; } load(); });
    document.getElementById('tlCalNext').addEventListener('click', function () { viewM++; if (viewM > 11) { viewM = 0; viewY++; } load(); });
    document.getElementById('tlCalToday').addEventListener('click', function () { sel = today; viewY = now.getUTCFullYear(); viewM = now.getUTCMonth(); load(); });

    var form = document.getElementById('tlCalForm');
    form && form.addEventListener('submit', function (e) {
      e.preventDefault();
      var title = (document.getElementById('tlCalTitle').value || '').trim();
      var date = document.getElementById('tlCalDate').value || sel;
      if (!title) { say('Add a title.', 'err'); return; }
      if (!date) { say('Pick a date.', 'err'); return; }
      suitePost('/portal/calendar.php', 'create', csrf, {
        title: title, date: date,
        start: document.getElementById('tlCalStart').value || '', end: document.getElementById('tlCalEnd').value || '',
        location: document.getElementById('tlCalLoc').value || '', note: document.getElementById('tlCalNote').value || ''
      }).then(function (d) {
        if (!d.ok) { say(d.error || 'Could not add.', 'err'); return; }
        form.reset(); say('Event added.', 'ok'); setTimeout(function () { say(''); }, 2000);
        sel = date; var dd = new Date(date + 'T00:00:00Z'); viewY = dd.getUTCFullYear(); viewM = dd.getUTCMonth(); load();
      }).catch(function () { say('Network error.', 'err'); });
    });
    // Pre-fill the add-event date with the selected day when the tab opens.
    onToolsOpen(function () { var di = document.getElementById('tlCalDate'); if (di && !di.value) di.value = sel; load(); });
    window.__suiteRefresh['cal'] = load;
  })();
})();
