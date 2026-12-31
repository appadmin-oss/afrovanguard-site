/* ============================================================
   Afrovanguard Studio — admin logic (no framework).
   Auth: signed httpOnly cookie + HMAC CSRF token (in memory).
   Manages Diary entries, Academy programmes, and the Inbox.
   ============================================================ */
(function () {
  'use strict';
  var API = '/admin/api.php';
  var csrf = '';            // CSRF token kept in memory only
  var currentRole = 'superadmin';   // editor | admin | superadmin (from session)
  var currentCaps = [];             // trusts granted to this person (AdminRoles::CAPS); a Super Admin holds them all
  var ROLE_RANK = { auditor: 0, editor: 1, admin: 2, superadmin: 3 };
  /* An auditor (read-only) is shown what an admin is shown; every write is
     refused by the server (require_admin, admin/api.php), not by hiding. */
  function viewRank() { return currentRole === 'auditor' ? ROLE_RANK.admin : (ROLE_RANK[currentRole] || 0); }
  /* The trusts a Super Admin grants per person (AdminRoles::CAPS — tests/enforcement28 keeps the two lists equal). */
  var CAP_LABELS = { money: 'Money', people: 'People', ngv_desk: 'NGV desk', ngv_attendance: 'NGV attendance', ngv_money: 'NGV money', ngv_reading: 'NGV reading' };
  /* Which role each screen needs comes from the ONE list of sections
     (lib/StudioSections.php), which the page carries as JSON. It was a second
     table here, and a third list drifted against it on the server. Missing or
     unreadable, every screen needs a Super Admin — closed, not open. */
  var SECTIONS = (function () { try { return JSON.parse(document.getElementById('studioSections').textContent) || {}; } catch (e) { return {}; } })();
  var TAB_MIN = SECTIONS.min || {};
  function roleAllows(tab) {
    var need = TAB_MIN[tab] || 'superadmin';
    if (viewRank() < (ROLE_RANK[need] || 99)) return false;
    var cap = (SECTIONS.caps || {})[tab];   // money is a trust granted per person, not a role
    return !cap || currentRole === 'superadmin' || currentCaps.indexOf(cap) >= 0;
  }
  function applyRoleVisibility() {
    document.querySelectorAll('.tab[data-tab]').forEach(function (t) {
      var tab = t.getAttribute('data-tab'); t.hidden = !roleAllows(tab);
    });
    // hide now-empty sidebar groups
    document.querySelectorAll('.nav-group').forEach(function (g) {
      var any = Array.prototype.some.call(g.querySelectorAll('.tab'), function (t) { return !t.hidden; });
      var h = g.querySelector('.nav-group-h'); if (h) h.style.display = any ? '' : 'none';
    });
  }
  var cloudinary = false;
  var coverUrl = '', cCoverUrl = '', audioUrl = '';

  var $ = function (s) { return document.querySelector(s); };
  var views = {
    login: $('#loginView'), mfa: $('#mfaView'), overview: $('#overviewView'), entries: $('#entriesView'), editor: $('#editorView'),
    academy: $('#academyView'), courseEditor: $('#courseEditorView'),
    curriculum: $('#curriculumView'), lessonEditor: $('#lessonEditorView'), inbox: $('#inboxView'), moderation: $('#moderationView'),
    people: $('#peopleView'), personEdit: $('#personEditView'),
    celebrations: $('#celebrationsView'), celEdit: $('#celEditView'), sessions: $('#sessionsView'), meetdiary: $('#meetdiaryView'), references: $('#referencesView'), vdocs: $('#vdocsView'), reviews: $('#reviewsView'), partners: $('#partnersView'), appointments: $('#appointmentsView'), cycles: $('#cyclesView'), peopledash: $('#peopledashView'), gallery: $('#galleryView'), records: $('#recordsView'), peopledesk: $('#peopledeskView'), engagementboard: $('#engagementboardView'), psEdit: $('#psEditView'), events: $('#eventsView'), evEdit: $('#evEditView'), communities: $('#communitiesView'), commEdit: $('#commEditView'), webhooks: $('#webhooksView'), whEdit: $('#whEditView'), system: $('#systemView'), signin: $('#signinView'), members: $('#membersView'), guide: $('#guideView'), mentorship: $('#mentorshipView'), activity: $('#activityView'), admins: $('#adminsView'), database: $('#databaseView'), design: $('#designView'), rules: $('#rulesView'), aiops: $('#aiopsView'), summit: $('#summitView'),
    site: $('#siteView'), media: $('#mediaView'), gifts: $('#giftsView'), attendance: $('#attendanceView'), donations: $('#donationsView'), finance: $('#financeView'), privacy: $('#privacyView'), engage: $('#engageView'), formguard: $('#formguardView'),
    learners: $('#learnersView'),
    panels: $('#panelsView')
  };
  /* Consoles of their own pages (NextGen Vanguard, Appeals): one screen each, from the registry. */
  var FRAMES = SECTIONS.frames || {};
  Object.keys(FRAMES).forEach(function (id) { views[id] = $('#' + id + 'View'); });
  function show(v) {
    /* The sign-in field is autofocused in the markup; when a live session hides that
       screen at once, the browser's Tab starting point stayed where it was and the
       first Tab skipped the skip link and the header. Leaving sign-in, start from the top. */
    var ae = document.activeElement, fromLogin = v !== 'login' && v !== 'mfa' && ae && ((views.login && views.login.contains(ae)) || (views.mfa && views.mfa.contains(ae)));
    Object.keys(views).forEach(function (k) { if (views[k]) views[k].hidden = (k !== v); });
    if (fromLogin) { document.body.setAttribute('tabindex', '-1'); document.body.focus({ preventScroll: true }); document.body.removeAttribute('tabindex'); }
    $('#logoutBtn').hidden = (v === 'login'); $('#tabs').hidden = (v === 'login'); var fo = $('#findOpen'); if (fo) fo.hidden = (v === 'login' || v === 'mfa');
    document.body.classList.toggle('studio-authed', v !== 'login');
    var burger = $('#studioBurger'); if (burger) burger.hidden = (v === 'login');
    if (typeof closeSide === 'function') closeSide(); }

  /* The staff UI kit (partials/staff-ui.php) shows the Studio's messages and asks its questions,
     as on every other staff screen. toast(m, good): good === false shows a failure; left out, a
     message that plainly reports one ("Failed", "Could not …", "… refused") is shown as one. */
  var FAIL_RE = /^(failed|could not|couldn[’']t|cannot|can[’']t|error|not allowed|not saved|refused|network error|the server answered)|\b(failed|refused)\b/i;
  function toast(m, good) {
    m = String(m == null ? '' : m);
    if (good === undefined) good = !FAIL_RE.test(m);
    StaffUi.toast(m, good);
  }
  /* ask(question, goLabel, detail, backLabel) → Promise<boolean>. goLabel says what the button
     does ("Delete event"), never a bare "OK"; going back is the default, and focused first. */
  function ask(text, go, body, back) {
    return StaffUi.confirm(text, { go: go || 'Confirm', body: body || '', back: back || '' });
  }
  /* The kit's empty state (StaffUi::emptyState): what "nothing here" means, and what to do next. */
  function emptyHtml(title, body) {
    return '<div class="sui-empty" role="status"><p class="sui-empty-t">' + escapeHtml(title) + '</p>'
      + (body ? '<p class="sui-empty-b">' + escapeHtml(body) + '</p>' : '') + '</div>';
  }
  // Covers the single quote too: several render sites put a value inside a
  // single-quoted CSS url('…'), which a bare ' closes.
  /* Black or white, whichever reads better on a colour the operator picked (WCAG luminance). */
  function inkOn(hex) {
    var m = /^#?([0-9a-f]{6})$/i.exec(String(hex || '').trim()); if (!m) return 'inherit';
    var v = parseInt(m[1], 16), ch = [v >> 16 & 255, v >> 8 & 255, v & 255].map(function (c) { c /= 255; return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4); });
    var L = 0.2126 * ch[0] + 0.7152 * ch[1] + 0.0722 * ch[2];
    return (L + 0.05) / 0.05 >= 1.05 / (L + 0.05) ? 'rgb(17,24,39)' : 'rgb(255,255,255)';
  }
  function escapeHtml(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function stripTags(s) { var d = document.createElement('div'); d.innerHTML = s; return d.textContent || ''; }

  /* The CSRF token lives two hours. A Studio tab left open longer had every save
     refused ("Session expired") while reads kept working — so a refused write
     fetches a fresh token and is sent once more. */
  function api(action, opts) {
    return apiOnce(action, opts).then(function (r) {
      var o = opts || {};
      if (o.method !== 'POST' || o._retried || r.status !== 403 || !r.data || !/Session expired/i.test(r.data.error || '')) return r;
      return apiOnce('session').then(function (s) {
        if (!s.data || !s.data.ok || !s.data.csrf) return r;
        csrf = s.data.csrf;
        return apiOnce(action, Object.assign({}, o, { _retried: true }));
      });
    });
  }
  function apiOnce(action, opts) {
    opts = opts || {};
    var headers = opts.headers || {};
    if (opts.method === 'POST') headers['X-CSRF-Token'] = csrf;
    // no-store: a copy the browser already holds under the host's week-long default must not answer for the database.
    return fetch(API + '?action=' + action, { method: opts.method || 'GET', headers: headers, body: opts.body, credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) {
        /* A host error page (a PHP fatal, a firewall, a timeout) is not JSON: say what came back
           instead of failing silently, so "it does not work" always has a reason on screen. */
        return r.text().then(function (t) {
          var d; try { d = JSON.parse(t); } catch (e) { d = { ok: false, error: 'The server answered HTTP ' + r.status + ' without data' + (t ? ' — ' + t.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 140) : '') + '.' }; }
          return { status: r.status, data: d };
        });
      }, function () { return { status: 0, data: { ok: false, error: 'Network error — check the connection and try again.' } }; });
  }
  function post(action, payload) { return api(action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) }); }
  function uploadFile(file) { var fd = new FormData(); fd.append('file', file); return api('upload', { method: 'POST', body: fd }); }
  /* For admin/card-photo.js: the same request path, CSRF and toast. */
  window.AvAdmin = { api: api, post: post, toast: toast, ask: ask, emptyHtml: emptyHtml };

  /* ---- Theme ---- */
  $('#themeToggle').addEventListener('click', function () {
    var t = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-theme', t); try { localStorage.setItem('av.theme', t); } catch (e) {}
  });

  /* ---- Tabs ---- */
  function activateTab(which) {
    // Homepage and Pages were their own screens; their names open the Site workspace.
    var siteRef = which === 'homepage' ? 'hero' : '';
    if (which === 'homepage' || which === 'pages') which = 'site';
    // The section you are in is said in words too (aria-current), not only by the highlight.
    /* A section that is part of another (NextGen Vanguard, part of Members)
       has no sidebar entry: its parent stays lit. */
    var lit = (((SECTIONS.sections || []).filter(function (x) { return x.id === which; })[0]) || {}).parent || which;
    document.querySelectorAll('.tab').forEach(function (t) {
      var on = t.getAttribute('data-tab') === lit;
      t.classList.toggle('active', on);
      if (on) t.setAttribute('aria-current', 'page'); else t.removeAttribute('aria-current');
    });
    try { localStorage.setItem('av.studio.tab', which); } catch (e) {}
    /* The screen is in the address, so Back moves between screens and a link
       to one can be sent. (It lived only in localStorage.) A return to a
       screen via Back must not push it again. */
    if (!routing && (which !== 'overview' || location.hash)) setHash(which);
    if (which === 'overview') { show('overview'); loadOverview(); }
    else if (which === 'entries') { show('entries'); loadList(); }
    else if (which === 'academy') { show('academy'); loadCourses(); }
    else if (which === 'summit') { show('summit'); loadSummit(); }
    else if (which === 'people') { show('people'); loadTeam(); }
    else if (which === 'celebrations') { show('celebrations'); loadCelebrations(); }
    else if (which === 'sessions') { show('sessions'); loadSessions(); }
    else if (which === 'meetdiary') { show('meetdiary'); loadMeetDiaries(); }
    else if (which === 'references') { show('references'); loadReferences(); }
    else if (which === 'vdocs') { show('vdocs'); loadVdocs(); }
    else if (which === 'reviews') { show('reviews'); loadReviews(); loadWallPics(); }
    else if (which === 'appointments') { show('appointments'); loadAppointments(); }
    else if (which === 'cycles') { show('cycles'); loadCycles(); }
    else if (which === 'peopledash') { show('peopledash'); loadPeopleDash(); }
    else if (which === 'partners') { show('partners'); loadPartners(); }
    else if (which === 'gallery') { show('gallery'); loadGallery(); }
    else if (which === 'records') { show('records'); loadRecords(); loadHeroes(); }
    else if (which === 'peopledesk') { show('peopledesk'); loadPeopleDesk(); }
    else if (which === 'engagementboard') { show('engagementboard'); loadEngBoard(); }
    else if (which === 'events') { show('events'); loadEvents(); }
    else if (which === 'communities') { show('communities'); loadCommunities(); }
    else if (which === 'webhooks') { show('webhooks'); loadWebhooks(); loadAppTokens(); }
    else if (which === 'system') { show('system'); loadSystem(); }
    else if (which === 'moderation') { show('moderation'); loadModeration(); }
    else if (which === 'signin') { show('signin'); loadAuthPolicy(); loadArt(); }
    else if (which === 'members') { show('members'); loadMembers(); }
    else if (which === 'gifts') { show('gifts'); loadGifts(); }
    else if (which === 'finance') { show('finance'); loadFinance(); }
    else if (which === 'privacy') { show('privacy'); loadPrivacy(); }
    else if (which === 'formguard') { show('formguard'); loadFormGuard(); }
    else if (which === 'engage') { show('engage'); loadEngage(); }
    else if (which === 'attendance') { show('attendance'); loadAttendance(); }
    else if (which === 'donations') { show('donations'); loadDonations(); }
    else if (which === 'guide') { show('guide'); }
    else if (which === 'mentorship') { show('mentorship'); loadMentorship(); }
    else if (which === 'learners') { show('learners'); if (window.AvLearners) window.AvLearners.open(); }
    else if (which === 'panels') { show('panels'); if (window.AvPanels) window.AvPanels.open(); }
    else if (which === 'activity') { show('activity'); loadActivity(); }
    else if (which === 'admins') { show('admins'); loadAdmins(); loadAccessReview(); loadAway(); }
    else if (which === 'database') { show('database'); loadDatabase(); }
    else if (which === 'design') { show('design'); loadDesign(); }
    else if (which === 'rules') { show('rules'); loadRules(); }
    else if (which === 'aiops') { show('aiops'); loadAiOps(); }
    else if (which === 'site') { show('site'); if (window.AvSite) window.AvSite.open('site', siteRef); }
    else if (which === 'media') { show('media'); if (window.AvSite) window.AvSite.open('media'); }
    else if (FRAMES[which]) { show(which); loadFrame(which, takeFrameKey()); }
    else if (which === 'inbox') { show('inbox'); loadInbox(); }
    /* A name that is not a section (a stale bookmark, a retired screen) lands on
       the Overview — it used to fall through to the Inbox. */
    else { show('overview'); loadOverview(); }
    var on = document.querySelector('.tab.active');
    var fold = on && on.closest('.nav-group-items');
    if (fold && fold.hidden) setFold(fold, true);
    /* Keep the active section in view by scrolling its container, not with
       scrollIntoView(): that moves Chrome's Tab starting point to the button, so on
       load the first Tab skipped the skip link and the header and landed on Diary. */
    var box = on && (on.closest('.studio-nav') || on.closest('.studio-side'));
    [box, box && box.parentElement].forEach(function (c) {
      if (!c || !on) return;
      var r = on.getBoundingClientRect(), b = c.getBoundingClientRect();
      if (c.scrollHeight > c.clientHeight && (r.top < b.top || r.bottom > b.bottom)) c.scrollTop += r.top - b.top - (b.height - r.height) / 2;
      if (c.scrollWidth > c.clientWidth && (r.left < b.left || r.right > b.right)) c.scrollLeft += r.left - b.left - (b.width - r.width) / 2;
    });
  }
  document.querySelectorAll('.tab').forEach(function (tab) {
    tab.addEventListener('click', function () { activateTab(tab.getAttribute('data-tab')); });
  });

  /* ---- Sidebar drawer (mobile) ---- */
  /* Opening moves focus into the sections (the current one); Esc or the scrim closes
     and gives focus back to the button. On a phone the closed drawer is visibility:hidden
     (admin.css), so its buttons are out of the Tab order and the screen reader's view. */
  function closeSide(refocus) {
    var s = $('#studioSide'), sc = $('#studioScrim'), b = $('#studioBurger');
    var was = s && s.classList.contains('open');
    if (s) s.classList.remove('open'); if (sc) sc.hidden = true; if (b) b.setAttribute('aria-expanded', 'false');
    if (was && refocus && b && !b.hidden) b.focus();
  }
  function toggleSide() {
    var s = $('#studioSide'), sc = $('#studioScrim'), b = $('#studioBurger'); if (!s) return;
    var open = !s.classList.contains('open'); s.classList.toggle('open', open); if (sc) sc.hidden = !open; if (b) b.setAttribute('aria-expanded', String(open));
    if (open) { var f = s.querySelector('.tab.active') || s.querySelector('.tab'); if (f) setTimeout(function () { f.focus(); }, 30); }
  }
  (function () {
    var b = $('#studioBurger'), sc = $('#studioScrim');
    if (b) b.addEventListener('click', toggleSide);
    if (sc) sc.addEventListener('click', function () { closeSide(true); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeSide(true); });
    // A section picked from the phone drawer closes it, so the view it opened is not under it.
    document.querySelectorAll('.tab').forEach(function (t) { t.addEventListener('click', function () { if (b && !b.hidden && getComputedStyle(b).display !== 'none') closeSide(false); }); });
    // Skip link: land on the <main> that is showing (only one is ever not hidden).
    var skip = document.querySelector('[data-studio-skip]');
    if (skip) skip.addEventListener('click', function (e) {
      var m = document.querySelector('main.studio-main:not([hidden])') || document.querySelector('section:not([hidden]) .login-card');
      if (!m) return;
      e.preventDefault();
      if (!m.hasAttribute('tabindex')) m.setAttribute('tabindex', '-1');
      m.focus();
    });
  })();

  /* ---- Auth ---- */
  $('#loginForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var btn = $('#loginBtn'), msg = $('#loginMsg');
    msg.textContent = ''; msg.classList.remove('is-error');
    var label = btn.textContent; btn.disabled = true; btn.classList.add('is-loading'); btn.textContent = 'Signing in…';
    var reset = function () { btn.disabled = false; btn.classList.remove('is-loading'); btn.textContent = label; };
    post('login', { token: $('#tokenInput').value.trim() }).then(function (r) {
      if (r.data && r.data.ok) { csrf = r.data.csrf; cloudinary = !!r.data.cloudinary; currentRole = r.data.role || 'superadmin'; boot(); }
      else { msg.textContent = (r.data && r.data.error) || 'That token was not accepted.'; msg.classList.add('is-error'); reset(); var i = $('#tokenInput'); i.focus(); i.select(); }
    }).catch(function () { msg.textContent = 'Network error — please try again.'; msg.classList.add('is-error'); reset(); });
  });
  // show / hide the token
  (function () {
    var t = $('#tokenToggle'), inp = $('#tokenInput');
    if (!t || !inp) return;
    t.addEventListener('click', function () {
      var reveal = inp.type === 'password'; inp.type = reveal ? 'text' : 'password';
      t.setAttribute('aria-pressed', String(reveal)); t.setAttribute('aria-label', reveal ? 'Hide token' : 'Show token');
      t.classList.toggle('is-on', reveal); inp.focus();
    });
  })();
  $('#logoutBtn').addEventListener('click', function () { post('logout', {}).finally(function () { csrf = ''; show('login'); }); });

  // Filtering is client-side: the admin list is already loaded in full, so a
  // keystroke should not cost a round trip.
  $('#entryFind') && $('#entryFind').addEventListener('input', renderList);
  $('#entryFind') && $('#entryFind').addEventListener('search', renderList);

  /* ---- Diary list ---- */
  var entries = [];

  // A reference code is typed as AVD-2608-0003, but it will also be pasted with
  // different dashes, or without the prefix, or in lower case. Compare on digits
  // and letters alone so all of those find the entry.
  function refKey(s) { return String(s == null ? '' : s).toUpperCase().replace(/[^A-Z0-9]/g, ''); }

  function renderList() {
    var box = $('#entryList'); if (!box) return;
    var qEl = $('#entryFind');
    var q = ((qEl && qEl.value) || '').trim();
    var note = $('#entryFindNote');
    var rows = entries;
    if (q) {
      var qlc = q.toLowerCase(), qref = refKey(q);
      rows = entries.filter(function (a) {
        // Name, code, slug and category — the four things somebody actually has
        // to hand when they are looking for an entry.
        return (a.title || '').toLowerCase().indexOf(qlc) !== -1
          || (a.slug || '').toLowerCase().indexOf(qlc) !== -1
          || (a.category || '').toLowerCase().indexOf(qlc) !== -1
          || (qref.length >= 4 && refKey(a.ref_code).indexOf(qref) !== -1);
      });
    }
    if (note) {
      note.hidden = !q;
      note.textContent = q ? (rows.length + ' of ' + entries.length + ' entries match “' + q + '”') : '';
    }
    box.innerHTML = '';
    if (!rows.length) {
      box.innerHTML = '<p class="muted">' + (q ? 'No entry matches that name or code.' : 'No entries yet.') + '</p>';
      return;
    }
    rows.forEach(function (a) {
      var row = document.createElement('div'); row.className = 'entry-row';
      row.innerHTML = '<div class="entry-thumb ' + escapeHtml(a.gradient) + '"' + (a.cover_url ? ' style="background-image:url(\'' + escapeHtml(a.cover_url) + '\')"' : '') + '></div>' +
        '<div class="entry-info"><div class="entry-title">' + escapeHtml(a.title) + '</div><div class="entry-meta"><span class="badge ' + a.status + '">' + a.status + '</span> ' +
        (a.ref_code ? '<span class="entry-ref" title="Reference code — quote this to identify the entry">' + escapeHtml(a.ref_code) + '</span> · ' : '') +
        escapeHtml(a.category) + ' · ' + escapeHtml(a.published) + (a.featured == 1 ? ' · ★' : '') + '</div></div>' +
        '<div class="entry-ops"><button class="btn btn-outline btn-sm" data-edit="' + a.slug + '">Edit</button><button class="btn btn-outline btn-sm danger" data-del="' + a.slug + '">Delete</button></div>';
      box.appendChild(row);
    });
  }

  function loadList() {
    return api('list').then(function (r) {
      var box = $('#entryList');
      if (!r.data.ok) { box.innerHTML = '<p class="muted">Could not load entries.</p>'; return; }
      $('#cloudinaryNote').textContent = cloudinary ? 'Media uploads go to Cloudinary.' : 'Cloudinary not configured — uploads stored locally under /uploads.';
      entries = r.data.articles || [];
      renderList();
    });
  }
  $('#entryList').addEventListener('click', function (e) {
    var ed = e.target.closest('[data-edit]'), del = e.target.closest('[data-del]');
    if (ed) openEditor(ed.getAttribute('data-edit'));
    if (del) ask('Delete “' + del.getAttribute('data-del') + '”?', 'Delete post').then(function (ok) { if (ok) post('delete', { slug: del.getAttribute('data-del') }).then(function (r) { toast(r.data.ok ? 'Deleted' : 'Failed'); loadList(); }); });
  });
  $('#newBtn').addEventListener('click', function () { openEditor(null); });
  $('#backBtn').addEventListener('click', function () { show('entries'); loadList(); });

  /* ── WordPress import modal (browser-based migration — no SSH needed) ── */
  (function () {
    var modal = $('#wpModal');
    if (!modal) return;
    function openModal() { $('#wpResult').hidden = true; $('#wpResult').innerHTML = ''; $('#wpFile').value = ''; modal.hidden = false; }
    function closeModal() { modal.hidden = true; }
    $('#wpImportBtn').addEventListener('click', openModal);
    $('#wpClose').addEventListener('click', closeModal);
    modal.addEventListener('mousedown', function (e) { if (e.target === modal) closeModal(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !modal.hidden) closeModal(); });

    function run(dryRun) {
      var res = $('#wpResult');
      var file = $('#wpFile').files[0];
      if (!file) { res.hidden = false; res.className = 'wp-result err'; res.textContent = 'Choose your WordPress export .xml first.'; return; }
      var fd = new FormData();
      fd.append('wxr', file);
      fd.append('dry_run', dryRun ? '1' : '0');
      fd.append('status', $('#wpStatus').value);
      fd.append('include_pages', $('#wpPages').checked ? '1' : '0');
      var dry = $('#wpDryRun'), go = $('#wpRun');
      dry.disabled = go.disabled = true;
      res.hidden = false; res.className = 'wp-result'; res.textContent = 'Working…';
      api('diary_import_wp', { method: 'POST', body: fd }).then(function (r) {
        dry.disabled = go.disabled = false;
        var d = r.data || {};
        if (!d.ok) { res.className = 'wp-result err'; res.textContent = d.error || 'Import failed.'; return; }
        var posts = d.posts || [];
        var lead = (d.dry_run ? 'Preview — would import ' : 'Imported ') + d.imported + ' new, ' + d.updated + ' updated' + (d.skipped ? ' · ' + d.skipped + ' skipped' : '');
        var html = '<div class="wp-sum">' + lead + '</div><ul>';
        posts.slice(0, 200).forEach(function (p) {
          html += '<li>' + (p.action === 'new' ? 'NEW' : 'UPD') + ' · <b>' + escapeHtml(p.title) + '</b> <span>(' + p.status + ' · /diary/' + escapeHtml(p.slug) + ')</span></li>';
        });
        if (posts.length > 200) html += '<li>…and ' + (posts.length - 200) + ' more</li>';
        html += '</ul>';
        if ((d.categories || []).length) html += '<div class="wp-sum" style="margin-top:8px">Categories: ' + d.categories.map(escapeHtml).join(', ') + '</div>';
        res.innerHTML = html;
        if (!d.dry_run) { toast('Imported ' + (d.imported + d.updated) + ' post(s)'); loadList(); }
      }).catch(function () { dry.disabled = go.disabled = false; res.className = 'wp-result err'; res.textContent = 'Network error.'; });
    }
    $('#wpDryRun').addEventListener('click', function () { run(true); });
    $('#wpRun').addEventListener('click', function () { run(false); });
  })();

  /* ---- TinyMCE ---- */
  function getBody(id) { return (window.tinymce && tinymce.get(id)) ? tinymce.get(id).getContent() : ($('#' + id) ? $('#' + id).value : ''); }
  /* The editor is fetched the first time it is needed, never on page load. */
  var tinyLoading = null;
  function loadTiny() {
    if (window.tinymce) return Promise.resolve(true);
    if (tinyLoading) return tinyLoading;
    tinyLoading = new Promise(function (resolve) {
      var s = document.createElement('script');
      s.src = '/assets/vendor/tinymce/tinymce.min.js';
      s.onload = function () { resolve(!!window.tinymce); };
      s.onerror = function () { resolve(false); };
      document.head.appendChild(s);
    });
    return tinyLoading;
  }
  function initTiny(id, initial) {
    var ta0 = $('#' + id);
    if (!window.tinymce) {
      // Plain textarea at once; upgraded in place when the editor arrives.
      if (ta0) { ta0.value = initial || ''; ta0.style.minHeight = '420px'; }
      loadTiny().then(function (ok) { if (ok && ta0 && document.body.contains(ta0)) initTiny(id, ta0.value); });
      return;
    }
    if (tinymce.get(id)) tinymce.get(id).remove();
    var dark = document.documentElement.getAttribute('data-theme') === 'dark';
    tinymce.init({
      selector: '#' + id, height: 520, menubar: false, branding: false, promotion: false, license_key: 'gpl',
      skin: dark ? 'oxide-dark' : 'oxide', content_css: dark ? 'dark' : 'default',
      plugins: 'link lists image media table code autolink quickbars wordcount fullscreen',
      toolbar: 'undo redo | blocks | bold italic | bullist numlist | blockquote link image media embedBtn | removeformat code fullscreen',
      block_formats: 'Paragraph=p; Heading=h2; Subheading=h3',
      quickbars_selection_toolbar: 'bold italic | h2 h3 | quicklink blockquote',
      media_live_embeds: true,
      content_style: "body{font-family:'Source Sans 3',system-ui,sans-serif;font-size:17px;line-height:1.7;max-width:720px} h2{font-family:'Cormorant Garamond',Georgia,serif;font-size:30px} blockquote{border-left:3px solid #f3b416;padding-left:18px;color:#666}",
      setup: function (ed) {
        ed.ui.registry.addButton('embedBtn', {
          text: 'Embed', tooltip: 'Embed a video, post, map or audio',
          onAction: function () {
            var url = window.prompt('Paste a link to embed (YouTube, Vimeo, Spotify, X, Instagram, Maps, …):');
            if (url) ed.insertContent('<p>' + url.trim() + '</p>');
          }
        });
        ed.on('init', function () { if (initial != null) ed.setContent(initial); });
      },
      images_upload_handler: function (blobInfo) {
        return new Promise(function (resolve, reject) {
          var fd = new FormData(); fd.append('file', blobInfo.blob(), blobInfo.filename());
          api('upload', { method: 'POST', body: fd }).then(function (r) { r.data && r.data.ok ? resolve(r.data.url) : reject(r.data && r.data.error || 'Upload failed'); }).catch(function () { reject('Network error'); });
        });
      }
    });
  }
  function insertBody(html) {
    if (window.tinymce && tinymce.get('f_body')) tinymce.get('f_body').insertContent(html);
    else { var ta = document.getElementById('f_body'); if (ta) ta.value += '\n' + html; }
  }
  $('#embedBtn').addEventListener('click', function () {
    var url = window.prompt('Paste a link to embed (YouTube, Vimeo, Spotify, X, Instagram, Maps, …):');
    if (url) insertBody('<p>' + url.trim() + '</p>');
  });
  $('#qaBtn').addEventListener('click', function () {
    var q = window.prompt('Question:'); if (!q) return;
    var a = window.prompt('Answer:') || '';
    insertBody('<h3>' + q.trim() + '</h3><p>' + a.trim() + '</p>');
    if ($('#f_format').value === 'standard') $('#f_format').value = 'qa';
  });

  /* ---- Diary editor ---- */
  function openEditor(slug) {
    resetForm();
    Promise.all([api('articles'), api('categories'), api('diary_series')]).then(function (res) {
      $('#catList').innerHTML = (res[1].data.categories || []).map(function (c) { return '<option value="' + escapeHtml(c.name) + '">'; }).join('');
      if ($('#seriesList')) $('#seriesList').innerHTML = ((res[2] && res[2].data && res[2].data.series) || []).map(function (s) { return '<option value="' + escapeHtml(s.title) + '">'; }).join('');
      buildRelated(res[0].data.articles || [], slug, []);
      if (slug) api('get&slug=' + encodeURIComponent(slug)).then(function (r) { if (r.data.ok) { fillForm(r.data.article); buildRelated(res[0].data.articles || [], slug, r.data.article.related || []); } });
      else initTiny('f_body', '<p></p>');
    });
    show('editor');
  }
  function resetForm() {
    ['f_title', 'f_dek', 'f_slug', 'f_authors', 'f_read', 'f_series', 'f_series_part'].forEach(function (id) { var el = $('#' + id); if (el) el.value = ''; });
    $('#f_status').value = 'draft'; $('#f_category').value = ''; $('#f_gradient').value = 'g-gold';
    $('#f_format').value = 'standard';
    $('#f_featured').checked = false; $('#f_date').value = new Date().toISOString().slice(0, 10);
    setCover(''); setAudio(''); $('#previewLink').hidden = true;
    setRefCode('');
  }
  function fillForm(a) {
    $('#f_title').value = a.title || ''; $('#f_dek').value = a.dek || ''; $('#f_slug').value = a.slug || '';
    $('#f_authors').value = stripTags(a.authors_html || ''); $('#f_read').value = a.read_minutes || '';
    if ($('#f_series')) $('#f_series').value = a.series_title || '';
    if ($('#f_series_part')) $('#f_series_part').value = a.series_part || '';
    $('#f_status').value = a.status || 'draft'; $('#f_category').value = a.category || ''; $('#f_gradient').value = a.gradient || 'g-gold';
    $('#f_format').value = a.format || 'standard';
    $('#f_featured').checked = a.featured == 1; $('#f_date').value = (a.published_at || '').slice(0, 10);
    setCover(a.cover_url || ''); setAudio(a.audio_url || ''); initTiny('f_body', a.body_html || '<p></p>');
    setRefCode(a.ref_code || '');
    var pl = $('#previewLink'); pl.hidden = false; pl.href = '/diary/' + a.slug + '/';
  }

  // The reference code of the entry on screen. Sent back with the save so the
  // server updates THIS entry — which is what lets the slug be corrected without
  // leaving the old entry behind as a duplicate.
  var editingRef = '';
  function setRefCode(code) {
    editingRef = code || '';
    var box = $('#f_refWrap'), out = $('#f_ref');
    if (!box || !out) return;
    box.hidden = !editingRef;
    out.textContent = editingRef;
  }
  function buildRelated(all, currentSlug, selected) {
    var box = $('#relatedBox'); box.innerHTML = '';
    all.filter(function (a) { return a.slug !== currentSlug; }).forEach(function (a) {
      var lab = document.createElement('label'); lab.className = 'rel-item';
      lab.innerHTML = '<input type="checkbox" value="' + a.slug + '" ' + (selected.indexOf(a.slug) !== -1 ? 'checked' : '') + '> <span>' + escapeHtml(a.title) + '</span>';
      box.appendChild(lab);
    });
  }
  function selectedRelated() { return [].slice.call(document.querySelectorAll('#relatedBox input:checked')).map(function (i) { return i.value; }); }
  function setCover(url) {
    coverUrl = url || ''; $('#f_cover').value = coverUrl; var p = $('#coverPreview');
    if (coverUrl) { p.style.backgroundImage = 'url("' + coverUrl + '")'; p.classList.add('has'); p.innerHTML = ''; $('#coverClear').hidden = false; }
    else { p.style.backgroundImage = ''; p.classList.remove('has'); p.innerHTML = '<span>No cover yet</span>'; $('#coverClear').hidden = true; }
  }
  $('#coverBtn').addEventListener('click', function () { $('#coverFile').click(); });
  $('#coverClear').addEventListener('click', function () { setCover(''); });
  $('#coverFile').addEventListener('change', function () {
    if (!this.files[0]) return; toast('Uploading…');
    uploadFile(this.files[0]).then(function (r) { r.data && r.data.ok ? (setCover(r.data.url), toast('Cover uploaded')) : toast((r.data && r.data.error) || 'Upload failed'); });
    this.value = '';
  });
  function setAudio(url) {
    audioUrl = (url || '').trim();
    var inp = $('#f_audio'); if (inp && inp.value !== audioUrl) inp.value = audioUrl;
    var p = $('#audioPreview');
    if (audioUrl) { p.innerHTML = '<audio controls preload="none" src="' + escapeHtml(audioUrl) + '"></audio>'; p.classList.add('has'); $('#audioClear').hidden = false; }
    else { p.innerHTML = '<span>No audio yet</span>'; p.classList.remove('has'); $('#audioClear').hidden = true; }
  }
  $('#audioBtn').addEventListener('click', function () { $('#audioFile').click(); });
  $('#audioClear').addEventListener('click', function () { setAudio(''); });
  $('#f_audio').addEventListener('input', function () { setAudio(this.value); });
  $('#audioFile').addEventListener('change', function () {
    if (!this.files[0]) return; toast('Uploading audio…');
    uploadFile(this.files[0]).then(function (r) { r.data && r.data.ok ? (setAudio(r.data.url), toast('Audio uploaded')) : toast((r.data && r.data.error) || 'Upload failed'); });
    this.value = '';
  });
  function collect(status) {
    return { ref_code: editingRef, slug: $('#f_slug').value.trim(), title: $('#f_title').value.trim(), dek: $('#f_dek').value.trim(),
      category: $('#f_category').value.trim() || 'Dispatch', authors_html: $('#f_authors').value.trim() || 'The Afrovanguard Team',
      series: ($('#f_series') ? $('#f_series').value.trim() : ''), series_part: ($('#f_series_part') ? $('#f_series_part').value : ''),
      published_at: $('#f_date').value, read_minutes: $('#f_read').value, gradient: $('#f_gradient').value,
      cover_url: coverUrl, audio_url: ($('#f_audio').value || '').trim(), body_html: getBody('f_body'), featured: $('#f_featured').checked, status: status, format: $('#f_format').value, related: selectedRelated() };
  }
  function saveDiary(status) {
    if (!$('#f_title').value.trim()) { toast('A title is required'); return; }
    post('save', collect(status)).then(function (r) {
      if (!r.data.ok) { toast(r.data.error || 'Save failed'); return; }
      $('#f_slug').value = r.data.slug; var pl = $('#previewLink'); pl.hidden = false; pl.href = r.data.url; $('#f_status').value = status;
      setRefCode(r.data.ref_code || editingRef);
      toast(status === 'published' ? 'Published ✓' : 'Draft saved ✓');
    }).catch(function () { toast('Network error'); });
  }
  $('#saveDraftBtn').addEventListener('click', function () { saveDiary('draft'); });
  $('#publishBtn').addEventListener('click', function () { saveDiary('published'); });

  /* ---- Academy ---- */
  /* The Academy list: found and filtered in the page; thumbnails, never full covers. */
  var acRows = [];
  function loadCourses() {
    return api('ac_list').then(function (r) {
      var box = $('#courseList');
      if (!r.data.ok) { box.innerHTML = '<p class="muted">Could not load programmes.</p>'; return; }
      acRows = r.data.courses || [];
      drawCourses();
    });
  }
  function drawCourses() {
    var box = $('#courseList'); box.innerHTML = '';
    var q = (($('#acFind') || {}).value || '').trim().toLowerCase(), show = ($('#acShow') || {}).value || '';
    var rows = acRows.filter(function (c) {
      if (show && (c.status === 'published' ? 'published' : 'draft') !== show) return false;
      return !q || [c.title, c.slug, c.category].join(' ').toLowerCase().indexOf(q) > -1;
    });
    if ($('#acCount')) $('#acCount').textContent = rows.length === acRows.length ? acRows.length + ' programmes' : rows.length + ' of ' + acRows.length;
    if (!rows.length) { box.innerHTML = '<p class="muted">' + (acRows.length ? 'No programme matches.' : 'No programmes yet.') + '</p>'; return; }
    rows.forEach(function (c) {
      var row = document.createElement('div'); row.className = 'entry-row';
      row.innerHTML = '<div class="entry-thumb ' + escapeHtml(c.gradient) + '">' + (c.cover_url ? '<img src="' + escapeHtml(c.cover_thumb || c.cover_url) + '" alt="" loading="lazy" decoding="async" style="width:100%;height:100%;object-fit:cover;border-radius:inherit">' : '') + '</div>' +
        '<div class="entry-info"><div class="entry-title">' + escapeHtml(c.title) + '</div><div class="entry-meta"><span class="badge ' + escapeHtml(c.status) + '">' + escapeHtml(c.status) + '</span> ' +
        escapeHtml(c.category) + ' · ' + escapeHtml(c.level) + ' · ' + (+c.items || 0) + ' items · ' + (+c.learners || 0) + ' learners' + (c.featured == 1 ? ' · ★' : '') + (c.has_lead === false ? ' · <strong style="color:#8a1c12">No lead: nobody can grade this course</strong>' : '') + '</div></div>' +
        '<div class="entry-ops"><button class="btn btn-primary btn-sm" data-ccur="' + escapeHtml(c.slug) + '">Build</button><button class="btn btn-outline btn-sm" data-cedit="' + escapeHtml(c.slug) + '">Edit</button><button class="btn btn-outline btn-sm danger" data-cdel="' + escapeHtml(c.slug) + '">Delete</button></div>';
      box.appendChild(row);
    });
  }
  if ($('#acFind')) { $('#acFind').addEventListener('input', drawCourses); $('#acShow').addEventListener('change', drawCourses); }
  $('#courseList').addEventListener('click', function (e) {
    var ed = e.target.closest('[data-cedit]'), del = e.target.closest('[data-cdel]'), cur = e.target.closest('[data-ccur]');
    if (ed) openCourse(ed.getAttribute('data-cedit'));
    if (cur) openCurriculum(cur.getAttribute('data-ccur'));
    if (del) ask('Delete “' + del.getAttribute('data-cdel') + '”?', 'Delete course').then(function (ok) { if (ok) post('ac_delete', { slug: del.getAttribute('data-cdel') }).then(function (r) { toast(r.data.ok ? 'Deleted' : 'Failed'); loadCourses(); }); });
  });

  /* ---- Curriculum manager ---- */
  var curSlug = '', curLessonModule = 0, curLessonId = 0;
  /* One curriculum editor: the Academy Studio's (reorder, item kinds, grading,
     media). The console's own copy had none of that, and saving from it wiped
     what it did not know about. */
  function openCurriculum(slug) { location.href = '/academy/studio/#curriculum=' + encodeURIComponent(slug); }
  $('#curBackBtn').addEventListener('click', function () { show('academy'); loadCourses(); });
  function loadCurriculum() {
    return api('ac_curriculum&slug=' + encodeURIComponent(curSlug)).then(function (r) {
      if (!r.data.ok) { toast('Could not load'); return; }
      $('#curTitle').textContent = r.data.course.title + ' — curriculum';
      var box = $('#moduleList'); box.innerHTML = '';
      if (!r.data.modules.length) { box.innerHTML = emptyHtml('No modules yet.', 'Add your first module to start building the curriculum.'); }
      r.data.modules.forEach(function (m) {
        var lessons = m.lessons.map(function (l) {
          return '<div class="entry-row" style="padding:10px 14px"><div class="entry-info"><div class="entry-title" style="font-size:15px">' + escapeHtml(l.title) +
            (l.is_preview == 1 ? ' <span class="badge published">preview</span>' : '') + '</div><div class="entry-meta">' + (l.duration_min || 0) + ' min</div></div>' +
            '<div class="entry-ops"><button class="btn btn-outline btn-sm" data-ledit="' + l.id + '">Edit</button><button class="btn btn-outline btn-sm danger" data-ldel="' + l.id + '">Delete</button></div></div>';
        }).join('');
        var el = document.createElement('div'); el.className = 'side-card'; el.style.marginBottom = '16px';
        el.innerHTML = '<div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:12px">' +
          '<h3 style="margin:0">' + escapeHtml(m.title) + '</h3><div style="display:flex;gap:6px">' +
          '<button class="btn btn-outline btn-sm" data-mren="' + m.id + '" data-mt="' + escapeHtml(m.title) + '">Rename</button>' +
          '<button class="btn btn-outline btn-sm" data-ladd="' + m.id + '">+ Lesson</button>' +
          '<button class="btn btn-outline btn-sm danger" data-mdel="' + m.id + '">Delete</button></div></div>' +
          (lessons || '<p class="muted" style="margin:0">No lessons yet.</p>');
        box.appendChild(el);
      });
    });
  }
  $('#addModuleBtn').addEventListener('click', function () {
    var t = prompt('Module title:'); if (!t) return;
    post('mod_save', { course: curSlug, title: t.trim() }).then(function () { loadCurriculum(); });
  });
  $('#moduleList').addEventListener('click', function (e) {
    var ren = e.target.closest('[data-mren]'), del = e.target.closest('[data-mdel]'), ladd = e.target.closest('[data-ladd]'), led = e.target.closest('[data-ledit]'), ldel = e.target.closest('[data-ldel]');
    if (ren) { var t = prompt('Rename module:', ren.getAttribute('data-mt')); if (t) post('mod_save', { id: +ren.getAttribute('data-mren'), title: t.trim() }).then(loadCurriculum); }
    if (del) ask('Delete this module and its lessons?', 'Delete module').then(function (ok) { if (ok) post('mod_delete', { id: +del.getAttribute('data-mdel') }).then(loadCurriculum); });
    if (ladd) openLesson(+ladd.getAttribute('data-ladd'), 0);
    if (led) openLesson(0, +led.getAttribute('data-ledit'));
    if (ldel) ask('Delete this lesson?', 'Delete lesson').then(function (ok) { if (ok) post('lesson_delete', { id: +ldel.getAttribute('data-ldel') }).then(loadCurriculum); });
  });
  /* quiz builder */
  function quizQuestionEl(q) {
    q = q || { q: '', options: ['', ''], answer: 0 };
    var wrap = document.createElement('div'); wrap.className = 'qz-q'; wrap.style.cssText = 'border:1px solid var(--divider);border-radius:8px;padding:14px;margin-bottom:12px';
    var opts = q.options.map(function (o, i) {
      return '<label style="display:flex;align-items:center;gap:8px;margin-bottom:6px"><input type="radio" name="ans_PLACEHOLDER" ' + (i === q.answer ? 'checked' : '') + '> ' +
        '<input type="text" class="qz-opt" value="' + escapeHtml(o) + '" placeholder="Option ' + (i + 1) + '" style="flex:1;padding:8px;border:1px solid var(--divider);border-radius:6px;background:var(--bg);color:var(--ink)">' +
        '<button type="button" class="btn btn-outline btn-sm qz-rmopt">✕</button></label>';
    }).join('');
    wrap.innerHTML = '<input type="text" class="qz-prompt" value="' + escapeHtml(q.q) + '" placeholder="Question" style="width:100%;padding:9px;border:1px solid var(--divider);border-radius:6px;background:var(--bg);color:var(--ink);font-weight:600;margin-bottom:10px">' +
      '<div class="qz-opts">' + opts + '</div>' +
      '<div style="display:flex;gap:8px;margin-top:6px"><button type="button" class="btn btn-outline btn-sm qz-addopt">+ Option</button>' +
      '<button type="button" class="btn btn-outline btn-sm danger qz-rmq">Remove question</button><span class="muted" style="font-size:12px;align-self:center">• radio = correct answer</span></div>';
    // unique radio name
    var rn = 'ans_' + Math.random().toString(36).slice(2);
    wrap.querySelectorAll('input[type=radio]').forEach(function (r) { r.name = rn; });
    return wrap;
  }
  $('#qz_add').addEventListener('click', function () { $('#qz_questions').appendChild(quizQuestionEl()); });
  $('#qz_questions').addEventListener('click', function (e) {
    var q = e.target.closest('.qz-q');
    if (e.target.classList.contains('qz-rmq')) { q.remove(); return; }
    if (e.target.classList.contains('qz-addopt')) {
      var rn = q.querySelector('input[type=radio]').name;
      var lab = document.createElement('label'); lab.style.cssText = 'display:flex;align-items:center;gap:8px;margin-bottom:6px';
      lab.innerHTML = '<input type="radio" name="' + rn + '"> <input type="text" class="qz-opt" placeholder="Option" style="flex:1;padding:8px;border:1px solid var(--divider);border-radius:6px;background:var(--bg);color:var(--ink)"><button type="button" class="btn btn-outline btn-sm qz-rmopt">✕</button>';
      q.querySelector('.qz-opts').appendChild(lab);
    }
    if (e.target.classList.contains('qz-rmopt')) { var l = e.target.closest('label'); if (q.querySelectorAll('.qz-opt').length > 2) l.remove(); }
  });
  function loadQuiz(quizJson) {
    $('#qz_questions').innerHTML = ''; $('#qz_pass').value = 70;
    if (!quizJson) return;
    try { var qz = JSON.parse(quizJson); $('#qz_pass').value = qz.pass || 70; (qz.questions || []).forEach(function (q) { $('#qz_questions').appendChild(quizQuestionEl(q)); }); } catch (e) {}
  }
  function collectQuiz() {
    var qs = [];
    $('#qz_questions').querySelectorAll('.qz-q').forEach(function (q) {
      var prompt = q.querySelector('.qz-prompt').value.trim();
      var opts = [].slice.call(q.querySelectorAll('.qz-opt')).map(function (i) { return i.value.trim(); }).filter(Boolean);
      var radios = [].slice.call(q.querySelectorAll('input[type=radio]'));
      var ans = radios.findIndex(function (r) { return r.checked; }); if (ans < 0) ans = 0;
      if (prompt && opts.length >= 2) qs.push({ q: prompt, options: opts, answer: ans });
    });
    return qs.length ? { pass: parseInt($('#qz_pass').value, 10) || 70, questions: qs } : null;
  }

  function openLesson(moduleId, lessonId) {
    curLessonModule = moduleId; curLessonId = lessonId;
    ['le_title', 'le_slug', 'le_video'].forEach(function (id) { $('#' + id).value = ''; });
    $('#le_duration').value = '0'; $('#le_preview').checked = false; loadQuiz(null);
    show('lessonEditor');
    if (lessonId) api('lesson_get&id=' + lessonId).then(function (r) {
      if (!r.data.ok) return; var l = r.data.lesson; curLessonModule = +l.module_id;
      $('#le_title').value = l.title || ''; $('#le_slug').value = l.slug || ''; $('#le_video').value = l.video_url || '';
      $('#le_duration').value = l.duration_min || 0; $('#le_preview').checked = l.is_preview == 1;
      loadQuiz(l.quiz_json); initTiny('le_body', l.body_html || '<p></p>');
    });
    else initTiny('le_body', '<p></p>');
  }
  $('#lesBackBtn').addEventListener('click', function () { show('curriculum'); loadCurriculum(); });
  $('#lesSaveBtn').addEventListener('click', function () {
    if (!$('#le_title').value.trim()) { toast('A title is required'); return; }
    post('lesson_save', {
      id: curLessonId, module_id: curLessonModule, title: $('#le_title').value.trim(), slug: $('#le_slug').value.trim(),
      body_html: getBody('le_body'), video_url: $('#le_video').value.trim(), duration_min: $('#le_duration').value, is_preview: $('#le_preview').checked,
      quiz: collectQuiz()
    }).then(function (r) {
      if (!r.data.ok) { toast(r.data.error || 'Save failed'); return; }
      curLessonId = r.data.id; toast('Lesson saved ✓');
      loadCurriculum();      // a new lesson should appear without going back first
    });
  });
  $('#newCourseBtn').addEventListener('click', function () { openCourse(null); });
  $('#acBackBtn').addEventListener('click', function () { show('academy'); loadCourses(); });
  function setCCover(url) {
    cCoverUrl = url || ''; $('#c_cover').value = cCoverUrl; var p = $('#cCoverPreview');
    if (cCoverUrl) { p.style.backgroundImage = 'url("' + cCoverUrl + '")'; p.classList.add('has'); p.innerHTML = ''; $('#cCoverClear').hidden = false; }
    else { p.style.backgroundImage = ''; p.classList.remove('has'); p.innerHTML = '<span>No cover yet</span>'; $('#cCoverClear').hidden = true; }
  }
  $('#cCoverBtn').addEventListener('click', function () { $('#cCoverFile').click(); });
  $('#cCoverClear').addEventListener('click', function () { setCCover(''); });
  $('#cCoverFile').addEventListener('change', function () {
    if (!this.files[0]) return; toast('Uploading…');
    uploadFile(this.files[0]).then(function (r) { r.data && r.data.ok ? (setCCover(r.data.url), toast('Cover uploaded')) : toast((r.data && r.data.error) || 'Upload failed'); });
    this.value = '';
  });
  // The slug the course editor was opened with. The server resolves edit-vs-create
  // from this, NOT from the slug field — otherwise correcting the slug of an
  // existing course would look like a brand new one. Empty means "new course".
  var editingCourse = '';

  function openCourse(slug) {
    editingCourse = slug || '';
    ['c_title', 'c_summary', 'c_slug', 'c_category', 'c_level', 'c_duration', 'c_price', 'c_location', 'c_cta', 'c_outcomes'].forEach(function (id) { $('#' + id).value = ''; });
    $('#c_status').value = 'draft'; $('#c_format').value = 'In-person'; $('#c_gradient').value = 'g-gold'; $('#c_featured').checked = false; $('#c_sort').value = '0';
    $('#c_access').value = 'open'; $('#c_price_ngn').value = '0'; if ($('#c_pass_code')) $('#c_pass_code').value = '';
    renderGrants([]); syncAccess(); loadCourseTeam('');
    setCCover(''); $('#acPreviewLink').hidden = true;
    if (slug) api('ac_get&slug=' + encodeURIComponent(slug)).then(function (r) { if (r.data.ok) fillCourse(r.data.course); });
    else initTiny('c_body', '<p></p>');
    show('courseEditor');
  }
  function fillCourse(c) {
    $('#c_title').value = c.title || ''; $('#c_summary').value = c.summary || ''; $('#c_slug').value = c.slug || '';
    $('#c_category').value = c.category || ''; $('#c_level').value = c.level || ''; $('#c_format').value = c.format || 'In-person';
    $('#c_duration').value = c.duration || ''; $('#c_price').value = c.price || ''; $('#c_location').value = c.location || '';
    $('#c_cta').value = c.cta_url || ''; $('#c_outcomes').value = c.outcomes || ''; $('#c_gradient').value = c.gradient || 'g-gold';
    $('#c_status').value = c.status || 'draft'; $('#c_featured').checked = c.featured == 1; $('#c_sort').value = c.sort || 0;
    $('#c_access').value = c.access_type || 'open'; $('#c_price_ngn').value = c.price_ngn || 0;
    if ($('#c_pass_code')) $('#c_pass_code').value = c.pass_code || '';
    syncAccess(); loadCourseTeam(c.slug);
    setCCover(c.cover_url || ''); initTiny('c_body', c.body_html || '<p></p>');
    var pl = $('#acPreviewLink'); pl.hidden = false; pl.href = '/academy/' + c.slug + '/';
    loadGrants();
  }
  function syncAccess() {
    var access = $('#c_access').value;
    var w = $('#c_price_ngn_wrap'); if (w) w.hidden = access !== 'paid';
    var pw = $('#c_pass_wrap'); if (pw) pw.hidden = access !== 'restricted';
    var gw = $('#c_access_grants_wrap'); if (gw) gw.hidden = access !== 'restricted';
    if (access === 'restricted') loadGrants();
  }
  if ($('#c_access')) { $('#c_access').addEventListener('change', syncAccess); syncAccess(); }
  /* ---- Restricted-course access grants ---- */
  function renderGrants(grants) {
    var ul = $('#c_grant_list'); if (!ul) return;
    if (!grants || !grants.length) { ul.innerHTML = '<li class="muted" style="font-size:12px">No members added yet.</li>'; return; }
    ul.innerHTML = grants.map(function (g) {
      return '<li style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:5px 8px;background:var(--surface-2,#f6f6f4);border-radius:8px">' +
        '<span style="min-width:0"><strong style="font-size:13px">' + escapeHtml(g.name || g.email) + '</strong>' +
        '<span class="muted" style="display:block;font-size:11px;overflow:hidden;text-overflow:ellipsis">' + escapeHtml(g.email) + '</span></span>' +
        '<button type="button" class="btn btn-outline btn-sm" data-revoke="' + g.id + '">Remove</button></li>';
    }).join('');
  }
  /* ── Teaching team (ac_team_*: admins only; editors never see it) ── */
  var teamSlug = '';
  function teamMsg(text, bad) { var m = $('#c_team_msg'); if (!m) return; m.textContent = text || ''; m.setAttribute('role', bad ? 'alert' : 'status'); m.style.color = bad ? '#8a1c12' : ''; }
  function renderCourseTeam(d) {
    var wrap = $('#c_team_wrap'); if (!wrap) return;
    var ul = $('#c_team_list'), sel = $('#c_team_role');
    $('#c_team_nolead').hidden = !!d.has_lead;
    var labels = d.labels || {}, help = d.help || {};
    sel.innerHTML = (d.roles || []).map(function (r) {
      return '<option value="' + escapeHtml(r) + '"' + (r === d.default_role ? ' selected' : '') + ' title="' + escapeHtml(help[r] || '') + '">' + escapeHtml(labels[r] || r) + '</option>';
    }).join('');
    var rows = (d.team || []).map(function (m) {
      return '<li style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:5px 8px;background:var(--surface-2,#f6f6f4);border-radius:8px">' +
        '<span style="min-width:0"><strong style="font-size:13px">' + escapeHtml(m.name || m.email) + '</strong>' +
        '<span class="muted" style="display:block;font-size:11px;overflow:hidden;text-overflow:ellipsis">' + escapeHtml(m.email) + '</span></span>' +
        '<span style="display:flex;gap:4px;align-items:center"><select data-team-role="' + m.user_id + '" aria-label="Role for ' + escapeHtml(m.name || m.email) + '">' +
        (d.roles || []).map(function (r) { return '<option value="' + escapeHtml(r) + '"' + (r === m.role ? ' selected' : '') + '>' + escapeHtml(labels[r] || r) + '</option>'; }).join('') +
        '</select><button type="button" class="btn btn-outline btn-sm" data-team-remove="' + m.user_id + '">Remove</button></span></li>';
    });
    (d.invites || []).forEach(function (i) {
      rows.push('<li style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:5px 8px;border:1px dashed var(--line,#ddd);border-radius:8px">' +
        '<span style="min-width:0"><strong style="font-size:13px">' + escapeHtml(i.email) + '</strong>' +
        '<span class="muted" style="display:block;font-size:11px">' + escapeHtml(i.label) + ' · ' + (i.expired ? 'invitation expired' : 'invited, not yet accepted') + '</span></span>' +
        '<span style="display:flex;gap:4px"><button type="button" class="btn btn-outline btn-sm" data-invite-resend="' + i.id + '">Resend</button>' +
        '<button type="button" class="btn btn-outline btn-sm" data-invite-revoke="' + i.id + '">Revoke</button></span></li>');
    });
    ul.innerHTML = rows.length ? rows.join('') : '<li class="muted" style="font-size:12px">Nobody on the team yet.</li>';
  }
  function loadCourseTeam(slug) {
    var wrap = $('#c_team_wrap'); if (!wrap) return;
    teamSlug = slug || ''; teamMsg('');
    if (!teamSlug) { wrap.hidden = false; renderCourseTeam({ team: [], invites: [], has_lead: true, roles: [] }); teamMsg('Save the course first, then add its team.'); return; }
    api('ac_team&slug=' + encodeURIComponent(teamSlug)).then(function (r) {
      if (!r.data || !r.data.ok) { wrap.hidden = true; return; }   // an editor: the server refuses, so the panel goes
      wrap.hidden = false; renderCourseTeam(r.data);
    }).catch(function () { wrap.hidden = true; });
  }
  function teamPost(action, payload) {
    payload.slug = teamSlug;
    return post(action, payload).then(function (r) {
      var d = r.data || {};
      if (d.team) renderCourseTeam(d);
      teamMsg(d.ok ? (d.message || 'Saved.') : (d.error || 'Not changed.'), !d.ok);
      return d;
    }).catch(function () { teamMsg('Network error.', true); });
  }
  if ($('#c_team_wrap')) {
    $('#c_team_add').addEventListener('click', function () {
      var email = $('#c_team_email').value.trim();
      if (!teamSlug) { teamMsg('Save the course first, then add its team.', true); return; }
      if (!email) { teamMsg('Enter their email address.', true); return; }
      teamPost('ac_team_add', { email: email, role: $('#c_team_role').value }).then(function (d) { if (d && d.ok) $('#c_team_email').value = ''; });
    });
    // Enter in the email box adds the person; it must not save the course around it.
    $('#c_team_email').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); $('#c_team_add').click(); } });
    $('#c_team_list').addEventListener('change', function (e) {
      var s = e.target.closest('[data-team-role]'); if (!s) return;
      teamPost('ac_team_role', { user_id: +s.getAttribute('data-team-role'), role: s.value });
    });
    $('#c_team_list').addEventListener('click', function (e) {
      var b = e.target.closest('[data-team-remove],[data-invite-resend],[data-invite-revoke]'); if (!b) return;
      if (b.hasAttribute('data-team-remove')) teamPost('ac_team_remove', { user_id: +b.getAttribute('data-team-remove') });
      else if (b.hasAttribute('data-invite-resend')) teamPost('ac_team_invite_resend', { invite_id: +b.getAttribute('data-invite-resend') });
      else teamPost('ac_team_invite_revoke', { invite_id: +b.getAttribute('data-invite-revoke') });
    });
  }
  function loadGrants() {
    if ($('#c_access').value !== 'restricted') return;
    var slug = $('#c_slug').value.trim();
    if (!slug) { renderGrants([]); return; }
    api('ac_grants&slug=' + encodeURIComponent(slug)).then(function (r) { if (r.data && r.data.ok) renderGrants(r.data.grants); });
  }
  if ($('#c_grant_btn')) {
    $('#c_grant_btn').addEventListener('click', function () {
      var slug = $('#c_slug').value.trim();
      if (!slug) { toast('Save the course first, then add members.'); return; }
      var email = $('#c_grant_email').value.trim();
      if (!email) { toast('Enter a member email.'); return; }
      post('ac_grant', { slug: slug, email: email }).then(function (r) {
        if (!r.data.ok) { toast(r.data.error || 'Could not grant access.'); return; }
        $('#c_grant_email').value = ''; renderGrants(r.data.grants); toast('Access granted ✓');
      }).catch(function () { toast('Network error'); });
    });
  }
  if ($('#c_grant_list')) {
    $('#c_grant_list').addEventListener('click', function (e) {
      var b = e.target.closest('[data-revoke]'); if (!b) return;
      var slug = $('#c_slug').value.trim();
      post('ac_revoke', { slug: slug, user_id: parseInt(b.getAttribute('data-revoke'), 10) }).then(function (r) {
        if (r.data.ok) renderGrants(r.data.grants);
      });
    });
  }
  function collectCourse(status) {
    return { editing: editingCourse, slug: $('#c_slug').value.trim(), title: $('#c_title').value.trim(), summary: $('#c_summary').value.trim(),
      body_html: getBody('c_body'), outcomes: $('#c_outcomes').value.trim(), category: $('#c_category').value.trim() || 'Programme',
      level: $('#c_level').value.trim() || 'All levels', format: $('#c_format').value, duration: $('#c_duration').value.trim(),
      price: $('#c_price').value.trim() || 'Free', location: $('#c_location').value.trim() || 'Alimosho, Lagos',
      cta_url: $('#c_cta').value.trim(), gradient: $('#c_gradient').value, cover_url: cCoverUrl,
      access_type: $('#c_access').value, price_ngn: parseInt($('#c_price_ngn').value, 10) || 0,
      pass_code: $('#c_pass_code') ? $('#c_pass_code').value.trim() : '',
      featured: $('#c_featured').checked, status: status, sort: $('#c_sort').value };
  }
  function saveCourse(status) {
    if (!$('#c_title').value.trim()) { toast('A title is required'); return; }
    post('ac_save', collectCourse(status)).then(function (r) {
      if (!r.data.ok) { toast(r.data.error || 'Save failed'); return; }
      // The course now exists under this slug, so the next save is an edit of it.
      editingCourse = r.data.slug;
      $('#c_slug').value = r.data.slug; var pl = $('#acPreviewLink'); pl.hidden = false; pl.href = r.data.url; $('#c_status').value = status;
      toast(r.data.notice || (status === 'published' ? 'Published ✓' : 'Draft saved ✓'));
      loadCourses();          // so the catalogue reflects it without a page reload
    }).catch(function () { toast('Network error'); });
  }
  $('#acSaveDraftBtn').addEventListener('click', function () { saveCourse('draft'); });
  $('#acPublishBtn').addEventListener('click', function () { saveCourse('published'); });

  /* ---- Inbox ---- */
  function loadInbox() {
    var box = $('#inboxList'); box.innerHTML = '';
    Promise.all([api('enrollments'), api('subscribers')]).then(function (res) {
      var en = res[0].data, su = res[1].data;
      var h = '<h2 style="font-family:var(--font-heading);font-size:26px;margin:8px 0 14px">Applications</h2>';
      if (en.ok && en.enrollments.length) {
        en.enrollments.forEach(function (m) {
          h += '<div class="inbox-row"><div><strong>' + escapeHtml(m.name) + '</strong> · <a href="mailto:' + escapeHtml(m.email) + '">' + escapeHtml(m.email) + '</a>' +
            (m.phone ? ' · ' + escapeHtml(m.phone) : '') + '<div class="inbox-meta">' + escapeHtml(m.course_slug || '') + ' · ' + escapeHtml(m.created_at) + '</div>' +
            (m.note ? '<p class="inbox-note">' + escapeHtml(m.note) + '</p>' : '') + '</div></div>';
        });
      } else { h += emptyHtml('No applications yet.'); }
      h += '<h2 style="font-family:var(--font-heading);font-size:26px;margin:32px 0 14px">Newsletter subscribers (' + (su.ok ? su.count : 0) + ')</h2>';
      if (su.ok && su.subscribers.length) {
        h += '<div class="inbox-row" style="display:block">';
        su.subscribers.forEach(function (s) { h += '<div style="display:flex;justify-content:space-between;gap:12px;padding:6px 0;border-bottom:1px dashed var(--divider)"><a href="mailto:' + escapeHtml(s.email) + '">' + escapeHtml(s.email) + '</a><span class="inbox-meta">' + escapeHtml(s.source) + ' · ' + escapeHtml(s.created_at) + '</span></div>'; });
        h += '</div>';
      } else { h += emptyHtml('No subscribers yet.'); }
      box.innerHTML = h;
    });
  }

  /* ---- People / Team ---- */
  var TIER_LABEL = { management: 'Management', director: 'Director', patron: 'Patron', ngv: 'NextGen Vanguard', volunteer: 'Volunteer' };
  var pPhoto = '';
  function setPPhoto(u) {
    pPhoto = u || ''; $('#p_photo').value = pPhoto;
    var pv = $('#pPhotoPreview');
    pv.innerHTML = pPhoto ? '<img src="' + escapeHtml(pPhoto) + '" alt="" style="width:100%;height:100%;object-fit:cover;border-radius:inherit" />' : '<span>No photo yet</span>';
    $('#pPhotoClear').hidden = !pPhoto;
  }
  /* The directory: find by name, role, office or group; filter by what needs doing. */
  var pplRows = [], pplFilter = 'all';
  var PF = {
    all: function () { return true; },
    shown: function (m) { return m.active && m.held == null && !m.opted_out && m.listed !== false; },
    hidden: function (m) { return !(m.active && m.held == null && !m.opted_out); },
    nophoto: function (m) { return !m.photo; },
    nobio: function (m) { return !(m.bio || '').trim(); },
    unlinked: function (m) { return !m.linked; },
    face: function (m) { return !!m.face; }
  };
  function initials(n) { return String(n || '?').trim().split(/\s+/).slice(0, 2).map(function (w) { return w.charAt(0).toUpperCase(); }).join(''); }
  function renderTeam() {
    var box = $('#peopleList'), q = ($('#pplQ').value || '').trim().toLowerCase();
    Object.keys(PF).forEach(function (k) { var b = document.querySelector('[data-pc="' + k + '"]'); if (b) b.textContent = pplRows.filter(PF[k]).length; });
    var rows = pplRows.filter(PF[pplFilter]).filter(function (m) {
      return !q || [m.name, m.role, m.placement, m.grp, m.location].join(' ').toLowerCase().indexOf(q) >= 0;
    });
    $('#pplCount').textContent = rows.length === pplRows.length ? pplRows.length + ' people' : rows.length + ' of ' + pplRows.length + ' people';
    if (!rows.length) { box.innerHTML = emptyHtml(q ? 'Nobody matches “' + q + '”.' : 'Nobody here.', q ? 'Try part of a name, a role or an office.' : 'Choose another filter.'); return; }
    box.innerHTML = rows.map(function (m) {
      var state = m.opted_out ? ' <span class="badge draft" title="They took themselves off the People page; only they can come back">Left by choice</span>'
        : m.held != null ? ' <span class="badge draft" title="' + escapeHtml('Hidden by the Studio: ' + m.held) + '">Hidden</span>'
        : (m.active ? (m.listed === false ? ' <span class="badge draft" title="Active, but not on the public page: an auto-added account with no opt-in, or a system account">Not public</span>' : '') : ' <span class="badge draft">Hidden</span>');
      var gaps = [!m.photo ? 'no photo' : '', !(m.bio || '').trim() ? 'no bio' : ''].filter(Boolean);
      return '<div class="entry-row ppl-row" data-id="' + m.id + '" tabindex="0" role="button" aria-label="Edit ' + escapeHtml(m.name) + '">' +
        (m.photo ? '<img class="ppl-av" src="' + escapeHtml(m.photo) + '" alt="" loading="lazy" />' : '<span class="ppl-av ppl-av--ini" aria-hidden="true">' + escapeHtml(initials(m.name)) + '</span>') +
        '<div class="entry-info"><div class="entry-title">' + escapeHtml(m.name) +
        (m.featured ? ' <span class="badge published">Spotlight</span>' : '') + state +
        (m.face ? ' <span class="badge published" title="Suggested in project group photos">Recognised in photos</span>' : '') +
        (!m.linked ? ' <span class="badge draft" title="' + (m.has_email ? 'No member account uses this profile\'s email' : 'No email on this profile') + '">Not linked</span>' : '') + '</div>' +
        '<div class="entry-meta">' + escapeHtml(m.placement || TIER_LABEL[m.tier] || m.tier) +
        (m.role ? ' · ' + escapeHtml(m.role) : '') + (m.birthday ? ' · 🎂 ' + escapeHtml(m.birthday) : '') +
        (gaps.length ? ' · <span class="ppl-gap">' + escapeHtml(gaps.join(', ')) + '</span>' : '') +
        '</div></div>' +
        '<div class="entry-ops">' +
        (!m.photo && m.card_photo ? '<button class="btn btn-primary btn-sm" data-card-photo="' + m.id + '">Use card photo</button>' : '') +
        (!m.photo ? '<button class="btn ' + (m.card_photo ? 'btn-outline' : 'btn-primary') + ' btn-sm" data-add-photo="' + m.id + '">Add photo</button>' : '') +
        (!m.linked ? '<button class="btn btn-outline btn-sm" data-link-acct="' + m.id + '">Link account</button>' : '') +
        '<button class="btn btn-outline btn-sm" data-edit="' + m.id + '">Edit ' + escapeHtml(String(m.name).split(' ')[0]) + '</button></div></div>';
    }).join('');
  }
  function loadTeam() {
    var box = $('#peopleList'); box.innerHTML = '<p class="muted">Loading…</p>';
    api('team_list').then(function (r) {
      if (!r.data || !r.data.ok) { box.innerHTML = '<p class="muted">Could not load people. <button type="button" class="btn btn-outline btn-sm" data-pretry>Try again</button></p>'; return; }
      pplRows = r.data.team || [];
      if (!pplRows.length) { box.innerHTML = emptyHtml('No people yet.', 'Add your leadership, team and volunteers.'); return; }
      renderTeam();
    });
  }
  $('#pplQ').addEventListener('input', renderTeam);
  [].forEach.call(document.querySelectorAll('[data-pf]'), function (b) {
    b.addEventListener('click', function () {
      pplFilter = b.getAttribute('data-pf');
      [].forEach.call(document.querySelectorAll('[data-pf]'), function (x) { var on = x === b; x.classList.toggle('is-on', on); x.setAttribute('aria-pressed', on ? 'true' : 'false'); });
      renderTeam();
    });
  });
  /* Faceless people (initials only on the People page): add a photo from the row, through the
     Studio's image upload, saved by ProfileAdmin::setPhoto (checked, never your own, audited). */
  var photoFor = 0;
  $('#pplPhotoFile').addEventListener('change', function () {
    var f = this.files && this.files[0], id = photoFor; this.value = '';
    if (!f || !id) return;
    var m = pplRows.filter(function (x) { return x.id === id; })[0] || {};
    toast('Uploading a photo of ' + (m.name || 'this person') + '…');
    uploadFile(f).then(function (r) {
      if (!r.data || !r.data.ok) { toast((r.data && r.data.error) || 'Upload failed.'); return; }
      return post('team_photo', { id: id, photo: r.data.url }).then(function (x) {
        var d = x.data || {};
        if (d.ok) { m.photo = d.url; renderTeam(); toast('Photo added for ' + (m.name || 'them') + '. It shows on the People page now.', true); }
        else toast(d.error || 'Could not save the photo.');
      });
    });
  });
  /* Linked accounts still on initials: put each member's card photo on their profile
     (ProfileAdmin::useCardPhoto reads it on the server; checked, never your own, audited). */
  function useCardPhotos(ids) {
    var done = 0, fail = 0;
    return ids.reduce(function (p, id) {
      return p.then(function () {
        return post('team_use_card_photo', { id: id }).then(function (x) {
          var d = x.data || {}, m = pplRows.filter(function (r) { return r.id === id; })[0];
          if (d.ok && m) { m.photo = d.url; m.card_photo = null; done++; } else fail++;
        });
      });
    }, Promise.resolve()).then(function () {
      renderTeam();
      toast(done + (done === 1 ? ' photo' : ' photos') + ' now on the People page' + (fail ? '; ' + fail + ' could not be used' : '') + '.', !fail);
    });
  }
  var cpAll = $('#pplCardPhotos');
  if (cpAll) cpAll.addEventListener('click', function () {
    var ids = pplRows.filter(function (m) { return !m.photo && m.card_photo; }).map(function (m) { return m.id; });
    if (!ids.length) { toast('Every linked account with a card photo already shows it.'); return; }
    ask('Use ' + ids.length + ' card photos?', 'Use card photos', ids.length + ' linked members have a card photo but show initials on the People page. Their card photos go on their profiles now.').then(function (ok) { if (ok) useCardPhotos(ids); });
  });
  $('#peopleList').addEventListener('click', function (e) {
    if (e.target.closest('[data-pretry]')) { loadTeam(); return; }
    var cp = e.target.closest('[data-card-photo]');
    if (cp) { useCardPhotos([+cp.getAttribute('data-card-photo')]); return; }
    var ap = e.target.closest('[data-add-photo]');
    if (ap) { photoFor = +ap.getAttribute('data-add-photo'); $('#pplPhotoFile').click(); return; }
    var la = e.target.closest('[data-link-acct]');
    if (la) { openPerson(+la.getAttribute('data-link-acct')); setTimeout(function () { var q = $('#pAcctQ'); if (q) { q.scrollIntoView({ block: 'center' }); q.focus(); } }, 400); return; }
    var b = e.target.closest('[data-edit],.ppl-row'); if (b) openPerson(+(b.getAttribute('data-edit') || b.getAttribute('data-id')));
  });
  $('#peopleList').addEventListener('keydown', function (e) {
    var row = e.target.closest('.ppl-row'); if (row && e.target === row && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); openPerson(+row.getAttribute('data-id')); }
  });
  $('#newPersonBtn').addEventListener('click', function () { openPerson(null); });
  /* Unsaved edits are not lost by a stray click on "All people". */
  var pDirty = false;
  $('#personForm').addEventListener('input', function (e) { if (!e.target.closest('#pFaceCard,#pVisCard')) pDirty = true; });
  function leavePerson() { pDirty = false; show('people'); loadTeam(); }
  $('#pBackBtn').addEventListener('click', function () {
    if (!pDirty) { leavePerson(); return; }
    ask('Leave without saving?', 'Leave without saving', 'Your changes to this person are not saved yet.', 'Keep editing').then(function (ok) { if (ok) leavePerson(); });
  });
  document.addEventListener('keydown', function (e) {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's' && !$('#personEditView').hidden) { e.preventDefault(); savePerson(); }
  });
  $('#pPhotoBtn').addEventListener('click', function () { $('#pPhotoFile').click(); });
  $('#pPhotoClear').addEventListener('click', function () { setPPhoto(''); });
  $('#pPhotoFile').addEventListener('change', function () {
    var f = this.files && this.files[0]; if (!f) return;
    toast('Uploading…');
    uploadFile(f).then(function (r) { if (r.data && r.data.ok) { setPPhoto(r.data.url); toast('Photo uploaded.'); } else { toast((r.data && r.data.error) || 'Upload failed.'); } });
  });

  /* Body / Office (AV_TEAM_STRUCTURE, rendered into the form by admin/index.php):
     the Office list shows only the offices of the chosen body. */
  function syncOffices() {
    var body = $('#p_body') ? $('#p_body').value : '', sel = $('#p_office'); if (!sel) return;
    [].forEach.call(sel.querySelectorAll('optgroup'), function (g) { var on = g.getAttribute('data-body') === body; g.hidden = !on; g.disabled = !on; });
    var cur = sel.selectedOptions[0];
    if (cur && cur.parentNode.tagName === 'OPTGROUP' && cur.parentNode.getAttribute('data-body') !== body) sel.value = '';
    /* A body with one office (Partners: Partner) takes it without a second choice. */
    var only = sel.querySelectorAll('optgroup[data-body="' + body + '"] option');
    if (only.length === 1 && !sel.value) sel.value = only[0].value;
  }
  if ($('#p_body')) $('#p_body').addEventListener('change', syncOffices);

  var editingPerson = null;
  var SOCIAL_KEYS = ['li', 'tw', 'ig', 'fb', 'tt', 'yt', 'web', 'pl', 'biz', 'email'];
  function openPerson(id) {
    editingPerson = id;
    $('#personForm').reset();
    syncOffices();
    setPPhoto('');
    $('#pDeleteBtn').hidden = !id;
    $('#pVisCard').hidden = !id;
    $('#pFaceCard').hidden = !id;
    $('#pAcctCard').hidden = !id;
    resetFaceCard();
    show('personEdit');
    syncOffices();
    pDirty = false;
    if (!id) { $('#p_name').focus(); return; }
    api('team_get&id=' + id).then(function (r) {
      if (!r.data || !r.data.ok) { toast('Not found.'); return; }
      drawFace(r.data.face || {});
      drawAccount(r.data.face || {});
      drawPictures(r.data.pictures || [], id);
      var m = r.data.member, s = m.socials || {};
      $('#p_name').value = m.name || ''; $('#p_role').value = m.role || '';
      $('#p_tagline').value = m.tagline || ''; $('#p_bio').value = m.bio || ''; $('#p_bio').dispatchEvent(new Event('input'));
      $('#p_location').value = m.location || ''; $('#p_profession').value = m.profession || ''; $('#p_tier').value = m.tier || 'volunteer';
      $('#p_featured').checked = !!m.featured; $('#p_operations').checked = !!m.operations;
      $('#p_position').value = m.position || 0;
      setVis(m.active !== false && r.data.held == null);
      if (r.data.held != null) $('#pVisState').textContent = 'Hidden by the Studio: ' + r.data.held;
      if (r.data.opted_out) $('#pVisState').textContent = 'They took themselves off the People page. Only they can come back, from their portal.';
      if ($('#p_grp')) $('#p_grp').value = m.grp || '';
      if ($('#p_body')) { $('#p_body').value = m.body || ''; syncOffices(); $('#p_office').value = m.office || ''; }
      $('#p_birthday').value = m.birthday || '';
      if ($('#p_notice_email')) $('#p_notice_email').value = m.email || '';
      if ($('#p_phone')) $('#p_phone').value = r.data.phone || '';
      $('#p_votm_month').value = m.votm_month || m.votmMonth || '';
      $('#p_votm_reason').value = m.votm_reason || ''; $('#p_votm_quote').value = m.votm_quote || '';
      if ($('#p_late')) { $('#p_late').checked = !!m.late; $('#p_late_on').value = m.late_on || ''; }
      /* Every network a member can set in the portal (AV_TEAM_SOCIALS), so saving here keeps them all. */
      SOCIAL_KEYS.forEach(function (k) { $('#p_' + k).value = s[k] || ''; });
      setPPhoto(m.photo || '');
      pDirty = false;
    });
  }
  var pSaving = false;
  function savePerson(stay) {
    var name = $('#p_name').value.trim();
    if (!name) { toast('A name is required.'); $('#p_name').focus(); return; }
    if (pSaving) return;
    var socials = {};
    SOCIAL_KEYS.forEach(function (k) { var v = $('#p_' + k).value.trim(); if (v) socials[k] = v; });
    var payload = {
      id: editingPerson || 0, name: name, role: $('#p_role').value.trim(),
      tier: $('#p_tier').value, featured: $('#p_featured').checked, operations: $('#p_operations').checked,
      grp: ($('#p_grp') ? $('#p_grp').value.trim() : ''),
      body: ($('#p_body') ? $('#p_body').value : ''), office: ($('#p_office') ? $('#p_office').value : ''),
      position: +$('#p_position').value || 0,
      tagline: $('#p_tagline').value.trim(), bio: $('#p_bio').value.trim(), location: $('#p_location').value.trim(), profession: $('#p_profession').value.trim(),
      photo: pPhoto, socials: socials, birthday: $('#p_birthday').value.trim(),
      email: ($('#p_notice_email') ? $('#p_notice_email').value.trim() : ''),
      phone: ($('#p_phone') ? $('#p_phone').value.trim() : ''),
      votm_month: $('#p_votm_month').value.trim(), votm_reason: $('#p_votm_reason').value.trim(), votm_quote: $('#p_votm_quote').value.trim(),
      late: $('#p_late') ? $('#p_late').checked : false, late_on: $('#p_late_on') ? $('#p_late_on').value.trim() : ''
    };
    pSaving = true; $('#pSaveBtn').disabled = true; $('#pSaveBtn').textContent = 'Saving…';
    post('team_save', payload).then(function (r) {
      pSaving = false; $('#pSaveBtn').disabled = false; $('#pSaveBtn').textContent = 'Save person';
      if (r.data && r.data.ok) { toast(typeof stay === 'string' ? stay : 'Saved ' + name + '.', true); if (typeof stay === 'string') { var keep = editingPerson; pDirty = false; openPerson(keep); } else leavePerson(); }
      else { toast((r.data && r.data.error) || 'Could not save.'); }
    });
  }
  $('#pSaveBtn').addEventListener('click', function () { savePerson(); });
  $('#pDeleteBtn').addEventListener('click', function () {
    if (!editingPerson) return;
    ask('Delete this person for good?', 'Delete person', 'Their profile leaves the People page and search engines. To take it down for a while, hide it instead. An admin\'s delete waits for a second person.').then(function (ok) {
      if (!ok) return;
      post('team_delete', { id: editingPerson }).then(function (r) {
        var d = r.data || {};
        if (d.ok) { toast('Deleted.'); show('people'); loadTeam(); }
        else { toast(d.error || 'Could not delete.'); if (d.held) { show('people'); loadTeam(); } }
      });
    });
  });
  /* Hiding takes a reason the member is told (lib/ProfileAdmin.php); the form itself never hides. */
  var personShown = true;
  function setVis(shown) {
    personShown = shown;
    $('#pVisState').textContent = shown ? 'Shown on the People page.' : 'Hidden: not on the People page or in search engines.';
    $('#pVisReasonFld').hidden = !shown;
    $('#pVisBtn').textContent = shown ? 'Hide profile' : 'Show profile';
  }
  $('#pVisBtn').addEventListener('click', function () {
    if (!editingPerson) return;
    var reason = $('#pVisReason').value.trim();
    post('team_visibility', { id: editingPerson, show: !personShown, reason: reason }).then(function (r) {
      var d = r.data || {};
      if (d.ok) { setVis(!personShown); $('#pVisReason').value = ''; toast(personShown ? 'Profile shown.' : 'Profile hidden. The member has been told.'); }
      else { toast(d.error || 'Could not change it.'); }
    });
  });

  /* Member account: a profile is linked to an account by email, the one link there is.
     Seeded profiles often have none: link with one click (same-name accounts) or a search.
     Linking sets the profile's email and saves it through the usual guarded save. */
  function acctItem(a) {
    return '<li><button type="button" class="btn btn-outline btn-sm" data-link-email="' + escapeHtml(a.email) + '" data-link-name="' + escapeHtml(a.name) + '">Link to ' + escapeHtml(a.name) + '</button> <span class="muted">' + escapeHtml(a.email) + '</span></li>';
  }
  /* The member's own pictures (ProfileGallery, ADR 0029): taken down with a reason, never on your own profile. */
  function drawPictures(list, id) {
    var card = $('#pPicsCard'), ul = $('#pPics'); if (!card) return;
    card.hidden = !list.length;
    ul.innerHTML = list.map(function (p) {
      return '<li><img src="' + escapeHtml(p.url) + '" alt="' + escapeHtml(p.caption || 'A picture they added') + '" loading="lazy" />' +
        (p.caption ? '<span>' + escapeHtml(p.caption) + '</span>' : '') +
        '<button type="button" class="btn btn-outline btn-sm" data-pic-down="' + p.id + '">Take down picture</button></li>';
    }).join('');
    ul.onclick = function (e) {
      var b = e.target.closest('[data-pic-down]'); if (!b) return;
      var reason = (window.prompt('Why is this picture coming down? The member is told (5 to 300 characters).') || '').trim();
      if (!reason) return;
      b.disabled = true;
      post('team_picture_remove', { id: +b.getAttribute('data-pic-down'), reason: reason }).then(function (x) {
        var d = x.data || {};
        if (d.ok) { toast('The picture is down, and they have been told.', true); list = list.filter(function (p) { return p.id !== +b.getAttribute('data-pic-down'); }); drawPictures(list, id); }
        else { b.disabled = false; toast(d.error || 'Could not take it down.'); }
      });
    };
  }
  function drawAccount(f) {
    var st = $('#pAcctState');
    $('#pAcctLink').hidden = true; $('#pAcctResults').innerHTML = ''; $('#pAcctQ').value = ''; $('#pAcctSuggest').innerHTML = '';
    if (f.account) { st.textContent = 'Linked to ' + (f.account_name || 'a member') + ' (' + (f.account_email || '') + ')' + (f.account_active === false ? ', an account that is not active' : '') + '. Their tasks, projects and certificates show on this profile.'; return; }
    st.textContent = f.profile_email ? 'Not linked: no member account signs in with ' + f.profile_email + '. Link the right account below; its email replaces that one.' : 'Not linked: this profile has no email. Link the person\'s member account below.';
    var c = f.candidates || [];
    $('#pAcctSuggest').innerHTML = c.length ? '<p class="muted" style="font-size:12px;margin:0 0 6px">Accounts with the same name:</p><ul class="pacct-list">' + c.map(acctItem).join('') + '</ul>' : '';
    $('#pAcctLink').hidden = false;
  }
  var acctTimer = null;
  $('#pAcctQ').addEventListener('input', function () {
    var q = this.value.trim(); clearTimeout(acctTimer);
    if (q.length < 2) { $('#pAcctResults').innerHTML = ''; return; }
    acctTimer = setTimeout(function () {
      api('team_find_account&q=' + encodeURIComponent(q)).then(function (r) {
        var xs = (r.data && r.data.accounts) || [];
        $('#pAcctResults').innerHTML = xs.length ? xs.map(acctItem).join('') : '<li class="muted">No unlinked account matches. They may need to sign up first.</li>';
      });
    }, 250);
  });
  $('#pAcctCard').addEventListener('click', function (e) {
    var b = e.target.closest('[data-link-email]'); if (!b || !editingPerson) return;
    var em = b.getAttribute('data-link-email'), nm = b.getAttribute('data-link-name');
    ask('Link this profile to ' + nm + '?', 'Link account', 'The profile\'s email becomes ' + em + '. Their tasks, projects and certificates then show on it, and photos for recognition go to this account.').then(function (ok) {
      if (!ok) return;
      if ($('#p_notice_email')) $('#p_notice_email').value = em;
      savePerson('Linked to ' + nm + '.');
    });
  });

  /* Recognition in group photos for this member (lib/FaceMatch.php, ADR 0028). Photos are read
     here, in this browser, with the face-api models this site serves; only templates are sent. */
  var pFace = { ds: [], files: [] }, faceReady = null, FACE_MODELS = '/assets/vendor/face-api/model';
  function faceApi() {
    if (faceReady) return faceReady;
    faceReady = new Promise(function (res, rej) {
      if (window.faceapi) return res();
      var sc = document.createElement('script'); sc.src = '/assets/vendor/face-api/face-api.js'; sc.onload = res; sc.onerror = function () { rej(new Error('The face reader did not load.')); };
      document.head.appendChild(sc);
    }).then(function () {
      return Promise.all([faceapi.nets.ssdMobilenetv1.loadFromUri(FACE_MODELS), faceapi.nets.faceLandmark68Net.loadFromUri(FACE_MODELS), faceapi.nets.faceRecognitionNet.loadFromUri(FACE_MODELS)]);
    });
    faceReady.catch(function () { faceReady = null; });
    return faceReady;
  }
  function resetFaceCard() {
    pFace.ds = []; pFace.files = []; $('#pFaceFiles').value = ''; $('#pFaceBasis').value = ''; $('#pFaceThumbs').innerHTML = '';
    $('#pFaceOn').disabled = true; $('#pFaceState').textContent = ''; $('#pFaceForm').hidden = true; $('#pFaceOff').hidden = true;
  }
  function drawFace(f) {
    var st = $('#pFaceState');
    $('#pFaceForm').hidden = true; $('#pFaceOff').hidden = true;
    if (!f.account) { st.textContent = 'No member account uses this profile\'s contact email, so there is nobody to recognise. Add the email they sign in with, then save.'; return; }
    if (f.self) { st.textContent = 'This is you. Turn recognition on or off from your own portal (Projects).'; return; }
    if (f.minor) { st.textContent = 'Not available: recognition is for members aged 18 and over.'; return; }
    if (f.may === false) { st.textContent = (f.on ? 'On. ' : 'Off. ') + 'Turning it on or off needs People access, which a Super Admin grants in Team & roles.'; return; }
    if (f.on) {
      st.textContent = 'On since ' + (f.since || 'recently') + ' · ' + f.templates + ' template' + (f.templates === 1 ? '' : 's') +
        (f.added_by ? ' · added by ' + f.added_by + (f.basis ? ' (“' + f.basis + '”)' : '') : ' · they turned it on themselves') +
        '. Adding photos replaces the ones admins added.';
      $('#pFaceOff').hidden = false;
    } else st.textContent = 'Off. Add photos of this member to have them suggested in project group photos.';
    $('#pFaceForm').hidden = false;
  }
  function faceReadyToSave() { $('#pFaceOn').disabled = !(pFace.ds.length && $('#pFaceBasis').value.trim().length >= 5); }
  $('#pFaceBasis').addEventListener('input', faceReadyToSave);
  $('#pFaceFiles').addEventListener('change', function () {
    var files = [].slice.call(this.files || [], 0, 5), ul = $('#pFaceThumbs');
    pFace.ds = []; pFace.files = []; pFace.warn = []; ul.innerHTML = ''; faceReadyToSave();
    if (!files.length) return;
    if ((this.files || []).length > 5) toast('Only the first 5 photos are used.');
    var items = files.map(function (f) {
      var li = document.createElement('li'), img = document.createElement('img'), note = document.createElement('span');
      img.alt = ''; img.src = URL.createObjectURL(f); note.textContent = 'Reading…'; li.appendChild(img); li.appendChild(note); ul.appendChild(li);
      return { img: img, note: note, li: li, file: f };
    });
    faceApi().then(function () {
      return items.reduce(function (p, it) {
        return p.then(function () {
          return (it.img.complete ? Promise.resolve() : new Promise(function (res) { it.img.onload = res; it.img.onerror = res; })).then(function () {
            return faceapi.detectAllFaces(it.img, new faceapi.SsdMobilenetv1Options({ minConfidence: 0.5 })).withFaceLandmarks().withFaceDescriptors();
          }).then(function (rs) {
            if (rs.length === 1) { pFace.ds.push(Array.prototype.slice.call(rs[0].descriptor)); pFace.files.push(it.file); it.note.textContent = '✓ One face'; it.li.className = 'is-ok'; }
            else { it.note.textContent = rs.length ? '✗ ' + rs.length + ' faces: use a photo of them alone' : '✗ No face found'; it.li.className = 'is-bad'; }
          });
        });
      }, Promise.resolve());
    }).then(function () {
      if (!pFace.ds.length) return;
      /* Is it them? Against their profile photo (here) and their saved templates and other members (server). */
      var prof = pPhoto ? new Promise(function (res) {
        var im = new Image(); im.crossOrigin = 'anonymous'; im.onload = function () { res(im); }; im.onerror = function () { res(null); }; im.src = pPhoto;
      }).then(function (im) { return im ? faceapi.detectSingleFace(im, new faceapi.SsdMobilenetv1Options({ minConfidence: 0.5 })).withFaceLandmarks().withFaceDescriptor() : null; }).catch(function () { return null; }) : Promise.resolve(null);
      return Promise.all([prof, post('face_check_member', { id: editingPerson, descriptors: pFace.ds })]).then(function (res) {
        var pd = res[0] && res[0].descriptor, checks = (res[1].data && res[1].data.checks) || [], ok = items.filter(function (it) { return it.li.className === 'is-ok'; });
        pFace.warn = [];
        ok.forEach(function (it, i) {
          var c = checks[i] || {}, notes = [];
          if (pd) { var dd = faceapi.euclideanDistance(pd, pFace.ds[i]); notes.push(dd < 0.5 ? 'matches profile photo' : dd < 0.6 ? 'may match profile photo' : 'does not look like the profile photo'); if (dd >= 0.6) pFace.warn.push('photo ' + (i + 1) + ' does not look like the profile photo'); }
          if (c.verdict === 'match') notes.push('matches their saved face');
          if (c.verdict === 'unlike') { notes.push('unlike their saved face'); pFace.warn.push('photo ' + (i + 1) + ' is unlike their saved face'); }
          if (c.verdict === 'other' && c.other) { notes.push('looks like ' + c.other.name); pFace.warn.push('photo ' + (i + 1) + ' looks more like ' + c.other.name); }
          if (!pd && c.verdict === 'unknown') notes.push('nothing to compare with');
          it.note.textContent = '✓ One face · ' + notes.join(' · ');
          if (pFace.warn.some(function (w) { return w.indexOf('photo ' + (i + 1) + ' ') === 0; })) it.li.className = 'is-warn';
        });
      });
    }).then(function () {
      faceReadyToSave();
      if (!pFace.ds.length) toast('No usable photo yet: each needs this member\'s face, alone.');
      else if (pFace.warn && pFace.warn.length) toast('Check the photos: ' + pFace.warn.join('; ') + '.');
    }).catch(function (err) { toast((err && err.message) || 'The photos could not be read.'); });
  });
  $('#pFaceOn').addEventListener('click', function () {
    if (!editingPerson || !pFace.ds.length) return;
    var b = this;
    (pFace.warn && pFace.warn.length ? ask('These photos may not be this member. Turn on anyway?', 'Turn on recognition', 'Found: ' + pFace.warn.join('; ') + '. A wrong face means this member is suggested in photos they are not in.', 'Choose other photos') : Promise.resolve(true)).then(function (go) { if (go) turnOn(b); });
  });
  function turnOn(b) {
    b.disabled = true; b.textContent = 'Turning on…';
    /* The photos go through the Studio's image upload (Cloudinary, or this site). A profile
       with no photo yet takes the first one; the editor's Save keeps it. */
    var up = pPhoto ? Promise.resolve() : uploadFile(pFace.files[0]).then(function (r) {
      if (r.data && r.data.ok) { setPPhoto(r.data.url); pDirty = true; toast('The first photo is now their profile photo. Save the person to keep it.'); }
    }).catch(function () {});
    up.then(function () { return post('face_enrol_member', { id: editingPerson, descriptors: pFace.ds, basis: $('#pFaceBasis').value.trim() }); }).then(function (r) {
      b.textContent = 'Turn on recognition';
      var d = r.data || {};
      if (d.ok) { toast('Recognition is on. The member has been told.', true); resetFaceCard(); drawFace(d.face || {}); }
      else { faceReadyToSave(); toast(d.error || 'Could not turn it on.'); }
    });
  }
  $('#pFaceOff').addEventListener('click', function () {
    if (!editingPerson) return;
    ask('Turn off recognition for this member?', 'Turn off and delete', 'Their face templates are deleted, and so is every suggestion of them nobody has confirmed. Tags already confirmed stay.').then(function (ok) {
      if (!ok) return;
      post('face_remove_member', { id: editingPerson }).then(function (r) {
        var d = r.data || {};
        if (d.ok) { toast('Recognition is off; their templates are deleted.', true); resetFaceCard(); drawFace(d.face || {}); }
        else toast(d.error || 'Could not turn it off.');
      });
    });
  });

  /* ---- People desk (lib/PeopleDesk.php): the People admin's view of the team ---- */
  var ENG = { active: ['Active', 'Signed in within 30 days'], quiet: ['Quiet', '31–90 days since signing in'], gone: ['Gone quiet', 'Over 90 days since signing in'], never: ['Never signed in', 'Has an account, never used it'], none: ['No account', 'No member account uses this profile\'s email'] };
  var pdData = null;
  /* ── Engagement board (lib/EngagementBoard.php, ADR 0131) ── */
  var ebShown = 100, ebT, EB_TONE = { active: 'active', quiet: 'quiet', gone: 'gone', never: 'never' };
  function ebQuery() {
    var q = ['centre', 'level', 'standing', 'step', 'sort'].map(function (k) { var el = $('#eb' + k.charAt(0).toUpperCase() + k.slice(1)); return el && el.value ? k + '=' + encodeURIComponent(el.value) : ''; });
    if ($('#ebQ').value.trim()) q.push('q=' + encodeURIComponent($('#ebQ').value.trim()));
    return q.filter(Boolean).join('&');
  }
  function ebFill(sel, items, keep) {
    var el = $(sel), first = el.options[0].outerHTML, v = el.value;
    el.innerHTML = first + items.map(function (x) { return '<option value="' + escapeHtml(x[0]) + '">' + escapeHtml(x[1]) + '</option>'; }).join('');
    el.value = keep ? v : '';
  }
  function loadEngBoard(keepPage) {
    if (!keepPage) ebShown = 100;
    var qs = ebQuery();
    $('#ebExport').href = API + '?action=engagement_export' + (qs ? '&' + qs : '');
    if (!$('#ebKpis').innerHTML) $('#ebKpis').innerHTML = '<p class="muted">Loading…</p>';
    api('engagement_board' + (qs ? '&' + qs : '')).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { $('#ebKpis').innerHTML = '<p class="muted">' + escapeHtml(d.error || 'Could not load the board.') + '</p>'; return; }
      var t = d.totals, k = function (n, label, hint) { return '<div class="pd-kpi"><b>' + n + '</b><span>' + escapeHtml(label) + '</span>' + (hint ? '<small>' + escapeHtml(hint) + '</small>' : '') + '</div>'; };
      $('#ebKpis').innerHTML = k(t.members, 'Members') + k(t.active, 'Active', 'seen within 30 days') + k(t.quiet, 'Quiet', '31 to 90 days') + k(t.gone, 'Gone quiet', 'over 90 days')
        + k(t.never, 'Never seen', 'no visit or sign-in recorded') + k(t.avg_steps, 'Steps on average', 'of ' + d.steps.length) + k(t.all_steps, 'All steps done') + k(t.no_steps, 'No step yet');
      $('#ebSteps').innerHTML = '<ul class="eb-steps">' + d.steps.map(function (s, i) {
        var pct = t.members ? Math.round(100 * s.done / t.members) : 0;
        return '<li><button type="button" class="pd-link" data-eb-step="' + s.key + '" title="' + escapeHtml(s.proof) + '">' + (i + 1) + '. ' + escapeHtml(s.label) + '</button>'
          + '<span class="eb-bar" aria-hidden="true"><i style="width:' + pct + '%"></i></span><span class="muted tiny">' + s.done + ' of ' + t.members + ' (' + pct + '%)</span></li>';
      }).join('') + '</ul>';
      ebFill('#ebCentre', (d.centres || []).map(function (c) { return [c, c]; }), true);
      ebFill('#ebLevel', (d.levels || []).map(function (l) { return [l.code, l.label]; }), true);
      ebFill('#ebStanding', Object.keys(d.standings || {}).map(function (s) { return [s, d.standings[s]]; }), true);
      ebFill('#ebStep', d.steps.map(function (s) { return [s.key, 'Not done: ' + s.label]; }), true);
      var rows = d.rows || [], n = d.steps.length;
      $('#ebCount').textContent = rows.length + ' member' + (rows.length === 1 ? '' : 's') + (rows.length === t.members ? '' : ' of ' + t.members);
      $('#ebRows').innerHTML = rows.length ? rows.slice(0, ebShown).map(function (m) {
        var dots = d.steps.map(function (s) { return '<i class="eb-dot' + (m.steps[s.key] ? ' is-done' : '') + '" title="' + escapeHtml(s.label + (m.steps[s.key] ? ': done' : ': not yet')) + '"></i>'; }).join('');
        return '<tr><td><b>' + escapeHtml(m.name) + '</b><div class="muted tiny">' + escapeHtml([m.level_label, m.centre].filter(Boolean).join(' · ')) + '</div></td>'
          + '<td><span class="pd-eng pd-eng--' + EB_TONE[m.standing] + '">' + escapeHtml(d.standings[m.standing]) + '</span></td>'
          + '<td>' + (m.last_seen ? escapeHtml(m.last_seen.slice(0, 10)) : '<span class="muted">Never</span>') + '</td>'
          + '<td class="num">' + m.days_30 + '</td>'
          + '<td><span class="eb-dots" role="img" aria-label="' + m.steps_done + ' of ' + n + ' steps done">' + dots + '</span> <span class="tiny">' + m.steps_done + '/' + n + '</span></td>'
          + '<td>' + (m.next_label ? escapeHtml(m.next_label) : '<span class="muted">All done</span>') + '</td>'
          + '<td><button type="button" class="btn btn-outline btn-sm" data-eb-open="' + m.id + '">Open member</button></td></tr>';
      }).join('') : '<tr><td colspan="7" class="muted">No member matches.</td></tr>';
      $('#ebMoreWrap').hidden = rows.length <= ebShown;
    });
  }
  ['#ebCentre', '#ebLevel', '#ebStanding', '#ebStep', '#ebSort'].forEach(function (s) { var el = $(s); if (el) el.addEventListener('change', function () { loadEngBoard(); }); });
  if ($('#ebQ')) $('#ebQ').addEventListener('input', function () { clearTimeout(ebT); ebT = setTimeout(function () { loadEngBoard(); }, 300); });
  if ($('#ebMore')) $('#ebMore').addEventListener('click', function () { ebShown += 100; loadEngBoard(true); });
  if ($('#engagementboardView')) $('#engagementboardView').addEventListener('click', function (e) {
    var o = e.target.closest('[data-eb-open]'); if (o) { openMember(+o.getAttribute('data-eb-open')); return; }
    var s = e.target.closest('[data-eb-step]'); if (s) { $('#ebStep').value = s.getAttribute('data-eb-step'); loadEngBoard(); $('#ebRows').scrollIntoView({ behavior: 'smooth', block: 'start' }); }
  });
  function loadPeopleDesk() {
    $('#pdKpis').innerHTML = '<p class="muted">Loading…</p>';
    api('people_desk').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { $('#pdKpis').innerHTML = '<p class="muted">' + escapeHtml(d.error || 'Could not load the People desk.') + '</p>'; return; }
      pdData = d; var t = d.totals;
      var k = function (n, label, hint) { return '<div class="pd-kpi"><b>' + n + '</b><span>' + escapeHtml(label) + '</span>' + (hint ? '<small>' + escapeHtml(hint) + '</small>' : '') + '</div>'; };
      $('#pdKpis').innerHTML = k(t.people, 'People', t.on_page + ' on the public page') + k(t.active, 'Active', 'signed in within 30 days') +
        k(t.quiet + t.gone, 'Quiet or gone quiet', t.gone + ' over 90 days') + k(t.never + t.no_account, 'Not signed in', t.never + ' never · ' + t.no_account + ' no account') +
        k(t.complete, 'Complete profiles', 'photo, bio and email') + k(t.tasks_90, 'Tasks done', 'last 90 days') + k(t.projects, 'Projects', 'under way or done') +
        k(t.certs, 'Certificates') + k(t.face, 'Recognised in photos');
      var att = d.attention || [];
      $('#pdAttention').innerHTML = att.length ? '<ul class="pd-list">' + att.map(function (p) {
        var why = [p.engagement !== 'active' && p.engagement !== 'quiet' ? ENG[p.engagement][0] : ''].concat(p.gaps.map(function (g) { return 'no ' + g; })).filter(Boolean).join(' · ');
        return '<li><button type="button" class="pd-link" data-pd-open="' + p.id + '">' + escapeHtml(p.name) + '</button><span class="muted">' + escapeHtml(why) + '</span></li>';
      }).join('') + '</ul>' : '<p class="muted">Nothing needs attention. Everyone on the page is engaged and has a complete profile.</p>';
      var top = d.top || {}, block = function (title, xs, unit) {
        return '<h4 class="pd-h4">' + escapeHtml(title) + '</h4>' + (xs && xs.length ? '<ol class="pd-list">' + xs.map(function (x) {
          return '<li><button type="button" class="pd-link" data-pd-open="' + x.id + '">' + escapeHtml(x.name) + '</button><span class="muted">' + x.n + ' ' + unit + '</span></li>';
        }).join('') + '</ol>' : '<p class="muted">None yet.</p>');
      };
      $('#pdTop').innerHTML = block('Most tasks done, last 90 days', top.tasks_90, 'tasks') + block('Most projects taken part in', top.projects, 'projects') +
        block('Most projects led', top.led, 'led') + block('Most certificates', top.certs, 'certificates');
      drawDeskRows();
    });
  }
  function drawDeskRows() {
    if (!pdData) return;
    var q = ($('#pdQ').value || '').trim().toLowerCase();
    var rows = pdData.people.filter(function (p) { return !q || (p.name + ' ' + p.role).toLowerCase().indexOf(q) >= 0; });
    $('#pdRows').innerHTML = rows.map(function (p) {
      var e = ENG[p.engagement];
      return '<tr><th scope="row">' + escapeHtml(p.name) + (p.role ? '<small class="muted"> · ' + escapeHtml(p.role) + '</small>' : '') + (p.votm ? ' <span class="badge published" title="Volunteer of the Month ' + escapeHtml(p.votm) + '">VOTM</span>' : '') + '</th>' +
        '<td><span class="pd-eng pd-eng--' + p.engagement + '" title="' + escapeHtml(e[1] + (p.last_login ? ' · last ' + p.last_login.slice(0, 10) : '')) + '">' + escapeHtml(e[0]) + '</span></td>' +
        '<td>' + p.tasks_90 + '</td><td>' + p.projects + '</td><td>' + p.led + '</td><td>' + p.certs + '</td>' +
        '<td>' + (p.gaps.length ? '<span class="ppl-gap">No ' + escapeHtml(p.gaps.join(', ')) + '</span>' : 'Complete') + (p.face ? ' · in photos' : '') + '</td>' +
        '<td><button type="button" class="btn btn-outline btn-sm" data-pd-open="' + p.id + '">Open ' + escapeHtml(String(p.name).split(' ')[0]) + '</button></td></tr>';
    }).join('') || '<tr><td colspan="8" class="muted">Nobody matches.</td></tr>';
  }
  $('#pdQ').addEventListener('input', drawDeskRows);
  $('#pdRefresh').addEventListener('click', loadPeopleDesk);
  $('#peopledeskView').addEventListener('click', function (e) { var b = e.target.closest('[data-pd-open]'); if (b) openPerson(+b.getAttribute('data-pd-open')); });

  /* ---- Celebrations ---- */
  var cDoodle = '';
  function setCDoodle(u) {
    cDoodle = u || ''; $('#c_doodle').value = cDoodle;
    $('#cDoodlePreview').innerHTML = cDoodle ? '<img src="' + escapeHtml(cDoodle) + '" alt="" style="width:100%;height:100%;object-fit:contain;border-radius:inherit;background:#0b0f1a" />' : '<span>No art — uses emoji + colour</span>';
    $('#cDoodleClear').hidden = !cDoodle;
    if (typeof renderCelPreview === 'function') renderCelPreview();
  }
  var celYear = new Date().getFullYear(), celData = null, celPrefill = null;
  var CEL_DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'], CEL_MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function celDay(iso) { var d = new Date(iso + 'T12:00:00'); return CEL_DAYS[d.getDay()] + ' ' + d.getDate() + ' ' + CEL_MON[d.getMonth()]; }
  /* ---- Programme sessions: kept on CACENTRE, read by lib/ProgrammeSessions.php ---- */
  var psYear = new Date().getFullYear();
  function psState(x) {
    if (x.state === 'live') return '<span class="badge published">Live · week ' + x.week_of + ' of ' + x.total_weeks + '</span>';
    if (x.state === 'upcoming') return '<span class="badge draft">Starts in ' + x.days_to_start + ' day' + (x.days_to_start === 1 ? '' : 's') + '</span>';
    return '<span class="badge draft">Over</span>';
  }
  function psSource(src) {
    var el = $('#psSrc'), when = src.fetched_at ? new Date(src.fetched_at).toLocaleString() : '';
    var link = $('#psEditLink');
    link.hidden = !src.edit_url; if (src.edit_url) link.href = src.edit_url;
    if (!src.stale) { el.className = 'ps-src'; el.textContent = 'From CACENTRE' + (when ? ' · fetched ' + when : '') + '.'; return; }
    el.className = 'ps-src is-stale';
    el.textContent = src.error === 'not-configured'
      ? 'CACENTRE’s address (CAC_SITE_URL) is not set, so there is no calendar to show.'
      : 'CACENTRE did not answer' + (when ? '. Showing the copy fetched ' + when + '.' : ', and no copy has been fetched yet.');
  }
  function loadSessions(action) {
    var box = $('#psList');
    box.innerHTML = '<p class="muted">Loading…</p>';
    $('#psYear').textContent = psYear; $('#psYearH').textContent = psYear;
    api((action || 'psess_list') + '&year=' + psYear).then(function (r) {
      if (!r.data || !r.data.ok) { box.innerHTML = '<p class="muted">Could not load the sessions. <button type="button" class="btn btn-outline btn-sm" data-psretry>Try again</button></p>'; return; }
      psSource(r.data.source || {});
      var n = r.data.now || {}, cur = n.current, nx = n.countdown;
      $('#psLiveBadge').hidden = !cur;
      $('#psNow').innerHTML = (cur ? '<p><b>Running now:</b> ' + escapeHtml(cur.label) + ' · week ' + cur.week_of + ' of ' + cur.total_weeks + ' · ' + cur.days_left + ' day' + (cur.days_left === 1 ? '' : 's') + ' left</p>' : '<p><b>No session is running today.</b></p>') +
        (nx ? '<p>The homepage counts down to <b>' + escapeHtml(nx.label) + '</b>, starting ' + escapeHtml(nx.dates.split(' – ')[0]) + (nx.featured ? ' (featured on CACENTRE)' : '') + '.</p>' : '');
      var rows = r.data.sessions || [];
      box.innerHTML = rows.length ? rows.map(function (x, i) {
        return '<div class="entry-row ps-row' + (x.state === 'live' ? ' is-next' : '') + '">' +
          (x.cover_url ? '<img class="ps-thumb" src="' + escapeHtml(x.cover_url) + '" alt="" loading="lazy" />' : '<span class="ps-thumb ps-thumb--code" aria-hidden="true">' + escapeHtml(x.code.slice(0, 4)) + '</span>') +
          '<div class="entry-info"><div class="entry-title">' + escapeHtml(x.label) + ' ' + psState(x) + (x.featured ? ' <span class="badge published">On the homepage</span>' : '') + '</div>' +
          '<div class="entry-meta">' + escapeHtml(x.session_id) + ' · ' + escapeHtml(x.dates) + ' · ' + x.total_weeks + ' weeks' + (x.theme ? ' · ' + escapeHtml(x.theme) : '') + '</div></div>' +
          '<div class="entry-ops"><button class="btn btn-outline btn-sm" data-psopen="' + i + '" aria-label="What happened here in ' + escapeHtml(x.label) + '">Report</button></div></div>';
      }).join('') : '<p class="muted">CACENTRE lists no sessions in ' + psYear + '.</p>';
      box._rows = rows;
    });
  }
  /* Meeting diaries posted from Claude, and each member's commitment for a quarter (lib/MeetingDiary.php, ADR 0024). */
  var mdQ = (function () { var d = new Date(); return { y: d.getFullYear(), q: Math.floor(d.getMonth() / 3) + 1 }; })();
  function mdQuarterKey() { return mdQ.y + '-Q' + mdQ.q; }
  var mdFilter = { kind: '', year: '', q: '' }, mdKinds = {};
  function loadMeetDiaries() {
    var box = $('#mdList');
    box.innerHTML = '<p class="muted">Loading…</p>';
    $('#mdDetail').hidden = true;
    api('meetdiary_list&kind=' + encodeURIComponent(mdFilter.kind) + '&year=' + encodeURIComponent(mdFilter.year) + '&q=' + encodeURIComponent(mdFilter.q)).then(function (r) {
      if (!r.data || !r.data.ok) { box.innerHTML = '<p class="muted">Could not load the meeting diaries.</p>'; return; }
      mdKinds = r.data.kinds || {};
      mdRenderFolders(r.data.folders || []);
      $('#mdFolderH').textContent = mdFilter.q ? 'Meetings matching “' + mdFilter.q + '”' : (mdFilter.kind ? (mdKinds[mdFilter.kind] || mdFilter.kind) + (mdFilter.year ? ' › ' + mdFilter.year : '') : 'All meetings');
      var rows = r.data.diaries || [];
      box.innerHTML = rows.length ? rows.map(function (x) {
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title"><button type="button" class="linklike" data-md-open="' + x.id + '">' + escapeHtml(x.title) + '</button></div>' +
          '<div class="entry-meta">' + escapeHtml(x.held_on) + (x.starts_at ? ' ' + escapeHtml(x.starts_at) : '') + ' · ' + escapeHtml(x.folder) + ' · posted by ' + escapeHtml(x.poster || 'unknown') +
          ' via ' + escapeHtml(x.via === 'mcp' ? (x.client || 'Claude') : 'the API') + ' · ' + x.decisions + (x.decisions === 1 ? ' decision' : ' decisions') + ' · ' + x.actions + (x.actions === 1 ? ' action' : ' actions') + (x.open_actions ? ', ' + x.open_actions + ' open' : '') + ' · ' +
          x.counted + ' counted' + (x.unmatched ? ' · ' + x.unmatched + ' not matched' : '') + '</div></div>' +
          '<div class="entry-actions"><a class="btn btn-outline btn-sm" href="/portal/minutes.php?id=' + x.id + '&amp;pdf=1">Download minutes</a></div></div>';
      }).join('') : (mdFilter.kind || mdFilter.q ? '<p class="muted">No meetings here.</p>' : '<p class="muted">No meeting has been posted yet. In Claude, add the connector at ' + escapeHtml(location.origin) + '/mcp and ask it to post a meeting\'s notes.</p>');
    });
    loadMeetCommitment();
  }
  function mdRenderFolders(folders) {
    var nav = $('#mdFolders');
    var btn = function (label, count, kind, year, sub, parent) {
      var on = mdFilter.kind === kind && mdFilter.year === year && !mdFilter.q;
      return '<button type="button" class="md-folder' + (sub ? ' md-sub' : '') + (on ? ' is-on' : '') + '" data-md-kind="' + escapeHtml(kind) + '" data-md-year="' + escapeHtml(year) + '"' + (on ? ' aria-current="true"' : '') + '>' +
        '<span>' + (sub ? '<span class="md-pre">' + escapeHtml(parent) + ' </span>' : '') + escapeHtml(label) + '</span><span class="md-n">' + count + '</span></button>';
    };
    var total = folders.reduce(function (n, f) { return n + f.count; }, 0);
    nav.innerHTML = btn('All meetings', total, '', '', false) + folders.map(function (f) {
      return btn(f.label, f.count, f.kind, '', false) + f.years.map(function (y) { return btn(y.year, y.count, f.kind, y.year, true, f.label); }).join('');
    }).join('');
  }
  function mdShow(id) {
    var box = $('#mdDetail');
    box.hidden = false; box.innerHTML = '<p class="muted">Loading…</p>';
    api('meetdiary_get&id=' + id).then(function (r) {
      if (!r.data || !r.data.ok) { box.innerHTML = '<p class="muted">Could not load the meeting.</p>'; return; }
      var m = r.data.meeting, li = function (a) { return a.length ? '<ul>' + a.map(function (x) { return '<li>' + escapeHtml(x) + '</li>'; }).join('') + '</ul>' : '<p class="muted">None recorded.</p>'; };
      box.innerHTML = '<h2 class="cel-h2">' + escapeHtml(m.title) + '</h2><p class="muted">' + escapeHtml(m.held_on) + (m.starts_at ? ' ' + escapeHtml(m.starts_at) : '') + ' · ' + escapeHtml(m.folder) +
        (m.next_on ? ' · next meeting ' + escapeHtml(m.next_on) : '') + '</p>' +
        '<p><a class="btn btn-primary btn-sm" href="' + escapeHtml(m.minutes_url) + '&amp;pdf=1">Download minutes</a> <a class="btn btn-outline btn-sm" href="' + escapeHtml(m.minutes_url) + '" target="_blank" rel="noopener">Open minutes to print</a></p>' +
        (m.agenda.length ? '<h3>Agenda</h3>' + li(m.agenda) : '') +
        '<h3>Present</h3>' + li(m.attendance.present) + (m.attendance.late.length ? '<h3>Joined late</h3>' + li(m.attendance.late) : '') + (m.attendance.not_matched.length ? '<h3>Not matched to a member</h3>' + li(m.attendance.not_matched) : '') +
        '<h3>Decisions</h3>' + li(m.decisions) +
        '<h3>Action items</h3>' + (m.actions.length ? '<ul>' + m.actions.map(function (a) {
          return '<li>' + escapeHtml(a.task) + (a.owner ? ' — ' + escapeHtml(a.owner) : '') + (a.due ? ' (by ' + escapeHtml(a.due) + ')' : '') + ' · <b>' + escapeHtml(a.status) + '</b>' + (a.note ? ' <span class="muted">' + escapeHtml(a.note) + '</span>' : '') + '</li>';
        }).join('') + '</ul>' : '<p class="muted">None recorded.</p>') +
        (m.addenda.length ? '<h3>Corrections and follow-ups</h3>' + m.addenda.map(function (a) { return '<p><b>' + escapeHtml(a.label) + '</b>, ' + escapeHtml(a.at.slice(0, 10)) + (a.by ? ' (' + escapeHtml(a.by) + ')' : '') + ': ' + escapeHtml(a.text) + '</p>'; }).join('') : '') +
        (m.links.length ? '<h3>Links</h3><ul>' + m.links.map(function (l) { return '<li><a href="' + escapeHtml(l.url) + '" target="_blank" rel="noopener noreferrer">' + escapeHtml(l.label) + '</a></li>'; }).join('') + '</ul>' : '');
      box.scrollIntoView({ block: 'nearest' });
    });
  }
  document.addEventListener('click', function (e) {
    var f = e.target.closest && e.target.closest('[data-md-kind]');
    if (f) { mdFilter = { kind: f.getAttribute('data-md-kind'), year: f.getAttribute('data-md-year'), q: '' }; $('#mdQ').value = ''; loadMeetDiaries(); return; }
    var o = e.target.closest && e.target.closest('[data-md-open]');
    if (o) mdShow(o.getAttribute('data-md-open'));
  });
  document.addEventListener('submit', function (e) {
    if (e.target.id !== 'mdSearch') return;
    e.preventDefault();
    mdFilter = { kind: '', year: '', q: $('#mdQ').value.trim() };
    loadMeetDiaries();
  });
  function loadMeetCommitment() {
    var box = $('#mdCommit'), k = mdQuarterKey();
    $('#mdQuarter').textContent = k.replace('-', ' '); $('#mdQuarterH').textContent = k.replace('-', ' ');
    box.innerHTML = '<p class="muted">Loading…</p>';
    api('meetdiary_quarter&quarter=' + encodeURIComponent(k)).then(function (r) {
      if (!r.data || !r.data.ok) { box.innerHTML = '<p class="muted">Could not load the quarter.</p>'; return; }
      var rows = r.data.members || [];
      box.innerHTML = rows.length ? '<table class="sui-table"><caption class="av-sr">Commitment by member, ' + escapeHtml(k) + '</caption><thead><tr><th scope="col">Member</th><th scope="col">Meetings</th><th scope="col">Circle sessions</th><th scope="col">Tasks kept</th><th scope="col">Attendance</th><th scope="col">Commitment</th><th scope="col">CPI</th><th scope="col">Certificate</th></tr></thead><tbody>' +
        rows.map(function (m) {
          var pct = function (v) { return v === null ? '—' : v + '%'; };
          return '<tr><th scope="row">' + escapeHtml(m.name) + '</th><td>' + m.meetings.attended + ' of ' + m.meetings.expected + '</td><td>' + m.coi.attended + ' of ' + m.coi.expected +
            '</td><td>' + m.tasks.kept + ' of ' + m.tasks.due + '</td><td>' + pct(m.attendance_pct) + '</td><td>' + pct(m.commitment_pct) + '</td><td>' + m.cpi + '</td><td>' +
            (m.certificate ? escapeHtml(m.certificate) : (m.passed ? 'Due when the quarter ends' : 'Below 500')) + '</td></tr>';
        }).join('') + '</tbody></table>' : '<p class="muted">Nothing was expected of anyone in ' + escapeHtml(k) + '.</p>';
    });
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('#mdQPrev, #mdQNext');
    if (!b) return;
    var step = b.id === 'mdQPrev' ? -1 : 1;
    mdQ.q += step;
    if (mdQ.q < 1) { mdQ.q = 4; mdQ.y--; } else if (mdQ.q > 4) { mdQ.q = 1; mdQ.y++; }
    loadMeetCommitment();
  });
  /* Reference letters: the record first, then the letter (lib/ReferenceLetters.php, ADR 0036). */
  var refCur = null;
  /* ── Document register (lib/VerifyHub.php, ADR 0038) ── */
  var vdOpts = false, vdT = null;
  function vdLabel(map, k) { return (map && map[k]) || k; }
  var vdMaps = { issuers: {}, kinds: {} };
  function loadVdocs(q) {
    var box = $('#vdList');
    box.innerHTML = '<p class="muted">Loading…</p>';
    api('vdoc_list' + (q ? '&q=' + encodeURIComponent(q) : '')).then(function (r) {
      var d = r.data;
      if (!d || !d.ok) { box.innerHTML = '<p class="muted">Could not load the register.</p>'; return; }
      vdMaps = { issuers: d.issuers, kinds: d.kinds };
      $('#vdBase').textContent = String(d.base).replace(/^https?:\/\//, '');
      if (!vdOpts) {
        vdOpts = true;
        $('#vdIssuer').innerHTML = Object.keys(d.issuers).map(function (k) { return '<option value="' + escapeHtml(k) + '">' + escapeHtml(d.issuers[k]) + '</option>'; }).join('');
        $('#vdKind').innerHTML = Object.keys(d.kinds).map(function (k) { return '<option value="' + escapeHtml(k) + '">' + escapeHtml(d.kinds[k]) + '</option>'; }).join('');
        $('#vdIssued').value = new Date().toISOString().slice(0, 10);
      }
      var rows = d.documents || [];
      box.innerHTML = rows.length ? rows.map(function (x) {
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(x.title) + ' · ' + escapeHtml(x.holder) + '</div>' +
          '<div class="entry-meta">' + escapeHtml(x.serial) + ' · ' + escapeHtml(vdLabel(vdMaps.issuers, x.issuer)) + ' · issued ' + escapeHtml(x.issued_on) + ' · registered by ' + escapeHtml(x.created_by) +
          ' · <b>' + (x.status === 'valid' ? 'Valid' : 'Withdrawn') + '</b>' + (x.status !== 'valid' && x.revoke_reason ? ' (' + escapeHtml(x.revoke_reason) + ')' : '') + '</div></div><div class="entry-actions">' +
          '<button type="button" class="btn btn-outline btn-sm" data-vd-copy="' + escapeHtml(x.url) + '">Copy check link</button>' +
          (x.status === 'valid' ? ' <button type="button" class="btn btn-outline btn-sm" data-vd-withdraw="' + escapeHtml(x.serial) + '">Withdraw document</button>' : '') + '</div></div>';
      }).join('') : '<p class="muted">' + (q ? 'Nothing matches.' : 'No document has been registered yet.') + '</p>';
    });
  }
  function vdShowCheck(c) {
    var words = { found: '', not_found: 'No document has that code. Check it was typed exactly as printed.', bad_code: 'That is not a code any of our systems issues.',
      unavailable: 'The issuing site did not answer. Try again shortly.', limited: 'Too many checks. Try again in a few minutes.', empty: 'Type a code.' };
    if (c.result !== 'found') return '<p class="muted">' + escapeHtml(words[c.result] || 'Could not check.') + '</p>';
    var st = { valid: 'Valid', revoked: 'Withdrawn', void: 'Void', superseded: 'Replaced by a newer one' }[c.status] || c.status;
    return '<dl class="ps-stats"><div><dt>Status</dt><dd><b>' + escapeHtml(st) + '</b>' + (c.revoked_on ? ' on ' + escapeHtml(c.revoked_on) : '') + '</dd></div>' +
      '<div><dt>Issued by</dt><dd>' + escapeHtml(c.issuer) + '</dd></div><div><dt>What</dt><dd>' + escapeHtml(c.kind) + (c.title ? ': ' + escapeHtml(c.title) : '') + '</dd></div>' +
      '<div><dt>Holder</dt><dd>' + escapeHtml(c.holder || '—') + '</dd></div><div><dt>Issued</dt><dd>' + escapeHtml(c.issued_on || '—') + '</dd></div></dl>';
  }
  document.addEventListener('input', function (e) {
    if (!e.target || e.target.id !== 'vdQ') return;
    clearTimeout(vdT);
    var v = e.target.value.trim();
    vdT = setTimeout(function () { loadVdocs(v.length >= 2 ? v : ''); }, 250);
  });
  document.addEventListener('submit', function (e) {
    if (!e.target) return;
    if (e.target.id === 'vdCheckForm') {
      e.preventDefault();
      var out = $('#vdCheckOut');
      out.innerHTML = '<p class="muted">Checking…</p>';
      api('vdoc_check&code=' + encodeURIComponent($('#vdCheckCode').value)).then(function (r) {
        out.innerHTML = r.data && r.data.ok ? vdShowCheck(r.data.check) : '<p class="muted">Could not check.</p>';
      });
      return;
    }
    if (e.target.id !== 'vdForm') return;
    e.preventDefault();
    var msg = $('#vdMsg'), btn = $('#vdBtn');
    btn.disabled = true; msg.textContent = 'Registering…';
    post('vdoc_register', { issuer: $('#vdIssuer').value, kind: $('#vdKind').value, title: $('#vdTitle').value, holder: $('#vdHolder').value,
      holder_email: $('#vdEmail').value, issued_on: $('#vdIssued').value, signed_by: $('#vdSigned').value, reference: $('#vdRef').value, note: $('#vdNote').value }).then(function (r) {
      btn.disabled = false;
      var d = r.data || {};
      if (!d.ok) { msg.textContent = ''; toast(d.error || 'Could not register the document.', false); return; }
      msg.textContent = 'Registered.';
      $('#vdNew').innerHTML = '<p>Print this code and link on the document: <b class="av-num">' + escapeHtml(d.serial) + '</b><br><a href="' + escapeHtml(d.url) + '" target="_blank" rel="noopener">' + escapeHtml(d.url) + '</a></p>';
      ['#vdTitle', '#vdHolder', '#vdEmail', '#vdSigned', '#vdRef', '#vdNote'].forEach(function (k) { $(k).value = ''; });
      loadVdocs();
    });
  });
  document.addEventListener('click', function (e) {
    var c = e.target.closest && e.target.closest('[data-vd-copy]');
    if (c) {
      var u = c.getAttribute('data-vd-copy');
      if (navigator.clipboard) navigator.clipboard.writeText(u).then(function () { toast('Check link copied.'); }, function () { toast(u); });
      else toast(u);
      return;
    }
    var w = e.target.closest && e.target.closest('[data-vd-withdraw]');
    if (w) {
      var why = prompt('Why is this document withdrawn? It will show as withdrawn to anybody who checks it.');
      if (!why) return;
      post('vdoc_withdraw', { serial: w.getAttribute('data-vd-withdraw'), reason: why }).then(function (r) {
        var d = r.data || {};
        if (r.status === 202 || d.held) { toast('Sent for a second admin to approve.'); return; }
        if (!d.ok) { toast(d.error || 'Could not withdraw the document.', false); return; }
        toast('Withdrawn.');
        loadVdocs();
      });
    }
  });
  /* Partnerships: enquiries from /partner/ (lib/Partnerships.php, ADR 0048). */
  var pnOpen = {};
  /* Roles & reporting: appointments, membership status and the planning counts (lib/Appointments.php, ADR 0060). */
  var apMeta = null, apTimer = 0;
  function apOptions(sel, map, keep, first) {
    var cur = sel.value;
    sel.innerHTML = (first || '') + Object.keys(map).map(function (k) { return '<option value="' + escapeHtml(k) + '">' + escapeHtml(map[k]) + '</option>'; }).join('');
    if (keep) sel.value = cur;
  }
  function loadPeopleSummary() {
    api('people_summary').then(function (r) {
      var d = r.data, box = $('#pplSummary');
      if (!d || !d.ok) { box.innerHTML = '<p class="muted">Could not load the summary.</p>'; return; }
      var st = Object.keys(d.statuses).map(function (k) { return '<li><b>' + (d.status[k] || 0) + '</b> ' + escapeHtml(d.statuses[k]) + '</li>'; }).join('');
      var asp = d.aspirations, cats = Object.keys(asp.by_category).filter(function (k) { return asp.by_category[k]; })
        .sort(function (a, b) { return asp.by_category[b] - asp.by_category[a]; })
        .map(function (k) { return escapeHtml(d.categories[k]) + ' ' + asp.by_category[k]; }).join(' · ');
      var sk = (d.details.top_skills || []).map(function (t) { return escapeHtml(t.label) + ' ' + t.n; }).join(' · ');
      box.innerHTML = '<ul class="ppl-stats">' + st + '</ul>' +
        '<p class="tiny">' + d.returned_quarter + ' came back from inactive in the last 90 days. ' +
        d.appointments.people + ' people hold ' + d.appointments.active + ' roles; ' + d.appointments.no_supervisor + ' of those roles have nobody to report to.</p>' +
        '<p class="tiny"><b>Goals for ' + asp.year + ':</b> ' + asp.members + ' members set ' + asp.total + ' goals, ' + asp.achieved + ' achieved' + (cats ? ' · ' + cats : '') + '. <span class="muted">Members keep the words private; you only see the counts.</span></p>' +
        '<p class="tiny"><b>Profiles:</b> ' + d.details.with_details + ' members added education, availability and skills' + (sk ? ' · most listed: ' + sk : '') + '.</p>';
    });
  }
  function loadAppointments() {
    loadPeopleSummary();
    var box = $('#apList');
    box.innerHTML = '<p class="muted">Loading…</p>';
    var q = 'appt_list&status=' + encodeURIComponent($('#apStatus').value) + '&department=' + encodeURIComponent($('#apDept').value) +
      '&project_id=' + encodeURIComponent($('#apProj').value) + '&q=' + encodeURIComponent($('#apQ').value) + ($('#apNoBoss').checked ? '&no_supervisor=1' : '');
    api(q).then(function (r) {
      var d = r.data;
      if (!d || !d.ok) { box.innerHTML = '<p class="muted">Could not load the roles.</p>'; return; }
      if (!apMeta) {
        apMeta = d;
        apOptions($('#apDept'), d.departments, true, '<option value="">All departments</option>');
        apOptions($('#apFDept'), d.departments, false);
        apOptions($('#apKind'), d.kinds, false);
        var pj = {}; d.projects.forEach(function (p) { pj[p.id] = p.name; });
        apOptions($('#apProj'), pj, true, '<option value="">Any</option><option value="0">Organisation-wide</option>');
        apOptions($('#apFProj'), pj, false, '<option value="0">Organisation-wide</option>');
        var bySec = {};
        (d.roles || []).forEach(function (ro) { (bySec[ro.section] = bySec[ro.section] || []).push(ro); });
        $('#apRole').innerHTML = '<option value="">A role the directory does not have</option>' + Object.keys(d.role_sections || {}).map(function (k) {
          return '<optgroup label="' + escapeHtml(k + '. ' + d.role_sections[k]) + '">' + (bySec[k] || []).map(function (ro) {
            return '<option value="' + escapeHtml(ro.key) + '">' + escapeHtml(ro.title) + '</option>'; }).join('') + '</optgroup>';
        }).join('');
      }
      apDirectory(d);
      $('#apCounts').textContent = d.counts.active + ' current roles · ' + d.counts.people + ' people · ' + d.counts.no_supervisor + ' with nobody to report to';
      var rows = d.rows || [];
      if (!rows.length) { box.innerHTML = emptyHtml('No roles here.', 'Appoint someone, or check volunteer placements to bring them in.'); return; }
      box.innerHTML = rows.map(function (x) {
        var acts = x.status === 'active'
          ? '<button type="button" class="btn btn-outline btn-sm" data-ap-boss="' + x.id + '">Change who they report to</button> <button type="button" class="btn btn-outline btn-sm" data-ap-end="' + x.id + '">End role</button>'
          : '';
        return '<div class="entry-row"><div class="entry-info">' +
          '<div class="entry-title">' + escapeHtml(x.name) + ' · ' + escapeHtml(x.title) + ' <span class="badge published">' + escapeHtml(x.kind_label) + '</span>' + (x.role_title && x.role_title !== x.title ? ' <span class="badge published">' + escapeHtml(x.role_title) + '</span>' : '') + (x.review_due ? ' <span class="badge draft">Review due</span>' : '') + (x.past_end ? ' <span class="badge draft">Past its planned end</span>' : '') + (x.status === 'ended' ? ' <span class="badge draft">Ended</span>' : '') + '</div>' +
          '<div class="entry-meta">' + escapeHtml(x.department_label) + ' · ' + escapeHtml(x.project_name) + ' · ' + (x.reports_to_name ? 'reports to ' + escapeHtml(x.reports_to_name) : '<b>nobody to report to</b>') +
          ' · since ' + escapeHtml(x.starts_on || x.created_at.slice(0, 10)) + (x.ends_on ? ' · until ' + escapeHtml(x.ends_on) : '') + (x.source.indexOf('placement:') === 0 ? ' · from a volunteer placement' : '') + '</div>' +
          (x.duties ? '<p class="tiny" style="white-space:pre-wrap">' + escapeHtml(x.duties) + '</p>' : '') +
          (x.deliverables ? '<p class="tiny" style="white-space:pre-wrap"><b>Deliverables:</b> ' + escapeHtml(x.deliverables) + '</p>' : '') +
          (x.review_on ? '<p class="tiny muted">Review on ' + escapeHtml(x.review_on) + '</p>' : '') +
          (x.status === 'ended' ? '<p class="tiny muted">Ended ' + escapeHtml(x.ended_on) + ': ' + escapeHtml(x.end_reason) + '</p>' : '') +
          '</div><div class="entry-actions">' + acts + ' <button type="button" class="btn btn-outline btn-sm" data-ap-alumni="' + x.user_id + '" data-ap-name="' + escapeHtml(x.name) + '">Mark as alumni</button></div></div>';
      }).join('');
    });
  }
  /* The role directory: every function in the framework's catalogue, by section, with how many hold it now. */
  function apDirectory(d) {
    var roles = d.roles || [], vacant = roles.filter(function (ro) { return !ro.holders; }).length;
    $('#apDirSum').textContent = roles.length + ' roles · ' + vacant + ' vacant';
    var bySec = {};
    roles.forEach(function (ro) { (bySec[ro.section] = bySec[ro.section] || []).push(ro); });
    $('#apDir').innerHTML = Object.keys(d.role_sections || {}).map(function (k) {
      return '<h3 class="tiny" style="margin:12px 0 4px">' + escapeHtml(k + '. ' + d.role_sections[k]) + '</h3><ul class="ap-dir">' + (bySec[k] || []).map(function (ro) {
        return '<li><span>' + escapeHtml(ro.title) + (ro.authority ? ' <span class="muted tiny">(second admin approves)</span>' : '') + '<br><span class="muted tiny">' + escapeHtml(ro.duties) + '</span></span>' +
          '<span class="badge ' + (ro.holders ? 'published' : 'draft') + '">' + (ro.holders ? ro.holders + ' holding' : 'Vacant') + '</span></li>';
      }).join('') + '</ul>';
    }).join('');
  }
  /* The institutional dashboard (lib/PeopleDashboard.php, ADR 0064, 0065): counts only.
     Headline figures, then what needs attention (each a way into the screen that fixes
     it), then the four pillars. Rows that are zero are folded away, not listed. */
  function loadPeopleDash() {
    var box = $('#pdBody'); if (!box) return;
    api('people_dashboard').then(function (r) {
      var res = r.data;
      if (!res || !res.ok) { box.innerHTML = '<p class="muted">Could not load the dashboard.</p>'; return; }
      var d = res.d, n = function (v) { return (v | 0).toLocaleString('en-GB'); };
      var pct = function (a, b) { return b > 0 ? Math.round(100 * a / b) : 0; };
      var plural = function (k, one, many) { return n(k) + ' ' + (k === 1 ? one : many); };
      var total = d.members.total | 0, bs = d.members.by_status || {};
      var lively = (bs.active | 0) + (bs['new'] | 0) + (bs.returning | 0), statused = Object.keys(bs).reduce(function (a, k) { return a + (bs[k] | 0); }, 0);
      var can = function (t) { return t && roleAllows(t) ? t : ''; };
      var kpi = function (v, l, sub, go) { go = can(go); return '<' + (go ? 'button type="button" data-pd-go="' + go + '"' : 'div') + ' class="pd-kpi"><b>' + escapeHtml(String(v)) + '</b><span>' + escapeHtml(l) + '</span>' + (sub ? '<small>' + escapeHtml(sub) + '</small>' : '') + '</' + (go ? 'button' : 'div') + '>'; };
      var bars = function (label, rows, go) {
        var shown = rows.filter(function (x) { return (x[1] | 0) > 0; }), max = shown.reduce(function (a, x) { return Math.max(a, x[1] | 0); }, 0), hidden = rows.length - shown.length;
        if (!shown.length) return '<p class="muted tiny">' + escapeHtml(label) + ': none yet.</p>';
        return '<ul class="pd-bars" aria-label="' + escapeHtml(label) + '">' + shown.map(function (x) {
          return '<li><span class="pd-bar-l">' + escapeHtml(x[0]) + '</span><span class="pd-bar"><i style="width:' + Math.max(4, pct(x[1] | 0, max)) + '%"></i></span><b>' + n(x[1]) + '</b></li>';
        }).join('') + '</ul>' + (hidden ? '<p class="muted tiny">' + plural(hidden, 'other with none', 'others with none') + '.</p>' : '');
      };
      var att = [];
      if (d.tasks.overdue) att.push([plural(d.tasks.overdue, 'task is overdue', 'tasks are overdue'), 'Givers are told on the escalation ladder; see who is stuck.', 'peopledesk']);
      if (d.roles.no_supervisor) att.push([plural(d.roles.no_supervisor, 'role has', 'roles have') + ' nobody to report to', 'Name who each person answers to.', 'appointments']);
      if (d.cycles.needed) att.push([plural(d.cycles.needed, 'area needs', 'areas need') + ' a Cycle of Influence', 'Enough members share goals there and no cycle runs.', 'cycles']);
      if (d.cycles.circles > d.cycles.circles_in_cycles && d.cycles.open) att.push([plural(d.cycles.circles - d.cycles.circles_in_cycles, 'COI circle is', 'COI circles are') + ' in no cycle', 'Add each circle to the cycle of its area.', 'cycles']);
      if (bs.at_risk) att.push([plural(bs.at_risk, 'member is', 'members are') + ' going quiet', 'Reach them before they become inactive.', 'members']);
      var card = function (h, body) { return '<section class="side-card pd-card"><h2 class="cel-h2">' + escapeHtml(h) + '</h2>' + body + '</section>'; };
      var line = function (label, v) { return '<li><span>' + escapeHtml(label) + '</span><b>' + escapeHtml(String(v)) + '</b></li>'; };
      box.innerHTML =
        '<div class="pd-kpis">'
          + kpi(n(total), 'members', '+' + n(d.members.new_30) + ' in 30 days', 'members')
          + kpi(pct(lively, statused) + '%', 'active', n(lively) + ' of ' + n(statused) + ' with a status', 'members')
          + kpi(n(d.roles.people), 'people in roles', pct(d.roles.people, total) + '% of members', 'appointments')
          + kpi(n(d.cycles.members), 'in Cycles of Influence', n(d.cycles.vanguards_placed) + (d.cycles.vanguards_placed === 1 ? ' Vanguard' : ' Vanguards') + ' in COI circles', 'cycles')
          + kpi(d.tasks.open ? d.tasks.on_time_rate + '%' : '—', 'tasks on time', d.tasks.open ? n(d.tasks.overdue) + ' overdue of ' + n(d.tasks.open) + ' open' : 'No open tasks', '')
          + kpi(pct(d.alignment.affirmed_7, total) + '%', 'affirmed this week', n(d.alignment.affirmed_7) + ' members', 'engage')
        + '</div>'
        + (att.length ? '<section class="side-card pd-att" aria-labelledby="pdAttH"><h2 class="cel-h2" id="pdAttH">Needs attention</h2><ul>' + att.map(function (a) {
            return '<li><div><b>' + escapeHtml(a[0]) + '</b><br><span class="muted tiny">' + escapeHtml(a[1]) + '</span></div>' + (can(a[2]) ? '<button type="button" class="btn btn-outline btn-sm" data-pd-go="' + a[2] + '">Open ' + escapeHtml(((SECTIONS.sections || []).filter(function (x) { return x.id === a[2]; })[0] || {}).label || 'screen') + '</button>' : '') + '</li>';
          }).join('') + '</ul></section>' : '<p class="muted pd-ok">Nothing needs attention right now.</p>')
        + '<div class="pd-grid">'
        + card('Membership', bars('Members by status', Object.keys(res.statuses).map(function (k) { return [res.statuses[k], bs[k]]; }))
          + '<ul class="pd-lines">' + line('Joined in 30 days', n(d.members.new_30)) + line('Joined in 90 days', n(d.members.new_90)) + '</ul>')
        + card('Roles and responsibility', '<ul class="pd-lines">' + line('People in roles', n(d.roles.people)) + line('Roles held', n(d.roles.active)) + line('With nobody to report to', n(d.roles.no_supervisor)) + line('Directory roles vacant', n(d.roles.vacant_roles) + ' of ' + n(d.roles.catalogue)) + '</ul>'
          + '<h3 class="pd-h3">By department</h3>' + bars('Roles by department', Object.keys(res.departments).map(function (k) { return [res.departments[k], (d.roles.by_department || {})[k]]; }))
          + ((d.roles.by_project || []).length ? '<h3 class="pd-h3">By project</h3>' + bars('People by project', d.roles.by_project.map(function (p) { return [p.project, p.people]; })) : ''))
        + card('Development: COI, cycles and goals', '<ul class="pd-lines">' + line('Open Cycles of Influence', n(d.cycles.open)) + line('People in cycles', n(d.cycles.members)) + line('COI circles in a cycle', n(d.cycles.circles_in_cycles) + ' of ' + n(d.cycles.circles)) + line('Vanguards in COI circles', n(d.cycles.vanguards_placed)) + line('Members with goals for ' + d.goals.year, n(d.goals.members)) + '</ul>'
          + '<h3 class="pd-h3">Goals by area</h3>' + bars('Goals by area', Object.keys(res.categories).map(function (k) { return [res.categories[k], (d.goals.by_category || {})[k]]; })))
        + card('Work and contribution', '<ul class="pd-lines">' + line('Tasks completed in 30 days', n(d.tasks.done_30)) + line('Tasks open', n(d.tasks.open)) + line('Overdue', n(d.tasks.overdue))
          + line('Opportunities open', n(d.opportunities.open)) + line('Sign-ups in 30 days', n(d.opportunities.signups_30)) + line('Volunteer placements', n(d.volunteering.placements))
          + line('Volunteer hours in 30 days', n(d.volunteering.hours_30) + ' by ' + plural(d.volunteering.volunteers_30, 'person', 'people')) + line('Certificates in 30 days', n(d.training.certificates_30)) + line('Learners active in 30 days', n(d.training.learners_30)) + '</ul>'
          + '<p class="muted tiny">Portal tasks only. CACENTRE’s tasks are counted in CACENTRE’s console: they span several organisations.</p>')
        + '</div>';
    });
  }
  document.addEventListener('click', function (e) {
    var g = e.target.closest && e.target.closest('[data-pd-go]');
    if (g && g.getAttribute('data-pd-go')) activateTab(g.getAttribute('data-pd-go'));
  });
  /* Cycles of Influence (lib/Cycles.php, ADR 0063): where they are needed (counts only), forming, running, closing. */
  var CY = null, cyTimer = null;
  function loadCycles() {
    var box = $('#cyList'); if (!box) return;
    api('cycle_list').then(function (r) {
      var d = r.data;
      if (!d || !d.ok) { box.innerHTML = '<p class="muted">Could not load the cycles.</p>'; return; }
      CY = d;
      var cat = $('#cyCat');
      if (!cat.options.length) cat.innerHTML = Object.keys(d.categories).map(function (k) { return '<option value="' + k + '">' + escapeHtml(d.categories[k]) + '</option>'; }).join('');
      var sm = d.summary, stat = function (v, l) { return '<div class="eng-stat"><b>' + escapeHtml(String(v)) + '</b>' + escapeHtml(l) + '</div>'; };
      $('#cySum').innerHTML = '<div class="eng-stats">' + stat(sm.open, sm.open === 1 ? 'open cycle' : 'open cycles') + stat(sm.members, 'people in cycles')
        + stat(sm.circles_in_cycles + ' of ' + sm.circles, 'COI circles in a cycle') + stat(sm.vanguards_placed, sm.vanguards_placed === 1 ? 'Vanguard in circles' : 'Vanguards in circles') + '</div>';
      var need = (d.suggestions || []).filter(function (g) { return g.with_goals > 0 || g.cycles > 0; });
      $('#cySuggest').innerHTML = need.length ? '<div class="sui-scroll"><table class="sui-table" aria-label="Members with goals in each area"><thead><tr><th scope="col">Area</th><th scope="col" class="num">Members with goals</th><th scope="col" class="num">Not in a cycle</th><th scope="col" class="num">Open cycles</th><th scope="col"><span class="hv-sr">Action</span></th></tr></thead><tbody>'
        + need.map(function (g) {
          return '<tr><td>' + escapeHtml(g.label) + (g.suggest ? ' <span class="badge draft">A cycle is needed</span>' : '') + '</td><td class="num">' + g.with_goals + '</td><td class="num">' + g.not_in_cycle + '</td><td class="num">' + g.cycles + '</td>'
            + '<td>' + (g.suggest ? '<button type="button" class="btn btn-outline btn-sm" data-cy-form="' + g.category + '" data-cy-name="' + escapeHtml(g.example) + '">Form ' + escapeHtml(g.example) + ' cycle</button>' : '') + '</td></tr>';
        }).join('') + '</tbody></table></div>' + '<p class="muted tiny">Areas where no member has a goal and no cycle runs are left out.</p>'
        : '<p class="muted">No member has set goals for the year yet, so no area needs a cycle. Goals are set under My growth in the portal.</p>';
      var kinds = Object.keys(d.activities).map(function (k) { return '<option value="' + k + '">' + escapeHtml(d.activities[k]) + '</option>'; }).join('');
      var attach = d.attachable || [];
      var rows = d.rows || [];
      box.innerHTML = rows.length ? rows.map(function (c) {
        var open = c.status !== 'closed', circles = c.circles || [];
        var circ = circles.length ? '<ul class="cy-circles">' + circles.map(function (ci) {
          return '<li><div><b>' + escapeHtml(ci.name) + '</b> <span class="muted tiny">' + escapeHtml(ci.level_label) + '</span><br><span class="tiny">Lead ' + escapeHtml(ci.lead_name || '—') + ' · ' + ci.taken + ' of ' + ci.size + ' seats'
            + (ci.meets ? ' · meets ' + escapeHtml(ci.meets) : '') + '</span><br><span class="tiny muted">' + ci.held_90 + (ci.held_90 === 1 ? ' session' : ' sessions') + ' held in 90 days'
            + (ci.attendance === null ? '' : ' · ' + ci.attendance + '% attended') + (ci.next_session ? ' · next ' + escapeHtml(engDay(ci.next_session.slice(0, 10))) : '') + '</span></div>'
            + (open ? '<button type="button" class="btn btn-outline btn-sm" data-cy="detach" data-circle="' + ci.id + '">Take circle out</button>' : '') + '</li>';
        }).join('') + '</ul>' : '<p class="muted tiny">No COI circle in this cycle yet. Add the circles whose Vanguards share this area: their members are then in the cycle too.</p>';
        var held = circles.reduce(function (a, ci) { return a + ci.held_90; }, 0);
        var att = circles.filter(function (ci) { return ci.attendance !== null; });
        var attAvg = att.length ? Math.round(att.reduce(function (a, ci) { return a + ci.attendance; }, 0) / att.length) : null;
        return '<article class="side-card cy-sc" data-cy-id="' + c.id + '">'
          + '<header class="cy-sc-head"><h2 class="cel-h2">' + escapeHtml(c.name) + '</h2><span class="badge ' + (open ? 'published' : 'draft') + '">' + escapeHtml(c.status_label) + '</span> <span class="badge published">' + escapeHtml(c.category_label) + '</span></header>'
          + '<p>' + escapeHtml(c.purpose) + '</p>'
          + '<div class="eng-stats">' + stat(c.members, c.members === 1 ? 'person' : 'people') + stat(circles.length, circles.length === 1 ? 'COI circle' : 'COI circles')
          + stat(held, 'sessions in 90 days') + stat(attAvg === null ? '—' : attAvg + '%', 'attendance') + '</div>'
          + '<p class="tiny">' + (c.coordinator_name ? 'Coordinated by <b>' + escapeHtml(c.coordinator_name) + '</b>' : '<b>No coordinator yet.</b> A Lead of one of its circles is a good choice.') + (c.meets ? ' · the whole cycle meets ' + escapeHtml(c.meets) : '') + (c.invited ? ' · ' + c.invited + ' invited, not yet joined' : '') + '</p>'
          + '<h3 class="tiny cy-sub">COI circles</h3>' + circ
          + (open && attach.length ? '<form class="vd-row" data-cy-attach><label class="fld"><span>Add a COI circle</span><select name="circle">' + attach.map(function (ci) { return '<option value="' + ci.id + '">' + escapeHtml(ci.name + ' (' + (ci.lead_name || 'no lead') + ', ' + ci.level_label + ', ' + ci.taken + ' Vanguards)') + '</option>'; }).join('') + '</select></label><p><button type="submit" class="btn btn-outline btn-sm">Add circle to cycle</button></p></form>' : '')
          + (c.member_list && c.member_list.length ? '<details class="cy-more"><summary>People in the cycle (' + c.member_list.length + ')</summary><p class="tiny">' + c.member_list.map(function (m) { return escapeHtml(m.name); }).join(', ') + '</p></details>' : '')
          + (c.outcome ? '<p class="tiny"><b>Outcome (' + escapeHtml(c.closed_on) + '):</b> ' + escapeHtml(c.outcome) + '</p>' : '')
          + (open ? '<div class="cy-sc-actions"><button type="button" class="btn btn-outline btn-sm" data-cy="invite">Invite members with these goals</button> <button type="button" class="btn btn-outline btn-sm" data-cy="coord">Name coordinator</button></div>'
            + '<details class="cy-more"><summary>Record an activity</summary><form class="vd-row" data-cy-actform><label class="fld"><span>Kind</span><select name="kind">' + kinds + '</select></label><label class="fld"><span>Day</span><input type="date" name="on_day" /></label><label class="fld"><span>Title</span><input name="title" maxlength="160" required placeholder="e.g. Workshop: writing a funding proposal" /></label><p><button type="submit" class="btn btn-outline btn-sm">Record activity</button></p></form></details>'
            + '<details class="cy-more"><summary>Close the cycle</summary><form data-cy-closeform><label class="fld"><span>What did it achieve? (kept as its record)</span><textarea name="outcome" rows="2" maxlength="1500" required></textarea></label><p><button type="submit" class="btn btn-outline btn-sm">Close cycle</button></p></form></details>' : '')
          + '</article>';
      }).join('') : emptyHtml('No cycles yet.', 'Form one where members share goals, then add the COI circles that belong in it.');
    });
  }
  function cyLookup(nm) {
    return api('roster_list&page_size=2&q=' + encodeURIComponent(nm)).then(function (r) {
      var m = (r.data && r.data.members) || [];
      if (m.length !== 1) { toast(m.length ? 'More than one member matches. Type the full name.' : 'Nobody matches that name.', false); return null; }
      return m[0];
    });
  }
  document.addEventListener('input', function (e) {
    if (!e.target || e.target.id !== 'cyCo') return;
    var q = e.target.value.trim(), pick = $('#cyPick'); $('#cyCoId').value = '';
    clearTimeout(cyTimer);
    if (q.length < 2) { pick.innerHTML = ''; return; }
    cyTimer = setTimeout(function () {
      api('roster_list&page_size=8&q=' + encodeURIComponent(q)).then(function (r) {
        var m = (r.data && r.data.members) || [];
        pick.innerHTML = m.length ? m.map(function (u) { return '<button type="button" class="btn btn-outline btn-sm" data-cy-pick="' + u.id + '" data-cy-label="' + escapeHtml(u.name) + '">' + escapeHtml(u.name) + '</button>'; }).join(' ') : '<p class="muted tiny">Nobody matches.</p>';
      });
    }, 250);
  });
  function cyDone(r, ok) { var d = r.data || {}; d.ok ? (toast(typeof ok === 'function' ? ok(d) : ok), loadCycles()) : toast(d.error || 'Could not do that.', false); }
  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('#cyNewBtn,#cyCancel,[data-cy-form],[data-cy-pick],[data-cy]');
    if (!t) return;
    if (t.id === 'cyNewBtn' || t.id === 'cyCancel' || t.hasAttribute('data-cy-form')) {
      var f = $('#cyForm'), open = t.hasAttribute('data-cy-form') ? true : f.hidden;
      f.hidden = !open; $('#cyNewBtn').setAttribute('aria-expanded', open ? 'true' : 'false');
      if (t.hasAttribute('data-cy-form')) { $('#cyCat').value = t.getAttribute('data-cy-form'); $('#cyName').value = t.getAttribute('data-cy-name'); }
      if (open) $('#cyPurpose').focus();
      return;
    }
    if (t.hasAttribute('data-cy-pick')) { $('#cyCoId').value = t.getAttribute('data-cy-pick'); $('#cyCo').value = t.getAttribute('data-cy-label'); $('#cyPick').innerHTML = ''; return; }
    var id = +t.closest('[data-cy-id]').getAttribute('data-cy-id'), op = t.getAttribute('data-cy');
    if (op === 'invite') {
      ask('Invite the members whose goals are in this area?', 'Invite members', 'They are told the cycle has formed and can join it. You see only how many were told, never who.', 'Not now').then(function (yes) {
        if (yes) post('cycle_invite', { id: id }).then(function (r) { cyDone(r, function (d) { return d.invited ? d.invited + ' members told.' : 'Nobody new to tell.'; }); });
      });
    } else if (op === 'coord') {
      var nm = window.prompt('Who coordinates this cycle? Type their name.');
      if (nm) cyLookup(nm).then(function (m) { if (m) post('cycle_coordinator', { id: id, user_id: m.id }).then(function (r) { cyDone(r, m.name + ' coordinates it now.'); }); });
    } else if (op === 'detach') {
      ask('Take this circle out of the cycle?', 'Take circle out', 'The circle, its Lead and its Vanguards are untouched; they are no longer in this cycle.', 'Keep it').then(function (yes) {
        if (yes) post('cycle_circle_remove', { id: id, circle_id: +t.getAttribute('data-circle') }).then(function (r) { cyDone(r, 'Circle taken out of the cycle.'); });
      });
    }
  });
  document.addEventListener('submit', function (e) {
    var f = e.target; if (!f) return;
    var card = f.closest && f.closest('[data-cy-id]'), id = card ? +card.getAttribute('data-cy-id') : 0;
    if (f.hasAttribute('data-cy-attach')) { e.preventDefault(); post('cycle_circle_add', { id: id, circle_id: +f.circle.value }).then(function (r) { cyDone(r, 'Circle added. Its Lead and Vanguards are told.'); }); return; }
    if (f.hasAttribute('data-cy-actform')) { e.preventDefault(); post('cycle_activity', { id: id, kind: f.kind.value, on_day: f.on_day.value, title: f.title.value }).then(function (r) { cyDone(r, 'Recorded. Everyone in the cycle hears about meetings and assignments.'); }); return; }
    if (f.hasAttribute('data-cy-closeform')) { e.preventDefault(); post('cycle_close', { id: id, outcome: f.outcome.value }).then(function (r) { cyDone(r, 'Cycle closed. Its record is kept.'); }); return; }
    if (f.id !== 'cyForm') return;
    e.preventDefault();
    post('cycle_create', { category: $('#cyCat').value, name: $('#cyName').value, purpose: $('#cyPurpose').value, objectives: $('#cyObj').value,
      resources: $('#cyRes').value, meets: $('#cyMeets').value, coordinator_id: +($('#cyCoId').value || 0) }).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { toast(d.error || 'Could not form it.', false); return; }
      toast('Cycle formed. Add its COI circles and invite the members whose goals match.'); f.reset(); $('#cyCoId').value = ''; f.hidden = true; $('#cyNewBtn').setAttribute('aria-expanded', 'false'); loadCycles();
    });
  });
  /* Member search for the form: the member desk's own list, first eight matches. */
  function apSearch(input, hidden) {
    var q = input.value.trim(), pick = $('#apPick');
    hidden.value = '';
    if (q.length < 2) { pick.innerHTML = ''; return; }
    clearTimeout(apTimer);
    apTimer = setTimeout(function () {
      api('roster_list&page_size=8&q=' + encodeURIComponent(q)).then(function (r) {
        var m = (r.data && r.data.members) || [];
        pick.innerHTML = m.length ? m.map(function (u) {
          return '<button type="button" class="btn btn-outline btn-sm" data-ap-pick="' + u.id + '" data-ap-for="' + hidden.id + '" data-ap-label="' + escapeHtml(u.name) + '">' + escapeHtml(u.name) + (u.email ? ' <span class="muted tiny">' + escapeHtml(u.email) + '</span>' : '') + '</button>';
        }).join(' ') : '<p class="muted tiny">Nobody matches.</p>';
      });
    }, 250);
  }
  document.addEventListener('input', function (e) {
    var t = e.target;
    if (!t || !t.id) return;
    if (t.id === 'apWho') apSearch(t, $('#apWhoId'));
    else if (t.id === 'apBoss') apSearch(t, $('#apBossId'));
    else if (t.id === 'apQ') { clearTimeout(apTimer); apTimer = setTimeout(loadAppointments, 300); }
  });
  document.addEventListener('change', function (e) {
    var id = e.target && e.target.id;
    if (id === 'apDept' || id === 'apProj' || id === 'apStatus' || id === 'apNoBoss') loadAppointments();
    if (id === 'apKind') $('#apAuthNote').hidden = !(apMeta && apMeta.authority.indexOf(e.target.value) >= 0);
    if (id === 'apRole' && apMeta) {
      var ro = (apMeta.roles || []).filter(function (x) { return x.key === e.target.value; })[0];
      if (ro) {
        $('#apTitle').value = ro.title; $('#apKind').value = ro.kind; $('#apFDept').value = ro.department;
        if (!$('#apDuties').value.trim()) $('#apDuties').value = ro.duties;
        $('#apAuthNote').hidden = apMeta.authority.indexOf(ro.kind) < 0;
      }
    }
  });
  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('#apNewBtn,#apCancel,#apSyncBtn,[data-ap-pick],[data-ap-end],[data-ap-boss],[data-ap-alumni]');
    if (!t) return;
    if (t.id === 'apNewBtn' || t.id === 'apCancel') {
      var f = $('#apForm'), open = f.hidden;
      f.hidden = !open; $('#apNewBtn').setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) { $('#apStart').value = new Date().toISOString().slice(0, 10); $('#apWho').focus(); }
      return;
    }
    if (t.hasAttribute('data-ap-pick')) {
      var h = $('#' + t.getAttribute('data-ap-for'));
      h.value = t.getAttribute('data-ap-pick');
      (h.id === 'apWhoId' ? $('#apWho') : $('#apBoss')).value = t.getAttribute('data-ap-label');
      $('#apPick').innerHTML = '';
      $('#apWhoHint').textContent = 'Chosen: ' + t.getAttribute('data-ap-label');
      return;
    }
    if (t.id === 'apSyncBtn') {
      post('appt_sync', { apply: false }).then(function (r) {
        var d = r.data || {};
        if (!d.ok) { toast(d.error || 'Could not check placements.', false); return; }
        if (!d.add.length && !d.end.length) { toast('Every volunteer placement already has its role.'); return; }
        ask('Bring in ' + d.add.length + ' placements and end ' + d.end.length + ' finished ones?', 'Bring in placements',
          'Each active volunteer placement becomes a role in its project; a role whose placement ended is ended too.', 'Not now').then(function (yes) {
          if (!yes) return;
          post('appt_sync', { apply: true }).then(function (r2) { var d2 = r2.data || {}; d2.ok ? (toast('Placements brought in.'), loadAppointments()) : toast(d2.error || 'Could not bring them in.', false); });
        });
      });
      return;
    }
    if (t.hasAttribute('data-ap-end')) {
      var reason = window.prompt('Why is this role ending? (at least 5 characters, kept on their record)');
      if (reason === null) return;
      post('appt_end', { id: +t.getAttribute('data-ap-end'), reason: reason }).then(function (r) { var d = r.data || {}; d.ok ? (toast('Role ended.'), loadAppointments()) : toast(d.error || 'Could not end it.', false); });
      return;
    }
    if (t.hasAttribute('data-ap-boss')) {
      var nm = window.prompt('Who do they report to now? Type their name.');
      if (!nm) return;
      api('roster_list&page_size=2&q=' + encodeURIComponent(nm)).then(function (r) {
        var m = (r.data && r.data.members) || [];
        if (m.length !== 1) { toast(m.length ? 'More than one member matches. Type the full name.' : 'Nobody matches that name.', false); return; }
        post('appt_change', { id: +t.getAttribute('data-ap-boss'), patch: { reports_to: m[0].id } }).then(function (r2) {
          var d = r2.data || {}; d.ok ? (toast('They now report to ' + m[0].name + '.'), loadAppointments()) : toast(d.error || 'Could not change it.', false);
        });
      });
      return;
    }
    if (t.hasAttribute('data-ap-alumni')) {
      var note = window.prompt('Mark ' + t.getAttribute('data-ap-name') + ' as alumni & partner: what did they do, and when did they move on?');
      if (note === null) return;
      post('member_alumni', { user_id: +t.getAttribute('data-ap-alumni'), on: true, note: note }).then(function (r) {
        var d = r.data || {}; d.ok ? (toast(d.unchanged ? 'Already alumni.' : 'Marked as alumni.'), loadPeopleSummary()) : toast(d.error || 'Could not change it.', false);
      });
    }
  });
  document.addEventListener('submit', function (e) {
    if (!e.target || e.target.id !== 'apForm') return;
    e.preventDefault();
    if (!$('#apWhoId').value) { toast('Choose the member from the list under the name.', false); return; }
    post('appt_create', {
      user_id: +$('#apWhoId').value, reports_to: +($('#apBossId').value || 0), title: $('#apTitle').value, kind: $('#apKind').value,
      department: $('#apFDept').value, project_id: +$('#apFProj').value, starts_on: $('#apStart').value, ends_on: $('#apEnd').value, duties: $('#apDuties').value,
      role_key: $('#apRole').value, deliverables: $('#apDeliv').value, review_on: $('#apReview').value
    }).then(function (r) {
      var d = r.data || {};
      if (r.status === 202 && d.ok !== false) { toast('Kept for a second admin to approve.'); }
      else if (!d.ok) { toast(d.error || 'Could not appoint them.', false); return; }
      else toast('Appointed.');
      e.target.reset(); $('#apWhoId').value = ''; $('#apBossId').value = ''; $('#apWhoHint').textContent = '';
      e.target.hidden = true; $('#apNewBtn').setAttribute('aria-expanded', 'false');
      loadAppointments();
    });
  });
  function loadPartners() {
    var box = $('#pnList'), st = $('#pnStatus').value;
    box.innerHTML = '<p class="muted">Loading…</p>';
    api('partner_list&status=' + encodeURIComponent(st)).then(function (r) {
      var d = r.data;
      if (!d || !d.ok) { box.innerHTML = '<p class="muted">Could not load the enquiries.</p>'; return; }
      $('#pnTeam').textContent = d.team;
      $('#pnCounts').textContent = Object.keys(d.statuses).map(function (k) { return d.statuses[k] + ' ' + (d.counts[k] || 0); }).join(' · ');
      var waiting = (d.counts['new'] || 0) + (d.counts.talking || 0), b = $('#pnBadge');
      if (b) b.textContent = waiting ? String(waiting) : '';
      var rows = d.rows || [];
      if (!rows.length) { box.innerHTML = emptyHtml('No enquiries here.', st === 'open' ? 'Every partnership enquiry has been answered and closed.' : 'Choose another status to see more.'); return; }
      box.innerHTML = rows.map(function (x) {
        var o = x.owner, isOpen = x.status === 'new' || x.status === 'talking', acts = '';
        var who = !isOpen ? '' : (o && o.assignee ? (o.mine ? 'Yours' : 'Taken by ' + escapeHtml(o.assignee)) + ', due ' + escapeHtml(o.due_by) + (o.late ? ' · <b>late</b>' : '') : 'Nobody has taken it' + (o && o.late ? ' · <b>late</b>' : ''));
        if (x.own) acts = '<span class="muted tiny">You sent this enquiry. Somebody else handles it.</span>';
        else {
          if (isOpen && !(o && o.mine)) acts += '<button type="button" class="btn btn-primary btn-sm" data-pn-take="' + x.id + '">Take enquiry</button> ';
          acts += '<button type="button" class="btn btn-outline btn-sm" data-pn-toggle="' + x.id + '" aria-expanded="' + (pnOpen[x.id] ? 'true' : 'false') + '" aria-controls="pnBox' + x.id + '">' + (pnOpen[x.id] ? 'Hide conversation' : 'Answer or update') + '</button>';
        }
        var log = (x.log || []).map(function (l) {
          var what = { sent: 'Sent the enquiry', status: 'Status', note: 'Note (team only)', reply: 'Replied by email' }[l.kind] || l.kind;
          return '<li><span class="muted tiny">' + escapeHtml(l.at) + ' · ' + escapeHtml(l.by) + ' · ' + escapeHtml(what) + '</span>' + (l.text ? '<div style="white-space:pre-wrap">' + escapeHtml(l.text) + '</div>' : '') + '</li>';
        }).join('');
        var opts = Object.keys(d.statuses).map(function (k) { return '<option value="' + k + '"' + (k === x.status ? ' selected' : '') + '>' + escapeHtml(d.statuses[k]) + '</option>'; }).join('');
        var work = x.own ? '' : '<div id="pnBox' + x.id + '"' + (pnOpen[x.id] ? '' : ' hidden') + ' style="margin-top:10px">' +
          '<ol class="pn-log" style="padding-left:18px">' + log + '</ol>' +
          '<form data-pn-reply="' + x.id + '"><label class="fld"><span>Reply to ' + escapeHtml(x.contact_name) + ' by email</span><textarea name="text" rows="5" maxlength="4000" required></textarea></label><button type="submit" class="btn btn-primary btn-sm">Send reply</button></form>' +
          '<form data-pn-note="' + x.id + '"><label class="fld"><span>Note for the team (they never see it)</span><textarea name="text" rows="2" maxlength="1000" required></textarea></label><button type="submit" class="btn btn-outline btn-sm">Add note</button></form>' +
          '<form data-pn-status="' + x.id + '" class="vd-row"><label class="fld"><span>Status</span><select name="status">' + opts + '</select></label><label class="fld"><span>Why (needed to end it)</span><input name="note" maxlength="1000"></label><button type="submit" class="btn btn-outline btn-sm">Change status</button></form></div>';
        return '<div class="entry-row"><div class="entry-info">' +
          '<div class="entry-title">' + escapeHtml(x.org_name) + ' <span class="pill">' + escapeHtml(x.status_label) + '</span>' + (x.flagged ? ' <span class="pill">Spam check unsure</span>' : '') + '</div>' +
          '<div class="entry-meta">' + escapeHtml(x.ref) + ' · ' + escapeHtml(x.org_kind_label) + ' · ' + escapeHtml(x.initiative_label) + ' · ' + escapeHtml(x.created_at) + (who ? ' · ' + who : '') + '</div>' +
          '<p class="tiny"><b>' + escapeHtml(x.contact_name) + '</b>' + (x.contact_role ? ', ' + escapeHtml(x.contact_role) : '') + ' · <a href="mailto:' + escapeHtml(x.email) + '">' + escapeHtml(x.email) + '</a>' + (x.phone ? ' · ' + escapeHtml(x.phone) : '') +
          (x.website ? ' · <a href="' + escapeHtml(x.website) + '" target="_blank" rel="noopener noreferrer">website</a>' : '') + '</p>' +
          '<p class="tiny">Ways: ' + escapeHtml((x.ways_label || []).join(', ')) + '</p>' +
          '<p style="white-space:pre-wrap;margin:6px 0">' + escapeHtml(x.message) + '</p>' + work + '</div>' +
          '<div class="entry-actions">' + acts + '</div></div>';
      }).join('');
    });
  }
  document.addEventListener('change', function (e) { if (e.target && e.target.id === 'pnStatus') loadPartners(); });
  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('[data-pn-take],[data-pn-toggle]');
    if (!t) return;
    if (t.hasAttribute('data-pn-toggle')) { var id = +t.getAttribute('data-pn-toggle'); pnOpen[id] = !pnOpen[id]; loadPartners(); return; }
    post('partner_take', { id: +t.getAttribute('data-pn-take') }).then(function (r) {
      var d = r.data || {};
      d.ok ? (toast('It is yours, due ' + d.due_by + '.'), loadPartners()) : toast(d.error || 'Could not take it.', false);
    });
  });
  document.addEventListener('submit', function (e) {
    var f = e.target, kind = f && f.getAttribute && (f.hasAttribute('data-pn-reply') ? 'reply' : f.hasAttribute('data-pn-note') ? 'note' : f.hasAttribute('data-pn-status') ? 'status' : '');
    if (!kind) return;
    e.preventDefault();
    var id = +f.getAttribute('data-pn-' + kind), go;
    if (kind === 'status') go = Promise.resolve(true).then(function () { return post('partner_status', { id: id, status: f.elements.status.value, note: f.elements.note.value }); });
    else if (kind === 'note') go = post('partner_note', { id: id, text: f.elements.text.value });
    else go = ask('Send this reply by email?', 'Send reply', 'It goes to the person who wrote, from Afrovanguard, and stays on the enquiry.', 'Keep editing').then(function (yes) {
      return yes ? post('partner_reply', { id: id, text: f.elements.text.value }) : null;
    });
    go.then(function (r) {
      if (!r) return;
      var d = r.data || {};
      if (d.ok) { toast(kind === 'reply' ? 'Reply sent.' : kind === 'note' ? 'Note added.' : 'Status changed.'); pnOpen[id] = true; loadPartners(); }
      else toast(d.error || 'Could not save that.', false);
    });
  });
  /* Reviews: testimonies and the homepage wall (lib/Testimonials.php, ADR 0040). */
  function loadReviews() {
    var box = $('#rvList'), st = $('#rvStatus').value;
    box.innerHTML = '<p class="muted">Loading…</p>';
    api('reviews_list&status=' + encodeURIComponent(st)).then(function (r) {
      var d = r.data;
      if (!d || !d.ok) { box.innerHTML = '<p class="muted">Could not load the testimonies.</p>'; return; }
      $('#rvAuto').textContent = d.auto ? 'what it passes goes up at once' : 'everything waits for a person (REVIEWS_AUTO_PUBLISH is 0)';
      $('#rvCounts').textContent = Object.keys(d.statuses).map(function (k) { return d.statuses[k] + ' ' + (d.counts[k] || 0); }).join(' · ');
      if (d.google) $('#rvGoogle').textContent = 'Google reviews are set up. The wall asks Google at most once an hour.';
      var rows = d.rows || [];
      var aiWord = { pass: 'AI: genuine', review: 'AI: a person should read it', block: 'AI: spam or abuse', none: 'AI: not read' };
      box.innerHTML = rows.length ? rows.map(function (x) {
        var acts = '';
        if (x.own) acts = '<span class="muted tiny">Yours: another admin decides it.</span>';
        else {
          if (x.status !== 'published') acts += '<button type="button" class="btn btn-primary btn-sm" data-rv-act="publish" data-rv-id="' + x.id + '">Publish testimony</button> ';
          if (x.status === 'pending') acts += '<button type="button" class="btn btn-outline btn-sm" data-rv-act="reject" data-rv-id="' + x.id + '">Reject testimony</button> ';
          if (x.status === 'published') {
            acts += '<button type="button" class="btn btn-outline btn-sm" data-rv-act="' + (x.featured == 1 ? 'unfeature' : 'feature') + '" data-rv-id="' + x.id + '">' + (x.featured == 1 ? 'Take off homepage' : 'Feature on homepage') + '</button> ';
            acts += '<button type="button" class="btn btn-outline btn-sm" data-rv-act="hide" data-rv-id="' + x.id + '">Hide testimony</button> ';
          }
          acts += '<button type="button" class="btn btn-outline btn-sm" data-rv-erase="' + x.id + '">Erase testimony</button>';
        }
        return '<div class="entry-row"><div class="entry-info">' +
          '<div class="entry-title">' + escapeHtml(x.author_name) + ' about ' + (x.about_url ? '<a href="' + escapeHtml(x.about_url) + '" target="_blank" rel="noopener">' + escapeHtml(x.about) + '</a>' : escapeHtml(x.about)) +
          (x.rating > 0 ? ' · ' + '★★★★★'.slice(0, x.rating) : '') + '</div>' +
          '<p style="white-space:pre-wrap;margin:6px 0">' + escapeHtml(x.body) + '</p>' +
          (x.photo_url ? '<p><a href="' + escapeHtml(x.photo_url) + '" target="_blank" rel="noopener">See the picture</a></p>' : '') +
          '<div class="entry-meta">' + escapeHtml(x.author_email) + (x.author_line ? ' · ' + escapeHtml(x.author_line) : '') + ' · ' + escapeHtml(d.relations[x.relation] || x.relation) +
          ' · ' + escapeHtml(x.created_at) + ' · <b>' + escapeHtml(d.statuses[x.status] || x.status) + '</b>' + (x.featured == 1 ? ' · on the homepage' : '') + (x.owner_hidden == 1 ? ' · hidden by the person' : '') +
          '<br>' + escapeHtml(aiWord[x.ai_verdict] || x.ai_verdict) + (x.ai_notes ? ' (' + escapeHtml(x.ai_notes) + ')' : '') + (x.guard && x.guard !== 'pass' ? ' · form check: ' + escapeHtml(x.guard) : '') +
          (x.decided_by ? ' · decided by ' + escapeHtml(x.decided_by) + (x.decide_note ? ': ' + escapeHtml(x.decide_note) : '') : '') + '</div></div>' +
          '<div class="entry-actions">' + acts + '</div></div>';
      }).join('') : '<p class="muted">Nothing here.</p>';
    });
  }
  function loadWallPics() {
    var box = $('#rvPics');
    api('wall_pictures').then(function (r) {
      var pics = (r.data && r.data.pictures) || [];
      box.innerHTML = pics.map(function (p) {
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(p.caption || '(no caption)') + '</div><div class="entry-meta">' + escapeHtml(p.url) + (p.id ? '' : ' · default') + '</div></div>' +
          (p.id ? '<div class="entry-actions"><button type="button" class="btn btn-outline btn-sm" data-rv-pic-rm="' + p.id + '">Remove picture</button></div>' : '') + '</div>';
      }).join('');
    });
  }
  document.addEventListener('change', function (e) { if (e.target && e.target.id === 'rvStatus') loadReviews(); });
  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('[data-rv-act],[data-rv-erase],[data-rv-pic-rm],#rvGoogleBtn');
    if (!t) return;
    if (t.id === 'rvGoogleBtn') {
      t.disabled = true;
      post('google_reviews_test', {}).then(function (r) {
        t.disabled = false;
        var d = r.data || {};
        toast(d.ok ? 'Google answered: rating ' + d.rating + ' from ' + d.count + ' reviews; ' + d.shown + ' shown.' : (d.error || 'Google did not answer.'), !!d.ok);
      });
      return;
    }
    if (t.hasAttribute('data-rv-pic-rm')) {
      post('wall_picture_remove', { id: +t.getAttribute('data-rv-pic-rm') }).then(function (r) { r.data && r.data.ok ? (toast('Picture removed.'), loadWallPics()) : toast((r.data && r.data.error) || 'Could not remove it.', false); });
      return;
    }
    if (t.hasAttribute('data-rv-erase')) {
      var why = prompt('Why is this testimony erased? It cannot be brought back.');
      if (!why) return;
      post('review_erase', { id: +t.getAttribute('data-rv-erase'), reason: why }).then(function (r) {
        var d = r.data || {};
        if (r.status === 202 || d.held) { toast('Sent for a second admin to approve.'); return; }
        d.ok ? (toast('Erased.'), loadReviews()) : toast(d.error || 'Could not erase it.', false);
      });
      return;
    }
    var act = t.getAttribute('data-rv-act'), note = '';
    if (act === 'hide' || act === 'reject') { note = prompt(act === 'hide' ? 'Why does it come down? (for the record)' : 'Why is it rejected? (optional, for the record)') ; if (note === null) return; }
    post('review_decide', { id: +t.getAttribute('data-rv-id'), action: act, note: note }).then(function (r) {
      var d = r.data || {};
      d.ok ? (toast('Done.'), loadReviews()) : toast(d.error || 'Could not do that.', false);
    });
  });
  document.addEventListener('submit', function (e) {
    if (!e.target || e.target.id !== 'rvPicForm') return;
    e.preventDefault();
    var f = $('#rvPicFile').files[0], btn = $('#rvPicBtn');
    function add(url) {
      post('wall_picture_add', { url: url, caption: $('#rvPicCap').value }).then(function (r) {
        btn.disabled = false;
        if (r.data && r.data.ok) { toast('Picture added.'); e.target.reset(); loadWallPics(); } else toast((r.data && r.data.error) || 'Could not add it.', false);
      });
    }
    btn.disabled = true;
    if (f) uploadFile(f).then(function (r) { r.data && r.data.ok ? add(r.data.url) : (btn.disabled = false, toast((r.data && r.data.error) || 'Upload failed', false)); });
    else add($('#rvPicUrl').value.trim());
  });
  /* Gallery: the albums on /gallery/ (lib/Gallery.php, ADR 0042). */
  var glInits = [];
  function loadGallery() {
    var box = $('#glList');
    box.innerHTML = '<p class="muted">Loading…</p>';
    api('gallery_list').then(function (r) {
      var d = r.data;
      if (!d || !d.ok) { box.innerHTML = '<p class="muted">Could not load the albums.</p>'; return; }
      glInits = d.initiatives || [];
      var sel = $('#glInit');
      if (sel && !sel.options.length) sel.innerHTML = glInits.map(function (i) { return '<option value="' + escapeHtml(i.slug) + '">' + escapeHtml(i.name) + '</option>'; }).join('');
      var rows = d.albums || [];
      box.innerHTML = rows.length ? rows.map(function (a) {
        var pics = (a.photos || []).map(function (p) {
          return '<li class="gl-pic"><img src="' + escapeHtml(p.url) + '" alt="' + escapeHtml(p.alt) + '" loading="lazy" /><span class="tiny">' + escapeHtml(p.caption || p.alt) + '</span>' +
            '<button type="button" class="btn btn-outline btn-sm" data-gl-rmpic="' + p.id + '">Remove photo</button></li>';
        }).join('');
        var init = glInits.filter(function (i) { return i.slug === a.initiative; })[0];
        return '<section class="side-card" data-gl-album="' + a.id + '"><div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(a.title) + (a.hidden ? ' <span class="pill">Hidden</span>' : '') + '</div>' +
          '<div class="entry-meta">' + escapeHtml(init ? init.name : a.initiative) + (a.date ? ' · ' + escapeHtml(a.date) : '') + (a.place ? ' · ' + escapeHtml(a.place) : '') + ' · ' + a.count + ' photo' + (a.count === 1 ? '' : 's') + '</div></div>' +
          '<div class="entry-actions"><button type="button" class="btn btn-outline btn-sm" data-gl-edit="' + a.id + '">Edit album</button> ' +
          '<button type="button" class="btn btn-outline btn-sm" data-gl-hide="' + a.id + '" data-gl-to="' + (a.hidden ? '0' : '1') + '">' + (a.hidden ? 'Show album' : 'Hide album') + '</button></div></div>' +
          '<ul class="gl-pics">' + pics + '</ul>' +
          '<form class="vd-row" data-gl-add="' + a.id + '"><label class="fld"><span>Photo</span><input type="file" accept="image/jpeg,image/png,image/webp" /></label>' +
          '<label class="fld"><span>Or its address</span><input name="url" maxlength="500" placeholder="/Images/summer6.jpg" /></label>' +
          '<label class="fld"><span>What it shows (for people who cannot see it)</span><input name="alt" maxlength="300" required /></label>' +
          '<label class="fld"><span>Caption (optional)</span><input name="caption" maxlength="160" /></label>' +
          '<p><button type="submit" class="btn btn-outline btn-sm">Add photo</button></p></form></section>';
      }).join('') : '<p class="muted">No album yet.</p>';
      box._rows = rows;
    });
  }
  function glFill(a) {
    $('#glId').value = a ? a.id : '';
    $('#glTitle').value = a ? a.title : '';
    $('#glBlurb').value = a ? a.blurb : '';
    $('#glDate').value = a ? a.date : '';
    $('#glPlace').value = a ? a.place : '';
    $('#glInit').value = a ? a.initiative : 'org';
    $('#glSave').textContent = a ? 'Save album' : 'Make album';
    $('#glNew').hidden = !a;
  }
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f) return;
    if (f.id === 'glForm') {
      e.preventDefault();
      post('gallery_album_save', { id: +$('#glId').value || 0, title: $('#glTitle').value, blurb: $('#glBlurb').value, date: $('#glDate').value, place: $('#glPlace').value, initiative: $('#glInit').value }).then(function (r) {
        if (r.data && r.data.ok) { toast('Album saved.'); glFill(null); loadGallery(); } else toast((r.data && r.data.error) || 'Could not save the album.', false);
      });
      return;
    }
    if (!f.hasAttribute('data-gl-add')) return;
    e.preventDefault();
    var id = +f.getAttribute('data-gl-add'), file = f.querySelector('input[type=file]').files[0], btn = f.querySelector('button[type=submit]');
    function add(url) {
      post('gallery_photo_add', { album_id: id, url: url, alt: f.elements.alt.value, caption: f.elements.caption.value }).then(function (r) {
        btn.disabled = false;
        if (r.data && r.data.ok) { toast('Photo added.'); loadGallery(); } else toast((r.data && r.data.error) || 'Could not add the photo.', false);
      });
    }
    btn.disabled = true;
    if (file) uploadFile(file).then(function (r) { r.data && r.data.ok ? add(r.data.url) : (btn.disabled = false, toast((r.data && r.data.error) || 'Upload failed', false)); });
    else add(f.elements.url.value.trim());
  });
  document.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target.closest('[data-gl-edit],[data-gl-hide],[data-gl-rmpic],#glNew') : null;
    if (!t) return;
    if (t.id === 'glNew') { glFill(null); return; }
    if (t.hasAttribute('data-gl-edit')) {
      var a = ($('#glList')._rows || []).filter(function (x) { return String(x.id) === t.getAttribute('data-gl-edit'); })[0];
      if (a) { glFill(a); $('#glTitle').focus(); }
      return;
    }
    if (t.hasAttribute('data-gl-hide')) {
      post('gallery_album_hide', { id: +t.getAttribute('data-gl-hide'), hide: t.getAttribute('data-gl-to') === '1' }).then(function (r) {
        r.data && r.data.ok ? (toast('Done.'), loadGallery()) : toast((r.data && r.data.error) || 'Could not do that.', false);
      });
      return;
    }
    var picId = +t.getAttribute('data-gl-rmpic');
    ask('Take this photo out of the album?', 'Remove photo', 'It leaves the gallery straight away. The file itself stays in uploads.', 'Keep photo').then(function (yes) {
      if (!yes) return;
      post('gallery_photo_remove', { id: picId }).then(function (r) {
        r.data && r.data.ok ? (toast('Photo removed.'), loadGallery()) : toast((r.data && r.data.error) || 'Could not remove it.', false);
      });
    });
  });

  /* Project records: what goes on the public projects page (lib/PublicProjects.php, ADR 0042). */
  /* Project records: tabs by where each project stands, a checklist of what publishing needs,
     and the one action that fits. "Not public yet" holds every project nobody has published or
     asked about, the ones added here included, so each can be published from this screen. */
  var prTab = '', prFirst = true;
  function prChecks(list) {
    return '<ul class="pr-checks" aria-label="What publishing needs">' + (list || []).filter(function (c) { return c.key !== 'live' || !c.ok; }).map(function (c) {
      return '<li class="' + (c.ok ? 'is-ok' : 'is-no') + '"><span aria-hidden="true">' + (c.ok ? '✓' : '✗') + '</span> ' + escapeHtml(c.label) + '<span class="sr-only">' + (c.ok ? ': done' : ': missing') + '</span></li>';
    }).join('') + '</ul>';
  }
  function prN(n, one, many) { n = n || 0; return n + ' ' + (n === 1 ? one : many); }
  function prRow(x) {
    var c = x.counts || {}, acts = '';
    if (x.own) acts = '<span class="muted tiny">You are on this project, so another member of staff decides it.</span>';
    else {
      if (x.state !== 'published') acts += '<button type="button" class="btn btn-primary btn-sm" data-pr-verb="publish" data-pr-id="' + x.id + '"' + (x.ready ? ' disabled aria-describedby="prWhy' + x.id + '"' : '') + '>Publish record</button> ';
      if (x.state === 'asked') acts += '<button type="button" class="btn btn-outline btn-sm" data-pr-verb="return" data-pr-id="' + x.id + '">Send record back</button> ';
      if (x.state === 'published') acts += '<a class="btn btn-outline btn-sm" href="' + escapeHtml(x.url) + '" target="_blank" rel="noopener">Open record</a> <button type="button" class="btn btn-outline btn-sm" data-pr-verb="withdraw" data-pr-id="' + x.id + '">Withdraw record</button>';
    }
    /* Announcing the dates on the public calendar (lib/ProjectCalendar, ADR 0074): a published record is on it already. */
    if (!x.own && x.state !== 'published' && x.starts_on) acts += x.on_calendar
      ? '<button type="button" class="btn btn-outline btn-sm" data-pc-show="0" data-pr-id="' + x.id + '">Take off calendar</button> '
      : '<button type="button" class="btn btn-outline btn-sm" data-pc-show="1" data-pr-id="' + x.id + '">Show dates on calendar</button> ';
    /* Its cover photo, shown wherever it is listed with the events (lib/ProjectCalendar::setCover, ADR 0076). */
    if (!x.own) acts += '<button type="button" class="btn btn-outline btn-sm" data-pv-add="' + x.id + '">' + (x.cover_url ? 'Change cover photo' : 'Add cover photo') + '</button> '
      + (x.cover_url ? '<button type="button" class="btn btn-outline btn-sm" data-pv-remove="' + x.id + '">Remove cover photo</button> ' : '');
    /* Everybody can open the project behind the card; staff not on it can correct it (lib/ProjectReview). */
    acts += ' <button type="button" class="btn btn-outline btn-sm" data-pr-review="' + x.id + '" aria-expanded="false" aria-controls="prRev' + x.id + '">' + (x.own ? 'View project' : 'Review and edit') + '</button>';
    var when = x.starts_on ? (x.ends_on && x.ends_on !== x.starts_on ? x.starts_on + ' to ' + x.ends_on : 'from ' + x.starts_on) : '';
    var meta = [x.type_label ? x.type_label + ' project' : '', x.initiative, when, x.on_calendar && x.state !== 'published' ? 'Dates on the public calendar' : '', prN(c.people, 'person', 'people'), prN(c.events, 'event', 'events'), prN(c.reports, 'report', 'reports')].filter(Boolean).join(' · ');
    return '<article class="pr-card"><div class="pr-main">'
      + (x.cover_url ? '<img class="pr-cover" src="' + escapeHtml(x.cover_url) + '" alt="Cover photo of ' + escapeHtml(x.title) + '" loading="lazy" />' : '')
      + '<h3 class="pr-title">' + escapeHtml(x.title) + ' <span class="pill">' + escapeHtml(x.state_label) + '</span></h3>'
      + '<p class="pr-meta">' + escapeHtml(meta) + '</p>'
      + (x.summary ? '<p class="pr-sum">' + escapeHtml(x.summary.length > 220 ? x.summary.slice(0, 217) + '…' : x.summary) + '</p>' : '<p class="pr-sum muted">No summary yet.</p>')
      + (x.state === 'published' ? '' : prChecks(x.checks))
      + (x.ready ? '<p class="tiny muted" id="prWhy' + x.id + '">' + escapeHtml(x.ready) + ' Add it under Review and edit, or the lead can add it from their portal.</p>' : '')
      + (x.note ? '<p class="tiny muted">Last note: ' + escapeHtml(x.note) + (x.decided_by ? ' (' + escapeHtml(x.decided_by) + ')' : '') + '</p>' : '')
      + '</div><div class="pr-acts">' + acts + '</div><div class="pr-review" id="prRev' + x.id + '" hidden></div></article>';
  }
  /* ── Review and edit a project (lib/ProjectReview.php, ADR 0055) ── */
  var prOpt = {};
  function prOpts(map, cur) { return Object.keys(map).map(function (k) { return '<option value="' + escapeHtml(k) + '"' + (k === cur ? ' selected' : '') + '>' + escapeHtml(map[k]) + '</option>'; }).join(''); }
  function prReviewHtml(p) {
    var ro = p.own, dis = ro ? ' disabled' : '';
    var parents = '<option value="0">Across Afrovanguard</option>' + (prOpt.parents || []).map(function (o) { return '<option value="' + o.id + '"' + (o.id === p.parent_id ? ' selected' : '') + '>' + escapeHtml(o.name) + '</option>'; }).join('');
    var list = function (rows, fn, empty) { return rows.length ? '<ul class="pr-rv-l">' + rows.map(fn).join('') + '</ul>' : '<p class="muted tiny">' + empty + '</p>'; };
    return (ro ? '<p class="tiny muted">You are on this project, so you can look but not change it here. Change it from your portal (Work, then Projects).</p>' : '')
      + '<form class="pr-rv-form" data-pr-save="' + p.id + '"><h4>Details</h4><div class="vd-row">'
      + '<label class="fld"><span>Title</span><input name="title" maxlength="120" required value="' + escapeHtml(p.title) + '"' + dis + ' /></label>'
      + '<label class="fld"><span>Type</span><select name="kind"' + dis + '>' + (p.kind ? '' : '<option value="">Choose…</option>') + prOpts(prOpt.types || {}, p.kind) + '</select></label>'
      + '<label class="fld"><span>Expression</span><select name="parent_id"' + dis + '>' + parents + '</select></label></div>'
      + '<label class="fld"><span>Summary <span class="muted tiny">(' + (prOpt.summary_min || 60) + '+ characters to publish)</span></span><textarea name="summary" rows="4" maxlength="2000"' + dis + '>' + escapeHtml(p.summary) + '</textarea></label>'
      + '<div class="vd-row"><label class="fld"><span>Started</span><input type="date" name="starts_on" value="' + escapeHtml(p.starts_on) + '"' + dis + ' /></label>'
      + '<label class="fld"><span>Ended</span><input type="date" name="ends_on" value="' + escapeHtml(p.ends_on) + '"' + dis + ' /></label>'
      + '<label class="fld"><span>Place</span><input name="location" maxlength="120" value="' + escapeHtml(p.location) + '"' + dis + ' /></label>'
      + '<label class="fld"><span>Status</span><select name="status"' + dis + '><option value="active"' + (p.status === 'active' ? ' selected' : '') + '>Under way</option><option value="completed"' + (p.status === 'completed' ? ' selected' : '') + '>Completed</option></select></label></div>'
      + (ro ? '' : '<p><button type="submit" class="btn btn-primary btn-sm">Save changes</button></p>') + '</form>'
      + '<h4>Events</h4>' + list(p.events, function (ev) {
          return '<li><strong>' + escapeHtml(ev.title) + '</strong> <span class="muted tiny">' + escapeHtml([ev.kind_label, ev.on_date, ev.place, ev.attendance ? ev.attendance + ' came' : ''].filter(Boolean).join(' · ')) + '</span>'
            + (ro ? '' : ' <button type="button" class="btn btn-ghost btn-sm" data-pr-ev-del="' + ev.id + '" data-pr-id="' + p.id + '">Remove event</button>') + '</li>';
        }, 'No events yet. Publishing needs an event or a published report.')
      + (ro ? '' : '<form class="pr-rv-ev" data-pr-ev="' + p.id + '"><div class="vd-row">'
          + '<label class="fld"><span>Event</span><input name="title" maxlength="160" required placeholder="e.g. Carol concert night" /></label>'
          + '<label class="fld"><span>Kind</span><select name="kind">' + prOpts(prOpt.event_kinds || {}, 'other') + '</select></label>'
          + '<label class="fld"><span>Date</span><input type="date" name="on_date" required /></label>'
          + '<label class="fld"><span>Place</span><input name="place" maxlength="160" /></label>'
          + '<label class="fld"><span>How many came</span><input type="number" name="attendance" min="0" max="100000" /></label></div>'
          + '<label class="fld"><span>What happened (optional)</span><textarea name="summary" rows="2" maxlength="3000"></textarea></label>'
          + '<p><button type="submit" class="btn btn-outline btn-sm">Add event</button></p></form>')
      + '<h4>People</h4>' + list(p.people, function (x) { return '<li>' + escapeHtml(x.name) + ' <span class="muted tiny">' + escapeHtml(x.role) + '</span></li>'; }, 'Nobody is on it.')
      + '<h4>Partners</h4>' + list(p.partners, function (x) {
          return '<li>' + (x.logo ? '<img src="' + escapeHtml(x.logo) + '" alt="" class="pr-rv-logo" width="28" height="28" loading="lazy" /> ' : '')
            + escapeHtml(x.name) + ' <span class="muted tiny">' + escapeHtml([x.kind, x.contribution].filter(Boolean).join(' · ')) + '</span>'
            + (ro ? '' : ' <button type="button" class="btn btn-ghost btn-sm" data-pr-logo="' + escapeHtml(x.name) + '" data-pr-id="' + p.id + '">' + (x.logo ? 'Change logo' : 'Add logo') + '</button>'
              + (x.logo ? ' <button type="button" class="btn btn-ghost btn-sm" data-pr-logo-del="' + escapeHtml(x.name) + '" data-pr-id="' + p.id + '">Remove logo</button>' : '')) + '</li>';
        }, 'No partners listed.')
      + '<h4>Evidence</h4>' + list(p.evidence, function (x) {
          var safe = /^(https:\/\/|\/)/.test(x.url);
          return '<li>' + (x.kind === 'photo' && safe ? '<img src="' + escapeHtml(x.url) + '" alt="" class="pr-rv-thumb" loading="lazy" /> ' : '')
            + (safe ? '<a href="' + escapeHtml(x.url) + '" target="_blank" rel="noopener">' + escapeHtml(x.caption || ({ photo: 'Photo', document: 'Document', link: 'Link' }[x.kind] || 'Evidence')) + '</a>' : escapeHtml(x.caption))
            + ' <span class="muted tiny">' + escapeHtml([x.date, x.public ? 'On the public record' : 'Not public'].join(' · ')) + '</span>'
            + (ro ? '' : ' <button type="button" class="btn btn-ghost btn-sm" data-pr-evi="' + x.id + '" data-pr-id="' + p.id + '" data-pr-kind="' + escapeHtml(x.kind) + '" data-pr-show="' + (x.public ? '0' : '1') + '">'
              + (x.public ? 'Take off the public record' : 'Show on the public record') + '</button>') + '</li>';
        }, 'No evidence added.')
      + '<h4>Reports</h4>' + list(p.reports, function (x) { return '<li>' + escapeHtml(x.title) + ' <span class="muted tiny">' + escapeHtml(x.status === 'published' ? 'Published' : 'Draft') + '</span></li>'; }, 'No reports.');
  }
  function prReviewLoad(id) {
    var box = $('#prRev' + id); if (!box) return;
    box.innerHTML = '<p class="muted">Loading the project…</p>';
    return api('project_view&id=' + id).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">' + escapeHtml(d.error || 'Could not open the project.') + '</p>'; return; }
      prOpt = { parents: d.parents, types: d.types, event_kinds: d.event_kinds, summary_min: d.summary_min };
      box.innerHTML = prReviewHtml(d.project);
    });
  }
  /* After a change: the list again (checks, counts), with this project opened again. */
  function prReviewDone(id, msg) {
    toast(msg, true);
    var reopen = function () { var b = document.querySelector('[data-pr-review="' + id + '"]'); if (!b) return; b.setAttribute('aria-expanded', 'true'); $('#prRev' + id).hidden = false; prReviewLoad(id); };
    var keep = prTab; loadRecords(keep); setTimeout(reopen, 700);
  }
  document.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target.closest('[data-pr-review]') : null;
    if (t) {
      var id = +t.getAttribute('data-pr-review'), box = $('#prRev' + id), open = box.hidden;
      box.hidden = !open; t.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) prReviewLoad(id);
      return;
    }
    /* A partner's logo: one image for the organisation, on every record it partners. */
    var lg = e.target && e.target.closest ? e.target.closest('[data-pr-logo],[data-pr-logo-del]') : null;
    if (lg) {
      var lpid = +lg.getAttribute('data-pr-id'), lname = lg.getAttribute('data-pr-logo') || lg.getAttribute('data-pr-logo-del');
      var setLogo = function (url) {
        return post('partner_logo_set', { name: lname, url: url }).then(function (r) {
          var d3 = r.data || {};
          if (d3.ok) prReviewDone(lpid, url ? 'Logo set for ' + lname + ' on every record it partners.' : 'Logo removed.');
          else toast(d3.error || 'Could not change the logo.', false);
        });
      };
      if (lg.hasAttribute('data-pr-logo-del')) {
        ask('Remove the logo for ' + lname + '?', 'Remove logo', 'Every record it partners shows its initials again.', 'Keep it').then(function (yes) { if (yes) setLogo(''); });
        return;
      }
      var fi = document.createElement('input'); fi.type = 'file'; fi.accept = 'image/png,image/jpeg,image/webp,image/svg+xml';
      fi.addEventListener('change', function () {
        if (!fi.files || !fi.files[0]) return;
        toast('Uploading the logo…', true);
        uploadFile(fi.files[0]).then(function (r) { r.data && r.data.ok ? setLogo(r.data.url) : toast((r.data && r.data.error) || 'Upload failed', false); });
      });
      fi.click();
      return;
    }
    var sv = e.target && e.target.closest ? e.target.closest('[data-pr-evi]') : null;
    if (sv) {
      var spid = +sv.getAttribute('data-pr-id'), seid = +sv.getAttribute('data-pr-evi'), show = sv.getAttribute('data-pr-show') === '1';
      var send = function (consent, guardian) {
        return post('project_staff_evidence', { id: spid, evidence_id: seid, show: show, consent: consent, guardian: guardian }).then(function (r) {
          var d2 = r.data || {};
          if (d2.ok) { prReviewDone(spid, show ? 'Shown on the public record.' : 'Taken off the public record.'); return; }
          if (d2.code === 'guardian_consent') {
            ask('A child is recognised in this photo. Did their parent or guardian agree to it being shown publicly?', 'Yes, show the photo', 'The audit trail records that you confirmed it.', 'Keep it private').then(function (yes) { if (yes) send(true, true); });
            return;
          }
          toast(d2.error || 'Could not change it.', false);
        });
      };
      if (!show) { send(false, false); return; }
      if (sv.getAttribute('data-pr-kind') !== 'photo') { send(false, false); return; }
      ask('Did everyone recognisable in this photo agree to being shown, and a parent or guardian for any child?', 'Yes, show the photo', 'It appears on the public record. The audit trail records that you confirmed consent.', 'Keep it private').then(function (yes) { if (yes) send(true, false); });
      return;
    }
    var d = e.target && e.target.closest ? e.target.closest('[data-pr-ev-del]') : null;
    if (d) {
      var pid = +d.getAttribute('data-pr-id'), eid = +d.getAttribute('data-pr-ev-del');
      ask('Remove this event from the project?', 'Remove event', 'It goes from the project and from the public record if published. The audit trail keeps who removed it.', 'Keep it').then(function (yes) {
        if (!yes) return;
        post('project_staff_event_remove', { id: pid, event_id: eid }).then(function (r) { r.data && r.data.ok ? prReviewDone(pid, 'Event removed.') : toast((r.data && r.data.error) || 'Could not remove it.', false); });
      });
    }
  });
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (!f || !f.matches) return;
    if (f.matches('[data-pr-save]')) {
      e.preventDefault();
      var id = +f.getAttribute('data-pr-save'), el = f.elements;
      var project = { title: el.title.value, kind: el.kind.value, parent_id: +el.parent_id.value, summary: el.summary.value, starts_on: el.starts_on.value, ends_on: el.ends_on.value, location: el.location.value, status: el.status.value };
      post('project_staff_save', { id: id, project: project }).then(function (r) { r.data && r.data.ok ? prReviewDone(id, 'Changes saved.') : toast((r.data && r.data.error) || 'Could not save.', false); });
    } else if (f.matches('[data-pr-ev]')) {
      e.preventDefault();
      var pid = +f.getAttribute('data-pr-ev'), v = f.elements;
      var ev = { title: v.title.value, kind: v.kind.value, on_date: v.on_date.value, place: v.place.value, attendance: +v.attendance.value || 0, summary: v.summary.value };
      post('project_staff_event_save', { id: pid, event: ev }).then(function (r) { r.data && r.data.ok ? prReviewDone(pid, 'Event added.') : toast((r.data && r.data.error) || 'Could not add it.', false); });
    }
  });
  var PR_EMPTY = { draft: 'Every project is published or waiting for review.', asked: 'Nobody is waiting for a decision.', published: 'Nothing is published yet.', returned: 'Nothing has been sent back.', withdrawn: 'Nothing has been withdrawn.' };
  function loadRecords(tab) {
    if (tab) prTab = tab;
    var box = $('#prList');
    box.innerHTML = '<p class="muted">Loading…</p>';
    api('project_records&state=' + encodeURIComponent(prTab || 'asked')).then(function (r) {
      var d = r.data;
      if (!d || !d.ok) { box.innerHTML = '<p class="muted">Could not load the projects.</p>'; return; }
      var n = d.counts || {};
      /* First visit: open where the work is, waiting for review first, then not public yet. */
      if (prFirst && !prTab) { prFirst = false; prTab = n.asked ? 'asked' : (n.draft ? 'draft' : 'published'); if (prTab !== 'asked') { loadRecords(); return; } }
      prFirst = false; if (!prTab) prTab = 'asked';
      $('#prTabs').innerHTML = Object.keys(d.tabs || {}).map(function (k) {
        var on = k === prTab;
        return '<button type="button" role="tab" class="pr-tab' + (on ? ' is-on' : '') + '" aria-selected="' + on + '" data-pr-tab="' + k + '">' + escapeHtml(d.tabs[k]) + ' <span class="pr-n">' + (n[k] || 0) + '</span></button>';
      }).join('');
      var rows = d.rows || [];
      box.innerHTML = rows.length ? rows.map(prRow).join('') : '<p class="muted pr-empty">' + escapeHtml(PR_EMPTY[prTab] || 'Nothing here.') + '</p>';
    });
  }
  document.addEventListener('click', function (e) { var t = e.target && e.target.closest ? e.target.closest('[data-pr-tab]') : null; if (t) loadRecords(t.getAttribute('data-pr-tab')); });
  /* Adding a project from the Studio (lib/WorkProjects::createFor): staff name its lead. */
  var paLoaded = false, paTimer = 0, paTeamTimer = 0, paRowN = 0;
  var paOpt = { event_kinds: {}, partner_kinds: {}, team_max: 30, events_max: 20, evidence_max: 20, summary_min: 60 }, paTeam = {}, paKind = '';
  /* What publishing needs, ticked as the form fills, so "Publish when added" is offered only when it will work. */
  function paReadyCheck() {
    var f = $('#paForm'); if (!f) return;
    var sum = f.elements.summary.value.trim().length;
    var ev = [].some.call($('#paEvents').querySelectorAll('.pa-row'), function (row) { return row.querySelector('[data-k=title]').value.trim() && row.querySelector('[data-k=on_date]').value; });
    $('#paSumCount').textContent = sum;
    var ok = { summary: sum >= paOpt.summary_min, done: ev };
    [].forEach.call(document.querySelectorAll('#paReady [data-check]'), function (el) { el.classList.toggle('is-ok', !!ok[el.getAttribute('data-check')]); });
    var all = ok.summary && ok.done, cb = $('#paPublish');
    cb.disabled = !all; if (!all) cb.checked = false;
    $('#paSubmit').textContent = cb.checked ? 'Add and publish project' : 'Add project';
    var done = f.elements.status.value === 'completed';
    $('#paStatusHelp').hidden = !done || !!f.elements.ends_on.value; $('#paEndsNote').textContent = done ? 'needed' : 'optional';
  }
  document.addEventListener('input', function (e) { if (e.target && e.target.closest && e.target.closest('#paForm')) paReadyCheck(); });
  document.addEventListener('change', function (e) { if (e.target && e.target.closest && e.target.closest('#paForm')) paReadyCheck(); });
  function paToggle(open) {
    var f = $('#paForm'); if (!f) return;
    f.hidden = !open; $('#paOpen').setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open && !paLoaded) {
      paLoaded = true;
      api('project_add_options').then(function (r) {
        var sel = $('#paParent');
        ((r.data && r.data.parents) || []).forEach(function (p) { var o = document.createElement('option'); o.value = p.id; o.textContent = p.name; sel.appendChild(o); });
        if (r.data && r.data.ok) ['event_kinds', 'partner_kinds', 'team_max', 'events_max', 'evidence_max', 'summary_min'].forEach(function (k) { if (r.data[k] != null) paOpt[k] = r.data[k]; });
        [].forEach.call(document.querySelectorAll('.pa-sum-min'), function (el) { el.textContent = paOpt.summary_min; });
        paReadyCheck();
      });
    }
    if (open) f.elements.title.focus();
  }
  function paOptions(map, chosen) {
    return Object.keys(map).map(function (k) { return '<option value="' + escapeHtml(k) + '"' + (k === chosen ? ' selected' : '') + '>' + escapeHtml(map[k]) + '</option>'; }).join('');
  }
  /* Each partner and event is a row of its own, numbered for whoever reads the form aloud. */
  function paRenumber(box, word) {
    [].forEach.call(box.querySelectorAll('.pa-row'), function (row, i) {
      row.querySelector('h3').textContent = word + ' ' + (i + 1);
      row.querySelector('[data-pa-remove]').textContent = 'Remove ' + word.toLowerCase() + ' ' + (i + 1);
    });
  }
  function paAddPartner() {
    var n = ++paRowN, box = $('#paPartners'), row = document.createElement('div');
    row.className = 'pa-row'; row.setAttribute('data-pa-partner', '');
    row.innerHTML = '<h3></h3>'
      + '<label class="fld"><span>Name</span><input data-k="name" maxlength="160" required></label>'
      + '<label class="fld"><span>What they are</span><select data-k="kind">' + paOptions(paOpt.partner_kinds, 'organisation') + '</select></label>'
      + '<label class="fld"><span>Website (optional)</span><input data-k="url" type="url" maxlength="500" placeholder="https://"></label>'
      + '<label class="fld pa-wide"><span>What they gave (optional)</span><input data-k="contribution" maxlength="300" placeholder="e.g. Hosted the workshop and fed 60 children"></label>'
      + '<div><button type="button" class="btn btn-outline btn-sm" data-pa-remove></button></div>';
    box.appendChild(row); paRenumber(box, 'Partner'); row.querySelector('[data-k="name"]').focus();
  }
  function paAddEvent() {
    var box = $('#paEvents');
    if (box.querySelectorAll('.pa-row').length >= paOpt.events_max) { toast('Add at most ' + paOpt.events_max + ' events here; the team can add more.', false); return; }
    var row = document.createElement('div');
    row.className = 'pa-row'; row.setAttribute('data-pa-event', '');
    row.innerHTML = '<h3></h3>'
      + '<label class="fld"><span>Title</span><input data-k="title" maxlength="160" required></label>'
      + '<label class="fld"><span>Kind</span><select data-k="kind">' + paOptions(paOpt.event_kinds, 'outreach') + '</select></label>'
      + '<label class="fld"><span>Date</span><input data-k="on_date" type="date" required max="' + new Date().toISOString().slice(0, 10) + '"></label>'
      + '<label class="fld"><span>Place (optional)</span><input data-k="place" maxlength="160"></label>'
      + '<label class="fld"><span>How many came (optional)</span><input data-k="attendance" type="number" min="0" max="100000" inputmode="numeric"></label>'
      + '<label class="fld pa-wide"><span>What happened (optional)</span><textarea data-k="summary" rows="2" maxlength="3000"></textarea></label>'
      + '<div><button type="button" class="btn btn-outline btn-sm" data-pa-remove></button></div>';
    box.appendChild(row); paRenumber(box, 'Event'); row.querySelector('[data-k="title"]').focus();
  }
  function paRows(sel) {
    return [].map.call(document.querySelectorAll(sel), function (row) {
      var o = {}; [].forEach.call(row.querySelectorAll('[data-k]'), function (el) { o[el.getAttribute('data-k')] = el.value; });
      if (o.attendance !== undefined) o.attendance = +o.attendance || 0;
      return o;
    });
  }
  /* The type decides the form: Solo hides the team and partners (nobody else did it). */
  function paHasOthers() { return Object.keys(paTeam).length > 0 || $('#paPartners').querySelectorAll('.pa-row').length > 0; }
  function paApplyKind(kind) {
    paKind = kind;
    var solo = kind === 'solo';
    $('#paTeamSet').hidden = solo; $('#paPartnerSet').hidden = solo;
  }
  document.addEventListener('change', function (e) {
    if (!e.target || e.target.name !== 'kind' || !e.target.closest || !e.target.closest('#paForm')) return;
    var want = e.target.value, was = paKind;
    if (want === 'solo' && paHasOthers()) {
      ask('Make it a solo project?', 'Take them off', 'A solo project is one member\'s work on their own, so the team and partners you added come off it.', 'Keep them').then(function (yes) {
        if (!yes) { var back = document.querySelector('#paForm input[name=kind][value="' + (was || 'collaborative') + '"]'); if (back) back.checked = true; return; }
        paTeam = {}; paTeamDraw(); $('#paPartners').innerHTML = ''; paApplyKind('solo');
      });
      return;
    }
    paApplyKind(want);
  });
  /* Evidence: a photo or document (a file) or a link, each with a caption. */
  var PA_EV = { photo: ['Photo', 'image/jpeg,image/png,image/webp'], document: ['Document', 'application/pdf'], link: ['Link', ''] };
  function paRenumberEv() {
    [].forEach.call($('#paEvidence').querySelectorAll('.pa-row'), function (row, i) {
      var w = PA_EV[row.getAttribute('data-pa-ev')][0];
      row.querySelector('h3').textContent = 'Evidence ' + (i + 1) + ': ' + w.toLowerCase();
      row.querySelector('[data-pa-remove]').textContent = 'Remove evidence ' + (i + 1);
    });
  }
  function paAddEvidence(kind) {
    var box = $('#paEvidence');
    if (box.querySelectorAll('.pa-row').length >= paOpt.evidence_max) { toast('Add at most ' + paOpt.evidence_max + ' pieces of evidence here; the team can add more.', false); return; }
    var row = document.createElement('div');
    row.className = 'pa-row'; row.setAttribute('data-pa-ev', kind);
    row.innerHTML = '<h3></h3>'
      + (kind === 'link'
        ? '<label class="fld pa-wide"><span>Address</span><input data-k="url" type="url" maxlength="500" placeholder="https://" required></label>'
        : '<label class="fld pa-wide"><span>File</span><input data-k="file" type="file" accept="' + PA_EV[kind][1] + '" required></label>')
      + '<label class="fld pa-wide"><span>Caption (optional)</span><input data-k="caption" maxlength="300"></label>'
      + '<div><button type="button" class="btn btn-outline btn-sm" data-pa-remove></button></div>';
    box.appendChild(row); paRenumberEv(); row.querySelector('input').focus();
  }
  function paTeamDraw() {
    var ul = $('#paTeam'), ids = Object.keys(paTeam);
    ul.innerHTML = ids.map(function (id) {
      return '<li>' + escapeHtml(paTeam[id]) + ' <button type="button" class="pa-x" data-pa-unteam="' + id + '" aria-label="Remove ' + escapeHtml(paTeam[id]) + '" title="Remove ' + escapeHtml(paTeam[id]) + '">&times;</button></li>';
    }).join('');
    ul.hidden = !ids.length;
  }
  function paReset() {
    $('#paForm').reset(); paSetLead(0, ''); $('#paLeads').innerHTML = '';
    $('#paPartners').innerHTML = ''; $('#paEvents').innerHTML = ''; $('#paEvidence').innerHTML = ''; $('#paTeamFound').innerHTML = ''; paTeam = {}; paTeamDraw(); paApplyKind(''); paReadyCheck();
  }
  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;
    if (t.closest('#paOpen')) paToggle(true);
    else if (t.closest('#paCancel') || t.closest('#paClose')) { paReset(); paToggle(false); $('#paOpen').focus(); }
    else if (t.closest('#paAddPartner')) paAddPartner();
    else if (t.closest('#paAddEvent')) paAddEvent();
    else if (t.closest('[data-pa-add-ev]')) paAddEvidence(t.closest('[data-pa-add-ev]').getAttribute('data-pa-add-ev'));
    else if (t.closest('[data-pa-remove]')) {
      var row = t.closest('.pa-row'), box = row.parentNode;
      box.removeChild(row);
      paReadyCheck();
      if (box.id === 'paEvidence') { paRenumberEv(); document.querySelector('[data-pa-add-ev]').focus(); }
      else { var isP = box.id === 'paPartners'; paRenumber(box, isP ? 'Partner' : 'Event'); (isP ? $('#paAddPartner') : $('#paAddEvent')).focus(); }
    }
    else if (t.closest('[data-pa-team]')) {
      var tb = t.closest('[data-pa-team]');
      if (Object.keys(paTeam).length >= paOpt.team_max) { toast('Add at most ' + paOpt.team_max + ' people here; the lead can tag more.', false); return; }
      paTeam[tb.getAttribute('data-pa-team')] = tb.getAttribute('data-pa-name'); paTeamDraw();
      $('#paTeamFound').innerHTML = ''; $('#paTeamQ').value = ''; $('#paTeamQ').focus();
    }
    else if (t.closest('[data-pa-unteam]')) { delete paTeam[t.closest('[data-pa-unteam]').getAttribute('data-pa-unteam')]; paTeamDraw(); $('#paTeamQ').focus(); }
    else if (t.closest('[data-pa-lead]')) {
      var b = t.closest('[data-pa-lead]');
      paSetLead(b.getAttribute('data-pa-lead'), b.getAttribute('data-pa-name')); $('#paLeads').innerHTML = '';
    }
  });
  document.addEventListener('input', function (e) {
    if (!e.target || e.target.id !== 'paTeamQ') return;
    clearTimeout(paTeamTimer);
    var q = e.target.value.trim(), box = $('#paTeamFound');
    if (q.length < 2) { box.innerHTML = ''; return; }
    paTeamTimer = setTimeout(function () {
      api('project_find_lead&q=' + encodeURIComponent(q)).then(function (r) {
        var lead = $('#paLead').value, ppl = ((r.data && r.data.people) || []).filter(function (p) { return String(p.id) !== lead && !paTeam[p.id]; });
        box.innerHTML = ppl.length ? ppl.map(function (p) {
          return '<button type="button" class="btn btn-outline btn-sm" role="option" data-pa-team="' + p.id + '" data-pa-name="' + escapeHtml(p.name) + '">Add ' + escapeHtml(p.name) + '</button> ';
        }).join('') : '<p class="muted tiny">No other active member or volunteer by that name.</p>';
      });
    }, 250);
  });
  document.addEventListener('input', function (e) {
    if (!e.target || e.target.id !== 'paLeadQ') return;
    paSetLead(0, '');
    clearTimeout(paTimer);
    var q = e.target.value.trim();
    if (q.length < 2) { $('#paLeads').innerHTML = ''; return; }
    paTimer = setTimeout(function () { paFindLead(q); }, 250);
  });
  /* The lead is whoever the name points to. A name typed in full that matches exactly one
     person is taken as chosen, so nobody has to click a suggestion that says the same thing. */
  function paSetLead(id, name) {
    $('#paLead').value = String(id || 0);
    var help = $('#paLeadHelp');
    help.textContent = id ? 'Lead: ' + name + '.' : 'Only active members and volunteers are listed.';
    help.classList.toggle('pa-ok', !!id);
  }
  function paExact(ppl, q) {
    var n = q.toLowerCase().replace(/\s+/g, ' ');
    var hits = ppl.filter(function (p) { return String(p.name).toLowerCase().replace(/\s+/g, ' ') === n; });
    return hits.length === 1 ? hits[0] : null;
  }
  function paFindLead(q) {
    return api('project_find_lead&q=' + encodeURIComponent(q)).then(function (r) {
      var box = $('#paLeads'), ppl = (r.data && r.data.people) || [];
      if ($('#paLeadQ').value.trim() !== q) return null;
      var hit = paExact(ppl, q);
      if (hit) { paSetLead(hit.id, hit.name); $('#paLeadQ').value = hit.name; box.innerHTML = ''; return hit; }
      box.innerHTML = ppl.length ? ppl.map(function (p) {
        return '<button type="button" class="btn btn-outline btn-sm" role="option" data-pa-lead="' + p.id + '" data-pa-name="' + escapeHtml(p.name) + '">Choose ' + escapeHtml(p.name) + '</button> ';
      }).join('') : '<p class="muted tiny">No active member or volunteer by that name.</p>';
      return { many: ppl.length };
    });
  }
  document.addEventListener('submit', function (e) {
    if (!e.target || e.target.id !== 'paForm') return;
    e.preventDefault();
    var f = e.target.elements, form = e.target;
    if (+f.lead_id.value <= 0) {
      var q = $('#paLeadQ').value.trim();
      if (q.length < 2) { toast('Type the lead\'s name.', false); $('#paLeadQ').focus(); return; }
      clearTimeout(paTimer);
      paFindLead(q).then(function (got) {
        if (got && got.id) { form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true })); return; }
        toast(got && got.many ? 'More than one person matches "' + q + '". Choose the lead below the box.' : 'Nobody active is called "' + q + '". Check the spelling.', false);
        $('#paLeadQ').focus();
      });
      return;
    }
    if (!paKind) { toast('Choose the type of project first.', false); document.querySelector('#paForm input[name=kind]').focus(); return; }
    if (paKind === 'collaborative' && !paHasOthers()) { toast('A collaborative project needs someone else on the team or a partner.', false); $('#paTeamQ').focus(); return; }
    if (f.status.value === 'completed' && !f.ends_on.value) { toast('A completed project needs the date it ended.', false); f.ends_on.focus(); return; }
    var solo = paKind === 'solo', evRows = [].slice.call($('#paEvidence').querySelectorAll('.pa-row'));
    var missing = evRows.filter(function (row) { var i = row.querySelector('[data-k=file]'); return i && !i.files.length; })[0];
    if (missing) { toast('Choose a file for ' + missing.querySelector('h3').textContent + ', or remove it.', false); missing.querySelector('[data-k=file]').focus(); return; }
    var payload = { title: f.title.value, parent_id: +f.parent_id.value, lead_id: +f.lead_id.value, summary: f.summary.value, kind: paKind,
                    starts_on: f.starts_on.value, ends_on: f.ends_on.value, location: f.location.value, status: f.status.value,
                    publish: $('#paPublish').checked, team: solo ? [] : Object.keys(paTeam).map(Number), partners: solo ? [] : paRows('#paPartners .pa-row'), events: paRows('#paEvents .pa-row'),
                    evidence: evRows.map(function (row) { var u = row.querySelector('[data-k=url]'); return { kind: row.getAttribute('data-pa-ev'), caption: row.querySelector('[data-k=caption]').value, url: u ? u.value : '' }; }) };
    /* Files go in the same request, so the project and its evidence are saved together or not at all. */
    var fd = new FormData(); fd.append('payload', JSON.stringify(payload));
    evRows.forEach(function (row, i) { var fi = row.querySelector('[data-k=file]'); if (fi && fi.files[0]) fd.append('evidence_file_' + i, fi.files[0]); });
    var btnSubmit = e.target.querySelector('button[type=submit]'); btnSubmit.disabled = true;
    api('project_add', { method: 'POST', body: fd }).then(function (r) {
      btnSubmit.disabled = false;
      if (r.data && r.data.ok) {
        var pub = !!r.data.published;
        toast(pub ? 'Project added and published. Its lead and team have been told.'
                  : r.data.publish_error ? 'Project added, not published: ' + r.data.publish_error
                  : 'Project added. Its lead and team have been told. Publish it from "Not public yet" when it is ready.', !r.data.publish_error);
        paReset(); paToggle(false); loadRecords(pub ? 'published' : 'draft');
      }
      else toast((r.data && r.data.error) || 'Could not add the project.', false);
    });
  });
  document.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target.closest('[data-pr-verb]') : null;
    if (!t) return;
    var verb = t.getAttribute('data-pr-verb'), note = '';
    if (verb === 'return') { note = prompt('What should the team change before it is published? They see this.'); if (note === null) return; }
    if (verb === 'withdraw') { note = prompt('Why does this record come down? The team sees this.'); if (note === null) return; }
    var recId = +t.getAttribute('data-pr-id');
    var sure = verb === 'publish'
      ? ask('Publish this project on the public projects page?', 'Publish record', 'Anyone can read it once published. You can withdraw it later, with a reason.', 'Not yet')
      : Promise.resolve(true);
    sure.then(function (yes) {
      if (!yes) return;
      post('project_record_decide', { id: recId, verb: verb, note: note }).then(function (r) {
        r.data && r.data.ok ? (toast({ publish: 'Published. Its lead has been told.', return: 'Sent back to the team with your note.', withdraw: 'Withdrawn. The team sees your reason.' }[verb] || 'Done.'), loadRecords()) : toast((r.data && r.data.error) || 'Could not do that.', false);
      });
    });
  });
  document.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target.closest('[data-pc-show]') : null;
    if (!t) return;
    var on = t.getAttribute('data-pc-show') === '1', id = +t.getAttribute('data-pr-id');
    var sure = on
      ? ask('Show this project\'s dates on the public calendar?', 'Show dates on calendar', 'Anyone can see its title, expression, dates and place. Its people, summary and evidence stay private until its record is published.', 'Not yet')
      : Promise.resolve(true);
    sure.then(function (yes) {
      if (!yes) return;
      post('project_calendar', { id: id, show: on }).then(function (r) {
        r.data && r.data.ok ? (toast(on ? 'Its dates are on the public calendar.' : 'Taken off the public calendar.'), loadRecords()) : toast((r.data && r.data.error) || 'Could not do that.', false);
      });
    });
  });
  /* ── The hero of each expression's page (lib/ExpressionHero.php, ADR 0084) ──
     Management staff change its photo, headline and intro; an empty field uses the default.
     The page keeps the site's hero style; only the photo and words differ. Thumbnails here are 320 wide. */
  var eh = { rows: [], headline_max: 120, intro_max: 300, min_width: 1600 };
  function ehRow(x) {
    var sh = x.shown, set = x.set, d = x.default;
    var meta = sh.custom ? 'Changed from the default' : 'The default';
    var soft = x.width && x.width < eh.min_width ? '<p class="eh-warn" role="status">This photo is ' + x.width + ' pixels wide and looks blurry across the page. Upload one at least ' + eh.min_width + ' pixels wide.</p>' : '';
    return '<article class="pr-card eh-card" data-eh="' + escapeHtml(x.slug) + '"><div class="pr-main">'
      + '<img class="pr-cover" src="' + escapeHtml(x.thumb || sh.image) + '" alt="Hero photo of ' + escapeHtml(x.name) + '" loading="lazy" />'
      + '<h3 class="pr-title">' + escapeHtml(x.name) + '</h3><p class="pr-meta">' + escapeHtml(meta) + '</p>'
      + '<p class="pr-sum"><strong>' + escapeHtml(sh.headline) + '</strong> ' + escapeHtml(sh.intro) + '</p>' + soft + '</div>'
      + '<div class="pr-acts"><button type="button" class="btn btn-outline btn-sm" data-eh-open="' + escapeHtml(x.slug) + '" aria-expanded="false" aria-controls="ehForm-' + escapeHtml(x.slug) + '">Change hero</button>'
      + '<a class="btn btn-outline btn-sm" href="' + escapeHtml(x.href) + '" target="_blank" rel="noopener">Open page</a>'
      + (sh.custom ? '<button type="button" class="btn btn-outline btn-sm" data-eh-reset="' + escapeHtml(x.slug) + '">Reset hero to default</button>' : '') + '</div>'
      + '<form class="eh-form" id="ehForm-' + escapeHtml(x.slug) + '" data-eh-form="' + escapeHtml(x.slug) + '" hidden novalidate>'
      + '<div class="fld"><span>Photo</span><div class="eh-photo"><img src="' + escapeHtml(x.thumb || set.image || d.image) + '" alt="" loading="lazy" data-eh-img />'
      + '<input type="hidden" name="image" value="' + escapeHtml(set.image) + '" />'
      + '<button type="button" class="btn btn-outline btn-sm" data-eh-upload>Upload photo</button>'
      + '<button type="button" class="btn btn-ghost btn-sm" data-eh-photo-default>Use default photo</button></div></div>'
      + '<label class="fld"><span>Headline <small>optional</small></span><input name="headline" maxlength="' + eh.headline_max + '" value="' + escapeHtml(set.headline) + '" placeholder="' + escapeHtml(d.headline) + '" /></label>'
      + '<label class="fld"><span>Intro <small>optional</small></span><textarea name="intro" rows="2" maxlength="' + eh.intro_max + '" placeholder="' + escapeHtml(d.intro) + '">' + escapeHtml(set.intro) + '</textarea></label>'
      + '<div class="eh-btns"><button type="submit" class="btn btn-primary btn-sm">Save hero</button> <button type="button" class="btn btn-outline btn-sm" data-eh-cancel>Cancel changes</button></div>'
      + '</form></article>';
  }
  function loadHeroes() {
    var box = $('#ehList'); if (!box) return;
    api('expression_heroes').then(function (r) {
      var d = r.data;
      if (!d || !d.ok) { box.innerHTML = '<p class="muted">Could not load the expression pages.</p>'; return; }
      eh = d; box.innerHTML = (d.rows || []).map(ehRow).join('');
    });
  }
  function ehSave(slug, hero, done) {
    post('expression_hero_save', { slug: slug, hero: hero }).then(function (r) {
      r.data && r.data.ok ? (toast(r.data.unchanged ? 'Nothing changed.' : done), loadHeroes()) : toast((r.data && r.data.error) || 'Could not save the hero.', false);
    });
  }
  document.addEventListener('click', function (e) {
    var t = e.target && e.target.closest ? e.target : null; if (!t) return;
    var open = t.closest('[data-eh-open]'), reset = t.closest('[data-eh-reset]'), up = t.closest('[data-eh-upload]'), def = t.closest('[data-eh-photo-default]'), cancel = t.closest('[data-eh-cancel]');
    if (open) {
      var f = document.getElementById('ehForm-' + open.getAttribute('data-eh-open')), show = f.hidden;
      f.hidden = !show; open.setAttribute('aria-expanded', String(show)); if (show) f.elements.headline.focus();
    } else if (cancel) {
      loadHeroes();
    } else if (reset) {
      var rs = reset.getAttribute('data-eh-reset');
      ask('Put back the default hero?', 'Reset hero to default', 'The page goes back to its own photo and words.', 'Keep it')
        .then(function (yes) { if (yes) ehSave(rs, {}, 'The default hero is back.'); });
    } else if (def) {
      var df = def.closest('form'), row = (eh.rows || []).filter(function (x) { return x.slug === df.getAttribute('data-eh-form'); })[0];
      df.elements.image.value = ''; df.querySelector('[data-eh-img]').src = row ? row.default.image : '';
    } else if (up) {
      var uf = up.closest('form'), pick = document.createElement('input');
      pick.type = 'file'; pick.accept = 'image/jpeg,image/png,image/webp,image/avif';
      pick.addEventListener('change', function () {
        if (!pick.files || !pick.files[0]) return;
        var file = pick.files[0], probe = new Image(), blob = URL.createObjectURL(file);
        /* A hero fills the screen: check the photo is wide enough before sending it, so it never looks blurry. */
        probe.onload = function () {
          URL.revokeObjectURL(blob);
          if (probe.naturalWidth < eh.min_width) { toast('This photo is ' + probe.naturalWidth + ' pixels wide, so it would look blurry across the page. Choose one at least ' + eh.min_width + ' pixels wide.', false); return; }
          ehUpload(uf, file);
        };
        probe.onerror = function () { URL.revokeObjectURL(blob); ehUpload(uf, file); };
        probe.src = blob;
      });
      pick.click();
    }
  });
  function ehUpload(uf, file) {
        toast('Uploading the photo…');
        uploadFile(file).then(function (r) {
          if (!(r.data && r.data.ok)) { toast((r.data && r.data.error) || 'The photo did not upload. Try a JPEG or PNG under 25 MB.', false); return; }
          uf.elements.image.value = r.data.url; uf.querySelector('[data-eh-img]').src = r.data.url; toast('Photo uploaded. Save the hero to use it.');
        });
  }
  document.addEventListener('submit', function (e) {
    var f = e.target && e.target.matches && e.target.matches('[data-eh-form]') ? e.target : null; if (!f) return;
    e.preventDefault();
    var el = f.elements;
    ehSave(f.getAttribute('data-eh-form'), { image: el.image.value, headline: el.headline.value, intro: el.intro.value }, 'Hero saved.');
  });
  /* A project's cover photo: upload it (the Studio's 'upload'), then set it on the project. */
  document.addEventListener('click', function (e) {
    var add = e.target && e.target.closest ? e.target.closest('[data-pv-add]') : null;
    var rem = e.target && e.target.closest ? e.target.closest('[data-pv-remove]') : null;
    if (!add && !rem) return;
    var id = +(add || rem).getAttribute(add ? 'data-pv-add' : 'data-pv-remove');
    var set = function (url, done) {
      post('project_cover', { id: id, url: url }).then(function (r) {
        r.data && r.data.ok ? (toast(done), loadRecords()) : toast((r.data && r.data.error) || 'Could not change the cover photo.', false);
      });
    };
    if (rem) {
      ask('Remove this project\'s cover photo?', 'Remove cover photo', 'It shows with its dates instead. A published record keeps its own first photograph.', 'Keep it')
        .then(function (yes) { if (yes) set('', 'Cover photo removed.'); });
      return;
    }
    var pick = document.createElement('input');
    pick.type = 'file'; pick.accept = 'image/jpeg,image/png,image/webp,image/avif';
    pick.addEventListener('change', function () {
      if (!pick.files || !pick.files[0]) return;
      toast('Uploading the photo…');
      uploadFile(pick.files[0]).then(function (r) {
        r.data && r.data.ok ? set(r.data.url, 'Cover photo set.') : toast((r.data && r.data.error) || 'The photo did not upload. Try a JPEG or PNG under 25 MB.', false);
      });
    });
    pick.click();
  });
  function loadReferences() {
    var box = $('#refList');
    box.innerHTML = '<p class="muted">Loading…</p>';
    api('ref_list').then(function (r) {
      if (!r.data || !r.data.ok) { box.innerHTML = '<p class="muted">Could not load the letters.</p>'; return; }
      var rows = r.data.letters || [];
      box.innerHTML = rows.length ? rows.map(function (x) {
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(x.name) + ' → ' + escapeHtml(x.addressed_to) + '</div>' +
          '<div class="entry-meta">' + escapeHtml(x.serial) + ' · ' + escapeHtml(x.issued_at) + ' · by ' + escapeHtml(x.issued_by) + (x.meets ? '' : ' · below the standard, approved') +
          ' · <b>' + (x.status === 'valid' ? 'Valid' : 'Revoked') + '</b></div></div><div class="entry-actions">' +
          '<button type="button" class="btn btn-outline btn-sm" data-ref-print="' + x.id + '">Print letter</button>' +
          (x.status === 'valid' ? ' <button type="button" class="btn btn-outline btn-sm" data-ref-revoke="' + x.id + '">Revoke letter</button>' : '') + '</div></div>';
      }).join('') : '<p class="muted">No reference letter has been issued yet.</p>';
    });
  }
  function refShowRecord(id) {
    var box = $('#refRecord'), form = $('#refForm');
    form.hidden = true; refCur = null;
    box.innerHTML = '<p class="muted">Loading the record…</p>';
    api('ref_record&id=' + encodeURIComponent(id)).then(function (r) {
      var d = r.data;
      if (!d || !d.ok) { box.innerHTML = '<p class="muted">' + escapeHtml((d && d.error) || 'Could not load the record.') + '</p>'; return; }
      var x = d.record; refCur = x;
      var q = function (k) { return escapeHtml(String(k).replace('-', ' ')); };
      box.innerHTML = '<h3>' + escapeHtml(x.name) + '</h3><dl class="ps-stats">' +
        '<div><dt>Last quarter (' + q(x.previous.quarter) + ')</dt><dd>' + (x.previous.has ? 'CPI ' + x.previous.cpi + ' · ' + escapeHtml(x.previous.tier) : 'Nothing expected') + '</dd></div>' +
        '<div><dt>This quarter so far</dt><dd>' + (x.current.has ? 'CPI ' + x.current.cpi : 'Nothing yet') + '</dd></div>' +
        '<div><dt>Certificates (last four quarters)</dt><dd>' + x.certificates.length + ' of ' + x.certificates_total + ' in all</dd></div>' +
        '<div><dt>Meetings on time</dt><dd>' + x.meetings_attended + '</dd></div>' +
        '<div><dt>Tasks done</dt><dd>' + x.tasks_done + '</dd></div>' +
        '<div><dt>Projects</dt><dd>' + x.projects_total + '</dd></div>' +
        '<div><dt>Volunteer hours</dt><dd>' + x.volunteer_hours + '</dd></div>' +
        '<div><dt>Member since</dt><dd>' + escapeHtml(x.member_since) + '</dd></div></dl>' +
        (x.on_break ? '<p class="muted">On a break now.</p>' : '') +
        '<p><b>' + (x.meets ? 'Meets the standard.' : 'Below the standard.') + '</b> ' + escapeHtml(x.why) + '</p>';
      if (d.own) { box.innerHTML += '<p class="muted">This is your own record. Another admin writes your reference.</p>'; return; }
      $('#refReasonWrap').hidden = !!x.meets;
      $('#refMsg').textContent = '';
      form.hidden = false;
    });
  }
  var refT = null;
  document.addEventListener('input', function (e) {
    if (!e.target || e.target.id !== 'refQ') return;
    clearTimeout(refT);
    var v = e.target.value;
    refT = setTimeout(function () {
      var box = $('#refFound');
      if (v.trim().length < 2) { box.innerHTML = ''; return; }
      api('ref_find&q=' + encodeURIComponent(v)).then(function (r) {
        var rows = (r.data && r.data.members) || [];
        box.innerHTML = rows.length ? rows.map(function (m) {
          return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(m.name) + '</div><div class="entry-meta">' + escapeHtml(m.email) + '</div></div>' +
            '<div class="entry-actions"><button type="button" class="btn btn-outline btn-sm" data-ref-open="' + m.id + '">Check record</button></div></div>';
        }).join('') : '<p class="muted">Nobody matches.</p>';
      });
    }, 250);
  });
  document.addEventListener('click', function (e) {
    var o = e.target.closest && e.target.closest('[data-ref-open]');
    if (o) { refShowRecord(o.getAttribute('data-ref-open')); return; }
    var p = e.target.closest && e.target.closest('[data-ref-print]');
    if (p) {
      api('ref_get&id=' + encodeURIComponent(p.getAttribute('data-ref-print'))).then(function (r) {
        if (!r.data || !r.data.ok) { toast('Could not load the letter.', false); return; }
        var w = window.open('', '_blank');
        if (!w) return;
        w.document.title = 'Reference ' + r.data.letter.serial;
        r.data.letter.text.split('\n\n').forEach(function (para) { var el = w.document.createElement('p'); el.textContent = para; w.document.body.appendChild(el); });
        w.focus(); w.print();
      });
      return;
    }
    var v = e.target.closest && e.target.closest('[data-ref-revoke]');
    if (v) {
      var why = prompt('Why is this letter revoked? The reason is kept in the audit log.');
      if (!why) return;
      post('ref_revoke', { letter_id: +v.getAttribute('data-ref-revoke'), reason: why }).then(function (r) {
        if (!r.data || !r.data.ok) { toast((r.data && r.data.error) || 'Could not revoke the letter.', false); return; }
        loadReferences();
      });
    }
  });
  document.addEventListener('submit', function (e) {
    if (!e.target || e.target.id !== 'refForm') return;
    e.preventDefault();
    if (!refCur) return;
    var msg = $('#refMsg'), btn = $('#refIssueBtn');
    btn.disabled = true; msg.textContent = 'Issuing…';
    post('ref_issue', { id: refCur.user_id, check: refCur.check, addressed_to: $('#refTo').value, purpose: $('#refPurpose').value, reason: $('#refReason').value }).then(function (r) {
      btn.disabled = false;
      var d = r.data || {};
      if (d.ok) { msg.textContent = 'Issued ' + d.serial + '.'; e.target.reset(); loadReferences(); return; }
      msg.textContent = d.error || 'Could not issue the letter.';
      if (d.code === 'record_not_checked') refShowRecord(refCur.user_id);
    });
  });
  function openSession(x) {
    $('#psEditH').textContent = x.label;
    $('#psDetail').innerHTML = escapeHtml(x.dates) + ' · ' + x.total_weeks + ' weeks · ' + psState(x) + (x.theme ? '<br><i>“' + escapeHtml(x.theme) + '”</i>' : '');
    var pv = $('#psCoverPreview'); pv.hidden = !x.cover_url;
    pv.innerHTML = x.cover_url ? '<img src="' + escapeHtml(x.cover_url) + '" alt="Cover of ' + escapeHtml(x.label) + '" />' : '';
    var body = $('#psReportBody');
    if (x.state === 'upcoming') body.innerHTML = '<p class="muted tiny">It has not started yet.</p>';
    else {
      body.innerHTML = '<p class="muted tiny">Loading…</p>';
      api('psess_report&sid=' + encodeURIComponent(x.session_id)).then(function (r) {
        var d = r.data;
        if (!d || !d.ok) { body.innerHTML = '<p class="muted tiny">' + escapeHtml((d && d.error) || 'Could not load what happened in it.') + '</p>'; return; }
        body.innerHTML = '<dl class="ps-stats">' +
          '<div><dt>Gate visits</dt><dd>' + d.visits + '</dd></div><div><dt>Members who came</dt><dd>' + d.visitors + '</dd></div>' +
          '<div><dt>Volunteer hours</dt><dd>' + d.volunteer_hours + '</dd></div><div><dt>Volunteers</dt><dd>' + d.volunteers + '</dd></div>' +
          '<div><dt>Tasks finished</dt><dd>' + d.tasks_done + '</dd></div></dl>' +
          (d.top_volunteers.length ? '<p class="muted tiny">Most hours given</p><ol class="ps-top">' + d.top_volunteers.map(function (v) { return '<li>' + escapeHtml(v.name) + ' — ' + v.hours + ' h</li>'; }).join('') + '</ol>' : '');
      });
    }
    show('psEdit');
    $('#psEditH').focus();
  }
  $('#psYearPrev').addEventListener('click', function () { psYear--; loadSessions(); });
  $('#psYearNext').addEventListener('click', function () { psYear++; loadSessions(); });
  $('#psRefreshBtn').addEventListener('click', function () { loadSessions('psess_refresh'); });
  $('#psBackBtn').addEventListener('click', function () { show('sessions'); loadSessions(); });
  $('#psList').addEventListener('click', function (e) {
    if (e.target.closest('[data-psretry]')) { loadSessions(); return; }
    var b = e.target.closest('[data-psopen]'); if (!b) return;
    var x = ($('#psList')._rows || [])[parseInt(b.getAttribute('data-psopen'), 10)];
    if (x) openSession(x);
  });

  /* ---- Events: ours (lib/SiteEvents.php) and Africa GATES's, read from there (lib/AvEvents.php) ---- */
  var evData = null, editingEv = 0, evCover = '';
  function evBadge(x) {
    if (x.status === 'draft') return ' <span class="badge draft">Draft</span>';
    if (x.status === 'cancelled') return ' <span class="badge draft">Cancelled</span>';
    return ' <span class="badge published">Published</span>';
  }
  function evWhen(x) {
    var s = x.starts_at || '', e = x.ends_at || '';
    var out = s.replace('T', ' ');
    if (e) out += ' – ' + (e.slice(0, 10) === s.slice(0, 10) ? e.slice(11) : e);
    return out + (+x.all_day ? ' (all day)' : '');
  }
  function evRow(x) {
    return '<div class="entry-row ps-row">' +
      (x.cover_url ? '<img class="ps-thumb" src="' + escapeHtml(x.cover_url) + '" alt="" loading="lazy" />' : '<span class="ps-thumb ps-thumb--code" aria-hidden="true">' + escapeHtml(x.starts_at.slice(8, 10)) + '</span>') +
      '<div class="entry-info"><div class="entry-title">' + escapeHtml(x.title) + evBadge(x) + (x.audience !== 'public' ? ' <span class="badge draft">' + escapeHtml((evData.audiences || {})[x.audience] || x.audience) + '</span>' : '') + (x.google_event_id ? ' <span class="badge published">In Google Calendar</span>' : '') + '</div>' +
      '<div class="entry-meta">' + escapeHtml(evWhen(x)) + (x.venue || x.location ? ' · ' + escapeHtml([x.venue, x.location].filter(Boolean).join(', ')) : '') + '</div></div>' +
      '<div class="entry-ops"><button class="btn btn-outline btn-sm" data-evopen="' + x.id + '" aria-label="Edit ' + escapeHtml(x.title) + '">Edit</button></div></div>';
  }
  function loadEvents(action) {
    var up = $('#evUpList'), past = $('#evPastList'), gl = $('#evGatesList');
    up.innerHTML = '<p class="muted">Loading…</p>';
    api(action || 'sev_list').then(function (r) {
      if (!r.data || !r.data.ok) { up.innerHTML = '<p class="muted">' + escapeHtml((r.data && r.data.error) || 'Could not load the events.') + '</p>'; return; }
      evData = r.data;
      up.innerHTML = evData.upcoming.length ? evData.upcoming.map(evRow).join('') : emptyHtml('No events of ours coming up.', '“New event” adds one.');
      past.innerHTML = evData.past.length ? evData.past.map(evRow).join('') : '<p class="muted">None yet.</p>';
      $('#evGoogle').textContent = evData.google
        ? 'Published events are copied to the shared Google Calendar, and kept in step when you edit or cancel them.'
        : 'Google Calendar is not connected, so events stay on the site only. Connect it under System → Google Workspace.';
      var g = evData.gates || {}, when = g.fetched_at ? new Date(g.fetched_at).toLocaleString() : '';
      $('#evGatesAdmin').href = g.admin_url || '#';
      var src = $('#evGatesSrc');
      if (g.error) { src.className = 'ps-src is-stale'; src.textContent = g.error + (when ? '. Showing the copy fetched ' + when + '.' : '.'); }
      else { src.className = 'ps-src'; src.textContent = 'From ' + (g.source || 'Africa GATES') + (when ? ' · fetched ' + when : '') + '. Refreshed every half hour.'; }
      var ge = evData.gates_events || [];
      gl.innerHTML = ge.length ? ge.map(function (x) {
        return '<div class="entry-row ps-row">' +
          (x.image ? '<img class="ps-thumb" src="' + escapeHtml(x.image) + '" alt="" loading="lazy" />' : '<span class="ps-thumb ps-thumb--code" aria-hidden="true">' + escapeHtml(x.day) + '</span>') +
          '<div class="entry-info"><div class="entry-title">' + escapeHtml(x.title) + (x.ongoing ? ' <span class="badge published">On now</span>' : '') + '</div>' +
          '<div class="entry-meta">' + escapeHtml(x.when) + (x.location ? ' · ' + escapeHtml(x.location) : '') + (x.host && x.host !== 'Africa GATES' ? ' · ' + escapeHtml(x.host) : '') + '</div></div>' +
          '<div class="entry-ops"><a class="btn btn-outline btn-sm" href="' + escapeHtml(x.url) + '" target="_blank" rel="noopener">Open ↗</a></div></div>';
      }).join('') : '<p class="muted">Africa GATES lists nothing coming up.</p>';
    });
  }
  function evLocal(v, allDay) { return v ? (allDay ? v.slice(0, 10) + 'T00:00' : v.replace(' ', 'T')) : ''; }
  function evFill(selId, map, val) {
    var sel = $(selId), html = selId === '#ev_category' ? '<option value="">None</option>' : '';
    if (Array.isArray(map)) map.forEach(function (c) { html += '<option value="' + escapeHtml(c) + '">' + escapeHtml(c) + '</option>'; });
    else Object.keys(map).forEach(function (k) { html += '<option value="' + escapeHtml(k) + '">' + escapeHtml(map[k]) + '</option>'; });
    sel.innerHTML = html; sel.value = val;
  }
  function setEvCover(u) {
    evCover = u || '';
    $('#evCoverPreview').innerHTML = evCover ? '<img src="' + escapeHtml(evCover) + '" alt="Event cover" />' : '<span>No cover</span>';
    $('#evCoverClear').hidden = !evCover;
  }
  function openEvent(id) {
    var all = evData ? evData.upcoming.concat(evData.past) : [];
    var x = all.filter(function (e) { return +e.id === id; })[0] || { id: 0, title: '', summary: '', body: '', starts_at: '', ends_at: '', all_day: 0, venue: '', location: '', online_url: '', rsvp_url: '', cover_url: '', status: 'draft', audience: 'public', category: '' };
    editingEv = +x.id || 0;
    $('#evEditH').textContent = editingEv ? x.title : 'New event';
    $('#ev_title').value = x.title; $('#ev_summary').value = x.summary; $('#ev_body').value = x.body || '';
    $('#ev_allday').checked = !!+x.all_day;
    $('#ev_start').value = evLocal(x.starts_at, !!+x.all_day); $('#ev_end').value = evLocal(x.ends_at, !!+x.all_day);
    $('#ev_venue').value = x.venue; $('#ev_location').value = x.location; $('#ev_online').value = x.online_url; $('#ev_rsvp').value = x.rsvp_url;
    evFill('#ev_repeat', Object.assign({}, evData.repeats || {}, x.repeat === 'custom' ? { custom: 'As set before (keep)' } : {}), x.repeat || '');
    $('#ev_repeat_until').value = x.repeat_until || '';
    evFill('#ev_status', evData.statuses, x.status); evFill('#ev_audience', evData.audiences, x.audience); evFill('#ev_category', evData.categories, x.category);
    setEvCover(x.cover_url);
    $('#evDeleteBtn').hidden = !editingEv;
    var link = $('#evViewLink'); link.hidden = !(editingEv && x.audience === 'public' && x.status !== 'draft'); link.href = '/events/' + encodeURIComponent(x.slug || '') + '/';
    $('#evGoogleCard').hidden = !evData.google;
    $('#evGoogleNote').textContent = x.google_event_id ? 'On the shared calendar. Saving updates it; drafting or cancelling takes it off.' : 'Publishing adds it to the shared calendar.';
    show('evEdit'); $('#evEditH').focus();
  }
  $('#evNewBtn').addEventListener('click', function () { if (evData) openEvent(0); });
  $('#evBackBtn').addEventListener('click', function () { show('events'); loadEvents(); });
  $('#evGatesRefresh').addEventListener('click', function () { loadEvents('sev_refresh'); });
  ['#evUpList', '#evPastList'].forEach(function (id) {
    $(id).addEventListener('click', function (e) { var b = e.target.closest('[data-evopen]'); if (b) openEvent(parseInt(b.getAttribute('data-evopen'), 10)); });
  });
  $('#evCoverFile').addEventListener('change', function () {
    if (!this.files[0]) return;
    uploadFile(this.files[0]).then(function (r) { r.data && r.data.ok ? (setEvCover(r.data.url), toast('Cover uploaded')) : toast((r.data && r.data.error) || 'Upload failed'); });
    this.value = '';
  });
  $('#evCoverClear').addEventListener('click', function () { setEvCover(''); });
  $('#evSaveBtn').addEventListener('click', function () {
    var allDay = $('#ev_allday').checked, cut = function (v) { return v ? (allDay ? v.slice(0, 10) : v.replace('T', ' ').slice(0, 16)) : ''; };
    if (!$('#ev_title').value.trim() || !$('#ev_start').value) { toast('A title and a start are required.'); return; }
    var btn = this; btn.disabled = true;
    post('sev_save', {
      id: editingEv, title: $('#ev_title').value.trim(), summary: $('#ev_summary').value.trim(), body: $('#ev_body').value,
      starts_at: cut($('#ev_start').value), ends_at: cut($('#ev_end').value), all_day: allDay ? 1 : 0,
      venue: $('#ev_venue').value.trim(), location: $('#ev_location').value.trim(), online_url: $('#ev_online').value.trim(), rsvp_url: $('#ev_rsvp').value.trim(),
      repeat: $('#ev_repeat').value, repeat_until: $('#ev_repeat').value ? $('#ev_repeat_until').value : '',
      cover_url: evCover, status: $('#ev_status').value, audience: $('#ev_audience').value, category: $('#ev_category').value
    }).then(function (r) {
      btn.disabled = false;
      if (r.data && r.data.ok) { toast('Saved.'); show('events'); loadEvents(); } else toast((r.data && r.data.error) || 'Could not save.');
    });
  });
  $('#evDeleteBtn').addEventListener('click', function () {
    if (!editingEv) return;
    ask('Delete this event?', 'Delete event', 'Cancelling it instead keeps it on the page marked “Cancelled”.').then(function (ok) {
      if (ok) post('sev_delete', { id: editingEv }).then(function (r) { if (r.data && r.data.ok) { toast('Deleted.'); show('events'); loadEvents(); } else toast((r.data && r.data.error) || 'Could not delete.', false); });
    });
  });

  function loadCelebrations() {
    var box = $('#celList'), bi = $('#celBuiltins');
    box.innerHTML = '<p class="muted">Loading…</p>'; bi.innerHTML = '';
    $('#celYear').textContent = celYear;
    api('cel_list&year=' + celYear).then(function (r) {
      if (!r.data || !r.data.ok) {
        box.innerHTML = '<p class="muted">Could not load the celebrations. <button type="button" class="btn btn-outline btn-sm" data-celretry>Try again</button></p>';
        return;
      }
      celData = r.data;
      var keys = r.data.builtin_keys || [];
      var rows = (r.data.celebrations || []).filter(function (c) { return keys.indexOf(c.key) < 0; });
      box.innerHTML = rows.length ? rows.map(function (c) {
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(c.emoji || '🎉') + ' ' + escapeHtml(c.name) +
          (parseInt(c.enabled, 10) ? '' : ' <span class="badge draft">Off</span>') + '</div>' +
          '<div class="entry-meta">' + escapeHtml(c.md) + ' · ' + escapeHtml(c.scope) + '</div></div>' +
          '<div class="entry-ops"><button class="btn btn-outline btn-sm" data-celedit="' + c.id + '">Edit</button></div></div>';
      }).join('') : emptyHtml('None yet.', 'Add a date that matters to you, such as a programme launch, with its own art.');
      var today = new Date(), todayIso = today.getFullYear() + '-' + ('0' + (today.getMonth() + 1)).slice(-2) + '-' + ('0' + today.getDate()).slice(-2), nextMarked = false;
      bi.innerHTML = (r.data.holidays || []).map(function (h, i) {
        var next = !nextMarked && h.enabled && h.date >= todayIso; if (next) nextMarked = true;
        return '<div class="entry-row' + (h.enabled ? '' : ' is-off') + (next ? ' is-next' : '') + '"><div class="entry-info"><div class="entry-title">' +
          '<span class="cel-date">' + escapeHtml(celDay(h.date)) + '</span> ' + escapeHtml(h.emoji) + ' ' + escapeHtml(h.title) +
          (next ? ' <span class="badge published">Next</span>' : '') +
          (h.enabled ? '' : ' <span class="badge draft">Off</span>') + (h.moved ? ' <span class="badge draft">Date set by you</span>' : '') + '</div>' +
          '<div class="entry-meta">' + escapeHtml(h.scope) + (h.movable ? ' · moves each year' : '') + ' · ' + escapeHtml(h.message) + '</div></div>' +
          '<div class="entry-ops"><button class="btn btn-outline btn-sm" data-celhol="' + i + '">Edit</button>' +
          '<button class="btn btn-outline btn-sm" data-celtoggle="' + i + '" aria-pressed="' + (h.enabled ? 'false' : 'true') + '">' + (h.enabled ? 'Turn off' : 'Turn on') + '</button></div></div>';
      }).join('');
    });
  }
  function celOverride(h) { return h.override_id ? (celData.celebrations || []).filter(function (c) { return +c.id === h.override_id; })[0] : null; }
  $('#celYearPrev').addEventListener('click', function () { celYear--; loadCelebrations(); });
  $('#celYearNext').addEventListener('click', function () { celYear++; loadCelebrations(); });
  $('#celList').addEventListener('click', function (e) { if (e.target.closest('[data-celretry]')) loadCelebrations(); });
  $('#celBuiltins').addEventListener('click', function (e) {
    var t = e.target.closest('[data-celtoggle]'), ed = e.target.closest('[data-celhol]');
    if (ed) { var h0 = celData.holidays[+ed.getAttribute('data-celhol')]; var o0 = celOverride(h0); celPrefill = h0; openCel(o0 ? +o0.id : null); return; }
    if (!t) return;
    var h = celData.holidays[+t.getAttribute('data-celtoggle')], o = celOverride(h);
    t.disabled = true;
    post('cel_save', o ? {
      id: +o.id, key: o.key, name: o.name, message: o.message, md: o.md, scope: o.scope, emoji: o.emoji, theme: o.theme,
      doodle_url: o.doodle_url, on_date: o.on_date || '', enabled: !h.enabled
    } : { key: h.key, name: '', message: '', md: h.md, scope: h.scope, emoji: h.emoji, theme: h.theme, enabled: false })
      .then(function (r) {
        if (r.data && r.data.ok) { toast(h.enabled ? 'Turned off. It will not show this year or after.' : 'Turned on.'); loadCelebrations(); }
        else { t.disabled = false; toast((r.data && r.data.error) || 'Could not save. Try again.'); }
      });
  });
  $('#celList').addEventListener('click', function (e) { var b = e.target.closest('[data-celedit]'); if (b) openCel(+b.getAttribute('data-celedit')); });
  $('#newCelBtn').addEventListener('click', function () { openCel(null); });
  $('#celBackBtn').addEventListener('click', function () { show('celebrations'); loadCelebrations(); });
  $('#cDoodleBtn').addEventListener('click', function () { $('#cDoodleFile').click(); });
  $('#cDoodleClear').addEventListener('click', function () { setCDoodle(''); });
  $('#cDoodleFile').addEventListener('change', function () {
    var f = this.files && this.files[0]; if (!f) return; toast('Uploading…');
    uploadFile(f).then(function (r) { if (r.data && r.data.ok) { setCDoodle(r.data.url); toast('Art uploaded.'); } else toast((r.data && r.data.error) || 'Upload failed.'); });
  });
  var editingCel = null;
  function renderCelPreview() {
    var box = $('#celPreview'); if (!box) return;
    var name = $('#c_name').value.trim() || $('#c_name').placeholder.replace(/^e\.g\. /, '') || 'Celebrating today';
    var msg = $('#c_message').value.trim() || ($('#c_builtinNote').hidden ? '' : $('#c_message').placeholder);
    var emoji = $('#c_emoji').value.trim() || '🎉';
    var theme = /^#[0-9a-f]{6}$/i.test($('#c_theme').value) ? $('#c_theme').value : '#f3b416';
    var off = !$('#c_enabled').checked;
    var media = cDoodle
      ? '<img class="cel-pv-doodle" src="' + escapeHtml(cDoodle) + '" alt="" />'
      : '<span class="cel-pv-emoji">' + escapeHtml(emoji) + '</span>';
    box.innerHTML = '<div class="cel-pv-bar" style="--cc:' + escapeHtml(theme) + '">' + media
      + '<span class="cel-pv-txt"><strong>' + escapeHtml(name) + '</strong>'
      + (msg ? '<span>' + escapeHtml(msg) + '</span>' : '') + '</span></div>'
      + (off ? '<p class="cel-pv-off">Disabled — won’t show to members.</p>' : '');
  }
  function celBuiltinMode(h) {
    $('#c_builtinNote').hidden = !h; $('#c_onWrap').hidden = !(h && h.movable);
    $('#c_name').placeholder = h ? h.title : 'e.g. Eid Mubarak';
    $('#c_message').placeholder = h ? h.message : 'The festive line shown in the banner.';
    $('#c_name').required = !h;
    $('#c_key').readOnly = !!h;
  }
  function openCel(id) {
    var h = celPrefill; celPrefill = null;
    editingCel = id; $('#celForm').reset(); setCDoodle(''); $('#c_theme').value = '#f3b416';
    $('#celDeleteBtn').hidden = !id; $('#celDeleteBtn').textContent = h ? 'Back to the calendar’s version' : 'Delete';
    celBuiltinMode(h); show('celEdit');
    if (h) {
      $('#c_key').value = h.key; $('#c_md').value = h.md; $('#c_scope').value = h.scope; $('#c_emoji').value = h.emoji;
      $('#c_theme').value = /^#[0-9a-f]{6}$/i.test(h.theme) ? h.theme : '#f3b416'; $('#c_enabled').checked = !!h.enabled;
      if (h.movable) $('#c_on').value = h.date;
    }
    if (!id) { renderCelPreview(); return; }
    api('cel_list').then(function (r) {
      var c = (r.data.celebrations || []).filter(function (x) { return +x.id === id; })[0]; if (!c) return;
      $('#c_name').value = c.name || ''; $('#c_message').value = c.message || ''; $('#c_key').value = c.key || '';
      $('#c_md').value = c.md || ''; $('#c_scope').value = c.scope || 'internal'; $('#c_emoji').value = c.emoji || '';
      $('#c_theme').value = /^#[0-9a-f]{6}$/i.test(c.theme) ? c.theme : '#f3b416';
      $('#c_enabled').checked = parseInt(c.enabled, 10) !== 0; setCDoodle(c.doodle_url || '');
      if (h) { $('#c_md').value = h.md; if (h.movable) $('#c_on').value = h.date; }
      renderCelPreview();
    });
  }
  // Live preview follows every edit (name, message, emoji, theme, enabled).
  $('#celForm').addEventListener('input', renderCelPreview);
  $('#celForm').addEventListener('change', renderCelPreview);
  $('#celSaveBtn').addEventListener('click', function () {
    var name = $('#c_name').value.trim(), builtin = !$('#c_builtinNote').hidden, on = $('#c_onWrap').hidden ? '' : $('#c_on').value;
    if (on) $('#c_md').value = on.slice(5);
    if ((!name && !builtin) || !/^\d{2}-\d{2}$/.test($('#c_md').value.trim())) { toast('Name and date (MM-DD) are required.'); return; }
    post('cel_save', {
      id: editingCel || 0, name: name, message: $('#c_message').value.trim(), key: $('#c_key').value.trim(),
      md: $('#c_md').value.trim(), scope: $('#c_scope').value, emoji: $('#c_emoji').value.trim() || '🎉',
      theme: $('#c_theme').value, enabled: $('#c_enabled').checked, doodle_url: cDoodle, on_date: on
    }).then(function (r) { if (r.data && r.data.ok) { toast('Saved.'); show('celebrations'); loadCelebrations(); } else toast((r.data && r.data.error) || 'Could not save.'); });
  });
  $('#celDeleteBtn').addEventListener('click', function () {
    if (!editingCel) return;
    var own = $('#c_builtinNote').hidden;
    ask(own ? 'Delete this celebration?' : 'Go back to the calendar’s own words and date?', own ? 'Delete celebration' : 'Use the calendar’s words').then(function (ok) {
      if (ok) post('cel_delete', { id: editingCel }).then(function () { toast('Deleted.'); show('celebrations'); loadCelebrations(); });
    });
  });

  /* ---- Communities (member-portal Spaces / Groups) ---- */
  function loadCommunities() {
    var box = $('#commList');
    box.innerHTML = '<p class="muted">Loading…</p>';
    api('comm_list').then(function (r) {
      if (!r.data || !r.data.ok) { box.innerHTML = '<p class="muted">Could not load.</p>'; return; }
      var rows = r.data.communities || [];
      box.innerHTML = rows.length ? rows.map(function (c) {
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(c.name) +
          (parseInt(c.enabled, 10) ? '' : ' <span class="badge draft">Hidden</span>') + '</div>' +
          '<div class="entry-meta">' + escapeHtml(c.url) + '</div></div>' +
          '<div class="entry-ops"><button class="btn btn-outline btn-sm" data-commedit="' + c.id + '">Edit</button></div></div>';
      }).join('') : emptyHtml('No communities yet.', 'Add your Google Chat Spaces or Groups so members can find them in the portal.');
    });
  }
  $('#commList').addEventListener('click', function (e) { var b = e.target.closest('[data-commedit]'); if (b) openComm(+b.getAttribute('data-commedit')); });
  $('#newCommBtn').addEventListener('click', function () { openComm(null); });
  $('#commBackBtn').addEventListener('click', function () { show('communities'); loadCommunities(); });
  var editingComm = null;
  function openComm(id) {
    editingComm = id; $('#commForm').reset(); $('#m_enabled').checked = true; $('#m_sort').value = 0;
    $('#commDeleteBtn').hidden = !id; show('commEdit');
    if (!id) return;
    api('comm_list').then(function (r) {
      var c = (r.data.communities || []).filter(function (x) { return +x.id === id; })[0]; if (!c) return;
      $('#m_name').value = c.name || ''; $('#m_description').value = c.description || ''; $('#m_url').value = c.url || '';
      $('#m_sort').value = parseInt(c.sort, 10) || 0; $('#m_enabled').checked = parseInt(c.enabled, 10) !== 0;
    });
  }
  $('#commSaveBtn').addEventListener('click', function () {
    var name = $('#m_name').value.trim(), url = $('#m_url').value.trim();
    if (!name) { toast('A name is required.'); return; }
    if (!/^https:\/\//i.test(url)) { toast('A valid https:// link is required.'); return; }
    post('comm_save', {
      id: editingComm || 0, name: name, description: $('#m_description').value.trim(),
      url: url, sort: parseInt($('#m_sort').value, 10) || 0, enabled: $('#m_enabled').checked
    }).then(function (r) { if (r.data && r.data.ok) { toast('Saved.'); show('communities'); loadCommunities(); } else toast((r.data && r.data.error) || 'Could not save.'); });
  });
  $('#commDeleteBtn').addEventListener('click', function () {
    if (!editingComm) return;
    ask('Delete this community?', 'Delete community').then(function (ok) {
      if (ok) post('comm_delete', { id: editingComm }).then(function () { toast('Deleted.'); show('communities'); loadCommunities(); });
    });
  });

  /* ---- Webhooks (outbound integrations) ---- */
  var whCatalog = {}, whEndpoints = [];
  var WH_STATUS = { success: 'Delivered', pending: 'Queued', sending: 'Sending', failed: 'Will retry', dead: 'Failed', held: 'Held (endpoint paused)' };
  /* The secret comes back only from adding an endpoint or rotating its secret, and is shown here once. */
  function whRevealSecret(title, secret) {
    $('#whRevealTitle').textContent = title; $('#whSecret').textContent = secret; $('#whReveal').hidden = false;
    $('#whReveal').scrollIntoView({ block: 'nearest' });
  }
  function loadWebhooks() {
    var box = $('#whList'), dlv = $('#whDeliveries');
    box.innerHTML = '<p class="muted">Loading…</p>'; dlv.innerHTML = '';
    api('wh_list').then(function (r) {
      if (!r.data || !r.data.ok) { box.innerHTML = '<p class="muted">Could not load the webhooks. Reload the page to try again.</p>'; return; }
      whCatalog = r.data.events || {};
      if (r.data.pause_after && $('#whPauseAfter')) $('#whPauseAfter').textContent = r.data.pause_after;
      var eps = whEndpoints = r.data.endpoints || [];
      box.innerHTML = eps.length ? eps.map(function (e) {
        var ev = (e.events === '*' || !e.events) ? 'all catalogue events' : escapeHtml(e.events);
        var on = parseInt(e.enabled, 10) === 1, fails = parseInt(e.consecutive_failures, 10) || 0;
        var state = on ? '' : ' <span class="badge draft">' + (e.paused_reason ? 'Paused' : 'Off') + '</span>';
        var meta = ev + ' · secret ' + escapeHtml(e.secret_hint || '') +
          (e.rotating_until ? ' · old secret also signs until ' + escapeHtml(e.rotating_until) + ' UTC' : '') +
          (e.last_success_at ? ' · last delivered ' + escapeHtml(e.last_success_at) + ' UTC' : '') +
          (fails ? ' · ' + fails + ' failed in a row' : '');
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(e.url) + state + '</div>' +
          '<div class="entry-meta">' + meta + '</div>' +
          (!on && e.paused_reason ? '<div class="entry-meta">' + escapeHtml(e.paused_reason) + (e.paused_at ? ' (' + escapeHtml(e.paused_at) + ' UTC)' : '') + '</div>' : '') + '</div>' +
          '<div class="entry-ops">' +
          (on ? '' : '<button class="btn btn-primary btn-sm" data-whresume="' + e.id + '">Resume endpoint</button>') +
          '<button class="btn btn-outline btn-sm" data-whtest="' + e.id + '">Send test event</button>' +
          '<button class="btn btn-outline btn-sm" data-whrotate="' + e.id + '">Rotate secret</button>' +
          '<button class="btn btn-outline btn-sm" data-whedit="' + e.id + '">Edit endpoint</button></div></div>';
      }).join('') : emptyHtml('No endpoints yet.', 'Add one to start sending signed events.');
      var urlOf = {}; eps.forEach(function (e) { urlOf[e.id] = e.url; });
      var ds = r.data.deliveries || [];
      dlv.innerHTML = ds.length ? '<div class="sui-scroll"><table class="sui-table" aria-label="Recent webhook deliveries, newest first"><thead><tr>' +
        '<th scope="col">Event</th><th scope="col">Endpoint</th><th scope="col">Result</th><th scope="col" class="num">HTTP</th><th scope="col" class="num">Time</th><th scope="col" class="num">Attempts</th><th scope="col">Error / next try</th><th scope="col">When (UTC)</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead><tbody>' +
        ds.map(function (d) {
          var retry = (d.status === 'failed' || d.status === 'dead' || d.status === 'held') ? '<button class="btn btn-outline btn-sm" data-whretry="' + d.id + '">Retry delivery</button>' : '';
          var note = d.last_error ? escapeHtml(d.last_error) : '';
          if (d.status === 'failed' && d.next_attempt_at) note += (note ? ' · ' : '') + 'next try ' + escapeHtml(d.next_attempt_at);
          return '<tr><td>' + escapeHtml(d.event) + (parseInt(d.is_test, 10) ? ' <span class="badge draft">Test</span>' : '') + ' <span class="muted tiny">#' + d.id + '</span></td>' +
            '<td>' + escapeHtml(urlOf[d.endpoint_id] || ('#' + d.endpoint_id)) + '</td>' +
            '<td><span class="badge ' + (d.status === 'success' ? '' : 'draft') + '">' + escapeHtml(WH_STATUS[d.status] || d.status) + '</span></td>' +
            '<td class="num">' + (parseInt(d.last_code, 10) || '—') + '</td>' +
            '<td class="num">' + (parseInt(d.duration_ms, 10) ? parseInt(d.duration_ms, 10) + ' ms' : '—') + '</td>' +
            '<td class="num">' + (parseInt(d.attempts, 10) || 0) + '</td>' +
            '<td>' + (note || '—') + '</td><td>' + escapeHtml(d.updated_at || '') + '</td><td>' + retry + '</td></tr>';
        }).join('') + '</tbody></table></div>' : emptyHtml('No deliveries yet.', 'Send a test event to an endpoint to see one here.');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load the webhooks. Check the connection and reload.</p>'; });
  }
  function whButtonBusy(b, busyLabel, p) {
    b.disabled = true; var lbl = b.textContent; b.textContent = busyLabel;
    return p.catch(function () { toast('Network error. Nothing was changed; try again.', false); }).finally(function () { b.disabled = false; b.textContent = lbl; });
  }
  $('#whList').addEventListener('click', function (e) {
    var ed = e.target.closest('[data-whedit]'), tt = e.target.closest('[data-whtest]'),
        rot = e.target.closest('[data-whrotate]'), res = e.target.closest('[data-whresume]');
    if (ed) { openWh(+ed.getAttribute('data-whedit')); return; }
    if (tt) {
      whButtonBusy(tt, 'Sending…', post('wh_test', { id: +tt.getAttribute('data-whtest') }).then(function (r) {
        var x = (r.data && r.data.result) || {};
        toast(x.ok ? 'Test event delivered: HTTP ' + x.code + ' in ' + (x.ms || 0) + ' ms.' : ('Test event failed: ' + (x.error || ('HTTP ' + (x.code || 0)))), !!x.ok);
        loadWebhooks();
      }));
      return;
    }
    if (rot) {
      ask('Rotate the signing secret for this endpoint?', 'Rotate secret', 'A new secret signs every delivery from now on. For the next 24 hours the old one also signs, in X-AV-Signature-Previous, so the receiver can be updated without missing anything.').then(function (ok) {
        if (!ok) return;
        whButtonBusy(rot, 'Rotating…', post('wh_rotate', { id: +rot.getAttribute('data-whrotate') }).then(function (r) {
          if (r.data && r.data.ok) { whRevealSecret('New signing secret', r.data.secret); toast('Secret rotated. Copy the new one now.', true); loadWebhooks(); }
          else toast((r.data && r.data.error) || 'Could not rotate the secret.', false);
        }));
      });
      return;
    }
    if (res) {
      whButtonBusy(res, 'Resuming…', post('wh_resume', { id: +res.getAttribute('data-whresume') }).then(function (r) {
        if (r.data && r.data.ok) { toast('Endpoint resumed. ' + (r.data.requeued || 0) + ' held deliveries queued.', true); loadWebhooks(); }
        else toast((r.data && r.data.error) || 'Could not resume the endpoint.', false);
      }));
    }
  });
  $('#whDeliveries').addEventListener('click', function (e) {
    var b = e.target.closest('[data-whretry]'); if (!b) return;
    whButtonBusy(b, 'Sending…', post('wh_retry', { id: +b.getAttribute('data-whretry') }).then(function (r) {
      var x = (r.data && r.data.result) || {};
      toast(x.ok ? 'Delivered: HTTP ' + x.code + ' in ' + (x.ms || 0) + ' ms.' : ('Not delivered: ' + (x.error || ('HTTP ' + (x.code || 0)))), !!x.ok);
      loadWebhooks();
    }));
  });
  $('#whCopySecret').addEventListener('click', function () {
    var s = $('#whSecret').textContent;
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(s).then(function () { toast('Secret copied.', true); }, function () { toast('Could not copy. Select the secret and copy it by hand.', false); });
    else toast('Could not copy. Select the secret and copy it by hand.', false);
  });
  $('#whHideSecret').addEventListener('click', function () { $('#whSecret').textContent = ''; $('#whReveal').hidden = true; });
  $('#newWhBtn').addEventListener('click', function () { openWh(null); });
  if ($('#whRunBtn')) $('#whRunBtn').addEventListener('click', function () {
    var b = this; b.disabled = true; var l = b.textContent; b.textContent = 'Running…';
    post('wh_run', {}).then(function (r) {
      var x = (r.data && r.data.result) || {};
      toast('Queue run — delivered ' + (x.ok || 0) + ' of ' + (x.processed || 0) + ' due.');
      loadWebhooks();
    }).catch(function () { toast('Network error.'); }).finally(function () { b.disabled = false; b.textContent = l; });
  });

  /* ---- API tokens (inbound integrations) ---- */
  var atScopesRendered = false;
  function loadAppTokens() {
    var box = $('#atList'); if (!box) return;
    api('apptoken_list').then(function (r) {
      var d = r.data || {}; if (!d.ok) { box.innerHTML = '<p class="muted">Could not load tokens.</p>'; return; }
      if (!atScopesRendered) {
        $('#atScopes').innerHTML = Object.keys(d.scopes || {}).map(function (k) {
          return '<label class="fld checkbox" style="margin:4px 0"><input type="checkbox" class="at-scope" value="' + escapeHtml(k) +
            '"' + (k === 'community:read' ? ' checked' : '') + '> <span><code>' + escapeHtml(k) + '</code> — ' + escapeHtml(d.scopes[k]) + '</span></label>';
        }).join('');
        atScopesRendered = true;
      }
      var ts = d.tokens || [];
      box.innerHTML = ts.length ? ts.map(function (t) {
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(t.name) +
          (parseInt(t.revoked, 10) ? ' <span class="badge draft">Revoked</span>' : '') + '</div>' +
          '<div class="entry-meta">' + escapeHtml(t.scopes || '—') + ' · created ' + escapeHtml(t.created_at) +
          (t.last_used ? ' · last used ' + escapeHtml(t.last_used) : ' · never used') + '</div></div>' +
          '<div class="entry-ops">' + (parseInt(t.revoked, 10) ? '' : '<button class="btn btn-outline btn-sm danger" data-atrevoke="' + t.id + '">Revoke</button>') + '</div></div>';
      }).join('') : emptyHtml('No tokens yet.');
    });
  }
  if ($('#atCreate')) {
    $('#atCreate').addEventListener('click', function () {
      var name = $('#atName').value.trim();
      var scopes = Array.prototype.map.call(document.querySelectorAll('.at-scope:checked'), function (c) { return c.value; });
      if (!scopes.length) { toast('Pick at least one scope.'); return; }
      var btn = this; btn.disabled = true;
      post('apptoken_create', { name: name, scopes: scopes }).then(function (r) {
        if (r.data && r.data.ok) {
          $('#atToken').textContent = r.data.token; $('#atReveal').hidden = false;
          $('#atName').value = ''; toast('Token created — copy it now.'); loadAppTokens();
        } else toast((r.data && r.data.error) || 'Could not create token.');
      }).catch(function () { toast('Network error.'); }).finally(function () { btn.disabled = false; });
    });
    $('#atList').addEventListener('click', function (e) {
      var b = e.target.closest('[data-atrevoke]'); if (!b) return;
      ask('Revoke this token?', 'Revoke token', 'Apps using it will stop working immediately.').then(function (ok) {
        if (ok) post('apptoken_revoke', { id: +b.getAttribute('data-atrevoke') }).then(function () { toast('Revoked.'); loadAppTokens(); });
      });
    });
  }
  $('#whBackBtn').addEventListener('click', function () { show('webhooks'); loadWebhooks(); });
  var editingWh = null;
  function renderWhEvents(selected) {
    var all = selected === '*' || !selected;
    var sel = all ? [] : String(selected).split(',').map(function (s) { return s.trim(); });
    var html = '<label class="wh-ev" style="display:block;margin:6px 0"><input type="checkbox" id="w_ev_all" ' + (all ? 'checked' : '') + '> <b>All events in the catalogue (*)</b></label>';
    var names = Object.keys(whCatalog);
    /* A subscription saved by name or prefix (engage.*) that the catalogue does not list stays ticked, so saving keeps it. */
    sel.forEach(function (k) { if (k && names.indexOf(k) < 0) names.push(k); });
    names.forEach(function (k) {
      html += '<label class="wh-ev" style="display:block;margin:6px 0"><input type="checkbox" class="w-ev" value="' + escapeHtml(k) + '" ' +
        (sel.indexOf(k) >= 0 ? 'checked' : '') + (all ? ' disabled' : '') + '> ' + escapeHtml(k) +
        ' <span class="muted">— ' + escapeHtml(whCatalog[k] || 'not in the catalogue') + '</span></label>';
    });
    $('#w_events').innerHTML = html;
    $('#w_ev_all').addEventListener('change', function () {
      document.querySelectorAll('.w-ev').forEach(function (c) { c.disabled = $('#w_ev_all').checked; });
    });
  }
  function openWh(id) {
    editingWh = id; $('#whForm').reset(); $('#w_enabled').checked = true;
    $('#w_secret_note').textContent = id ? 'The signing secret is not shown again. To get a new one, choose Rotate secret on the list.' : 'A signing secret is made when you save, and shown once.';
    $('#whDeleteBtn').hidden = !id; show('whEdit');
    if (!id) { renderWhEvents('*'); return; }
    var e = whEndpoints.filter(function (x) { return +x.id === id; })[0];
    if (!e) { toast('That endpoint is no longer there.', false); show('webhooks'); loadWebhooks(); return; }
    $('#w_url').value = e.url || ''; $('#w_enabled').checked = parseInt(e.enabled, 10) !== 0;
    renderWhEvents(e.events || '*');
  }
  $('#whSaveBtn').addEventListener('click', function () {
    var url = $('#w_url').value.trim();
    if (!/^https:\/\//i.test(url) && !/^http:\/\/(localhost|127\.0\.0\.1)([:\/]|$)/i.test(url)) { toast('Enter the full https:// address of the endpoint.', false); return; }
    var events = '*';
    if (!$('#w_ev_all') || !$('#w_ev_all').checked) {
      var picked = Array.prototype.map.call(document.querySelectorAll('.w-ev:checked'), function (c) { return c.value; });
      if (!picked.length) { toast('Pick at least one event, or All events.', false); return; }
      events = picked.join(',');
    }
    var b = this, isNew = !editingWh;
    whButtonBusy(b, 'Saving…', post('wh_save', { id: editingWh || 0, url: url, events: events, enabled: $('#w_enabled').checked }).then(function (r) {
      if (!(r.data && r.data.ok)) { toast((r.data && r.data.error) || 'Could not save the endpoint.', false); return; }
      toast(isNew ? 'Endpoint added. Copy its signing secret now.' : 'Endpoint saved.', true);
      show('webhooks'); loadWebhooks();
      if (isNew && r.data.secret) whRevealSecret('Signing secret for the new endpoint', r.data.secret);
    }));
  });
  $('#whDeleteBtn').addEventListener('click', function () {
    if (!editingWh) return;
    ask('Delete this endpoint and its delivery log?', 'Delete endpoint', 'Nothing more is sent to it, and its deliveries are removed from the log.').then(function (ok) {
      if (ok) post('wh_delete', { id: editingWh }).then(function (r) {
        if (r.data && r.data.ok) { toast('Endpoint deleted.', true); show('webhooks'); loadWebhooks(); }
        else toast((r.data && r.data.error) || 'Could not delete the endpoint.', false);
      });
    });
  });

  /* ---- Overview (landing dashboard) ---- */
  function ovCard(opts) {
    return '<button class="ov-card" data-go="' + opts.go + '">' +
      '<span class="ov-card-ico">' + opts.ico + '</span>' +
      '<span class="ov-card-num">' + opts.num + '</span>' +
      '<span class="ov-card-label">' + escapeHtml(opts.label) + '</span>' +
      (opts.sub ? '<span class="ov-card-sub">' + escapeHtml(opts.sub) + '</span>' : '') +
      '</button>';
  }
  // Report §21/§31 — the leadership brief. Critical first, because the whole
  // point is that a leader reads the top and can stop. Every figure here was
  // counted by lib/Brief.php; the model only phrases them, and the footer says
  // which so nobody has to wonder whether a number was inferred.
  var BRIEF_SECTIONS = [
    ['critical',    'Critical',    'Needs a decision this week'],
    ['attention',   'Attention',   'Worth your eye, not yet urgent'],
    ['opportunity', 'Opportunity', 'Someone has earned a review'],
    ['growth',      'Growth',      'Measured against the last brief']
  ];

  function briefHtml(b) {
    if (!b || !b.narrative) {
      return '<div class="brief-empty"><p><b>No brief yet for this period.</b></p>'
        + '<p class="muted">One is written automatically each week. Use <b>Generate now</b> to write it immediately.</p></div>';
    }
    var n = b.narrative || {}, total = 0;
    BRIEF_SECTIONS.forEach(function (s) { total += ((n[s[0]] || []).length); });

    var html = '<p class="brief-headline">' + escapeHtml(n.headline || '') + '</p>';
    if (!total) {
      html += '<div class="brief-empty"><p><b>Nothing needs your attention this period.</b></p>'
            + '<p class="muted">No relationships at risk, no overdue commitments, nobody awaiting a review.</p></div>';
    }
    BRIEF_SECTIONS.forEach(function (sec) {
      var key = sec[0], items = n[key] || [];
      if (!items.length) return;
      html += '<div class="brief-sec brief-' + key + '">'
            + '<h4><span class="brief-count">' + items.length + '</span> ' + escapeHtml(sec[1])
            + ' <span class="brief-sub">' + escapeHtml(sec[2]) + '</span></h4><ul>'
            + items.map(function (i) { return '<li>' + escapeHtml(i) + '</li>'; }).join('')
            + '</ul></div>';
    });

    var src = b.source === 'computed'
      ? 'Figures counted from the records; wording generated without a model.'
      : 'Figures counted from the records; wording written by ' + escapeHtml(b.source) + '.';
    html += '<p class="brief-foot">' + escapeHtml((b.from || '').slice(0, 10)) + ' to '
          + escapeHtml((b.to || '').slice(0, 10)) + ' · ' + src + '</p>';
    return html;
  }

  function loadBrief() {
    var box = $('#ovBriefBody'), sec = $('#ovBrief');
    if (!box || !sec) return;
    sec.hidden = false;
    box.innerHTML = '<p class="muted">Loading the brief…</p>';
    var period = ($('#ovBriefPeriod') || {}).value || 'week';
    api('brief_latest&period=' + encodeURIComponent(period)).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load the brief.</p>'; return; }
      box.innerHTML = briefHtml(d.brief);
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load the brief.</p>'; });
  }

  $('#ovBriefPeriod') && $('#ovBriefPeriod').addEventListener('change', loadBrief);
  $('#ovBriefRun') && $('#ovBriefRun').addEventListener('click', function () {
    var btn = this, box = $('#ovBriefBody');
    var period = ($('#ovBriefPeriod') || {}).value || 'week';
    btn.disabled = true;
    var was = btn.textContent; btn.textContent = 'Working…';
    if (box) box.innerHTML = '<p class="muted">Counting every pairing — this can take a minute.</p>';
    post('brief_run', { period: period }).then(function (r) {
      btn.disabled = false; btn.textContent = was;
      var d = r.data || {};
      if (!d.ok) { if (box) box.innerHTML = '<p class="muted">' + escapeHtml(d.error || 'That did not work.') + '</p>'; return; }
      if (box) box.innerHTML = briefHtml(d.brief);
    }).catch(function () {
      btn.disabled = false; btn.textContent = was;
      if (box) box.innerHTML = '<p class="muted">The request failed.</p>';
    });
  });

  /* ── Waiting on you: every queue that needs a person (lib/StudioToday.php) ──
     Loading, nothing waiting, a queue that could not be counted, and an error
     with a retry are four different screens — never one silent empty list. */
  var todayFilter = 'all';
  /* One queue's items, each with its owner and due date; take it, give it, hand it back. */
  function loadQueue(box, q) {
    box.innerHTML = '<p class="muted tiny">Loading…</p>';
    api('queue_board&queue=' + encodeURIComponent(q) + '&filter=' + encodeURIComponent(todayFilter === 'all' ? 'all' : todayFilter)).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted tiny">' + escapeHtml(d.error || 'Could not load this queue.') + '</p>'; return; }
      if (!(d.items || []).length) { box.innerHTML = '<p class="muted tiny">Nothing here' + (d.filter !== 'all' ? ' under this filter' : '') + '.</p>'; return; }
      var opts = (d.admins || []).map(function (a) { return '<option value="' + escapeHtml(a.email) + '">' + escapeHtml(a.email) + '</option>'; }).join('');
      box.innerHTML = '<div class="sui-scroll"><table class="sui-table" aria-label="Waiting items, with owner and due date"><thead><tr><th scope="col">Item</th><th scope="col">Waiting since</th><th scope="col">Owner</th><th scope="col">Due</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead><tbody>' + d.items.map(function (it) {
        return '<tr' + (it.late ? ' class="is-late"' : '') + ' data-q-row="' + it.id + '"><td>#' + it.id + ' ' + escapeHtml(it.what || '') + (it.note ? '<br><span class="muted tiny">' + escapeHtml(it.note) + '</span>' : '') + '</td>'
          + '<td>' + escapeHtml(String(it.since || '').slice(0, 10)) + '</td>'
          + '<td>' + (it.assignee ? escapeHtml(it.mine ? 'You' : it.assignee) : '<span class="muted">Nobody</span>') + '</td>'
          + '<td>' + escapeHtml(it.due_by || '') + (it.late ? ' <b>late</b>' : '') + '</td>'
          + '<td><div class="ov-q-act">'
          + (it.mine ? '' : '<button type="button" class="btn btn-outline btn-sm" data-q-take="' + it.id + '">Take it</button>')
          + '<select data-q-who aria-label="Give to"><option value="">Give to…</option>' + opts + '</select>'
          + '<input type="date" data-q-due aria-label="Due by" value="' + escapeHtml(it.assignee ? it.due_by : '') + '">'
          + '<button type="button" class="btn btn-outline btn-sm" data-q-give="' + it.id + '">Save</button>'
          + (it.assignee ? '<button type="button" class="btn btn-outline btn-sm" data-q-release="' + it.id + '">Hand back</button>' : '')
          + '</div></td></tr>';
      }).join('') + '</tbody></table></div>';
    });
  }
  function queueAct(box, q, payload, action) {
    post(action, Object.assign({ queue: q }, payload)).then(function (r) {
      var d = r.data || {};
      toast(d.ok ? (action === 'queue_release' ? 'Handed back.' : 'Saved: ' + (d.assignee || '') + ', due ' + (d.due_by || '') + '.') : (d.error || 'Could not save.'), !d.ok);
      if (d.ok) { loadQueue(box, q); }
    });
  }
  function loadToday() {
    var list = $('#ovTodayList'), count = $('#ovTodayCount'); if (!list) return;
    list.innerHTML = '<li class="muted">Loading…</li>';
    api('today').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { list.innerHTML = '<li class="muted">Could not see what is waiting. <button class="btn btn-outline btn-sm" id="ovTodayRetry">Retry</button></li>'; count.textContent = ''; return; }
      var items = d.items || [], errs = d.errors || [];
      /* Mine / Unassigned / Late: an owned queue shows only when it has items of that kind. */
      if (todayFilter !== 'all') items = items.filter(function (it) { return it.queue ? (+it[todayFilter] || 0) > 0 : (todayFilter === 'late' && it.key === 'late_mine'); });
      var rows = items.map(function (it) {
        var own = it.queue ? '<span class="ov-today-own">' + (+it.mine || 0) + ' yours · ' + (+it.unassigned || 0) + ' unassigned' + ((+it.late || 0) ? ' · <b class="is-late">' + (+it.late) + ' late</b>' : '') + '</span>' : '';
        return '<li class="ov-today-row"><button type="button" class="ov-today-item' + (it.tone === 'money' ? ' is-money' : it.tone === 'warn' ? ' is-warn' : '') + '" data-today-go="' + escapeHtml(it.go) + '" data-today-tab="' + escapeHtml(it.tab || '') + '">'
          + '<span class="ov-today-n">' + (it.tone === 'warn' && it.key !== 'late_mine' ? '!' : Number(it.n).toLocaleString('en-NG')) + '</span>'
          + '<span class="ov-today-txt"><strong>' + escapeHtml(it.label) + '</strong><span>' + escapeHtml(it.sub) + '</span>' + own + '</span>'
          + '<span class="ov-today-go" aria-hidden="true">Open →</span></button>'
          + (it.queue ? '<button type="button" class="btn btn-outline btn-sm ov-today-owners" data-today-queue="' + escapeHtml(it.queue) + '" aria-expanded="false">Owners and due dates</button><div class="ov-q" data-today-qbox="' + escapeHtml(it.queue) + '" hidden></div>' : '')
          + '</li>';
      });
      errs.forEach(function (e) {
        rows.push('<li><button type="button" class="ov-today-item is-warn" data-today-go="' + escapeHtml(e.go) + '" data-today-tab="' + escapeHtml(e.tab || '') + '"><span class="ov-today-n">?</span>'
          + '<span class="ov-today-txt"><strong>' + escapeHtml(e.label) + '</strong><span>Could not be counted just now — open it to check.</span></span><span class="ov-today-go" aria-hidden="true">Open →</span></button></li>');
      });
      list.innerHTML = rows.length ? rows.join('') : '<li class="ov-today-clear">Nothing is waiting on you. Everything that needs a person has been dealt with.</li>';
      var n = items.length;
      count.textContent = n ? n + ' thing' + (n === 1 ? '' : 's') + ' waiting on you' : 'Nothing is waiting on you';
    }).catch(function () { list.innerHTML = '<li class="muted">Could not see what is waiting. <button class="btn btn-outline btn-sm" id="ovTodayRetry">Retry</button></li>'; });
  }

  function loadOverview() {
    loadBrief();
    loadToday();
    var grid = $('#ovGrid'), health = $('#ovHealth'), alert = $('#ovMailAlert');
    if (grid) grid.innerHTML = '<p class="muted" style="grid-column:1/-1">Loading…</p>';
    return api('dashboard').then(function (r) {
      var d = (r.data && r.data.ok) ? r.data : null;
      if (!d) { if (grid) grid.innerHTML = '<p class="muted" style="grid-column:1/-1">Could not load the overview.</p>'; return; }
      var s = d.stats || {};
      var I = {
        diary: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h10a2 2 0 0 1 2 2v14H6a2 2 0 0 1-2-2V4z"/><path d="M16 6h4v12a2 2 0 0 1-2 2"/></svg>',
        mod:   '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 3v5c0 4.2-2.9 7.3-7 8-4.1-.7-7-3.8-7-8V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg>',
        inbox: '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12h5l2 3h4l2-3h5"/><path d="M5 5h14a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2z"/></svg>',
        member:'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.5"/><path d="M3 20c0-3.6 2.7-5.5 6-5.5"/><path d="M15 12l2 2 4-4"/></svg>',
        mail:  '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/></svg>',
        acad:  '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M12 4L2 9l10 5 10-5-10-5z"/><path d="M6 11v5c0 1.3 2.7 2.5 6 2.5s6-1.2 6-2.5v-5"/></svg>'
      };
      grid.innerHTML = [
        ovCard({ go: 'entries', ico: I.diary, num: s.diary_published || 0, label: 'Diary entries', sub: (s.diary_drafts || 0) + ' draft' + ((s.diary_drafts === 1) ? '' : 's') }),
        ovCard({ go: 'moderation', ico: I.mod, num: s.moderation || 0, label: 'Awaiting review', sub: (s.moderation ? 'Needs attention' : 'All clear') }),
        ovCard({ go: 'members', ico: I.member, num: s.members || 0, label: 'Active members' }),
        ovCard({ go: 'inbox', ico: I.inbox, num: s.inbox || 0, label: 'Inbox messages', sub: (s.subscribers || 0) + ' subscriber' + ((s.subscribers === 1) ? '' : 's') }),
        ovCard({ go: 'academy', ico: I.acad, num: s.courses_published || 0, label: 'Published courses', sub: (s.enrolments || 0) + ' enrolment' + ((s.enrolments === 1) ? '' : 's') }),
        ovCard({ go: 'system', ico: I.mail, num: (d.email && d.email.configured) ? '✓' : '—', label: 'Email delivery', sub: (d.email && d.email.label) || '' })
      ].join('');

      // Email/delivery banner — only when something needs the owner's attention.
      if (alert) {
        if (d.email && !d.email.configured) {
          alert.hidden = false;
          alert.className = 'ov-alert ov-alert-warn';
          alert.innerHTML = '<strong>Email isn’t configured yet.</strong> Members won’t get sign-in codes, receipts or notifications until SMTP is set. ' +
            'Set <code>SMTP_HOST</code>, <code>SMTP_USERNAME</code> and <code>AV_SMTP_PASSWORD</code> (a Gmail App Password), then ' +
            '<button class="ov-link" data-go="system">send a test from System →</button>';
        } else { alert.hidden = true; }
      }

      if (health) {
        var h = d.health || {}, parts = [];
        if (h.ok) parts.push('<span class="ov-dot ok"></span>' + h.ok + ' ready');
        if (h.warn) parts.push('<span class="ov-dot warn"></span>' + h.warn + ' optional');
        if (h.off) parts.push('<span class="ov-dot off"></span>' + h.off + ' needs attention');
        health.innerHTML = parts.length ? parts.join('<span class="ov-sep">·</span>') : '<span class="muted">No checks reported.</span>';
      }
    }).catch(function () { if (grid) grid.innerHTML = '<p class="muted" style="grid-column:1/-1">Could not load the overview.</p>'; });
  }
  (function () {
    var ov = $('#overviewView'); if (!ov) return;
    ov.addEventListener('click', function (e) {
      var go = e.target.closest('[data-go]'); if (!go) return;
      var which = go.getAttribute('data-go'), then = go.getAttribute('data-then');
      activateTab(which);
      if (then === 'new') { var nb = $('#newBtn'); if (nb) nb.click(); }
    });
    var rb = $('#ovRefreshBtn'); if (rb) rb.addEventListener('click', loadOverview);
  })();

  /* ---- Guide: how-to + AI assistant ---- */
  (function () {
    var form = $('#guideForm'); if (!form) return;
    var input = $('#guideInput'), chat = $('#guideChat'), send = $('#guideSend');
    var history = [];
    function bubble(role, text, pending) {
      var el = document.createElement('div');
      el.className = 'gc-msg gc-' + role + (pending ? ' gc-pending' : '');
      el.textContent = text;
      chat.appendChild(el); chat.scrollTop = chat.scrollHeight;
      return el;
    }
    function ask(q) {
      q = (q || '').trim(); if (!q) return;
      bubble('user', q);
      input.value = ''; send.disabled = true;
      var pending = bubble('bot', 'Thinking…', true);
      post('guide_ask', { q: q, history: history.slice(-8) }).then(function (r) {
        var d = r.data || {};
        pending.classList.remove('gc-pending');
        pending.textContent = d.answer || 'Sorry — no answer.';
        history.push({ role: 'member', text: q }); history.push({ role: 'bot', text: d.answer || '' });
      }).catch(function () { pending.classList.remove('gc-pending'); pending.textContent = 'Network error — please try again.'; })
        .finally(function () { send.disabled = false; input.focus(); });
    }
    form.addEventListener('submit', function (e) { e.preventDefault(); ask(input.value); });
    var sug = $('#guideSuggest');
    if (sug) sug.addEventListener('click', function (e) { var c = e.target.closest('.guide-chip'); if (c) ask(c.textContent); });
  })();

  /* ---- Mentorship (mentor–mentee management) ---- */
  var mtSeg = 'org', mtTab = 'overview', mtPick = { mentor: null, mentee: null };
  function statCard(n, label) { return '<div class="ov-card" style="cursor:default"><span class="ov-card-num">' + n + '</span><span class="ov-card-label">' + escapeHtml(label) + '</span></div>'; }
  function loadMentorship() {
    var ex = $('#mtExport'); if (ex) ex.setAttribute('href', API + '?action=mentorship_export&segment=' + mtSeg);
    api('mentorship_stats').then(function (r) {
      var s = (r.data && r.data.stats) || {}, g = function (o) { return (o && o[mtSeg]) || 0; };
      var grid = $('#mtStats'); if (grid) grid.innerHTML = [
        statCard(g(s.mentors_pending), 'Awaiting approval'),
        statCard(g(s.mentors_approved), 'Approved mentors'),
        statCard(g(s.pairs_active), 'Active pairings'),
        statCard(g(s.pairs_pending), 'Pending requests'),
        statCard(s.inactive || 0, 'Need attention')
      ].join('');
    });
    mtLoadCohortOptions();
    mtRenderTab();
    mtBadges();
  }
  function mtBadges() {
    fetch(API + '?action=mentorship_mentors&approval=pending&segment=' + mtSeg, { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
      var n = (d.mentors || []).length, b = $('#mtApprBadge'); if (b) { b.textContent = n; b.hidden = !n; }
    }).catch(function () {});
    fetch(API + '?action=mentorship_inactive', { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
      var n = (d.pairs || []).length, b = $('#mtInactBadge'); if (b) { b.textContent = n; b.hidden = !n; }
    }).catch(function () {});
    // The badge counts only Red — Amber is worth reading, Red is worth acting on,
    // and a badge that counts both trains people to ignore it.
    fetch(API + '?action=mentorship_health', { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
      var n = ((d.counts || {}).red) || 0, b = $('#mtHealthBadge'); if (b) { b.textContent = n; b.hidden = !n; }
    }).catch(function () {});
    // Counts only those who MEET the criteria — someone merely approaching is
    // worth reading, not worth a badge demanding attention.
    fetch(API + '?action=promotion_queue', { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
      var n = (d.queue || []).filter(function (p) { return p.ready; }).length, b = $('#mtPromoBadge');
      if (b) { b.textContent = n; b.hidden = !n; }
    }).catch(function () {});
  }
  function mtRenderTab() {
    var st = $('#mtStats'); if (st) st.hidden = (mtTab === 'overview');
    ['overview', 'pairings', 'approvals', 'cohorts', 'inactive', 'health', 'promotions', 'circles'].forEach(function (t) { var el = $('#mt' + t.charAt(0).toUpperCase() + t.slice(1)); if (el) el.hidden = (t !== mtTab); });
    document.querySelectorAll('.subtab[data-mt]').forEach(function (b) { b.classList.toggle('active', b.getAttribute('data-mt') === mtTab); });
    if (mtTab === 'overview') coiDash();
    else if (mtTab === 'pairings') mtPairings();
    else if (mtTab === 'approvals') mtApprovals();
    else if (mtTab === 'cohorts') mtCohorts();
    else if (mtTab === 'health') mtHealth();
    else if (mtTab === 'promotions') mtPromotions();
    else if (mtTab === 'circles') mtCircles();
    else mtInactive();
  }

  /* ── COI overview: the dashboard (lib/CoiDashboard.php, ADR 0154) ──
     Figures against the period before, twelve weeks of sessions and attendance
     (two charts, never one with two scales), what needs a person, and every
     circle and Lead in a table you can sort and search. Reads only. */
  var coiDays = 30, coiTables = false, coiData = null, coiSort = { circles: ['flags', -1], leads: ['unsafe', -1] }, coiQ = '';
  function coiPct(v) { return v === null || v === undefined ? '—' : v + '%'; }
  function coiDelta(k, now, prev) {
    if (prev === undefined || prev === null || now === null || now === undefined) return '';
    var d = now - prev, unit = (k === 'sessions') ? '' : ' pts';
    if (d === 0) return '<span class="coi-delta">No change on the ' + coiDays + ' days before</span>';
    return '<span class="coi-delta">' + (d > 0 ? '▲ ' : '▼ ') + Math.abs(d) + unit + ' on the ' + coiDays + ' days before</span>';
  }
  function coiTile(k, label, v, isPct) {
    v = v || {};
    return '<div class="coi-tile"><span class="coi-tile-label">' + escapeHtml(label) + '</span>'
      + '<span class="coi-tile-num">' + (isPct ? coiPct(v.now) : (v.now === null || v.now === undefined ? '—' : v.now)) + '</span>'
      + coiDelta(k, v.now, v.prev) + '<span class="coi-tile-note">' + escapeHtml(v.note || '') + '</span></div>';
  }
  function coiDay(d) { return d ? new Date(d + 'T00:00:00Z').toLocaleDateString(undefined, { day: 'numeric', month: 'short', timeZone: 'UTC' }) : ''; }
  var coiAllAttn = false;
  function coiWeek(w) { var d = new Date(w + 'T00:00:00Z'); return d.toLocaleDateString(undefined, { day: 'numeric', month: 'short', timeZone: 'UTC' }); }
  /* One series per chart, one hue: bars for a count, a line for a rate. Hover shows the week's figures. */
  function coiChart(kind, weeks, key, label, max) {
    var W = 560, H = 200, L = 34, R = 10, T = 14, B = 26, iw = W - L - R, ih = H - T - B, n = weeks.length, band = iw / n;
    var vals = weeks.map(function (w) { return w[key]; });
    var top = max || Math.max(4, Math.ceil(Math.max.apply(null, vals.map(function (v) { return v || 0; })) / 4) * 4);
    var y = function (v) { return T + ih - (v / top) * ih; };
    var g = '';
    for (var i = 0; i <= 4; i++) { var gv = top * i / 4, gy = y(gv); g += '<line x1="' + L + '" x2="' + (W - R) + '" y1="' + gy + '" y2="' + gy + '" class="coi-grid"/><text x="' + (L - 6) + '" y="' + (gy + 4) + '" class="coi-axis" text-anchor="end">' + Math.round(gv) + (max ? '%' : '') + '</text>'; }
    var marks = '', hits = '', pts = [];
    weeks.forEach(function (w, i) {
      var cx = L + band * i + band / 2, v = w[key];
      if (i % 2 === (n % 2 === 0 ? 1 : 0) || i === n - 1) marks += '<text x="' + cx + '" y="' + (H - 8) + '" class="coi-axis" text-anchor="middle">' + escapeHtml(coiWeek(w.week)) + '</text>';
      if (kind === 'bar' && v > 0) {
        var bw = Math.min(24, band - 6), bh = ih - (y(v) - T), x0 = cx - bw / 2, y0 = y(v), r = Math.min(4, bh);
        marks += '<path class="coi-bar" d="M' + x0 + ',' + (T + ih) + 'V' + (y0 + r) + 'Q' + x0 + ',' + y0 + ' ' + (x0 + r) + ',' + y0 + 'H' + (x0 + bw - r) + 'Q' + (x0 + bw) + ',' + y0 + ' ' + (x0 + bw) + ',' + (y0 + r) + 'V' + (T + ih) + 'Z"/>';
      }
      if (kind === 'line' && v !== null && v !== undefined) pts.push([cx, y(v)]);
      var tip = 'Week of ' + coiWeek(w.week) + ': ' + (kind === 'bar' ? v + ' session' + (v === 1 ? '' : 's') + ' held' : (v === null ? 'no attendance marked' : v + '% attended (' + w.marked + ' places)'));
      hits += '<rect class="coi-hit" x="' + (L + band * i) + '" y="' + T + '" width="' + band + '" height="' + ih + '" data-tip="' + escapeHtml(tip) + '" data-x="' + cx + '"/>';
    });
    if (kind === 'line' && pts.length) {
      marks += '<polyline class="coi-line" points="' + pts.map(function (p) { return p.join(','); }).join(' ') + '"/>';
      marks += pts.map(function (p) { return '<circle class="coi-dot" cx="' + p[0] + '" cy="' + p[1] + '" r="4"/>'; }).join('');
    }
    return '<figure class="coi-chart"><figcaption>' + escapeHtml(label) + '</figcaption><div class="coi-svgwrap"><svg viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="' + escapeHtml(label) + ', last ' + n + ' weeks">'
      + g + '<line x1="' + L + '" x2="' + (W - R) + '" y1="' + (T + ih) + '" y2="' + (T + ih) + '" class="coi-base"/>' + marks + '<line class="coi-cross" x1="0" x2="0" y1="' + T + '" y2="' + (T + ih) + '" hidden/>' + hits
      + '</svg><div class="coi-tip" role="status" hidden></div></div></figure>';
  }
  function coiWeeksTable(weeks) {
    return '<div class="att-table-wrap"><table class="att-table sui-table"><caption class="sr-only">Sessions and attendance by week</caption><thead><tr><th scope="col">Week of</th><th scope="col">Sessions held</th><th scope="col">Attendance</th><th scope="col">Places marked</th></tr></thead><tbody>'
      + weeks.map(function (w) { return '<tr><td>' + escapeHtml(coiWeek(w.week)) + '</td><td>' + w.held + '</td><td>' + coiPct(w.attendance) + '</td><td>' + w.marked + '</td></tr>'; }).join('') + '</tbody></table></div>';
  }
  var COI_ICON = { critical: '⛔', serious: '▲', warning: '●' }, COI_WORD = { critical: 'Urgent', serious: 'Soon', warning: 'Check' };
  function coiSorted(rows, which) {
    var s = coiSort[which], k = s[0], dir = s[1];
    return rows.slice().sort(function (a, b) {
      var x = a[k], y2 = b[k];
      if (k === 'flags') { x = a.flags.length + a.lapsed; y2 = b.flags.length + b.lapsed; }
      if (x === null || x === undefined) x = -1; if (y2 === null || y2 === undefined) y2 = -1;
      return (typeof x === 'string' ? x.localeCompare(y2) : x - y2) * dir;
    });
  }
  function coiTh(which, k, label) {
    var s = coiSort[which], on = s[0] === k;
    return '<th scope="col" aria-sort="' + (on ? (s[1] > 0 ? 'ascending' : 'descending') : 'none') + '"><button type="button" class="coi-sort" data-coi-sort="' + which + ':' + k + '">' + escapeHtml(label) + (on ? (s[1] > 0 ? ' ↑' : ' ↓') : '') + '</button></th>';
  }
  function coiCirclesTable() {
    var q = coiQ.toLowerCase(), rows = coiSorted(coiData.circles.filter(function (c) { return !q || (c.name + ' ' + c.lead + ' ' + c.level).toLowerCase().indexOf(q) >= 0; }), 'circles');
    if (!coiData.circles.length) return '<p class="muted">No open circles in this pool yet. Open the Circles tab to form them.</p>';
    return '<div class="att-table-wrap"><table class="att-table sui-table coi-table"><caption class="sr-only">Circles, last ' + coiDays + ' days</caption><thead><tr>'
      + coiTh('circles', 'name', 'Circle') + coiTh('circles', 'lead', 'Lead') + coiTh('circles', 'level', 'Level') + coiTh('circles', 'members', 'Members')
      + coiTh('circles', 'held', 'Held') + coiTh('circles', 'attendance', 'Attendance') + coiTh('circles', 'kept', 'Kept') + coiTh('circles', 'last_session', 'Last session') + coiTh('circles', 'flags', 'Needs') + '</tr></thead><tbody>'
      + (rows.length ? rows.map(function (c) {
        var needs = c.flags.slice(); if (c.lapsed) needs.unshift(c.lapsed + ' not marked held');
        return '<tr><th scope="row">' + escapeHtml(c.name) + '</th><td>' + escapeHtml(c.lead) + '</td><td>' + escapeHtml(c.level) + '</td>'
          + '<td class="coi-nw"><span class="coi-fill" aria-hidden="true"><span style="width:' + Math.round(100 * c.members / Math.max(1, c.size)) + '%"></span></span> ' + c.members + ' of ' + c.size + '</td>'
          + '<td>' + c.held + '</td><td>' + coiPct(c.attendance) + '</td><td>' + coiPct(c.kept) + '</td><td class="coi-nw">' + (c.last_session ? escapeHtml(coiDay(c.last_session)) : '<span class="muted">None yet</span>') + '</td>'
          + '<td>' + (needs.length ? '<ul class="coi-needs">' + needs.map(function (f) { return '<li>' + escapeHtml(f) + '</li>'; }).join('') + '</ul>' : '<span class="muted">Nothing</span>') + '</td></tr>';
      }).join('') : '<tr><td colspan="9" class="muted">No circle matches “' + escapeHtml(coiQ) + '”.</td></tr>') + '</tbody></table></div>';
  }
  function coiLeadsTable() {
    var rows = coiSorted(coiData.leads, 'leads');
    if (!rows.length) return '<p class="muted">No Leads yet.</p>';
    return '<div class="att-table-wrap"><table class="att-table sui-table coi-table"><caption class="sr-only">Circle Leads, last ' + coiDays + ' days</caption><thead><tr>'
      + coiTh('leads', 'lead', 'Lead') + coiTh('leads', 'circles', 'Circles') + coiTh('leads', 'members', 'Members') + coiTh('leads', 'held', 'Held')
      + coiTh('leads', 'lapsed', 'Not marked held') + coiTh('leads', 'attendance', 'Attendance') + coiTh('leads', 'rating', 'Members say “yes”') + coiTh('leads', 'unsafe', 'Not feeling safe') + '</tr></thead><tbody>'
      + rows.map(function (l) {
        return '<tr><th scope="row">' + escapeHtml(l.lead) + '</th><td>' + l.circles + '</td><td>' + l.members + '</td><td>' + l.held + '</td><td>' + l.lapsed + '</td><td>' + coiPct(l.attendance) + '</td>'
          + '<td>' + (l.rating === null ? '<span class="muted">' + (l.feedback ? 'Too few answers (' + l.feedback + ')' : 'No answers') + '</span>' : l.rating + '%') + '</td>'
          + '<td>' + (l.unsafe ? '<span class="coi-sev coi-critical">' + COI_ICON.critical + ' ' + l.unsafe + '</span>' : '0') + '</td></tr>';
      }).join('') + '</tbody></table></div>';
  }
  function coiRender() {
    var d = coiData, k = d.kpis, box = $('#mtOverview'), at = d.attention || [];
    var b = $('#mtOverBadge'), urgent = at.filter(function (a) { return a.level !== 'warning'; }).length; if (b) { b.textContent = urgent; b.hidden = !urgent; }
    var html = '<div class="coi-bar-top"><p class="muted tiny" style="margin:0">' + (d.segment === 'org' ? 'Org members' : 'External') + ', ' + escapeHtml(d.from) + ' to ' + escapeHtml(d.to) + ' (UTC). Changes compare with the ' + coiDays + ' days before.</p>'
      + '<div class="coi-ctl"><label class="fld coi-range"><span>Period</span><select id="coiDays">' + [7, 30, 90, 180, 365].map(function (n) { return '<option value="' + n + '"' + (n === coiDays ? ' selected' : '') + '>Last ' + n + ' days</option>'; }).join('') + '</select></label>'
      + '<a class="btn btn-outline btn-sm" href="' + API + '?action=coi_dashboard_export&segment=' + mtSeg + '&days=' + coiDays + '" download>Download circles (CSV)</a></div></div>';
    html += '<div class="coi-tiles">' + coiTile('circles', 'Open circles', k.circles) + coiTile('members', 'Members in circles', k.members) + coiTile('coverage', 'Members placed', k.coverage, true)
      + coiTile('sessions', 'Sessions held', k.sessions) + coiTile('attendance', 'Attendance', k.attendance, true) + coiTile('kept', 'Commitments kept', k.kept, true)
      + coiTile('reports', 'Influence Reports finalised', k.reports) + coiTile('rating', 'Members say “yes” of their Lead', k.rating, true) + '</div>';
    var iv = d.invites || {};
    html += '<section class="side-card coi-card" aria-labelledby="coiInvH"><h3 id="coiInvH">Circle invitations</h3><p class="muted tiny">Members in no circle get an invitation with their daily message, at most every 3 days. Counts for this period; a member counts once.</p>'
      + '<div class="coi-tiles">' + coiTile('inv', 'Members invited', { now: iv.invited || 0, note: (iv.sent || 0) + ' invitations sent' })
      + coiTile('tap', 'Tapped the link', { now: iv.invited ? Math.round(100 * iv.tapped / iv.invited) : null, note: (iv.tapped || 0) + ' of ' + (iv.invited || 0) }, true)
      + coiTile('ask', 'Asked to join', { now: iv.invited ? Math.round(100 * iv.asked / iv.invited) : null, note: (iv.asked || 0) + ' of ' + (iv.invited || 0) }, true)
      + coiTile('join', 'Now in a circle', { now: iv.invited ? Math.round(100 * iv.joined / iv.invited) : null, note: (iv.joined || 0) + ' of ' + (iv.invited || 0) }, true) + '</div></section>';
    html += '<div class="coi-cols"><section class="side-card coi-card coi-attn" aria-labelledby="coiAttnH"><h3 id="coiAttnH">Needs attention</h3>'
      + (at.length ? '<ul class="coi-attn-list">' + (coiAllAttn ? at : at.slice(0, 6)).map(function (a) { return '<li><span class="coi-sev coi-' + a.level + '">' + COI_ICON[a.level] + ' ' + COI_WORD[a.level] + '</span><span>' + escapeHtml(a.text) + '</span><button type="button" class="btn btn-outline btn-xs" data-coi-go="' + a.tab + '">Open circles</button></li>'; }).join('') + '</ul>'
        + (at.length > 6 ? '<button type="button" class="btn btn-outline btn-xs coi-more" id="coiAttnMore" aria-expanded="' + coiAllAttn + '">' + (coiAllAttn ? 'Show the first 6' : 'Show all ' + at.length) + '</button>' : '')
        : '<p class="muted">Nothing needs attention. Every circle met, nobody is waiting, and no member has said they do not feel safe.</p>')
      + '</section><section class="side-card coi-card" aria-labelledby="coiLvH"><h3 id="coiLvH">Circles by level</h3>'
      + (d.levels.length ? '<ul class="coi-levels">' + d.levels.map(function (l) { return '<li><span>' + escapeHtml(l.level) + '</span><span class="coi-fill" aria-hidden="true"><span style="width:' + Math.round(100 * l.members / Math.max(1, l.seats)) + '%"></span></span><span class="tiny">' + l.circles + ' circle' + (l.circles === 1 ? '' : 's') + ', ' + l.members + ' of ' + l.seats + ' seats</span></li>'; }).join('') + '</ul>' : '<p class="muted">No open circles yet.</p>')
      + '<p class="muted tiny">' + d.waiting + ' waiting for a circle · ' + d.moves + ' asking to move</p></section></div>';
    html += '<section class="side-card coi-card" aria-labelledby="coiTrH"><div class="coi-card-head"><h3 id="coiTrH">The last 12 weeks</h3><button type="button" class="btn btn-outline btn-xs" id="coiTblToggle" aria-pressed="' + coiTables + '">' + (coiTables ? 'Show as charts' : 'Show as a table') + '</button></div>'
      + (coiTables ? coiWeeksTable(d.weeks) : '<div class="coi-charts">' + coiChart('bar', d.weeks, 'held', 'Sessions held each week') + coiChart('line', d.weeks, 'attendance', 'Attendance each week', 100) + '</div>') + '</section>';
    html += '<section class="side-card coi-card" aria-labelledby="coiCiH"><div class="coi-card-head"><h3 id="coiCiH">Circles</h3><label class="fld coi-search"><span class="sr-only">Find a circle</span><input type="search" id="coiFind" placeholder="Find a circle, Lead or level" value="' + escapeHtml(coiQ) + '"></label></div><div id="coiCircTbl">' + coiCirclesTable() + '</div></section>';
    html += '<section class="side-card coi-card" aria-labelledby="coiLeH"><h3 id="coiLeH">Circle Leads</h3><p class="muted tiny">“Members say yes” is the share of “Yes” across the feedback statements, shown from ' + 3 + ' answers so no single member can be picked out. “Not feeling safe” counts answers, never who gave them.</p><div id="coiLeadTbl">' + coiLeadsTable() + '</div></section>';
    box.innerHTML = html;
  }
  function coiDash() {
    var box = $('#mtOverview'); if (!coiData) box.innerHTML = '<div class="coi-tiles">' + new Array(9).join('<div class="coi-tile coi-skel"></div>') + '</div>';
    api('coi_dashboard&segment=' + mtSeg + '&days=' + coiDays).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">' + escapeHtml(d.error || 'Could not load the overview.') + ' <button type="button" class="btn btn-outline btn-xs" data-coi-retry>Try again</button></p>'; return; }
      coiData = d; coiRender();
    }).catch(function () { box.innerHTML = '<p class="muted">Network error. <button type="button" class="btn btn-outline btn-xs" data-coi-retry>Try again</button></p>'; });
  }
  (function () {
    var box = $('#mtOverview'); if (!box) return;
    box.addEventListener('change', function (e) { if (e.target.id === 'coiDays') { coiDays = +e.target.value || 30; coiDash(); } });
    box.addEventListener('input', function (e) { if (e.target.id === 'coiFind') { coiQ = e.target.value; $('#coiCircTbl').innerHTML = coiCirclesTable(); } });
    box.addEventListener('click', function (e) {
      var t = e.target.closest('[data-coi-sort],[data-coi-go],#coiTblToggle,#coiAttnMore,[data-coi-retry]'); if (!t) return;
      if (t.id === 'coiAttnMore') { coiAllAttn = !coiAllAttn; coiRender(); return; }
      if (t.hasAttribute('data-coi-retry')) { coiDash(); return; }
      if (t.id === 'coiTblToggle') { coiTables = !coiTables; coiRender(); return; }
      if (t.hasAttribute('data-coi-go')) { mtTab = t.getAttribute('data-coi-go'); mtRenderTab(); return; }
      var p = t.getAttribute('data-coi-sort').split(':'), s = coiSort[p[0]];
      coiSort[p[0]] = [p[1], s[0] === p[1] ? -s[1] : (p[1] === 'name' || p[1] === 'lead' || p[1] === 'level' ? 1 : -1)];
      if (p[0] === 'circles') $('#coiCircTbl').innerHTML = coiCirclesTable(); else $('#coiLeadTbl').innerHTML = coiLeadsTable();
    });
    function tipAt(hit) {
      var wrap = hit.closest('.coi-svgwrap'), tip = wrap.querySelector('.coi-tip'), svg = wrap.querySelector('svg'), cross = svg.querySelector('.coi-cross');
      var x = +hit.getAttribute('data-x'); cross.setAttribute('x1', x); cross.setAttribute('x2', x); cross.hidden = false;
      tip.textContent = hit.getAttribute('data-tip'); tip.hidden = false;
      tip.style.left = Math.min(Math.max(0, x / 560 * wrap.clientWidth - tip.offsetWidth / 2), wrap.clientWidth - tip.offsetWidth) + 'px';
    }
    function tipOff(wrap) { if (!wrap) return; wrap.querySelector('.coi-tip').hidden = true; wrap.querySelector('.coi-cross').hidden = true; }
    box.addEventListener('mouseover', function (e) { var h = e.target.closest('.coi-hit'); if (h) tipAt(h); });
    box.addEventListener('mouseout', function (e) { var h = e.target.closest('.coi-hit'); if (h && !(e.relatedTarget && e.relatedTarget.closest && e.relatedTarget.closest('.coi-hit'))) tipOff(h.closest('.coi-svgwrap')); });
  })();

  /* ── Circles of Influence: the board (lib/Circles.php, COI Phase 3) ──
     Every open circle in the pool, flags first; members with no circle,
     oldest first; and members' requests to move, which only staff read. */
  var mtCircData = null;
  function mtCircOptions(level, exclude) {
    return (mtCircData.circles || []).filter(function (c) { return c.level === level && c.seats_left > 0 && c.id !== exclude; })
      .map(function (c) { return '<option value="' + c.id + '">' + escapeHtml(c.name) + ' · ' + escapeHtml(c.lead_name) + ' · ' + c.seats_left + ' seat' + (c.seats_left === 1 ? '' : 's') + '</option>'; }).join('');
  }
  function mtCircBadge(d) {
    var n = (d.moves || []).length + (d.circles || []).filter(function (c) { return c.flags.length; }).length, b = $('#mtCircBadge');
    if (b) { b.textContent = n; b.hidden = !n; }
  }
  function mtCircles() {
    var box = $('#mtCircles'); box.innerHTML = '<p class="muted">Loading…</p>';
    api('circles_board&segment=' + mtSeg).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">' + escapeHtml(d.error || 'Could not load circles.') + '</p>'; return; }
      mtCircData = d; mtCircBadge(d);
      var cs = d.circles || [], un = d.unplaced || [], mv = (d.moves || []).filter(function (m) { return cs.some(function (c) { return c.id === m.circle_id; }) || !m.circle_id; });
      var flagged = cs.filter(function (c) { return c.flags.length; }).length;
      var html = '<div class="ov-grid" style="margin:0 0 18px">' + statCard(cs.length, 'Open circles') + statCard(cs.reduce(function (a, c) { return a + c.taken; }, 0), 'Members placed')
        + statCard(un.length, 'Members with no circle') + statCard(flagged, 'Circles flagged') + statCard(mv.length, 'Requests to move') + '</div>';

      html += '<div class="circ-form"><h3 class="circ-h">The COI register</h3><p class="muted tiny">The founding circles, COI 001 to 009, as the register sets them out. The site loads it by itself on its first daily run, placing names that match one account exactly; the rest wait here for you to choose, then load again.</p>'
        + '<button class="btn btn-primary btn-sm" type="button" data-coireg-plan>Preview the register</button><div id="coiRegBox"></div></div>';
      html += '<div class="circ-form"><button class="btn btn-primary btn-sm" type="button" data-circ-form-plan>Preview circles for everyone waiting</button><div id="circFormBox"></div></div>';
      html += '<h3 class="circ-h">Requests to move</h3><p class="muted tiny">The member\'s reason is for staff only. Their Lead is not told it.</p>';
      html += mv.length ? mv.map(function (m) {
        return '<div class="mt-row"><div class="mt-row-main"><b>' + escapeHtml(m.name) + '</b> <span class="muted">in ' + escapeHtml(m.circle || 'their circle') + ' · asked ' + escapeHtml(m.created_at.slice(0, 10)) + '</span>'
          + (m.reason ? '<div class="mt-meta">“' + escapeHtml(m.reason) + '”</div>' : '<div class="mt-meta">No reason given.</div>') + '</div>'
          + '<form class="circ-act" data-circ-move="' + m.user_id + '"><select aria-label="Move ' + escapeHtml(m.name) + ' to"><option value="">Move to…</option>' + mtCircOptions(m.level, m.circle_id) + '</select>'
          + '<input type="text" aria-label="Reason for the record" placeholder="Reason, for the record" minlength="5" required><button class="btn btn-primary btn-sm" type="submit">Move member</button></form>'
          + '<form class="circ-act" data-circ-close="' + m.id + '"><input type="text" aria-label="Note to ' + escapeHtml(m.name) + '" placeholder="Or keep them, with a note (they are sent it)" minlength="5" required><button class="btn btn-outline btn-sm" type="submit">Close request</button></form></div>';
      }).join('') : '<p class="muted">No open requests.</p>';

      html += '<h3 class="circ-h">Circles</h3>';
      html += cs.length ? cs.map(function (c) {
        var meta = [c.level_label, c.taken + '/' + c.size + ' members', c.sessions_held + ' session' + (c.sessions_held === 1 ? '' : 's') + ' held'];
        if (c.last_session) meta.push('last ' + c.last_session.slice(0, 10));
        if (c.attendance !== null && c.attendance !== undefined) meta.push(c.attendance + '% attendance (8 weeks)');
        var tone = c.flags.length >= 2 ? 'red' : (c.flags.length ? 'amber' : 'green');
        return '<div class="mt-row mt-h-' + tone + '"><div class="mt-row-main"><div class="mt-pair"><b>' + escapeHtml(c.name) + '</b> <span class="muted">· Lead ' + escapeHtml(c.lead_name) + '</span></div>'
          + '<div class="mt-meta">' + escapeHtml(meta.join(' · ')) + '</div>'
          + (c.members.length ? '<div class="mt-meta">' + c.members.map(function (m) { return '<span class="circ-m">' + escapeHtml(m.name) + ' <button class="linkish" type="button" data-circ-pick="' + m.id + '" data-level="' + escapeHtml(c.level) + '" data-from="' + c.id + '" data-name="' + escapeHtml(m.name) + '">Move</button></span>'; }).join(' ') + '</div>' : '')
          + (c.flags.length ? '<ul class="mt-h-why">' + c.flags.map(function (f) { return '<li>' + escapeHtml(f.label) + '</li>'; }).join('') + '</ul>' : '')
          + (c.members.length ? '<form class="circ-act" data-circ-lead="' + c.id + '"><select aria-label="New Lead for ' + escapeHtml(c.name) + '"><option value="">Make Lead…</option>' + c.members.map(function (m) { return '<option value="' + m.id + '">' + escapeHtml(m.name) + '</option>'; }).join('') + '</select>'
            + '<input type="text" aria-label="Reason the circle sees" placeholder="Reason, which the circle sees" minlength="5" required><button class="btn btn-outline btn-sm" type="submit">Hand over the circle</button></form>' : '') + '</div></div>';
      }).join('') : emptyHtml('No open circles in this pool yet.', 'The site forms circles once a day for everyone waiting.');

      html += '<h3 class="circ-h">Members with no circle</h3><p class="muted tiny">Verified members, oldest account first. Place someone in a circle at their level with a seat.</p>';
      html += un.length ? un.map(function (u) {
        var opts = mtCircOptions(u.level, 0);
        return '<div class="mt-row"><div class="mt-row-main"><b>' + escapeHtml(u.name) + '</b> <span class="muted">· ' + escapeHtml(u.level_label) + ' · since ' + escapeHtml(u.since) + '</span></div>'
          + (opts ? '<form class="circ-act circ-act--inline" data-circ-place="' + u.id + '"><select aria-label="Place ' + escapeHtml(u.name) + ' in"><option value="">Place in…</option>' + opts + '</select><button class="btn btn-primary btn-sm" type="submit">Place member</button></form>'
                  : '<span class="muted tiny">No circle at ' + escapeHtml(u.level_label) + ' has a seat</span>') + '</div>';
      }).join('') : '<p class="muted">Everyone in this pool has a circle.</p>';
      var rp = d.reports || { counts: {}, corrections: [] }, rc = rp.counts || {};
      html += '<h3 class="circ-h">Influence Reports</h3><p class="muted tiny">' + (rc.draft || 0) + ' being written · ' + (rc.review || 0) + ' in review · ' + (rc.final || 0) + ' final. A member\'s correction holds a report open until the Lead or staff resolve it.</p>';
      html += (rp.corrections || []).length ? rp.corrections.map(function (c) {
        return '<div class="mt-row"><div class="mt-row-main"><b>' + escapeHtml(c.member) + '</b> <span class="muted">· ' + escapeHtml(c.session) + ' · Lead ' + escapeHtml(c.lead || '—') + ' · ' + escapeHtml(c.at.slice(0, 10)) + '</span>'
          + '<p class="circ-story">' + escapeHtml(c.body) + '</p></div>'
          + '<form class="circ-act" data-rep-resolve="' + c.thread_id + '"><input type="text" maxlength="1200" placeholder="What was done about it (sent to the member)" aria-label="Resolution for ' + escapeHtml(c.member) + '"><button class="btn btn-primary btn-sm" type="submit">Resolve correction</button></form></div>';
      }).join('') : '<p class="muted">No open corrections.</p>';
      var lf = d.lead_feedback || { leads: [], pending: [], min: 3, hide_reasons: {} };
      html += '<h3 class="circ-h">Feedback on Circle Leads</h3><p class="muted tiny">Confidential, once a programme session. A Lead sees totals only after the window closes, and only from ' + lf.min + ' or more members. Nobody here, or anywhere, sees who answered.</p>';
      html += lf.leads.length ? lf.leads.map(function (l) {
        var t = l.totals, worst = '';
        if (t) worst = Object.keys(t).filter(function (k) { return t[k].not_yet > 0; }).map(function (k) { return escapeHtml(t[k].label) + ' <b>' + t[k].not_yet + ' not yet</b>'; }).join(' · ');
        return '<div class="mt-row"><div class="mt-row-main"><b>' + escapeHtml(l.lead || '—') + '</b> <span class="muted">· ' + escapeHtml(l.session) + ' · ' + l.count + ' answered · closes ' + escapeHtml(l.closes_on) + '</span>'
          + (l.safety_flags ? '<p class="circ-flag"><b>' + l.safety_flags + ' member' + (l.safety_flags === 1 ? '' : 's') + ' do not yet feel safe and respected in this circle.</b> Talk to the safeguarding lead and the Lead\'s supervisor; do not ask the circle who it was.</p>' : '')
          + (t ? (worst ? '<p class="muted tiny">' + worst + '</p>' : '<p class="muted tiny">No "not yet" answers.</p>') : '<p class="muted tiny">Totals show from ' + lf.min + ' answers.</p>') + '</div></div>';
      }).join('') : '<p class="muted">No feedback on Leads yet.</p>';
      if (lf.pending.length) {
        var reasons = Object.keys(lf.hide_reasons || {}).map(function (k) { return '<option value="' + k + '">' + escapeHtml(lf.hide_reasons[k]) + '</option>'; }).join('');
        html += '<h4 class="circ-h">Comments waiting for a decision</h4><p class="muted tiny">Approve a comment only if it cannot identify who wrote it. The Lead sees approved comments with the totals, in no order and with no names or dates.</p>';
        html += lf.pending.map(function (c) {
          return '<div class="mt-row"><div class="mt-row-main"><span class="muted">For ' + escapeHtml(c.lead || '—') + ' · ' + escapeHtml(c.session) + '</span><p class="circ-story">' + escapeHtml(c.comment) + '</p></div>'
            + '<form class="circ-act" data-lf-mod="' + c.id + '"><select aria-label="Decision"><option value="approve">Approve</option>' + reasons.replace(/<option value="/g, '<option value="hide:') + '</select><button class="btn btn-primary btn-sm" type="submit">Save decision</button></form></div>';
        }).join('');
      }
      var st = d.stories || [];
      html += '<h3 class="circ-h">Shareable stories</h3><p class="muted tiny">Influence Journal entries members marked shareable, with their consent. If a member changes who can see one, it leaves this list.</p>';
      html += st.length ? st.map(function (s) {
        return '<div class="mt-row"><div class="mt-row-main"><b>' + escapeHtml(s.author) + '</b> <span class="muted">· ' + (s.territory_label ? escapeHtml(s.territory_label) + ' · ' : '') + 'agreed ' + escapeHtml(s.consent_at.slice(0, 10)) + '</span>'
          + '<p class="circ-story">' + escapeHtml(s.body) + '</p></div></div>';
      }).join('') : '<p class="muted">No shareable stories yet.</p>';
      box.innerHTML = html;
    });
  }
  var coiRegPick = {};
  function coiRegShow() {
    var box = document.getElementById('coiRegBox'); if (!box) return;
    box.innerHTML = '<p class="muted">Matching names…</p>';
    api('coi_register_plan&pick=' + encodeURIComponent(JSON.stringify(coiRegPick))).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">' + escapeHtml(d.error || 'Could not read the register.') + '</p>'; return; }
      var how = { exact: 'Matched', part: 'Matched by part of the name: check', chosen: 'Chosen by you', several: 'Several accounts: choose one', none: 'No account found: choose one' };
      var row = function (p, role) {
        var tone = p.how === 'exact' || p.how === 'chosen' ? 'green' : (p.how === 'part' ? 'amber' : 'red');
        var pick = (p.how === 'several' || p.how === 'none' || p.how === 'part')
          ? '<label class="tiny"> Account: <select data-coireg-key="' + escapeHtml(p.key) + '"><option value="">' + (p.how === 'part' ? 'Keep ' + escapeHtml(p.account) : 'Choose…') + '</option>'
            + (p.candidates || []).map(function (c) { return '<option value="' + c.id + '"' + (coiRegPick[p.key] === c.id ? ' selected' : '') + '>' + escapeHtml(c.name + ' · ' + c.email) + '</option>'; }).join('')
            + '</select></label> <label class="tiny">or member number <input type="number" min="1" data-coireg-id="' + escapeHtml(p.key) + '" style="width:6em"></label>' : '';
        return '<li class="mt-h-' + tone + '">' + role + '<b>' + escapeHtml(p.name) + '</b> <span class="muted">· ' + escapeHtml(how[p.how] || p.how) + (p.account && p.how !== 'none' ? ': ' + escapeHtml(p.account) : '') + '</span>' + pick + '</li>';
      };
      var html = d.loaded ? '<p class="muted tiny">Loaded on ' + escapeHtml(d.loaded.slice(0, 10)) + '. Loading again changes only what differs.</p>' : '';
      html += d.circles.map(function (c) {
        return '<div class="mt-row"><div class="mt-row-main"><b>' + escapeHtml(c.name) + '</b> <span class="muted">· Generation ' + c.generation + '</span><ul class="circ-reg">' + row(c.lead, 'Lead: ') + c.members.map(function (m) { return row(m, ''); }).join('') + '</ul></div></div>';
      }).join('');
      (d.problems || []).forEach(function (p) { html += '<p class="circ-flag">' + escapeHtml(p) + '</p>'; });
      html += '<p class="muted tiny">' + (d.unresolved ? d.unresolved + ' name' + (d.unresolved === 1 ? ' has' : 's have') + ' no account yet. They are not placed; the rest are.' : 'Every name has an account.') + ' Anyone the site seated elsewhere moves here, and anyone else in these circles is given a new place within a day.</p>'
        + '<button class="btn btn-outline btn-sm" type="button" data-coireg-plan>Check again</button> <button class="btn btn-primary btn-sm" type="button" data-coireg-load' + ((d.problems || []).length ? ' disabled' : '') + '>Load the register</button>';
      box.innerHTML = html;
    });
  }
  document.addEventListener('change', function (e) {
    var t = e.target;
    if (t.hasAttribute && t.hasAttribute('data-coireg-key')) { if (+t.value) coiRegPick[t.getAttribute('data-coireg-key')] = +t.value; else delete coiRegPick[t.getAttribute('data-coireg-key')]; }
    if (t.hasAttribute && t.hasAttribute('data-coireg-id')) { if (+t.value) coiRegPick[t.getAttribute('data-coireg-id')] = +t.value; }
  });
  document.addEventListener('click', function (e) {
    if (e.target.closest && e.target.closest('[data-coireg-plan]')) { coiRegShow(); return; }
    var b = e.target.closest && e.target.closest('[data-coireg-load]'); if (!b) return;
    b.disabled = true;
    post('coi_register_load', { pick: coiRegPick }).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { toast(d.error || 'Could not load the register.', false); b.disabled = false; return; }
      toast('Register loaded: ' + d.opened + ' circles opened, ' + d.reused + ' kept, ' + (d.placed + d.moved) + ' members placed.', true);
      var box = document.getElementById('coiRegBox');
      if (box && (d.skipped.length || d.refused.length)) box.insertAdjacentHTML('afterbegin', '<div class="circ-flag"><b>Not placed:</b><ul>' + d.skipped.concat(d.refused).map(function (x) { return '<li>' + escapeHtml(x) + '</li>'; }).join('') + '</ul></div>');
      mtCircles();
    });
  });
  document.addEventListener('submit', function (e) {
    var f = e.target.closest && e.target.closest('form[data-circ-place], form[data-circ-move], form[data-circ-close], form[data-circ-lead], form[data-rep-resolve], form[data-lf-mod]');
    if (!f) return;
    e.preventDefault();
    var btn = f.querySelector('button[type=submit]'); btn.disabled = true;
    var p;
    if (f.hasAttribute('data-lf-mod')) { var dv = f.querySelector('select').value; p = post('leadfb_moderate', { id: +f.getAttribute('data-lf-mod'), decision: dv === 'approve' ? 'approve' : 'hide', reason: dv.indexOf('hide:') === 0 ? dv.slice(5) : '' }); }
    else if (f.hasAttribute('data-rep-resolve')) p = post('reports_resolve', { thread_id: +f.getAttribute('data-rep-resolve'), note: f.querySelector('input').value });
    else if (f.hasAttribute('data-circ-lead')) {
      var lid = +f.querySelector('select').value;
      if (!lid) { btn.disabled = false; toast('Choose the new Lead first.'); return; }
      p = post('circles_hand_over', { circle_id: +f.getAttribute('data-circ-lead'), user_id: lid, reason: f.querySelector('input').value });
    }
    else if (f.hasAttribute('data-circ-close')) p = post('circles_move_close', { id: +f.getAttribute('data-circ-close'), note: f.querySelector('input').value });
    else {
      var cid = +f.querySelector('select').value;
      if (!cid) { btn.disabled = false; toast('Choose a circle first.'); return; }
      p = f.hasAttribute('data-circ-place') ? post('circles_place', { user_id: +f.getAttribute('data-circ-place'), circle_id: cid })
        : post('circles_move', { user_id: +f.getAttribute('data-circ-move'), circle_id: cid, reason: f.querySelector('input').value });
    }
    p.then(function (r) { var d = r.data || {}; toast(d.ok ? 'Done. Everyone affected has been told.' : (d.error || 'Could not do that.'), d.ok); if (d.ok) mtCircles(); else btn.disabled = false; });
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-circ-pick]'); if (!b || !mtCircData) return;
    var opts = mtCircOptions(b.getAttribute('data-level'), +b.getAttribute('data-from'));
    if (!opts) { toast('No other circle at this level has a seat.'); return; }
    var row = b.closest('.mt-row'), old = row.querySelector('form[data-circ-move]'); if (old) old.remove();
    row.insertAdjacentHTML('beforeend', '<form class="circ-act" data-circ-move="' + b.getAttribute('data-circ-pick') + '"><select aria-label="Move ' + escapeHtml(b.getAttribute('data-name')) + ' to"><option value="">Move ' + escapeHtml(b.getAttribute('data-name')) + ' to…</option>' + opts + '</select>'
      + '<input type="text" aria-label="Reason for the record" placeholder="Reason, for the record" minlength="5" required><button class="btn btn-primary btn-sm" type="submit">Move member</button></form>');
    row.querySelector('form[data-circ-move] select').focus();
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-circ-form-plan], [data-circ-form-go]'); if (!b) return;
    var box = $('#circFormBox'); b.disabled = true;
    if (b.hasAttribute('data-circ-form-plan')) {
      api('circles_form_plan&segment=' + mtSeg).then(function (r) {
        var d = r.data || {}; b.disabled = false;
        if (!d.ok) { box.innerHTML = '<p class="muted">' + escapeHtml(d.error || 'Could not make a plan.') + '</p>'; return; }
        var cs = d.circles || [], w = d.waiting || [], n = cs.reduce(function (a, c) { return a + c.members.length; }, 0);
        var h = '<p class="muted tiny">Nothing is saved yet. ' + cs.filter(function (c) { return !c.circle_id; }).length + ' new circle(s), ' + n + ' member(s) placed. Each Lead below the top also sits in a circle led from above, so the generations connect. Each member and Lead is told.</p>';
        h += cs.map(function (c) {
          return '<div class="mt-row"><div class="mt-row-main"><b>' + escapeHtml(c.name) + '</b> <span class="muted">· Generation ' + c.generation + ' · ' + (c.circle_id ? 'open now' : 'new') + ' · Lead ' + escapeHtml(c.lead_name) + ' · ' + escapeHtml(c.level_label) + '</span>'
            + '<div class="mt-meta">' + c.members.map(function (m) { return escapeHtml(m.name); }).join(', ') + '</div></div></div>';
        }).join('');
        if (w.length) h += '<h4 class="circ-h">Still waiting</h4>' + w.map(function (u) { return '<div class="mt-row"><div class="mt-row-main"><b>' + escapeHtml(u.name) + '</b> <span class="muted">· ' + escapeHtml(u.level_label) + ' · ' + escapeHtml(u.why) + '</span></div></div>'; }).join('');
        if (n) h += '<button class="btn btn-primary btn-sm" type="button" data-circ-form-go>Form these circles</button>';
        else if (!w.length) h += '<p class="muted">Everyone in this pool has a circle.</p>';
        box.innerHTML = h;
      });
      return;
    }
    post('circles_form', { segment: mtSeg }).then(function (r) {
      var d = r.data || {};
      toast(d.ok ? 'Formed ' + d.opened + ' circle(s) and placed ' + d.placed + ' member(s).' + (d.refused.length ? ' ' + d.refused.length + ' refused.' : '') : (d.error || 'Could not form circles.'), d.ok);
      if (d.ok) mtCircles(); else b.disabled = false;
    });
  });
  function statusPill(s) { return '<span class="badge ' + (s === 'active' ? 'published' : (s === 'pending' ? 'draft' : 'draft')) + '">' + escapeHtml(s) + '</span>'; }
  function mtPairings() {
    var box = $('#mtPairings'); box.innerHTML = '<p class="muted">Loading…</p>';
    fetch(API + '?action=mentorship_pairings&segment=' + mtSeg, { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
      var rows = (d.pairings) || [];
      if (!rows.length) { box.innerHTML = emptyHtml('No pairings in this pool yet.', 'Use “Assign a pairing”, or members can request a mentor.'); return; }
      box.innerHTML = rows.map(function (p) {
        var acts = '';
        if (p.status === 'pending') acts += '<button class="btn btn-primary btn-sm" data-mt-act="activate" data-id="' + p.id + '">Approve</button> <button class="btn btn-outline btn-sm" data-mt-act="decline" data-id="' + p.id + '">Decline</button> ';
        if (p.status === 'active') acts += '<button class="btn btn-outline btn-sm" data-mt-act="reassign" data-id="' + p.id + '">Reassign</button> <button class="btn btn-outline btn-sm" data-mt-act="end" data-id="' + p.id + '">End</button>';
        if (p.status === 'ended' || p.status === 'declined') acts += '<button class="btn btn-outline btn-sm" data-mt-act="reactivate" data-id="' + p.id + '">Reactivate</button>';
        return '<div class="mt-row"><div class="mt-row-main">'
          + '<div class="mt-pair"><b>' + escapeHtml(p.mentor.name) + '</b> <span class="muted">mentor</span> <span class="mt-arrow">→</span> <b>' + escapeHtml(p.mentee.name) + '</b> <span class="muted">mentee</span></div>'
          + '<div class="mt-meta">' + statusPill(p.status) + ' · ' + p.sessions + ' session' + (p.sessions === 1 ? '' : 's')
          + (p.programme ? ' · ' + escapeHtml(p.programme) : '') + (p.origin === 'admin' ? ' · <span class="muted">admin-matched</span>' : '') + '</div></div>'
          + '<div class="mt-acts">' + acts + '</div></div>';
      }).join('');
    });
  }
  function mtApprovals() {
    var box = $('#mtApprovals'); box.innerHTML = '<p class="muted">Loading…</p>';
    fetch(API + '?action=mentorship_mentors&approval=pending&segment=' + mtSeg, { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
      var rows = d.mentors || [];
      if (!rows.length) { box.innerHTML = emptyHtml('No mentors awaiting approval in this pool. 🎉'); return; }
      box.innerHTML = rows.map(function (m) {
        return '<div class="mt-row"><div class="mt-row-main"><div class="mt-pair"><b>' + escapeHtml(m.name) + '</b> <span class="muted">' + escapeHtml(m.email) + '</span></div>'
          + '<div class="mt-meta">' + escapeHtml(m.headline) + (m.focus ? ' · ' + escapeHtml(m.focus) : '') + ' · capacity ' + m.capacity + '</div></div>'
          + '<div class="mt-acts"><button class="btn btn-primary btn-sm" data-mt-act="approve" data-uid="' + m.user_id + '">Approve</button> <button class="btn btn-outline btn-sm" data-mt-act="mdecline" data-uid="' + m.user_id + '">Decline</button></div></div>';
      }).join('');
    });
  }
  function mtCohorts() {
    var box = $('#mtCohorts'); box.innerHTML = '<p class="muted">Loading…</p>';
    fetch(API + '?action=mentorship_cohorts&segment=' + mtSeg, { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
      var rows = d.cohorts || [];
      var form = '<div class="side-card" style="max-width:680px;margin-bottom:18px"><h3>New cohort (' + mtSeg + ')</h3>'
        + '<div class="grid2"><label class="fld"><span>Name</span><input id="coName" placeholder="e.g. 2026 Leadership Round 1"></label><label class="fld"><span>Programme (optional)</span><input id="coProg" placeholder="e.g. Academy"></label></div>'
        + '<div class="grid2"><label class="fld"><span>Starts</span><input id="coStart" type="date"></label><label class="fld"><span>Ends</span><input id="coEnd" type="date"></label></div>'
        + '<button class="btn btn-primary btn-sm" id="coCreate">Create cohort</button></div>';
      var list = rows.length ? rows.map(function (c) {
        return '<div class="mt-row"><div class="mt-row-main"><div class="mt-pair"><b>' + escapeHtml(c.name) + '</b> ' + statusPill(c.status) + '</div>'
          + '<div class="mt-meta">' + (c.programme ? escapeHtml(c.programme) + ' · ' : '') + (c.starts || '—') + ' → ' + (c.ends || '—') + ' · ' + c.pairs + ' pairing' + (c.pairs === 1 ? '' : 's') + '</div></div>'
          + '<div class="mt-acts"><button class="btn btn-outline btn-sm" data-mt-act="' + (c.status === 'open' ? 'cohort_close' : 'cohort_open') + '" data-id="' + c.id + '">' + (c.status === 'open' ? 'Close' : 'Re-open') + '</button></div></div>';
      }).join('') : emptyHtml('No cohorts yet — COI runs ongoing until you create one.');
      box.innerHTML = form + list;
    });
  }
  function mtInactive() {
    var box = $('#mtInactive'); box.innerHTML = '<p class="muted">Loading…</p>';
    fetch(API + '?action=mentorship_inactive', { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
      var rows = (d.pairs || []).filter(function (p) { return p.segment === mtSeg; });
      if (!rows.length) { box.innerHTML = emptyHtml('No inactive pairings — everyone’s meeting. 🎉'); return; }
      box.innerHTML = '<p class="muted tiny">Active pairings with no session in the last 3 weeks:</p>' + rows.map(function (p) {
        return '<div class="mt-row"><div class="mt-row-main"><div class="mt-pair"><b>' + escapeHtml(p.mentor) + '</b> <span class="mt-arrow">→</span> <b>' + escapeHtml(p.mentee) + '</b></div>'
          + '<div class="mt-meta">last session ' + (p.last_session ? escapeHtml(p.last_session) : 'never') + '</div></div></div>';
      }).join('');
    });
  }
  // Report §15 — the health board. Sorted worst-first because this is an
  // exception queue, not a directory: the point is that a leader manages the
  // reds and never has to read the greens. Status is a WORD as well as a colour
  // (colour alone is not a signal), and every row carries the behaviour that
  // produced its grade — §3A wants evidence a human can weigh, not a verdict.
  function mtHealth() {
    var box = $('#mtHealth'); box.innerHTML = '<p class="muted">Loading…</p>';
    fetch(API + '?action=mentorship_health', { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load relationship health.</p>'; return; }
      var rows = (d.pairs || []).filter(function (p) { return p.segment === mtSeg; });
      var c = { red: 0, amber: 0, green: 0 };
      rows.forEach(function (p) { c[p.status]++; });
      if (!rows.length) {
        box.innerHTML = emptyHtml('No active pairings in this pool yet.');
        return;
      }
      var head = '<div class="mt-health-sum">'
        + '<span class="badge draft">' + c.red + ' Red</span> '
        + '<span class="badge draft">' + c.amber + ' Amber</span> '
        + '<span class="badge published">' + c.green + ' Green</span>'
        + '<p class="muted tiny" style="margin:8px 0 0">Escalations count misses from ' + escapeHtml(d.since || '') + ' onward — nothing before the engine was switched on.</p></div>';
      box.innerHTML = head + rows.map(function (p) {
        var label = p.status.charAt(0).toUpperCase() + p.status.slice(1);
        var meta = [];
        if (p.rate !== null && p.rate !== undefined) meta.push(p.rate + '% attendance');
        if (p.streak > 0) meta.push(p.streak + ' missed in a row');
        if (p.escalations > 0) meta.push(p.escalations + ' escalation' + (p.escalations === 1 ? '' : 's'));
        return '<div class="mt-row mt-h-' + escapeHtml(p.status) + '">'
          + '<div class="mt-row-main">'
          + '<div class="mt-pair"><span class="mt-h-tag mt-h-tag-' + escapeHtml(p.status) + '">' + escapeHtml(label) + '</span> '
          + '<b>' + escapeHtml(p.mentor) + '</b> <span class="mt-arrow">&rarr;</span> <b>' + escapeHtml(p.mentee) + '</b></div>'
          + (meta.length ? '<div class="mt-meta">' + escapeHtml(meta.join(' \u00b7 ')) + '</div>' : '')
          + '<ul class="mt-h-why">' + (p.reasons || []).map(function (r) { return '<li>' + escapeHtml(r) + '</li>'; }).join('') + '</ul>'
          + '</div></div>';
      }).join('');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load relationship health.</p>'; });
  }
  // Report §20 — the promotion queue. Nothing here promotes anybody: the level
  // is changed in Members, with its own audit trail. What this shows is the CASE,
  // so the decision is informed rather than a guess — and where the rules engine
  // and the AI disagree, that disagreement leads, because it is the single most
  // useful thing on the screen.
  function mtPromotions() {
    var box = $('#mtPromotions'); box.innerHTML = '<p class="muted">Loading…</p>';
    api('promotion_queue').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load the promotion queue.</p>'; return; }
      var rows = d.queue || [];
      if (!rows.length) {
        box.innerHTML = '<div class="mt-promo-empty"><p><b>Nobody is up for review.</b></p>'
          + '<p class="muted tiny">Members appear here once they are actively mentoring and meeting consistently. '
          + 'Advancement needs active mentees — names on a list do not qualify.</p></div>';
        return;
      }
      box.innerHTML = '<p class="muted tiny">The AI writes the case. You decide — change a level in <b>Members &amp; People</b>.</p>'
        + rows.map(promoRow).join('');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load the promotion queue.</p>'; });
  }

  function promoRow(p) {
    var rev = p.review;
    var cls = p.ready ? 'is-ready' : 'is-near';
    var h = '<div class="mt-row mt-promo ' + cls + '" data-uid="' + p.user_id + '">';
    h += '<div class="mt-row-main">';
    h += '<div class="mt-pair"><span class="mt-h-tag ' + (p.ready ? 'mt-h-tag-green' : 'mt-h-tag-amber') + '">'
       + (p.ready ? 'Meets the criteria' : 'Approaching') + '</span> '
       + '<b>' + escapeHtml(p.name) + '</b> <span class="mt-arrow">&rarr;</span> <b>' + escapeHtml(p.next) + '</b>'
       + ' <span class="mt-meta">currently ' + escapeHtml(p.level) + '</span></div>';

    if (rev && !rev.agrees) {
      h += '<p class="promo-clash"><b>The rules engine and the AI disagree.</b> '
         + 'The engine says ' + (rev.engine_ok ? 'yes' : 'no') + '; the AI says ' + (rev.ai_ok ? 'yes' : 'no')
         + '. Read both before deciding — the engine owns the criteria, the AI is reading how well the mentoring is actually going.</p>';
    }

    if (p.reasons && p.reasons.length) {
      h += '<div class="promo-block"><h5>Met</h5><ul>' + p.reasons.map(function (x) { return '<li>' + escapeHtml(x) + '</li>'; }).join('') + '</ul></div>';
    }
    if (p.gaps && p.gaps.length) {
      h += '<div class="promo-block promo-gaps"><h5>Outstanding</h5><ul>' + p.gaps.map(function (x) { return '<li>' + escapeHtml(x) + '</li>'; }).join('') + '</ul></div>';
    }
    if (rev && rev.ai_reasons && rev.ai_reasons.length) {
      h += '<div class="promo-block"><h5>The AI\'s read'
         + (rev.ai_confidence ? ' <span class="muted">(' + escapeHtml(rev.ai_confidence) + ' confidence)</span>' : '')
         + '</h5><ul>' + rev.ai_reasons.map(function (x) { return '<li>' + escapeHtml(x) + '</li>'; }).join('') + '</ul></div>';
    }
    if (rev && rev.status === 'deferred') {
      h += '<p class="promo-deferred"><b>Set aside</b> by ' + escapeHtml(rev.decided_by || 'someone')
         + (rev.note ? ' — ' + escapeHtml(rev.note) : '') + '</p>';
    }
    if (rev && rev.source === 'engine-only') {
      h += '<p class="mt-meta">No AI provider answered, so this is the rules engine\'s assessment alone.</p>';
    }

    h += '<div class="mt-acts">';
    if (!rev)                            h += '<button class="btn btn-outline btn-sm" data-promo="review" data-uid="' + p.user_id + '">Write the case</button> ';
    else                                 h += '<button class="btn btn-outline btn-sm" data-promo="review" data-uid="' + p.user_id + '" data-force="1">Re-run the review</button> ';
    if (rev && rev.status === 'deferred') h += '<button class="btn btn-outline btn-sm" data-promo="reopen" data-uid="' + p.user_id + '">Put it back</button>';
    else if (rev)                         h += '<button class="btn btn-outline btn-sm" data-promo="defer" data-uid="' + p.user_id + '">Not yet…</button>';
    h += '</div></div></div>';
    return h;
  }

  document.addEventListener('click', function (e) {
    var b = e.target.closest ? e.target.closest('[data-promo]') : null;
    if (!b) return;
    var act = b.getAttribute('data-promo'), uid = +b.getAttribute('data-uid');
    if (act === 'defer') {
      var note = prompt('Why is this not the moment? Whoever reads the queue next will see this.');
      if (note === null) return;
      if (!note.trim()) { toast('A reason is required — an empty note tells the next reader nothing.', false); return; }
      post('promotion_defer', { user_id: uid, note: note.trim() }).then(function (r) {
        if (!(r.data || {}).ok) toast(((r.data || {}).error) || 'Could not save that.', false);
        mtPromotions();
      });
      return;
    }
    b.disabled = true;
    if (act === 'review') b.textContent = 'Reading the record…';
    post(act === 'review' ? 'promotion_review' : 'promotion_reopen',
         { user_id: uid, force: b.getAttribute('data-force') === '1' }).then(function (r) {
      var d = r.data || {};
      if (!d.ok && d.error) toast(d.error, false);
      mtPromotions();
    }).catch(function () { mtPromotions(); });
  });

  function mtLoadCohortOptions() {
    fetch(API + '?action=mentorship_cohorts&segment=' + mtSeg, { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
      var sel = $('#mtCohort'); if (!sel) return;
      sel.innerHTML = '<option value="0">— Ongoing (no cohort) —</option>' + (d.cohorts || []).filter(function (c) { return c.status === 'open'; }).map(function (c) { return '<option value="' + c.id + '">' + escapeHtml(c.name) + '</option>'; }).join('');
    });
  }
  function mtPickerWire(inputId, pickId, action, which) {
    var inp = $('#' + inputId), pick = $('#' + pickId); if (!inp) return;
    var t;
    inp.addEventListener('input', function () {
      clearTimeout(t); var q = inp.value.trim(); if (q.length < 2) { pick.innerHTML = ''; return; }
      t = setTimeout(function () {
        var url = action === 'mentor'
          ? (API + '?action=mentorship_mentors&approval=approved&segment=' + mtSeg + '&q=' + encodeURIComponent(q))
          : (API + '?action=mentorship_find_users&segment=' + mtSeg + '&q=' + encodeURIComponent(q));
        fetch(url, { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
          var rows = action === 'mentor' ? (d.mentors || []) : (d.users || []);
          pick.innerHTML = rows.slice(0, 8).map(function (u) {
            var id = action === 'mentor' ? u.user_id : u.id;
            return '<button type="button" class="mt-pick-item" data-id="' + id + '" data-name="' + escapeHtml(u.name) + '">' + escapeHtml(u.name) + ' <span class="muted">' + escapeHtml(u.email) + '</span></button>';
          }).join('') || '<p class="muted tiny" style="padding:6px">No matches in this pool.</p>';
        });
      }, 220);
    });
    pick.addEventListener('click', function (e) {
      var it = e.target.closest('.mt-pick-item'); if (!it) return;
      mtPick[which] = { id: parseInt(it.getAttribute('data-id'), 10), name: it.getAttribute('data-name') };
      inp.value = it.getAttribute('data-name'); pick.innerHTML = '';
      $('#mtAssignSave').disabled = !(mtPick.mentor && mtPick.mentee);
    });
  }
  (function wireMentorship() {
    var view = $('#mentorshipView'); if (!view) return;
    document.querySelectorAll('.seg-btn[data-seg]').forEach(function (b) {
      b.addEventListener('click', function () {
        mtSeg = b.getAttribute('data-seg');
        document.querySelectorAll('.seg-btn').forEach(function (x) { x.classList.toggle('active', x === b); });
        $('#mtAssignSeg').textContent = '· ' + (mtSeg === 'org' ? 'Org members' : 'External');
        mtPick = { mentor: null, mentee: null }; $('#mtMentorSearch').value = ''; $('#mtMenteeSearch').value = ''; $('#mtAssignSave').disabled = true;
        loadMentorship();
      });
    });
    document.querySelectorAll('.subtab[data-mt]').forEach(function (b) { b.addEventListener('click', function () { mtTab = b.getAttribute('data-mt'); mtRenderTab(); }); });
    $('#mtAssignBtn').addEventListener('click', function () { var a = $('#mtAssign'); a.hidden = !a.hidden; $('#mtAssignSeg').textContent = '· ' + (mtSeg === 'org' ? 'Org members' : 'External'); });
    mtPickerWire('mtMentorSearch', 'mtMentorPick', 'mentor', 'mentor');
    mtPickerWire('mtMenteeSearch', 'mtMenteePick', 'user', 'mentee');
    $('#mtAssignSave').addEventListener('click', function () {
      if (!(mtPick.mentor && mtPick.mentee)) return;
      var btn = this; btn.disabled = true;
      post('mentorship_assign', { mentor_id: mtPick.mentor.id, mentee_id: mtPick.mentee.id, cohort_id: parseInt($('#mtCohort').value, 10) || 0, programme: $('#mtProgramme').value.trim() }).then(function (r) {
        var d = r.data || {};
        if (d.ok) { toast('Pairing created.'); $('#mtAssign').hidden = true; mtPick = { mentor: null, mentee: null }; $('#mtMentorSearch').value = ''; $('#mtMenteeSearch').value = ''; $('#mtProgramme').value = ''; loadMentorship(); }
        else { $('#mtAssignMsg').textContent = d.error || 'Could not assign.'; $('#mtAssignMsg').style.color = 'var(--st-err)'; btn.disabled = false; }
      });
    });
    // delegated actions across the panels
    view.addEventListener('click', function (e) {
      var b = e.target.closest('[data-mt-act]'); if (!b) return;
      var act = b.getAttribute('data-mt-act'), id = b.getAttribute('data-id'), uid = b.getAttribute('data-uid');
      var go = function (action, payload) { b.disabled = true; post(action, payload).then(function (r) { if (r.data && r.data.ok) { toast('Done.'); loadMentorship(); } else { toast((r.data && r.data.error) || 'Could not complete.'); b.disabled = false; } }); };
      if (act === 'approve') go('mentorship_approve', { user_id: +uid });
      else if (act === 'mdecline') go('mentorship_decline', { user_id: +uid });
      else if (act === 'activate') go('mentorship_set_status', { id: +id, status: 'active' });
      else if (act === 'decline') go('mentorship_set_status', { id: +id, status: 'declined' });
      else if (act === 'end') { ask('End this COI pairing?', 'End pairing').then(function (ok) { if (ok) go('mentorship_set_status', { id: +id, status: 'ended' }); }); }
      else if (act === 'reactivate') go('mentorship_set_status', { id: +id, status: 'active' });
      else if (act === 'cohort_close') go('mentorship_cohort_status', { id: +id, status: 'closed' });
      else if (act === 'cohort_open') go('mentorship_cohort_status', { id: +id, status: 'open' });
      else if (act === 'reassign') {
        var em = prompt('Reassign to which approved mentor? Enter their email (same pool):'); if (!em) return;
        fetch(API + '?action=mentorship_mentors&approval=approved&segment=' + mtSeg + '&q=' + encodeURIComponent(em.trim()), { credentials: 'same-origin', cache: 'no-store' }).then(function (r) { return r.json(); }).then(function (d) {
          var m = (d.mentors || []).filter(function (x) { return x.email.toLowerCase() === em.trim().toLowerCase(); })[0] || (d.mentors || [])[0];
          if (!m) { toast('No approved mentor matches that email in this pool.'); return; }
          go('mentorship_reassign', { id: +id, mentor_id: m.user_id });
        });
      } else if (act === 'cohort_close' || act === 'cohort_open') { /* handled */ }
    });
    // cohort create (delegated, since the form is re-rendered)
    $('#mtCohorts').addEventListener('click', function (e) {
      if (!e.target.closest('#coCreate')) return;
      post('mentorship_cohort_create', { name: ($('#coName') || {}).value || '', programme: ($('#coProg') || {}).value || '', starts: ($('#coStart') || {}).value || '', ends: ($('#coEnd') || {}).value || '', segment: mtSeg }).then(function (r) {
        if (r.data && r.data.ok) { toast('Cohort created.'); mtCohorts(); mtLoadCohortOptions(); } else toast((r.data && r.data.error) || 'Could not create.');
      });
    });
  })();

  /* ---- Reconcile & reports (audit L5): unapplied money, sweep, packs, NGV files ---- */
  var finOutcomes = {};
  function naira(n) { return '₦' + Number(n || 0).toLocaleString('en-NG', { maximumFractionDigits: 2 }); }
  function finExportLinks(ex) {
    var f = $('#finExFrom').value, t = $('#finExTo').value, q = (f ? '&from=' + encodeURIComponent(f) : '') + (t ? '&to=' + encodeURIComponent(t) : '');
    var defs = [['ledger', 'Ledger (charges and credits)', ex.ledger], ['arrears', 'Arrears today', ex.arrears], ['attendance', 'Attendance, day by day', ex.attendance], ['attendance_summary', 'Attendance, per vanguard', ex.attendance]];
    $('#finExLinks').innerHTML = defs.map(function (d) {
      return d[2] || currentRole === 'superadmin' ? '<a class="btn btn-outline btn-sm" href="' + API + '?action=ngv_export&what=' + d[0] + q + '">' + escapeHtml(d[1]) + ' (CSV)</a>' : '<span class="muted tiny">' + escapeHtml(d[1]) + ': needs the NGV trust</span>';
    }).join('');
  }
  var finEx = {};
  /* ── Privacy requests (audit L6, lib/PrivacyRequests.php) ── */
  function loadPrivacy() {
    var box = $('#privItems'); if (!box) return;
    box.innerHTML = '<p class="muted">Loading…</p>';
    api('privacy_list&status=' + encodeURIComponent($('#privStatus').value)).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">' + escapeHtml(d.error || 'Could not load.') + '</p>'; return; }
      var b = $('#privBadge'); var open = (d.items || []).filter(function (i) { return i.status === 'open'; }).length;
      if (b && $('#privStatus').value === 'open') { b.hidden = !open; b.textContent = open || ''; }
      box.innerHTML = (d.items || []).length ? d.items.map(function (it) {
        var when = it.status === 'open'
          ? (it.days_left < 0 ? '<span class="late">' + (-it.days_left) + ' days past the deadline (' + escapeHtml(it.due_at.slice(0, 10)) + ')</span>' : 'Due ' + escapeHtml(it.due_at.slice(0, 10)) + ' · ' + it.days_left + ' days left')
          : escapeHtml((it.outcome === 'done' ? 'Done' : 'Refused') + ' ' + it.closed_at + ' by ' + it.closed_by) + (it.note ? ' — ' + escapeHtml(it.note) : '');
        var act = '';
        if (it.status === 'open') {
          if (it.kind === 'access') act += '<a class="btn btn-outline btn-sm" href="' + API + '?action=privacy_export&id=' + it.id + '">Make the copy</a> ';
          if (it.kind === 'erase' && d.can_erase) act += '<button class="btn btn-outline btn-sm" type="button" data-priv-erase="' + it.id + '">Erase this member…</button> ';
          act += '<form data-priv-close="' + it.id + '"><input type="text" aria-label="Note to the member" placeholder="What was done, or why not (the member is sent this)" minlength="10" required>'
            + (it.kind !== 'erase' ? '<button class="btn btn-primary btn-sm" type="submit" value="done">Done</button>' : '') + '<button class="btn btn-outline btn-sm" type="submit" value="refused">Refuse</button></form>';
        }
        return '<div class="priv-item"><div><b>' + escapeHtml(it.kind_label) + '</b> · member #' + it.user_id + (it.email ? ' · ' + escapeHtml(it.email) : '') + ' · asked ' + escapeHtml(it.created_at) + (it.opened_by !== 'self' ? ' <span class="muted tiny">(recorded by ' + escapeHtml(it.opened_by) + ')</span>' : '') + '</div>'
          + (it.detail ? '<div>' + escapeHtml(it.detail) + '</div>' : '') + '<div class="muted tiny">' + when + '</div>' + act + '</div>';
      }).join('') : '<p class="muted">' + ($('#privStatus').value === 'open' ? 'No open requests.' : 'None.') + '</p>';
    });
  }
  document.addEventListener('change', function (e) { if (e.target && e.target.id === 'privStatus') loadPrivacy(); });
  document.addEventListener('submit', function (e) {
    var f = e.target.closest && e.target.closest('form[data-priv-close]');
    if (f) {
      e.preventDefault();
      var out = (e.submitter && e.submitter.value) || 'refused';
      post('privacy_close', { id: +f.getAttribute('data-priv-close'), outcome: out, note: f.querySelector('input').value }).then(function (r) {
        var d = r.data || {}; toast(d.ok ? 'Closed; the member has been told.' : (d.error || 'Could not close it.')); if (d.ok) loadPrivacy();
      });
      return;
    }
    if (e.target && e.target.id === 'privOpen') {
      e.preventDefault();
      post('privacy_open', { user_id: +$('#privUid').value, kind: $('#privKind').value, detail: $('#privDetail').value }).then(function (r) {
        var d = r.data || {}; $('#privMsg').textContent = d.ok ? (d.existing ? 'They already have an open request of that kind.' : 'Recorded. It is due in ' + 30 + ' days.') : (d.error || 'Could not record it.');
        if (d.ok) { $('#privOpen').reset(); loadPrivacy(); }
      });
    }
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-priv-erase]'); if (!b) return;
    ask('Erase this member?', 'Erase member', 'Their name, contact details and personal notes are removed everywhere and their account can never sign in again. Money and accountability records stay, without their identity. This cannot be undone.').then(function (ok) {
      if (!ok) return;
      b.disabled = true;
      post('privacy_erase', { id: +b.getAttribute('data-priv-erase') }).then(function (r) {
        var d = r.data || {};
        toast(d.ok ? 'Erased.' : (d.held ? 'Held: a second Super Admin approves an erasure.' : (d.error || 'Could not erase.')), d.ok || d.held ? true : false);
        if (d.ok || d.held) loadPrivacy(); else b.disabled = false;
      });
    });
  });
  /* ---- Member messages (lib/Engage.php): the affirmation queue, the digest, channels ---- */
  var ENG = null;
  function engDay(d) { try { return new Date(d + 'T12:00:00').toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' }); } catch (e) { return d; } }
  function engItem(a, acts) {
    return '<div class="inbox-row" data-eng-id="' + a.id + '"><p class="eng-text">' + escapeHtml(a.body) + '</p>'
      + '<div class="inbox-meta">' + (a.reserve ? 'Reserve' : engDay(a.publish_on)) + ' · written by ' + escapeHtml(a.created_by)
      + (a.approved_by ? ' · approved by ' + escapeHtml(a.approved_by) : '') + (a.used_on ? ' · last used ' + escapeHtml(a.used_on) : '')
      + (a.card_url ? ' · <a href="' + escapeHtml(a.card_url) + '" target="_blank" rel="noopener">card</a>' : '') + '</div>'
      + '<div class="eng-acts" style="margin-top:8px">' + acts + '</div></div>';
  }
  /* Daily Alignment (lib/Alignment.php): the fortnight's calendar and the versions of one day's affirmation. */
  var ALIGN = { aff: 0, day: '' };
  function loadAlign() {
    var cal = $('#engAlignCal'); if (!cal) return;
    api('engage_align' + (ALIGN.aff ? '&affirmation_id=' + ALIGN.aff + '&day=' + encodeURIComponent(ALIGN.day) : '')).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { cal.innerHTML = emptyHtml('Could not load the alignment calendar.', d.error || 'Try again.'); return; }
      var acks = d.acks || [];
      $('#engAlignAcks').textContent = acks.length ? 'Members who affirmed, last 7 days: ' + acks.map(function (a) { return engDay(a.day) + ' ' + a.n; }).join(' · ') : 'Nobody has affirmed in the last 7 days yet.';
      cal.innerHTML = '<div class="sui-scroll"><table class="sui-table" aria-label="Daily Alignment, the next two weeks"><thead><tr><th scope="col">Day</th><th scope="col">Theme</th><th scope="col">Affirmation</th><th scope="col" class="num">Focus versions</th><th scope="col"><span class="hv-sr">Action</span></th></tr></thead><tbody>'
        + (d.calendar || []).map(function (c) {
          var lib = c.source === 'library' ? ' <span class="badge draft">library</span>' : (c.source === 'reserve' ? ' <span class="badge draft">from the queue</span>' : '');
          return '<tr><td>' + engDay(c.day) + '</td><td>' + escapeHtml(c.theme) + '</td><td>' + (c.body ? escapeHtml(c.body.slice(0, 90)) + (c.body.length > 90 ? '…' : '') + lib : '<span class="badge draft">Nothing approved</span>') + '</td>'
            + '<td class="num">' + c.focuses + ' of ' + c.focuses + ' <span class="muted tiny">(' + (c.versions ? c.versions + ' written, ' : '') + c.library_versions + ' library' + (c.drafts ? ', ' + c.drafts + ' waiting' : '') + ')</span></td>'
            + '<td>' + (c.affirmation_id ? '<button type="button" class="btn btn-outline btn-sm" data-align-day="' + c.affirmation_id + '" data-day="' + escapeHtml(c.day) + '">Open versions</button>'
              : (c.source === 'library' ? '<button type="button" class="btn btn-outline btn-sm" data-align-sched="' + escapeHtml(c.day) + '" title="Fix the library line for this day now, so versions can be written ahead">Schedule this line</button>' : '')) + '</td></tr>';
        }).join('') + '</tbody></table></div>';
      var f = $('#engAlignFocus');
      if (f && !f.options.length) f.innerHTML = Object.keys(d.focuses || {}).map(function (k) { return '<option value="' + k + '">' + escapeHtml(d.focuses[k]) + '</option>'; }).join('');
      $('#engAlignDraft').hidden = !d.ai;
      if (!ALIGN.aff) return;
      $('#engAlignDay').hidden = false;
      $('#engAlignDayH').textContent = 'Versions for ' + engDay(ALIGN.day);
      var me = String(d.me || '').toLowerCase();
      $('#engAlignList').innerHTML = (d.variants || []).length ? d.variants.map(function (v) {
        var mine = String(v.created_by || '').toLowerCase() === me;
        return '<div class="entry-row" data-align-id="' + v.id + '"><div class="entry-info"><div class="entry-title">' + escapeHtml(v.focus_label) + ' <span class="badge ' + (v.status === 'approved' ? 'published' : 'draft') + '">' + (v.status === 'approved' ? 'Approved' : 'Waiting') + '</span>' + (v.source === 'ai' ? ' <span class="badge draft">AI draft</span>' : '') + '</div>'
          + '<p class="eng-text">' + escapeHtml(v.body) + '</p>' + (v.reflection ? '<p class="tiny">Reflect: ' + escapeHtml(v.reflection) + '</p>' : '') + (v.action ? '<p class="tiny">Act: ' + escapeHtml(v.action) + '</p>' : '')
          + '</div><div class="entry-actions">' + (v.status === 'draft' ? (mine ? '<span class="muted tiny">Somebody else approves this.</span>' : '<button type="button" class="btn btn-primary btn-sm" data-align="approve">Approve version</button>') : '')
          + '<button type="button" class="btn btn-outline btn-sm" data-align="retire">Remove version</button></div></div>';
      }).join('') : '';
      $('#engAlignList').innerHTML += (d.library || []).map(function (v) {
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(v.focus_label) + ' <span class="badge published">Library</span></div>'
          + '<p class="eng-text">' + escapeHtml(v.body) + '</p><p class="tiny">Reflect: ' + escapeHtml(v.reflection) + '</p><p class="tiny">Act: ' + escapeHtml(v.action) + '</p>'
          + '<p class="muted tiny">Members with this focus get this until a version written for the day is approved.</p></div></div>';
      }).join('');
    });
  }
  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('[data-align-day],[data-align-sched],[data-align],#engAlignDraft,#engAlignClose');
    if (!t) return;
    if (t.hasAttribute('data-align-sched')) {
      t.disabled = true;
      post('engage_align_schedule', { day: t.getAttribute('data-align-sched') }).then(function (r) {
        var d = r.data || {};
        if (!d.ok) { t.disabled = false; toast(d.error || 'Could not schedule it.', false); return; }
        toast('Scheduled. Now write or draft its versions.'); ALIGN.aff = d.affirmation_id; ALIGN.day = d.day; loadAlign();
      });
      return;
    }
    if (t.hasAttribute('data-align-day')) { ALIGN.aff = +t.getAttribute('data-align-day'); ALIGN.day = t.getAttribute('data-day'); loadAlign(); return; }
    if (t.id === 'engAlignClose') { ALIGN.aff = 0; $('#engAlignDay').hidden = true; return; }
    if (t.id === 'engAlignDraft') {
      /* In short rounds, so the host's time limit never cuts it off (ADR 0109); failed focuses are skipped, and their reasons shown. */
      t.disabled = true;
      var label = t.textContent, done = 0, skip = [], errors = [], rounds = 0;
      var round = function () {
        rounds++;
        post('engage_align_draft', { affirmation_id: ALIGN.aff, skip: skip }).then(function (r) {
          var d = r.data || {};
          if (!d.ok) { t.disabled = false; t.textContent = label; toast(d.error || 'Could not draft them.', false); return; }
          done += (d.drafted || []).length; skip = skip.concat(d.failed_focuses || []); errors = errors.concat(d.errors || []);
          t.textContent = 'Drafting… ' + done + ' done' + (d.left ? ', ' + d.left + ' to go' : '');
          loadAlign();
          if (d.left > 0 && rounds < 12) { round(); return; }
          t.disabled = false; t.textContent = label;
          var why = errors.filter(function (e, i) { return errors.indexOf(e) === i; }).join(' ');
          toast(done + ' versions drafted. A second person approves each.' + (skip.length ? ' ' + skip.length + ' could not be drafted: ' + why : ''), !skip.length || done > 0);
        }).catch(function () { t.disabled = false; t.textContent = label; toast('Could not reach the Studio. Try again.', false); });
      };
      round();
      return;
    }
    var id = +t.closest('[data-align-id]').getAttribute('data-align-id'), op = t.getAttribute('data-align');
    post('engage_align_' + op, { id: id }).then(function (r) { var d = r.data || {}; d.ok ? (toast(op === 'approve' ? 'Version approved.' : 'Version removed.'), loadAlign()) : toast(d.error || 'Could not do that.', false); });
  });
  document.addEventListener('submit', function (e) {
    if (!e.target || e.target.id !== 'engAlignForm') return;
    e.preventDefault();
    post('engage_align_add', { affirmation_id: ALIGN.aff, focus: $('#engAlignFocus').value, body: $('#engAlignBody').value, reflection: $('#engAlignRefl').value, action: $('#engAlignAct').value }).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { toast(d.error || 'Could not add it.', false); return; }
      toast('Version added. A second person approves it.'); e.target.reset(); loadAlign();
    });
  });
  function loadEngage() {
    loadAlign();
    /* Templates and Meta's decisions come only after sign-in, through the API: the page itself is served to anyone. */
    if ($('#engBcTpl')) api('engage_tpl_list').then(function (r) { if (r.data && r.data.ok) engTplFill(r.data.templates, engVal('engBcTpl')); });
    engMetaLoad();
    var h = $('#engHealth'); if (!h) return;
    api('engage_overview').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { h.innerHTML = emptyHtml('Could not load member messages.', d.error || 'Try again in a moment.'); return; }
      ENG = d;
      loadEngMore();
      var q = d.queue || {}, hl = q.health || {}, me = String(d.me || '').toLowerCase();
      var badge = $('#engageBadge'); if (badge) badge.textContent = (q.drafts || []).length ? String(q.drafts.length) : '';
      h.innerHTML = '<div class="eng-stats">'
        + '<div class="eng-stat"><b>' + (hl.runway | 0) + '</b>days scheduled ahead</div>'
        + '<div class="eng-stat"><b>' + (hl.reserve | 0) + '</b>in the reserve</div>'
        + '<div class="eng-stat"><b>' + (hl.drafts | 0) + '</b>waiting for approval</div>'
        + '<div class="eng-stat"><b>' + ((d.measures || {}).reliability | 0) + '%</b>days published (30)</div></div>'
        + ((hl.warnings || []).length ? '<div class="eng-warn" role="status">' + hl.warnings.map(function (w) { return '<p>' + escapeHtml(w) + '</p>'; }).join('')
          + '<p class="muted tiny">' + ((hl.publishers || []).length ? 'Publishers told once a day: ' + hl.publishers.map(escapeHtml).join(', ') + '.' : 'Name two publishers in System → Member messages so somebody is told.') + '</p></div>' : '');
      var t = q.today;
      $('#engToday').innerHTML = t ? '<p class="eng-text">' + escapeHtml(t.body) + '</p><p class="muted tiny">' + engDay(t.day) + ' · '
          + (t.source === 'reserve' ? 'from the reserve: nothing was scheduled' : 'scheduled') + (t.published_at ? '' : ' · fixed at 05:00 Lagos time') + '</p>'
        : emptyHtml('No affirmation for today.', 'Approve one for today, or add declarations to the reserve.');
      $('#engDrafts').innerHTML = (q.drafts || []).length ? q.drafts.map(function (a) {
        var mine = String(a.created_by || '').toLowerCase() === me;
        return engItem(a, (mine ? '<span class="muted tiny">Somebody else approves this.</span>'
          : '<button type="button" class="btn btn-primary btn-sm" data-eng="approve">Approve declaration</button>')
          + '<button type="button" class="btn btn-outline btn-sm" data-eng="edit">Edit declaration</button>'
          + '<button type="button" class="btn btn-outline btn-sm" data-eng="retire">Remove declaration</button>');
      }).join('') : emptyHtml('Nothing waiting.', 'New declarations wait here until a second person approves them.');
      $('#engSched').innerHTML = (q.scheduled || []).length ? q.scheduled.map(function (a) {
        return engItem(a, '<button type="button" class="btn btn-outline btn-sm" data-eng="edit">Edit declaration</button><button type="button" class="btn btn-outline btn-sm" data-eng="retire">Remove declaration</button>');
      }).join('') : emptyHtml('Nothing scheduled.', 'Give a declaration a day to schedule it. Aim for two weeks ahead.');
      $('#engReserve').innerHTML = (q.reserve || []).length ? q.reserve.map(function (a) {
        return engItem(a, '<button type="button" class="btn btn-outline btn-sm" data-eng="edit">Edit declaration</button><button type="button" class="btn btn-outline btn-sm" data-eng="retire">Remove declaration</button>');
      }).join('') : emptyHtml('The reserve is empty.', 'Add declarations with no day: they cover any day nothing is scheduled.');
      engDigest(d);
      $('#engChannels').innerHTML = '<div class="sui-scroll"><table class="sui-table" aria-label="Channels and whether each can send"><thead><tr><th scope="col">Channel</th><th scope="col">Ready</th><th scope="col">How</th></tr></thead><tbody>'
        + (d.channels || []).map(function (c) { return '<tr><td>' + escapeHtml({ portal: 'Portal', email: 'Email', sms: 'SMS', whatsapp: 'WhatsApp' }[c.channel] || c.channel) + '</td><td>' + (c.ready ? 'Yes' : 'Not yet') + '</td><td>' + escapeHtml(c.detail) + '</td></tr>'; }).join('')
        + '</tbody></table></div>';
      $('#engTest').hidden = !d.can_test;
      var m = d.measures || {};
      $('#engMeasures').innerHTML = (m.sends || []).length ? '<div class="sui-scroll"><table class="sui-table" aria-label="Messages sent in the last 30 days"><thead><tr><th scope="col">Message</th><th scope="col">Channel</th><th scope="col" class="num">Sent</th><th scope="col" class="num">Failed</th><th scope="col">Commonest reason</th></tr></thead><tbody>'
        + m.sends.map(function (s) { return '<tr><td>' + escapeHtml({ affirm: 'Affirmation', digest: 'Digest', onboard: 'Welcome series', bcast: 'Broadcast', winback: 'We miss you' }[s.kind] || s.kind) + '</td><td>' + escapeHtml(s.channel) + '</td><td class="num">' + (s.sent | 0) + '</td><td class="num">' + (s.failed | 0) + '</td><td class="tiny">' + escapeHtml(s.failed ? (s.why || 'No reason recorded') : '') + '</td></tr>'; }).join('')
        + '</tbody></table></div>' + ((m.top_errors || []).length ? '<p class="muted tiny">Most common failures: ' + m.top_errors.map(function (e) { return escapeHtml(e.channel + ': ' + e.error) + ' (' + e.n + ')'; }).join(' · ') + '</p>' : '')
        : emptyHtml('Nothing sent yet.', 'Sends appear here once members choose to receive messages.');
    });
  }
  function engDigest(d) {
    var g = d.digest, box = $('#engDigest');
    if (!g) {
      box.innerHTML = emptyHtml('No digest for ' + engDay(d.digest_week) + ' yet.', 'It is built by itself on Friday. You can start it now.')
        + '<p><button type="button" class="btn btn-outline btn-sm" data-eng-digest="build">Start this week’s digest</button></p>';
      return;
    }
    var sec = (g.sections || []).map(function (s) {
      return '<p><strong>' + escapeHtml(s.heading) + '</strong><br>' + s.items.map(function (i) { return '· ' + escapeHtml(i.title) + (i.note ? ' — <span class="muted">' + escapeHtml(i.note) + '</span>' : ''); }).join('<br>') + '</p>';
    }).join('');
    var locked = g.status === 'sent';
    box.innerHTML = '<p class="muted tiny">Goes out ' + engDay(g.week) + ' from 09:00 in each member’s own time zone · '
        + (g.status === 'approved' ? 'approved by ' + escapeHtml(g.approved_by) : g.status === 'sent' ? 'sent' : 'draft: needs the note and an approval') + '</p>'
      + '<form id="engDigestForm" class="eng-form" data-id="' + g.id + '">'
      + '<label class="fld"><span>Subject</span><input id="engDgSubject" maxlength="200" value="' + escapeHtml(g.subject) + '"' + (locked ? ' disabled' : '') + '></label>'
      + '<label class="fld"><span>A note from the team (what members read first)</span><textarea id="engDgIntro" rows="5" maxlength="2000"' + (locked ? ' disabled' : '') + '>' + escapeHtml(g.intro) + '</textarea></label>'
      + (locked ? '' : '<div class="eng-acts"><button type="submit" class="btn btn-outline btn-sm">Save digest draft</button>'
        + (g.status === 'draft' ? '<button type="button" class="btn btn-primary btn-sm" data-eng-digest="approve">Approve digest</button>' : '') + '</div>')
      + '</form>' + (sec ? '<div style="margin-top:12px"><p class="muted tiny">Added by itself from events, the Diary and projects:</p>' + sec + '</div>' : '');
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-eng]'); if (b) {
      var row = b.closest('[data-eng-id]'), id = +row.getAttribute('data-eng-id'), act = b.getAttribute('data-eng');
      var all = [].concat(ENG.queue.drafts || [], ENG.queue.scheduled || [], ENG.queue.reserve || []), a = all.filter(function (x) { return x.id === id; })[0];
      if (act === 'approve') { b.disabled = true; post('engage_aff_approve', { id: id }).then(function (r) { toast(r.data.ok ? 'Approved.' : (r.data.error || 'Not approved.'), !!r.data.ok); loadEngage(); }); return; }
      if (act === 'retire') { ask('Remove this declaration from the queue?', 'Remove declaration', 'It will not go out. Days already published keep it.').then(function (ok) { if (ok) post('engage_aff_retire', { id: id }).then(function (r) { toast(r.data.ok ? 'Removed.' : (r.data.error || 'Not removed.'), !!r.data.ok); loadEngage(); }); }); return; }
      if (act === 'edit' && a) {
        $('#engBody').value = a.body; $('#engDay').value = a.publish_on; $('#engCard').value = a.card_url;
        $('#engAdd').setAttribute('data-edit', String(id));
        $('#engAdd').querySelector('button[type=submit]').textContent = 'Save changes for approval';
        $('#engBody').focus(); toast('Editing: saving sends it back for approval.', true);
      }
      return;
    }
    var g = e.target.closest && e.target.closest('[data-eng-digest]'); if (!g) return;
    if (g.getAttribute('data-eng-digest') === 'build') { post('engage_digest_build', { week: ENG.digest_week }).then(function (r) { toast(r.data.ok ? 'Digest started.' : (r.data.error || 'Not started.'), !!r.data.ok); loadEngage(); }); return; }
    var f = $('#engDigestForm');
    ask('Approve this week’s digest?', 'Approve digest', 'It goes to every member who gets the digest, on Monday from 09:00 their time.').then(function (ok) {
      if (!ok) return;
      post('engage_digest_edit', { id: +f.getAttribute('data-id'), subject: $('#engDgSubject').value, intro: $('#engDgIntro').value }).then(function (r) {
        if (!r.data.ok) { toast(r.data.error || 'Not saved.', false); return; }
        post('engage_digest_approve', { id: +f.getAttribute('data-id') }).then(function (r2) { toast(r2.data.ok ? 'Digest approved.' : (r2.data.error || 'Not approved.'), !!r2.data.ok); loadEngage(); });
      });
    });
  });
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (f.id === 'engAdd') {
      e.preventDefault();
      var edit = +(f.getAttribute('data-edit') || 0);
      var body = { id: edit, body: $('#engBody').value, publish_on: $('#engDay').value, card_url: $('#engCard').value.trim() };
      post(edit ? 'engage_aff_edit' : 'engage_aff_add', body).then(function (r) {
        var d = r.data || {};
        if (!d.ok) { toast(d.error || 'Not saved.', false); return; }
        toast(edit ? 'Saved. It waits for a second person to approve it.' : 'Added. It waits for a second person to approve it.', true);
        f.reset(); f.removeAttribute('data-edit'); f.querySelector('button[type=submit]').textContent = 'Add declaration for approval';
        loadEngage();
      });
    } else if (f.id === 'engDigestForm') {
      e.preventDefault();
      post('engage_digest_edit', { id: +f.getAttribute('data-id'), subject: $('#engDgSubject').value, intro: $('#engDgIntro').value }).then(function (r) { toast(r.data.ok ? 'Digest draft saved.' : (r.data.error || 'Not saved.'), !!r.data.ok); loadEngage(); });
    } else if (f.id === 'engTest') {
      e.preventDefault();
      var btn = f.querySelector('button'); btn.disabled = true;
      var out = $('#engTestOut'); if (out) out.textContent = '';
      post('engage_test', { channel: $('#engTestCh').value, to: $('#engTestTo').value }).then(function (r) {
        toast(r.data.ok ? 'Test sent through ' + r.data.provider + '.' : (r.data.error || 'Not sent.'), !!r.data.ok);
        if (!r.data.ok) { if (out) out.textContent = 'Not sent: ' + (r.data.error || 'no reason given.'); return; }
        if (!r.data.ref || !out) return;
        /* Meta accepts first and refuses later (ADR 0164): ask what became of it. */
        out.textContent = 'Meta accepted it. Checking whether it was delivered…';
        setTimeout(function () { engWaCheck(r.data.ref, out, 0); }, 8000);
      }).finally(function () { btn.disabled = false; });
    }
  });

  function engWaWhy(d) {
    return (d.code ? 'Meta error ' + d.code + (d.reason ? ' (' + d.reason + ')' : '') : (d.reason || '')) + (d.meaning ? '. ' + d.meaning : '');
  }
  function engWaCheck(id, out, tries) {
    post('engage_wa_check', { id: id }).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { out.textContent = 'Could not check delivery: ' + (d.error || 'no answer.'); return; }
      if (d.status === 'failed') { out.textContent = 'Not delivered. ' + engWaWhy(d); return; }
      if ((d.status === 'pending' || d.status === 'sent' || !d.status) && tries < 3) {
        out.textContent = 'Status: ' + (d.status || 'waiting') + '. Checking again…';
        setTimeout(function () { engWaCheck(id, out, tries + 1); }, 10000); return;
      }
      out.textContent = d.status === 'delivered' || d.status === 'read' ? 'Delivered' + (d.status === 'read' ? ' and read' : '') + '. WhatsApp works.'
        : 'Status: ' + d.status + '. Meta has not said it arrived; a phone that is off shows as sent until it comes back on.';
    });
  }
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('#engWaReachBtn'); if (!b) return;
    var box = $('#engWaReach'); b.disabled = true;
    post('engage_wa_reach', {}).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = emptyHtml('Could not count.', d.error || 'Try again in a moment.'); return; }
      var rows = [
        ['Members', d.members, ''],
        ['Can get WhatsApp now', d.reachable, d.ready ? '' : 'WhatsApp keys are not set, so nothing goes out yet.'],
        ['…of them, number found only on their People record', d.from_people, 'Now used; nothing to do.'],
        ['Got a WhatsApp in the last 30 days', d.reached_30d, ''],
        ['No phone number anywhere', d.no_phone, 'Ask them to add their WhatsApp number in the portal.'],
        ['Phone number we cannot read', d.unreadable, 'Fix the number on their profile: digits only, like 0803 123 4567 or +44 7700 900123.'],
        ['Turned WhatsApp off, or chose before it was on by default', d.turned_off, 'Only the member can turn it back on, under “Messages from Afrovanguard” in their portal.'],
        ['Paused all messages', d.paused, ''],
        ['On the People page with a phone but no account', d.contacts, 'They get the daily affirmation and their birthday greeting on WhatsApp.'],
        ['…of them, stopped WhatsApp', d.contacts_stopped, 'They pressed the stop link; only they can ask to start again.']
      ];
      box.innerHTML = '<div class="sui-scroll"><table class="sui-table" aria-label="Who WhatsApp can reach"><thead><tr><th scope="col">Members</th><th scope="col" class="num">Count</th><th scope="col">What to do</th></tr></thead><tbody>'
        + rows.map(function (x) { return '<tr><td>' + escapeHtml(x[0]) + '</td><td class="num">' + (x[1] | 0) + '</td><td>' + escapeHtml(x[2]) + '</td></tr>'; }).join('')
        + '</tbody></table></div>';
    }).finally(function () { b.disabled = false; });
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('#engWaFailBtn'); if (!b) return;
    var box = $('#engWaFail'); b.disabled = true;
    post('engage_wa_failures', {}).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = emptyHtml('Could not read Kapso.', d.error || 'Try again in a moment.'); return; }
      if (!(d.items || []).length) { box.innerHTML = emptyHtml('No failed WhatsApp messages.', 'Kapso holds no refused messages for this number.'); return; }
      box.innerHTML = '<div class="sui-scroll"><table class="sui-table" aria-label="Failed WhatsApp messages"><thead><tr><th scope="col">When</th><th scope="col">To</th><th scope="col">Meta error</th><th scope="col">What it means</th></tr></thead><tbody>'
        + d.items.map(function (it) { return '<tr><td>' + escapeHtml(it.at || '') + '</td><td>' + escapeHtml(it.to || '') + '</td><td>' + escapeHtml((it.code ? it.code + ' ' : '') + (it.reason || '')) + '</td><td>' + escapeHtml(it.meaning || '') + '</td></tr>'; }).join('')
        + '</tbody></table></div>';
    }).finally(function () { b.disabled = false; });
  });

  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('#engWaUseBtn'); if (!b) return;
    var box = $('#engWaFail'); b.disabled = true; box.innerHTML = '<p class="muted">Asking Kapso…</p>';
    post('engage_wa_usage', {}).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = emptyHtml('Could not read Kapso.', d.error || 'Try again in a moment.'); return; }
      function rows(o) { return Object.keys(o || {}).map(function (k) { return '<tr><td>' + escapeHtml(k) + '</td><td class="num">' + (o[k] | 0) + '</td></tr>'; }).join('') || '<tr><td colspan="2" class="muted">None</td></tr>'; }
      function tbl(label, o) { return '<h4 class="tiny">' + escapeHtml(label) + '</h4><div class="sui-scroll"><table class="sui-table" aria-label="' + escapeHtml(label) + '"><tbody>' + rows(o) + '</tbody></table></div>'; }
      box.innerHTML = '<p><strong>' + (d.total | 0) + '</strong> messages on this number since ' + escapeHtml(d.since) + (d.complete ? '' : ' (at least: Kapso had more than this reads)') + '.</p>'
        + tbl('Sent or received', d.direction) + tbl('Status', d.status) + tbl('Kind', d.kind) + tbl('Numbers written to most', d.top_to) + tbl('By day', d.day);
    }).finally(function () { b.disabled = false; });
  });

  /* ── Member messages, part two: levels, limits, lists, broadcasts, AI (lib/EngageLevels.php …) ── */
  var ENG2 = null;
  var ENG_LEVELS = ['new', 'champion', 'active', 'at_risk', 'dormant', 'sunset'];
  function engVal(id) { var el = $('#' + id); return el ? el.value : ''; }
  function loadEngMore() {
    var box = $('#engLevels'); if (!box) return;
    loadHoliday();
    api('engage_more').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = emptyHtml('Could not load.', d.error || 'Try again in a moment.'); return; }
      ENG2 = d;
      var lv = d.levels || {}, lb = d.labels || {}, pol = d.policy || {};
      box.innerHTML = '<div class="sui-scroll"><table class="sui-table" aria-label="Members by engagement"><thead><tr><th scope="col">Engagement</th><th scope="col" class="num">Members</th><th scope="col">Affirmation by email/SMS</th><th scope="col">Digest</th><th scope="col" class="num">Other SMS/WhatsApp a week (the daily affirmation is extra)</th></tr></thead><tbody>'
        + ENG_LEVELS.map(function (k) { var p = pol[k] || {}; return '<tr><td>' + escapeHtml(lb[k] || k) + '</td><td class="num">' + (lv[k] | 0) + '</td><td>' + escapeHtml({ daily: 'Daily', thrice: 'Mon, Wed, Fri', weekly: 'Mondays' }[p.affirm] || p.affirm || '') + '</td><td>' + escapeHtml({ weekly: 'Weekly', monthly: 'First Monday' }[p.digest] || p.digest || '') + '</td><td class="num">' + (p.paid | 0) + '</td></tr>'; }).join('')
        + '</tbody></table></div>';
      var L = d.limits || {};
      $('#engLimits').innerHTML = '<p class="muted tiny">Limits now: WhatsApp ' + (L.whatsapp_people_24h | 0) + ' of ' + (L.whatsapp_daily_cap | 0) + ' people in 24 hours, ' + (L.whatsapp_rpm | 0) + ' a minute · SMS ' + (L.sms_24h | 0) + ' in 24 hours, ' + (L.sms_rpm | 0) + ' a minute, 08:00–20:00 Lagos · quiet hours ' + escapeHtml(L.quiet || '') + ' member time'
        + ((L.paused || []).length ? ' · <b>paused for a minute: ' + escapeHtml(L.paused.join(', ')) + '</b>' : '') + ((L.waiting_retry | 0) ? ' · ' + L.waiting_retry + ' waiting to retry' : '')
        + ' · SMS and WhatsApp sent by ' + (d.delivery === 'worker' ? 'the Cloudflare Worker' : 'this site') + ' · AI: ' + escapeHtml({ off: 'off', assist: 'helps the team', personalise: 'helps the team and writes each copy' }[d.ai] || d.ai) + '.</p>';
      ['engAiDraft', 'engBcRework', 'engAiDigest', 'engCpGo'].forEach(function (id) { var b = $('#' + id); if (b) { b.disabled = !d.ai_ready; b.title = d.ai_ready ? '' : 'Turn on AI for member messages in System → Member messages.'; } });
      var wa = $('#engWaTemplate'); if (wa) wa.closest('p').hidden = !d.can_template;
      /* Lists */
      var sel = $('#engBcList'), keep = sel.value;
      sel.innerHTML = (d.lists || []).map(function (l) { return '<option value="' + l.id + '">' + escapeHtml(l.name) + ' (' + (l.count | 0) + ')</option>'; }).join('');
      if (keep) sel.value = keep;
      var csel = $('#engCpList'), ckeep = csel.value; csel.innerHTML = sel.innerHTML; if (ckeep) csel.value = ckeep;
      var cday = $('#engCpDay'); if (cday && !cday.value) { var t7 = new Date(Date.now() + 3 * 864e5); cday.value = t7.toISOString().slice(0, 10); }
      engCpShow(d);
      $('#engLists').innerHTML = '<div class="sui-scroll"><table class="sui-table" aria-label="Lists"><thead><tr><th scope="col">List</th><th scope="col" class="num">Members now</th><th scope="col">Rules</th><th scope="col"><span class="hv-sr">Actions</span></th></tr></thead><tbody>'
        + (d.lists || []).map(function (l) {
          var r = l.rules || {}, bits = [];
          if (r.centres) bits.push('centres: ' + r.centres.join(', '));
          if (r.engagement) bits.push(r.engagement.map(function (k) { return lb[k] || k; }).join(', '));
          if (r.who) bits.push({ vanguards: 'NextGen Vanguards', volunteers: 'active volunteers', gift_unclaimed: 'has not claimed the holiday gift' }[r.who] || r.who); if (r.joined_from || r.joined_to) bits.push('joined ' + (r.joined_from || '…') + ' to ' + (r.joined_to || '…'));
          bits = bits.concat(engRuleWords(r));
          if ((l.include || []).length) bits.push('+' + l.include.length + ' added'); if ((l.exclude || []).length) bits.push(l.exclude.length + ' left out');
          return '<tr data-eng-list="' + l.id + '"><td>' + escapeHtml(l.name) + '</td><td class="num">' + (l.count | 0) + '</td><td>' + escapeHtml(bits.join(' · ') || (l.id ? 'no rules' : 'every member who can be messaged')) + '</td><td>'
            + (l.id ? '<button type="button" class="btn btn-outline btn-sm" data-eng-l="edit">Edit list</button><button type="button" class="btn btn-outline btn-sm" data-eng-l="delete">Remove list</button>' : '') + '</td></tr>';
        }).join('') + '</tbody></table></div>';
      var eng = $('#engLEng'); if (eng && !eng.childNodes.length) eng.innerHTML = ENG_LEVELS.map(function (k) { return '<label><input type="checkbox" name="engLEng" value="' + k + '"> ' + escapeHtml(lb[k] || k) + '</label> '; }).join('');
      /* Broadcasts */
      var me = String(d.me || '').toLowerCase();
      $('#engBcList2').innerHTML = (d.broadcasts || []).length ? d.broadcasts.map(function (b) {
        var list = (d.lists || []).filter(function (l) { return l.id === b.list_id; })[0];
        var mine = String(b.created_by || '').toLowerCase() === me, acts = '';
        if (b.status === 'draft') acts = (mine ? '<span class="muted tiny">Somebody else approves this.</span>' : '<button type="button" class="btn btn-primary btn-sm" data-eng-b="approve">Approve broadcast</button>') + '<button type="button" class="btn btn-outline btn-sm" data-eng-b="edit">Edit broadcast</button>';
        if (b.status === 'approved') acts = '<button type="button" class="btn btn-outline btn-sm" data-eng-b="edit">Edit (sends it back for approval)</button>';
        if (b.status === 'draft' || b.status === 'approved' || b.status === 'sending') acts += '<button type="button" class="btn btn-outline btn-sm" data-eng-b="cancel">Stop broadcast</button>';
        return '<div class="inbox-row" data-eng-bid="' + b.id + '"><p><strong>' + escapeHtml(b.title) + '</strong></p><p class="eng-text">' + escapeHtml(b.body.slice(0, 240)) + (b.body.length > 240 ? '…' : '') + '</p>'
          + '<div class="inbox-meta">' + escapeHtml({ draft: 'Draft', approved: 'Approved', sending: 'Sending', sent: 'Sent', cancelled: 'Stopped' }[b.status] || b.status) + ' · to ' + escapeHtml(list ? list.name : 'a removed list')
          + ' · ' + (b.send_on ? engDay(b.send_on) + ' ' + escapeHtml(b.send_at) + (b.zone === 'lagos' ? ' Lagos' : b.zone === 'best' ? ' or each member’s best time' : ' member time') : 'no day yet') + ' · ' + escapeHtml(b.channels.join(', '))
          + ' · written by ' + escapeHtml(b.created_by) + (b.approved_by ? ' · approved by ' + escapeHtml(b.approved_by) : '') + (b.sent_count ? ' · ' + b.sent_count + ' sends' : '') + '</div>'
          + engResultsHtml((d.results || {})[b.id])
          + '<div class="eng-acts" style="margin-top:8px">' + acts + '</div></div>';
      }).join('') : emptyHtml('No broadcasts yet.', 'Write one above. It waits for a second person before it goes.');
      /* Seasons */
      $('#engSeasons').innerHTML = (d.seasons || []).length ? '<ul>' + d.seasons.map(function (s) { return '<li>' + engDay(s.from) + ': ' + escapeHtml(s.label) + '</li>'; }).join('') + '</ul>' : emptyHtml('No seasons in the next 60 days.', 'Evergreen words are used.');
    });
  }
  /* The holiday gift (ADR 0124): the tracking and the claims, for admins (the actions are management-only; editors see nothing). */
  var HG = null;
  function loadHoliday() {
    var sec = $('#engHg'); if (!sec) return;
    api('holiday_report').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { sec.hidden = true; return; }
      HG = d; sec.hidden = false;
      var t = d.totals || {}, pc = function (n) { return t.members ? Math.round(100 * n / t.members) + '%' : '0%'; };
      $('#engHgWhen').textContent = d.season + ': claims ' + (d.open ? 'open' : 'closed') + ', ' + engDay(d.opens) + ' to ' + engDay(d.closes) + '. Members claim on their portal once signed in with a complete profile.';
      $('#engHgExport').setAttribute('href', API + '?action=holiday_export');
      $('#engHgTotals').innerHTML = '<div class="sui-scroll"><table class="sui-table" aria-label="Holiday gift tracking"><thead><tr><th scope="col">Centre</th><th scope="col" class="num">Members</th><th scope="col" class="num">Signed in since ' + escapeHtml(engDay(d.opens)) + '</th><th scope="col" class="num">Profile complete</th><th scope="col" class="num">Claimed</th><th scope="col" class="num">Received</th></tr></thead><tbody>'
        + (d.centres || []).map(function (c) { return '<tr><td>' + escapeHtml(c.centre) + '</td><td class="num">' + c.members + '</td><td class="num">' + c.signed_in + '</td><td class="num">' + c.profile_complete + '</td><td class="num">' + c.claimed + '</td><td class="num">' + c.handed + '</td></tr>'; }).join('')
        + '<tr><th scope="row">All</th><td class="num"><b>' + (t.members | 0) + '</b></td><td class="num"><b>' + (t.signed_in | 0) + '</b> (' + pc(t.signed_in) + ')</td><td class="num"><b>' + (t.profile_complete | 0) + '</b> (' + pc(t.profile_complete) + ')</td><td class="num"><b>' + (t.claimed | 0) + '</b> (' + pc(t.claimed) + ')</td><td class="num"><b>' + (t.handed | 0) + '</b></td></tr>'
        + '</tbody></table></div><p class="muted tiny">' + (t.completed_in_window | 0) + ' finished their profile during the window · to collect: ' + (t.pickup | 0) + ', to deliver: ' + (t.delivery | 0) + ' · waiting to be packed: ' + (t.claimed_waiting | 0) + ', ready: ' + (t.ready | 0) + (t.cancelled ? ', cancelled: ' + t.cancelled : '') + '.</p>';
      var me = d.me || '', words = { claimed: 'To pack', ready: 'Ready', handed: 'Received', cancelled: 'Cancelled' };
      var open = (d.claims || []).filter(function (c) { return c.status === 'claimed' || c.status === 'ready'; });
      $('#engHgList').innerHTML = open.length ? '<div class="sui-scroll"><table class="sui-table" aria-label="Gifts to pack and hand over"><thead><tr><th scope="col">Member</th><th scope="col">How</th><th scope="col">Phone</th><th scope="col">Where it is</th><th scope="col"><span class="hv-sr">Actions</span></th></tr></thead><tbody>'
        + open.map(function (c) {
          var acts = (c.status === 'claimed' ? '<button type="button" class="btn btn-outline btn-sm" data-hg="ready">Mark packed</button>' : '')
            + '<button type="button" class="btn btn-primary btn-sm" data-hg="handed">Mark received</button><button type="button" class="btn btn-outline btn-sm" data-hg="cancelled">Cancel gift</button>';
          return '<tr data-hg-id="' + c.id + '"><td>' + escapeHtml(c.name) + '<br><span class="muted tiny">' + escapeHtml(c.centre) + '</span></td><td>' + (c.how === 'pickup' ? 'Collect at ' + escapeHtml(c.centre) : 'Deliver: ' + escapeHtml(c.address + ', ' + c.city + ', ' + c.state)) + '</td><td>' + escapeHtml(c.phone) + '</td><td>' + escapeHtml(words[c.status] || c.status) + '</td><td>' + acts + '</td></tr>';
        }).join('') + '</tbody></table></div>' : emptyHtml('No gifts waiting.', 'Claims appear here as members make them.');
    });
  }
  /* Campaigns (ADR 0123): each a series of broadcasts; approve and stop act on all of its messages. */
  function engCpShow(d) {
    var box = $('#engCpList2'); if (!box) return;
    var me = String(d.me || '').toLowerCase();
    var words = { draft: 'Waiting for approval', approved: 'Approved', done: 'Finished', cancelled: 'Stopped' };
    box.innerHTML = (d.campaigns || []).length ? d.campaigns.map(function (c) {
      var list = (d.lists || []).filter(function (l) { return l.id === c.list_id; })[0];
      var mine = String(c.created_by || '').toLowerCase() === me, acts = '';
      if ((c.status === 'draft' || c.status === 'approved') && c.waiting) acts = mine ? '<span class="muted tiny">Somebody else approves this.</span>' : '<button type="button" class="btn btn-primary btn-sm" data-eng-c="approve">Approve campaign</button>';
      if (c.status === 'draft' || c.status === 'approved') acts += '<button type="button" class="btn btn-outline btn-sm" data-eng-c="cancel">Stop campaign</button>';
      return '<div class="inbox-row" data-eng-cid="' + c.id + '"><p><strong>' + escapeHtml(c.name) + '</strong></p>'
        + (c.approach ? '<p class="muted tiny">' + escapeHtml(c.approach) + '</p>' : '')
        + '<ol style="margin:6px 0 6px 20px">' + c.messages.map(function (b) {
          return '<li>' + engDay(b.send_on) + ': ' + escapeHtml(b.title) + ' <span class="muted tiny">(' + escapeHtml({ draft: 'waiting for approval', approved: 'approved', sending: 'sending', sent: 'sent', cancelled: 'stopped' }[b.status] || b.status) + ')</span></li>';
        }).join('') + '</ol>'
        + '<div class="inbox-meta">' + escapeHtml(c.waiting && c.status === 'approved' ? 'Approved, ' + c.waiting + ' edited since' : (words[c.status] || c.status)) + ' · to ' + escapeHtml(list ? list.name : 'a removed list')
        + ' · ' + escapeHtml(c.channels.join(', ')) + ' · drafted by ' + escapeHtml(c.created_by) + (c.approved_by ? ' · approved by ' + escapeHtml(c.approved_by) : '') + (c.sent ? ' · ' + c.sent + ' sends' : '')
        + ' · stops for a member once they have ' + escapeHtml(c.exit_on === 'none' ? 'nothing: everyone gets every message' : ((d.exits || {})[c.exit_on] || c.exit_on)) + '</div>'
        + engResultsHtml(c.results, true)
        + '<p class="muted tiny">Read or change each message in Broadcasts below.</p>'
        + '<div class="eng-acts" style="margin-top:8px">' + acts + '</div></div>';
    }).join('') : emptyHtml('No campaigns yet.', 'Draft one above. A second person approves it before anything goes.');
  }
  /* Results under a broadcast or a campaign (lib/EngageSmart.php, ADR 0151). */
  function engResultsHtml(r, camp) {
    if (!r || !(r.reached | 0) && !(r.stopped | 0)) return '';
    var pc = function (n) { return r.reached ? ' (' + Math.round(100 * n / r.reached) + '%)' : ''; };
    var ch = Object.keys(r.by_channel || {}).map(function (k) { return escapeHtml({ portal: 'portal', email: 'email', whatsapp: 'WhatsApp', sms: 'SMS', unknown: 'other' }[k] || k) + ' ' + r.by_channel[k]; });
    return '<p class="muted tiny">Results: ' + (r.reached | 0) + ' reached (' + (r.outside | 0) + ' by email, SMS or WhatsApp; the rest in the portal only) · ' + (r.clicked | 0) + ' clicked' + pc(r.clicked | 0) + (ch.length ? ' (' + ch.join(', ') + ')' : '')
      + ' · ' + (r.signed_in | 0) + ' signed in within a week' + pc(r.signed_in | 0) + ' · ' + (r.attended | 0) + ' checked in within two weeks' + pc(r.attended | 0)
      + ((r.stopped | 0) ? ' · ' + r.stopped + (camp ? ' stopped getting it after they acted' : ' left out because they had already acted') : '') + '</p>';
  }
  function engRuleWords(r) {
    var w = [];
    if (r.attended_from || r.attended_to) w.push('checked in ' + (r.attended_from || '…') + ' to ' + (r.attended_to || '…'));
    if (r.not_attended_since) w.push('no check-in since ' + r.not_attended_since);
    if (r.active_since) w.push('active since ' + r.active_since);
    if (r.quiet_since) w.push('quiet since ' + r.quiet_since);
    if (r.has_phone) w.push(r.has_phone === 'yes' ? 'has a phone' : 'no phone');
    if (r.levels) w.push('levels: ' + r.levels.join(', '));
    return w;
  }
  var engAud = null;
  var engBcLastField = null;
  function engTpls() { try { return JSON.parse(($('#engBcTplData') || {}).textContent || '{}'); } catch (err) { return {}; } }
  /* The picker, grouped; rebuilt from the server's list after a save or a retire. Labels go in as text, never as HTML. */
  /* WhatsApp templates at Meta: one row each, with Meta's decision in words. */
  var ENG_META_WORDS = { '': 'Not sent yet', PENDING: 'Waiting for Meta', IN_APPEAL: 'Waiting for Meta (appeal)', APPROVED: 'Approved',
    REJECTED: 'Refused', PAUSED: 'Paused by Meta', DISABLED: 'Disabled by Meta', NOT_SENT: 'Not sent' };
  function engMetaShow(items) {
    var tb = $('#engMetaList'); if (!tb || !items) return;
    tb.textContent = '';
    items.forEach(function (it) {
      var tr = document.createElement('tr'), a = document.createElement('td'), b = document.createElement('td');
      var nm = document.createElement('code'); nm.textContent = it.name;
      a.appendChild(document.createTextNode(it.label + ' ')); a.appendChild(nm);
      var st = document.createElement('strong'); st.textContent = ENG_META_WORDS[it.status] || it.status; st.className = 'eng-meta-' + (it.status || 'none').toLowerCase();
      b.appendChild(st);
      if (it.reason) b.appendChild(document.createTextNode(': ' + it.reason));
      if (it.changed) b.appendChild(document.createTextNode(' (wording changed since; send again)'));
      tr.appendChild(a); tr.appendChild(b); tb.appendChild(tr);
    });
  }
  function engMetaLoad() { if ($('#engMetaList')) api('engage_meta_list').then(function (r) { if (r.data && r.data.ok) engMetaShow(r.data.items); }); }
  function engTplFill(list, pick) {
    var sel = $('#engBcTpl'), data = $('#engBcTplData'); if (!sel) return;
    if (list && data) data.textContent = JSON.stringify(list);
    list = list || engTpls();
    while (sel.options.length > 1) sel.remove(1);
    Array.prototype.slice.call(sel.querySelectorAll('optgroup')).forEach(function (g) { g.remove(); });
    var groups = {}, order = [];
    Object.keys(list).forEach(function (id) { var g = list[id].group || 'Everyday'; if (!groups[g]) { groups[g] = document.createElement('optgroup'); groups[g].label = g; order.push(g); } var o = document.createElement('option'); o.value = id; o.textContent = list[id].label; groups[g].appendChild(o); });
    order.forEach(function (g) { sel.appendChild(groups[g]); });
    sel.value = pick || '';
  }
  document.addEventListener('focusin', function (e) { var id = e.target && e.target.id; if (id === 'engBcBody' || id === 'engBcSms' || id === 'engBcUrl') engBcLastField = e.target; });
  function engBcBody() {
    return { id: +($('#engBcForm').getAttribute('data-edit') || 0), title: engVal('engBcTitle'), body: engVal('engBcBody'), sms_body: engVal('engBcSms'), url: engVal('engBcUrl').trim(), cta: engVal('engBcCta'),
      list_id: +engVal('engBcList'), send_on: engVal('engBcDay'), send_at: engVal('engBcAt') || '09:00', zone: engVal('engBcZone'), personalise: $('#engBcPers').checked,
      channels: [].slice.call(document.querySelectorAll('input[name=engBcCh]:checked')).map(function (c) { return c.value; }) };
  }
  /* The template picked, shown in full before it fills the form (ADR 0152). */
  function engTplShow() {
    var box = $('#engBcTplShow'); if (!box) return;
    var tp = engTpls()[engVal('engBcTpl')];
    if (!tp) { box.hidden = true; box.innerHTML = ''; return; }
    box.hidden = false;
    box.innerHTML = '<p class="eng-prev-k">Template</p><p><strong>' + escapeHtml(tp.title || '') + '</strong></p>'
      + String(tp.body || '').split(/\n{2,}/).map(function (p) { return '<p>' + escapeHtml(p).replace(/\n/g, '<br>') + '</p>'; }).join('')
      + (tp.sms ? '<p class="eng-prev-k">SMS and WhatsApp text</p><p>' + escapeHtml(tp.sms) + '</p>' : '')
      + ((tp.cta || tp.url) ? '<p class="muted tiny">Button: ' + escapeHtml(tp.cta || 'Open your portal') + (tp.url ? ' → ' + escapeHtml(tp.url) : '') + '</p>' : '');
  }
  document.addEventListener('change', function (e) { if (e.target && e.target.id === 'engBcTpl') engTplShow(); });
  /* How the message will arrive on each channel, from the code that sends it (ADR 0152). */
  function engBcPreview() {
    var box = $('#engBcPrev'), btn = $('#engBcPreview'); if (!box) return;
    btn.disabled = true; box.hidden = false; box.textContent = 'Building the preview…';
    post('engage_bc_preview', engBcBody()).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted tiny">' + escapeHtml(d.error || 'No preview.') + '</p>'; return; }
      var on = function (c) { return (d.channels || []).indexOf(c) >= 0; };
      var pane = function (k, label, inner, off) { return '<div class="eng-prev-pane' + (off ? ' is-off' : '') + '" data-ch="' + k + '"><p class="eng-prev-k">' + label + (off ? ' · not ticked for this broadcast' : '') + '</p>' + inner + '</div>'; };
      var smsLen = (d.sms || '').length;
      box.innerHTML = '<p class="muted tiny">As ' + escapeHtml(d.who) + ' would get it.'
        + (d.ai ? ' With AI on, each member’s copy is reworded for them; this shows the words as written.' : '')
        + (d.brackets ? ' <b>Words in [square brackets] still need filling in.</b>' : '') + '</p>'
        + '<div class="eng-prev-grid">'
        + pane('email', 'Email', '<p class="tiny"><b>Subject:</b> ' + escapeHtml(d.email.subject) + '</p><iframe class="eng-prev-mail" title="Email preview" sandbox="" referrerpolicy="no-referrer"></iframe>', !on('email'))
        + pane('whatsapp', 'WhatsApp', '<div class="eng-prev-wa">' + escapeHtml(d.whatsapp.text).replace(/\n/g, '<br>') + '</div><p class="muted tiny">Template: ' + escapeHtml(d.whatsapp.template)
            + (d.whatsapp.known ? '' : ' (its fixed wording is held by Meta; the heading and message go where shown)') + '</p>', !on('whatsapp'))
        + pane('sms', 'SMS', '<div class="eng-prev-sms">' + escapeHtml(d.sms) + '</div><p class="muted tiny">' + smsLen + ' of ' + d.sms_max + ' characters' + (smsLen > 160 ? ', sent as ' + Math.ceil(smsLen / 153) + ' texts' : '') + '</p>', !on('sms'))
        + pane('portal', 'Portal', '<p><strong>' + escapeHtml(d.portal.title) + '</strong></p><p class="tiny">' + escapeHtml(d.portal.text).replace(/\n/g, '<br>') + '</p>', false)
        + '</div>';
      var f = box.querySelector('.eng-prev-mail'); if (f) f.srcdoc = d.email.html;
    }).finally(function () { btn.disabled = false; });
  }
  document.addEventListener('click', function (e) { if (e.target && e.target.id === 'engBcPreview') engBcPreview(); });
  function engListBody() {
    var csv = function (v) { return String(v || '').split(/[\s,;]+/).filter(Boolean); };
    return { id: +($('#engListForm').getAttribute('data-edit') || 0), name: engVal('engLName'),
      rules: { centres: csv(engVal('engLCentres').replace(/\s*,\s*/g, ',')).length ? engVal('engLCentres').split(',').map(function (s) { return s.trim(); }).filter(Boolean) : [], who: engVal('engLWho'),
        engagement: [].slice.call(document.querySelectorAll('input[name=engLEng]:checked')).map(function (c) { return c.value; }), joined_from: engVal('engLFrom'), joined_to: engVal('engLTo'),
        attended_from: engVal('engLAttFrom'), attended_to: engVal('engLAttTo'), not_attended_since: engVal('engLNoAtt'), active_since: engVal('engLActive'), quiet_since: engVal('engLQuiet'), has_phone: engVal('engLPhone') },
      include: csv(engVal('engLInc')), exclude: csv(engVal('engLExc')) };
  }
  document.addEventListener('click', function (e) {
    var t = e.target; if (!t.closest) return;
    var lb = t.closest('[data-eng-l]');
    if (lb) {
      var lid = +lb.closest('[data-eng-list]').getAttribute('data-eng-list'), l = (ENG2.lists || []).filter(function (x) { return x.id === lid; })[0];
      if (lb.getAttribute('data-eng-l') === 'delete') { ask('Remove the list “' + (l ? l.name : '') + '”?', 'Remove list', 'Members are not affected. A broadcast waiting to go out to it must be changed first.').then(function (ok) { if (ok) post('engage_list_delete', { id: lid }).then(function (r) { toast(r.data.ok ? 'List removed.' : (r.data.error || 'Not removed.'), !!r.data.ok); loadEngMore(); }); }); return; }
      if (l) {
        var r0 = l.rules || {};
        $('#engListForm').setAttribute('data-edit', String(lid)); $('#engLName').value = l.name; $('#engLCentres').value = (r0.centres || []).join(', '); $('#engLWho').value = r0.who || '';
        [].forEach.call(document.querySelectorAll('input[name=engLEng]'), function (c) { c.checked = (r0.engagement || []).indexOf(c.value) >= 0; });
        $('#engLFrom').value = r0.joined_from || ''; $('#engLTo').value = r0.joined_to || ''; $('#engLAttFrom').value = r0.attended_from || ''; $('#engLAttTo').value = r0.attended_to || ''; $('#engLNoAtt').value = r0.not_attended_since || ''; $('#engLActive').value = r0.active_since || ''; $('#engLQuiet').value = r0.quiet_since || ''; $('#engLPhone').value = r0.has_phone || ''; $('#engLInc').value = (l.include || []).join(', '); $('#engLExc').value = (l.exclude || []).join(', ');
        $('#engLName').focus();
      }
      return;
    }
    var hb = t.closest('[data-hg]');
    if (hb) {
      var hid = +hb.closest('[data-hg-id]').getAttribute('data-hg-id'), hc = ((HG || {}).claims || []).filter(function (x) { return x.id === hid; })[0], to = hb.getAttribute('data-hg');
      if (!hc) return;
      var doIt = function (note) { post('holiday_move', { id: hid, to: to, note: note || '' }).then(function (r) { toast(r.data.ok ? 'Saved.' : (r.data.error || 'Not saved.'), !!r.data.ok); loadHoliday(); }); };
      if (to === 'cancelled') { var why = prompt('Why is ' + hc.name + '’s gift cancelled? They see this.'); if (why) doIt(why); return; }
      ask((to === 'ready' ? 'Mark ' + hc.name + '’s gift packed?' : 'Mark ' + hc.name + '’s gift received?'), to === 'ready' ? 'Mark packed' : 'Mark received',
        to === 'ready' ? 'Their portal says it is ready ' + (hc.how === 'pickup' ? 'at ' + hc.centre : 'and on its way') + '.' : 'Only when it is in their hands.').then(function (ok) { if (ok) doIt(''); });
      return;
    }
    var cb = t.closest('[data-eng-c]');
    if (cb) {
      var cid = +cb.closest('[data-eng-cid]').getAttribute('data-eng-cid'), c = (ENG2.campaigns || []).filter(function (x) { return x.id === cid; })[0], cact = cb.getAttribute('data-eng-c');
      if (!c) return;
      if (cact === 'approve') ask('Approve “' + c.name + '”?', 'Approve campaign', 'Every message waiting in it is approved. Each goes on its day, in each member’s time zone, on the channels each chose.').then(function (ok) { if (ok) post('engage_camp_approve', { id: cid }).then(function (r) { toast(r.data.ok ? 'Approved.' : (r.data.error || 'Not approved.'), !!r.data.ok); loadEngMore(); }); });
      if (cact === 'cancel') ask('Stop “' + c.name + '”?', 'Stop campaign', 'Messages not yet sent are stopped. Copies already sent stay sent.').then(function (ok) { if (ok) post('engage_camp_cancel', { id: cid }).then(function (r) { toast(r.data.ok ? 'Stopped.' : (r.data.error || 'Not stopped.'), !!r.data.ok); loadEngMore(); }); });
      return;
    }
    var bb = t.closest('[data-eng-b]');
    if (bb) {
      var bid = +bb.closest('[data-eng-bid]').getAttribute('data-eng-bid'), b = (ENG2.broadcasts || []).filter(function (x) { return x.id === bid; })[0], act = bb.getAttribute('data-eng-b');
      if (act === 'approve') { ask('Approve “' + b.title + '”?', 'Approve broadcast', 'It goes to the list at the time set, in each member’s time zone, on the channels each chose.').then(function (ok) { if (ok) post('engage_bcast_approve', { id: bid }).then(function (r) { toast(r.data.ok ? 'Approved. It goes at the time set.' : (r.data.error || 'Not approved.'), !!r.data.ok); loadEngMore(); }); }); return; }
      if (act === 'cancel') { ask('Stop “' + b.title + '”?', 'Stop broadcast', 'Nobody else gets it. Copies already sent stay sent.').then(function (ok) { if (ok) post('engage_bcast_cancel', { id: bid }).then(function (r) { toast(r.data.ok ? 'Stopped.' : (r.data.error || 'Not stopped.'), !!r.data.ok); loadEngMore(); }); }); return; }
      if (act === 'edit' && b) {
        $('#engBcForm').setAttribute('data-edit', String(bid)); $('#engBcTitle').value = b.title; $('#engBcBody').value = b.body; $('#engBcSms').value = b.sms_body; $('#engBcUrl').value = b.url; $('#engBcCta').value = b.cta;
        $('#engBcList').value = String(b.list_id); $('#engBcDay').value = b.send_on; $('#engBcAt').value = b.send_at; $('#engBcZone').value = b.zone; $('#engBcPers').checked = !!b.personalise;
        [].forEach.call(document.querySelectorAll('input[name=engBcCh]'), function (c) { c.checked = b.channels.indexOf(c.value) >= 0; });
        $('#engBcTitle').focus(); toast('Editing: saving sends it back for approval.', true);
      }
      return;
    }
    var opt = t.closest('[data-eng-opt]');
    if (opt) { $('#engBcBody').value = opt.getAttribute('data-eng-opt'); $('#engBcOptions').innerHTML = ''; $('#engBcBody').focus(); return; }
    /* {portal}: goes where the cursor was in the message, the SMS text or the link; each member's copy gets the real link. */
    if (t.id === 'engBcPortal') {
      var fld = engBcLastField && document.body.contains(engBcLastField) ? engBcLastField : $('#engBcBody');
      if (fld.id === 'engBcUrl') { fld.value = '{portal}'; }
      else {
        var a = fld.selectionStart == null ? fld.value.length : fld.selectionStart, z = fld.selectionEnd == null ? a : fld.selectionEnd;
        var before = fld.value.slice(0, a), ins = (before && !/\s$/.test(before) ? ' ' : '') + '{portal}';
        fld.value = before + ins + fld.value.slice(z);
        fld.setSelectionRange(a + ins.length, a + ins.length);
      }
      fld.focus(); toast('Added {portal}. Each member gets the link to their own portal.', true);
      return;
    }
    /* Templates (lib/EngageTemplates.php): fill the form only. Saving still makes a draft a second person approves. */
    if (t.id === 'engBcSaveTpl' || t.id === 'engBcRetireTpl') {
      var cur = engVal('engBcTpl'), curT = engTpls()[cur];
      if (t.id === 'engBcRetireTpl') {
        if (!curT) { toast('Pick the template to retire.', false); return; }
        ask('Retire “' + curT.label + '”?', 'Retire the template', 'It leaves the list. Broadcasts already written from it are not touched.').then(function (ok) {
          if (!ok) return;
          post('engage_tpl_retire', { id: +cur }).then(function (r) { if (r.ok) { engTplFill(r.templates, ''); toast('Retired.', true); } else toast(r.error || 'Could not retire it.', false); });
        });
        return;
      }
      (curT ? ask('Update “' + curT.label + '” with what is in the form?', 'Update the template', 'Or save what is in the form as a new template and leave this one as it is.', 'Save as a new template') : Promise.resolve(false)).then(function (upd) {
        var name = upd ? curT.label : prompt('Name the new template (what people pick it by):', '');
        if (!name) return;
        post('engage_tpl_save', { id: upd ? +cur : 0, label: name, group: upd ? curT.group : 'Everyday', title: engVal('engBcTitle'), body: engVal('engBcBody'), sms_body: engVal('engBcSms'), url: engVal('engBcUrl').trim(), cta: engVal('engBcCta') })
          .then(function (r) { if (r.ok) { engTplFill(r.templates, String(r.id)); toast(upd ? 'Template updated.' : 'Saved as a template.', true); } else toast(r.error || 'Could not save it.', false); });
      });
      return;
    }
    if (t.id === 'engBcUseTpl') {
      var key = engVal('engBcTpl');
      var tp = engTpls()[key];
      if (!tp) { toast('Pick a template first.', false); return; }
      $('#engBcTitle').value = tp.title; $('#engBcBody').value = tp.body; $('#engBcSms').value = tp.sms; $('#engBcUrl').value = tp.url; $('#engBcCta').value = tp.cta;
      document.querySelectorAll('input[name="engBcCh"]').forEach(function (c) { if (c.value === 'whatsapp') c.checked = true; });
      $('#engBcTitle').focus(); toast('Filled. Pick the list and the day, then save it for approval.', true);
      return;
    }
    if (t.id === 'engAiDraft') {
      t.disabled = true;
      post('engage_ai_draft', { n: 5, theme: engVal('engAiTheme') }).then(function (r) {
        var d = r.data || {};
        toast(d.ok ? (d.made || []).length + ' drafts added for approval' + (d.refused ? ' (' + d.refused + ' failed the checks)' : '') + '.' : (d.error || 'No drafts.'), !!d.ok);
        loadEngage();
      }).finally(function () { t.disabled = false; });
    } else if (t.id === 'engFill') {
      t.disabled = true;
      post('engage_fill', { days: 14 }).then(function (r) { toast(r.data.ok ? (r.data.made || []).length + ' declarations from the library added for approval.' : (r.data.error || 'Nothing added.'), !!r.data.ok); loadEngage(); }).finally(function () { t.disabled = false; });
    } else if (t.id === 'engBcRework') {
      t.disabled = true;
      post('engage_ai_rework', { text: engVal('engBcBody'), goal: engVal('engBcGoal'), channel: engVal('engBcGoal') === 'sms' ? 'sms' : 'email' }).then(function (r) {
        var d = r.data || {};
        $('#engBcOptions').innerHTML = d.ok ? '<p class="muted tiny">Pick one to use it, then edit as you like:</p>' + d.options.map(function (o) { return '<p><button type="button" class="btn btn-outline btn-sm" data-eng-opt="' + escapeHtml(o) + '">Use this</button> ' + escapeHtml(o) + '</p>'; }).join('') : '<p class="muted tiny">' + escapeHtml(d.error || 'No suggestion.') + '</p>';
      }).finally(function () { t.disabled = false; });
    } else if (t.id === 'engBcWhen') {
      t.disabled = true;
      post('engage_ai_schedule', { list_id: +engVal('engBcList'), from: engVal('engBcDay') }).then(function (r) {
        var d = r.data || {};
        if (d.ok) { $('#engBcDay').value = d.day; $('#engBcAt').value = d.local_time; $('#engBcZone').value = 'member'; $('#engBcWhy').textContent = d.reason; }
      }).finally(function () { t.disabled = false; });
    } else if (t.id === 'engAiDigest') {
      t.disabled = true;
      post('engage_ai_digest', { week: ENG && ENG.digest_week }).then(function (r) {
        var d = r.data || {}, f = $('#engDgIntro');
        if (d.ok && f && !f.disabled) { f.value = d.intro; f.focus(); toast('Suggestion in the note. Edit it, then save.', true); } else toast(d.error || 'No suggestion.', false);
      }).finally(function () { t.disabled = false; });
    } else if (t.id === 'engMetaSend') {
      ask('Send all the WhatsApp templates to Meta for review?', 'Send all templates', 'Kapso submits each one. Ones already waiting or approved are skipped. Meta usually decides within a day.').then(function (ok) {
        if (!ok) return;
        /* A few at a time: a host stops a long request at about 30 seconds, so the server
           sends what fits and says how many are left, and this asks again for the rest. */
        var label = t.textContent, tried = [], tot = { sent: 0, skipped: 0, failed: 0 }, lastErr = '';
        t.disabled = true;
        (function round() {
          post('engage_meta_submit_all', { skip: tried }).then(function (r) {
            var d = r.data || {};
            if (Array.isArray(d.items)) engMetaShow(d.items);
            tot.sent += +d.sent || 0; tot.skipped += +d.skipped || 0; tot.failed += +d.failed || 0;
            if (d.error) lastErr = d.error;
            var more = Array.isArray(d.tried) && d.tried.length && (+d.left || 0) > 0;
            if (more) { tried = tried.concat(d.tried); t.textContent = 'Sending… ' + (tot.sent + tot.failed) + ' done, ' + d.left + ' to go'; round(); return; }
            t.textContent = label; t.disabled = false;
            if (!tot.sent && !tot.skipped && !tot.failed) { toast(lastErr || 'Nothing was sent.', false); return; }
            toast(tot.sent + ' sent for review' + (tot.skipped ? ', ' + tot.skipped + ' already with Meta' : '')
              + (tot.failed ? '. ' + tot.failed + ' not sent: the reason is next to each.' : '.'), !tot.failed);
          }, function () { t.textContent = label; t.disabled = false; toast('Network error — check the connection and try again.', false); });
        })();
      });
    } else if (t.id === 'engMetaCheck') {
      t.disabled = true;
      post('engage_meta_status', {}).then(function (r) {
        var d = r.data || {}; engMetaShow(d.items);
        toast(d.ok ? 'Meta’s decisions are up to date.' : (d.error || 'Could not reach Meta.'), !!d.ok);
      }).finally(function () { t.disabled = false; });
    }
  });
  document.addEventListener('submit', function (e) {
    var f = e.target;
    if (f.id === 'engBcForm') {
      e.preventDefault();
      post('engage_bcast_save', engBcBody()).then(function (r) {
        if (!r.data.ok) { toast(r.data.error || 'Not saved.', false); return; }
        toast('Saved. A second person approves it before it goes.', true); f.reset(); f.removeAttribute('data-edit'); $('#engBcOptions').innerHTML = ''; $('#engBcWhy').textContent = ''; loadEngMore();
      });
    } else if (f.id === 'engCpForm') {
      e.preventDefault();
      post('engage_camp_draft', { goal: engVal('engCpGoal'), list_id: +engVal('engCpList'), messages: +engVal('engCpN'), every_days: +engVal('engCpEvery'), starts_on: engVal('engCpDay'), send_at: engVal('engCpAt') || '10:00', timing: engVal('engCpTiming'), exit_on: engVal('engCpExit'),
        channels: [].slice.call(document.querySelectorAll('input[name=engCpCh]:checked')).map(function (c) { return c.value; }) }).then(function (r) {
        if (!r.data.ok) { toast(r.data.error || 'Not drafted.', false); return; }
        toast('Drafted: “' + r.data.campaign.name + '”, ' + r.data.campaign.messages.length + ' messages. A second person approves it before anything goes.', true); loadEngMore();
      });
    } else if (f.id === 'engAudForm') {
      e.preventDefault();
      var out = $('#engAudOut'), go = $('#engAudGo'); go.disabled = true; out.textContent = 'Working it out…';
      post('engage_list_ai', { words: engVal('engAudWords') }).then(function (r) {
        var d = r.data || {};
        if (!d.ok) { engAud = null; out.innerHTML = '<p class="muted tiny">' + escapeHtml(d.error || 'No list came of it.') + (d.cannot ? ' ' + escapeHtml(d.cannot) : '') + '</p>'; return; }
        engAud = d;
        var words = [], rr = d.rules || {};
        if (rr.centres) words.push('centres: ' + rr.centres.join(', ')); if (rr.engagement) words.push(rr.engagement.join(', ')); if (rr.who) words.push(rr.who);
        if (rr.joined_from || rr.joined_to) words.push('joined ' + (rr.joined_from || '…') + ' to ' + (rr.joined_to || '…'));
        words = words.concat(engRuleWords(rr));
        out.innerHTML = '<div class="inbox-row"><p><strong>' + escapeHtml(d.name) + '</strong>: ' + (d.count | 0) + ' members now</p>'
          + (d.explain ? '<p class="muted tiny">' + escapeHtml(d.explain) + '</p>' : '')
          + '<p class="muted tiny">Rules: ' + escapeHtml(words.join(' · ')) + '</p>'
          + ((d.sample || []).length ? '<p class="muted tiny">For example: ' + escapeHtml(d.sample.join(', ')) + (d.count > d.sample.length ? ', and others' : '') + '</p>' : '')
          + (d.cannot ? '<p class="muted tiny"><b>Not covered:</b> ' + escapeHtml(d.cannot) + '</p>' : '')
          + '<div class="eng-acts"><label class="fld"><span>List name</span><input id="engAudName" maxlength="80" value="' + escapeHtml(d.name) + '"></label>'
          + '<button type="button" class="btn btn-primary btn-sm" id="engAudSave">Save this list</button></div></div>';
      }).finally(function () { go.disabled = false; });
    } else if (f.id === 'engListForm') {
      e.preventDefault();
      post('engage_list_save', engListBody()).then(function (r) {
        if (!r.data.ok) { toast(r.data.error || 'Not saved.', false); return; }
        toast('List saved: ' + (r.data.count | 0) + ' members now.' + (r.data.unapproved ? ' ' + r.data.unapproved + ' approved message(s) to it went back for approval, because who they reach changed.' : ''), true); f.reset(); f.removeAttribute('data-edit'); loadEngMore();
      });
    }
  });
  document.addEventListener('reset', function (e) { if (e.target.id === 'engListForm' || e.target.id === 'engBcForm') e.target.removeAttribute('data-edit'); });
  document.addEventListener('click', function (e) {
    if (!e.target || e.target.id !== 'engAudSave' || !engAud) return;
    var b = e.target; b.disabled = true;
    post('engage_list_save', { id: 0, name: engVal('engAudName'), description: engAud.explain || '', rules: engAud.rules }).then(function (r) {
      if (!r.data.ok) { toast(r.data.error || 'Not saved.', false); return; }
      toast('List saved: ' + (r.data.count | 0) + ' members now.', true); engAud = null; $('#engAudOut').innerHTML = ''; $('#engAudForm').reset(); loadEngMore();
    }).finally(function () { b.disabled = false; });
  });


  /* ── Form protection (lib/FormGuard.php): block people, release or discard held submissions ── */
  var FG = null;
  function fgWhen(s) { try { return new Date(String(s).replace(' ', 'T') + 'Z').toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }); } catch (e) { return s; } }
  function loadFormGuard() {
    var box = $('#fgStats'); if (!box) return;
    api('fg_overview').then(function (r) {
      var d = r.data || {}; if (!d.ok) { box.innerHTML = emptyHtml('Could not load.', d.error || 'Try again in a moment.'); return; }
      FG = d;
      var b = $('#fgBadge'); if (b) b.textContent = (d.held || []).length ? String(d.held.length) : '';
      var forms = Object.keys(d.stats.by_form || {});
      box.innerHTML = (forms.length ? '<div class="sui-scroll"><table class="sui-table" aria-label="Form submissions in the last 7 days"><thead><tr><th scope="col">Form</th><th scope="col" class="num">Passed</th><th scope="col" class="num">Held</th><th scope="col" class="num">Blocked</th><th scope="col" class="num">Slowed</th></tr></thead><tbody>'
        + forms.map(function (f) { var x = d.stats.by_form[f]; return '<tr><td>' + escapeHtml(f) + '</td><td class="num">' + (x.pass | 0) + '</td><td class="num">' + (x.held | 0) + '</td><td class="num">' + (x.blocked | 0) + '</td><td class="num">' + (x.limited | 0) + '</td></tr>'; }).join('')
        + '</tbody></table></div>' : emptyHtml('No submissions in the last 7 days.', 'Counts appear here once people use the forms.'))
        + '<p class="muted tiny">Cloudflare Turnstile: ' + (d.turnstile ? 'on' : 'off (add the keys in System > Form protection)') + '. Your IP: ' + escapeHtml(d.my_ip || '') + '.</p>'
        + ((d.stats.top_ips || []).length ? '<p class="muted tiny">Most refused IPs (7 days): ' + d.stats.top_ips.map(function (t) { return escapeHtml(t.ip) + (t.country ? ' (' + escapeHtml(t.country) + ')' : '') + ' × ' + t.n + ' <button type="button" class="btn btn-outline btn-sm" data-fg-quick="ip" data-v="' + escapeHtml(t.ip) + '">Block IP</button>'; }).join(' · ') + '</p>' : '');
      $('#fgHeld').innerHTML = (d.held || []).length ? d.held.map(function (h) {
        return '<div class="inbox-row" data-fg-id="' + h.id + '"><p><strong>' + escapeHtml(h.form) + '</strong> · ' + escapeHtml(h.name || '') + ' ' + escapeHtml(h.email || '') + ' · ' + fgWhen(h.created_at) + '</p>'
          + '<p class="eng-text" style="font-size:15px">' + escapeHtml(h.summary || '') + '</p><div class="inbox-meta">Why: ' + escapeHtml(h.reasons || '') + ' · IP ' + escapeHtml(h.ip) + (h.country ? ' (' + escapeHtml(h.country) + ')' : '') + '</div>'
          + '<div class="eng-acts" style="margin-top:8px"><button type="button" class="btn btn-primary btn-sm" data-fg="release">Release to staff email</button><button type="button" class="btn btn-outline btn-sm" data-fg="discard">Discard submission</button>'
          + '<button type="button" class="btn btn-outline btn-sm" data-fg="discard-ip">Discard and block IP</button>' + (h.email ? '<button type="button" class="btn btn-outline btn-sm" data-fg="discard-email">Discard and block email</button>' : '') + '</div></div>';
      }).join('') : emptyHtml('Nothing held.', 'Doubtful submissions wait here instead of reaching your inbox.');
      $('#fgBlocks').innerHTML = (d.blocks || []).length ? '<div class="sui-scroll"><table class="sui-table" aria-label="Blocked senders"><thead><tr><th scope="col">What</th><th scope="col">Value</th><th scope="col">Why</th><th scope="col">Until</th><th scope="col" class="num">Caught</th><th scope="col"><span class="av-sr">Actions</span></th></tr></thead><tbody>'
        + d.blocks.map(function (k) { return '<tr data-fg-block="' + k.id + '"><td>' + escapeHtml(k.kind) + '</td><td><code>' + escapeHtml(k.value) + '</code></td><td>' + escapeHtml(k.note || '') + ' <span class="muted tiny">(' + escapeHtml(k.created_by) + ')</span></td><td>' + (k.expires_at ? fgWhen(k.expires_at) : 'No end') + '</td><td class="num">' + (k.hits | 0) + '</td><td><button type="button" class="btn btn-outline btn-sm" data-fg-un="1">Remove block</button></td></tr>'; }).join('')
        + '</tbody></table></div>' : emptyHtml('Nobody is blocked.', 'Add an IP, a range, an email, a domain, a phone, a name, a phrase or a country below.');
      $('#fgRecent').innerHTML = (d.recent || []).length ? '<div class="sui-scroll"><table class="sui-table" aria-label="Recent decisions"><thead><tr><th scope="col">When</th><th scope="col">Form</th><th scope="col">Result</th><th scope="col">Sender</th><th scope="col">IP</th><th scope="col">Why</th></tr></thead><tbody>'
        + d.recent.map(function (e) { return '<tr><td>' + fgWhen(e.created_at) + '</td><td>' + escapeHtml(e.form) + '</td><td>' + escapeHtml(e.verdict) + '</td><td>' + escapeHtml(e.email || e.name || '') + '</td><td>' + escapeHtml(e.ip) + (e.country ? ' ' + escapeHtml(e.country) : '') + '</td><td>' + escapeHtml(e.reasons || '') + '</td></tr>'; }).join('')
        + '</tbody></table></div>' : '';
    });
  }
  document.addEventListener('click', function (e) {
    var t = e.target; if (!t.closest) return;
    var q = t.closest('[data-fg-quick]');
    if (q) { ask('Block ' + q.getAttribute('data-v') + '?', 'Block IP', 'Every public form refuses it, silently, until you remove the block.').then(function (ok) { if (ok) post('fg_block', { kind: 'ip', value: q.getAttribute('data-v'), note: 'From the most refused list' }).then(function (r) { toast(r.data.ok ? 'Blocked.' : (r.data.error || 'Not blocked.'), !!r.data.ok); loadFormGuard(); }); }); return; }
    var un = t.closest('[data-fg-un]');
    if (un) { var bid = +un.closest('[data-fg-block]').getAttribute('data-fg-block'); ask('Remove this block?', 'Remove block', 'They can use the forms again.').then(function (ok) { if (ok) post('fg_unblock', { id: bid }).then(function (r) { toast(r.data.ok ? 'Block removed.' : (r.data.error || 'Not removed.'), !!r.data.ok); loadFormGuard(); }); }); return; }
    var a = t.closest('[data-fg]'); if (!a) return;
    var id = +a.closest('[data-fg-id]').getAttribute('data-fg-id'), act = a.getAttribute('data-fg');
    if (act === 'release') { post('fg_release', { id: id }).then(function (r) { toast(r.data.ok ? 'Released to ' + r.data.to + '.' : (r.data.error || 'Not released.'), !!r.data.ok); loadFormGuard(); }); return; }
    var blk = act === 'discard-ip' ? 'ip' : act === 'discard-email' ? 'email' : '';
    ask(blk ? 'Discard this and block the ' + (blk === 'ip' ? 'IP' : 'email') + '?' : 'Discard this submission?', blk ? 'Discard and block' : 'Discard submission', 'It is not sent to anyone.').then(function (ok) {
      if (ok) post('fg_discard', { id: id, block: blk }).then(function (r) { toast(r.data.ok ? (blk ? 'Discarded and blocked.' : 'Discarded.') : (r.data.error || 'Not done.'), !!r.data.ok); loadFormGuard(); });
    });
  });
  document.addEventListener('submit', function (e) {
    if (e.target.id !== 'fgAdd') return;
    e.preventDefault();
    post('fg_block', { kind: $('#fgKind').value, value: $('#fgValue').value.trim(), note: $('#fgNote').value, expires: $('#fgUntil').value }).then(function (r) {
      toast(r.data.ok ? 'Blocked on every public form.' : (r.data.error || 'Not blocked.'), !!r.data.ok);
      if (r.data.ok) { e.target.reset(); loadFormGuard(); }
    });
  });

  function loadFinance() {
    var box = $('#finItems'); box.innerHTML = '<p class="muted">Loading…</p>';
    api('fin_overview&status=' + encodeURIComponent($('#finStatus').value)).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">' + escapeHtml(d.error || 'Could not load.') + '</p>'; return; }
      finOutcomes = d.outcomes || {}; finEx = d.ngv_exports || {};
      var b = $('#finBadge'); if (b) { b.hidden = !d.open.count; b.textContent = d.open.count || ''; }
      $('#finSwept').textContent = (d.sweep_ready ? 'Paystack is checked once a day. Last check: ' + (d.swept || 'not yet') + '.' : 'Paystack is not set up here, so there is nothing to check against.')
        + ' Open: ' + d.open.count + ' (' + naira(d.open.amount_ngn) + ').';
      $('#finSweep').disabled = !d.sweep_ready;
      var opts = Object.keys(finOutcomes).map(function (k) { return '<option value="' + escapeHtml(k) + '">' + escapeHtml(finOutcomes[k]) + '</option>'; }).join('');
      box.innerHTML = (d.items || []).length ? d.items.map(function (it) {
        return '<div class="fin-item" data-fin="' + it.id + '"><div><b class="amt">' + naira(it.amount_ngn) + '</b> ' + escapeHtml(it.currency !== 'NGN' ? it.currency : '') + ' · <code>' + escapeHtml(it.reference) + '</code> · ' + escapeHtml(it.kind) + (it.email ? ' · ' + escapeHtml(it.email) : '')
          + ' <span class="muted tiny">' + escapeHtml(it.source === 'sweep' ? 'found by the Paystack check' : 'from the webhook') + ', ' + escapeHtml(it.created_at) + (it.seen > 1 ? ', delivered ' + it.seen + ' times' : '') + '</span></div>'
          + '<div>' + escapeHtml(it.reason) + '</div>'
          + (it.status === 'open'
            ? '<form data-fin-resolve="' + it.id + '"><select aria-label="What happened" required><option value="">What happened…</option>' + opts + '</select><input type="text" aria-label="Reason" placeholder="What was done, and where (at least 10 characters)" minlength="10" required><button class="btn btn-primary btn-sm" type="submit">Resolve</button></form>'
            : '<div class="muted tiny">Resolved: ' + escapeHtml(finOutcomes[it.outcome] || it.outcome) + ' — ' + escapeHtml(it.note) + ' (' + escapeHtml(it.resolved_by) + ', ' + escapeHtml(it.resolved_at) + ')</div>')
          + '</div>';
      }).join('') : '<p class="muted">' + ($('#finStatus').value === 'open' ? 'Nothing waiting: every charge was applied or explained.' : 'None.') + '</p>';
      $('#finPacks').innerHTML = (d.packs || []).length ? '<div class="sui-scroll"><table class="fin-packs sui-table" aria-label="Finance and board packs"><thead><tr><th scope="col">Pack</th><th scope="col">Period</th><th scope="col">Made</th><th scope="col"><span class="sr-only">Download</span></th></tr></thead><tbody>' + d.packs.map(function (p) {
        var q = '&kind=' + encodeURIComponent(p.kind) + '&period=' + encodeURIComponent(p.period);
        return '<tr><td>' + escapeHtml(p.label) + '</td><td>' + escapeHtml(p.period) + '</td><td>' + escapeHtml(p.made_at) + ' · ' + escapeHtml(p.made_by) + (p.versions > 1 ? ' · remade ' + (p.versions - 1) + '×' : '') + '</td>'
          + '<td><a class="btn btn-outline btn-sm" target="_blank" rel="noopener" href="' + API + '?action=fin_pack&format=html' + q + '">Open</a> <a class="btn btn-outline btn-sm" href="' + API + '?action=fin_pack&format=csv' + q + '">CSV</a></td></tr>';
      }).join('') + '</tbody></table></div>' : emptyHtml('No packs yet.', 'The first is made after the current month ends, or make one now.');
      if (!$('#finPeriod').value) $('#finPeriod').value = (d.last || {})[$('#finKind').value] || '';
      finExportLinks(finEx);
    });
  }
  (function wireFinance() {
    if (!$('#financeView')) return;
    $('#finRefresh').addEventListener('click', loadFinance);
    $('#finStatus').addEventListener('change', loadFinance);
    $('#finExFrom').addEventListener('change', function () { finExportLinks(finEx); });
    $('#finExTo').addEventListener('change', function () { finExportLinks(finEx); });
    $('#finKind').addEventListener('change', function () { $('#finPeriod').value = ''; loadFinance(); });
    $('#finSweep').addEventListener('click', function () {
      var b = this; b.disabled = true;
      post('fin_sweep', {}).then(function (r) { var d = r.data || {}; toast(d.ok ? 'Checked ' + d.checked + ' charges; ' + d.new + ' not known here.' : (d.error || 'The check failed.')); b.disabled = false; loadFinance(); });
    });
    $('#finMake').addEventListener('submit', function (e) {
      e.preventDefault();
      post('fin_pack_make', { kind: $('#finKind').value, period: $('#finPeriod').value.trim() }).then(function (r) { var d = r.data || {}; toast(d.ok ? (d.remade ? 'Remade.' : 'Made.') : (d.error || 'Could not make it.')); if (d.ok) loadFinance(); });
    });
    $('#finItems').addEventListener('submit', function (e) {
      var f = e.target.closest('[data-fin-resolve]'); if (!f) return;
      e.preventDefault();
      post('fin_resolve', { id: +f.getAttribute('data-fin-resolve'), outcome: f.querySelector('select').value, note: f.querySelector('input').value }).then(function (r) {
        var d = r.data || {}; toast(d.ok ? 'Resolved.' : (d.error || 'Could not resolve.')); if (d.ok) loadFinance();
      });
    });
  })();

  /* ---- Activity (per-area audit trail + undo) ---- */
  var actArea = '';
  /* The search (audit L4): who, on what, words, from–to; the export takes the same filter. */
  function actQuery() {
    var q = [], f = { actor: ($('#actWho') || {}).value, target: ($('#actTarget') || {}).value, q: ($('#actQ') || {}).value, from: ($('#actFrom') || {}).value, to: ($('#actTo') || {}).value, area: actArea };
    Object.keys(f).forEach(function (k) { if (f[k]) q.push(k + '=' + encodeURIComponent(f[k])); });
    return q.join('&');
  }
  function actDiff(d) {
    var keys = Object.keys(d || {}); if (!keys.length) return '';
    var show = function (v) { return v === null || v === undefined || v === '' ? '—' : String(v); };
    return '<ul class="act-diff">' + keys.map(function (k) { return '<li>' + escapeHtml(k) + ': <b>' + escapeHtml(show(d[k].from)) + '</b> → <b>' + escapeHtml(show(d[k].to)) + '</b></li>'; }).join('') + '</ul>';
  }
  function loadActivity() {
    var list = $('#actList'); if (list) list.innerHTML = '<p class="muted">Loading…</p>';
    var qs = actQuery();
    var ex = $('#actExport'); if (ex) { ex.setAttribute('href', API + '?action=audit_export' + (qs ? '&' + qs : '')); ex.hidden = !(currentRole === 'superadmin' || currentRole === 'auditor'); }
    api('audit_search' + (qs ? '&' + qs : '') + '&limit=150').then(function (r) {
      var d = r.data || {}, areas = d.areas || [], entries = d.rows || [];
      if ($('#actTotal')) $('#actTotal').textContent = d.ok ? (d.total > entries.length ? 'Showing the latest ' + entries.length + ' of ' + d.total + '. Narrow the search, or export.' : d.total + ' row' + (d.total === 1 ? '' : 's') + '.') : (d.error || 'Could not search.');
      var chips = $('#actAreas');
      if (chips) chips.innerHTML = ['<button class="act-chip' + (actArea === '' ? ' active' : '') + '" data-area="">All</button>']
        .concat(areas.map(function (a) { return '<button class="act-chip' + (actArea === a ? ' active' : '') + '" data-area="' + escapeHtml(a) + '">' + escapeHtml(a) + '</button>'; })).join('');
      if (!list) return;
      list.innerHTML = entries.length ? entries.map(function (en) {
        return '<div class="act-row"><div class="act-main"><span class="act-area">' + escapeHtml(en.area) + '</span>'
          + '<span class="act-action">' + escapeHtml(en.action.replace(/_/g, ' ')) + '</span>'
          + (en.target ? ' <span class="muted">#' + escapeHtml(en.target) + '</span>' : '')
          + '<div class="act-detail">' + escapeHtml(en.detail) + (en.undone ? ' <span class="badge draft">undone</span>' : '') + actDiff(en.diff) + '</div>'
          + '<div class="act-when">' + escapeHtml(en.created_at) + ' · ' + escapeHtml(en.actor) + '</div></div>'
          + '<div class="act-acts">' + (en.can_undo ? '<button class="btn btn-outline btn-sm" data-undo="' + en.id + '">' + escapeHtml(en.undo_label || 'Undo') + '</button>' : '') + '</div></div>';
      }).join('') : emptyHtml('No activity recorded yet.');
    });
  }
  (function wireActivity() {
    var view = $('#activityView'); if (!view) return;
    $('#actRefresh').addEventListener('click', loadActivity);
    $('#actSearch').addEventListener('submit', function (e) { e.preventDefault(); loadActivity(); });
    $('#actClear').addEventListener('click', function () { setTimeout(loadActivity, 0); });
    $('#actVerify').addEventListener('click', function () {
      var out = $('#actVerifyOut'); out.hidden = false; out.className = 'act-verify'; out.textContent = 'Checking every row…';
      api('audit_verify').then(function (r) {
        var d = r.data || {};
        out.className = 'act-verify ' + (d.ok ? 'is-ok' : 'is-bad');
        out.textContent = d.ok ? 'Intact: ' + Number(d.checked).toLocaleString('en-NG') + ' rows checked, none changed or deleted.' + (d.unsealed ? ' ' + d.unsealed + ' newest not yet chained.' : '')
                               : (d.reason || d.error || 'The check could not run.');
      });
    });
    $('#actAreas').addEventListener('click', function (e) { var c = e.target.closest('.act-chip'); if (!c) return; actArea = c.getAttribute('data-area'); loadActivity(); });
    $('#actList').addEventListener('click', function (e) {
      var u = e.target.closest('[data-undo]'); if (!u) return;
      ask('Undo this action?', 'Undo action').then(function (ok) {
        if (!ok) return;
        u.disabled = true;
        post('activity_undo', { id: parseInt(u.getAttribute('data-undo'), 10) }).then(function (r) {
          if (r.data && r.data.ok) { toast('Reverted.'); loadActivity(); } else { toast((r.data && r.data.error) || 'Could not undo.', false); u.disabled = false; }
        });
      });
    });
  })();

  /* ---- Team & roles (superadmin) ---- */
  /* ── Access review and cover while away (audit L6, lib/AccessReview.php) ── */
  function loadAccessReview() {
    var tb = $('#arRows'); if (!tb) return;
    api('access_review').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { tb.innerHTML = '<tr><td colspan="5" class="muted">' + escapeHtml(d.error || 'Could not load.') + '</td></tr>'; return; }
      $('#arQuarter').textContent = '· ' + d.quarter; $('#arDormant').textContent = d.dormant_days; $('#arMfa').textContent = d.mfa_days;
      tb.innerHTML = (d.rows || []).map(function (a) {
        var flags = [];
        if (a.orphan) flags.push('cannot sign in');
        if (a.dormant) flags.push('idle');
        if (a.mfa_stale) flags.push(a.mfa_enrolled ? 'no factor' : 'no factor set up');
        if (!a.valid) flags.push('off-domain');
        var fl = flags.length ? flags.map(function (f) { return '<span class="ar-flag">' + escapeHtml(f) + '</span>'; }).join('') : '<span class="ar-flag ok">fine</span>';
        if (a.away) fl += ' <span class="muted tiny">away until ' + escapeHtml(a.away.to) + ', ' + escapeHtml(a.away.delegate) + ' covers</span>';
        var att = a.attested
          ? escapeHtml(a.attested.decision === 'keep' ? 'Kept' : 'Removed') + ' <span class="muted tiny">by ' + escapeHtml(a.attested.by) + ', ' + escapeHtml(a.attested.at) + (a.attested.note ? ' — ' + escapeHtml(a.attested.note) : '') + '</span>'
          : '<form class="ar-attest" data-ar="' + escapeHtml(a.email) + '"><input type="text" aria-label="Note for ' + escapeHtml(a.email) + '" placeholder="Note (needed to remove)" maxlength="500"><button class="btn btn-primary btn-sm" type="submit" value="keep">Keep</button><button class="btn btn-outline btn-sm" type="submit" value="remove">Remove</button></form>';
        return '<tr><td>' + escapeHtml(a.email) + '</td><td>' + escapeHtml(a.role) + (a.caps ? ' <span class="muted tiny">' + escapeHtml(a.caps) + '</span>' : '') + '</td><td>' + (a.last_used ? escapeHtml(a.last_used) + ' <span class="muted tiny">(' + a.days_idle + ' days)</span>' : '<span class="muted">never</span>') + '</td><td>' + fl + '</td><td>' + att + '</td></tr>';
      }).join('') || '<tr><td colspan="5" class="muted">Nobody on the team.</td></tr>';
    });
  }
  document.addEventListener('submit', function (e) {
    var f = e.target.closest && e.target.closest('form[data-ar]'); if (!f) return;
    e.preventDefault();
    var dec = (e.submitter && e.submitter.value) || 'keep', em = f.getAttribute('data-ar');
    (dec === 'remove' ? ask('Remove ' + em + ' from the team?', 'Remove from team', 'They lose Studio access now.') : Promise.resolve(true)).then(function (ok) {
      if (!ok) return;
      Array.prototype.forEach.call(f.querySelectorAll('button'), function (b) { b.disabled = true; });
      post('access_attest', { email: em, decision: dec, note: f.querySelector('input').value }).then(function (r) {
        var d = r.data || {};
        $('#arMsg').textContent = d.ok ? (dec === 'keep' ? 'Confirmed ' + em + ' for this quarter.' : 'Removed ' + em + '.') : (d.held ? 'Held for a second Super Admin to approve.' : (d.error || 'Could not save.'));
        if (d.ok) { loadAccessReview(); if (dec === 'remove') loadAdmins(); } else Array.prototype.forEach.call(f.querySelectorAll('button'), function (b) { b.disabled = false; });
      });
    });
  });
  function loadAway() {
    var list = $('#awList'); if (!list) return;
    api('away_list').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { list.innerHTML = '<li class="muted">' + escapeHtml(d.error || 'Could not load.') + '</li>'; return; }
      var opts = (d.team || []).map(function (e) { return '<option value="' + escapeHtml(e) + '"' + (e === d.me ? ' selected' : '') + '>' + escapeHtml(e) + '</option>'; }).join('');
      $('#awWho').innerHTML = opts; $('#awCover').innerHTML = '<option value="">Choose…</option>' + (d.team || []).filter(function (e) { return e !== d.me; }).map(function (e) { return '<option value="' + escapeHtml(e) + '">' + escapeHtml(e) + '</option>'; }).join('');
      list.innerHTML = (d.away || []).map(function (a) {
        return '<li><span><b>' + escapeHtml(a.email) + '</b> away ' + escapeHtml(a.from_day) + ' to ' + escapeHtml(a.to_day) + '; <b>' + escapeHtml(a.delegate) + '</b> covers' + (a.note ? ' <span class="muted tiny">— ' + escapeHtml(a.note) + '</span>' : '') + '</span><button class="btn btn-outline btn-sm" type="button" data-away-end="' + a.id + '">End now</button></li>';
      }).join('') || '<li class="muted">Nobody is away.</li>';
    });
  }
  document.addEventListener('submit', function (e) {
    if (!e.target || e.target.id !== 'awForm') return;
    e.preventDefault();
    post('away_set', { email: $('#awWho').value, delegate: $('#awCover').value, from: $('#awFrom').value, to: $('#awTo').value, note: $('#awNote').value }).then(function (r) {
      var d = r.data || {};
      $('#awMsg').textContent = d.ok ? 'Cover set.' : (d.error || 'Could not save.');
      if (d.ok) { $('#awForm').reset(); loadAway(); loadAccessReview(); }
    });
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-away-end]'); if (!b) return;
    b.disabled = true;
    post('away_end', { id: +b.getAttribute('data-away-end') }).then(function (r) {
      var d = r.data || {};
      $('#awMsg').textContent = d.ok ? 'Ended.' : (d.error || 'Could not end it.');
      if (d.ok) { loadAway(); loadAccessReview(); } else b.disabled = false;
    });
  });
  function loadAdmins() {
    var box = $('#adList'); if (box) box.innerHTML = '<p class="muted">Loading…</p>';
    api('admins_list').then(function (r) {
      var d = r.data || {};
      var rows = d.admins || [];
      var superEmail = (d.default_superadmin || '').toLowerCase();
      renderSuperCard(superEmail, !!d.has_initial_password);
      if (!box) return;
      box.innerHTML = rows.length ? rows.map(function (a) {
        var isDefault = superEmail && (a.email || '').toLowerCase() === superEmail;
        var tag = isDefault ? ' <span class="badge" style="background:#f3b41622;color:#8a6400">default</span>' : '';
        // The default super admin can't be revoked from here — it re-provisions
        // on next sign-in anyway; revoking would only confuse.
        var act = isDefault
          ? '<span class="muted tiny">default super admin</span>'
          : '<button class="btn btn-outline btn-sm" data-admin-remove="' + escapeHtml(a.email) + '">Revoke</button>';
        /* Only organisation addresses are admins. An off-domain row grants nothing; it is shown so it can be revoked. */
        if (a.valid === false) tag += ' <span class="badge draft" title="Only @afrovanguard.org.ng addresses can be admins">not an organisation address — grants nothing</span>';
        /* The second factor (lib/AdminMfa). Resetting one is how a lost phone
           is recovered, and never your own: another Super Admin does it. */
        var mine = (d.me_email || '').toLowerCase() === (a.email || '').toLowerCase();
        tag += a.mfa
          ? ' <span class="badge published" title="They sign in with a code as well as a password">2-step on</span>'
          : ' <span class="badge draft" title="They set one up the next time they open the Studio">2-step not set up</span>';
        if (a.mfa) {
          act += mine
            ? ' <span class="muted tiny" title="Resetting your own would make the second step optional">another Super Admin resets yours</span>'
            : ' <button class="btn btn-outline btn-sm" data-mfa-reset="' + escapeHtml(a.email) + '">Reset 2-step</button>';
        }
        /* Trusts are granted to a person, not carried by a role (AdminRoles::CAPS):
           money, and the four NGV desks. An auditor holds none; a Super Admin all. */
        var held = String(a.caps || '').split(',');
        if (a.role === 'superadmin') tag += ' <span class="badge published" title="A Super Admin holds every trust and works across every centre">every trust</span>';
        else if (a.role === 'auditor') tag += ' <span class="badge draft" title="Sees what an admin sees; changes nothing">read-only</span>';
        else if (a.valid !== false) {
          act = Object.keys(CAP_LABELS).map(function (k) {
            return '<label class="mt-cap"><input type="checkbox" data-admin-cap="' + k + '" data-email="' + escapeHtml(a.email) + '"' + (held.indexOf(k) >= 0 ? ' checked' : '') + '> ' + CAP_LABELS[k] + '</label>';
          }).join(' ') + ' <label class="mt-cap" title="NGV money acts only for participants at these centres. Empty: every centre.">Centres <input type="text" size="14" data-admin-centres="' + escapeHtml(a.email) + '" value="' + escapeHtml(a.centres || '') + '" placeholder="every centre"></label> ' + act;
        }
        return '<div class="mt-row"><div class="mt-row-main"><div class="mt-pair"><b>' + escapeHtml(a.email) + '</b> <span class="badge ' + (a.valid === false ? 'draft' : 'published') + '" style="text-transform:capitalize">' + escapeHtml(a.role) + '</span>' + tag + '</div>'
          + '<div class="mt-meta">added ' + escapeHtml(a.created_at || '') + (a.added_by ? ' · by ' + escapeHtml(a.added_by) : '') + '</div></div>'
          + '<div class="mt-acts">' + act + '</div></div>';
      }).join('') : '<p class="muted">Only the break-glass token (Super Admin) has access right now. Grant a member access above.</p>';
    });
  }

  // The always-present default super admin, with a one-time reveal of the
  // auto-generated password (only shown when one is pending).
  function renderSuperCard(email, hasPw) {
    var card = $('#adSuperCard'); if (!card) return;
    if (!email) { card.style.display = 'none'; return; }
    card.style.display = '';
    card.innerHTML =
      '<h3>Default Super Admin</h3>'
      + '<p class="muted" style="margin-top:-4px">A single account is auto-provisioned so the Studio always has a way in. It has full access to every admin, manager and member.</p>'
      + '<div class="mt-pair" style="margin:8px 0"><b>' + escapeHtml(email) + '</b> <span class="badge published">superadmin</span></div>'
      + (hasPw
          ? '<p class="muted tiny" style="margin:0 0 8px">A one-time password was generated for this account. Reveal it once, save it somewhere safe, then change it.</p>'
            + '<button class="btn btn-primary btn-sm" id="adReveal" type="button">Reveal one-time password</button>'
            + '<p class="mono" id="adRevealOut" style="margin-top:10px;display:none;user-select:all;background:var(--panel,#f6f7f9);padding:10px 12px;border-radius:8px"></p>'
          : '<p class="muted tiny" style="margin:0">Signs in with its configured password (or with Google, if your org uses Google sign-in). Reset the password anytime from the member’s email above.</p>');
    var btn = $('#adReveal');
    if (btn) btn.addEventListener('click', function () {
      btn.disabled = true;
      post('superadmin_reveal', {}).then(function (r) {
        var out = $('#adRevealOut'); var dd = r.data || {};
        if (dd.password) {
          out.style.display = ''; out.textContent = dd.email + '  ·  ' + dd.password;
          btn.textContent = 'Revealed — copy it now'; toast('Copied to the field below. Save it, then change it.');
        } else { toast('No pending password (an explicit password is configured).'); btn.disabled = false; }
      });
    });
  }
  (function wireAdmins() {
    var view = $('#adminsView'); if (!view) return;
    $('#adAdd').addEventListener('click', function () {
      var email = $('#adEmail').value.trim(), role = $('#adRole').value, msg = $('#adMsg'), btn = this;
      if (!email) { msg.textContent = 'Enter an email.'; msg.style.color = 'var(--st-err)'; return; }
      btn.disabled = true;
      post('admin_add', { email: email, role: role }).then(function (r) {
        var d = r.data || {}; msg.style.color = d.ok ? 'var(--st-ok)' : 'var(--st-err)';
        msg.textContent = d.ok ? ('Granted ' + role + ' access to ' + email + '.') : (d.error || 'Could not grant access.');
        if (d.ok) { $('#adEmail').value = ''; loadAdmins(); }
      }).finally(function () { btn.disabled = false; });
    });
    /* Trusts: granted or withdrawn at once, by a Super Admin, and logged. The
       whole set for that person is sent, so ticking one never clears another. */
    $('#adList').addEventListener('change', function (e) {
      var z = e.target.closest('[data-admin-centres]');
      if (z) {
        var ze = z.getAttribute('data-admin-centres');
        z.disabled = true;
        post('admin_centres_save', { email: ze, centres: z.value.split(',').map(function (x) { return x.trim(); }).filter(Boolean) }).then(function (r) {
          var x = r.data || {}; toast(x.ok ? (x.centres && x.centres.length ? 'NGV money confined to ' + x.centres.join(', ') + '.' : 'Every centre.') : (x.error || 'Not saved.'));
        }).catch(function () { toast('The Studio could not be reached. Nothing changed.'); }).finally(function () { z.disabled = false; });
        return;
      }
      var c = e.target.closest('[data-admin-cap]'); if (!c) return;
      var em = c.getAttribute('data-email'), give = c.checked, name = CAP_LABELS[c.getAttribute('data-admin-cap')] || 'this';
      ask((give ? 'Give ' : 'Withdraw ') + em + (give ? ' the ' + name + ' trust?' : '’s ' + name + ' trust?'), give ? 'Give trust' : 'Withdraw trust').then(function (ok) {
        if (!ok) { c.checked = !give; return; }
        var all = Array.prototype.slice.call($('#adList').querySelectorAll('[data-admin-cap]')).filter(function (x) { return x.getAttribute('data-email') === em && x.checked; })
          .map(function (x) { return x.getAttribute('data-admin-cap'); });
        c.disabled = true;
        post('admin_caps_save', { email: em, caps: all }).then(function (r) {
          var x = r.data || {};
          if (!x.ok) { c.checked = !give; toast(x.error || 'Not saved.', false); return; }
          toast(name + (give ? ' trust given.' : ' trust withdrawn.'));
        }).catch(function () { c.checked = !give; toast('The Studio could not be reached. Nothing changed.', false); })
          .finally(function () { c.disabled = false; });
      });
    });
    $('#adList').addEventListener('click', function (e) {
      var b = e.target.closest('[data-admin-remove]');
      if (b) {
        var em = b.getAttribute('data-admin-remove');
        ask('Revoke Studio access for ' + em + '?', 'Revoke access').then(function (ok) {
          if (!ok) return;
          b.disabled = true;
          post('admin_remove', { email: em }).then(function (r) { if (r.data && r.data.ok) { toast('Access revoked.'); loadAdmins(); } else { toast((r.data && r.data.error) || 'Could not revoke.', false); b.disabled = false; } });
        });
        return;
      }
      var m = e.target.closest('[data-mfa-reset]'); if (!m) return;
      var who = m.getAttribute('data-mfa-reset');
      ask('Clear the second step for ' + who + '?', 'Clear second step', 'They will set up a new one — and new backup codes — the next time they open the Studio. Do this only when you know it is them asking.').then(function (ok) {
        if (!ok) return;
        m.disabled = true;
        post('mfa_reset', { email: who }).then(function (r) {
          if (r.data && r.data.ok) { toast('Cleared. They set up a new second step at their next sign-in.'); loadAdmins(); }
          else { toast((r.data && r.data.error) || 'Could not reset it.', false); m.disabled = false; }
        });
      });
    });
  })();

  /* ============================================================
     Rules & AI — Afrovanguard's constitution as editable data.

     Three panes over three endpoints: the rules registry (typed, validated
     server-side), the knowledge base fed to the assistants, and the prompt
     templates. Every value shows where it came from — default, config/env or
     set here — because "why is this rule behaving like that" is the question
     this screen exists to answer.
     ============================================================ */
  var rulesState = { groups: {}, dirty: {} };

  document.querySelectorAll('.rt-tab').forEach(function (t) {
    t.addEventListener('click', function () {
      var which = t.getAttribute('data-rt');
      document.querySelectorAll('.rt-tab').forEach(function (x) { x.classList.toggle('active', x === t); });
      $('#rtSetup').hidden = which !== 'setup';
      $('#rtRules').hidden = which !== 'rules';
      $('#rtKb').hidden = which !== 'kb';
      $('#rtPrompts').hidden = which !== 'prompts';
      $('#rtLab').hidden = which !== 'lab';
      $('#rtChat').hidden = which !== 'chat';
      $('#rtProps').hidden = which !== 'props';
      if (which === 'setup') loadSetup();
      if (which === 'kb') loadKb();
      if (which === 'prompts') loadPrompts();
      if (which === 'lab') loadAiStatus();
      if (which === 'chat') loadAiStatus();
      if (which === 'props') loadProposals();
    });
  });

  /* ============================================================
     Setup — connecting the AI without editing a file on the server.

     A stored key is never sent back here, so the field for one is always empty
     with the masked tail shown beside it. Typing replaces it; leaving it blank
     leaves it alone; the Clear button removes it.
     ============================================================ */
  var setupDirty = {};

  function loadSetup() {
    var host = $('#setupGroups'); if (!host) return;
    host.innerHTML = '<p class="muted">Loading…</p>';
    setupDirty = {}; setupCount();
    api('setup_get').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { host.innerHTML = '<p class="muted">Could not load the setup.</p>'; return; }
      renderSetup(d);
    });
  }

  function renderSetup(d) {
    var warn = $('#setupCrypto');
    var c = d.crypto || {};
    if (warn) {
      /* Three different things, and they were one blank space before.
         A key that is STORED and cannot be decrypted looked exactly
         like no key at all on every screen, so the site told somebody
         to add what they had already added. */
      var unread = d.unreadable || [];
      var html = '';
      if (!c.ok) {
        html = '<strong>Keys cannot be stored yet</strong><p>' + escapeHtml(c.reason) + '</p>';
      } else if (unread.length) {
        html = '<strong>' + unread.length + ' stored key' + (unread.length === 1 ? '' : 's')
          + ' cannot be read back</strong><p>Something here was saved under a different APP_KEY — '
          + 'the site was re-keyed, moved, or restored. Paste '
          + (unread.length === 1 ? 'it' : 'them') + ' again below and saving will re-encrypt '
          + 'under the key in force now: ' + escapeHtml(unread.join(', ')) + '.</p>';
      } else if (c.weak) {
        html = '<strong>No APP_KEY is set</strong><p>' + escapeHtml(c.weak_reason || '') + '</p>';
      }
      warn.hidden = html === '';
      warn.innerHTML = html;
    }

    var tests = $('#setupTests');
    if (tests) {
      /* Every test can be pressed. One that is not set up answers with WHY
         (the server's own reason), instead of a disabled button whose press
         did nothing and whose reason lived in a tooltip. */
      tests.innerHTML = (d.testable || []).map(function (t) {
        return '<button type="button" class="btn btn-outline btn-sm setup-test" data-what="' + escapeHtml(t.key) + '">Test ' + escapeHtml(t.label) + '</button>'
          + '<span class="setup-test-out' + (t.ready ? (t.last ? (t.last.ok ? ' is-ok' : ' is-bad') : '') : ' is-bad') + '" id="stout_' + escapeHtml(t.key) + '">'
          + (t.ready ? (t.last ? (t.last.ok ? '✓ ' : '✗ ') + 'Last test ' + escapeHtml(t.last.at) + (t.last.ok ? '' : ': ' + escapeHtml(t.last.detail)) : 'Not tested yet.') : '✗ ' + escapeHtml(t.why || 'Not set up yet.')) + '</span>';
      }).join('');
    }

    var host = $('#setupGroups'); if (!host) return;
    /* One place to start (ADR 0110): find a setting by name, see each section's state, and reach
       the settings that live on their own screens. */
    var gs = d.groups || [];
    var index = gs.map(function (g, i) {
      var set = g.fields.filter(function (f) { return f.is_set; }).length;
      var bad = g.fields.some(function (f) { return f.unreadable; });
      return '<a href="#setup-g' + i + '" class="setup-idx' + (bad ? ' is-bad' : '') + '">' + escapeHtml(g.group) + ' <span class="muted tiny">' + set + ' of ' + g.fields.length + ' set</span></a>';
    }).join('');
    var elsewhere = SETTINGS_ELSEWHERE.filter(function (x) { return roleAllows(x.id); }).map(function (x) {
      return '<a href="#' + x.id + (x.sub ? '/' + x.sub : '') + '" class="setup-go" data-go="' + x.id + '" data-sub="' + (x.sub || '') + '">' + escapeHtml(x.label) + '</a> <span class="muted tiny">' + escapeHtml(x.what) + '</span>';
    });
    /* What needs attention comes first, above the Test buttons (ADR 0112). */
    var hp0 = $('#setupHealth'), tb0 = $('#setupTests');
    if (hp0) hp0.outerHTML = setupHealthHtml(d.health || []);
    else if (tb0) tb0.insertAdjacentHTML('beforebegin', setupHealthHtml(d.health || []));
    host.innerHTML = '<div class="setup-tools"><input type="search" id="setupFind" placeholder="Find a setting: key, name or words in its help" aria-label="Find a setting" /></div>'
      + '<nav class="setup-index" aria-label="Setup sections">' + index + '</nav>'
      + (elsewhere.length ? '<details class="setup-elsewhere"><summary>Settings on other screens</summary><ul><li>' + elsewhere.join('</li><li>') + '</li></ul></details>' : '')
      + gs.map(function (g, i) {
        return '<section class="setup-group" id="setup-g' + i + '"><h3>' + escapeHtml(g.group) + '</h3>'
          + g.fields.map(setupField).join('') + '</section>';
      }).join('');
  }

  /* What needs attention, worst first, each a link to the field that fixes it (ADR 0112). */
  function setupHealthHtml(h) {
    if (!h.length) return '<div class="setup-health is-ok" id="setupHealth"><strong>Nothing needs attention.</strong> Every feature that is switched on has what it needs, and no connection failed its last test.</div>';
    return '<div class="setup-health" id="setupHealth" role="status"><strong>' + h.length + ' thing' + (h.length === 1 ? '' : 's') + ' need' + (h.length === 1 ? 's' : '') + ' attention</strong><ul>'
      + h.map(function (x) {
        return '<li class="' + (x.level === 'problem' ? 'is-bad' : 'is-warn') + '">' + escapeHtml(x.text)
          + (x.key ? ' <a href="#" class="setup-jump" data-key="' + escapeHtml(x.key) + '">Go to the setting</a>' : '')
          + (x.test ? ' <a href="#" class="setup-jump" data-test="' + escapeHtml(x.test) + '">Test it again</a>' : '') + '</li>';
      }).join('') + '</ul></div>';
  }
  /* Saving redraws the screen. A field the server refused kept nothing: what had been typed was
     gone along with the reason. Put both back, and keep them unsaved (ADR 0112). */
  function setupKeep(vals, errs) {
    Object.keys(vals || {}).forEach(function (k) {
      var el = document.querySelector('#setupGroups [data-skey="' + k.replace(/"/g, '') + '"]:not(.setup-clear)'); if (!el) return;
      el.value = vals[k]; setupDirty[k] = vals[k];
      if (errs && errs[k]) {
        var row = el.closest('.setup-field'), p = document.createElement('p');
        p.className = 'setup-bad'; p.setAttribute('role', 'alert'); p.textContent = 'Not saved: ' + errs[k];
        row && row.appendChild(p);
      }
    });
    setupCount();
  }
  /* The Save button says how many changes wait, and leaving the page with any asks first. */
  function setupCount() {
    var n = Object.keys(setupDirty).length, b = $('#setupSave');
    if (b) b.textContent = n ? 'Save ' + n + ' change' + (n === 1 ? '' : 's') : 'Save setup';
  }
  window.addEventListener('beforeunload', function (e) {
    if (Object.keys(setupDirty).length && $('#setupGroups') && $('#setupGroups').offsetParent !== null) { e.preventDefault(); e.returnValue = ''; }
  });

  /* The attention list's links: to the field that fixes it, or the test to run again. */
  document.addEventListener('click', function (e) {
    var jump = e.target.closest('#setupHealth .setup-jump'); if (!jump) return;
    e.preventDefault();
    if (jump.getAttribute('data-test')) { var tb = document.querySelector('.setup-test[data-what="' + jump.getAttribute('data-test') + '"]'); if (tb) { tb.scrollIntoView({ block: 'center' }); tb.click(); } return; }
    var fld = document.getElementById('set_' + jump.getAttribute('data-key'));
    if (fld) { var f0 = $('#setupFind'); if (f0 && f0.value) { f0.value = ''; f0.dispatchEvent(new Event('input', { bubbles: true })); } fld.scrollIntoView({ behavior: 'smooth', block: 'center' }); fld.focus({ preventScroll: true }); }
  });
  /* The settings kept on their own screens, so Setup can point to every one (ADR 0110). */
  var SETTINGS_ELSEWHERE = [
    { id: 'rules', label: 'Rules', what: 'thresholds and switches: AI on or off, attendance, quests, mentorship, tasks' },
    { id: 'signin', label: 'Sign-in', what: 'who may sign in and how, passwords and codes' },
    { id: 'admins', label: 'Team & roles', what: 'who can do what in the Studio' },
    { id: 'members', sub: 'dues', label: 'Dues and academy membership', what: 'amounts, grace and reminders' },
    { id: 'attendance', sub: 'settings', label: 'Gate attendance settings', what: 'opening times, late marks, the gate' },
    { id: 'formguard', label: 'Form protection', what: 'spam rules and blocked senders' },
    { id: 'webhooks', label: 'Webhooks & integrations', what: 'what the site tells other systems' },
    { id: 'site', label: 'Site', what: 'site-wide text, links and contact details' },
    { id: 'design', label: 'Design', what: 'colours, type and the look of the site' },
    { id: 'system', label: 'System', what: 'health checks, cron and mail tests' },
    { id: 'database', label: 'Database', what: 'which database the site uses, backups' }
  ];
  $('#setupGroups') && $('#setupGroups').addEventListener('click', function (e) {
    var idx = e.target.closest('.setup-idx');
    if (idx) { e.preventDefault(); var t = document.getElementById(idx.getAttribute('href').slice(1)); if (t) t.scrollIntoView({ behavior: 'smooth', block: 'start' }); return; }
    var go = e.target.closest('.setup-go'); if (!go) return;
    e.preventDefault();
    setHash(go.getAttribute('data-go'), go.getAttribute('data-sub') || '');
    openFromHash();
  });
  $('#setupGroups') && $('#setupGroups').addEventListener('input', function (e) {
    if (e.target.id !== 'setupFind') return;
    var q = e.target.value.trim().toLowerCase();
    document.querySelectorAll('#setupGroups .setup-group').forEach(function (sec) {
      var any = false;
      sec.querySelectorAll('.setup-field').forEach(function (f) { var hit = !q || f.textContent.toLowerCase().indexOf(q) >= 0 || (f.getAttribute('data-k') || '').indexOf(q) >= 0; f.hidden = !hit; any = any || hit; });
      sec.hidden = !any;
    });
  });

  function setupField(f) {
    var id = 'set_' + f.key;
    /* Said on the field itself too, not only in the banner at the top:
       this is the one somebody has to re-paste. */
    var unreadable = f.unreadable ? '<p class="setup-bad">Stored, but this site cannot read it back. Paste it again.</p>' : '';
    var input;
    if (f.type === 'action') {
      /* NO data-skey, deliberately. Every other field here registers itself
         in setupDirty and is posted by Save; a pairing code is a live
         credential that must never be stored, so it is kept out of that
         path entirely rather than filtered out of it later. */
      input = '<input id="' + id + '" type="text" spellcheck="false" autocomplete="off"'
        + ' data-pairfield="1" placeholder="' + escapeHtml(f.placeholder) + '" />'
        + '<button type="button" class="btn btn-outline btn-sm setup-pair" data-for="' + id + '">Pair</button>';
    } else if (f.type === 'enum') {
      /* Nothing set and no blank option: say so, and which default applies. Showing the first
         option instead made "AI for member messages" read "off" while it was on (ADR 0110). */
      var unsetOpt = f.options.indexOf('') < 0
        ? '<option value=""' + (f.value === '' ? ' selected' : '') + '>Not set: ' + escapeHtml(f.default ? f.default + ' (the default)' : 'the default') + '</option>' : '';
      input = '<select id="' + id + '" data-skey="' + escapeHtml(f.key) + '">' + unsetOpt
        + f.options.map(function (o) {
            return '<option value="' + escapeHtml(o) + '"' + (o === f.value ? ' selected' : '') + '>'
              + escapeHtml(o === '' ? 'Auto-detect' : o) + '</option>';
          }).join('') + '</select>';
    } else if (f.type === 'json') {
      /* A whole key file (a Google service account): it has line breaks, so a
         one-line field mangles it. Never prefilled — it is a secret. */
      input = '<textarea id="' + id + '" rows="4" spellcheck="false" autocomplete="off" data-skey="' + escapeHtml(f.key) + '"'
        + ' placeholder="' + escapeHtml(f.is_set ? 'Stored — paste a new key to replace it' : f.placeholder) + '"></textarea>';
    } else {
      input = '<input id="' + id + '" type="' + (f.secret ? 'password' : (f.type === 'email' ? 'email' : f.type === 'int' ? 'number' : 'text')) + '" spellcheck="false" autocomplete="off"'
        + (f.type === 'int' ? ' inputmode="numeric" min="0" step="1"' : '')
        + ' data-skey="' + escapeHtml(f.key) + '"'
        + ' value="' + escapeHtml(f.secret ? '' : f.value) + '"'
        + ' placeholder="' + escapeHtml(f.secret && f.is_set ? 'Stored — type to replace' : (f.placeholder || (f.default ? 'Default: ' + f.default : ''))) + '" />';
    }
    var badge = { studio: 'set here', config: 'from config.php', env: 'from the environment', unset: 'not set' }[f.source] || f.source;
    var cls = f.source === 'unset' ? 'setup-src-unset' : (f.source === 'studio' ? 'setup-src-studio' : 'setup-src-env');
    return '<div class="setup-field" data-k="' + escapeHtml(f.key.toLowerCase()) + '">'
      + '<div class="setup-f-h"><label for="' + id + '">' + escapeHtml(f.label) + '</label>'
      + '<span class="setup-src ' + cls + '">' + escapeHtml(badge) + '</span>'
      + (f.secret && f.preview ? '<code class="setup-mask">' + escapeHtml(f.preview) + '</code>' : '')
      + '</div>'
      + '<p class="setup-help">' + escapeHtml(f.help) + '</p>'
      + (f.source === 'studio' && f.updated_at ? '<p class="setup-help setup-who">Changed ' + escapeHtml(String(f.updated_at).slice(0, 16).replace('T', ' ')) + (f.updated_by ? ' by ' + escapeHtml(f.updated_by) : '') + '</p>' : '')
      + (f.fingerprint ? '<p class="setup-help">Fingerprint: <code>' + escapeHtml(f.fingerprint) + '</code></p>' : '')
      + unreadable
      + (f.shadowing
          ? '<p class="setup-shadow">This is overriding a value from ' + escapeHtml(f.shadowing === 'config' ? 'config.php' : 'the environment') + '. Clear it to go back to that.</p>'
          : '')
      + '<div class="setup-f-row">' + input
      + (f.source === 'studio' ? '<button type="button" class="btn btn-outline btn-sm setup-clear" data-skey="' + escapeHtml(f.key) + '">Clear</button>' : '')
      + '</div></div>';
  }

  $('#setupGroups') && $('#setupGroups').addEventListener('input', function (e) {
    var el = e.target.closest('[data-skey]'); if (!el) return;
    setupDirty[el.getAttribute('data-skey')] = el.value; setupCount();
  });
  $('#setupGroups') && $('#setupGroups').addEventListener('change', function (e) {
    var el = e.target.closest('select[data-skey]'); if (!el) return;
    setupDirty[el.getAttribute('data-skey')] = el.value; setupCount();
  });

  $('#setupGroups') && $('#setupGroups').addEventListener('click', function (e) {
    var p = e.target.closest('.setup-pair');
    if (p) {
      var fld = document.getElementById(p.getAttribute('data-for'));
      var code = fld ? fld.value.trim() : '';
      if (!code) { toast('Enter the pairing code finance gave you.'); fld && fld.focus(); return; }
      p.disabled = true; p.textContent = 'Pairing…';
      post('setup_cfis_pair', { code: code }).then(function (r) {
        var d = r.data || {};
        p.disabled = false; p.textContent = 'Pair';
        if (d.ok) {
          /* Cleared on success: the code is spent, and leaving it on screen
             invites somebody to try it again and read a confusing refusal. */
          fld.value = '';
          toast('Paired with CACENTRE finance — key ' + (d.fingerprint || ''));
          api('setup_get').then(function (g) { if (g.data && g.data.groups) { renderSetup(g.data); setupDirty = {}; } });
        } else {
          toast(d.error || 'The pairing code was not accepted.');
        }
      }, function () { p.disabled = false; p.textContent = 'Pair'; toast('Could not reach the server.'); });
      return;
    }
    var b = e.target.closest('.setup-clear'); if (!b) return;
    var key = b.getAttribute('data-skey');
    ask('Remove this value?', 'Remove value', 'Anything set in the environment will apply again.').then(function (ok) {
      if (!ok) return;
      var vals = {}; vals[key] = '';
      post('setup_save', { values: vals }).then(function (r) {
        var d = r.data || {};
        if (d.saved) { var keep = setupDirty; delete keep[key]; toast('Cleared.'); renderSetup(d); setupDirty = {}; setupKeep(keep); }
        else toast('Could not clear that' + (d.error ? ' — ' + d.error : '.'), false);
      });
    });
  });

  $('#setupSave') && $('#setupSave').addEventListener('click', function () {
    if (!Object.keys(setupDirty).length) { $('#setupMsg').textContent = 'Nothing changed.'; return; }
    $('#setupSave').disabled = true;
    $('#setupMsg').textContent = 'Saving…';
    post('setup_save', { values: setupDirty }).then(function (r) {
      $('#setupSave').disabled = false;
      var d = r.data || {};
      var errs = d.errors || {};
      var names = Object.keys(errs);
      /* "Saved." only when the server says it stored something. A refused
         request — a firewall page, an expired session, a PHP fatal — has no
         per-field errors either, and used to read as success: the operator
         was told a key was saved that never reached the database. */
      if (names.length) {
        /* By the name people see beside the field, not its key. */
        $('#setupMsg').textContent = 'Not saved: ' + names.map(function (k) { var l = document.querySelector('label[for="set_' + k + '"]'); return (l ? l.textContent : k) + ' (' + errs[k] + ')'; }).join(' · ') + (d.saved ? ' The other changes were saved.' : '');
      } else if (!d.groups) {
        $('#setupMsg').textContent = 'Not saved — ' + (d.error || 'the server sent no usable answer') + ' Your changes are still in the form; try again.';
        return;
      } else if (!d.saved) {
        $('#setupMsg').textContent = 'Nothing was saved.';
      } else {
        $('#setupMsg').textContent = 'Saved.';
        toast('Setup saved.');
      }
      // Re-render either way: the successful fields have landed and their
      // source badges need to reflect that. The refused ones come back as typed.
      if (d.groups) {
        var sent = setupDirty, back = {};
        names.forEach(function (k) { if (k in sent) back[k] = sent[k]; });
        renderSetup(d); setupDirty = {}; setupKeep(back, errs);
      }
    }).catch(function () { $('#setupSave').disabled = false; $('#setupMsg').textContent = 'Could not save.'; });
  });

  $('#setupRefresh') && $('#setupRefresh').addEventListener('click', loadSetup);

  $('#setupTests') && $('#setupTests').addEventListener('click', function (e) {
    var b = e.target.closest('.setup-test'); if (!b) return;
    var what = b.getAttribute('data-what');
    var out = $('#stout_' + what);
    b.disabled = true; if (out) { out.className = 'setup-test-out'; out.textContent = 'testing…'; }

    /* The server bounds its own work, but a request can still be left hanging
       by something between here and it — a proxy holding the socket open long
       after PHP has gone. Without this the button sat on "testing…" with no
       answer ever arriving, which reads as the test being broken rather than
       slow. 45s is comfortably past the server's own budget. */
    var settled = false;
    var giveUp = setTimeout(function () {
      if (settled) return;
      settled = true;
      b.disabled = false;
      if (out) {
        out.className = 'setup-test-out is-bad';
        out.textContent = '✗ No answer after 45 seconds. The request did not come back — '
          + 'check System → health for what is reachable from this server.';
      }
    }, 45000);

    post('setup_test', { what: what }).then(function (r) {
      if (settled) return; settled = true; clearTimeout(giveUp);
      b.disabled = false;
      var d = r.data || {};
      if (!out) return;
      out.className = 'setup-test-out ' + (d.ok ? 'is-ok' : 'is-bad');
      /* A refusal before the test (signed out, not a Super Admin, rate
         limited) has `error`, not `detail`: it printed a bare ✗. */
      out.textContent = (d.ok ? '✓ ' : '✗ ') + (d.detail || d.error || ('The server answered ' + (r.status || 'nothing') + ' with no explanation.')) + (d.ms != null ? ' (' + d.ms + 'ms)' : '');
      /* The attention list follows the test: a fixed connection leaves it, a broken one joins it. */
      var hp = $('#setupHealth'); if (hp && d.health) hp.outerHTML = setupHealthHtml(d.health);
    }).catch(function (e) {
      if (settled) return; settled = true; clearTimeout(giveUp);
      b.disabled = false;
      if (out) {
        out.className = 'setup-test-out is-bad';
        /* Say which failure it was. "The test failed" covered a refusal, a
           timeout and a page of HTML from a dead PHP process alike. */
        out.textContent = '✗ The test could not be completed — '
          + ((e && e.message) ? e.message : 'the server sent no usable answer')
          + '. If this was a long wait, the server ran out of time talking to Google.';
      }
    });
  });

  /* ============================================================
     The AI bench, the chat console, and the proposal queue.

     Three things an administrator could not do before: run an AI job without
     waiting for a real meeting to end, ask the assistant a question it has to
     look up, and see what it wants to change about itself.
     ============================================================ */
  var aiCaps = [], aiCap = null, aiTools = [], chatHistory = [];

  function loadAiStatus() {
    if (aiCaps.length) { renderLabPick(); renderChatCaps(); return; }
    api('ai_status').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { $('#labStatus').innerHTML = '<p class="muted">Could not load the AI status.</p>'; return; }
      aiCaps = d.capabilities || [];
      aiTools = d.tools || [];
      aiCap = aiCap || (aiCaps[0] && aiCaps[0].key);
      renderAiStatus(d);
      renderLabPick();
      renderChatCaps();
      setPropBadge(d.pending || 0);
    });
  }

  function setPropBadge(n) {
    var b = $('#propBadge'); if (!b) return;
    b.hidden = !n; b.textContent = n || '';
  }

  function renderAiStatus(d) {
    var box = $('#labStatus'); if (!box) return;
    var a = d.agent || {}, s = d.search || {};
    var bits = [];
    bits.push(a.available
      ? '<span class="lab-ok">Tool use ready · ' + escapeHtml(a.provider) + '</span>'
      : '<span class="lab-off">Tool use unavailable</span>');
    bits.push('<span class="muted">Tiers granted: ' + escapeHtml((a.tiers || []).join(', ') || 'none') + '</span>');
    bits.push(s.provider
      ? '<span class="lab-ok">Web search · ' + escapeHtml(s.provider) + '</span>'
      : '<span class="lab-off">Web search off' + (s.why ? ' — ' + escapeHtml(s.why) : '') + '</span>');
    box.innerHTML = bits.join(' ');
  }

  function renderLabPick() {
    var host = $('#labPick'); if (!host) return;
    host.innerHTML = aiCaps.map(function (c) {
      return '<button type="button" class="lab-cap' + (c.key === aiCap ? ' active' : '') + '" data-cap="' + escapeHtml(c.key) + '">'
        + '<strong>' + escapeHtml(c.label) + '</strong>'
        + '<span>' + escapeHtml(c.about) + '</span>'
        + (c.ready ? '<em class="lab-off">' + escapeHtml(c.ready) + '</em>' : '')
        + '</button>';
    }).join('');
    renderLabForm();
  }

  function currentCap() {
    for (var i = 0; i < aiCaps.length; i++) if (aiCaps[i].key === aiCap) return aiCaps[i];
    return null;
  }

  function renderLabForm() {
    var host = $('#labForm'); if (!host) return;
    var c = currentCap();
    if (!c) { host.innerHTML = ''; return; }
    if (c.needs === 'tool') {
      host.innerHTML = '<label class="fld"><span>Tool</span><select id="labTool">'
        + aiTools.map(function (t) {
            return '<option value="' + escapeHtml(t.name) + '"' + (t.usable ? '' : ' disabled')
              + '>' + escapeHtml(t.name) + ' (' + escapeHtml(t.tier) + ')' + (t.usable ? '' : ' — ' + escapeHtml(t.why)) + '</option>';
          }).join('')
        + '</select></label>'
        + '<label class="fld"><span>Arguments (JSON)</span><textarea id="labArgs" rows="4" spellcheck="false">{}</textarea></label>'
        + '<p class="muted tiny" id="labToolDesc"></p>';
      var sel = $('#labTool');
      var showDesc = function () {
        for (var i = 0; i < aiTools.length; i++) if (aiTools[i].name === sel.value) { $('#labToolDesc').textContent = aiTools[i].desc; return; }
      };
      sel.addEventListener('change', showDesc); showDesc();
      return;
    }
    var rows = c.needs === 'text' ? 10 : 2;
    host.innerHTML = '<label class="fld"><span>' + (c.needs === 'url' ? 'Page URL' : c.needs === 'question' ? 'Your question' : 'Input')
      + '</span><textarea id="labText" rows="' + rows + '" placeholder="' + escapeHtml(c.placeholder) + '"></textarea></label>';
  }

  function renderChatCaps() {
    var host = $('#chatCaps'); if (!host) return;
    var usable = aiTools.filter(function (t) { return t.usable; });
    host.innerHTML = '<p class="muted tiny">Tools it can use right now: '
      + (usable.length ? usable.map(function (t) { return '<code>' + escapeHtml(t.name) + '</code>'; }).join(' ') : 'none')
      + '</p>';
  }

  function labStepsHtml(steps) {
    if (!steps || !steps.length) return '';
    return '<div class="lab-steps"><h4>What it looked up</h4>' + steps.map(function (s) {
      return '<div class="lab-step' + (s.ok ? '' : ' is-bad') + '">'
        + '<code>' + escapeHtml(s.tool) + '</code>'
        + '<span class="lab-args">' + escapeHtml(JSON.stringify(s.args || {})) + '</span>'
        + (s.ok ? '<span class="lab-prev">' + escapeHtml(s.preview || '') + '</span>'
                : '<span class="lab-off">' + escapeHtml(s.error || 'failed') + '</span>')
        + '</div>';
    }).join('') + '</div>';
  }

  $('#labGo') && $('#labGo').addEventListener('click', function () {
    var c = currentCap(); if (!c) return;
    var payload = { capability: c.key };
    if (c.needs === 'tool') {
      payload.tool = ($('#labTool') || {}).value || '';
      try { payload.args = JSON.parse(($('#labArgs') || {}).value || '{}'); }
      catch (e) { $('#labMsg').textContent = 'The arguments are not valid JSON.'; return; }
    } else {
      payload.text = ($('#labText') || {}).value || '';
    }
    $('#labGo').disabled = true;
    $('#labMsg').textContent = 'Running…';
    $('#labOut').innerHTML = '';
    post('ai_run', payload).then(function (r) {
      $('#labGo').disabled = false;
      var d = r.data || {};
      $('#labMsg').textContent = (d.ms != null ? d.ms + 'ms' : '') + (d.provider ? ' · ' + d.provider : '');
      var h = '';
      if (d.error) h += '<div class="lab-err">' + escapeHtml(d.error) + '</div>';
      h += labStepsHtml(d.steps);
      if (d.output) h += '<div class="lab-block"><h4>Result</h4><pre>' + escapeHtml(d.output) + '</pre></div>';
      if (d.prompt) h += '<details class="lab-block"><summary>The prompt it was given (' + d.prompt.length + ' chars)</summary><pre>' + escapeHtml(d.prompt) + '</pre></details>';
      $('#labOut').innerHTML = h || '<p class="muted">No output.</p>';
    }).catch(function () { $('#labGo').disabled = false; $('#labMsg').textContent = 'The run failed.'; });
  });

  $('#labSample') && $('#labSample').addEventListener('click', function () {
    var c = currentCap(); if (!c || !$('#labText')) return;
    $('#labText').value = c.sample || '';
  });

  $('#labPick') && $('#labPick').addEventListener('click', function (e) {
    var b = e.target.closest('.lab-cap'); if (!b) return;
    aiCap = b.getAttribute('data-cap');
    renderLabPick();
    $('#labOut').innerHTML = ''; $('#labMsg').textContent = '';
  });

  /* ---- chat ---- */
  function renderChat() {
    var log = $('#chatLog'); if (!log) return;
    if (!chatHistory.length) {
      log.innerHTML = '<p class="pc-empty muted">Ask it something. It will look the answer up rather than guess — and it will tell you when it cannot find out.</p>';
      return;
    }
    log.innerHTML = chatHistory.map(function (m) {
      return '<div class="chat-msg chat-' + m.role + '">'
        + '<div class="chat-who">' + (m.role === 'user' ? 'You' : 'Assistant') + '</div>'
        + '<div class="chat-body">' + escapeHtml(m.text).replace(/\n/g, '<br>') + '</div>'
        + (m.steps ? labStepsHtml(m.steps) : '')
        + '</div>';
    }).join('');
    log.scrollTop = log.scrollHeight;
  }

  $('#chatForm') && $('#chatForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var input = $('#chatInput');
    var msg = (input.value || '').trim();
    if (!msg) return;
    input.value = '';
    chatHistory.push({ role: 'user', text: msg });
    renderChat();
    $('#chatSend').disabled = true;
    // Only the plain turns go back as history — the tool steps are display-only.
    var hist = chatHistory.slice(0, -1).map(function (m) { return { role: m.role, text: m.text }; });
    post('ai_chat', { message: msg, history: hist }).then(function (r) {
      $('#chatSend').disabled = false;
      var d = r.data || {};
      chatHistory.push({
        role: 'assistant',
        text: d.ok ? (d.text || '') : ('⚠ ' + (d.error || 'That did not work.')),
        steps: d.steps || []
      });
      renderChat();
      setPropBadge(d.pending || 0);
    }).catch(function () {
      $('#chatSend').disabled = false;
      chatHistory.push({ role: 'assistant', text: '⚠ The request failed.' });
      renderChat();
    });
  });

  $('#chatClear') && $('#chatClear').addEventListener('click', function () { chatHistory = []; renderChat(); });

  /* ---- proposals ---- */
  function loadProposals() {
    var host = $('#propList'); if (!host) return;
    host.innerHTML = '<p class="muted">Loading…</p>';
    var status = ($('#propFilter') || {}).value || 'pending';
    api('ai_proposals&status=' + encodeURIComponent(status)).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { host.innerHTML = '<p class="muted">Could not load the proposals.</p>'; return; }
      renderProposals(d.proposals || []);
    });
  }

  function renderProposals(list) {
    var host = $('#propList'); if (!host) return;
    if (!list.length) { host.innerHTML = '<p class="pc-empty muted">Nothing here. The AI files a proposal when you ask it to improve something.</p>'; return; }
    host.innerHTML = list.map(function (p) {
      var pl = p.payload || {};
      var body = '';
      if (p.kind === 'rule')      body = '<code>' + escapeHtml(pl.key || '') + '</code> → <b>' + escapeHtml(String(pl.value == null ? '' : pl.value)) + '</b>';
      if (p.kind === 'knowledge') body = '<b>' + escapeHtml(pl.title || '') + '</b> <span class="muted">(' + escapeHtml(pl.scope || 'all') + ', priority ' + escapeHtml(String(pl.priority == null ? '' : pl.priority)) + ')</span><pre>' + escapeHtml(pl.body || '') + '</pre>';
      if (p.kind === 'prompt')    body = '<code>' + escapeHtml(pl.key || '') + '</code><pre>' + escapeHtml(pl.text || '') + '</pre>';
      return '<div class="prop' + (p.status !== 'pending' ? ' is-decided' : '') + '" data-id="' + p.id + '">'
        + '<div class="prop-h"><span class="prop-kind">' + escapeHtml(p.kind) + '</span>'
        + '<span class="muted tiny">' + escapeHtml(p.created_at) + ' · by ' + escapeHtml(p.created_by || 'ai') + '</span>'
        + '<span class="prop-status prop-' + escapeHtml(p.status) + '">' + escapeHtml(p.status) + '</span></div>'
        + '<div class="prop-body">' + body + '</div>'
        + '<div class="prop-why"><strong>Why:</strong> ' + escapeHtml(p.rationale) + '</div>'
        + (p.status === 'pending'
            ? '<div class="rules-foot"><button class="btn btn-primary btn-sm prop-ok">Approve &amp; apply</button>'
              + '<button class="btn btn-outline btn-sm prop-no">Reject</button></div>'
            : (p.note ? '<p class="muted tiny">Note: ' + escapeHtml(p.note) + '</p>' : ''))
        + '</div>';
    }).join('');
  }

  $('#propFilter') && $('#propFilter').addEventListener('change', loadProposals);
  $('#propList') && $('#propList').addEventListener('click', function (e) {
    var ok = e.target.closest('.prop-ok'), no = e.target.closest('.prop-no');
    if (!ok && !no) return;
    var row = (ok || no).closest('.prop');
    var id = parseInt(row.getAttribute('data-id'), 10) || 0;
    var payload = { id: id, decision: ok ? 'approve' : 'reject' };
    if (no) {
      var why = prompt('Why are you rejecting it? (optional — the AI is not told, this is for your record)');
      if (why === null) return;
      payload.note = why;
    }
    (ok || no).disabled = true;
    post('ai_proposal_decide', payload).then(function (r) {
      var d = r.data || {};
      if (d.ok) { toast(ok ? 'Applied.' : 'Rejected.'); setPropBadge(d.pending || 0); loadProposals(); if (ok) loadRules(); }
      else { toast(d.error || 'Could not do that.'); (ok || no).disabled = false; }
    });
  });

  function sourceBadge(src) {
    var label = { studio: 'set here', config: 'from config/env', 'default': 'default' }[src] || src;
    return '<span class="rule-src rule-src-' + escapeHtml(src) + '">' + escapeHtml(label) + '</span>';
  }

  function ruleField(r) {
    var id = 'rule_' + r.key.replace(/\./g, '_');
    var input;
    if (r.type === 'bool') {
      input = '<input type="checkbox" id="' + id + '" data-key="' + escapeHtml(r.key) + '"' + (r.value ? ' checked' : '') + ' />';
    } else if (r.type === 'enum') {
      input = '<select id="' + id + '" data-key="' + escapeHtml(r.key) + '">' +
        (r.options || []).map(function (o) {
          return '<option value="' + escapeHtml(o) + '"' + (String(o) === String(r.value) ? ' selected' : '') + '>' + escapeHtml(o) + '</option>';
        }).join('') + '</select>';
    } else if (r.type === 'time') {
      input = '<input type="time" id="' + id + '" data-key="' + escapeHtml(r.key) + '" value="' + escapeHtml(r.value) + '" step="60" />';
    } else if (r.type === 'int') {
      input = '<input type="number" id="' + id + '" data-key="' + escapeHtml(r.key) + '" value="' + escapeHtml(r.value) + '"' +
        (r.min !== null && r.min !== undefined ? ' min="' + escapeHtml(r.min) + '"' : '') +
        (r.max !== null && r.max !== undefined ? ' max="' + escapeHtml(r.max) + '"' : '') + ' step="1" />';
    } else {
      input = '<input type="text" id="' + id + '" data-key="' + escapeHtml(r.key) + '" value="' + escapeHtml(r.value) + '"' +
        (r.max !== null && r.max !== undefined ? ' maxlength="' + escapeHtml(r.max) + '"' : '') + ' />';
    }
    var meta = r.source === 'studio' && r.updated_by
      ? '<span class="rule-by">by ' + escapeHtml(r.updated_by) + '</span>' : '';
    // Be honest about a rule nothing reads yet, and about a stored value that
      // failed validation and is therefore NOT the value in force.
    var pending = r.pending
      ? '<span class="rule-pending" title="Stored now, enforced when this ships">awaiting ' + escapeHtml(r.pending) + '</span>' : '';
    var stale = r.stale
      ? '<p class="rule-stale">A saved value (<code>' + escapeHtml(r.stale) + '</code>) is no longer valid and is being ignored. ' +
        escapeHtml(r.expected || '') + ' Save a new value or reset to clear it.</p>' : '';
    return '<div class="rule-row' + (r.type === 'bool' ? ' rule-row-check' : '') + '" data-k="' + escapeHtml(r.key.toLowerCase()) + '" data-src="' + escapeHtml(r.source || '') + '">' +
      '<div class="rule-label"><label for="' + id + '">' + escapeHtml(r.label) + '</label>' + sourceBadge(r.source) + pending + meta +
      '<p class="rule-help">' + escapeHtml(r.help || '') + '</p>' + stale + '</div>' +
      '<div class="rule-input">' + input +
      '<button type="button" class="btn btn-ghost btn-xs rule-reset" data-key="' + escapeHtml(r.key) + '" title="Back to the default">Default</button>' +
      '</div></div>';
  }

  function renderRules(d) {
    rulesState.groups = d.groups || {};
    rulesState.dirty = {};
    var wrap = $('#rulesGroups');
    /* Find a rule, or see only the ones changed from their defaults (ADR 0112). */
    var html = '<div class="setup-tools rules-tools"><input type="search" id="rulesFind" placeholder="Find a rule: name, key or words in its help" aria-label="Find a rule" />'
      + '<label class="rules-changed"><input type="checkbox" id="rulesChanged" /> Only rules changed from their default</label></div>';
    Object.keys(rulesState.groups).forEach(function (g) {
      html += '<section class="rule-group"><h3>' + escapeHtml(g) + '</h3>' +
        rulesState.groups[g].map(ruleField).join('') + '</section>';
    });
    wrap.innerHTML = html || emptyHtml('No rules registered.');

    var warn = $('#rulesConflicts');
    if ((d.conflicts || []).length) {
      warn.hidden = false;
      warn.innerHTML = '<strong>These rules contradict each other:</strong><ul>' +
        d.conflicts.map(function (c) { return '<li>' + escapeHtml(c) + '</li>'; }).join('') + '</ul>';
    } else { warn.hidden = true; warn.innerHTML = ''; }
    $('#rulesVer').textContent = 'v' + (d.version || '0');

    wrap.querySelectorAll('.rule-reset').forEach(function (b) {
      b.addEventListener('click', function () {
        ask('Reset this rule to its built-in default?', 'Reset rule').then(function (ok) {
          if (!ok) return;
          post('rules_reset', { key: b.getAttribute('data-key') }).then(function (r) {
            if (!r.data.ok) return toast(r.data.error || 'Could not reset.', false);
            renderRules(r.data); toast('Reset to default.');
          });
        });
      });
    });
    function filterRules() {
      var q = ($('#rulesFind') || {}).value || '', only = ($('#rulesChanged') || {}).checked;
      q = q.trim().toLowerCase();
      wrap.querySelectorAll('.rule-group').forEach(function (sec) {
        var any = false;
        sec.querySelectorAll('.rule-row').forEach(function (row) {
          var hit = (!q || row.textContent.toLowerCase().indexOf(q) >= 0 || (row.getAttribute('data-k') || '').indexOf(q) >= 0) && (!only || row.getAttribute('data-src') === 'studio');
          row.hidden = !hit; any = any || hit;
        });
        sec.hidden = !any;
      });
    }
    $('#rulesFind') && $('#rulesFind').addEventListener('input', filterRules);
    $('#rulesChanged') && $('#rulesChanged').addEventListener('change', filterRules);
    wrap.querySelectorAll('[data-key]').forEach(function (el) {
      el.addEventListener('change', function () {
        rulesState.dirty[el.getAttribute('data-key')] = (el.type === 'checkbox') ? (el.checked ? '1' : '0') : el.value;
      });
    });
  }

  /* ============================================================
     AI Ops — is the machinery running, and what is it costing?

     Alerts first, and nothing above them when the list is empty. The
     features this reports on are silent and self-limiting by design, so a
     dead scheduler produces exactly the same output as a healthy quiet
     week; the whole point of the page is that those stop looking alike.
     ============================================================ */
  var opsState = { days: 7, loading: false };

  function opsAgo(min) {
    if (min === null || min === undefined) return 'never';
    if (min < 1) return 'just now';
    if (min < 60) return min + ' min ago';
    if (min < 1440) { var h = Math.round(min / 60); return h + (h === 1 ? ' hour ago' : ' hours ago'); }
    var d = Math.round(min / 1440); return d + (d === 1 ? ' day ago' : ' days ago');
  }
  function opsNum(n) { return (n === null || n === undefined) ? '—' : Number(n).toLocaleString(); }
  function opsTok(n) {
    n = Number(n) || 0;
    if (n >= 1000000) return (n / 1000000).toFixed(1).replace(/\.0$/, '') + 'M';
    if (n >= 1000) return Math.round(n / 1000) + 'k';
    return String(n);
  }

  function opsRenderAlerts(alerts) {
    var box = $('#opsAlerts'); if (!box) return;
    if (!alerts || !alerts.length) {
      box.innerHTML = '<div class="ops-clear"><span aria-hidden="true">✓</span>' +
        '<div><b>Nothing needs attention.</b> The scheduler is running, the providers are answering, ' +
        'and what the AI produced is being acted on. Numbers below if you want them.</div></div>';
      return;
    }
    box.innerHTML = alerts.map(function (a) {
      var lvl = (a.level === 'crit' || a.level === 'warn') ? a.level : 'info';
      // The word carries the severity as well as the colour — required for
      // colour-blind readers and in monochrome, and a WCAG obligation besides.
      var word = lvl === 'crit' ? 'Critical' : (lvl === 'warn' ? 'Warning' : 'Notice');
      return '<div class="ops-alert ' + lvl + '">' +
        '<h3><span class="ops-tag ' + lvl + '">' + word + '</span>' + escapeHtml(a.title) + '</h3>' +
        '<p>' + escapeHtml(a.body) + '</p></div>';
    }).join('');
  }

  function opsRenderRungs(hb) {
    var line = $('#opsTickLine'), tb = $('#opsRungs') && $('#opsRungs').querySelector('tbody');
    if (line) {
      var age = hb.tick_age_min;
      line.textContent = age === null
        ? 'No scheduled run has ever been recorded. Set up the cron job in System — until then nothing on this page runs on its own.'
        : 'Last tick ' + opsAgo(age) + '. Anything past ' + hb.grace_min + ' minutes is treated as stopped.';
    }
    if (!tb) return;
    if (!hb.rungs || !hb.rungs.length) { tb.innerHTML = '<tr><td colspan="4" class="dim">Nothing recorded yet.</td></tr>'; return; }
    tb.innerHTML = hb.rungs.map(function (r) {
      var state, tag;
      if (!r.ever_ran)      { tag = 'off';  state = 'Never run'; }
      else if (r.ok === false) { tag = 'crit'; state = 'Failed'; }
      else if (r.skipped)   { tag = 'ok';   state = 'Ran, nothing due'; }
      else                  { tag = 'ok';   state = 'Ran'; }
      var did = r.error ? escapeHtml(r.error) : opsDetail(r.detail);
      return '<tr>' +
        '<td>' + escapeHtml(r.label) + '</td>' +
        '<td class="dim">' + escapeHtml(opsAgo(r.age_min)) + '</td>' +
        '<td><span class="ops-tag ' + tag + '">' + state + '</span></td>' +
        '<td class="dim">' + did + '</td></tr>';
    }).join('');
  }

  /* A rung's return value, as a sentence. Counters that are zero are dropped —
     "reminded 0, escalated 0, nudged 0" is noise that hides the one number
     that is not zero. */
  function opsDetail(d) {
    if (d === null || d === undefined) return '—';
    if (typeof d !== 'object') return escapeHtml(String(d));
    var bits = [];
    Object.keys(d).forEach(function (k) {
      if (k === 'skipped' || k === 'why') return;
      var v = d[k];
      if (v === 0 || v === false || v === null || v === '' || v === 'skipped') return;
      bits.push(escapeHtml(k.replace(/_/g, ' ')) + ' ' + escapeHtml(String(v)));
    });
    if (!bits.length) return d.why ? escapeHtml(String(d.why)) : 'nothing due';
    return bits.join(', ');
  }

  function opsRenderRoutes(routes, providers) {
    var box = $('#opsRoutes'); if (!box) return;
    var live = {};
    (providers || []).forEach(function (p) { live[p.handle] = p.configured; });
    var names = {};
    (providers || []).forEach(function (p) { names[p.handle] = p.label; });
    var titles = { reason: 'Judgement', bulk: 'Volume', tools: 'Tool use' };
    var blurb = {
      reason: 'briefs, promotion reviews, agenda drafts, minutes',
      bulk: 'reminder wording, catch-ups, classifications',
      tools: 'the assistant that looks things up for itself'
    };
    box.innerHTML = (routes || []).map(function (r) {
      var chain = (r.declared || []).map(function (h, i) {
        var on = !!live[h];
        return (i ? '<span class="ops-arrow" aria-hidden="true">→</span>' : '') +
          '<span class="ops-hop ' + (on ? 'live' : 'dead') + '" title="' +
          (on ? 'Configured' : 'No key set — skipped') + '">' + escapeHtml(names[h] || h) + '</span>';
      }).join('');
      if (!chain) chain = '<span class="ops-hop dead">nothing declared</span>';
      return '<div class="ops-route"><b>' + escapeHtml(titles[r.job] || r.job) + '</b>' +
             '<span class="ops-chain">' + chain + '</span>' +
             '<span class="muted">' + escapeHtml(blurb[r.job] || '') + '</span></div>';
    }).join('');
  }

  function opsRenderProviders(providers, usage) {
    var tb = $('#opsProviders') && $('#opsProviders').querySelector('tbody');
    if (!tb) return;
    var stats = {};
    (usage.providers || []).forEach(function (p) { stats[p.provider] = p; });

    // Configured providers first, then anything that made a call, then the rest
    // — a deployment can speak to nine endpoints and use two.
    var rows = (providers || []).slice().sort(function (a, b) {
      var av = (a.configured ? 2 : 0) + (stats[a.handle] ? 1 : 0);
      var bv = (b.configured ? 2 : 0) + (stats[b.handle] ? 1 : 0);
      return bv - av;
    });
    tb.innerHTML = rows.map(function (p) {
      var st = stats[p.handle];
      var tag = p.configured
        ? (st && st.fail_pct >= 50 ? '<span class="ops-tag warn">Failing</span>' : '<span class="ops-tag ok">Ready</span>')
        : '<span class="ops-tag off">No key</span>';
      return '<tr>' +
        '<td>' + escapeHtml(p.label) + (p.native ? '' : ' <span class="muted">support</span>') + '</td>' +
        '<td class="dim"><code>' + escapeHtml(p.model || '—') + '</code></td>' +
        '<td>' + tag + '</td>' +
        '<td class="num">' + (st ? opsNum(st.calls) : '—') + '</td>' +
        '<td class="num">' + (st ? (st.failed ? st.failed + ' (' + st.fail_pct + '%)' : '0') : '—') + '</td>' +
        '<td class="num dim">' + (st ? st.avg_ms + 'ms' : '—') + '</td>' +
        '<td class="num">' + (st ? opsTok(st.tokens_in + st.tokens_out) : '—') + '</td>' +
        '</tr>';
    }).join('');
  }

  function opsCard(n, label, sub, flag) {
    return '<div class="ops-card' + (flag ? ' flag' : '') + '">' +
      '<span class="n">' + escapeHtml(String(n)) + '</span>' +
      '<span class="l">' + escapeHtml(label) + '</span>' +
      (sub ? '<span class="s">' + escapeHtml(sub) + '</span>' : '') + '</div>';
  }

  function opsRenderPipeline(pl, usage) {
    var box = $('#opsPipeline'); if (!box) return;
    var d = pl.days + (pl.days === 1 ? ' day' : ' days');
    box.innerHTML = [
      opsCard(opsNum(usage.total.calls), 'Model calls', 'last ' + d +
        (usage.total.fallbacks ? ' · ' + usage.total.fallbacks + ' via a fallback' : '')),
      opsCard(opsTok(usage.total.tokens_in + usage.total.tokens_out), 'Tokens',
        opsTok(usage.total.tokens_in) + ' in · ' + opsTok(usage.total.tokens_out) + ' out'),
      opsCard(opsNum(pl.escalations.window), 'Escalations sent', 'last ' + d +
        (pl.escalations.top_rung ? ' · ' + pl.escalations.top_rung + ' at the top rung' : ''),
        pl.escalations.top_rung > 0),
      opsCard(opsNum(pl.agendas.pending), 'Agenda drafts waiting',
        pl.agendas.applied + ' applied · ' + pl.agendas.dismissed + ' dismissed', pl.agendas.stale >= 3),
      opsCard(opsNum(pl.promotions.open), 'Promotion reviews open',
        pl.promotions.disagreed ? pl.promotions.disagreed + ' where the model disagrees' : 'engine and model agree',
        pl.promotions.disagreed > 0),
      opsCard(opsNum(pl.clock.warned), 'Meetings warned', pl.clock.tracked + ' tracked'),
      opsCard(opsNum(pl.commitments.open), 'Open commitments',
        pl.commitments.unassigned + ' with no owner', pl.commitments.unassigned >= 10),
      opsCard(opsNum(pl.briefs.window), 'Briefs written', 'last ' + d),
      opsCard(pl.chat.configured ? opsNum(pl.chat.window) : 'off', 'Tasks from Chat',
        pl.chat.configured
          ? (pl.chat.total + ' all time' + (pl.chat.unassigned ? ' · ' + pl.chat.unassigned + ' unclaimed' : ''))
          : 'set AV_CHAT_AUDIENCE in System',
        pl.chat.configured && pl.chat.unassigned >= 5)
    ].join('');
  }

  function opsRenderErrors(usage) {
    var sec = $('#opsErrSec'), tb = $('#opsErrors') && $('#opsErrors').querySelector('tbody');
    var errs = usage.recent_errors || [];
    if (sec) sec.hidden = errs.length === 0;
    if (!tb) return;
    tb.innerHTML = errs.map(function (e) {
      return '<tr><td class="dim">' + escapeHtml(String(e.at).replace('T', ' ')) + '</td>' +
        '<td>' + escapeHtml(e.provider) + '</td><td class="dim">' + escapeHtml(e.job) + '</td>' +
        '<td class="dim">' + escapeHtml(e.error) + '</td></tr>';
    }).join('');
  }

  function loadAiOps() {
    if (opsState.loading) return;
    opsState.loading = true;
    api('aiops&days=' + encodeURIComponent(opsState.days)).then(function (r) {
      opsState.loading = false;
      if (!r.data.ok) { toast(r.data.error || 'Could not load AI Ops.'); return; }
      var o = r.data.ops;
      opsRenderAlerts(o.alerts);
      opsRenderRungs(o.heartbeat);
      opsRenderRoutes(o.routes, o.providers);
      opsRenderProviders(o.providers, o.usage);
      opsRenderPipeline(o.pipeline, o.usage);
      opsRenderErrors(o.usage);
      // The badge counts only what is actually broken. One that counted
      // notices too would train people to ignore it.
      var bad = (o.alerts || []).filter(function (a) { return a.level === 'crit' || a.level === 'warn'; }).length;
      var b = $('#opsBadge');
      if (b) { b.textContent = String(bad); b.hidden = bad === 0; }
    }).catch(function () { opsState.loading = false; toast('Could not load AI Ops.'); });
  }

  (function opsWire() {
    var v = $('#aiopsView'); if (!v) return;
    var rb = $('#opsRefresh'); if (rb) rb.addEventListener('click', loadAiOps);
    var ds = $('#opsDays');
    if (ds) ds.addEventListener('change', function () { opsState.days = parseInt(ds.value, 10) || 7; loadAiOps(); });
    var rc = $('#opsRunCron');
    if (rc) rc.addEventListener('click', function () {
      rc.disabled = true; rc.textContent = 'Running…';
      post('aiops_cron', {}).then(function (r) {
        rc.disabled = false; rc.textContent = 'Run tasks now';
        toast(r.data.ok ? 'Tasks ran in ' + r.data.ms + 'ms.' : (r.data.error || 'Could not run the tasks.'));
        loadAiOps();
      }).catch(function () {
        rc.disabled = false; rc.textContent = 'Run tasks now'; toast('Could not run the tasks.');
      });
    });
    // The routing blurb links to where the order is actually edited.
    v.addEventListener('click', function (e) {
      var go = e.target.closest('[data-go]'); if (!go) return;
      activateTab(go.getAttribute('data-go'));
    });
  })();

  function loadRules() {
    api('rules_get').then(function (r) {
      if (!r.data.ok) return toast(r.data.error || 'Could not load the rules.');
      renderRules(r.data);
    });
  }

  $('#rulesRefresh').addEventListener('click', function () { loadRules(); });
  $('#rulesSave').addEventListener('click', function () {
    var keys = Object.keys(rulesState.dirty);
    if (!keys.length) return toast('Nothing changed.');
    post('rules_save', { rules: rulesState.dirty }).then(function (r) {
      if (!r.data.ok) {
        // Field-level rejections are the useful half — show them, not just a code.
        var errs = r.data.errors || {};
        var first = Object.keys(errs)[0];
        return toast(first ? (first + ': ' + errs[first]) : (r.data.error || 'Could not save.'));
      }
      renderRules(r.data);
      toast('Saved ' + keys.length + ' rule(s).');
    });
  });
  $('#rulesResetAll').addEventListener('click', function () {
    ask('Reset EVERY rule to its built-in default?', 'Reset every rule', 'Escalation, promotion and health thresholds all go back to the shipped values.').then(function (ok) {
      if (!ok) return;
      post('rules_reset', {}).then(function (r) {
        if (!r.data.ok) return toast(r.data.error || 'Could not reset.', false);
        renderRules(r.data); toast('All rules reset.');
      });
    });
  });

  /* ---- Knowledge base ---- */
  function loadKb() {
    api('kb_list').then(function (r) {
      if (!r.data.ok) return toast(r.data.error || 'Could not load the knowledge base.');
      var sel = $('#kb_scope');
      if (sel && !sel.options.length) {
        sel.innerHTML = (r.data.scopes || []).map(function (s) { return '<option value="' + escapeHtml(s) + '">' + escapeHtml(s) + '</option>'; }).join('');
      }
      renderKb(r.data.entries || []);
    });
  }
  function renderKb(entries) {
    $('#kbList').innerHTML = entries.length ? entries.map(function (e) {
      return '<div class="kb-item' + (e.active ? '' : ' is-off') + '">' +
        '<div class="kb-item-main"><div class="kb-item-title">' + escapeHtml(e.title) + '</div>' +
        '<div class="kb-item-meta"><span class="badge">' + escapeHtml(e.scope) + '</span> priority ' + (e.priority | 0) +
        (e.active ? '' : ' · <em>inactive</em>') + (e.updated_by ? ' · ' + escapeHtml(e.updated_by) : '') + '</div>' +
        '<p class="kb-item-body">' + escapeHtml(e.body.length > 220 ? e.body.slice(0, 220) + '…' : e.body) + '</p></div>' +
        '<div class="kb-item-act"><button class="btn btn-outline btn-xs kb-ed" data-id="' + (e.id | 0) + '">Edit</button>' +
        '<button class="btn btn-ghost btn-xs kb-del" data-id="' + (e.id | 0) + '">Delete</button></div></div>';
    }).join('') : emptyHtml('Nothing yet.', 'Add what the assistants should know that the database cannot tell them.');

    $('#kbList').querySelectorAll('.kb-ed').forEach(function (b) {
      b.addEventListener('click', function () {
        var e = entries.filter(function (x) { return x.id === +b.getAttribute('data-id'); })[0];
        if (e) kbEdit(e);
      });
    });
    $('#kbList').querySelectorAll('.kb-del').forEach(function (b) {
      b.addEventListener('click', function () {
        ask('Delete this entry?', 'Delete entry', 'Activity → Undo can restore it.').then(function (ok) {
          if (!ok) return;
          post('kb_delete', { id: +b.getAttribute('data-id') }).then(function (r) {
            if (!r.data.ok) return toast(r.data.error || 'Could not delete.', false);
            renderKb(r.data.entries || []); toast('Deleted.');
          });
        });
      });
    });
  }
  function kbEdit(e) {
    $('#kb_id').value = e ? e.id : 0;
    $('#kb_title').value = e ? e.title : '';
    $('#kb_body').value = e ? e.body : '';
    $('#kb_scope').value = e ? e.scope : 'all';
    $('#kb_priority').value = e ? e.priority : 50;
    $('#kb_active').checked = e ? !!e.active : true;
    $('#kbEdit').hidden = false;
  }
  $('#kbNew').addEventListener('click', function () { kbEdit(null); });
  $('#kbCancel').addEventListener('click', function () { $('#kbEdit').hidden = true; });
  $('#kbSave').addEventListener('click', function () {
    post('kb_save', {
      id: +$('#kb_id').value || 0,
      title: $('#kb_title').value,
      body: $('#kb_body').value,
      scope: $('#kb_scope').value,
      priority: +$('#kb_priority').value || 0,
      active: $('#kb_active').checked
    }).then(function (r) {
      if (!r.data.ok) return toast(r.data.error || 'Could not save.');
      $('#kbEdit').hidden = true;
      renderKb(r.data.entries || []); toast('Saved.');
    });
  });

  /* ---- Prompt templates ---- */
  function loadPrompts() {
    api('prompts_list').then(function (r) {
      if (!r.data.ok) return toast(r.data.error || 'Could not load the prompts.');
      renderPrompts(r.data.prompts || []);
    });
  }
  function renderPrompts(list) {
    $('#promptList').innerHTML = list.map(function (p) {
      var id = 'pr_' + p.key.replace(/\./g, '_');
      var vars = (p.vars || []).length
        ? '<p class="rule-help">Must keep these placeholders: ' + p.vars.map(function (v) { return '<code>{{' + escapeHtml(v) + '}}</code>'; }).join(', ') + '</p>'
        : '';
      var appends = [];
      if (p.appends_rules) appends.push('the live rules');
      if (p.scope) appends.push('knowledge scoped “' + p.scope + '”');
      var pending = p.pending
        ? '<span class="rule-pending" title="Nothing calls this template yet">awaiting ' + escapeHtml(p.pending) + '</span>' : '';
      return '<section class="prompt-item' + (p.pending ? ' is-pending' : '') + '"><div class="rule-label"><label for="' + id + '">' + escapeHtml(p.label) + '</label>' +
        sourceBadge(p.source) + pending + (p.updated_by ? '<span class="rule-by">by ' + escapeHtml(p.updated_by) + '</span>' : '') +
        (appends.length ? '<p class="rule-help">' + escapeHtml(appends.join(' and ')) + ' are appended automatically.</p>' : '') + vars + '</div>' +
        '<textarea id="' + id + '" rows="10" data-key="' + escapeHtml(p.key) + '">' + escapeHtml(p.text) + '</textarea>' +
        '<div class="rules-foot"><button class="btn btn-primary btn-xs pr-save" data-key="' + escapeHtml(p.key) + '">Save</button>' +
        '<button class="btn btn-outline btn-xs pr-reset" data-key="' + escapeHtml(p.key) + '">Revert to built-in</button></div></section>';
    }).join('');

    $('#promptList').querySelectorAll('.pr-save').forEach(function (b) {
      b.addEventListener('click', function () {
        var key = b.getAttribute('data-key');
        var ta = $('#promptList').querySelector('textarea[data-key="' + key + '"]');
        post('prompts_save', { key: key, text: ta ? ta.value : '' }).then(function (r) {
          if (!r.data.ok) return toast(r.data.error || 'Could not save.');
          renderPrompts(r.data.prompts || []);
          toast(r.data.cleared ? 'Matched the built-in prompt — reverted.' : 'Prompt saved.');
        });
      });
    });
    $('#promptList').querySelectorAll('.pr-reset').forEach(function (b) {
      b.addEventListener('click', function () {
        ask('Revert this prompt to the built-in version?', 'Revert prompt').then(function (ok) {
          if (!ok) return;
          post('prompts_reset', { key: b.getAttribute('data-key') }).then(function (r) {
            if (!r.data.ok) return toast(r.data.error || 'Could not reset.', false);
            renderPrompts(r.data.prompts || []); toast('Reverted.');
          });
        });
      });
    });
  }

  /* ---- Database (superadmin · SQLite → MySQL/Postgres migration) ---- */
  function loadDatabase() {
    var box = $('#dbStatus'); if (!box) return;
    box.innerHTML = '<p class="muted">Loading…</p>';
    api('db_status').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load.</p>'; return; }
      var rows = Object.keys(d.tables || {}).map(function (t) {
        return '<tr><td>' + escapeHtml(t) + '</td><td class="db-n">' + (d.tables[t] | 0) + '</td></tr>';
      }).join('');
      var driverLabel = { sqlite: 'SQLite (bundled file)', mysql: 'MySQL / MariaDB', pgsql: 'PostgreSQL' }[d.driver] || d.driver;
      box.innerHTML =
        '<p class="db-cur"><span class="db-badge ' + (d.is_sqlite ? 'is-sqlite' : 'is-server') + '">' + escapeHtml(driverLabel) + '</span>'
        + (d.db ? ' <span class="muted">· ' + escapeHtml(d.db) + '</span>' : '') + '</p>'
        + dbSwitchNote(d)
        + '<div class="sui-scroll"><table class="db-table sui-table" aria-label="Tables in this database and their rows"><thead><tr><th scope="col">Table</th><th scope="col" class="db-n num">Rows</th></tr></thead><tbody>' + rows
        + '</tbody><tfoot><tr><td>Total</td><td class="db-n">' + (d.total_rows | 0) + '</td></tr></tfoot></table></div>';
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load.</p>'; });
  }
  /* How the site chose its database, and the way back when it was switched from here. */
  var DB_SW = null;
  function dbSwitchNote(d) {
    var sw = d.switch || {}; DB_SW = sw;
    if (d.fell_back) return '<p class="db-note-bad">' + escapeHtml(String(d.fell_back).toUpperCase()) + ' could not be reached, so the site is running on its old SQLite file. Fix the connection: anything written now goes to the old file.</p>';
    if (sw.active) return '<p class="muted tiny">Switched here on ' + escapeHtml(sw.switched_at || '') + (sw.switched_by ? ' by ' + escapeHtml(sw.switched_by) : '') + '. The old SQLite file is untouched.</p>'
      + '<p><button type="button" class="btn btn-outline btn-sm" id="dbSwitchBackBtn">Switch back to SQLite</button></p><p class="db-msg" id="dbBackMsg" role="status" aria-live="polite"></p>';
    if (sw.host_chose && !d.is_sqlite) return '<p class="muted tiny">Chosen by your hosting settings (.env or the server). Change it there.</p>';
    if (sw.saved && sw.host_chose) return '<p class="db-note-bad">A switch to ' + escapeHtml(sw.target) + ' was saved here, but your hosting settings choose the database and win over it.</p>';
    return d.is_sqlite ? '<p class="muted tiny">You’re on the portable SQLite file. Copy it to a server database below, then switch.</p>'
                       : '<p class="muted tiny">Running on a server database.</p>';
  }
  document.addEventListener('click', function (e) {
    if (!e.target.closest || !e.target.closest('#dbSwitchBackBtn')) return;
    var b = e.target.closest('#dbSwitchBackBtn'), m = $('#dbBackMsg');
    ask('Run the site on its SQLite file again?', 'Switch back to SQLite', 'Anything written to ' + ((DB_SW && DB_SW.target) || 'the server database') + ' since the switch stays there and will not be on the site until you copy it back.').then(function (ok) {
      if (!ok) return;
      b.disabled = true; if (m) m.textContent = 'Switching back…';
      post('db_switch_back', {}).then(function (r) { var d = r.data || {};
        if (d.ok) { if (m) m.textContent = 'Done. The site is on its SQLite file again.'; setTimeout(loadDatabase, 600); }
        else { b.disabled = false; if (m) m.textContent = d.error || 'Could not switch back.'; }
      }).catch(function () { b.disabled = false; if (m) m.textContent = 'Network error — nothing changed. Try again.'; });
    });
  });

  (function wireDatabase() {
    var view = $('#databaseView'); if (!view) return;
    var msg = $('#dbMsg');
    function setMsg(t, kind) { msg.textContent = t || ''; msg.style.color = kind === 'err' ? 'var(--st-err)' : (kind === 'ok' ? 'var(--st-ok)' : ''); }
    function params() {
      return { driver: $('#db_driver').value, host: $('#db_host').value.trim(), port: $('#db_port').value.trim(),
        name: $('#db_name').value.trim(), user: $('#db_user').value.trim(), pass: $('#db_pass').value,
        apply_schema: $('#db_apply').checked, truncate: $('#db_truncate').checked };
    }
    // Default port follows the chosen driver unless the user typed one.
    $('#db_driver').addEventListener('change', function () {
      var p = $('#db_port'); if (!p.value || p.value === '3306' || p.value === '5432') p.value = this.value === 'pgsql' ? '5432' : '3306';
    });
    function busy(on) { ['dbTestBtn', 'dbDryBtn', 'dbMigrateBtn'].forEach(function (id) { $('#' + id).disabled = on; }); }
    function renderResult(d) {
      var wrap = $('#dbResult'); wrap.hidden = false;
      var rep = d.report || {};
      var rows = Object.keys(rep).map(function (t) {
        var r = rep[t]; var ok = r.ok;
        return '<tr><td>' + escapeHtml(t) + '</td><td class="db-n">' + (r.source | 0) + '</td><td class="db-n">' + (r.copied | 0)
          + '</td><td>' + (ok ? '<span class="db-ok">✓</span>' : '<span class="db-bad">✗</span>') + '</td></tr>';
      }).join('');
      $('#dbReport').innerHTML =
        '<p class="' + (d.ok ? 'db-note-ok' : 'db-note-bad') + '">' + escapeHtml(d.note || '') + '</p>'
        + (d.server ? '<p class="muted tiny">Target server: ' + escapeHtml(d.server) + '</p>' : '')
        + '<div class="sui-scroll"><table class="db-table sui-table" aria-label="Rows copied, table by table"><thead><tr><th scope="col">Table</th><th scope="col" class="db-n num">Source</th><th scope="col" class="db-n num">Copied</th><th scope="col"><span class="sr-only">Result</span></th></tr></thead><tbody>'
        + rows + '</tbody><tfoot><tr><td>' + (d.tables | 0) + ' tables</td><td></td><td class="db-n">' + (d.rows | 0) + '</td><td></td></tr></tfoot></table></div>';
      var envWrap = $('#dbEnvWrap');
      if (d.env && !d.dry_run && d.ok) { envWrap.hidden = false; $('#dbEnv').textContent = d.env; }
      else envWrap.hidden = true;
      $('#dbLog').textContent = d.log || '(no log)';
      wrap.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
    function run(action) {
      var p = params();
      if (!p.name) { setMsg('Enter the target database name.', 'err'); return; }
      busy(true); setMsg(action === 'db_test' ? 'Connecting…' : (p.dry_run ? 'Checking…' : 'Migrating… this can take a moment.'), '');
      post(action, p).then(function (r) {
        var d = r.data || {};
        if (action === 'db_test') {
          setMsg(d.ok ? ('Connected ✓ ' + (d.server ? '· ' + d.server : '')) : (d.error || 'Connection failed.'), d.ok ? 'ok' : 'err');
        } else {
          setMsg(d.ok ? (d.dry_run ? 'Dry run OK — review below.' : 'Migration verified ✓') : (d.error || 'Migration failed — see below.'), d.ok ? 'ok' : 'err');
          renderResult(d);
          loadDatabase();
        }
      }).catch(function () { setMsg('Network error — try again.', 'err'); })
        .finally(function () { busy(false); });
    }
    $('#dbRefresh').addEventListener('click', loadDatabase);
    $('#dbTestBtn').addEventListener('click', function () { run('db_test'); });
    $('#dbDryBtn').addEventListener('click', function () {
      var pp = params(); pp.dry_run = true;
      if (!pp.name) { setMsg('Enter the target database name.', 'err'); return; }
      busy(true); setMsg('Checking…', '');
      post('db_migrate', pp).then(function (r) {
        var d = r.data || {};
        setMsg(d.ok ? 'Dry run OK — review below.' : (d.error || 'Dry run failed — see below.'), d.ok ? 'ok' : 'err');
        renderResult(d);
      }).catch(function () { setMsg('Network error — try again.', 'err'); }).finally(function () { busy(false); });
    });
    /* Migrating in slices. The old handler posted db_migrate once and waited:
       on a shared host that request is stopped at 30s, which leaves the
       target part-filled and every retry refused because it is no longer
       empty. This begins a job and then asks for one slice at a time, so a
       timeout costs a slice instead of the migration. */
    function renderProgress(job) {
      var wrap = $('#dbResult'); wrap.hidden = false;
      var names = job.order || [];
      var done = 0, copied = 0, total = 0;
      var rows = names.map(function (t) {
        var r = (job.tables || {})[t] || {};
        total += (r.src | 0); copied += (r.copied | 0); if (r.done) done++;
        return '<tr><td>' + escapeHtml(t) + '</td><td class="db-n">' + (r.src | 0)
          + '</td><td class="db-n">' + (r.copied | 0) + '</td><td>'
          + (r.done ? '<span class="db-ok">✓</span>' : (r.copied ? '…' : '')) + '</td></tr>';
      }).join('');
      $('#dbReport').innerHTML =
        '<p class="' + (job.phase === 'error' ? 'db-note-bad' : 'db-note-ok') + '">'
          + escapeHtml(job.phase === 'error' ? ('Stopped: ' + (job.error || 'unknown error'))
            : (job.phase === 'done' ? 'Copied ' + copied + ' rows across ' + done + ' tables.'
              : 'Copying… ' + done + ' of ' + names.length + ' tables, ' + copied + ' of ' + total + ' rows.'))
          + '</p>'
        + ((job.skipped && job.skipped.length)
            ? '<p class="db-note-bad">Not in the target, so not copied: ' + escapeHtml(job.skipped.join(', '))
              + '. Tick “Create the tables first” and begin again.</p>' : '')
        + '<div class="sui-scroll"><table class="db-table sui-table" aria-label="Copy progress, table by table"><thead><tr><th scope="col">Table</th><th scope="col" class="db-n num">Rows</th><th scope="col" class="db-n num">Copied</th><th scope="col"><span class="sr-only">Progress</span></th></tr></thead><tbody>'
        + rows + '</tbody></table></div>';
    }

    /* Every table matches: offer the switch, or (where the host forbids the
       site saving its own settings) the lines to add by hand. */
    function offerSwitch(ok, pp) {
      var envWrap = $('#dbEnvWrap'), swWrap = $('#dbSwitchWrap');
      envWrap.hidden = true; swWrap.hidden = true;
      if (!ok) return;
      if (DB_SW && DB_SW.can_write && !DB_SW.host_chose) { swWrap.hidden = false; $('#dbSwitchMsg').textContent = ''; return; }
      envWrap.hidden = false;
      $('#dbEnv').textContent = 'AV_DB_DRIVER=' + pp.driver + '\nAV_DB_HOST=' + (pp.host || 'localhost')
        + '\nAV_DB_PORT=' + (pp.port || (pp.driver === 'pgsql' ? '5432' : '3306'))
        + '\nAV_DB_NAME=' + pp.name + '\nAV_DB_USER=' + pp.user
        + '\nAV_DB_PASS=your-password\nAV_DB_STRICT=1';
    }
    $('#dbSwitchBtn').addEventListener('click', function () {
      var pp = params(), btn = this, m = $('#dbSwitchMsg');
      if (!pp.name) { m.textContent = 'Enter the database details above.'; return; }
      ask('Switch the site to ' + pp.driver.toUpperCase() + ' database “' + pp.name + '” now?', 'Switch database',
        'New rows since the copy are carried across and every table is checked first. If anything does not match, nothing is switched.').then(function (ok) {
        if (!ok) return;
        btn.disabled = true; busy(true); m.textContent = 'Copying the newest rows and checking every table…';
        post('db_switch', pp).then(function (r) { var d = r.data || {};
          if (d.ok) {
            m.textContent = 'Switched. The site now runs on ' + d.target + (d.added ? ' (' + d.added + ' newest rows carried across)' : '') + '. Reload any open pages.';
            $('#db_pass').value = '';
            setTimeout(loadDatabase, 600);
          } else { btn.disabled = false; m.textContent = d.error || 'Nothing was switched.'; if (d.verify) renderVerify(d.verify); }
        }).catch(function () { btn.disabled = false; m.textContent = 'Network error — nothing was switched. Try again.'; })
          .finally(function () { busy(false); });
      });
    });

    function renderVerify(v) {
      var bad = (v.tables || []).filter(function (r) { return !r.ok; });
      $('#dbLog').textContent = (v.tables || []).map(function (r) {
        return (r.ok ? '✓ ' : '✗ ') + r.table + '  source ' + r.source + '  target ' + (r.target === null ? 'missing' : r.target);
      }).join('\n');
      return bad;
    }

    $('#dbMigrateBtn').addEventListener('click', function () {
      var pp = params();
      if (!pp.name) { setMsg('Enter the target database name.', 'err'); return; }
      ask('Copy all data into ' + pp.driver.toUpperCase() + ' database “' + pp.name + '” on ' + (pp.host || 'localhost') + '?', 'Copy all data',
        'This writes to the target only. The site keeps running as it is; you switch it once every table matches.').then(function (ok) {
        if (!ok) return;
        pp.replace = pp.truncate;
        busy(true); setMsg('Preparing…', '');

        /* Resuming is picking the job back up, NOT beginning a new one: a
           second begin would find rows in the target and refuse, which is the
           dead end an interrupted migration used to leave behind. */
        post('db_job_state', {}).then(function (r0) {
          var running = ((r0.data || {}).job) || null;
          if (running && running.phase === 'copy') {
            return ask('A migration into ' + (running.target || 'the target') + ' stopped part-way.', 'Carry on migrating',
              '“Carry on migrating” picks it up from where it stopped. “Leave it” changes nothing.', 'Leave it').then(function (ok) {
              if (!ok) { busy(false); return null; }
              renderProgress(running);
              return slice();
            });
          }
          return post('db_job_begin', pp).then(function (r) {
            var d = r.data || {};
            if (!d.ok) { setMsg(d.error || 'Could not start.', 'err'); return null; }
            renderProgress(d.job);
            return slice();
          });

          /* One slice per request until the job says it is finished. Each call
             is short enough to come back before the host cuts it off. */
          function slice() {
            return post('db_job_step', pp).then(function (r2) {
              var job = (r2.data || {}).job || {};
              renderProgress(job);
              if (job.phase === 'copy') {
                setMsg('Copying… keep this tab open.', '');
                return slice();
              }
              if (job.phase === 'error') { setMsg('Stopped: ' + (job.error || 'unknown error'), 'err'); return null; }
              setMsg('Copied. Verifying…', '');
              return post('db_job_verify', pp).then(function (r3) {
                var v = (r3.data || {}).verify || {};
                var bad = renderVerify(v);
                /* Behind is not wrong: on a live site the copy itself is logged
                   (and people keep using it), so the source gains rows while it
                   is copied. Those the switch carries across. Only a table the
                   target lacks, or holds MORE rows of, is a real mismatch. */
                var wrong = bad.filter(function (r) { return r.target === null || (r.target | 0) > (r.source | 0); });
                var behind = bad.length - wrong.length, newRows = bad.reduce(function (n, r) { return n + (wrong.indexOf(r) < 0 ? (r.source | 0) - (r.target | 0) : 0); }, 0);
                setMsg(v.ok ? 'Copied and checked ✓ every table matches.'
                  : (wrong.length ? (wrong.length + ' table(s) do not match — see the log below. Copy again with “Replace target tables” ticked.')
                    : ('Copied ✓ ' + newRows + ' row' + (newRows === 1 ? '' : 's') + ' added to the site since the copy began (in ' + behind + ' table' + (behind === 1 ? '' : 's') + ') will be carried across when you switch.')),
                  v.ok || !wrong.length ? 'ok' : 'err');
                offerSwitch(v.ok || !wrong.length, pp);
                loadDatabase();
                return null;
              });
            });
          }
        }).catch(function () {
          setMsg('Network error — nothing copied so far is lost. Press Migrate now again and it offers to carry on from where it stopped.', 'err');
        }).finally(function () { busy(false); });
      });
    });
  })();

  /* ---- Design studio (superadmin · brand accent) ---- */
  function renderBrandPreview() {
    var box = $('#brandPreview'); if (!box) return;
    var a = $('#br_accent').value, d = $('#br_deep').value;
    box.innerHTML =
      '<div class="brand-pv-swatches"><span style="background:' + a + ';color:' + inkOn(a) + '">Accent<br>' + escapeHtml(a) + '</span>'
      + '<span style="background:' + d + ';color:' + inkOn(d) + '">Deep<br>' + escapeHtml(d) + '</span></div>'
      + '<div class="brand-pv-demo">'
      + '<button class="bpv-btn" style="background:' + a + '">Primary button</button>'
      + '<span class="bpv-badge" style="background:' + a + '">Badge</span>'
      + '<span class="bpv-avatar" style="background:linear-gradient(135deg,' + a + ',' + d + ')">A</span>'
      + '<a class="bpv-link" style="color:' + d + '" href="#" onclick="return false">A sample link →</a>'
      + '</div>'
      + (contrastOnWhite(d) < 4.5 ? '<p class="bpv-warn">“Deep” is the colour links and small gold labels are written in. At '
         + contrastOnWhite(d).toFixed(1) + ':1 on white it is too light to read; choose a darker one (4.5:1 or more).</p>' : '');
  }
  function contrastOnWhite(hex) {
    var m = /^#?([0-9a-f]{6})$/i.exec(String(hex || '').trim()); if (!m) return 21;
    var v = parseInt(m[1], 16), ch = [v >> 16 & 255, v >> 8 & 255, v & 255].map(function (c) { c /= 255; return c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4); });
    return 1.05 / (0.2126 * ch[0] + 0.7152 * ch[1] + 0.0722 * ch[2] + 0.05);
  }
  function loadDesign() {
    api('brand_get').then(function (r) {
      var d = r.data || {}; var b = d.brand || d.defaults || {};
      $('#br_accent').value = /^#[0-9a-f]{6}$/i.test(b.accent) ? b.accent : '#f3b416';
      $('#br_deep').value = /^#[0-9a-f]{6}$/i.test(b.accent_deep) ? b.accent_deep : '#8f6606';
      renderBrandPreview();
    }).catch(renderBrandPreview);
  }
  (function wireDesign() {
    var v = $('#designView'); if (!v) return;
    $('#br_accent').addEventListener('input', renderBrandPreview);
    $('#br_deep').addEventListener('input', renderBrandPreview);
    $('#brandSave').addEventListener('click', function () {
      var msg = $('#brandMsg'), self = this; self.disabled = true; msg.textContent = 'Saving…'; msg.style.color = '';
      post('brand_save', { accent: $('#br_accent').value, accent_deep: $('#br_deep').value }).then(function (r) {
        var d = r.data || {}; msg.style.color = d.ok ? 'var(--st-ok)' : 'var(--st-err)';
        msg.textContent = d.ok ? 'Saved — reload any page to see the new brand.' : (d.error || 'Could not save.');
      }).catch(function () { msg.style.color = 'var(--st-err)'; msg.textContent = 'Network error.'; })
        .finally(function () { self.disabled = false; });
    });
    $('#brandReset').addEventListener('click', function () {
      ask('Reset the brand back to the default Afrovanguard gold?', 'Reset brand').then(function (ok) {
        if (!ok) return;
        var msg = $('#brandMsg');
        post('brand_save', { reset: true }).then(function (r) {
          if (r.data && r.data.ok) { $('#br_accent').value = '#f3b416'; $('#br_deep').value = '#b07e08'; renderBrandPreview(); msg.style.color = 'var(--st-ok)'; msg.textContent = 'Reset to default gold — reload to see it.'; }
          else { msg.style.color = 'var(--st-err)'; msg.textContent = (r.data && r.data.error) || 'Could not reset.'; }
        });
      });
    });
  })();

  /* ---- System / Health ---- */
  function loadSystem() {
    var box = $('#sysHealth'); box.innerHTML = '<p class="muted">Checking…</p>';
    var dot = { ok: 'var(--st-ok)', warn: 'var(--st-warn)', off: 'var(--st-err)', info: 'var(--st-info)' };
    api('sys_health').then(function (r) {
      if (!r.data || !r.data.ok) { box.innerHTML = '<p class="muted">Could not load.</p>'; return; }
      box.innerHTML = (r.data.groups || []).map(function (g) {
        return '<div style="margin:0 0 22px"><h2 style="font-family:var(--font-heading);font-size:20px;margin:0 0 8px">' + escapeHtml(g.group) + '</h2>' +
          (g.checks || []).map(function (c) {
            return '<div style="display:flex;align-items:center;gap:10px;padding:7px 2px;border-bottom:1px solid rgba(128,128,128,.15)">' +
              '<span style="width:10px;height:10px;border-radius:50%;flex:0 0 auto;background:' + (dot[c.state] || 'var(--st-info)') + '"></span>' +
              '<span style="font-weight:600;flex:0 0 230px">' + escapeHtml(c.label) + '</span>' +
              '<span style="color:#5b6472;font-size:13px">' + escapeHtml(c.detail || '') + '</span></div>';
          }).join('') + '</div>';
      }).join('');
    });
  }
  $('#sysRefreshBtn').addEventListener('click', loadSystem);
  if ($('#mailTestBtn')) {
    $('#mailTestBtn').addEventListener('click', function () {
      var btn = this, msg = $('#mailTestMsg');
      btn.disabled = true; msg.textContent = 'Sending…'; msg.style.color = '';
      post('mail_test', { to: $('#mailTestTo').value.trim() }).then(function (r) {
        var d = r.data || {};
        msg.style.color = d.ok ? 'var(--st-ok)' : 'var(--st-err)';
        var road = d.transport ? ' · sent by: ' + d.transport : '';
        var tried = (d.tried && d.tried.length) ? ' · tried: ' + d.tried.join(' → ') : '';
        var mode = d.mode ? ' · sending road: ' + d.mode : '';
        msg.textContent = d.ok ? ('✓ ' + (d.detail || 'Sent.') + ' (to ' + d.to + road + tried + mode + ')') : ('✗ ' + (d.error || d.detail || 'Failed.') + tried + mode);
      }).catch(function () { msg.style.color = 'var(--st-err)'; msg.textContent = 'Network error.'; })
        .finally(function () { btn.disabled = false; });
    });
  }
  /* The site's own Google Apps Script: set up, reachable, whose account, and
     how many recipients it may still mail today. Sends nothing. */
  if ($('#gasCheckBtn')) {
    $('#gasCheckBtn').addEventListener('click', function () {
      var btn = this, msg = $('#gasCheckMsg'), out = $('#gasCheckOut');
      btn.disabled = true; msg.textContent = 'Asking the script…'; msg.style.color = ''; out.innerHTML = '';
      post('mail_gas_check', {}).then(function (r) {
        var d = r.data || {};
        msg.style.color = d.ok ? 'var(--st-ok)' : 'var(--st-err)';
        msg.textContent = (d.ok ? '✓ ' : '✗ ') + (d.error || d.detail || (d.ok ? 'Working.' : 'Failed.'));
        var dot = function (on) { return '<span style="width:10px;height:10px;border-radius:50%;flex:0 0 auto;background:' + (on ? 'var(--st-ok)' : 'var(--st-err)') + '"></span>'; };
        var row = function (on, label, detail) {
          return '<div style="display:flex;align-items:center;gap:10px;padding:7px 2px;border-bottom:1px solid rgba(128,128,128,.15)">' + dot(on) +
            '<span style="font-weight:600;flex:0 0 160px">' + escapeHtml(label) + '</span>' +
            '<span style="color:#5b6472;font-size:13px">' + escapeHtml(detail) + '</span></div>';
        };
        if (d.configured === undefined) return;
        out.innerHTML =
          row(!!d.configured, 'Configured', d.configured ? 'URL and secret set' : (d.url_set ? 'secret missing' : 'no web-app URL')) +
          row(!!d.reachable, 'Reachable', d.reachable ? 'the script answered' : (d.configured ? 'no answer from the script' : '—')) +
          row(!!d.account, 'Sends as', d.account || '—') +
          row(d.remaining !== null && d.remaining !== undefined && d.remaining > 0, 'Allowance left today',
              (d.remaining === null || d.remaining === undefined) ? '—' : (d.remaining + ' recipient' + (d.remaining === 1 ? '' : 's'))) +
          row(true, 'Sending road', d.mode || 'auto');
      }).catch(function () { msg.style.color = 'var(--st-err)'; msg.textContent = 'Network error.'; })
        .finally(function () { btn.disabled = false; });
    });
  }

  /* ---- boot ---- */
  /* ---- Diary moderation (member public-journal submissions) ---- */
  function modRowHTML(e) {
    var body = String(e.body || '');
    return '<div class="inbox-row mod-row" data-id="' + e.id + '"><div style="flex:1">'
      + '<strong>' + escapeHtml(e.title || '(untitled)') + '</strong>'
      + (e.kind === 'event' ? ' <span class="badge published">Event</span>' : ' <span class="badge draft">Journal</span>')
      + '<div class="inbox-meta">' + escapeHtml(e.author_name || '') + ' · ' + escapeHtml(e.author_email || '') + ' · ' + escapeHtml(e.entry_date || '') + '</div>'
      + '<p class="inbox-note" style="white-space:pre-wrap">' + escapeHtml(body.length > 800 ? body.slice(0, 799) + '…' : body) + '</p>'
      + '<div class="mod-actions" style="display:flex;gap:8px;margin-top:10px">'
      + '<button class="btn btn-primary btn-sm mod-approve" data-id="' + e.id + '">Approve &amp; publish</button>'
      + '<button class="btn btn-outline btn-sm mod-reject" data-id="' + e.id + '">Reject</button>'
      + '</div></div></div>';
  }
  /* The tab badge counts BOTH queues. Two numbers in one tab would send an
     editor to look at submissions when it was a comment that was waiting. */
  var modCounts = { entries: 0, comments: 0 };
  function setModBadge() {
    var n = modCounts.entries + modCounts.comments, b = $('#modBadge');
    if (!b) return;
    if (n > 0) { b.textContent = n; b.hidden = false; } else { b.hidden = true; }
    var cb = $('#modCommentsBadge');
    if (cb) { if (modCounts.comments > 0) { cb.textContent = modCounts.comments; cb.hidden = false; } else { cb.hidden = true; } }
  }
  function refreshModBadge() {
    api('mod_queue').then(function (r) { modCounts.entries = (r.data && r.data.ok && r.data.entries) ? r.data.entries.length : 0; setModBadge(); }).catch(function () {});
    api('dc_queue').then(function (r) { modCounts.comments = (r.data && r.data.ok) ? (r.data.count || 0) : 0; setModBadge(); }).catch(function () {});
  }

  /* ---- Diary comments awaiting review ---- */
  function dcRowHTML(c) {
    var body = String(c.body || '');
    var flagged = c.reports > 0;
    return '<div class="inbox-row dcm-row" data-id="' + c.id + '"><div style="flex:1">'
      + '<strong>' + escapeHtml(c.name || '(no name)') + '</strong>'
      + (c.is_reply ? ' <span class="badge draft">Reply</span>' : '')
      + (flagged ? ' <span class="dcm-flag">Reported ' + c.reports + '×</span>' : '')
      + '<div class="inbox-meta">' + escapeHtml(c.article_title || '(entry gone)') + ' · ' + escapeHtml(c.created_at || '')
      + (c.article_slug ? ' · <a href="' + escapeHtml(c.url) + '" target="_blank" rel="noopener">Open the entry</a>' : '') + '</div>'
      + '<p class="inbox-note dcm-body">' + escapeHtml(body.length > 1200 ? body.slice(0, 1199) + '…' : body) + '</p>'
      + '<div class="mod-actions" style="display:flex;gap:8px;margin-top:10px">'
      + '<button class="btn btn-primary btn-sm dc-publish" data-id="' + c.id + '">Publish</button>'
      + '<button class="btn btn-outline btn-sm dc-remove" data-id="' + c.id + '">Remove</button>'
      + '</div></div></div>';
  }
  function loadDiaryComments() {
    var box = $('#modComments'); if (!box) return Promise.resolve();
    box.innerHTML = '<p class="muted">Loading…</p>';
    return api('dc_queue').then(function (r) {
      var d = r.data || {}, rows = (d.ok && d.comments) || [];
      modCounts.comments = d.count || rows.length; setModBadge();
      box.innerHTML = rows.length ? rows.map(dcRowHTML).join('') : emptyHtml('No comments waiting.');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load the comments.</p>'; });
  }
  (function () {
    var box = $('#modComments'); if (!box) return;
    box.addEventListener('click', function (e) {
      var pub = e.target.closest('.dc-publish'), rem = e.target.closest('.dc-remove');
      var btn = pub || rem; if (!btn) return;
      btn.disabled = true;
      post(pub ? 'dc_publish' : 'dc_remove', { id: btn.getAttribute('data-id') }).then(function (r) {
        if (r.data && r.data.ok) { toast(pub ? 'Comment published.' : 'Comment removed.'); loadDiaryComments(); }
        else { btn.disabled = false; toast((r.data && r.data.error) || 'Could not update that comment.'); }
      }).catch(function () { btn.disabled = false; toast('Network error'); });
    });
  })();

  function loadModeration() {
    var box = $('#modList'); box.innerHTML = '<p class="muted">Loading…</p>';
    loadDiaryComments();
    return api('mod_queue').then(function (r) {
      var d = r.data || {}, rows = (d.ok && d.entries) || [];
      modCounts.entries = rows.length; setModBadge();
      box.innerHTML = rows.length ? rows.map(modRowHTML).join('') : emptyHtml('Nothing awaiting review right now.');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load the queue.</p>'; });
  }
  (function () {
    var box = $('#modList'); if (!box) return;
    box.addEventListener('click', function (e) {
      var ap = e.target.closest('.mod-approve'), rj = e.target.closest('.mod-reject');
      if (ap) {
        ap.disabled = true;
        post('mod_approve', { id: ap.getAttribute('data-id') }).then(function (r) {
          if (r.data && r.data.ok) { toast('Published to the Diary.'); loadModeration(); }
          else { ap.disabled = false; toast((r.data && r.data.error) || 'Could not approve.'); }
        });
      } else if (rj) {
        var note = prompt('Optional note (why this wasn’t approved):') || '';
        post('mod_reject', { id: rj.getAttribute('data-id'), note: note }).then(function (r) {
          if (r.data && r.data.ok) { toast('Entry rejected.'); loadModeration(); }
          else { toast((r.data && r.data.error) || 'Could not reject.'); }
        });
      }
    });
  })();

  /* ---- Sign-in illustrations (admin-managed + schedulable) ---- */
  var artRows = [];
  function setArtImage(url) {
    $('#art_image').value = url || '';
    var pv = $('#artPreview');
    if (url) { pv.style.backgroundImage = "url('" + url.replace(/'/g, '') + "')"; pv.classList.add('has'); pv.innerHTML = ''; }
    else { pv.style.backgroundImage = ''; pv.classList.remove('has'); pv.innerHTML = '<span>No image yet</span>'; }
  }
  function artScheduleFields() {
    var k = $('#art_kind').value;
    $('#artAnnual').hidden = k !== 'annual';
    $('#artRange').hidden = k !== 'range';
  }
  function artScheduleText(a) {
    if (a.schedule_kind === 'annual') return 'Holiday · ' + (a.start_md || '?') + ' → ' + (a.end_md || '?') + ' (yearly)';
    if (a.schedule_kind === 'range') return 'Range · ' + (a.start_date || '?') + ' → ' + (a.end_date || '?');
    return 'Always — year-round';
  }
  function artRowHTML(a, live) {
    var on = live.indexOf(Number(a.id)) !== -1;
    return '<div class="entry-row" data-id="' + a.id + '">'
      + '<div class="entry-thumb" style="background-image:url(\'' + String(a.image_url).replace(/'/g, '') + '\')"></div>'
      + '<div class="entry-info"><div class="entry-title">' + escapeHtml(a.label || '(untitled)')
      + (on ? ' <span class="badge published">Showing now</span>' : '') + '</div>'
      + '<div class="entry-meta">' + escapeHtml(artScheduleText(a)) + ' · ' + (Number(a.active) ? 'Active' : 'Hidden') + '</div></div>'
      + '<div class="entry-ops">'
      + '<button class="btn btn-outline btn-sm art-toggle" data-id="' + a.id + '">' + (Number(a.active) ? 'Hide' : 'Activate') + '</button>'
      + '<button class="btn btn-outline btn-sm danger art-del" data-id="' + a.id + '">Delete</button>'
      + '</div></div>';
  }
  function loadArt() {
    var box = $('#artList'); box.innerHTML = '<p class="muted">Loading…</p>';
    return api('art_list').then(function (r) {
      var d = r.data || {}; artRows = (d.ok && d.art) || []; var live = d.today || [];
      box.innerHTML = artRows.length
        ? artRows.map(function (a) { return artRowHTML(a, live); }).join('')
        : emptyHtml('No illustrations yet — the sign-in page falls back to any committed art, then the brand gradient.');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load.</p>'; });
  }
  function artFormPayload() {
    return {
      image_url: $('#art_image').value, label: $('#art_label').value.trim(),
      schedule_kind: $('#art_kind').value, active: $('#art_active').checked ? 1 : 0,
      start_md: $('#art_start_md').value.trim(), end_md: $('#art_end_md').value.trim(),
      start_date: $('#art_start_date').value, end_date: $('#art_end_date').value
    };
  }
  /* ---- Sign-in security policy ---- */
  function apReflect(p) {
    if (!p) return;
    document.querySelectorAll('#authPolicyForm [data-ap]').forEach(function (el) {
      var k = el.getAttribute('data-ap');
      if (el.type === 'checkbox') el.checked = !!p[k]; else el.value = p[k];
    });
  }
  function loadAuthPolicy() {
    if (!$('#authPolicyForm')) return;
    api('auth_policy_get').then(function (r) {
      var d = r.data || {}; if (!d.ok) return;
      apReflect(d.policy);
      var note = $('#apGoogleNote');
      if (note) note.textContent = d.google_configured ? '— configured' : '— not set up: add the OAuth client ID and secret under Setup → Google sign-in & Workspace';
    });
  }
  if ($('#signinView')) {
    $('#apSave').addEventListener('click', function () {
      var policy = {};
      document.querySelectorAll('#authPolicyForm [data-ap]').forEach(function (el) {
        var k = el.getAttribute('data-ap');
        policy[k] = el.type === 'checkbox' ? el.checked : el.value;
      });
      var btn = this; btn.disabled = true;
      post('auth_policy_save', { policy: policy }).then(function (r) {
        if (r.data && r.data.ok) { apReflect(r.data.policy); toast('Security settings saved.'); }
        else toast((r.data && r.data.error) || 'Could not save.');
      }).catch(function () { toast('Network error.'); }).finally(function () { btn.disabled = false; });
    });
    $('#art_kind').addEventListener('change', artScheduleFields);
    $('#artUploadBtn').addEventListener('click', function () { $('#artFile').click(); });
    $('#artFile').addEventListener('change', function () {
      if (!this.files || !this.files[0]) return;
      toast('Uploading…');
      uploadFile(this.files[0]).then(function (r) {
        if (r.data && r.data.ok) { setArtImage(r.data.url); toast('Image uploaded.'); }
        else toast((r.data && r.data.error) || 'Upload failed.');
      }).catch(function () { toast('Upload failed.'); });
    });
    $('#artSaveBtn').addEventListener('click', function () {
      var p = artFormPayload();
      if (!p.image_url) { toast('Upload an image first.'); return; }
      this.disabled = true;
      post('art_save', p).then(function (r) {
        if (r.data && r.data.ok) {
          toast('Saved.');
          setArtImage(''); $('#art_label').value = ''; $('#art_kind').value = 'always'; artScheduleFields(); $('#art_active').checked = true;
          loadArt();
        } else toast((r.data && r.data.error) || 'Could not save.');
      }).catch(function () { toast('Network error.'); }).finally(function () { $('#artSaveBtn').disabled = false; });
    });
    $('#artList').addEventListener('click', function (e) {
      var tg = e.target.closest('.art-toggle'), dl = e.target.closest('.art-del');
      if (tg) {
        var a = artRows.filter(function (x) { return String(x.id) === tg.getAttribute('data-id'); })[0]; if (!a) return;
        post('art_save', {
          id: a.id, image_url: a.image_url, label: a.label, schedule_kind: a.schedule_kind,
          active: Number(a.active) ? 0 : 1, start_md: a.start_md, end_md: a.end_md, start_date: a.start_date, end_date: a.end_date
        }).then(function () { loadArt(); });
      } else if (dl) {
        ask('Delete this illustration?', 'Delete illustration').then(function (ok) {
          if (ok) post('art_delete', { id: dl.getAttribute('data-id') }).then(function () { toast('Deleted.'); loadArt(); });
        });
      }
    });
  }

  function memAuditHTML(a) {
    return '<div class="inbox-row"><strong>' + escapeHtml(a.action) + '</strong> ' + escapeHtml(a.target || '')
      + (a.detail ? ' <span class="muted">(' + escapeHtml(a.detail) + ')</span>' : '')
      + '<div class="inbox-meta">' + escapeHtml(String(a.created_at || '')) + '</div></div>';
  }
  /* ---- Summit (DNS seat claims) ---- */
  var sumT;
  function sumFilters() {
    return 'q=' + encodeURIComponent($('#sumQ').value.trim()) + '&mail=' + $('#sumMail').value;
  }
  function sumRowHTML(r) {
    var emailed = String(r.notified_at || '') !== '';
    var meta = [r.phone, r.location, r.organisation, r.pillar].filter(Boolean).map(escapeHtml).join(' · ');
    return '<div class="sum-row' + (emailed ? '' : ' is-unsent') + '">'
      + '<div class="sum-who">'
        + '<strong>' + escapeHtml(r.name) + '</strong>'
        + '<a href="mailto:' + escapeHtml(r.email) + '">' + escapeHtml(r.email) + '</a>'
        + (meta ? '<span class="muted tiny">' + meta + '</span>' : '')
        + (r.message ? '<span class="sum-msg">' + escapeHtml(r.message) + '</span>' : '')
      + '</div>'
      + '<div class="sum-seats"><span>' + (parseInt(r.seats, 10) || 1) + '</span><span class="muted tiny">seat' + ((parseInt(r.seats, 10) || 1) === 1 ? '' : 's') + '</span></div>'
      + '<div class="sum-mail">'
        + (emailed
            ? '<span class="pill pill-ok">Emailed</span>'
            : '<span class="pill pill-warn">Not emailed</span>'
              + (r.notify_error ? '<span class="muted tiny">' + escapeHtml(r.notify_error) + '</span>' : ''))
        + '<button class="btn btn-outline btn-xs sum-resend" data-id="' + escapeHtml(r.id) + '">'
        + (emailed ? 'Resend' : 'Send') + '</button>'
      + '</div>'
      + '<div class="sum-when muted tiny">' + escapeHtml(String(r.created_at || '').slice(0, 16).replace('T', ' ')) + '</div>'
      + '</div>';
  }
  function loadSummit() {
    var box = $('#sumList'); if (!box) return;
    box.innerHTML = '<p class="muted">Loading…</p>';
    return api('summit_list&' + sumFilters()).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load seat claims.</p>'; return; }
      var st = d.stats || {}, rows = d.rows || [];
      $('#sumCounts').innerHTML =
          '<div class="sum-count"><b>' + (st.registrations || 0) + '</b><span>claims</span></div>'
        + '<div class="sum-count"><b>' + (st.seats || 0) + '</b><span>seats</span></div>'
        + '<div class="sum-count"><b>' + (st.emailed || 0) + '</b><span>emailed</span></div>'
        + '<div class="sum-count' + (st.unemailed ? ' is-warn' : '') + '"><b>' + (st.unemailed || 0) + '</b><span>not emailed</span></div>';
      // The one thing a blank "Emailed" column cannot tell you on its own.
      var alert = $('#sumMailAlert'), mailOff = d.mail && d.mail.configured === false;
      alert.hidden = !mailOff;
      if (mailOff) {
        alert.innerHTML = 'Email delivery is not configured, so no confirmation can go out. '
          + 'Set <code>SMTP_HOST</code>, <code>SMTP_USERNAME</code> and <code>AV_SMTP_PASSWORD</code>, check it under '
          + '<b>System → Email</b>, then send the unsent confirmations from here.';
      }
      $('#sumResendAll').hidden = !st.unemailed;
      $('#sumResendAll').textContent = 'Send ' + st.unemailed + ' unsent confirmation' + (st.unemailed === 1 ? '' : 's');
      var badge = $('#sumBadge');
      if (badge) { badge.hidden = !st.unemailed; badge.textContent = st.unemailed || ''; }
      box.innerHTML = rows.length ? rows.map(sumRowHTML).join('')
        : emptyHtml('No seat claims yet.');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load seat claims.</p>'; });
  }
  if ($('#summitView')) {
    $('#sumQ').addEventListener('input', function () { clearTimeout(sumT); sumT = setTimeout(loadSummit, 280); });
    $('#sumMail').addEventListener('change', loadSummit);
    $('#sumExport').addEventListener('click', function () { window.open(API + '?action=summit_export&' + sumFilters(), '_blank'); });
    $('#sumResendAll').addEventListener('click', function () {
      var b = this; b.disabled = true;
      post('summit_resend_failed', {}).then(function (r) {
        toast((r.data && r.data.detail) || 'Done.'); loadSummit();
      }).catch(function () { toast('Network error.'); }).finally(function () { b.disabled = false; });
    });
    $('#sumList').addEventListener('click', function (e) {
      var b = e.target.closest('.sum-resend'); if (!b) return;
      b.disabled = true;
      post('summit_resend', { id: b.getAttribute('data-id') }).then(function (r) {
        toast((r.data && r.data.detail) || 'Done.'); loadSummit();
      }).catch(function () { toast('Network error.'); }).finally(function () { b.disabled = false; });
    });
  }

  /* ---- Members: the member desk (lib/MemberRoster.php) ----
     Dashboard, roster, import, duplicates and one member's whole record.
     Every write is validated on the server and refused in words; an import is
     a dry run until the dry run that was read is applied. */
  var memRoles = ['learner', 'member', 'mentor', 'instructor', 'coordinator', 'admin'], memLevels = ['O', 'A', 'B', 'C', 'D', 'E', 'F', 'G'], memT, memPage = 1, memOpen = 0, memFormats = [];
  var memSel = {}, memPageIds = [], memTotal = 0, memMember = null;
  /* Dues — not the same as being an Afrovanguard member: a learner can pay
     dues and stay a learner, and a member can have none. */
  var MS_LABEL = { lifetime: 'Lifetime dues', current: 'Dues paid', due_soon: 'Dues due soon', lapsed: 'Dues lapsed', cancelled: 'Dues ended by the office', never: 'Never paid dues', member: 'Paying dues', none: 'No dues', owing: 'Behind on dues', obliged: 'Owe dues' };
  function memFill(sel, list, keep, label) {
    var el = $(sel); if (!el) return;
    var v = keep !== undefined ? keep : el.value;
    el.innerHTML = list.map(function (x) { return '<option value="' + escapeHtml(x) + '">' + escapeHtml(label ? label(x) : x) + '</option>'; }).join('');
    if (v) el.value = v;
  }
  function memErrors(box, r) {
    var el = $(box); if (!el) return;
    var errs = (r && r.errors) ? Object.keys(r.errors).map(function (k) { return r.errors[k]; }) : (r && r.error ? [r.error] : []);
    el.hidden = !errs.length; el.innerHTML = errs.map(escapeHtml).join('<br>');
  }
  function memChip(n, label) { return '<span class="mem-chip"><b>' + (n || 0) + '</b> ' + escapeHtml(label) + '</span>'; }
  function memTab(which) {
    if (!routing && views.members && !views.members.hidden) setHash('members', which, true);
    document.querySelectorAll('.subtab[data-mv]').forEach(function (b) { b.classList.toggle('active', b.getAttribute('data-mv') === which); });
    document.querySelectorAll('.mem-pane').forEach(function (p) { p.hidden = p.getAttribute('data-pane') !== which; });
    if (which === 'dash') loadMemDash();
    if (which === 'roster') loadMemRoster();
    if (which === 'roles') loadMemRoles();
    if (which === 'verify') loadMemVerify();
    if (which === 'centres') loadMemCentres();
    if (which === 'approvals') loadApprovals();
    if (which === 'import') { loadMemFormats(); miRuns(); }
    if (which === 'dups') loadMemDups();
    if (which === 'volunteers') { loadVolProjects(); vsStatus(); }
    if (which === 'offline') loadOffline();
    if (which === 'bdaypay') loadBdayPay();
    if (which === 'bdaywish') loadBdayWish();
    if (which === 'profrev') loadProfRev();
    if (which === 'dues') { loadDues(); loadAcademyMembership(); }
  }
  function loadMembers() { memTab(($('.subtab[data-mv].active') || { getAttribute: function () { return 'dash'; } }).getAttribute('data-mv')); }

  /* The member dashboard, like NGG's: four rows of tiles, each one a list. */
  var MEM_SEGMENTS = { active: 'Active', suspended: 'Suspended', dormant: 'Active, not signed in for 60 days', joined30: 'Joined in the last 30 days', joined365: 'Joined in the last 12 months',
    fined: 'Have been fined', fines_owed: 'Owe a fine', fines_cleared: 'Fined, nothing owing', level_raised: 'Level raised in the last 12 months', review_open: 'Promotion awaiting a decision',
    att_low: 'Attendance under 70% (90 days)', often_late: 'Late 3 or more times (30 days)', att_strong: 'Attendance 90%+ and on time (90 days)',
    followup_due: 'Follow-up due or late', followup_open: 'Being followed up' };
  function memTile(n, label, attrs, sub) {
    return '<button class="ov-card" ' + (attrs || 'disabled') + '><span class="ov-card-num">' + n + '</span><span class="ov-card-label">' + escapeHtml(label) + '</span>'
      + (sub ? '<span class="ov-card-sub">' + escapeHtml(sub) + '</span>' : '') + '</button>';
  }
  function naira(n) { return '₦' + Number(n || 0).toLocaleString('en-NG'); }
  function memTilesHTML(d) {
    var b = d.dashboard || {}, g = b.segments || {}, f = b.fines || {}, du = b.dues || {};
    var seg = function (k, label, sub) { return memTile(g[k] || 0, label, 'data-seg="' + k + '"', sub); };
    var dues = function (k, label, sub) { return memTile(du[k] || 0, label, 'data-ms="' + k + '"', sub); };
    return '<h2 class="mem-tiles-h">Membership</h2><div class="ov-grid mem-tiles">'
      + memTile(d.total || 0, 'Members', 'data-all="1"', 'Afrovanguard members — learners are not counted')
      + seg('active', 'Active') + seg('suspended', 'Suspended') + seg('dormant', 'Dormant', 'active, not signed in for 60 days')
      + seg('joined30', 'Joined · 30 days') + seg('joined365', 'Joined · 12 months')
      + memTile(b.vanguards || 0, 'NextGen Vanguards', 'data-kind="ngv"')
      + memTile(d.learners || 0, 'Academy learners', 'data-kind="learner"', 'not members')
      + '</div>'
      /* Evaluation: who to call, who to commend — from the gate, judged only on 5+ counted days. */
      + '<h2 class="mem-tiles-h">Attendance and follow-up</h2><div class="ov-grid mem-tiles">'
      + seg('att_low', 'Attendance under 70%', 'last 90 days') + seg('often_late', 'Late 3+ times', 'last 30 days')
      + seg('att_strong', 'Attending and on time', '90%+ · last 90 days')
      + seg('followup_due', 'Follow-ups due', 'due today or late') + seg('followup_open', 'Being followed up', 'an admin is on it')
      + '</div><p class="mem-tiles-note">Judged only for somebody with at least 5 counted days at the gate. Open a member for their whole record: attendance, commitments, level, fines and dues, and their NextGen Vanguard programme if they are on it.</p>'
      + '<h2 class="mem-tiles-h">Fines</h2><div class="ov-grid mem-tiles">'
      + seg('fined', 'Fined', (f.count || 0) + ' fine' + (f.count === 1 ? '' : 's') + ' in all')
      + seg('fines_owed', 'Owe a fine', naira(f.owing_ngn) + ' outstanding')
      + seg('fines_cleared', 'Fined, nothing owing', 'paid or waived')
      + '</div><p class="mem-tiles-note">Fines imposed to date: <b>' + naira(f.imposed_ngn) + '</b>, of which <b>' + naira(f.owing_ngn) + '</b> is still owed. Voided fines are not counted. Fines are issued and settled on the <a href="/academy/ngv/fines.php">NGV fines desk</a>.</p>'
      + '<h2 class="mem-tiles-h">Dues</h2><div class="ov-grid mem-tiles">'
      + dues('member', 'Paying dues', 'any account — a learner can pay') + dues('due_soon', 'Due within 30 days')
      + dues('lapsed', 'Lapsed') + dues('lifetime', 'Lifetime') + dues('cancelled', 'Ended by the office')
      + dues('owing', 'Behind on dues', naira(du.owing_ngn) + ' owed · ' + (du.owing_months || 0) + ' month' + (du.owing_months === 1 ? '' : 's'))
      + dues('obliged', 'Owe dues', 'members from level ' + ((du.rules || {}).from_level || 'O') + ' up, not NGV')
      + memTile(naira(du.received_12m_ngn), 'Dues received', '', 'last 12 months')
      + memTile((b.offline || {}).held || 0, 'Offline payments to check', 'data-offline="1"', 'held — not credited')
      + '</div><p class="mem-tiles-note">Members owe dues every month' + ((du.rules || {}).enabled === false ? ' — <b>switched off</b>' : ' at ' + naira((du.rules || {}).monthly_ngn) + ' a month or ' + naira((du.rules || {}).annual_ngn) + ' a year') + '. Learners may pay them too, to open paid courses; paying changes nobody’s access level. Set the rules under Members → Dues.</p>'
      + '<h2 class="mem-tiles-h">Progression</h2><div class="ov-grid mem-tiles">'
      + seg('level_raised', 'Level raised', 'last 12 months') + seg('review_open', 'Promotion to decide', 'open reviews')
      + '</div>';
  }

  function loadMemDash() {
    $('#memTiles').innerHTML = '<p class="muted">Loading…</p>';
    api('roster_overview').then(function (r) {
      var d = r.data || {}; if (!d.ok) { $('#memTiles').innerHTML = '<p class="muted">Could not load the dashboard. <button class="btn btn-outline btn-sm" id="memDashRetry">Retry</button></p>'; return; }
      $('#memTiles').innerHTML = memTilesHTML(d);
      $('#memCounts').innerHTML = '<span class="muted tiny">By status and access level:</span> '
        + Object.keys(d.by_status || {}).map(function (k) { return memChip(d.by_status[k], k); }).join('')
        + Object.keys(d.by_role || {}).map(function (k) { return memChip(d.by_role[k], k); }).join('');
      var max = Math.max.apply(null, (d.joined || []).map(function (m) { return m.joined; }).concat([1]));
      $('#memJoined').innerHTML = (d.joined || []).map(function (m) {
        return '<span class="h' + Math.min(100, Math.max(5, Math.round(m.joined / max * 20) * 5)) + '" title="' + escapeHtml(m.month) + ': ' + m.joined + ' joined"><i>' + escapeHtml(m.month.slice(5)) + '</i></span>';
      }).join('');
      var q = d.quality || {}, keys = Object.keys(q);
      $('#memQuality').innerHTML = keys.length ? '<div class="mem-quality">' + keys.map(function (k) {
        return '<a href="#" data-missing="' + escapeHtml(k) + '"><span>' + escapeHtml(q[k].label) + '</span><b>' + q[k].n + '</b></a>';
      }).join('') + '</div>' : emptyHtml('Nothing to fix.', 'Every record is complete.');
      var c = d.by_centre || {};
      $('#memCentres').innerHTML = Object.keys(c).map(function (k) { return '<div class="mem-card-row"><span>' + escapeHtml(k) + '</span><b class="ml-auto">' + c[k] + '</b></div>'; }).join('') || emptyHtml('No centres recorded.');
    });
    api('ngv_intake').then(function (r) {
      var w = (r.data && r.data.waiting) || [];
      $('#memIntake').hidden = !w.length;
      $('#memIntakeList').innerHTML = w.map(function (x) {
        return '<div class="mem-try" data-ngg="' + escapeHtml(x.ngg_member_id) + '"><span><b>' + escapeHtml(x.name) + '</b> <span class="muted tiny">' + escapeHtml(x.ngg_member_id) + ' · ' + escapeHtml(x.detail) + '</span></span>'
          + (x.status === 'needs_consent'
            ? '<input type="text" placeholder="parent or guardian" aria-label="Guardian who consented for ' + escapeHtml(x.name) + '"><select aria-label="How they consented"><option value="signed_form">Signed form</option><option value="in_person">In person</option><option value="phone">Phone call</option><option value="email">Email</option></select><button class="btn btn-primary btn-sm mem-intake-consent">Record consent</button></div>'
            : '<input type="email" placeholder="their email" value="' + escapeHtml(x.email || '') + '" aria-label="Email for ' + escapeHtml(x.name) + '"><button class="btn btn-primary btn-sm mem-intake-go">Create account</button></div>');
      }).join('');
    });
    api('mem_list').then(function (r) {
      var d = r.data || {};
      $('#memAudit').innerHTML = (d.audit || []).length ? d.audit.map(memAuditHTML).join('') : emptyHtml('No activity yet.');
    });
  }

  function memRowHTML(m) {
    var badges = (m.ngv ? ' <span class="badge published" title="Enrolled in NextGen Vanguard, or holds an NGV ID card">NGV</span>' : '')
      + (m.volunteer ? ' <span class="badge published" title="On the volunteer roster, a team, NGG\'s volunteer list or the People page">Volunteer</span>' : '')
      + (m.status === 'suspended' ? ' <span class="badge draft">suspended</span>' : '')
      + (m.membership && m.membership !== 'none' ? ' <span class="badge ' + (m.membership === 'due_soon' ? 'draft' : 'published') + '" title="' + escapeHtml(m.paid_through ? 'Paid through ' + String(m.paid_through).slice(0, 10) : 'Does not expire') + '">' + escapeHtml(MS_LABEL[m.membership]) + '</span>' : '')
      + (m.owes && m.owes.months > 0 ? ' <span class="badge mem-owes" title="' + escapeHtml(m.owes.months + ' month' + (m.owes.months === 1 ? '' : 's') + ' of dues owed since ' + m.owes.since) + '">Owes ' + escapeHtml(naira(m.owes.amount_ngn)) + '</span>' : '');
    var meta = [m.email, m.phone, m.centre, 'level ' + (m.level || 'O'), m.role].filter(Boolean).map(escapeHtml).join(' · ');
    return '<div class="entry-row mem-row" data-id="' + m.id + '">'
      + '<input type="checkbox" class="mem-pick" data-id="' + m.id + '"' + (memSel[m.id] ? ' checked' : '') + ' aria-label="Choose ' + escapeHtml(m.name || 'member') + '">'
      + '<div class="entry-info"><div class="entry-title">' + escapeHtml(m.name || '(no name)') + badges + '</div>'
      + '<div class="entry-meta">' + meta + '</div>'
      + (m.work_roles || m.about ? '<div class="entry-meta mem-row-roles">' + (m.work_roles ? String(m.work_roles).split(/\s*,\s*/).map(function (r) { return '<span class="mem-role-tag">' + escapeHtml(r) + '</span>'; }).join('') : '<span class="muted">No work role</span>')
          + (m.about ? ' <span class="mem-row-about">' + escapeHtml(String(m.about).slice(0, 120)) + '</span>' : '') + '</div>' : '')
      + '<div class="entry-meta">' + (m.card ? 'Gate card <code>' + escapeHtml(m.card) + '</code>' : '<b>No gate card</b>') + ' · joined ' + escapeHtml(String(m.joined_on || m.created_at || '').slice(0, 10)) + '</div></div>'
      + '<div class="entry-ops"><select class="mem-row-act" data-id="' + m.id + '" aria-label="Act on ' + escapeHtml(m.name || 'this member') + '"><option value="">Actions…</option>' + memActionOptions('row') + '</select>'
      + '<button class="btn btn-outline btn-sm mem-open" data-id="' + m.id + '">Open</button></div></div>';
  }
  function loadMemRoster() {
    var box = $('#memList'); if (!box) return;
    var qs = ['q=' + encodeURIComponent($('#memQ').value.trim()), 'role=' + $('#memRole').value, 'status=' + $('#memStatus').value,
              'kind=' + $('#memKind').value, 'volunteer=' + $('#memVolunteer').value, 'missing=' + $('#memMissing').value, 'membership=' + $('#memMembership').value, 'segment=' + $('#memSegment').value, 'work_role=' + encodeURIComponent($('#memWorkRole').value), 'centre=' + encodeURIComponent($('#memCentre').value), 'level=' + encodeURIComponent($('#memLevel').value), 'sort=' + $('#memSort').value,
              'dir=' + ($('#memSort').value === 'name' ? 'asc' : 'desc'), 'page=' + memPage].join('&');
    box.innerHTML = '<p class="muted">Loading…</p>';
    api('roster_list&' + qs).then(function (r) {
      var d = r.data || {}; if (!d.ok) { box.innerHTML = '<p class="muted">Could not load.</p>'; return; }
      memRoles = d.roles || memRoles; memLevels = d.levels || memLevels;
      if ($('#memRole').options.length <= 1) { var o = $('#memRole').value; $('#memRole').innerHTML = '<option value="">All access levels</option>' + memRoles.map(function (x) { return '<option>' + escapeHtml(x) + '</option>'; }).join(''); $('#memRole').value = o; }
      box.innerHTML = (d.members || []).length ? d.members.map(memRowHTML).join('') : '<p class="muted">' + (d.total === 0 && !$('#memQ').value ? 'No members yet. Add one, or import a spreadsheet.' : 'Nobody matches these filters.') + '</p>';
      memPageIds = (d.members || []).map(function (m) { return +m.id; }); memTotal = d.total; memBulkSync();
      if ($('#memLevel').options.length <= 1) { var lv = $('#memLevel').value; $('#memLevel').innerHTML = '<option value="">Any level</option>' + memLevels.map(function (x) { return '<option value="' + escapeHtml(x) + '">Level ' + escapeHtml(x) + '</option>'; }).join(''); $('#memLevel').value = lv; }
      memChipsDraw(); $('#memExport').href = API + '?action=roster_export&' + memFilterQs();
      var pages = Math.max(1, Math.ceil(d.total / d.page_size));
      $('#memPager').innerHTML = pages > 1 ? '<button class="btn btn-outline btn-sm" data-pg="' + (memPage - 1) + '"' + (memPage <= 1 ? ' disabled' : '') + '>← Previous</button>'
        + '<span class="muted">Page ' + memPage + ' of ' + pages + ' · ' + d.total + ' members</span>'
        + '<button class="btn btn-outline btn-sm" data-pg="' + (memPage + 1) + '"' + (memPage >= pages ? ' disabled' : '') + '>Next →</button>' : '<span class="muted">' + d.total + ' member' + (d.total === 1 ? '' : 's') + '</span>';
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load the roster. <button class="btn btn-outline btn-sm" id="memRetry">Retry</button></p>'; });
  }
  /* The filters in force, each a chip that removes itself — as NGG's roster has them. */
  var MEM_FILTERS = [['#memQ', 'Search'], ['#memRole', 'Access'], ['#memStatus', 'Status'], ['#memKind', 'Accounts'], ['#memWorkRole', 'Role'], ['#memCentre', 'Centre'], ['#memLevel', 'Level'],
                     ['#memVolunteer', 'Volunteers'], ['#memMissing', 'Missing'], ['#memSegment', 'List'], ['#memMembership', 'Dues']];
  function memChipsDraw() {
    var box = $('#memChips'); if (!box) return;
    var on = MEM_FILTERS.filter(function (f) { var el = $(f[0]); return el && el.value; });
    box.innerHTML = on.map(function (f) {
      var el = $(f[0]), txt = el.tagName === 'SELECT' ? (el.selectedOptions[0] || {}).textContent : el.value;
      return '<button type="button" class="mem-fchip" data-clear="' + f[0] + '" aria-label="Remove the filter ' + escapeHtml(f[1] + ': ' + txt) + '">' + escapeHtml(f[1]) + ': <b>' + escapeHtml(txt) + '</b> ✕</button>';
    }).join('') + (on.length > 1 ? '<button type="button" class="mem-fchip mem-fchip--all" data-clear="*">Clear all</button>' : '');
  }
  /* Centres come from the office's list (lib/Centres.php): every centre to
     filter by, only the open ones to put somebody in. */
  var CENTRES = { all: [], open: [] };
  function memCentresFill() {
    return api('roster_centres').then(function (r) {
      CENTRES = { all: (r.data && r.data.centres) || [], open: (r.data && r.data.open) || [] };
      var el = $('#memCentre'), keep = el.value;
      el.innerHTML = '<option value="">Any centre</option>' + CENTRES.all.map(function (c) { return '<option value="' + escapeHtml(c) + '">' + escapeHtml(c) + '</option>'; }).join('');
      el.value = keep;
      document.querySelectorAll('select[data-centre-pick]').forEach(function (s) { centrePick(s, s.value); });
    }).catch(function () {});
  }
  /* A picker of the open centres — and the member's own, even if it has since been retired. */
  function centrePick(sel, current) {
    if (!sel) return;
    var list = CENTRES.open.slice();
    if (current && list.indexOf(current) < 0) list.push(current);
    sel.innerHTML = '<option value="">No centre</option>' + list.map(function (c) {
      return '<option value="' + escapeHtml(c) + '">' + escapeHtml(c) + (CENTRES.open.indexOf(c) < 0 ? ' (retired)' : '') + '</option>';
    }).join('');
    sel.value = current || '';
  }

  /* ── Approvals: an admin's sensitive acts, waiting for a second person ── */
  /* The badge counts both: admins' acts and members' requests. */
  function approvalsBadge() {
    return Promise.all([api('approvals_list&status=pending'), api('member_requests_list&status=pending')]).then(function (x) {
      var n = ((x[0].data && x[0].data.pending) || 0) + ((x[1].data && x[1].data.pending) || 0), b = $('#apprBadge');
      if (b) { b.hidden = !n; b.textContent = n; }
    }).catch(function () {});
  }
  var MREQ_WORDS = { pending: 'Waiting', approved: 'Approved', rejected: 'Not approved', withdrawn: 'Withdrawn', deciding: 'Being decided' };
  function loadMemberRequests() {
    var box = $('#mreqList'); if (!box) return;
    var st = ($('#apprStatus') || {}).value || 'pending';
    if (['pending', 'approved', 'rejected', 'withdrawn', 'all'].indexOf(st) < 0) st = 'all';
    api('member_requests_list&status=' + encodeURIComponent(st)).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load members’ requests. <button type="button" class="btn btn-outline btn-sm" data-mreq-retry>Try again</button></p>'; return; }
      var rows = d.requests || [];
      box.innerHTML = rows.length ? rows.map(function (q) {
        return '<div class="appr-row" data-mreq="' + q.id + '">'
          + '<div class="appr-main"><div class="appr-sum">' + escapeHtml(q.summary) + '</div>'
          + '<div class="muted tiny">' + escapeHtml(q.member.email) + (q.member.centre ? ' · at ' + escapeHtml(q.member.centre) : '') + ' · ' + escapeHtml(String(q.created_at).slice(0, 16)) + ' UTC</div>'
          + (q.reason ? '<div class="muted tiny">Why: ' + escapeHtml(q.reason) + '</div>' : '')
          + (q.outcome ? '<div class="muted tiny">' + escapeHtml(q.outcome) + '</div>' : '') + '</div>'
          + '<div class="appr-ops"><span class="badge ' + (q.status === 'pending' ? 'draft' : q.status === 'approved' ? 'published' : '') + '">' + escapeHtml(MREQ_WORDS[q.status] || q.status) + '</span>'
          + (q.status === 'pending' ? '<button type="button" class="btn btn-primary btn-sm" data-mreq-do="approve">Approve</button><button type="button" class="btn btn-outline btn-sm" data-mreq-do="reject">Reject</button>' : '')
          + '<button type="button" class="btn btn-outline btn-sm mem-open" data-id="' + q.member.id + '">Open record</button>'
          + '</div></div>';
      }).join('') : '<p class="muted">' + (st === 'pending' ? 'No member is waiting for an answer.' : 'No requests here.') + '</p>';
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load members’ requests. <button type="button" class="btn btn-outline btn-sm" data-mreq-retry>Try again</button></p>'; });
  }
  /* What members picked when joining (lib/MemberPicks.php, ADR 0086). */
  var pickTypes = {};
  function loadPicks() {
    var box = $('#pickList'); if (!box) return;
    api('member_picks').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load what members picked. <button type="button" class="btn btn-outline btn-sm" data-pick-retry>Try again</button></p>'; return; }
      pickTypes = d.types || {};
      var typeSel = '<label class="fld"><span>Volunteers as</span><select data-pick-type>' + Object.keys(pickTypes).map(function (k) { return '<option value="' + escapeHtml(k) + '"' + (k === 'general' ? ' selected' : '') + '>' + escapeHtml(pickTypes[k]) + '</option>'; }).join('') + '</select></label>';
      var row = function (kind, q, what, extra) {
        var yes = kind === 'idea' ? 'Take up idea' : kind === 'role' ? 'Confirm role' : kind === 'post' ? 'Show post to members' : 'Confirm project';
        var no = kind === 'idea' ? 'Decline idea' : kind === 'role' ? 'Decline role' : kind === 'post' ? 'Decline post' : 'Decline project';
        return '<div class="appr-row" data-pick-kind="' + kind + '" data-pick-id="' + q.id + '"><div class="appr-main"><div class="appr-sum">' + what + '</div>'
          + '<div class="muted tiny">' + escapeHtml(q.member.name) + ' · ' + escapeHtml(q.member.email) + ' · ' + escapeHtml(String(q.created_at).slice(0, 16)) + ' UTC</div>' + (extra || '') + '</div>'
          + '<div class="appr-ops"><button type="button" class="btn btn-primary btn-sm" data-pick-do="yes">' + yes + '</button><button type="button" class="btn btn-outline btn-sm" data-pick-do="no">' + no + '</button></div></div>';
      };
      var h = (d.roles || []).map(function (q) { return row('role', q, 'Asks to serve as <b>' + escapeHtml(q.title) + '</b>', q.duties ? '<div class="muted tiny">' + escapeHtml(q.duties) + '</div>' : ''); }).join('')
        + (d.projects || []).map(function (q) { return row('project', q, 'Volunteers for <b>' + escapeHtml(q.project_name) + '</b> in ' + escapeHtml(q.session_label), typeSel); }).join('')
        + (d.ideas || []).map(function (q) { return row('idea', q, (q.kind === 'improvement' ? 'Proposes an improvement: <b>' : 'Proposes a project: <b>') + escapeHtml(q.title) + '</b>', '<div class="muted tiny">' + escapeHtml(q.summary) + '</div>'); }).join('')
        + (d.posts || []).map(function (q) { return row('post', q, escapeHtml(q.kind_label) + ' (' + escapeHtml(q.category_label) + (q.skill_label ? ', ' + escapeHtml(q.skill_label) : '') + '): <b>' + escapeHtml(q.title) + '</b>', q.body ? '<div class="muted tiny">' + escapeHtml(q.body) + '</div>' : ''); }).join('');
      box.innerHTML = h || '<p class="muted">Nothing is waiting.</p>';
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load what members picked. <button type="button" class="btn btn-outline btn-sm" data-pick-retry>Try again</button></p>'; });
  }
  var APPR_WORDS = { pending: 'Waiting', approved: 'Approved', rejected: 'Not approved', failed: 'Approved, could not run', withdrawn: 'Withdrawn', expired: 'Expired', running: 'Running' };
  function loadApprovals() {
    loadMemberRequests(); loadPicks();
    var box = $('#apprList'); if (!box) return;
    var st = ($('#apprStatus') || {}).value || 'pending';
    box.innerHTML = '<p class="muted">Loading…</p>';
    api('approvals_list&status=' + encodeURIComponent(st)).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load the requests. <button type="button" class="btn btn-outline btn-sm" data-appr-retry>Try again</button></p>'; return; }
      var b = $('#apprBadge'); if (b) { b.hidden = !d.pending; b.textContent = d.pending; }
      var rows = d.approvals || [];
      box.innerHTML = rows.length ? rows.map(function (a) {
        return '<div class="appr-row" data-id="' + a.id + '">'
          + '<div class="appr-main"><div class="appr-sum">' + escapeHtml(a.summary) + '</div>'
          + '<div class="muted tiny">Asked by ' + escapeHtml(a.mine ? 'you' : a.requester) + ' · ' + escapeHtml(String(a.created_at).slice(0, 16)) + ' UTC'
          + (a.decided_by && a.status !== 'pending' ? ' · ' + escapeHtml(APPR_WORDS[a.status] || a.status) + ' by ' + escapeHtml(a.decided_by) : '') + '</div>'
          + (a.reason ? '<div class="muted tiny">Why: ' + escapeHtml(a.reason) + '</div>' : '')
          + (a.outcome ? '<div class="muted tiny">' + escapeHtml(a.outcome) + '</div>' : '') + '</div>'
          + '<div class="appr-ops"><span class="badge ' + (a.status === 'pending' ? 'draft' : a.status === 'approved' ? 'published' : '') + '">' + escapeHtml(APPR_WORDS[a.status] || a.status) + '</span>'
          + (a.can_decide ? '<button type="button" class="btn btn-primary btn-sm" data-appr="approve">Approve</button><button type="button" class="btn btn-outline btn-sm" data-appr="reject">Reject</button>' : '')
          + (a.mine && a.status === 'pending' ? '<button type="button" class="btn btn-outline btn-sm" data-appr="withdraw">Withdraw</button>' : '')
          + (a.mine && a.status === 'pending' ? '<span class="muted tiny">Waiting for a second admin</span>' : '')
          + '</div></div>';
      }).join('') : '<p class="muted">' + (st === 'pending' ? 'Nothing is waiting for approval.' : 'No requests here.') + '</p>';
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load the requests. <button type="button" class="btn btn-outline btn-sm" data-appr-retry>Try again</button></p>'; });
  }

  function centreSaid(t, bad) { var m = $('#centreMsg'); if (m) { m.textContent = t || ''; m.classList.toggle('is-bad', !!bad); } }
  function loadMemCentres() {
    var box = $('#memCentresList'); if (!box) return;
    api('centres_list').then(function (r) {
      var cs = (r.data && r.data.centres) || [];
      if (!r.data || !r.data.ok) { box.innerHTML = '<p class="muted">Could not load the centres. <button type="button" class="btn btn-outline btn-sm" data-centre-retry>Try again</button></p>'; return; }
      /* Once CACENTRE's list has arrived it decides the places: no adding here,
         and a linked centre's name and status are changed there. */
      var cac = r.data.cacentre || null;
      $('#centreCacNote').hidden = !cac; $('#centreNew').hidden = !!cac; $('#centreCodeHelp').hidden = !!cac;
      $('#centreCacWhen').textContent = cac && cac.at ? 'Last update from CACENTRE: ' + String(cac.at).replace('T', ' ').slice(0, 16) + ' UTC.' : '';
      box.innerHTML = cs.length ? '<div class="mem-centres">' + cs.map(function (c) {
        var retired = c.status !== 'active', linked = !!c.cac_id;
        return '<form class="mem-centre-row' + (retired ? ' is-retired' : '') + '" data-id="' + c.id + '">'
          + '<label class="fld"><span>Centre' + (linked ? ' · from CACENTRE' : '') + '</span><input name="name" maxlength="60" value="' + escapeHtml(c.name) + '" required' + (linked ? ' readonly aria-describedby="centreCacNote"' : '') + ' /></label>'
          + '<label class="fld"><span>Code</span><input name="code" class="mem-centre-code" maxlength="8" value="' + escapeHtml(c.code) + '" required /></label>'
          + '<div class="mem-centre-ops">'
          + '<button type="button" class="btn btn-outline btn-sm" data-centre-members="' + escapeHtml(c.name) + '">' + c.members + ' member' + (c.members === 1 ? '' : 's') + '</button>'
          + (retired ? '<span class="badge draft">Retired</span>' : '')
          + (linked ? '<span class="badge">CACENTRE</span>' : (cac ? '<span class="badge draft">Not a CACENTRE location</span>' : ''))
          + '<button type="submit" class="btn btn-primary btn-sm">Save</button>'
          + (linked ? '' : '<button type="button" class="btn btn-outline btn-sm" data-centre-status="' + (retired ? 'active' : 'retired') + '" data-name="' + escapeHtml(c.name) + '">' + (retired ? 'Reopen' : 'Retire') + '</button>'
          + '<button type="button" class="btn btn-outline btn-sm" data-centre-del data-n="' + c.members + '" data-name="' + escapeHtml(c.name) + '">Delete</button>')
          + '</div></form>';
      }).join('') + '</div>' : emptyHtml('No centres yet.', 'Add the first above — Egbeda, Ayobo…');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load the centres. <button type="button" class="btn btn-outline btn-sm" data-centre-retry>Try again</button></p>'; });
  }
  /* One member's activity and notes, in the drawer. */
  function memNotesLoad(id) {
    $('#mdNotes').innerHTML = ''; $('#mdActivity').innerHTML = '<span class="muted">…</span>';
    api('member_notes&id=' + id).then(function (r) {
      var d = r.data || {}; if (!d.ok || +memOpen !== +id) return;
      var a = d.activity || {}, day = function (x) { return x ? String(x).slice(0, 10) : 'never'; };
      $('#mdActivity').innerHTML = '<div class="mem-act-grid">'
        + '<div><b>' + escapeHtml(day(a.last_login)) + '</b><span>last signed in</span></div>'
        + '<div><b>' + (a.tasks_open || 0) + '</b><span>tasks open</span></div>'
        + '<div><b>' + (a.tasks_done_90 || 0) + '</b><span>tasks finished · 90 days</span></div>'
        + '<div><b>' + (a.visits_30 || 0) + '</b><span>gate visits · 30 days' + (a.last_visit ? ' (last ' + escapeHtml(a.last_visit) + ')' : '') + '</span></div>'
        /* Use of the site itself (lib/MemberVisits.php): sign-ins alone hid members who stay signed in. */
        + (a.online ? '<div><b>' + escapeHtml(a.online.last_seen ? String(a.online.last_seen).slice(0, 16) + ' UTC' : 'never') + '</b><span>last seen on the site</span></div>'
          + '<div><b>' + (a.online.days_30 || 0) + '</b><span>days on the site · 30 days (' + (a.online.pages_30 || 0) + ' pages)</span></div>' : '')
        + '</div>'
        + (a.online && a.online.sections && a.online.sections.length ? '<p class="muted tiny md-online">Used most: ' + a.online.sections.map(function (x) { return escapeHtml(x.section) + ' (' + x.days + ' day' + (x.days === 1 ? '' : 's') + ')'; }).join(' · ') + '</p>' : '')
        + (a.online && a.online.recent && a.online.recent.length ? '<details class="md-online"><summary class="tiny">The last ' + a.online.recent.length + ' active day' + (a.online.recent.length === 1 ? '' : 's') + '</summary><ul class="tiny md-online-days">'
          + a.online.recent.map(function (r) { return '<li>' + escapeHtml(r.day) + ' · ' + escapeHtml(r.from) + '–' + escapeHtml(r.to) + ' UTC · ' + r.pages + ' page' + (r.pages === 1 ? '' : 's') + (r.sections.length ? ' · ' + r.sections.map(escapeHtml).join(', ') : '') + '</li>'; }).join('') + '</ul></details>' : '');
      memNotesDraw(d.notes || [], d.me || '');
    });
  }
  function memNotesDraw(notes, me) {
    $('#mdNotes').innerHTML = notes.length ? notes.map(function (n) {
      var fresh = (Date.now() - Date.parse(String(n.at).replace(' ', 'T') + 'Z')) < 864e5;
      return '<div class="mem-note"><p>' + escapeHtml(n.body).replace(/\n/g, '<br>') + '</p><span class="muted tiny">' + escapeHtml(n.author) + ' · ' + escapeHtml(String(n.at).slice(0, 16)) + ' UTC'
        + (fresh && n.author === me ? ' · <button type="button" class="linklike" data-note-del="' + n.id + '">take it back</button>' : '') + '</span></div>';
    }).join('') : '<p class="muted tiny">No notes yet.</p>';
    $('#mdNotes').setAttribute('data-me', me);
  }

  function memFilterQs() {
    return ['q=' + encodeURIComponent($('#memQ').value.trim()), 'role=' + $('#memRole').value, 'status=' + $('#memStatus').value,
            'kind=' + $('#memKind').value, 'volunteer=' + $('#memVolunteer').value, 'missing=' + $('#memMissing').value, 'membership=' + $('#memMembership').value, 'segment=' + $('#memSegment').value, 'work_role=' + encodeURIComponent($('#memWorkRole').value), 'centre=' + encodeURIComponent($('#memCentre').value), 'level=' + encodeURIComponent($('#memLevel').value)].join('&');
  }

  /* ── Many members at once ──
     The count is read before the confirm, and the server's per-row verdicts
     are reported as they are: a run where some were refused is partial. */
  function memSelIds() { return Object.keys(memSel).map(Number); }
  /* ── One declaration per member action ──
     The bulk bar and each row's menu are drawn from this list and run through
     one runner (memRunAction), so an action and its bulk twin cannot drift
     into asking differently or doing different things — NGG's rule
     (components.jsx runAdminAction). `value` names the input an action
     needs; `warn` is said before it runs; `bulkHidden` / `rowHidden` keep it
     off one surface. The server decides who may: lib/MemberRoster::bulk. */
  var MEMBER_ACTIONS = [
    { id: 'status:active', label: 'Reactivate' },
    { id: 'status:suspended', label: 'Suspend', warn: 'They are signed out, and their gate pass stops at the door.' },
    { id: 'centre', label: 'Set centre…', value: 'centre' },
    { id: 'level', label: 'Set level…', value: 'level' },
    { id: 'membership_grant', label: 'Give months of dues (waiver or reason)…', value: 'months' },
    { id: 'membership_cancel', label: 'End dues…', value: 'reason' },
    { id: 'volunteer_add', label: 'Make volunteers', rowLabel: 'Make a volunteer', value: 'project', warn: 'Each gets the Volunteer dashboard and a notification.' },
    { id: 'volunteer_remove', label: 'Remove from volunteers', warn: 'They leave their volunteer teams; their hours stay on record.' },
    { id: 'work_role_add', label: 'Give a work role…', value: 'role' },
    { id: 'work_role_remove', label: 'Take away a work role…', value: 'role' }
  ];
  function memAction(id) { return MEMBER_ACTIONS.filter(function (a) { return a.id === id; })[0] || null; }
  function memActionOptions(surface) {
    return MEMBER_ACTIONS.filter(function (a) { return !(surface === 'bulk' ? a.bulkHidden : a.rowHidden); })
      .map(function (a) { return '<option value="' + escapeHtml(a.id) + '">' + escapeHtml(surface === 'row' && a.rowLabel ? a.rowLabel : a.label) + '</option>'; }).join('');
  }
  /* The one runner. Never throws; per-row verdicts win over the top-level ok. */
  function memRunAction(id, ids, value, dry) {
    var action = id, v = value || {};
    if (id.indexOf('status:') === 0) { action = 'status'; v = { status: id.slice(7) }; }
    return post('roster_bulk', { ids: ids, action: action, value: v, dry_run: !!dry }).then(function (r) {
      var d = r.data || {};
      if (dry) return d;
      if (d.code === 'approval_pending') { approvalsBadge(); return { ran: false, queued: true, ok: 0, failed: 0, error: d.error, summary: d.summary, results: [] }; }
      if (!d.ok) return { ran: false, ok: 0, failed: ids.length, error: d.error || 'Refused.', results: [] };
      return { ran: true, ok: d.applied, unchanged: d.unchanged, failed: d.refused, partial: !!d.partial, results: d.results || [] };
    }).catch(function () { return { ran: false, ok: 0, failed: ids.length, error: 'Network error — nothing was changed.', results: [] }; });
  }
  function memRunSummary(res) {
    if (res.queued) return '<p class="mem-bulk-sum mem-queued"><b>Sent for approval</b> — ' + escapeHtml(res.summary || '') + '. Nothing changes until a second admin approves it in Approvals.</p>';
    if (!res.ran) return '<div class="mem-errors">' + escapeHtml(res.error) + '</div>';
    var refused = res.results.filter(function (x) { return x.outcome === 'refused'; });
    return '<p class="mem-bulk-sum"><b>' + (res.partial ? 'Partly done' : 'Done') + '</b> — ' + res.ok + ' changed · ' + (res.unchanged || 0) + ' already so · ' + res.failed + ' refused</p>'
      + refused.slice(0, 50).map(function (x) { return '<div class="muted tiny">↳ ' + escapeHtml((x.name || '#' + x.id) + ': ' + x.error) + '</div>'; }).join('');
  }

  function memBulkSync() {
    var n = memSelIds().length;
    $('#memBulk').hidden = n === 0;
    $('#memBulkCount').textContent = n + ' chosen';
    var all = $('#memBulkAll');
    all.hidden = !(n > 0 && memTotal > n && n >= memPageIds.length);
    all.textContent = 'Choose all ' + memTotal + ' matching';
    var onPage = memPageIds.filter(function (i) { return memSel[i]; }).length, sp = $('#memSelPage');
    sp.checked = memPageIds.length > 0 && onPage === memPageIds.length;
    sp.indeterminate = onPage > 0 && onPage < memPageIds.length;
    var sel = $('#memBulkAction');
    if (sel.options.length < 2) sel.insertAdjacentHTML('beforeend', memActionOptions('bulk'));
    var a = sel.value, v = $('#memBulkValue'), decl = memAction(a) || {};
    v.hidden = ['centre', 'level', 'months', 'reason'].indexOf(decl.value) < 0;
    $('#memBulkProject').hidden = $('#memBulkType').hidden = a !== 'volunteer_add';
    $('#memBulkRole').hidden = a.indexOf('work_role_') !== 0;
    if (a.indexOf('work_role_') === 0) roleFill('#memBulkRole', 'Choose the role');
    if (a === 'volunteer_add') volFillPickers('#memBulkProject', '#memBulkType');
    v.placeholder = a === 'centre' ? 'Centre name' : a === 'level' ? 'Level (' + memLevels.join(', ') + ')' : a === 'membership_grant' ? 'Months, then a reason: 12 Scholarship' : 'Why these memberships end';
    $('#memBulkGo').disabled = !a || n === 0;
  }
  /* A row's menu: the same action, for one member. One that needs a value
     chooses that member alone and hands the action to the bulk bar, where its
     value is asked for; one that does not runs here, through the same runner. */
  document.addEventListener('change', function (e) {
    var s = e.target.closest('.mem-row-act'); if (!s || !s.value) return;
    var id = +s.getAttribute('data-id'), decl = memAction(s.value); s.value = '';
    if (!decl) return;
    if (decl.value) {
      memSel = {}; memSel[id] = true;
      document.querySelectorAll('.mem-pick').forEach(function (c) { c.checked = +c.getAttribute('data-id') === id; });
      $('#memBulkAction').value = decl.id; memBulkSync();
      var first = ['#memBulkValue', '#memBulkRole', '#memBulkProject'].map(function (q) { return $(q); }).filter(function (el) { return el && !el.hidden; })[0];
      $('#memBulk').scrollIntoView({ block: 'nearest' }); if (first) first.focus();
      return;
    }
    var name = (s.closest('.mem-row') && s.closest('.mem-row').querySelector('.entry-title')) ? s.closest('.mem-row').querySelector('.entry-title').firstChild.textContent : 'this member';
    var verb = decl.label.replace(/…$/, '');
    ask(verb + ' — ' + name + '?', verb, decl.warn || '').then(function (ok) {
      if (!ok) return;
      s.disabled = true;
      memRunAction(decl.id, [id]).then(function (res) {
        s.disabled = false;
        var one = res.results[0] || {};
        if (res.queued) toast(res.error);
        else if (!res.ran) toast(res.error, false);
        else if (one.outcome === 'refused') toast(one.error || 'Refused.', false);
        else { toast(one.outcome === 'unchanged' ? 'Already so.' : 'Done.'); loadMemRoster(); }
      });
    });
  });

  function memBulkRun() {
    var ids = memSelIds(), n = ids.length, a = $('#memBulkAction').value, raw = $('#memBulkValue').value.trim(), action = a, value = {};
    if (a.indexOf('status:') === 0) { action = 'status'; value.status = a.slice(7); }
    else if (a === 'centre') value.centre = raw;
    else if (a === 'level') value.level = raw;
    else if (a === 'membership_grant') { var m = raw.match(/^(\d+)\s*(.*)$/); if (!m) { toast('Start with the number of months, e.g. "12 Scholarship".'); return; } value.months = +m[1]; value.note = m[2]; if (/^waiver$/i.test(m[2])) { value.method = 'waiver'; value.note = ''; } }
    else if (a === 'membership_cancel') value.note = raw;
    else if (a.indexOf('work_role_') === 0) { value.role = $('#memBulkRole').value; if (!value.role) { toast('Choose the work role.'); return; } }
    else if (a === 'volunteer_add') { value.project_id = +$('#memBulkProject').value; value.type = $('#memBulkType').value; if (!value.project_id) { toast('Choose the expression or programme they volunteer on.'); return; } }
    /* The count is read before the confirm, so a list refreshing underneath
       cannot change what was agreed to. */
    var decl = memAction(a) || { label: a };
    var b = $('#memBulkGo'); b.disabled = true;
    /* A dry run first (audit finding 16): the same checks, nothing written, so
       the confirm says what WILL happen — how many change, how many are already
       so, how many are refused and why — not just how many were chosen. */
    memRunAction(a, ids, value, true).then(function (d) {
      d = d || {};
      if (!d.ok) { b.disabled = false; $('#memBulkResult').innerHTML = '<div class="mem-errors">' + escapeHtml(d.error || 'Refused.') + '</div>'; return; }
      var refused = (d.results || []).filter(function (x) { return x.outcome === 'refused'; });
      $('#memBulkResult').innerHTML = '<p class="mem-bulk-sum"><b>Would</b> change ' + d.applied + ' · already so ' + d.unchanged + ' · refused ' + d.refused + '</p>'
        + refused.slice(0, 50).map(function (x) { return '<div class="muted tiny">↳ ' + escapeHtml((x.name || '#' + x.id) + ': ' + x.error) + '</div>'; }).join('');
      if (!d.applied) { b.disabled = false; toast('Nothing would change.'); return; }
      var verb = decl.label.replace(/…$/, '');
      return ask(verb + ' — ' + d.applied + ' of ' + n + ' account' + (n === 1 ? '' : 's') + ' would change'
          + (d.unchanged ? ', ' + d.unchanged + ' already so' : '') + (d.refused ? ', ' + d.refused + ' refused (listed below)' : '') + '.',
          verb + ' — ' + d.applied + ' account' + (d.applied === 1 ? '' : 's'), decl.warn || '').then(function (ok) {
        if (!ok) { b.disabled = false; return; }
        memRunAction(a, ids, value).then(function (res) {
          $('#memBulkResult').innerHTML = memRunSummary(res);
          if (res.ran) { memSel = {}; loadMemRoster(); }
          b.disabled = false; memBulkSync();
        });
      });
    }).catch(function () { b.disabled = false; toast('Network error — nothing was changed.'); });
  }

  /* ── One member's membership ── */
  function msHTML(ms) {
    if (!ms) return '';
    var when = function (x) { return x ? String(x).slice(0, 10) : ''; };
    var line = ms.state === 'lifetime' ? 'Lifetime dues — never expire' + (ms.since ? ' (since ' + when(ms.since) + ')' : '')
      : ms.state === 'current' || ms.state === 'due_soon' ? 'Dues paid through <b>' + when(ms.paid_through) + '</b>' + (ms.state === 'due_soon' ? ' — due in ' + ms.days_left + ' day' + (ms.days_left === 1 ? '' : 's') : '')
      : ms.state === 'lapsed' ? 'Dues lapsed' + (ms.paid_through ? ' on ' + when(ms.paid_through) : '')
      : ms.state === 'cancelled' ? 'Dues ended by the office' + (ms.ended && ms.ended.at ? ' on ' + when(ms.ended.at) + ' by ' + escapeHtml(ms.ended.by) : '') + (ms.ended && ms.ended.note ? ' — “' + escapeHtml(ms.ended.note) + '”' : '')
      : 'Never paid dues';
    var ar = ms.arrears || {};
    var owe = ar.months > 0
      ? '<p class="mem-ms-owe">Behind by <b>' + ar.months + ' month' + (ar.months === 1 ? '' : 's') + '</b> since ' + when(ar.since) + ': <b>' + naira(ar.amount_ngn) + '</b> owed. Recording dues covers the oldest month first.</p>'
      : '<p class="muted tiny">' + escapeHtml(ar.why || '') + (ar.owes && ar.next_due ? ' Next due ' + when(ar.next_due) + '.' : '') + '</p>';
    return '<p class="mem-ms-line">' + line + '</p>' + owe + '<p class="muted tiny">Dues paid to date: ₦' + Number(ms.total_paid_ngn || 0).toLocaleString('en-NG') + ' in ' + ms.payments + ' payment' + (ms.payments === 1 ? '' : 's') + (ms.last_paid_at ? ' · last ' + when(ms.last_paid_at) : '') + '</p>';
  }
  function loadMemMembership() {
    if (!memOpen) return;
    api('roster_membership&id=' + memOpen).then(function (r) {
      var d = r.data || {}; if (!d.ok) { $('#mdMembership').innerHTML = '<p class="muted">Could not load the membership.</p>'; return; }
      var ms = d.membership;
      $('#mdMembership').innerHTML = msHTML(ms);
      $('#msLifetime').hidden = ms.state === 'lifetime';
      $('#msEnd').hidden = !ms.member;
      $('#msReinstate').hidden = ms.state !== 'cancelled';
      $('#msGrant').hidden = ms.state === 'lifetime';
      var sel = $('#ms_method'); if (sel.options.length <= 1) sel.innerHTML += (d.methods || []).map(function (x) { return '<option>' + escapeHtml(x) + '</option>'; }).join('');
      var rows = (d.memberships || []).map(function (m) {
        return '<div class="mem-ev">' + escapeHtml(String(m.started_at).slice(0, 10)) + ' → ' + escapeHtml(m.expires_at ? String(m.expires_at).slice(0, 10) : 'no expiry')
          + ' · <b>' + escapeHtml(m.status) + '</b>' + (m.source ? ' · ' + escapeHtml(m.source) : '') + (m.granted_by ? ' · by ' + escapeHtml(m.granted_by) : '')
          + (m.note ? '<div class="muted tiny">' + escapeHtml(m.note) + '</div>' : '') + (m.ended_at ? '<div class="muted tiny">ended ' + escapeHtml(String(m.ended_at).slice(0, 10)) + ' by ' + escapeHtml(m.ended_by) + '</div>' : '') + '</div>';
      }).concat((d.payments || []).map(function (p) {
        return '<div class="mem-ev">₦' + Number(p.amount_ngn).toLocaleString('en-NG') + ' · ' + escapeHtml(p.provider) + ' · ' + escapeHtml(p.status) + ' · ' + escapeHtml(String(p.paid_at || p.created_at).slice(0, 10)) + ' <code>' + escapeHtml(p.reference) + '</code>' + (p.recorded_by ? ' · recorded by ' + escapeHtml(p.recorded_by) : '') + '</div>';
      }));
      $('#mdMsHistory').innerHTML = rows.join('') || emptyHtml('No dues have ever been recorded.');
    }).catch(function () { $('#mdMembership').innerHTML = '<p class="muted">Could not load the membership.</p>'; });
    loadMemOnsite();
    api('roster_timeline&id=' + memOpen).then(function (r) {
      var ev = (r.data && r.data.events) || [];
      $('#mdTimeline').innerHTML = ev.length ? ev.map(function (e) {
        return '<div class="mem-ev"><b>' + escapeHtml(e.what) + '</b>' + (e.detail ? ' — ' + escapeHtml(e.detail) : '') + '<div class="muted tiny">' + escapeHtml(String(e.at).slice(0, 16)) + ' · ' + escapeHtml(e.by) + '</div></div>';
      }).join('') : emptyHtml('Nothing recorded yet.');
    });
  }
  /* ── Work at CACENTRE (lib/CacOnsite.php, ADR 0087) ── */
  function loadMemOnsite() {
    if (!memOpen || !$('#md_onsite')) return;
    $('#mdOnsiteNow').textContent = 'Loading…';
    api('member_onsite&id=' + memOpen).then(function (r) {
      var d = r.data || {}; if (!d.ok) { $('#mdOnsiteNow').textContent = 'Could not load the on-site status.'; return; }
      var s = d.state || {};
      $('#md_onsite').value = s.mode || 'auto';
      $('#md_onsite_note').value = s.note || '';
      $('#mdOnsiteNow').textContent = (s.on ? 'Gets CACENTRE work' : 'Gets Afrovanguard work only')
        + (s.why === 'gate' ? ': the gate let them in on ' + s.gate_days + ' days in the last two weeks.' : s.why === 'staff' ? ': staff marked them on site.' : s.why === 'off' ? ': staff marked them not on site.' : ' (gate: ' + (s.gate_days || 0) + ' days in the last two weeks).');
    }).catch(function () { $('#mdOnsiteNow').textContent = 'Could not load the on-site status.'; });
  }
  document.addEventListener('click', function (e) {
    if (!e.target || e.target.id !== 'mdOnsiteSave' || !memOpen) return;
    var b = e.target; b.disabled = true;
    post('member_onsite_set', { id: memOpen, mode: $('#md_onsite').value, note: $('#md_onsite_note').value }).then(function (r) {
      var d = r.data || {}; b.disabled = false;
      if (!d.ok) { toast(d.error || 'Not saved.'); return; }
      toast('On-site status saved.'); loadMemOnsite();
    }).catch(function () { b.disabled = false; toast('Network error. Nothing was changed.'); });
  });

  function msChange(payload, done) {
    post('roster_membership_change', Object.assign({ id: memOpen }, payload)).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { toast(d.error || 'Refused.'); return; }
      toast(d.unchanged ? 'Nothing to change.' : 'Dues updated.'); if (done) done(); loadMemMembership(); loadMemRoster();
    }).catch(function () { toast('Network error.'); });
  }

  /* ── Dues: the rules, and who is behind ── */
  var duesCfg = null;
  function loadDues() {
    var box = $('#duesOwing'); box.innerHTML = '<p class="muted">Loading…</p>';
    api('dues_settings').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { $('#duesTotals').innerHTML = '<p class="muted">Could not load the dues rules. <button class="btn btn-outline btn-sm" id="duesRetry">Retry</button></p>'; return; }
      duesCfg = d; var s = d.settings || {};
      $('#dr_enabled').checked = !!s.enabled; $('#dr_monthly').value = s.monthly_ngn; $('#dr_annual').value = s.annual_ngn; $('#dr_start').value = s.start;
      $('#dr_level').innerHTML = (d.levels || []).map(function (l) { return '<option' + (l === s.from_level ? ' selected' : '') + '>' + escapeHtml(l) + '</option>'; }).join('');
      ['#dr_enabled', '#dr_monthly', '#dr_annual', '#dr_start', '#dr_level', '#dr_save'].forEach(function (x) { $(x).disabled = !d.can_edit; });
      $('#dr_note').textContent = (d.can_edit ? '' : 'Only a Super Admin changes the rules. ')
        + (d.plan ? 'Monthly dues renew through a Paystack plan: change its amount in Paystack too when the monthly price changes. ' : '')
        + (s.updated_at ? 'Last changed ' + String(s.updated_at).slice(0, 10) + ' by ' + s.updated_by + '.' : '');
      var o = d.owing || {};
      $('#duesTotals').innerHTML = memTile(o.members || 0, 'Behind', '', 'of ' + (d.obliged || 0) + ' who owe dues')
        + memTile(naira(o.amount_ngn), 'Owed in all', '', (o.months || 0) + ' month' + (o.months === 1 ? '' : 's'));
    }).catch(function () { $('#duesTotals').innerHTML = '<p class="muted">Could not load the dues rules. <button class="btn btn-outline btn-sm" id="duesRetry">Retry</button></p>'; });
    api('dues_owing&limit=200').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load who is behind. <button class="btn btn-outline btn-sm" id="duesRetry">Retry</button></p>'; return; }
      box.innerHTML = (d.members || []).length ? d.members.map(function (m) {
        return '<div class="entry-row mem-row" data-id="' + m.id + '"><div class="entry-info"><div class="entry-title">' + escapeHtml(m.name || '(no name)') + ' <span class="badge mem-owes">' + escapeHtml(naira(m.amount_ngn)) + '</span></div>'
          + '<div class="entry-meta">' + [m.email, m.phone, m.centre, 'level ' + (m.level || 'O')].filter(Boolean).map(escapeHtml).join(' · ') + '</div>'
          + '<div class="entry-meta">' + m.months + ' month' + (m.months === 1 ? '' : 's') + ' since ' + escapeHtml(m.since) + (m.paid_through ? ' · paid through ' + escapeHtml(String(m.paid_through).slice(0, 10)) : ' · never paid') + '</div></div>'
          + '<div class="entry-ops"><button class="btn btn-outline btn-sm dues-open" data-id="' + m.id + '">Open</button></div></div>';
      }).join('') : emptyHtml('Nobody is behind on dues.');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load who is behind. <button class="btn btn-outline btn-sm" id="duesRetry">Retry</button></p>'; });
  }
  /* ── Academy membership: donation or fixed price (lib/AcademyDonation.php) ── */
  function acmShowMode() {
    var m = $('#acm_mode').value;
    Array.prototype.forEach.call(document.querySelectorAll('[data-acm]'), function (el) { el.hidden = el.getAttribute('data-acm') !== m; });
  }
  function loadAcademyMembership() {
    api('academy_membership').then(function (r) {
      var d = r.data || {}; if (!d.ok) { $('#acm_preview').textContent = 'Could not load the Academy membership settings.'; return; }
      var s = d.settings || {}, p = d.preview || {};
      $('#acm_mode').value = s.mode; $('#acm_min').value = s.min_usd; $('#acm_rate').value = s.usd_ngn; $('#acm_fixed').value = s.fixed_ngn;
      $('#acm_headline').value = s.headline || ''; $('#acm_note').value = s.note || '';
      ['#acm_mode', '#acm_min', '#acm_rate', '#acm_fixed', '#acm_headline', '#acm_note', '#acm_save'].forEach(function (x) { $(x).disabled = !d.can_edit; });
      acmShowMode();
      $('#acm_preview').textContent = 'On the site now: “' + (p.headline || '') + '” — ' + (p.note || '') + ' Button: “' + (p.button || '') + '”. Least anyone pays: ' + naira(p.from_ngn)
        + (d.can_edit ? '' : '. Only a Super Admin changes this') + (s.updated_at ? '. Last changed ' + String(s.updated_at).slice(0, 10) + ' by ' + s.updated_by + '.' : '.');
    }).catch(function () { $('#acm_preview').textContent = 'Could not load the Academy membership settings.'; });
  }
  function saveAcademyMembership(e) {
    e.preventDefault();
    var payload = { mode: $('#acm_mode').value, min_usd: $('#acm_min').value.trim(), usd_ngn: $('#acm_rate').value.trim(), fixed_ngn: $('#acm_fixed').value.trim(),
                    headline: $('#acm_headline').value, note: $('#acm_note').value };
    ask('Change what Academy membership costs on the site?', 'Change membership price').then(function (ok) {
      if (!ok) return;
      $('#acm_save').disabled = true;
      post('academy_membership_save', payload).then(function (r) {
        var d = r.data || {}; $('#acm_save').disabled = false;
        var err = $('#acm_errors');
        if (!d.ok) { err.hidden = false; err.textContent = d.error || 'Not saved.'; return; }
        err.hidden = true; toast(d.unchanged ? 'Nothing changed.' : 'Academy membership saved.'); loadAcademyMembership();
      }).catch(function () { $('#acm_save').disabled = false; toast('Network error — nothing was saved.'); });
    });
  }
  function saveDues(e) {
    e.preventDefault();
    var payload = { enabled: $('#dr_enabled').checked, monthly_ngn: $('#dr_monthly').value.trim(), annual_ngn: $('#dr_annual').value.trim(), start: $('#dr_start').value, from_level: $('#dr_level').value };
    var s = (duesCfg || {}).settings || {};
    var more = (s.start && payload.start < s.start) ? 'Moving the start back to ' + payload.start + ' makes members owe the months before ' + s.start + '.' : '';
    ask('Save the dues rules?', 'Save dues rules', more).then(function (ok) {
      if (!ok) return;
      $('#dr_save').disabled = true;
      post('dues_settings_save', payload).then(function (r) {
        var d = r.data || {}; $('#dr_save').disabled = false;
        var err = $('#dr_errors');
        if (!d.ok) { err.hidden = false; err.textContent = d.error || 'Not saved.'; return; }
        err.hidden = true; toast(d.unchanged ? 'Nothing changed.' : 'Dues rules saved.'); loadDues();
      }).catch(function () { $('#dr_save').disabled = false; toast('Network error — nothing was saved.'); });
    });
  }

  /* ── Offline payments: credited only once the receipt is checked ── */
  var OFF_LABEL = { verified: 'Confirmed and credited', checked: 'Receipt checked — confirm the money arrived', held: 'Held — not credited', rejected: 'Rejected', pending: 'Being checked' };
  var OFF_CHECK = { evidence: 'Is a payment receipt', amount: 'Amount', payee: 'Paid to Afrovanguard', date: 'Date', reference: 'Reference', reused: 'Not used before', tampering: 'No sign of editing', confidence: 'Legible', reader: 'Reader', credit: 'Credit' };
  var offCanOverride = false, offMe = '';
  /* ── Money → Bank transfers (lib/BankGifts.php) ──
     One admin records what the statement shows; another verifies it. The
     server refuses a verify by the recorder; the button says so first. */
  var GIFT_LABEL = { pending: 'Waiting to be verified', verified: 'Verified', rejected: 'Rejected' };
  var giftsMe = '', giftsCampaigns = false;
  function giftsError(box) { box.innerHTML = '<p class="muted">Could not load the transfers. <button class="btn btn-outline btn-sm" id="giftsRetry">Retry</button></p>'; }
  function loadGifts() {
    var box = $('#giftsList'); box.innerHTML = '<p class="muted">Loading…</p>';
    if (!$('#gf_paid').value) $('#gf_paid').value = new Date().toISOString().slice(0, 10);
    api('gifts_list&status=' + encodeURIComponent($('#giftsStatus').value)).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { giftsError(box); return; }
      giftsMe = String(d.me || '').trim().toLowerCase();
      $('#giftsBadge').hidden = !d.pending; $('#giftsBadge').textContent = d.pending || '';
      if (!giftsCampaigns) {
        var sel = $('#gf_campaign'), names = d.campaigns || [];
        if (names.indexOf('general') < 0) names.unshift('general');
        sel.innerHTML = names.map(function (c) { return '<option value="' + escapeHtml(c) + '">' + escapeHtml(c.replace(/[-_]/g, ' ')) + '</option>'; }).join('');
        giftsCampaigns = true;
      }
      var rows = d.gifts || [];
      $('#giftsCount').textContent = rows.length + ' transfer' + (rows.length === 1 ? '' : 's') + ' shown';
      box.innerHTML = rows.length ? rows.map(function (g) {
        var mine = giftsMe && giftsMe === String(g.submitted_by || '').toLowerCase();
        var acts = g.status !== 'pending' ? '' : (mine
          ? '<button class="btn btn-outline btn-sm" data-gift="withdraw" data-id="' + g.id + '">Withdraw</button><span class="tiny muted">Another admin verifies this.</span>'
          : '<button class="btn btn-primary btn-sm" data-gift="verify" data-id="' + g.id + '">Verify against the statement…</button><button class="btn btn-outline btn-sm" data-gift="reject" data-id="' + g.id + '">Reject</button>');
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(g.name) + ' — ₦' + Number(g.amount).toLocaleString('en-NG', { minimumFractionDigits: 2 })
          + ' <span class="badge ' + (g.status === 'verified' ? 'published' : 'draft') + '">' + escapeHtml(GIFT_LABEL[g.status] || g.status) + '</span></div>'
          + '<div class="entry-meta">' + escapeHtml([g.campaign.replace(/[-_]/g, ' '), 'ref ' + g.bank_ref, 'arrived ' + g.paid_on, g.frequency, g.listed ? 'on the donor wall' : 'not on the wall'].join(' · ')) + '</div>'
          + '<div class="tiny muted">' + escapeHtml('Recorded by ' + g.submitted_by + ' on ' + String(g.created_at).slice(0, 10) + (g.decided_by ? ' · ' + (GIFT_LABEL[g.status] || g.status).toLowerCase() + ' by ' + g.decided_by : '')) + '</div>'
          + (g.note ? '<div class="tiny">' + escapeHtml('Note: ' + g.note) + '</div>' : '') + (g.decision_note ? '<div class="tiny">' + escapeHtml('Why: ' + g.decision_note) + '</div>' : '')
          + '</div><div class="entry-ops">' + acts + '</div></div>';
      }).join('') : '<p class="muted">' + ($('#giftsStatus').value === 'pending' ? 'Nothing is waiting to be verified.' : 'No transfers in this state yet.') + '</p>';
    }).catch(function () { giftsError(box); });
  }

  /* ── People → Attendance (lib/GateAttendance.php) ──
     The day's register, and the settings grouped as they are set up: when
     people are expected, lateness, absence, then fines and points (a Super
     Admin's). Saving sends only what changed, through the rules' own save. */
  var ATT_DAYS = [['mon', 'Mon'], ['tue', 'Tue'], ['wed', 'Wed'], ['thu', 'Thu'], ['fri', 'Fri'], ['sat', 'Sat'], ['sun', 'Sun']];
  var ATT_LABEL = { present: 'On time', late: 'Late', absent: 'Absent', excused: 'Excused' };
  var attLoaded = {}, attSettings = [];
  function attTab(which) {
    document.querySelectorAll('[data-att-tab]').forEach(function (b) { var on = b.getAttribute('data-att-tab') === which; b.classList.toggle('active', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
    document.querySelectorAll('[data-att-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-att-pane') !== which; });
    if (!routing && views.attendance && !views.attendance.hidden) setHash('attendance', which === 'day' ? '' : which, true);
  }
  function addMins(hhmm, m) { var p = String(hhmm).split(':'), t = (+p[0]) * 60 + (+p[1]) + m; return String(Math.floor(t / 60) % 24).padStart(2, '0') + ':' + String(t % 60).padStart(2, '0'); }
  function attTime(iso) { if (!iso) return '—'; var d = new Date(iso); return isNaN(d) ? '—' : d.toLocaleTimeString('en-NG', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: 'Africa/Lagos' }); }
  function loadAttendance() {
    var day = $('#attDay'); if (!day.value) day.value = new Date().toISOString().slice(0, 10);
    var rows = $('#attRows'); rows.innerHTML = '<tr><td colspan="6" class="muted">Loading…</td></tr>';
    api('attendance_get&day=' + encodeURIComponent(day.value)).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { rows.innerHTML = '<tr><td colspan="6" class="muted">Could not load the register. <button type="button" class="btn btn-outline btn-sm" id="attRetry">Retry</button></td></tr>'; return; }
      var reg = d.register || {}, n = reg.counts || {}, notIn = reg.not_in || [];
      $('#attRule').textContent = d.lateness_on
        ? 'Late after ' + addMins(d.times.ngv, d.grace) + ' for NextGen Vanguard and ' + addMins(d.times.member, d.grace) + ' for other members (' + d.grace + ' minutes’ grace), on their programme days.'
        : 'Lateness is not recorded: everybody who comes in is on time.';
      $('#attCounts').innerHTML = [['present', 'On time'], ['late', 'Late'], ['absent', 'Absent'], ['excused', 'Excused']].map(function (c) {
        return '<div class="att-count is-' + c[0] + '"><span class="att-count-n">' + (n[c[0]] || 0) + '</span><span>' + c[1] + '</span></div>';
      }).join('') + '<div class="att-count"><span class="att-count-n">' + notIn.length + '</span><span>Not in yet</span></div>';
      var list = reg.rows || [];
      rows.innerHTML = list.length ? list.map(function (x) {
        return '<tr><td>' + escapeHtml(x.name || ('#' + x.member_id)) + '</td><td><span class="att-pill is-' + escapeHtml(x.status) + '">' + escapeHtml(ATT_LABEL[x.status] || x.status) + '</span></td>'
          + '<td>' + attTime(x.in_at) + '</td><td>' + (x.status === 'late' ? x.late_minutes + ' min' : '—') + '</td><td>' + attTime(x.out_at) + '</td><td>' + escapeHtml(x.centre || '—') + '</td></tr>';
      }).join('') : '<tr><td colspan="6" class="muted">' + (reg.programme_day ? 'Nobody has come through the gate on this day.' : 'Not a programme day: nobody is expected.') + '</td></tr>';
      $('#attNotIn').textContent = notIn.length ? notIn.map(function (p) { return p.name; }).join(', ') : 'Nobody — everybody expected has come in, or nobody is expected.';
      $('#attBadge').hidden = !d.excuses; $('#attBadge').textContent = d.excuses || '';
      attSettings = d.settings || []; attRenderSettings();
    }).catch(function () { rows.innerHTML = '<tr><td colspan="6" class="muted">Could not load the register. <button type="button" class="btn btn-outline btn-sm" id="attRetry">Retry</button></td></tr>'; });
  }
  function attField(r, editable) {
    var id = 'att_' + r.key.replace(/\./g, '_'), dis = editable ? '' : ' disabled', v = r.value;
    attLoaded[r.key] = typeof v === 'boolean' ? v : String(v);
    if (r.key === 'gate.programme_days') {
      var on = String(v).split(',');
      return '<fieldset class="att-field"><legend>' + escapeHtml(r.label) + '</legend><div class="att-days">' + ATT_DAYS.map(function (d) {
        return '<label class="att-day"><input type="checkbox" data-att-day="' + d[0] + '"' + (on.indexOf(d[0]) >= 0 ? ' checked' : '') + dis + '> ' + d[1] + '</label>';
      }).join('') + '</div><p class="muted tiny">' + escapeHtml(r.help) + '</p></fieldset>';
    }
    if (r.key === 'gate.holidays') {
      var days = String(v).split(',').filter(Boolean).sort();
      return '<fieldset class="att-field" data-att-holidays><legend>' + escapeHtml(r.label) + '</legend><ul class="att-hols">' + days.map(function (d) {
        return '<li><span>' + escapeHtml(d) + '</span>' + (editable ? '<button type="button" class="att-hol-x" data-att-hol-x="' + escapeHtml(d) + '" aria-label="Remove ' + escapeHtml(d) + '">×</button>' : '') + '</li>';
      }).join('') + (days.length ? '' : '<li class="muted att-hol-none">No holidays set.</li>') + '</ul>'
        + (editable ? '<div class="att-hol-add"><label class="sr-only" for="attHolNew">Add a holiday</label><input type="date" id="attHolNew"><button type="button" class="btn btn-outline btn-sm" id="attHolAdd">Add</button></div>' : '')
        + '<p class="muted tiny">' + escapeHtml(r.help) + '</p><p class="att-err" id="' + id + '_err" hidden></p></fieldset>';
    }
    var input;
    if (r.type === 'bool') input = '<input type="checkbox" id="' + id + '" data-att-key="' + escapeHtml(r.key) + '"' + (v ? ' checked' : '') + dis + '>';
    else if (r.type === 'time') input = '<input type="time" id="' + id + '" data-att-key="' + escapeHtml(r.key) + '" value="' + escapeHtml(v) + '" step="60"' + dis + '>';
    else if (r.type === 'int') input = '<input type="number" id="' + id + '" data-att-key="' + escapeHtml(r.key) + '" value="' + escapeHtml(v) + '" min="' + escapeHtml(r.min) + '" max="' + escapeHtml(r.max) + '" step="1"' + dis + '>';
    else input = '<input type="text" id="' + id + '" data-att-key="' + escapeHtml(r.key) + '" value="' + escapeHtml(v) + '"' + dis + '>';
    return '<div class="att-field' + (r.type === 'bool' ? ' is-check' : '') + '"><label for="' + id + '">' + (r.type === 'bool' ? input + ' ' : '') + escapeHtml(r.label) + '</label>'
      + (r.type === 'bool' ? '' : input) + '<p class="muted tiny">' + escapeHtml(r.help) + '</p><p class="att-err" id="' + id + '_err" hidden></p></div>';
  }
  function attRenderSettings() {
    attLoaded = {};
    $('#attGroups').innerHTML = attSettings.map(function (g) {
      return '<section class="side-card att-group" data-att-group="' + escapeHtml(g.key) + '"><h3>' + escapeHtml(g.title) + '</h3>'
        + (g.editable ? '' : '<p class="muted tiny att-locked">Set by a Super Admin — money and points are the organisation’s rules.</p>')
        + '<div class="att-fields">' + g.rules.map(function (r) { return attField(r, g.editable); }).join('') + '</div></section>';
    }).join('');
    $('#attSave').hidden = !attSettings.some(function (g) { return g.editable; });
  }
  function attCollect() {
    var out = {};
    attSettings.forEach(function (g) {
      if (!g.editable) return;
      var box = document.querySelector('[data-att-group="' + g.key + '"]');
      g.rules.forEach(function (r) {
        var val;
        if (r.key === 'gate.holidays') val = Array.prototype.map.call(box.querySelectorAll('[data-att-hol-x]'), function (b) { return b.getAttribute('data-att-hol-x'); }).sort().join(',');
        else if (r.key === 'gate.programme_days') val = Array.prototype.map.call(box.querySelectorAll('[data-att-day]:checked'), function (c) { return c.getAttribute('data-att-day'); }).join(',');
        else { var el = box.querySelector('[data-att-key="' + r.key + '"]'); if (!el) return; val = r.type === 'bool' ? el.checked : el.value.trim(); }
        if (String(val) !== String(attLoaded[r.key])) out[r.key] = val;
      });
    });
    return out;
  }

  /* ── Money → Donations (lib/Donations.php): the ledger and the donors ── */
  var DON_KIND = { card: 'Card', bank_static: 'Bank transfer', bank_va: 'Virtual account', inkind: 'In kind' };
  var donPage = 0, donSeg = 'all', donCampaigns = false, donTimer = null;
  function naira(n) { return '₦' + Number(n || 0).toLocaleString('en-NG', { maximumFractionDigits: 0 }); }
  function donTab(which) {
    document.querySelectorAll('[data-don-tab]').forEach(function (b) { var on = b.getAttribute('data-don-tab') === which; b.classList.toggle('active', on); b.setAttribute('aria-selected', on ? 'true' : 'false'); });
    document.querySelectorAll('[data-don-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-don-pane') !== which; });
    if (which === 'donors') loadDonors();
    if (!routing && views.donations && !views.donations.hidden) setHash('donations', which === 'gifts' ? '' : which, true);
  }
  function donQuery() {
    var q = { q: $('#donQ').value.trim(), campaign: $('#donCampaign').value, type: $('#donType').value, from: $('#donFrom').value, to: $('#donTo').value, email: $('#donEmail').value };
    return Object.keys(q).filter(function (k) { return q[k]; }).map(function (k) { return k + '=' + encodeURIComponent(q[k]); }).join('&');
  }
  function loadDonations() {
    var rows = $('#donRows'); rows.innerHTML = '<tr><td colspan="6" class="muted">Loading…</td></tr>';
    var qs = donQuery();
    $('#donExport').setAttribute('href', API + '?action=donations_export' + (qs ? '&' + qs : ''));
    api('donations_list&page=' + donPage + (qs ? '&' + qs : '')).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { rows.innerHTML = '<tr><td colspan="6" class="muted">' + escapeHtml(d.error || 'Could not load the gifts.') + ' <button type="button" class="btn btn-outline btn-sm" id="donRetry">Retry</button></td></tr>'; return; }
      var sm = d.summary || {};
      $('#donSummary').innerHTML = [[naira(sm.month_ngn), 'This month'], [naira(sm.year_ngn), 'This year'], [sm.donors_year || 0, 'Donors this year']].map(function (c) {
        return '<div class="att-count"><span class="att-count-n">' + escapeHtml(String(c[0])) + '</span><span>' + c[1] + '</span></div>'; }).join('');
      if (!donCampaigns) { $('#donCampaign').innerHTML = '<option value="">All appeals</option>' + (d.campaigns || []).map(function (c) { return '<option value="' + escapeHtml(c) + '">' + escapeHtml(c.replace(/[-_]/g, ' ')) + '</option>'; }).join(''); donCampaigns = true; }
      var list = d.rows || [], from = d.page * d.page_size;
      var who = $('#donEmail').value;
      $('#donCount').innerHTML = escapeHtml(d.total ? (from + 1) + '–' + (from + list.length) + ' of ' + d.total + ' gifts · ' + naira(d.sum_ngn) + ' in all' + (who ? ' · from ' + who : '') : 'No gifts match.')
        + (who ? ' <button type="button" class="btn btn-outline btn-sm" id="donClearEmail">Show everyone</button>' : '');
      rows.innerHTML = list.length ? list.map(function (g) {
        return '<tr><td>' + escapeHtml(String(g.given_at).slice(0, 10)) + '</td><td>' + escapeHtml(g.name || '—') + (g.email ? '<div class="tiny muted">' + escapeHtml(g.email) + '</div>' : '') + '</td>'
          + '<td>' + (g.type === 'inkind' ? 'In kind' : escapeHtml((g.currency === 'NGN' ? '₦' : g.currency + ' ') + Number(g.amount).toLocaleString('en-NG', { minimumFractionDigits: 2 }))) + '</td>'
          + '<td>' + escapeHtml(String(g.campaign).replace(/[-_]/g, ' ')) + '</td><td>' + escapeHtml(DON_KIND[g.type] || g.type) + (g.frequency && g.frequency !== 'One-time' ? ' · ' + escapeHtml(g.frequency) : '') + '</td>'
          + '<td class="tiny">' + escapeHtml(g.reference) + (g.confirmed_by ? '<div class="muted">recorded by ' + escapeHtml(g.recorded_by) + ', confirmed by ' + escapeHtml(g.confirmed_by) + '</div>' : '') + '</td></tr>';
      }).join('') : '<tr><td colspan="6" class="muted">' + (qs ? 'No gifts match these filters.' : 'No gifts recorded yet.') + '</td></tr>';
      $('#donPrev').disabled = d.page <= 0; $('#donNext').disabled = from + list.length >= d.total;
    }).catch(function () { rows.innerHTML = '<tr><td colspan="6" class="muted">Could not load the gifts. <button type="button" class="btn btn-outline btn-sm" id="donRetry">Retry</button></td></tr>'; });
  }
  function loadDonors() {
    var rows = $('#donorRows'); rows.innerHTML = '<tr><td colspan="6" class="muted">Loading…</td></tr>';
    api('donations_donors&segment=' + donSeg + '&q=' + encodeURIComponent($('#donorQ').value.trim())).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { rows.innerHTML = '<tr><td colspan="6" class="muted">' + escapeHtml(d.error || 'Could not load the donors.') + '</td></tr>'; return; }
      var c = d.counts || {};
      document.querySelectorAll('[data-don-seg]').forEach(function (b) { var k = b.getAttribute('data-don-seg'); b.dataset.label = b.dataset.label || b.textContent; b.textContent = b.dataset.label + ' (' + (c[k] || 0) + ')'; });
      $('#donorCount').textContent = d.total + ' donor' + (d.total === 1 ? '' : 's') + (d.retention !== null ? ' · ' + d.retention + '% of last year’s donors have given again this year (' + d.retained + ' of ' + d.last_year_donors + ')' : '');
      rows.innerHTML = (d.donors || []).length ? d.donors.map(function (x) {
        return '<tr><td>' + escapeHtml(x.name || '—') + '<div class="tiny muted">' + escapeHtml(x.email) + '</div></td><td>' + x.gifts + (x.recurring ? ' <span class="att-pill">regular</span>' : '') + '</td>'
          + '<td>' + naira(x.total) + '</td><td>' + escapeHtml(String(x.first_at).slice(0, 10)) + '</td><td>' + escapeHtml(String(x.last_at).slice(0, 10)) + '</td>'
          + '<td><button type="button" class="btn btn-outline btn-sm" data-don-donor="' + escapeHtml(x.email) + '">Their gifts</button></td></tr>';
      }).join('') : '<tr><td colspan="6" class="muted">' + (donSeg === 'lybunt' ? 'Nobody who gave last year is still to give this year.' : 'No donors here.') + '</td></tr>';
    }).catch(function () { rows.innerHTML = '<tr><td colspan="6" class="muted">Could not load the donors.</td></tr>'; });
  }

  function loadOffline() {
    var box = $('#offList'); box.innerHTML = '<p class="muted">Loading…</p>';
    api('offline_list&status=' + $('#offStatus').value).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load. <button class="btn btn-outline btn-sm" id="offRetry">Retry</button></p>'; return; }
      offCanOverride = !!d.can_override; loadOfflineExceptions();
      offMe = String(d.me || '').trim().toLowerCase();
      $('#offReader').textContent = d.reader ? 'Receipts are read by Gemini.' : 'Receipt reading is not configured (AV_GEMINI_API_KEY), so every offline payment is held. A Super Admin can approve one with a written reason.';
      var held = ((d.counts || {}).held || 0) + ((d.counts || {}).checked || 0); $('#offHeldBadge').hidden = !held; $('#offHeldBadge').textContent = held;
      box.innerHTML = (d.payments || []).length ? d.payments.map(function (p) {
        var checks = p.checks || {};
        var lines = Object.keys(checks).map(function (k) { var ok = checks[k] === 'ok'; return '<div class="tiny ' + (ok ? 'muted' : '') + '">' + (ok ? '✓ ' : '✗ ') + escapeHtml(OFF_CHECK[k] || k) + (ok ? '' : ' — ' + escapeHtml(checks[k])) + '</div>'; }).join('');
        /* Nobody signs off their own money: the same refusal the server makes,
           said here before the press rather than after it. */
        var mine = offMe && (offMe === String(p.submitted_by || '').trim().toLowerCase() || offMe === String(p.email || '').trim().toLowerCase());
        /* Checked: the receipt passed, the money has not been seen. An admin looks at the
           account and confirms — an image is evidence about money, not money. */
        var acts = p.status === 'checked' ? '<button class="btn btn-primary btn-sm" data-off="confirm" data-id="' + p.id + '"' + (mine ? ' disabled title="This is your own payment. Another admin confirms it."' : '') + '>Confirm the money arrived…</button>'
            + '<button class="btn btn-outline btn-sm" data-off="reject" data-id="' + p.id + '">Reject</button>'
          : p.status === 'held' ? '<button class="btn btn-outline btn-sm" data-off="verify" data-id="' + p.id + '">Check again</button>'
            + '<button class="btn btn-outline btn-sm" data-off="reject" data-id="' + p.id + '">Reject</button>'
            + (offCanOverride ? '<button class="btn btn-outline btn-sm" data-off="override" data-id="' + p.id + '"' + (mine ? ' disabled title="This is your own payment. Another Super Admin approves it against the check."' : '') + '>Approve against the check…</button>' : '') : '';
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(p.name || ('#' + p.user_id)) + ' — ₦' + Number(p.amount_ngn).toLocaleString('en-NG')
          + ' <span class="badge ' + (p.status === 'verified' ? 'published' : 'draft') + '">' + escapeHtml(OFF_LABEL[p.status] || p.status) + '</span></div>'
          + '<div class="entry-meta">' + escapeHtml([p.purpose === 'dues' ? p.months + ' months of dues' : 'NGV account', p.method, p.reference, p.paid_on ? 'paid ' + p.paid_on : '', 'sent ' + String(p.created_at).slice(0, 10) + ' by ' + (p.via === 'staff' ? p.submitted_by : 'the member')].filter(Boolean).join(' · ')) + '</div>'
          + lines + (p.decision_note ? '<div class="tiny">' + escapeHtml(p.decision_note) + (p.decided_by ? ' — ' + escapeHtml(p.decided_by) : '') + '</div>' : '') + '</div>'
          + '<div class="entry-ops"><a class="btn btn-outline btn-sm" href="' + API + '?action=offline_evidence&id=' + p.id + '" target="_blank" rel="noopener">Receipt</a>' + acts + '</div></div>';
      }).join('') : '<p class="muted">No offline payments' + ($('#offStatus').value ? ' in this state' : ' yet') + '.</p>';
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load. <button class="btn btn-outline btn-sm" id="offRetry">Retry</button></p>'; });
  }

  /* Birthday wishes, held until somebody passes them on (lib/BirthdayGifts.php, ADR 0108). */
  /* The AI checks every wish and passes it on or declines it (ADR 0109); people step in only while it cannot answer. */
  var WISH_W = { held: 'Waiting for the AI', released: 'Passed on', declined: 'Declined' };
  function loadBdayWish() {
    var box = $('#bdayWishList'); if (!box) return; box.innerHTML = '<p class="muted">Loading…</p>';
    api('bday_wishes&status=' + encodeURIComponent($('#bdayWishStatus').value)).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load.</p>'; return; }
      var ws = d.wishes || [], waiting = ws.filter(function (w) { return w.status === 'held'; }).length;
      $('#bdayWishBadge').hidden = !waiting; $('#bdayWishBadge').textContent = waiting;
      box.innerHTML = ws.length ? ws.map(function (w) {
        var own = d.me && (d.me === w.from_email || d.me === w.to_email);
        var acts = w.status === 'held' ? (own ? '<span class="muted tiny">Yours: somebody else decides it.</span>'
          : '<button class="btn btn-primary btn-sm" data-bdaywish="release" data-id="' + w.id + '">Pass the wish on</button><button class="btn btn-outline btn-sm" data-bdaywish="decline" data-id="' + w.id + '">Decline the wish</button>') : '';
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml((w.from || '?') + ' → ' + (w.to || '?'))
          + ' <span class="badge ' + (w.status === 'released' ? 'published' : 'draft') + '">' + escapeHtml(WISH_W[w.status] || w.status) + '</span></div>'
          + '<p class="eng-text">' + escapeHtml(w.body) + '</p><div class="entry-meta">' + escapeHtml(['sent ' + String(w.at).slice(0, 16), w.reviewed_by ? 'decided by ' + (w.reviewed_by.indexOf('ai:') === 0 ? 'the AI (' + w.reviewed_by.slice(3) + ')' : w.reviewed_by === 'rules' ? 'the rules' : w.reviewed_by) : '', w.reason || ''].filter(Boolean).join(' · ')) + '</div></div>'
          + '<div class="entry-ops">' + acts + '</div></div>';
      }).join('') : emptyHtml('No wishes here.');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load.</p>'; });
  }

  /* Members' own profile changes (lib/ProfileReview.php, ADR 0146): the AI decides most; a person decides the rest. */
  var PROF_W = { held: 'Waiting', applied: 'Saved', declined: 'Declined' };
  var PROF_F = { first_name: 'First name', last_name: 'Last name', location: 'Place', about: 'About' };
  function loadProfRev() {
    var box = $('#profRevList'); if (!box) return; box.innerHTML = '<p class="muted">Loading…</p>';
    api('profile_reviews&status=' + encodeURIComponent($('#profRevStatus').value)).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load.</p>'; return; }
      var cs = d.changes || [], waiting = cs.filter(function (c) { return c.status === 'held'; }).length;
      $('#profRevBadge').hidden = !waiting; $('#profRevBadge').textContent = waiting;
      box.innerHTML = cs.length ? cs.map(function (c) {
        var own = d.me && d.me === c.email;
        var acts = c.status === 'held' ? (own ? '<span class="muted tiny">Yours: somebody else decides it.</span>'
          : '<button class="btn btn-primary btn-sm" data-profrev="apply" data-id="' + c.id + '">Save the change</button><button class="btn btn-outline btn-sm" data-profrev="decline" data-id="' + c.id + '">Decline the change</button>') : '';
        var vals = Object.keys(PROF_F).filter(function (k) { return c.changed.indexOf(k) > -1; }).map(function (k) { return '<div><b>' + PROF_F[k] + ':</b> ' + escapeHtml(c['new'][k] || '') + '</div>'; }).join('');
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(c.name || c.email)
          + ' <span class="badge ' + (c.status === 'applied' ? 'published' : 'draft') + '">' + escapeHtml(c.status === 'held' ? (c.waits_for === 'office' ? 'Waiting for you' : 'Waiting for the AI') : (PROF_W[c.status] || c.status)) + '</span></div>'
          + '<div class="eng-text">' + (vals || '<span class="muted">Numbers or choices only.</span>') + '</div><div class="entry-meta">' + escapeHtml(['changed: ' + c.changed.join(', ').replace(/_/g, ' '), 'sent ' + String(c.at).slice(0, 16), c.reviewed_by ? 'by ' + (c.reviewed_by.indexOf('ai:') === 0 ? 'the AI' : c.reviewed_by) : '', c.reason || ''].filter(Boolean).join(' · ')) + '</div></div>'
          + '<div class="entry-ops">' + acts + '</div></div>';
      }).join('') : emptyHtml('No profile changes here.');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load.</p>'; });
  }

  /* Birthday gift payouts (lib/BirthdayGifts.php, ADR 0093): approve, then a different person records the transfer. */
  var BDAY_W = { requested: 'Asked', approved: 'Approved, to pay', paid: 'Paid', rejected: 'Not paid', cancelled: 'Cancelled' };
  function loadBdayPay() {
    var box = $('#bdayPayList'); box.innerHTML = '<p class="muted">Loading…</p>';
    api('bday_payouts&status=' + encodeURIComponent($('#bdayPayStatus').value)).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load.</p>'; return; }
      var waiting = (d.payouts || []).filter(function (p) { return p.status === 'requested' || p.status === 'approved'; }).length;
      $('#bdayPayBadge').hidden = !waiting; $('#bdayPayBadge').textContent = waiting;
      box.innerHTML = (d.payouts || []).length ? d.payouts.map(function (p) {
        var own = d.me && d.me === p.user_id, approver = d.me && d.me === p.approved_by;
        var acts = p.status === 'requested' ? '<button class="btn btn-primary btn-sm" data-bdaypay="approve" data-id="' + p.id + '"' + (own ? ' disabled title="Your own withdrawal. Someone else decides it."' : '') + '>Approve the payout</button>'
            + '<button class="btn btn-outline btn-sm" data-bdaypay="reject" data-id="' + p.id + '"' + (own ? ' disabled' : '') + '>Reject the payout…</button>'
          : p.status === 'approved' ? '<button class="btn btn-primary btn-sm" data-bdaypay="paid" data-id="' + p.id + '"' + (own || approver ? ' title="Someone other than the approver records it, unless you are the only Super Admin."' : '') + '>Record the transfer…</button>'
            + '<button class="btn btn-outline btn-sm" data-bdaypay="reject" data-id="' + p.id + '"' + (own ? ' disabled' : '') + '>Reject the payout…</button>' : '';
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(p.member || ('#' + p.user_id)) + ' — ₦' + (p.amount_kobo / 100).toLocaleString('en-NG')
          + ' <span class="badge ' + (p.status === 'paid' ? 'published' : 'draft') + '">' + escapeHtml(BDAY_W[p.status] || p.status) + '</span></div>'
          + '<div class="entry-meta">' + escapeHtml([p.bank, p.account_no, p.account_name, 'asked ' + String(p.at).slice(0, 10), p.transfer_ref ? 'transfer ' + p.transfer_ref : '', p.reason].filter(Boolean).join(' · ')) + '</div></div>'
          + '<div class="entry-ops">' + acts + '</div></div>';
      }).join('') : emptyHtml('No payouts here.');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load.</p>'; });
  }

  /* Paystack first: the members a Super Admin has opened offline payment for. */
  function loadOfflineExceptions() {
    var box = $('#offExList'); if (!box) return;
    $('#offExForm').hidden = !offCanOverride;
    api('offline_exceptions').then(function (r) {
      var d = r.data || {};
      if (!d.ok) { box.innerHTML = '<p class="muted">Could not load the exceptions.</p>'; return; }
      box.innerHTML = (d.exceptions || []).length ? d.exceptions.map(function (x) {
        var live = x.status === 'open' && String(x.expires_at) > new Date().toISOString().replace('T', ' ').slice(0, 19);
        return '<div class="entry-row"><div class="entry-info"><div class="entry-title">' + escapeHtml(x.name || x.email || ('#' + x.user_id)) + ' — ' + (x.purpose === 'dues' ? 'dues' : 'NGV')
          + ' <span class="badge ' + (live ? 'published' : 'draft') + '">' + escapeHtml(live ? 'open until ' + String(x.expires_at).slice(0, 10) : (x.status === 'open' ? 'expired' : x.status)) + '</span></div>'
          + '<div class="entry-meta">' + escapeHtml(x.reason) + ' — ' + escapeHtml(x.granted_by) + ', ' + escapeHtml(String(x.granted_at).slice(0, 10)) + '</div></div>'
          + (live && offCanOverride ? '<div class="entry-ops"><button class="btn btn-outline btn-sm" data-offex-revoke="' + x.id + '">Close…</button></div>' : '') + '</div>';
      }).join('') : emptyHtml('Nobody has offline payment open.');
    });
  }

  function loadMemDups() {
    api('roster_duplicates').then(function (r) {
      var g = (r.data && r.data.groups) || [];
      $('#memDups').innerHTML = g.length ? g.map(function (x) {
        return '<div class="side-card"><h3>' + escapeHtml(x.why) + '</h3>' + x.members.map(function (m) {
          return '<div class="mem-card-row"><span>' + escapeHtml(m.name) + '</span><span class="muted">' + escapeHtml(m.email) + (m.phone ? ' · ' + escapeHtml(m.phone) : '') + '</span><button class="btn btn-outline btn-sm mem-open ml-auto" data-id="' + m.id + '">Open</button></div>';
        }).join('') + '</div>';
      }).join('') : emptyHtml('No records look like the same person.');
    });
  }

  /* One member's whole record */
  function memCardsHTML(cards) {
    return (cards || []).filter(function (c) { return c.status === 'active'; }).map(function (c) {
      var kind = c.kind === 'secure' ? 'Secure card' : c.kind === 'ngv' ? (/-NGV-/i.test(c.code) ? 'NGV ID' : 'Member ID') : 'Old printed card (' + escapeHtml(c.format) + ')';
      /* A secure card's QR opens /q/<code>: its live card and standing, and what the gate will say. */
      var open = c.kind === 'secure' ? ' <a class="btn btn-outline btn-sm ml-auto" target="_blank" rel="noopener" href="/q/' + encodeURIComponent(c.code) + '">Card &amp; status</a>' : '';
      return '<div class="mem-card-row"><span class="badge published">' + kind + '</span><code>' + escapeHtml(c.code) + '</code>' + open + '</div>';
    }).join('') || '<p class="muted">No card yet — the gate can only find them by name.</p>';
  }
  /* ── Work roles: one list, with what each covers (lib/MemberRoles.php) ── */
  var ROLES = [], rolesAt = 0;
  function rolesGet(force) {
    if (!force && ROLES.length && Date.now() - rolesAt < 60000) return Promise.resolve(ROLES);
    return api('roles_list').then(function (r) { ROLES = (r.data && r.data.roles) || []; rolesAt = Date.now(); roleFilterFill(); return ROLES; });
  }
  function roleFill(sel, first) {
    var el = $(sel); if (!el) return;
    var keep = el.value;
    el.innerHTML = '<option value="">' + escapeHtml(first) + '</option>' + ROLES.map(function (r) { return '<option value="' + escapeHtml(r.name) + '">' + escapeHtml(r.name) + '</option>'; }).join('');
    el.value = keep;
  }
  function roleFilterFill() { roleFill('#memWorkRole', 'Any work role'); }
  function rolesOf(text) { return String(text || '').split(/[,;\n]+/).map(function (x) { return x.trim(); }).filter(Boolean); }
  /* The drawer: each role on the list as a button that gives or takes it away; typing still works. */
  function roleChips() {
    var box = $('#md_role_chips'); if (!box) return;
    rolesGet().then(function () {
      var have = rolesOf($('#md_work_roles').value).map(function (x) { return x.toLowerCase(); });
      box.innerHTML = ROLES.map(function (r) {
        var on = have.indexOf(r.name.toLowerCase()) >= 0;
        return '<button type="button" class="mem-role-chip' + (on ? ' on' : '') + '" aria-pressed="' + on + '" data-role="' + escapeHtml(r.name) + '"' + (r.description ? ' title="' + escapeHtml(r.description) + '"' : '') + '>' + escapeHtml(r.name) + '</button>';
      }).join('') || '<span class="muted tiny">No roles on the list yet — type one above, or add them under Roles.</span>';
    });
  }
  function loadMemRoles() {
    var box = $('#memRolesList'); if (!box) return;
    rolesGet(true).then(function (roles) {
      box.innerHTML = roles.length ? '<div class="mem-roles">' + roles.map(function (r) {
        return '<form class="mem-role-row" data-id="' + r.id + '">'
          + '<label class="fld"><span>Role</span><input name="name" maxlength="40" value="' + escapeHtml(r.name) + '" required /></label>'
          + '<label class="fld mem-role-desc"><span>What it covers</span><input name="description" maxlength="500" value="' + escapeHtml(r.description) + '" placeholder="Say what work this role takes on" /></label>'
          + '<div class="mem-role-ops"><button type="button" class="btn btn-outline btn-sm" data-role-members="' + escapeHtml(r.name) + '">' + r.members + ' member' + (r.members === 1 ? '' : 's') + '</button>'
          + '<button type="submit" class="btn btn-primary btn-sm">Save</button>'
          + '<button type="button" class="btn btn-outline btn-sm" data-role-del="' + r.id + '" data-n="' + r.members + '" data-name="' + escapeHtml(r.name) + '">Remove</button></div></form>';
      }).join('') + '</div>' : emptyHtml('No work roles yet.', 'Add the first above — Media, Events, Instructor…');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load the roles.</p>'; });
  }

  /* Who the office still owes a decision about. Each row carries WHY it is
     here, because "verify this person" with no reason is the old rule with a
     button on it. */
  function mvSaid(t, bad) { var m = $('#mvMsg'); if (m) { m.textContent = t || ''; m.classList.toggle('is-bad', !!bad); } }
  function mvBadge(n) {
    var b = $('#mvBadge'); if (!b) return;
    b.hidden = !n; b.textContent = n > 99 ? '99+' : String(n);
  }
  function loadMemVerify() {
    var box = $('#memVerifyList'); if (!box) return;
    api('member_verify_list').then(function (r) {
      var d = (r && r.data) || {}, rows = d.waiting || [];
      var dom = $('#mvDomain'); if (dom && d.domain) dom.textContent = d.domain;
      mvBadge(rows.length);
      box.innerHTML = rows.length ? '<div class="mem-roles">' + rows.map(function (m) {
        return '<form class="mem-role-row mem-verify-row" data-id="' + m.id + '">'
          + '<div class="mem-verify-who"><b>' + escapeHtml(m.name || '(no name)') + '</b>'
          + ' <span class="mem-chip">' + escapeHtml(m.state === 'grandfathered' ? 'grandfathered' : 'not a member yet') + '</span>'
          + '<div class="muted tiny">' + escapeHtml(m.email) + ' · ' + escapeHtml(m.role)
          + (m.since ? ' · since ' + escapeHtml(String(m.since).slice(0, 10)) : '') + '</div>'
          + '<div class="muted tiny">' + escapeHtml(m.why) + '</div></div>'
          + '<label class="fld mem-verify-basis"><span>What this rests on</span><input name="basis" maxlength="200" placeholder="Saw their ID · signed form on file · known to the team at Egbeda" /></label>'
          + '<div class="mem-role-ops"><button type="submit" class="btn btn-primary btn-sm">Verify</button>'
          + '<button type="button" class="btn btn-outline btn-sm" data-mv-decline="' + m.id + '" data-name="' + escapeHtml(m.name || m.email) + '">Not a member</button></div></form>';
      }).join('') + '</div>'
        : emptyHtml('Nobody is waiting.', 'Every member has been checked, and an address on its own makes nobody a member.');
    }).catch(function () { box.innerHTML = '<p class="muted">Could not load the list.</p>'; });
  }

  function openMember(id) {
    memOpen = +id;
    api('roster_get&id=' + memOpen).then(function (r) {
      var m = r.data && r.data.member; if (!m) { toast('Could not open.'); return; }
      $('#mdTitle').textContent = m.name + (m.ngv ? ' · NextGen Vanguard' : m.learner ? ' · Academy learner (not a member)' : '');
      memFill('#md_role', memRoles, m.role); memFill('#md_level', memLevels, m.level || 'O', function (x) { return 'Level ' + x; });
      ['name', 'email', 'phone', 'notes', 'work_roles', 'about'].forEach(function (k) { $('#md_' + k).value = m[k] || ''; });
      centrePick($('#md_centre'), m.centre || '');
      roleChips(); memNotesLoad(memOpen);
      $('#md_bday').value = m.birthday || ''; $('#md_joined').value = m.joined_on || '';
      $('#mdCards').innerHTML = memCardsHTML(m.cards);
      /* Printing is the office's job: PDF for a card printer, PNGs, or an A4 run (card/print.php). */
      $('#mdPrint').href = '/card/print.php?member=' + encodeURIComponent(memOpen);
      if (window.AvCardPhoto) window.AvCardPhoto.load(memOpen);
      $('#mdPrint').hidden = !(m.cards || []).some(function (c) { return c.kind === 'secure' && c.status === 'active'; });
      $('#mdRetire').hidden = !(m.cards || []).some(function (c) { return c.kind === 'printed' && c.status === 'active'; });
      $('#mdSuspend').textContent = m.status === 'suspended' ? 'Reactivate' : 'Suspend';
      $('#mdSuspend').setAttribute('data-to', m.status === 'suspended' ? 'active' : 'suspended');
      /* A staff member's access, status and email are a Super Admin's. Say so
         rather than offer a control the server will refuse. */
      var locked = !!m.staff && currentRole !== 'superadmin';
      ['#md_role', '#md_email', '#mdSuspend'].forEach(function (s) { $(s).disabled = locked; });
      $('#md_lock').hidden = !locked;
      $('#md_lock').textContent = locked ? m.name + ' is staff: only a Super Admin changes their access level, status or email.' : '';
      memMember = m; $('#mdMsForm').hidden = true;
      $('#mdMembership').innerHTML = msHTML(m.membership); loadMemMembership();
      memVolDraw(m);
      memEvalDraw(m);
      if (window.AvLearners) window.AvLearners.rosterSummary(m, $('#mdAcademy'));
      memErrors('#md_errors', null);
      $('#memDrawer').hidden = false; $('#md_name').focus();
    });
  }
  function closeMember() { $('#memDrawer').hidden = true; memOpen = 0; }

  /* How they are doing (lib/MemberEvaluation.php): the records side by side,
     one standing, and its reasons written out — never a label alone. A part
     that could not be read is said, not shown as nothing. */
  function memEvalDraw(m) {
    var e = m.evaluation || {}, box = $('#mdEval'), nb = $('#mdNgv');
    if (!e.ok) { box.innerHTML = '<h3 class="mem-card-h" id="mdEvalH">How they are doing</h3><p class="muted">Could not read their records just now. Close and open again to retry.</p>'; nb.hidden = true; return; }
    var pct = function (v) { return v === null || v === undefined ? '—' : v + '%'; };
    var stat = function (n, label, sub, tone) { return '<div class="mem-eval-stat' + (tone ? ' is-' + tone : '') + '"><span class="mem-eval-n">' + n + '</span><span class="mem-eval-l">' + escapeHtml(label) + '</span>' + (sub ? '<span class="mem-eval-s">' + escapeHtml(sub) + '</span>' : '') + '</div>'; };
    var gone = function (k) { return (e.unavailable || []).indexOf(k) >= 0; };
    var a = e.attendance, c = e.commitments, g = e.growth, mo = e.money;
    var ten = e.tenure || {};
    var h = '<div class="mem-eval-top"><h3 class="mem-card-h" id="mdEvalH">How they are doing</h3><span class="mem-eval-tags">'
      + (ten.first_year ? '<span class="mem-eval-badge" title="Joined ' + escapeHtml(ten.since || '') + '">First year</span>' : '')
      + '<span class="mem-eval-badge is-' + e.standing + '">' + escapeHtml(e.standing_label) + '</span></span></div>';
    var why = (e.concerns || []).map(function (t) { return '<li class="is-concern">' + escapeHtml(t) + '</li>'; }).join('')
      + (e.strengths || []).map(function (t) { return '<li class="is-strength">' + escapeHtml(t) + '</li>'; }).join('')
      + (e.notes || []).map(function (t) { return '<li class="is-note">' + escapeHtml(t) + '</li>'; }).join('');
    h += why ? '<ul class="mem-eval-why">' + why + '</ul>' : '<p class="muted tiny">Nothing stands out in their records either way.</p>';
    h += '<div class="mem-eval-grid">';
    var tr = a && a.trend, arrow = tr ? ({ slipping: '↓ ', improving: '↑ ', level: '' })[tr.direction] : '';
    if (a) h += stat(pct(a.rate), 'Attendance', (tr ? arrow + tr.recent + '% last 30 days · was ' + tr.before + '%' : a.counted + ' day' + (a.counted === 1 ? '' : 's') + ' counted · ' + e.days + ' days'), (a.enough && a.rate < 70) || (tr && tr.direction === 'slipping') ? 'low' : '')
      + stat(pct(a.punctuality), 'On time', a.grade ? 'grade ' + a.grade : 'no grade yet')
      + stat(a.late, 'Late', a.late_minutes + ' min in all · ' + a.late_30 + ' in 30 days', a.late_30 >= 3 ? 'low' : '')
      + stat(a.absent, 'Absent', a.excused ? a.excused + ' excused' : '')
      + stat(a.streak, 'On-time streak', 'days in a row');
    else if (gone('attendance')) h += stat('?', 'Attendance', 'could not be read');
    if (c) h += stat(pct(c.rate), 'Commitments kept', c.done + ' kept · ' + c.missed + ' missed' + (c.overdue ? ' · ' + c.overdue + ' overdue' : ''), c.overdue ? 'low' : '');
    else if (gone('commitments')) h += stat('?', 'Commitments', 'could not be read');
    if (mo) h += stat(naira(mo.fines_owing_ngn), 'Fines owing', mo.fines_open + ' open', mo.fines_owing_ngn > 0 ? 'low' : '')
      + stat(mo.dues_owes ? mo.dues_months : '—', 'Months behind on dues', mo.dues_owes ? naira(mo.dues_ngn) + ' owed' : 'no dues owed', mo.dues_owes && mo.dues_months >= 2 ? 'low' : '');
    else if (gone('money')) h += stat('?', 'Fines and dues', 'could not be read');
    h += '</div>';
    if (g) h += '<div class="mem-eval-growth"><p><b>Level ' + escapeHtml(g.level) + '</b> ' + escapeHtml(g.level_label || '')
      + (g.next ? ' · next: <b>' + escapeHtml(g.next) + '</b> ' + escapeHtml(g.next_label || '') + (g.ready ? ' — <span class="mem-eval-ok">meets the bar</span>' : '') : '')
      + (g.mentees ? ' · ' + g.mentees + ' active mentee' + (g.mentees === 1 ? '' : 's') : '') + '</p>'
      + (!g.ready && (g.gaps || []).length ? '<details class="mem-eval-gaps"><summary>What stands between them and ' + escapeHtml(g.next || 'the next level') + ' (' + g.gaps.length + ')</summary><ul>' + g.gaps.map(function (t) { return '<li>' + escapeHtml(t) + '</li>'; }).join('') + '</ul></details>' : '')
      + (g.review ? '<p class="muted tiny">Latest promotion review: ' + escapeHtml(g.review.status || 'open') + (g.review.to ? ' (to ' + escapeHtml(g.review.to) + ')' : '') + '.</p>' : '') + '</div>';
    h += memFollowHTML(m, e);
    box.innerHTML = h;

    /* A vanguard is a member: their programme is part of their record, here. */
    var v = e.vanguard;
    if (!v) { nb.hidden = true; nb.innerHTML = ''; return; }
    nb.hidden = false;
    nb.innerHTML = '<div class="mem-eval-top"><h3 class="mem-card-h" id="mdNgvH">NextGen Vanguard</h3><span class="mem-eval-badge">' + escapeHtml(({ active: 'On the programme', paused: 'On a break', completed: 'Completed' })[v.status] || v.status) + '</span></div>'
      + (v.probation ? '<p class="mem-eval-warn">On probation since ' + escapeHtml(v.probation.since) + (v.probation.until ? ' until ' + escapeHtml(v.probation.until) : '') + ': ' + escapeHtml(v.probation.reason) + '</p>' : '')
      + '<div class="mem-eval-grid">'
      + stat(escapeHtml(v.track || '—'), 'Track', v.cohort ? 'cohort ' + v.cohort : '')
      + stat(v.months_in, 'Months in', v.start ? 'from ' + v.start + (v.end ? ' · ends ' + v.end : '') : 'no start date')
      + stat(v.points, 'Points', v.points_month + ' this month')
      + stat(naira(v.owing_ngn), 'Programme account', v.owing_ngn > 0 ? 'owing' : 'nothing owing', v.owing_ngn > 0 ? 'low' : '')
      + stat(escapeHtml(v.card || '—'), 'NGV card', v.card ? 'active' : 'none issued')
      + '</div>'
      + (v.recorded ? '<p class="mem-eval-links"><button type="button" class="btn btn-outline btn-sm" data-ngv-record="' + m.id + '">Open their programme record</button>'
        + ' <button type="button" class="btn btn-outline btn-sm" data-ngv-page="fines">Fines desk</button> <button type="button" class="btn btn-outline btn-sm" data-ngv-page="attendance">NGV attendance</button></p>'
        : '<p class="muted tiny">Known by their NGV card only: there is no programme record for them yet. Enrol them from the registration desk.</p>');
  }
  /* Following up (lib/MemberFollowUps.php): one open at a time, an owner and
     a day; closed with what happened, which goes into the notes as well. */
  function memFollowHTML(m, e) {
    var open = e.followup_open, past = (e.followups || []).filter(function (f) { return f.status !== 'open'; }).slice(0, 3);
    var h = '<div class="mem-follow" id="mdFollow">';
    if (open) {
      h += '<p class="mem-follow-now' + (open.overdue ? ' is-late' : '') + '"><b>Follow-up</b> · ' + escapeHtml(open.owner) + ', due ' + escapeHtml(open.due_on) + (open.overdue ? ' — <b>late</b>' : open.due ? ' — <b>today</b>' : '') + '<br><span>' + escapeHtml(open.reason) + '</span></p>'
        + '<form class="mem-follow-close" data-fu-close="' + open.id + '" autocomplete="off"><label class="fld"><span>What happened</span><textarea name="outcome" rows="2" maxlength="1000" required placeholder="Spoke to her mother; transport problem until January. Back on Saturday."></textarea></label>'
        + '<div class="mem-follow-btns"><button type="submit" class="btn btn-primary btn-sm" value="done">Done</button><button type="submit" class="btn btn-outline btn-sm" value="cancelled">Cancel the follow-up</button></div>'
        + '<p class="mem-errors" role="alert" hidden></p></form>';
    } else {
      var due = new Date(Date.now() + 7 * 864e5).toISOString().slice(0, 10);
      var team = m.followup_team || [], me = String(m.followup_me || '').toLowerCase();
      h += '<details class="mem-follow-new"' + (e.standing === 'attention' ? ' open' : '') + '><summary>' + (e.standing === 'attention' ? 'Follow up on this' : 'Follow up') + '</summary>'
        + '<form data-fu-open="' + m.id + '" autocomplete="off"><label class="fld"><span>What for</span><input name="reason" maxlength="500" required value="' + escapeHtml((e.concerns || [])[0] || '') + '"></label>'
        + '<div class="mem-create-grid"><label class="fld"><span>Who follows up</span><select name="owner">' + team.map(function (t) { return '<option' + (t.toLowerCase() === me ? ' selected' : '') + '>' + escapeHtml(t) + '</option>'; }).join('') + '</select></label>'
        + '<label class="fld"><span>By</span><input name="due_on" type="date" required value="' + due + '"></label></div>'
        + '<button type="submit" class="btn btn-primary btn-sm">Start the follow-up</button><p class="mem-errors" role="alert" hidden></p></form></details>';
    }
    if (past.length) h += '<ul class="mem-follow-past">' + past.map(function (f) { return '<li><b>' + escapeHtml(f.status === 'done' ? 'Done' : 'Cancelled') + '</b> ' + escapeHtml(String(f.closed_at).slice(0, 10)) + ' · ' + escapeHtml(f.closed_by) + ': ' + escapeHtml(f.outcome) + '</li>'; }).join('') + '</ul>';
    return h + '</div>';
  }
  document.addEventListener('submit', function (ev) {
    var f = ev.target; if (!f.matches || !f.matches('[data-fu-open],[data-fu-close]')) return;
    ev.preventDefault();
    var err = f.querySelector('.mem-errors'), btn = ev.submitter, opening = f.hasAttribute('data-fu-open');
    var body = opening ? { id: +f.getAttribute('data-fu-open'), reason: f.reason.value, owner: f.owner.value, due_on: f.due_on.value }
                       : { followup_id: +f.getAttribute('data-fu-close'), outcome: f.outcome.value, status: (btn && btn.value) || 'done' };
    f.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
    post(opening ? 'member_followup_open' : 'member_followup_close', body).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { err.hidden = false; err.textContent = d.error || 'Could not save. Try again.'; f.querySelectorAll('button').forEach(function (b) { b.disabled = false; }); return; }
      toast(opening ? 'Follow-up started.' : 'Follow-up closed, and noted.');
      openMember(memOpen);
    });
  });
  /* The NGV console is part of Members: open it, at one page or one person. */
  function openNgv(key, url) {
    closeMember();
    activateTab('ngv');
    if (key) loadFrame('ngv', key);
    if (url) { var f = document.querySelector('iframe[data-frame-for="ngv"]'); if (f) f.setAttribute('src', url); markFrameTab('ngv', 'members'); }
  }
  document.addEventListener('click', function (ev) {
    var back = ev.target.closest && ev.target.closest('[data-tab-go]');
    if (back) { activateTab(back.getAttribute('data-tab-go')); return; }
    var t = ev.target.closest && ev.target.closest('[data-ngv-record],[data-ngv-page],[data-ngv-open]');
    if (!t) return;
    if (t.hasAttribute('data-ngv-record')) openNgv('', '/academy/ngv/members.php?m=' + encodeURIComponent(t.getAttribute('data-ngv-record')));
    else openNgv(t.getAttribute('data-ngv-page') || t.getAttribute('data-ngv-open') || 'members');
  });

  /* Volunteers by project — the office's view of who serves what. */
  function loadVolProjects() {
    volMeta = null;
    volLoadMeta().then(function (m) {
      $('#vpList').innerHTML = m.projects.map(function (p) {
        return '<div class="vp-card' + (p.active ? '' : ' is-off') + '"><div class="vp-card-h"><b>' + escapeHtml(p.name) + '</b>'
          + (p.source === 'ngg' ? ' <span class="badge">from NGG</span>' : '') + (p.active ? '' : ' <span class="badge draft">inactive</span>') + '</div>'
          + '<p class="muted tiny">' + escapeHtml(p.blurb || '') + '</p>'
          + '<div class="vp-card-f"><span class="vp-n">' + p.volunteers + '</span><span class="muted tiny">volunteer' + (p.volunteers === 1 ? '' : 's') + '</span>'
          + (p.source === 'ngg' ? '' : '<button class="btn btn-outline btn-sm vp-see" data-id="' + p.id + '" data-name="' + escapeHtml(p.name) + '">See volunteers</button>'
            + '<button class="btn btn-outline btn-sm vp-tog" data-id="' + p.id + '" data-name="' + escapeHtml(p.name) + '" data-blurb="' + escapeHtml(p.blurb || '') + '" data-on="' + (p.active ? 1 : 0) + '">' + (p.active ? 'Retire' : 'Restore') + '</button>')
          + '</div></div>';
      }).join('');
    });
  }
  /* NGG volunteers seeded from a file — linked as they sign in. */
  var vsText = '', vsName = '', vsDigest = '';
  function vsStatus() {
    api('vol_seed_status').then(function (r) {
      var d = r.data || {}; if (!d.ok) return;
      $('#vsStatus').textContent = d.seeded ? d.seeded + ' seeded · ' + d.linked + ' signed in and linked · ' + d.waiting + ' waiting for their first sign-in' : 'Nobody seeded yet.';
    });
  }
  function vsRun(apply) {
    if (!vsText) return;
    var b = apply ? $('#vsApply') : $('#vsCheck'); b.disabled = true;
    post('vol_seed_import', { csv: vsText, source: vsName, apply: apply, expect_digest: apply ? vsDigest : '' }).then(function (r) {
      var d = r.data || {};
      if (!d.ok) { $('#vsResult').innerHTML = '<div class="mem-errors" role="alert">' + escapeHtml(d.error || 'Refused.') + '</div>'; vsDigest = ''; $('#vsApply').hidden = true; return; }
      var c = d.counts || {}, MARK = { 'new': '+', update: '~', same: '=', refused: '!' };
      var head = '<p><b>' + (d.applied ? 'Seeded' : 'Would seed') + '</b> — new ' + c['new'] + ' · updated ' + c.update + ' · already current ' + c.same + ' · refused ' + c.refused + '</p>'
        + '<p class="muted tiny">' + c.has_account + ' already have an Afrovanguard account' + (d.applied ? ' — ' + d.linked + ' linked now' : ' and are linked when you apply') + '; the rest are linked at their first sign-in.</p>';
      var rows = (d.rows || []).filter(function (x) { return x.action !== 'same' || (x.notes || []).length; }).map(function (x) {
        return '<div class="mem-result-row"><span class="mk" aria-hidden="true">' + (MARK[x.action] || '?') + '</span><div><div><b>' + escapeHtml(x.name || '(no name)') + '</b> <span class="muted">' + escapeHtml(x.id) + ' · ' + escapeHtml(x.email) + '</span></div>'
          + '<div class="muted tiny">' + escapeHtml([x.programme, x.role, x.centre].filter(Boolean).join(' · ')) + (x.account ? ' · has an account' : '') + '<span class="sr-only"> (' + escapeHtml(x.action) + ')</span></div>'
          + (x.notes || []).map(function (w) { return '<div class="muted tiny">↳ ' + escapeHtml(w) + '</div>'; }).join('') + '</div></div>';
      }).join('');
      $('#vsResult').innerHTML = head + rows;
      if (d.applied) { vsDigest = ''; $('#vsApply').hidden = true; toast('Volunteers seeded.'); vsStatus(); loadVolProjects(); }
      else { vsDigest = d.digest; var n = c['new'] + c.update; $('#vsApply').hidden = n === 0; $('#vsApply').textContent = 'Seed ' + n + ' volunteer' + (n === 1 ? '' : 's'); }
    }).catch(function () { toast('Network error.'); }).finally(function () { b.disabled = false; });
  }
  if ($('#vsSeed')) {
    $('#vsFile').addEventListener('change', function () {
      var f = this.files && this.files[0]; this.value = ''; if (!f) return;
      f.text().then(function (t) { vsText = t; vsName = f.name; $('#vsFileName').textContent = f.name; $('#vsCheck').disabled = false; vsDigest = ''; $('#vsApply').hidden = true; $('#vsResult').innerHTML = ''; });
    });
    $('#vsCheck').addEventListener('click', function () { vsRun(false); });
    $('#vsApply').addEventListener('click', function () { ask('Seed these volunteers?', 'Seed volunteers', 'This is what the check above described.').then(function (ok) { if (ok) vsRun(true); }); });
  }
  function volProjectMembers(id, name) {
    api('vol_project_members&id=' + id).then(function (r) {
      var v = (r.data && r.data.volunteers) || [], box = $('#vpMembers');
      box.hidden = false;
      box.innerHTML = '<h3>' + escapeHtml(name) + ' · ' + v.length + ' volunteer' + (v.length === 1 ? '' : 's') + '</h3>'
        + (v.length ? v.map(function (x) { return '<div class="mem-card-row"><span>' + escapeHtml(x.name) + '</span><span class="badge">' + escapeHtml(x.type_label) + '</span><span class="muted tiny">since ' + escapeHtml(x.since) + '</span><button class="btn btn-outline btn-sm mem-open ml-auto" data-id="' + x.id + '">Open</button></div>'; }).join('')
          : emptyHtml('Nobody placed yet.', 'Choose members on the Roster → “Make volunteers”.'));
    });
  }
  document.addEventListener('click', function (ev) {
    var see = ev.target.closest('.vp-see'), tog = ev.target.closest('.vp-tog');
    if (see) volProjectMembers(+see.getAttribute('data-id'), see.getAttribute('data-name'));
    if (tog) post('vol_project_save', { id: +tog.getAttribute('data-id'), name: tog.getAttribute('data-name'), blurb: tog.getAttribute('data-blurb'), active: tog.getAttribute('data-on') !== '1' }).then(loadVolProjects);
    if (ev.target.id === 'vpAdd') {
      post('vol_project_save', { name: $('#vpName').value, blurb: $('#vpBlurb').value }).then(function (r) {
        var d = r.data || {}; if (!d.ok) { toast(d.error || 'Refused.'); return; }
        $('#vpName').value = ''; $('#vpBlurb').value = ''; toast('Programme added.'); loadVolProjects();
      });
    }
  });

  /* Volunteer — explicit: an admin makes a member one (or a team, NGG or the
     People page does). Being a member is not enough. */
  var VOL_WHY = { roster: 'made a volunteer here', team: 'serves on a volunteer team', ngg: 'an NGG volunteer', people: 'listed as a volunteer on the People page' };
  var volMeta = null;   // {projects, types}
  function volLoadMeta() {
    if (volMeta) return Promise.resolve(volMeta);
    return api('vol_projects').then(function (r) { volMeta = { projects: (r.data && r.data.projects) || [], types: (r.data && r.data.types) || {} }; return volMeta; });
  }
  function volFillPickers(pSel, tSel) {
    volLoadMeta().then(function (m) {
      var p = $(pSel), t = $(tSel), keepP = p.value, keepT = t.value;
      p.innerHTML = '<option value="">Expression or programme…</option>' + m.projects.filter(function (x) { return x.active && x.source !== 'ngg'; })
        .map(function (x) { return '<option value="' + x.id + '">' + escapeHtml(x.name) + '</option>'; }).join('');
      t.innerHTML = Object.keys(m.types).map(function (k) { return '<option value="' + k + '">' + escapeHtml(m.types[k]) + '</option>'; }).join('');
      if (keepP) p.value = keepP; t.value = keepT || 'general';
    });
  }
  function memVolDraw(m) {
    var why = m.volunteer || [], box = $('#mdVol'), projs = m.volunteer_projects || [];
    var own = why.indexOf('roster') >= 0 || why.indexOf('team') >= 0;
    box.innerHTML = '<div class="mem-card-row">' + (why.length ? '<span class="badge published">Volunteer</span><span class="muted">' + why.map(function (w) { return escapeHtml(VOL_WHY[w] || w); }).join(' · ') + '</span>'
        : '<span class="muted">Not a volunteer. Place them on an expression or programme to make them one.</span>')
      + (own ? '<button class="btn btn-outline btn-sm ml-auto" id="mdVolOff">Remove from volunteers</button>' : '') + '</div>'
      + projs.map(function (p) {
          return '<div class="mem-card-row"><span class="badge">' + escapeHtml(p.name) + '</span><span>' + escapeHtml(p.type_label) + '</span>'
            + '<span class="muted tiny">' + (p.source === 'ngg' ? 'placed by NGG' + (p.centre ? ' · ' + escapeHtml(p.centre) : '') : 'since ' + escapeHtml(p.since || '')) + '</span>'
            + (p.source === 'ngg' ? '' : '<button class="btn btn-outline btn-sm vp-un ml-auto" data-p="' + p.project_id + '">End</button>') + '</div>';
        }).join('');
    volFillPickers('#mdVolProject', '#mdVolType');
    var off = $('#mdVolOff');
    if (off) off.onclick = function () { ask('Remove ' + m.name + ' from volunteers?', 'Remove from volunteers', 'Every placement ends and they leave their volunteer teams; their hours stay on record.').then(function (ok) { if (ok) memVolSet('volunteer_remove'); }); };
    box.querySelectorAll('.vp-un').forEach(function (b) {
      b.onclick = function () {
        post('vol_unassign', { id: memOpen, project_id: +b.getAttribute('data-p') }).then(function () { memVolRefresh(); });
      };
    });
    $('#mdVolAdd').onclick = function () {
      var pj = +$('#mdVolProject').value; if (!pj) { toast('Choose the expression or programme.'); return; }
      memVolSet('volunteer_add', { project_id: pj, type: $('#mdVolType').value });
    };
  }
  function memVolRefresh() {
    var id = memOpen;
    api('roster_get&id=' + id).then(function (g) { if (g.data && g.data.member && memOpen === id) memVolDraw(g.data.member); });
  }
  function memVolSet(action, value) {
    var id = memOpen;
    /* The drawer's volunteer buttons are the same declared actions, run the same way. */
    memRunAction(action, [id], value).then(function (res) {
      var x = res.results[0] || {};
      if (!res.ran || x.outcome === 'refused') { toast(x.error || res.error || 'Refused.'); }
      else toast(action === 'volunteer_add' ? 'Placed on the project.' : 'Removed from volunteers.');
      memVolRefresh(); volMeta = null;
      loadMemRoster();
    });
  }

  /* Import */
  var miText = '', miName = '', miDigest = '';
  function loadMemFormats(pickId) {
    api('card_formats').then(function (r) {
      memFormats = (r.data && r.data.formats) || [];
      var el = $('#miFormat'), keep = el.value;
      el.innerHTML = '<option value="">Only their NGV number (if the sheet has one)</option>'
        + memFormats.map(function (f) { return '<option value="' + escapeHtml(f.id) + '">' + escapeHtml(f.label) + '</option>'; }).join('')
        + (currentRole === 'superadmin' ? '<option value="__add">Describe another kind of card…</option>' : '');
      el.value = keep && keep !== '__add' ? keep : '';
      $('#miTry').hidden = !el.value;
      /* The ID column: NGV numbers, or one of the organisation's own ID formats. */
      var idEl = $('#miIdFormat'), idKeep = idEl.value;
      idEl.innerHTML = '<option value="">NGV numbers (A-NGV-25-0001)</option>'
        + memFormats.filter(function (f) { return String(f.id).indexOf('id-') === 0; }).map(function (f) { return '<option value="' + escapeHtml(f.id) + '">' + escapeHtml(f.label) + ' — ' + escapeHtml(f.mask) + '</option>'; }).join('')
        + '<option value="__add">Define our ID format…</option>';
      if (pickId) idKeep = pickId;
      idEl.value = idKeep && idKeep !== '__add' && Array.prototype.some.call(idEl.options, function (o) { return o.value === idKeep; }) ? idKeep : '';
    });
  }
  function miReset() { miDigest = ''; $('#miApply').hidden = true; $('#miResult').innerHTML = ''; }
  /* Recent imports, each undoable as a whole with one reason (MemberRoster::undoImport). */
  function miRuns() {
    var box = $('#miRuns'); if (!box) return;
    api('roster_import_runs').then(function (r) {
      var runs = (r.data && r.data.runs) || [];
      box.innerHTML = runs.length ? '<h4 class="tiny mi-runs-h">Recent imports</h4>' + runs.slice(0, 10).map(function (x) {
        return '<div class="mem-result-row"><span class="mk">#' + x.id + '</span><div><div><b>' + escapeHtml(x.source || 'no file name') + '</b> <span class="muted tiny">' + escapeHtml(String(x.at).slice(0, 16)) + ' · ' + escapeHtml(x.actor) + '</span></div>'
          + '<div class="muted tiny">new ' + x.created + ' · updated ' + x.updated + ' · unchanged ' + x.unchanged + ' · refused ' + x.failed + '</div>'
          + (x.undone_at ? '<div class="muted tiny">↳ Undone ' + escapeHtml(String(x.undone_at).slice(0, 10)) + ' by ' + escapeHtml(x.undone_by) + ': ' + escapeHtml(x.undo_reason) + '</div>'
             : (x.undoable ? '<button type="button" class="btn btn-outline btn-sm" data-mi-undo="' + x.id + '" data-n="' + x.undoable + '">Undo this import</button>' : '')) + '</div></div>';
      }).join('') : '';
    });
  }
  function miUndo(id, n) {
    var why = prompt('Undo import #' + id + ' (' + n + ' member' + (n === 1 ? '' : 's') + '): members it added are suspended, fields it changed go back — unless somebody has changed them since. Why? (at least 10 characters)');
    if (why === null) return;
    post('roster_import_undo', { id: id, reason: why }).then(function (r) {
      var d = r.data || {};
      if (d.code === 'approval_pending') { approvalsBadge(); toast(d.error); return; }
      if (!d.ok) { toast(d.error || 'Not undone.'); return; }
      toast('Import #' + id + ' undone — ' + d.suspended + ' suspended · ' + d.restored + ' put back · ' + d.kept + ' kept · ' + d.refused + ' refused.');
      miRuns();
    }).catch(function () { toast('Network error.'); });
  }
  function miRun(apply) {
    if (!miText) return;
    var b = apply ? $('#miApply') : $('#miCheck'); b.disabled = true;
    post('roster_import', { csv: miText, source: miName, apply: apply, expect_digest: apply ? miDigest : '', overwrite: $('#miOverwrite').checked, card_format: $('#miFormat').value, id_format: $('#miIdFormat').value })
      .then(function (r) {
        var d = r.data || {};
        if (!d.ok) { $('#miResult').innerHTML = '<div class="mem-errors">' + escapeHtml(d.error || 'The import was refused.') + '</div>'; if (d.code === 'roster_changed') miReset(); return; }
        var MARK = { create: '+', update: '~', failed: '!', unchanged: '=' };
        var c = d.cards || {};
        var head = '<p><b>' + (d.applied ? 'Imported' : 'Would import') + '</b> — new ' + d.created + ' · updated ' + d.updated + ' · already current ' + d.unchanged + ' · refused ' + d.failed + '</p>'
          + '<p class="muted tiny">' + (d.applied ? 'Cards — ' + c.issued + ' secure issued · ' + c.ngv + ' NGV numbers kept · ' + (c.ids ? c.ids + ' member IDs recorded · ' : '') + c.printed + ' old cards recorded' + (c.taken ? ' · ' + c.taken + ' already somebody else’s' : '') + (d.linked ? ' · ' + d.linked + ' NGV applications linked' : '')
              : c.would_issue + ' member(s) would get a secure card for the gate') + '</p>'
          + (d.previous ? '<p class="muted tiny">This exact file was imported on ' + escapeHtml(String(d.previous.at).slice(0, 10)) + ' by ' + escapeHtml(d.previous.actor) + '. Importing it again is safe.</p>' : '')
          + ((d.unknown_columns || []).length ? '<p class="muted tiny">Columns not used: ' + d.unknown_columns.map(escapeHtml).join(', ') + '</p>' : '');
        var rows = (d.rows || []).map(function (x) {
          return '<div class="mem-result-row"><span class="mk">' + (MARK[x.action] || '?') + '</span><div><div><b>' + escapeHtml(x.name || x.ref) + '</b> <span class="muted">' + escapeHtml(x.ref) + '</span></div>'
            + (x.detail ? '<div class="muted tiny">' + escapeHtml(x.detail) + '</div>' : '')
            + (x.warnings || []).map(function (w) { return '<div class="muted tiny">↳ ' + escapeHtml(w) + '</div>'; }).join('') + '</div></div>';
        }).join('');
        $('#miResult').innerHTML = head + rows;
        if (d.applied) { miReset(); $('#miResult').innerHTML = head + rows; toast('Members imported.'); miRuns(); }
        else { miDigest = d.digest; var n = d.created + d.updated + (c.would_issue || 0); $('#miApply').hidden = n === 0; $('#miApply').textContent = 'Import ' + (d.created + d.updated) + ' member(s)'; }
      }).catch(function () { toast('Network error.'); }).finally(function () { b.disabled = false; });
  }

  if ($('#membersView')) {
    document.querySelectorAll('.subtab[data-mv]').forEach(function (b) { b.addEventListener('click', function () { memTab(b.getAttribute('data-mv')); }); });
    $('#memQ').addEventListener('input', function () { clearTimeout(memT); memT = setTimeout(function () { memPage = 1; loadMemRoster(); }, 280); });
    $('#memSegment').innerHTML = '<option value="">Any record</option>' + Object.keys(MEM_SEGMENTS).map(function (k) { return '<option value="' + k + '">' + escapeHtml(MEM_SEGMENTS[k]) + '</option>'; }).join('');
    ['#memRole', '#memStatus', '#memKind', '#memWorkRole', '#memCentre', '#memLevel', '#memVolunteer', '#memMissing', '#memMembership', '#memSegment', '#memSort'].forEach(function (s) { $(s).addEventListener('change', function () { memPage = 1; memSel = {}; loadMemRoster(); }); });
    /* A tile opens its list: the roster with exactly that filter and no other. */
    $('#memTiles').addEventListener('click', function (e) {
      if (e.target.closest('#memDashRetry')) { loadMemDash(); return; }
      if (e.target.closest('[data-offline]')) { e.preventDefault(); $('#offStatus').value = 'held'; memTab('offline'); return; }
      var a = e.target.closest('[data-ms],[data-kind],[data-seg],[data-all]'); if (!a) return; e.preventDefault();
      ['#memRole', '#memStatus', '#memMissing', '#memMembership', '#memSegment', '#memWorkRole', '#memCentre', '#memLevel', '#memVolunteer'].forEach(function (x) { $(x).value = ''; });
      $('#memQ').value = ''; $('#memKind').value = '';
      if (a.getAttribute('data-kind')) $('#memKind').value = a.getAttribute('data-kind');
      /* Owing dues is a MEMBER's obligation, so those two lists stay on members;
         the other dues states are over every account, learners included. */
      else if (a.getAttribute('data-ms')) { $('#memMembership').value = a.getAttribute('data-ms'); $('#memKind').value = /^(owing|obliged)$/.test(a.getAttribute('data-ms')) ? '' : 'all'; }
      else $('#memSegment').value = a.getAttribute('data-seg');
      memPage = 1; memSel = {}; memTab('roster');
    });
    $('#duesRules').addEventListener('submit', saveDues);
    $('#acmRules').addEventListener('submit', saveAcademyMembership);
    $('#acm_mode').addEventListener('change', acmShowMode);
    $('[data-pane="dues"]').addEventListener('click', function (e) {
      if (e.target.closest('#duesRetry')) { loadDues(); return; }
      var o = e.target.closest('.dues-open'); if (o) { openMember(+o.getAttribute('data-id')); return; }
      if (e.target.closest('#duesOpenRoster')) {
        ['#memRole', '#memStatus', '#memMissing', '#memSegment', '#memWorkRole', '#memCentre', '#memLevel', '#memVolunteer', '#memKind'].forEach(function (x) { $(x).value = ''; });
        $('#memQ').value = ''; $('#memMembership').value = 'owing'; memPage = 1; memSel = {}; memTab('roster');
      }
    });
    $('#memList').addEventListener('change', function (e) {
      var c = e.target.closest('.mem-pick'); if (!c) return;
      if (c.checked) memSel[+c.getAttribute('data-id')] = true; else delete memSel[+c.getAttribute('data-id')];
      memBulkSync();
    });
    $('#memSelPage').addEventListener('change', function () {
      var on = this.checked; memPageIds.forEach(function (i) { if (on) memSel[i] = true; else delete memSel[i]; });
      document.querySelectorAll('#memList .mem-pick').forEach(function (c) { c.checked = on; }); memBulkSync();
    });
    $('#memBulkAll').addEventListener('click', function () {
      var b = this; b.disabled = true;
      api('roster_ids&' + memFilterQs()).then(function (r) {
        var d = r.data || {}; (d.ids || []).forEach(function (i) { memSel[i] = true; });
        if (d.capped) toast('Only the first ' + d.ids.length + ' can be chosen at once.');
        document.querySelectorAll('#memList .mem-pick').forEach(function (c) { c.checked = true; }); memBulkSync();
      }).finally(function () { b.disabled = false; });
    });
    $('#memBulkAction').addEventListener('change', memBulkSync);
    $('#memBulkClear').addEventListener('click', function () { memSel = {}; document.querySelectorAll('#memList .mem-pick').forEach(function (c) { c.checked = false; }); $('#memBulkResult').innerHTML = ''; memBulkSync(); });
    $('#memBulkGo').addEventListener('click', memBulkRun);
    if ($('#miRuns')) { $('#miRuns').addEventListener('click', function (e) { var u = e.target.closest('[data-mi-undo]'); if (u) miUndo(+u.getAttribute('data-mi-undo'), +u.getAttribute('data-n')); }); }
    $('#memList').addEventListener('click', function (e) { if (e.target.closest('#memRetry')) loadMemRoster(); });

    $('#msGrant').addEventListener('click', function () { $('#mdMsForm').hidden = false; $('#ms_months').focus(); });
    $('#msCancelForm').addEventListener('click', function () { $('#mdMsForm').hidden = true; });
    $('#msSave').addEventListener('click', function () {
      var amount = +$('#ms_amount').value || 0, done = function () { $('#mdMsForm').hidden = true; ['#ms_ref', '#ms_note', '#ms_paid_on'].forEach(function (s) { $(s).value = ''; }); $('#ms_amount').value = 0; $('#ms_evidence').value = ''; };
      if (amount === 0) { msChange({ do: 'grant', months: +$('#ms_months').value, amount_ngn: 0, method: $('#ms_method').value, reference: $('#ms_ref').value.trim(), note: $('#ms_note').value.trim() }, done); return; }
      /* Money: with its receipt, checked before anything is credited. */
      var file = $('#ms_evidence').files[0];
      if (!file) { toast('Attach the receipt — money is credited once it is checked and confirmed.'); return; }
      if (!$('#ms_method').value || $('#ms_method').value === 'waiver') { toast('Say how it was paid.'); return; }
      var fd = new FormData();
      [['id', memOpen], ['purpose', 'dues'], ['months', $('#ms_months').value], ['amount_ngn', amount], ['method', $('#ms_method').value],
       ['reference', $('#ms_ref').value.trim()], ['paid_on', $('#ms_paid_on').value]].forEach(function (kv) { fd.append(kv[0], String(kv[1])); });
      fd.append('evidence', file);
      var b = this; b.disabled = true; toast('Checking the receipt…');
      api('offline_submit', { method: 'POST', body: fd }).then(function (r) {
        var d = r.data || {};
        if (d.ok && d.status === 'verified') { toast('Receipt checked — dues credited.'); done(); loadMemMembership(); loadMemRoster(); return; }
        if (d.ok && d.status === 'checked') { toast('Receipt checked. Another admin confirms the money arrived (Offline payments), then it is credited.'); done(); return; }
        if (d.ok && d.status === 'held') { toast('Held, not credited: ' + (d.reasons || []).join(' ')); done(); return; }
        toast(d.error || 'Could not record that.');
      }).catch(function () { toast('Network error.'); }).finally(function () { b.disabled = false; });
    });
    $('#offStatus').addEventListener('change', loadOffline);
    $('#offExGrant').addEventListener('click', function () {
      var reason = $('#offExReason').value.trim();
      if (reason.length < 10) { toast('Say why they cannot pay through Paystack — they are shown it.'); return; }
      post('offline_exception_grant', { email: $('#offExEmail').value.trim(), purpose: $('#offExPurpose').value, reason: reason }).then(function (r) {
        var d = r.data || {};
        if (!d.ok) { toast(d.error || 'Not opened.'); return; }
        toast(d.unchanged ? 'Offline payment was already open for them.' : 'Offline payment opened. They have been told.');
        $('#offExEmail').value = ''; $('#offExReason').value = ''; loadOfflineExceptions();
      });
    });
    $('#offExList').addEventListener('click', function (e) {
      var b = e.target.closest('[data-offex-revoke]'); if (!b) return;
      var why = prompt('Why is offline payment being closed for them?'); if (!why) return;
      post('offline_exception_revoke', { id: +b.getAttribute('data-offex-revoke'), reason: why }).then(function (r) {
        var d = r.data || {}; toast(d.ok ? 'Closed.' : (d.error || 'Not closed.')); loadOfflineExceptions();
      });
    });
    document.querySelectorAll('.nav-fold').forEach(function (b) {
      var box = document.getElementById(b.getAttribute('aria-controls'));
      var saved = null; try { saved = localStorage.getItem('av.studio.fold.' + box.id); } catch (e) {}
      if (saved === '1') setFold(box, true);
      b.addEventListener('click', function () { setFold(box, box.hidden); });
    });
    document.querySelectorAll('[data-frame-tab]').forEach(function (b) {
      b.addEventListener('click', function () { loadFrame(b.getAttribute('data-frame-tab'), b.getAttribute('data-frame-key')); });
    });
    /* A link followed inside the console moves its tab and the address with it. */
    document.querySelectorAll('iframe[data-frame-for]').forEach(function (fr) {
      fr.addEventListener('load', function () {
        var id = fr.getAttribute('data-frame-for'), path = '';
        try { path = fr.contentWindow.location.pathname; } catch (e) { return; }
        var key = frameKeyFor(id, path); if (!key) return;
        markFrameTab(id, key);
        if (views[id] && !views[id].hidden && (FRAMES[id] || []).length > 1) setHash(id, key, true);
      });
    });
    $('#findOpen').addEventListener('click', findOpen);
    document.addEventListener('keydown', function (e) {
      if ((e.ctrlKey || e.metaKey) && !e.altKey && (e.key === 'k' || e.key === 'K')) { e.preventDefault(); if ($('#findBox').hidden) findOpen(); else findClose(true); return; }
      if ($('#findBox').hidden) return;
      if (e.key === 'Escape') { e.preventDefault(); findClose(true); }
      else if (e.key === 'ArrowDown') { e.preventDefault(); if (findHits.length) { findSel = (findSel + 1) % findHits.length; findRender(); } }
      else if (e.key === 'ArrowUp') { e.preventDefault(); if (findHits.length) { findSel = (findSel - 1 + findHits.length) % findHits.length; findRender(); } }
      else if (e.key === 'Enter') { e.preventDefault(); findGo(findSel); }
      else if (e.key === 'Tab') { e.preventDefault(); $('#findInput').focus(); }   // the dialog keeps focus
    });
    $('#findInput').addEventListener('input', function () { findSel = 0; findRender(); });
    $('#findList').addEventListener('click', function (e) { var li = e.target.closest('[data-find]'); if (li) findGo(+li.getAttribute('data-find')); });
    $('#findBox').addEventListener('click', function (e) { if (e.target === this) findClose(true); });
    function markTodayFilter() {
      document.querySelectorAll('[data-today-filter]').forEach(function (x) { var on = x.getAttribute('data-today-filter') === todayFilter; x.classList.toggle('active', on); x.setAttribute('aria-pressed', on ? 'true' : 'false'); });
    }
    document.querySelectorAll('[data-today-filter]').forEach(function (b) {
      b.addEventListener('click', function () { todayFilter = b.getAttribute('data-today-filter'); markTodayFilter(); loadToday(); });
    });
    $('#ovTodayList').addEventListener('click', function (e) {
      if (e.target.closest('#ovTodayRetry')) { loadToday(); return; }
      var ob = e.target.closest('[data-today-queue]');
      if (ob) {
        var qbox = ob.parentNode.querySelector('[data-today-qbox]'), open = qbox.hidden;
        qbox.hidden = !open; ob.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) loadQueue(qbox, ob.getAttribute('data-today-queue'));
        return;
      }
      var qb = e.target.closest('[data-today-qbox]');
      if (qb) {
        var q = qb.getAttribute('data-today-qbox'), tr = e.target.closest('[data-q-row]');
        if (!tr) return;
        var due = tr.querySelector('[data-q-due]').value, who = tr.querySelector('[data-q-who]').value;
        if (e.target.closest('[data-q-take]')) queueAct(qb, q, { id: +tr.getAttribute('data-q-row'), due_by: due }, 'queue_assign');
        else if (e.target.closest('[data-q-give]')) queueAct(qb, q, { id: +tr.getAttribute('data-q-row'), assignee: who, due_by: due }, 'queue_assign');
        else if (e.target.closest('[data-q-release]')) queueAct(qb, q, { id: +tr.getAttribute('data-q-row') }, 'queue_release');
        return;
      }
      var b = e.target.closest('[data-today-go]'); if (!b) return;
      var go = b.getAttribute('data-today-go'), tab = b.getAttribute('data-today-tab');
      if (go === 'overview') { todayFilter = 'mine'; markTodayFilter(); loadToday(); return; }
      if (!roleAllows(go)) return;
      if (go === 'gifts') $('#giftsStatus').value = 'pending';
      if (go === 'ngv') { openNgv(tab || 'members'); return; }
      activateTab(go);
      if (go === 'members' && tab) memTab(tab);
    });
    document.querySelectorAll('[data-att-tab]').forEach(function (b) { b.addEventListener('click', function () { attTab(b.getAttribute('data-att-tab')); }); });
    $('#attDay').addEventListener('change', loadAttendance);
    /* Holidays: a list of dates to add to and remove from, saved with the rest. */
    $('#attGroups').addEventListener('click', function (e) {
      var x = e.target.closest('[data-att-hol-x]');
      if (x) { var li = x.closest('li'), ul = li.parentNode; li.remove(); if (!ul.querySelector('[data-att-hol-x]')) ul.innerHTML = '<li class="muted att-hol-none">No holidays set.</li>'; $('#attSaved').textContent = 'Not saved yet.'; return; }
      if (e.target.closest('#attHolAdd')) {
        var d = $('#attHolNew').value; if (!/^\d{4}-\d{2}-\d{2}$/.test(d)) { $('#attHolNew').focus(); return; }
        var list = document.querySelector('[data-att-holidays] .att-hols');
        if (list.querySelector('[data-att-hol-x="' + d + '"]')) return;
        var none = list.querySelector('.att-hol-none'); if (none) none.remove();
        var li = document.createElement('li'); li.innerHTML = '<span>' + escapeHtml(d) + '</span><button type="button" class="att-hol-x" data-att-hol-x="' + escapeHtml(d) + '" aria-label="Remove ' + escapeHtml(d) + '">×</button>';
        list.appendChild(li); $('#attHolNew').value = ''; $('#attSaved').textContent = 'Not saved yet.';
      }
    });
    $('#attRows').addEventListener('click', function (e) { if (e.target.closest('#attRetry')) loadAttendance(); });
    $('#attSettings').addEventListener('submit', function (e) {
      e.preventDefault();
      var vals = attCollect(), err = $('#attErrors'), btn = $('#attSave');
      document.querySelectorAll('.att-err').forEach(function (x) { x.hidden = true; });
      err.hidden = true;
      if (!Object.keys(vals).length) { $('#attSaved').textContent = 'Nothing has changed.'; return; }
      btn.disabled = true;
      post('rules_save', { rules: vals }).then(function (r) {
        var x = r.data || {};
        if (!x.ok) {
          Object.keys(x.errors || {}).forEach(function (k) { var el = document.getElementById('att_' + k.replace(/\./g, '_') + '_err'); if (el) { el.textContent = x.errors[k]; el.hidden = false; } });
          err.textContent = x.error || 'Not saved.'; err.hidden = false; return;
        }
        $('#attSaved').textContent = 'Saved. The gate judges the next scan by these.';
        loadAttendance();
      }).catch(function () { err.textContent = 'The Studio could not be reached. Nothing was saved; try again.'; err.hidden = false; })
        .finally(function () { btn.disabled = false; });
    });
    document.querySelectorAll('[data-don-tab]').forEach(function (b) { b.addEventListener('click', function () { donTab(b.getAttribute('data-don-tab')); }); });
    ['#donCampaign', '#donType', '#donFrom', '#donTo'].forEach(function (k) { $(k).addEventListener('change', function () { donPage = 0; loadDonations(); }); });
    $('#donQ').addEventListener('input', function () { clearTimeout(donTimer); donTimer = setTimeout(function () { donPage = 0; $('#donEmail').value = ''; loadDonations(); }, 300); });
    $('#donFilters').addEventListener('submit', function (e) { e.preventDefault(); donPage = 0; loadDonations(); });
    $('#donPrev').addEventListener('click', function () { if (donPage > 0) { donPage--; loadDonations(); } });
    $('#donNext').addEventListener('click', function () { donPage++; loadDonations(); });
    $('#donRows').addEventListener('click', function (e) { if (e.target.closest('#donRetry')) loadDonations(); });
    $('#donCount').addEventListener('click', function (e) { if (e.target.closest('#donClearEmail')) { $('#donEmail').value = ''; donPage = 0; loadDonations(); } });
    $('#donorQ').addEventListener('input', function () { clearTimeout(donTimer); donTimer = setTimeout(loadDonors, 300); });
    document.querySelectorAll('[data-don-seg]').forEach(function (b) { b.addEventListener('click', function () {
      donSeg = b.getAttribute('data-don-seg');
      document.querySelectorAll('[data-don-seg]').forEach(function (x) { var on = x === b; x.classList.toggle('active', on); x.setAttribute('aria-pressed', on ? 'true' : 'false'); });
      loadDonors(); }); });
    $('#donorRows').addEventListener('click', function (e) {
      var b = e.target.closest('[data-don-donor]'); if (!b) return;
      $('#donEmail').value = b.getAttribute('data-don-donor'); $('#donQ').value = ''; donPage = 0; donTab('gifts'); loadDonations();
    });
    $('#giftsRefresh').addEventListener('click', loadGifts);
    $('#giftsStatus').addEventListener('change', loadGifts);
    $('#giftForm').addEventListener('submit', function (e) {
      e.preventDefault();
      var err = $('#gf_errors'), btn = $('#gf_save');
      var body = { name: $('#gf_name').value, email: $('#gf_email').value, amount: $('#gf_amount').value.replace(/[,\s₦]/g, ''), campaign: $('#gf_campaign').value,
        bank_ref: $('#gf_ref').value, paid_on: $('#gf_paid').value, frequency: $('#gf_freq').value, listed: $('#gf_listed').checked, note: $('#gf_note').value };
      err.hidden = true; btn.disabled = true;
      post('gifts_submit', body).then(function (r) {
        var x = r.data || {};
        if (!x.ok) { err.textContent = x.error || 'Not recorded.'; err.hidden = false; return; }
        ['#gf_name', '#gf_email', '#gf_amount', '#gf_ref', '#gf_note'].forEach(function (k) { $(k).value = ''; }); $('#gf_listed').checked = false;
        toast('Recorded. Another admin verifies it against the statement.');
        $('#giftsStatus').value = 'pending'; loadGifts();
      }).catch(function () { err.textContent = 'The Studio could not be reached. Nothing was recorded; try again.'; err.hidden = false; })
        .finally(function () { btn.disabled = false; });
    });
    $('#giftsList').addEventListener('click', function (e) {
      if (e.target.closest('#giftsRetry')) { loadGifts(); return; }
      var b = e.target.closest('[data-gift]'); if (!b) return;
      var d = b.getAttribute('data-gift'), id = +b.getAttribute('data-id'), note = '';
      var first = d === 'verify' ? ask('Have you seen this money on the bank statement?', 'Verify gift', 'Verifying counts it and emails the donor a receipt.')
                : d === 'withdraw' ? ask('Withdraw your entry?', 'Withdraw entry', 'Nothing was counted.') : Promise.resolve(true);
      first.then(function (ok) {
        if (!ok) return;
        if (d === 'reject') { note = prompt('Why is it rejected? (kept on the record)'); if (!note) return; }
        b.disabled = true;
        post('gifts_decide', { id: id, do: d, note: note }).then(function (r) {
          var x = r.data || {};
          toast(x.ok ? (d === 'verify' ? (x.already ? 'Verified — it was already counted, so no second receipt.' : 'Verified and counted' + (x.receipted ? '; the receipt is on its way.' : '; the receipt could not be sent — check the mail settings.')) : d === 'reject' ? 'Rejected.' : 'Withdrawn.') : (x.error || 'Refused.'), !!x.ok);
          loadGifts();
        }).catch(function () { toast('The Studio could not be reached. Nothing changed.', false); })
          .finally(function () { b.disabled = false; });
      });
    });
    $('#bdayPayStatus').addEventListener('change', loadBdayPay);
    $('#bdayWishStatus').addEventListener('change', loadBdayWish);
    $('#profRevStatus').addEventListener('change', loadProfRev);
    $('#profRevList').addEventListener('click', function (e) {
      var b = e.target.closest('[data-profrev]'); if (!b) return;
      var d = b.getAttribute('data-profrev'), note = '';
      if (d === 'decline') { note = prompt('Why is it declined? The member is shown this.'); if (!note) return; }
      b.disabled = true;
      post('profile_review_decide', { id: +b.getAttribute('data-id'), do: d, note: note }).then(function (r) {
        var x = r.data || {};
        toast(x.ok ? (d === 'apply' ? 'Saved to their profile.' : 'Declined. The member is told why.') : (x.error || 'Refused.'), !!x.ok);
        loadProfRev();
      }).finally(function () { b.disabled = false; });
    });
    $('#bdayWishList').addEventListener('click', function (e) {
      var b = e.target.closest('[data-bdaywish]'); if (!b) return;
      var d = b.getAttribute('data-bdaywish');
      b.disabled = true;
      post('bday_wish_decide', { id: +b.getAttribute('data-id'), do: d }).then(function (r) {
        var x = r.data || {};
        toast(x.ok ? (d === 'release' ? 'Passed on. The member sees it now.' : 'Declined. The member never sees it.') : (x.error || 'Refused.'), !!x.ok);
        loadBdayWish();
      }).finally(function () { b.disabled = false; });
    });
    $('#bdayPayList').addEventListener('click', function (e) {
      var b = e.target.closest('[data-bdaypay]'); if (!b) return;
      var d = b.getAttribute('data-bdaypay'), note = '';
      if (d === 'reject') { note = prompt('Why is it not paid? The member is shown this (e.g. "The account name does not match").'); if (!note) return; }
      if (d === 'paid') { note = prompt('The bank transfer reference, once you have sent the money:'); if (!note) return; }
      b.disabled = true;
      post('bday_payout_decide', { id: +b.getAttribute('data-id'), do: d, note: note }).then(function (r) {
        var x = r.data || {};
        toast(x.ok ? (d === 'approve' ? 'Approved. Someone else records the transfer.' : d === 'paid' ? 'Recorded as paid. The member is told.' : 'Rejected. The money is back in their wallet.') : (x.error || 'Refused.'));
        loadBdayPay();
      }).finally(function () { b.disabled = false; });
    });
    $('#offList').addEventListener('click', function (e) {
      if (e.target.closest('#offRetry')) { loadOffline(); return; }
      var b = e.target.closest('[data-off]'); if (!b) return;
      var d = b.getAttribute('data-off'), id = +b.getAttribute('data-id'), note = '';
      if (d === 'reject') { note = prompt('Why is it rejected? The payer is shown this.'); if (!note) return; }
      if (d === 'override') { note = prompt('Approve against the check — why? This is recorded on the payment for good. (at least a sentence)'); if (!note) return; }
      if (d === 'confirm') { note = prompt('Where did you see the money arrive? e.g. "GTB statement, 9 Nov, ₦12,000 from A. Okafor". Kept on the payment.'); if (!note) return; }
      b.disabled = true;
      post('offline_decide', { id: id, do: d, note: note }).then(function (r) {
        var x = r.data || {};
        toast(x.ok ? (x.status === 'verified' ? 'Credited.' : x.status === 'checked' ? 'Receipt checked — confirm the money arrived to credit it.' : x.status === 'held' ? 'Still held: ' + (x.reasons || []).join(' ') : 'Done.') : (x.error || 'Refused.'));
        loadOffline();
      }).finally(function () { b.disabled = false; });
    });
    $('#msLifetime').addEventListener('click', function () {
      var why = prompt('Why do these dues never expire? (recorded on their history)'); if (!why) return;
      msChange({ do: 'lifetime', note: why });
    });
    $('#msEnd').addEventListener('click', function () {
      var why = prompt('Why are these dues ending? Money already paid is not refunded by this.'); if (!why) return;
      msChange({ do: 'cancel', note: why });
    });
    $('#msReinstate').addEventListener('click', function () { ask('Undo the ending?', 'Reinstate membership', 'Their membership runs to the date it would have.').then(function (ok) { if (ok) msChange({ do: 'reinstate' }); }); });
    $('#memPager').addEventListener('click', function (e) { var b = e.target.closest('[data-pg]'); if (!b) return; memPage = +b.getAttribute('data-pg'); loadMemRoster(); });
    $('#memQuality').addEventListener('click', function (e) {
      var a = e.target.closest('[data-missing]'); if (!a) return; e.preventDefault();
      if (a.getAttribute('data-missing') === 'duplicates') { memTab('dups'); return; }
      $('#memMissing').value = a.getAttribute('data-missing'); memPage = 1; memTab('roster');
    });
    document.addEventListener('click', function (e) { var b = e.target.closest('.mem-open'); if (b) openMember(b.getAttribute('data-id')); });

    $('#memNewBtn').addEventListener('click', function () {
      var c = $('#memCreate'); c.hidden = !c.hidden; if (c.hidden) return;
      memFill('#mc_role', memRoles, 'member'); memFill('#mc_level', memLevels, 'O', function (x) { return 'Level ' + x; });
      memErrors('#mc_errors', null); $('#mc_name').focus();
    });
    $('#memCreateCancel').addEventListener('click', function () { $('#memCreate').hidden = true; });
    $('#memCreateSave').addEventListener('click', function () {
      var p = { name: $('#mc_name').value.trim(), email: $('#mc_email').value.trim(), phone: $('#mc_phone').value.trim(), centre: $('#mc_centre').value.trim(),
                role: $('#mc_role').value, level: $('#mc_level').value, birthday: $('#mc_bday').value.trim(), joined_on: $('#mc_joined').value };
      var btn = this; btn.disabled = true;
      post('roster_create', p).then(function (r) {
        var d = r.data || {};
        if (!d.ok) { memErrors('#mc_errors', d); return; }
        toast(d.linked ? d.name + ' already had an account with that email — linked to it' + (d.filled && d.filled.length ? ', and filled in ' + d.filled.join(', ') : '') + '.'
                       : 'Member created, with gate card ' + d.card + '.');
        ['name', 'email', 'phone', 'centre', 'bday', 'joined'].forEach(function (k) { $('#mc_' + k).value = ''; });
        $('#memCreate').hidden = true; loadMembers();
      }).catch(function () { toast('Network error.'); }).finally(function () { btn.disabled = false; });
    });

    $('#memIntakeList').addEventListener('click', function (e) {
      var c = e.target.closest('.mem-intake-consent');
      if (c) {
        var cr = c.closest('[data-ngg]'); c.disabled = true;
        post('ngv_intake_consent', { ngg_member_id: cr.getAttribute('data-ngg'), guardian: cr.querySelector('input').value.trim(), method: cr.querySelector('select').value }).then(function (r) {
          var d = r.data || {};
          if (d.ok && d.status !== 'needs_consent') { toast(d.status === 'needs_email' ? 'Consent recorded. They still need an email.' : 'Consent recorded and NGV account ready.'); loadMemDash(); }
          else toast(d.error || 'The consent could not be recorded.');
        }).finally(function () { c.disabled = false; });
        return;
      }
      var b = e.target.closest('.mem-intake-go'); if (!b) return;
      var row = b.closest('[data-ngg]'); b.disabled = true;
      post('ngv_intake_email', { ngg_member_id: row.getAttribute('data-ngg'), email: row.querySelector('input').value.trim() }).then(function (r) {
        var d = r.data || {};
        if (d.ok && d.status !== 'needs_email') { toast('NGV account ' + (d.status === 'linked' ? 'linked' : 'created') + '.'); loadMemDash(); }
        else toast(d.error || 'That email could not be used.');
      }).finally(function () { b.disabled = false; });
    });
    $('#memCardsBtn').addEventListener('click', function () {
      var btn = this;
      ask('Give every active member with no card a secure card for the CACENTRE gate?', 'Issue missing cards', 'Nobody’s existing card is replaced.').then(function (ok) {
        if (!ok) return;
        var total = 0; btn.disabled = true;
        (function step(i) {
          post('cards_backfill', {}).then(function (r) {
            var d = r.data || {}; total += d.issued || 0;
            if (d.remaining > 0 && d.issued > 0 && i < 20) return step(i + 1);
            toast(total + ' card' + (total === 1 ? '' : 's') + ' issued.'); btn.disabled = false; loadMembers();
          }).catch(function () { toast('Network error.'); btn.disabled = false; });
        })(0);
      });
    });

    $('#mdClose').addEventListener('click', closeMember);
    $('#memDrawer').addEventListener('click', function (e) { if (e.target === this) closeMember(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !$('#memDrawer').hidden) closeMember(); });
    $('#memChips').addEventListener('click', function (e) {
      var b = e.target.closest('[data-clear]'); if (!b) return;
      var w = b.getAttribute('data-clear');
      (w === '*' ? MEM_FILTERS.map(function (f) { return f[0]; }) : [w]).forEach(function (x) { if ($(x)) $(x).value = ''; });
      memPage = 1; memSel = {}; loadMemRoster();
    });
    $('#memBulkExport').addEventListener('click', function () { this.href = API + '?action=roster_export&' + memFilterQs() + '&ids=' + memSelIds().join(','); });
    $('#memBulkMsg').addEventListener('click', function () { var f = $('#memMsgForm'); f.hidden = !f.hidden; this.setAttribute('aria-expanded', String(!f.hidden)); if (!f.hidden) $('#msgTitle').focus(); });
    $('#msgCancel').addEventListener('click', function () { $('#memMsgForm').hidden = true; $('#memBulkMsg').setAttribute('aria-expanded', 'false'); });
    $('#memMsgForm').addEventListener('submit', function (e) {
      e.preventDefault();
      var ids = memSelIds(), n = ids.length;
      if (!n) { toast('Choose who it goes to.'); return; }
      ask('Send "' + $('#msgTitle').value.trim() + '" to ' + n + ' member' + (n === 1 ? '' : 's') + ($('#msgEmail').checked ? ', by email too' : '') + '?',
          'Send to ' + n + ' member' + (n === 1 ? '' : 's')).then(function (ok) {
        if (!ok) return;
        var b = $('#msgSend'); b.disabled = true;
        post('member_message', { ids: ids, title: $('#msgTitle').value.trim(), body: $('#msgBody').value.trim(), email: $('#msgEmail').checked }).then(function (r) {
          var d = r.data || {};
          if (!d.ok) { toast(d.error || 'Not sent.', false); return; }
          toast('Sent to ' + d.sent + (d.skipped ? ' · ' + d.skipped + ' suspended skipped' : '') + (d.emailed ? ' · emailed' : '') + '.');
          $('#memMsgForm').hidden = true; $('#msgTitle').value = ''; $('#msgBody').value = ''; $('#msgEmail').checked = false;
        }).catch(function () { toast('Network error.', false); }).finally(function () { b.disabled = false; });
      });
    });
    $('#mdNoteForm').addEventListener('submit', function (e) {
      e.preventDefault();
      var body = $('#mdNoteBody').value.trim(); if (!body) { $('#mdNoteBody').focus(); return; }
      post('member_note_add', { id: memOpen, body: body }).then(function (r) {
        var d = r.data || {}; if (!d.ok) { toast(d.error || 'Not saved.'); return; }
        $('#mdNoteBody').value = ''; memNotesDraw(d.notes || [], $('#mdNotes').getAttribute('data-me') || '');
      });
    });
    $('#mdNotes').addEventListener('click', function (e) {
      var b = e.target.closest('[data-note-del]'); if (!b) return;
      post('member_note_delete', { note_id: +b.getAttribute('data-note-del') }).then(function (r) {
        var d = r.data || {}; if (!d.ok) { toast(d.error || 'Could not.'); return; }
        memNotesDraw(d.notes || [], $('#mdNotes').getAttribute('data-me') || '');
      });
    });

    /* Work roles: the chips give and take away; the list is kept under Roles. */
    $('#md_role_chips').addEventListener('click', function (e) {
      var b = e.target.closest('.mem-role-chip'); if (!b) return;
      var name = b.getAttribute('data-role'), have = rolesOf($('#md_work_roles').value);
      var i = have.map(function (x) { return x.toLowerCase(); }).indexOf(name.toLowerCase());
      if (i >= 0) have.splice(i, 1); else if (have.length < 8) have.push(name); else { toast('Eight roles is the most a member can hold.'); return; }
      $('#md_work_roles').value = have.join(', ');
      roleChips();
    });
    var chipT = 0;
    $('#md_work_roles').addEventListener('input', function () { clearTimeout(chipT); chipT = setTimeout(roleChips, 300); });
    function roleSaid(t, bad) { var m = $('#roleMsg'); if (m) { m.textContent = t || ''; m.classList.toggle('is-bad', !!bad); } }
    $('#roleNew').addEventListener('submit', function (e) {
      e.preventDefault();
      post('role_save', { id: 0, name: $('#roleNewName').value.trim(), description: $('#roleNewDesc').value.trim() }).then(function (r) {
        var d = r.data || {};
        if (!d.ok) { roleSaid(d.error || 'Could not add it.', true); return; }
        roleSaid('Added.'); $('#roleNewName').value = ''; $('#roleNewDesc').value = ''; loadMemRoles();
      });
    });
    $('#memRolesList').addEventListener('submit', function (e) {
      var f = e.target.closest('.mem-role-row'); if (!f) return;
      e.preventDefault();
      post('role_save', { id: +f.getAttribute('data-id'), name: f.elements.name.value.trim(), description: f.elements.description.value.trim() }).then(function (r) {
        var d = r.data || {};
        if (!d.ok) { roleSaid(d.error || 'Could not save it.', true); return; }
        roleSaid(d.renamed ? 'Saved — renamed on ' + d.renamed + ' member' + (d.renamed === 1 ? '' : 's') + '.' : 'Saved.'); loadMemRoles();
      });
    });
    $('#memRolesList').addEventListener('click', function (e) {
      var del = e.target.closest('[data-role-del]'), see = e.target.closest('[data-role-members]');
      if (del) {
        var n = +del.getAttribute('data-n');
        ask('Remove the role ' + del.getAttribute('data-name') + '?', 'Remove role', n ? 'It is taken off the ' + n + ' member' + (n === 1 ? '' : 's') + ' who hold it.' : '').then(function (ok) {
          if (ok) post('role_delete', { id: +del.getAttribute('data-role-del') }).then(function (r) { var d = r.data || {}; roleSaid(d.ok ? 'Removed.' : (d.error || 'Could not remove it.'), !d.ok); loadMemRoles(); });
        });
      } else if (see) {
        /* Who holds it: the roster, filtered to the role. */
        rolesGet().then(function () { $('#memWorkRole').value = see.getAttribute('data-role-members'); memPage = 1; memSel = {}; memTab('roster'); });
      }
    });
    $('#memVerifyList').addEventListener('submit', function (e) {
      var f = e.target.closest('.mem-verify-row'); if (!f) return;
      e.preventDefault();
      var basis = f.elements.basis.value.trim();
      if (!basis) { mvSaid('Say what the verification rests on — that is the whole change.', true); f.elements.basis.focus(); return; }
      post('member_verify', { id: +f.getAttribute('data-id'), basis: basis }).then(function (r) {
        var d = r.data || {};
        mvSaid(d.ok ? 'Verified.' : (d.error || 'Could not.'), !d.ok);
        if (d.ok) { loadMemVerify(); loadMemRoster(); }
      });
    });
    $('#memVerifyList').addEventListener('click', function (e) {
      var b = e.target.closest('[data-mv-decline]'); if (!b) return;
      var why = prompt('Record that ' + b.getAttribute('data-name') + ' is NOT a member.\n\nThis beats their access level and their email address. Why?');
      if (why === null || !why.trim()) return;
      post('member_decline', { id: +b.getAttribute('data-mv-decline'), reason: why.trim() }).then(function (r) {
        var d = r.data || {};
        mvSaid(d.ok ? 'Recorded as not a member.' : (d.error || 'Could not.'), !d.ok);
        if (d.ok) { loadMemVerify(); loadMemRoster(); }
      });
    });

    $('#apprStatus').addEventListener('change', loadApprovals);
    $('#mreqList').addEventListener('click', function (e) {
      if (e.target.closest('[data-mreq-retry]')) { loadMemberRequests(); return; }
      var b = e.target.closest('[data-mreq-do]'); if (!b) return;
      var row = b.closest('[data-mreq]'), id = +row.getAttribute('data-mreq'), what = b.getAttribute('data-mreq-do');
      var reason = '';
      if (what === 'reject') { reason = prompt('Why not? The member sees this.'); if (reason === null) return; if (!reason.trim()) { toast('Say why — the member sees it.'); return; } }
      (what === 'reject' ? Promise.resolve(true) : ask('Approve this request?', 'Approve request', row.querySelector('.appr-sum').textContent)).then(function (ok) {
        if (!ok) return;
        b.disabled = true;
        post('member_request_decide', { id: id, decision: what, reason: reason }).then(function (r) {
          var d = r.data || {};
          toast(d.ok ? (d.status === 'approved' ? 'Approved' + (d.outcome ? ' — ' + d.outcome : '') + '. The member is told.' : 'Not approved. The member is told why.') : (d.error || 'That did not go through.'), !!d.ok);
          loadMemberRequests(); approvalsBadge(); if (d.ok) loadMemRoster();
        });
      });
    });
    $('#pickList').addEventListener('click', function (e) {
      if (e.target.closest('[data-pick-retry]')) { loadPicks(); return; }
      var b = e.target.closest('[data-pick-do]'); if (!b) return;
      var row = b.closest('[data-pick-id]'), yes = b.getAttribute('data-pick-do') === 'yes', reason = '';
      if (!yes) { reason = prompt('Why not? The member sees this.'); if (reason === null) return; if (reason.trim().length < 5) { toast('Say why in a few words. The member sees it.'); return; } }
      var t = row.querySelector('[data-pick-type]');
      b.disabled = true;
      post('member_pick_decide', { kind: row.getAttribute('data-pick-kind'), id: +row.getAttribute('data-pick-id'), yes: yes, reason: reason, type: t ? t.value : 'general' }).then(function (r) {
        var d = r.data || {};
        toast(d.ok ? (yes ? 'Done. The member is told.' : 'Declined. The member is told why.') : (d.error || 'That did not go through.'), !!d.ok);
        loadPicks();
      });
    });
    $('#apprList').addEventListener('click', function (e) {
      if (e.target.closest('[data-appr-retry]')) { loadApprovals(); return; }
      var b = e.target.closest('[data-appr]'); if (!b) return;
      var id = +b.closest('.appr-row').getAttribute('data-id'), what = b.getAttribute('data-appr');
      var sum = b.closest('.appr-row').querySelector('.appr-sum').textContent;
      if (what === 'withdraw') {
        ask('Withdraw this request?', 'Withdraw request', 'Nothing will happen.').then(function (ok) {
          if (ok) post('approval_withdraw', { id: id }).then(function (r) { var d = r.data || {}; toast(d.ok ? 'Withdrawn.' : (d.error || 'That did not go through.'), !!d.ok); loadApprovals(); });
        });
        return;
      }
      var reason = '';
      if (what === 'reject') { reason = prompt('Why not? The person who asked is told.'); if (reason === null) return; if (!reason.trim()) { toast('Say why, so they know.'); return; } }
      (what === 'reject' ? Promise.resolve(true) : ask('Approve and run it now?', 'Approve and run', sum)).then(function (ok) {
        if (!ok) return;
        b.disabled = true;
        post('approval_decide', { id: id, decision: what, reason: reason }).then(function (r) {
          var d = r.data || {};
          toast(d.ok ? (d.status === 'approved' ? 'Approved and done — ' + d.outcome : d.status === 'failed' ? 'Approved, but it could not run: ' + d.outcome : 'Not approved. They are told why.') : (d.error || 'That did not go through.'), d.ok && d.status !== 'failed');
          loadApprovals(); if (d.ok && d.status === 'approved') loadMemRoster();
        });
      });
    });

    $('#centreNew').addEventListener('submit', function (e) {
      e.preventDefault();
      post('centre_save', { id: 0, name: $('#centreNewName').value.trim(), code: $('#centreNewCode').value.trim() }).then(function (r) {
        var d = r.data || {};
        if (!d.ok) { centreSaid(d.error || 'Could not add it.', true); return; }
        centreSaid('Added ' + d.centre.name + ' (' + d.centre.code + ').'); $('#centreNewName').value = ''; $('#centreNewCode').value = '';
        loadMemCentres(); memCentresFill();
      });
    });
    $('#memCentresList').addEventListener('submit', function (e) {
      var f = e.target.closest('.mem-centre-row'); if (!f) return;
      e.preventDefault();
      post('centre_save', { id: +f.getAttribute('data-id'), name: f.elements.name.value.trim(), code: f.elements.code.value.trim() }).then(function (r) {
        var d = r.data || {};
        if (!d.ok) { centreSaid(d.error || 'Could not save it.', true); return; }
        centreSaid(d.moved ? 'Saved — ' + d.moved + ' member' + (d.moved === 1 ? '' : 's') + ' moved with the new name.' : 'Saved.');
        loadMemCentres(); memCentresFill();
      });
    });
    $('#memCentresList').addEventListener('click', function (e) {
      var st = e.target.closest('[data-centre-status]'), del = e.target.closest('[data-centre-del]'), see = e.target.closest('[data-centre-members]');
      if (e.target.closest('[data-centre-retry]')) { loadMemCentres(); return; }
      var id = +((e.target.closest('.mem-centre-row') || { getAttribute: function () { return 0; } }).getAttribute('data-id'));
      if (st) {
        var to = st.getAttribute('data-centre-status');
        (to === 'retired' ? ask('Retire ' + st.getAttribute('data-name') + '?', 'Retire centre', 'Its members keep it; nobody new can be put there.') : Promise.resolve(true)).then(function (ok) {
          if (ok) post('centre_status', { id: id, status: to }).then(function (r) { var d = r.data || {}; centreSaid(d.ok ? (to === 'retired' ? 'Retired.' : 'Reopened.') : (d.error || 'That did not go through.'), !d.ok); loadMemCentres(); memCentresFill(); });
        });
      } else if (del) {
        ask('Delete ' + del.getAttribute('data-name') + '?', 'Delete centre', 'A centre with members is refused — retire it instead.').then(function (ok) {
          if (ok) post('centre_delete', { id: id }).then(function (r) { var d = r.data || {}; centreSaid(d.ok ? 'Deleted.' : (d.error || 'That did not go through.'), !d.ok); loadMemCentres(); memCentresFill(); });
        });
      } else if (see) {
        memCentresFill().then(function () { $('#memCentre').value = see.getAttribute('data-centre-members'); memPage = 1; memSel = {}; memTab('roster'); });
      }
    });

    $('#mdSave').addEventListener('click', function () {
      var p = { id: memOpen, name: $('#md_name').value.trim(), email: $('#md_email').value.trim(), phone: $('#md_phone').value.trim(), centre: $('#md_centre').value.trim(),
                role: $('#md_role').value, level: $('#md_level').value, birthday: $('#md_bday').value.trim(), joined_on: $('#md_joined').value, notes: $('#md_notes').value,
                work_roles: $('#md_work_roles').value.trim(), about: $('#md_about').value.trim() };
      /* The title printed on the card is saved by the same button: people type it
         and press Save. Both answers are reported; the drawer stays open on a refusal. */
      var card = window.AvCardPhoto && window.AvCardPhoto.saveTitleIfChanged ? window.AvCardPhoto.saveTitleIfChanged() : Promise.resolve(null);
      Promise.all([post('roster_update', p), card]).then(function (x) {
        var d = x[0].data || {}, c = x[1];
        if (!d.ok) { memErrors('#md_errors', d); return; }
        if (c && !c.ok) { toast(c.error || 'The card title was not saved.'); return; }
        var changed = (d.changed || []).slice(); if (c && c.ok) changed.push('card title');
        toast(changed.length ? 'Saved: ' + changed.join(', ') + '.' : 'Nothing changed.'); closeMember(); loadMembers();
      });
    });
    $('#mdSuspend').addEventListener('click', function () {
      var to = this.getAttribute('data-to');
      /* The reason goes to the committee's case and to whoever approves it. */
      (to === 'suspended'
        ? StaffUi.reason('Suspend this member?', { go: 'Suspend member', body: 'They are signed out, and their gate pass and card stop at the door.', label: 'Why? The committee reads this.' })
        : StaffUi.reason('Lift this suspension?', { go: 'Reactivate member', body: 'They can sign in and pass the gate again.', label: 'Why? The committee reads this.' })).then(function (why) {
        if (why === null) return;
        post('roster_update', { id: memOpen, status: to, reason: why }).then(function (r) {
          var d = r.data || {};
          /* An admin's suspension waits for a second person (lib/Approvals.php). */
          if (d.code === 'approval_pending') { toast(d.error); closeMember(); approvalsBadge(); return; }
          if (d.ok) { toast(to === 'suspended' ? 'Member suspended.' : 'Member reactivated.'); closeMember(); loadMembers(); } else toast(d.error || 'Refused.', false);
        });
      });
    });
    function reissue(voidPrinted) {
      (voidPrinted ? ask('Retire the old printed card and issue a new secure one?', 'Retire and reissue card', 'Both old cards stop at the gate now.')
                   : ask('Issue a new secure card?', 'Issue new card', 'The current one stops at the gate now.')).then(function (ok) {
        if (!ok) return;
        post('card_reissue', { id: memOpen, void_printed: voidPrinted }).then(function (r) {
          var d = r.data || {}; if (!d.ok) { toast(d.error || 'Could not issue.', false); return; }
          $('#mdCards').innerHTML = memCardsHTML(d.cards); $('#mdRetire').hidden = true; $('#mdPrint').hidden = false; toast('New card ' + d.code + '.');
        });
      });
    }
    $('#mdReissue').addEventListener('click', function () { reissue(false); });
    $('#mdRetire').addEventListener('click', function () { reissue(true); });

    $('#miIdFormat').addEventListener('change', function () {
      var add = this.value === '__add'; $('#miNewIdFormat').hidden = !add; miReset();
      if (add) { $('#ifErrors').hidden = true; $('#ifExample').focus(); }
    });
    $('#ifCancel').addEventListener('click', function () { $('#miNewIdFormat').hidden = true; $('#miIdFormat').value = ''; });
    $('#ifSave').addEventListener('click', function () {
      var b = this; b.disabled = true;
      post('id_format_save', { example: $('#ifExample').value.trim(), label: $('#ifLabel').value.trim(), mask: $('#ifMask').value.trim() }).then(function (r) {
        var d = r.data || {};
        if (!d.ok) { memErrors('#ifErrors', d); return; }
        $('#miNewIdFormat').hidden = true; toast('ID format saved: ' + d.format.mask + '.');
        loadMemFormats(d.format.id);
      }).catch(function () { toast('Network error.'); }).finally(function () { b.disabled = false; });
    });
    $('#miFile').addEventListener('change', function () {
      var f = this.files && this.files[0]; this.value = ''; if (!f) return;
      f.text().then(function (t) { miText = t; miName = f.name; $('#miFileName').textContent = f.name; $('#miCheck').disabled = false; miReset(); });
    });
    $('#miCheck').addEventListener('click', function () { miRun(false); });
    $('#miApply').addEventListener('click', function () { ask('Write these members?', 'Write members', 'This is what the check above described.').then(function (ok) { if (ok) miRun(true); }); });
    $('#miOverwrite').addEventListener('change', miReset);
    $('#miFormat').addEventListener('change', function () {
      miReset(); $('#miTryRes').textContent = '';
      if (this.value === '__add') { $('#miNewFormat').hidden = false; this.value = ''; $('#mfExample').focus(); }
      $('#miTry').hidden = !this.value;
    });
    var mfDerived = null;
    $('#mfCancel').addEventListener('click', function () { $('#miNewFormat').hidden = true; mfDerived = null; $('#mfSave').hidden = true; $('#mfDerived').textContent = ''; });
    $('#mfDerive').addEventListener('click', function () {
      api('card_formats&example=' + encodeURIComponent($('#mfExample').value) + '&number=' + encodeURIComponent($('#mfNumber').value)).then(function (r) {
        var d = (r.data && r.data.derived) || {};
        if (!d.ok) { $('#mfDerived').textContent = d.error || 'That did not describe a card.'; $('#mfSave').hidden = true; return; }
        mfDerived = d; $('#mfDerived').textContent = 'Reads ' + d.template + ' where the number looks like ' + d.mask + ' (9 is a digit).'; $('#mfSave').hidden = false;
      });
    });
    $('#mfSave').addEventListener('click', function () {
      var label = $('#mfLabel').value.trim() || 'Printed cards';
      var id = label.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 30) || 'printed';
      post('card_format_save', { id: id, label: label, template: mfDerived.template, mask: mfDerived.mask, example: $('#mfExample').value.trim() }).then(function (r) {
        var d = r.data || {}; if (!d.ok) { $('#mfDerived').textContent = d.error || 'Not saved.'; return; }
        $('#miNewFormat').hidden = true; loadMemFormats(); setTimeout(function () { $('#miFormat').value = d.format.id; $('#miTry').hidden = false; }, 300);
        toast('Card format saved. The gate picks it up within a quarter of an hour.');
      });
    });
    $('#miTryBtn').addEventListener('click', function () {
      var f = memFormats.filter(function (x) { return x.id === $('#miFormat').value; })[0]; if (!f) return;
      api('card_formats&template=' + encodeURIComponent(f.template) + '&mask=' + encodeURIComponent(f.mask) + '&sample=' + encodeURIComponent($('#miTryText').value)).then(function (r) {
        var t = (r.data && r.data.test) || {};
        $('#miTryRes').textContent = t.ok ? (t.decodes ? 'Reads as ' + t.decodes + '.' : 'That card does not read under this format.') : (t.error || '');
      });
    });
  }

  /* ── Consoles opened inside the Studio ── */
  var pendingFrameKey = '';
  function takeFrameKey() { var k = pendingFrameKey; pendingFrameKey = ''; return k; }
  function frameKeyFor(id, path) {
    var hit = (FRAMES[id] || []).filter(function (f) { return f.url.split('?')[0] === path; })[0];
    return hit ? hit.key : '';
  }
  function loadFrame(id, key) {
    var pages = FRAMES[id] || []; if (!pages.length) return;
    var page = pages.filter(function (f) { return f.key === key; })[0] || pages[0];
    var frame = document.querySelector('iframe[data-frame-for="' + id + '"]');
    var here = '';
    try { here = frame.contentWindow && frame.contentWindow.location.pathname; } catch (e) { here = ''; }
    if (!frame.getAttribute('src') || here.split('?')[0] !== page.url.split('?')[0]) frame.setAttribute('src', page.url);
    markFrameTab(id, page.key);
    if (!routing) setHash(id, pages.length > 1 ? page.key : '', true);
  }
  function markFrameTab(id, key) {
    document.querySelectorAll('[data-frame-tab="' + id + '"]').forEach(function (b) {
      var on = b.getAttribute('data-frame-key') === key; b.classList.toggle('active', on); b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    var own = document.querySelector('[data-frame-own="' + id + '"]');
    var page = (FRAMES[id] || []).filter(function (f) { return f.key === key; })[0];
    if (own && page) own.setAttribute('href', page.url);
  }
  function setFold(box, open) {
    box.hidden = !open;
    var btn = document.querySelector('[aria-controls="' + box.id + '"]'); if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    try { localStorage.setItem('av.studio.fold.' + box.id, open ? '1' : '0'); } catch (e) {}
  }

  /* ── The screen in the address: #gifts, #members/offline ── */
  var routing = false;
  var MEM_PANES = ['dash', 'roster', 'roles', 'verify', 'centres', 'approvals', 'import', 'volunteers', 'dups', 'dues', 'offline', 'bdaypay', 'bdaywish'];
  function setHash(id, sub, replace) {
    var want = '#' + id + (sub ? '/' + sub : '');
    if (location.hash === want) return;
    try { if (replace || !location.hash) history.replaceState(null, '', want); else history.pushState(null, '', want); } catch (e) { /* a sandboxed frame: the screen still opens */ }
  }
  function readHash() {
    var m = /^#([a-z]+)(?:\/([a-z]+))?$/.exec(location.hash || '');
    if (!m) return null;
    var id = (SECTIONS.aliases || {})[m[1]] || m[1];
    /* A section, by the registry, not by a sidebar tab: a section that is part
       of another (NextGen Vanguard, in Members) has no tab of its own. */
    if (!(SECTIONS.sections || []).some(function (x) { return x.id === id; })) return null;
    var sub = '';
    if (id === 'members' && MEM_PANES.indexOf(m[2]) >= 0) sub = m[2];
    if (FRAMES[id] && FRAMES[id].some(function (f) { return f.key === m[2]; })) sub = m[2];
    if (id === 'attendance' && (m[2] === 'day' || m[2] === 'settings')) sub = m[2];
    if (id === 'donations' && (m[2] === 'gifts' || m[2] === 'donors')) sub = m[2];
    return { id: id, sub: sub };
  }
  function openFromHash() {
    var h = readHash(); if (!h || !roleAllows(h.id)) return false;
    routing = true;
    try { if (FRAMES[h.id]) pendingFrameKey = h.sub; activateTab(h.id); if (h.sub && h.id === 'members') memTab(h.sub); if (h.sub && h.id === 'attendance') attTab(h.sub); if (h.sub && h.id === 'donations') donTab(h.sub); } finally { routing = false; }
    return true;
  }
  window.addEventListener('popstate', function () { if (!views.login.hidden || !views.mfa.hidden) return; openFromHash(); });

  /* ── The one search (Ctrl+K): screens, member-desk panes, other consoles ── */
  var MEM_LABEL = { roster: 'Roster', roles: 'Roles', verify: 'To verify', centres: 'Centres', approvals: 'Approvals and member requests', import: 'Import',
    volunteers: 'Volunteers', dups: 'Duplicates', dues: 'Dues', offline: 'Offline payments' };
  var findSel = 0, findHits = [], findTrigger = null;
  function findItems() {
    var out = [];
    (SECTIONS.sections || []).forEach(function (s) { if (roleAllows(s.id)) out.push({ kind: 'screen', id: s.id, label: s.label, where: s.group || 'Studio', words: s.group }); });
    Object.keys(FRAMES).forEach(function (id) {
      if (!roleAllows(id) || FRAMES[id].length < 2) return;
      var sec = (SECTIONS.sections || []).filter(function (x) { return x.id === id; })[0] || { label: id };
      FRAMES[id].forEach(function (f) { out.push({ kind: 'frame', id: id, sub: f.key, label: f.label, where: sec.label, words: '' }); });
    });
    if (roleAllows('members')) Object.keys(MEM_LABEL).forEach(function (k) { out.push({ kind: 'pane', id: 'members', sub: k, label: MEM_LABEL[k], where: 'Members', words: 'member desk' }); });
    var rank = viewRank();
    (SECTIONS.consoles || []).forEach(function (c) { if (rank >= (ROLE_RANK[c.min] || 99)) out.push({ kind: 'console', url: c.url, label: c.label, where: 'Opens its own page', words: c.words || '' }); });
    return out;
  }
  function findRender() {
    var q = $('#findInput').value.trim().toLowerCase(), terms = q.split(/\s+/).filter(Boolean);
    findHits = findItems().filter(function (it) { var hay = (it.label + ' ' + it.where + ' ' + it.words).toLowerCase(); return terms.every(function (t) { return hay.indexOf(t) >= 0; }); });
    findSel = Math.min(findSel, Math.max(0, findHits.length - 1));
    var list = $('#findList');
    list.innerHTML = findHits.length ? findHits.map(function (it, i) {
      return '<li role="option" id="findOpt' + i + '" data-find="' + i + '" aria-selected="' + (i === findSel) + '"><span>' + escapeHtml(it.label) + '</span><span class="find-where">' + escapeHtml(it.where) + '</span></li>';
    }).join('') : '<li class="find-none" role="option" aria-disabled="true">Nothing matches “' + escapeHtml(q) + '”.</li>';
    $('#findInput').setAttribute('aria-activedescendant', findHits.length ? 'findOpt' + findSel : '');
    $('#findCount').textContent = findHits.length + ' match' + (findHits.length === 1 ? '' : 'es');
    var on = list.querySelector('[aria-selected="true"]'); if (on && on.scrollIntoView) on.scrollIntoView({ block: 'nearest' });
  }
  function findOpen() {
    if (!views.login.hidden || !views.mfa.hidden) return;
    findTrigger = document.activeElement;
    $('#findBox').hidden = false; $('#findInput').value = ''; findSel = 0; findRender(); $('#findInput').focus();
  }
  function findClose(restore) {
    $('#findBox').hidden = true;
    if (restore && findTrigger && findTrigger.focus) findTrigger.focus();
  }
  function findGo(i) {
    var it = findHits[i]; if (!it) return;
    findClose(false);
    if (it.kind === 'console') { location.href = it.url; return; }
    if (it.kind === 'frame') pendingFrameKey = it.sub;
    activateTab(it.id); if (it.sub && it.kind === 'pane') memTab(it.sub);
    var t = document.querySelector('.tab[data-tab="' + it.id + '"]'); if (t) t.focus();
  }

  function boot() {
    applyRoleVisibility();
    /* The Members desk's shared lists, once signed in. They used to be asked for while the Studio was
       still wiring itself up, before sign-in: refused, silently, so the roster's centre filter stayed
       empty and the Approvals badge blank until something else reloaded them. */
    if (roleAllows('members')) { memCentresFill(); rolesGet(true).catch(function () {}); approvalsBadge(); }
    var saved = 'overview';
    try { saved = localStorage.getItem('av.studio.tab') || 'overview'; } catch (e) {}
    // A link into the Studio (the preview's "Back to the Studio") names its screen in the hash.
    if (openFromHash()) { refreshModBadge(); return; }
    /* A screen this role may not open (or a stale name): drop it from the address rather than show one screen under another's name. */
    if (location.hash) { try { history.replaceState(null, '', location.pathname + location.search); } catch (e) {} }
    if (saved !== 'homepage' && saved !== 'pages' && !(SECTIONS.sections || []).some(function (x) { return x.id === saved; })) saved = 'overview';
    if (!roleAllows(saved)) saved = 'overview';
    activateTab(saved);
    refreshModBadge();
  }
  /* ── The second factor (lib/AdminMfa) ──
     Somebody who HOLDS a Studio role but has not passed it sees this instead
     of the token form: they are signed in, they are on the team, and there is
     one step left. Showing them the token sign-in instead would be a lie, and
     the only way through it would be the break-glass credential. */
  function mfaGate(d) {
    var m = (d && d.mfa) || {};
    show('mfa');
    $('#mfaEnrol').hidden = m.need !== 'enrol';
    $('#mfaCode').hidden = m.need !== 'code';
    $('#mfaMsg').textContent = '';
    if (m.need === 'code') { var i = $('#mfaInput'); if (i) { i.value = ''; i.focus(); } }
  }
  function mfaSay(t) { $('#mfaMsg').textContent = t || ''; }
  function mfaPost(action, payload) {
    return fetch(API + '?action=' + action, { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify(payload || {}) })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Unreadable reply.' }; }); })
      .catch(function () { return { ok: false, error: 'No connection.' }; });
  }
  $('#mfaEnrolBtn') && $('#mfaEnrolBtn').addEventListener('click', function () {
    var b = this; b.disabled = true; mfaSay('Setting it up…');
    mfaPost('mfa_setup', {}).then(function (d) {
      b.disabled = false;
      if (!d.ok) { mfaSay(d.error || 'Could not set it up.'); return; }
      mfaSay('');
      $('#mfaSecret').textContent = d.secret || '';
      /* The QR is drawn on OUR server (lib/AdminMfa::qr) and arrives as SVG.
         Fetching it from a chart service would send the shared secret to
         somebody else's logs in a URL. */
      var qr = $('#mfaQr');
      if (qr) { qr.innerHTML = d.qr_svg || ''; qr.hidden = !d.qr_svg; }
      var list = $('#mfaCodeList'); list.innerHTML = '';
      (d.backup_codes || []).forEach(function (c) { var li = document.createElement('li'); li.textContent = c; list.appendChild(li); });
      $('#mfaCodes').hidden = false;
      b.hidden = true;
      $('#mfaEnrolDone').hidden = false;
      window.__mfaCodes = (d.backup_codes || []).join('\n');
      window.__mfaOtpauth = d.otpauth || '';
    });
  });
  $('#mfaCopyCodes') && $('#mfaCopyCodes').addEventListener('click', function () {
    try { navigator.clipboard.writeText(window.__mfaCodes || ''); mfaSay('Copied. Keep them somewhere only you can reach.'); }
    catch (e) { mfaSay('Select and copy them by hand — clipboard access was refused.'); }
  });
  $('#mfaEnrolDone') && $('#mfaEnrolDone').addEventListener('click', function () {
    $('#mfaEnrol').hidden = true; $('#mfaCode').hidden = false; mfaSay(''); $('#mfaInput').focus();
  });
  $('#mfaForm') && $('#mfaForm').addEventListener('submit', function (e) {
    e.preventDefault();
    var btn = $('#mfaVerifyBtn'); btn.disabled = true; mfaSay('Checking…');
    mfaPost('mfa_verify', { code: $('#mfaInput').value }).then(function (d) {
      btn.disabled = false;
      if (!d.ok) { mfaSay(d.error || 'That code is not right.'); $('#mfaInput').select(); return; }
      if (d.csrf) csrf = d.csrf;
      currentRole = d.role || currentRole;
      mfaSay(d.backup_used ? 'In. That was a backup code — ' + d.backup_remaining + ' left.' : '');
      /* The trusts come with the session, which only now has the factor passed. */
      api('session').then(function (s) { var x = s.data || {}; currentCaps = x.caps || []; if (x.role) currentRole = x.role; })
        .finally(function () { show('overview'); boot(); });
    });
  });

  api('session').then(function (r) {
    var d = r.data || {};
    if (d.ok) { csrf = d.csrf; cloudinary = !!d.cloudinary; currentRole = d.role || 'superadmin'; currentCaps = d.caps || []; boot(); return; }
    if (d.held) { csrf = d.csrf; cloudinary = !!d.cloudinary; mfaGate(d); return; }
    show('login');
  }).catch(function () { show('login'); });
})();
