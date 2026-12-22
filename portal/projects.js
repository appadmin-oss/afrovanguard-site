/* portal/projects.js — the Projects view (portal/views/projects.php) on portal/projects.php.
   Projects, their people, evidence and reports; faces in group photos are found and measured
   HERE, in the member's browser, with the face-api models this site serves
   (/assets/vendor/face-api). Only boxes and 128-number templates are sent; the server matches
   them against members who opted in (lib/FaceMatch.php, ADR 0028). Everything is built with
   textContent: nothing a member typed is ever read as HTML. */
(function () {
  var app = document.getElementById('prjApp'); if (!app) return;
  var API = '/portal/projects.php', csrf = app.getAttribute('data-csrf') || '', MODELS = app.getAttribute('data-models');
  var $ = function (s, r) { return (r || app).querySelector(s); };
  var list = $('[data-prj-list]'), detail = $('[data-prj-detail]'), msg = $('[data-prj-msg]'), createForm = $('[data-prj-create]');
  var state = { parents: {}, statuses: {}, faces: {}, open: 0, all: [], shown: 20 };
  var PAGE = 20, find = $('[data-prj-find]'), q = $('[data-prj-q]'), show = $('[data-prj-show]'), count = $('[data-prj-count]'), more = $('[data-prj-more]');

  function say(t) { msg.hidden = !t; msg.textContent = t || ''; }
  function el(tag, attrs, kids) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') n.textContent = attrs[k];
      else if (k === 'class') n.className = attrs[k];
      else if (k.indexOf('on') === 0) n.addEventListener(k.slice(2), attrs[k]);
      else if (attrs[k] === true) n.setAttribute(k, '');
      else if (attrs[k] !== false && attrs[k] != null) n.setAttribute(k, attrs[k]);
    });
    (kids || []).forEach(function (c) { if (c) n.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return n;
  }
  function btn(text, fn, cls) { return el('button', { type: 'button', class: 'btn btn-sm ' + (cls || 'btn-outline'), text: text, onclick: fn }); }
  function get(q) { return fetch(API + (q || ''), { credentials: 'same-origin' }).then(function (r) { return r.json(); }); }
  function post(action, body, multipart) {
    var o = { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': csrf } };
    if (multipart) o.body = body; else { o.headers['Content-Type'] = 'application/json'; o.body = JSON.stringify(body || {}); }
    return fetch(API + '?action=' + action, o).then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'Network error. Try again.' }; });
  }
  function done(r, okText) { if (r.ok) { if (okText) say(okText); } else say(r.error || 'That did not work.'); return r.ok; }

  /* ── the list ─────────────────────────────────────────────────── */
  function load() {
    return get('').then(function (d) {
      if (!d.ok) { say(d.error || 'Projects could not be loaded.'); return; }
      state.parents = d.parents || {}; state.statuses = d.statuses || {}; state.faces = d.faces || {};
      var sel = $('[data-prj-parents]');
      if (sel.options.length === 1) Object.keys(state.parents).forEach(function (id) { sel.appendChild(el('option', { value: id, text: state.parents[id] })); });
      state.all = d.projects || [];
      find.hidden = state.all.length <= 5;   /* a handful needs no searching */
      drawList();
      drawFaces();
    });
  }
  /* The list, as the search and the filter leave it: the first state.shown of them. */
  function matches(p) {
    var f = show.value, words = (q.value || '').toLowerCase().split(/\s+/).filter(Boolean);
    if (f === 'mine' && !p.my_role) return false;
    if ((f === 'active' || f === 'completed') && p.status !== f) return false;
    var hay = [p.title, p.parent, p.type_label, p.status_label].join(' ').toLowerCase();
    return words.every(function (w) { return hay.indexOf(w) !== -1; });
  }
  function drawList() {
    var hits = state.all.filter(matches), filtered = hits.length !== state.all.length;
    list.textContent = '';
    if (!state.all.length) list.appendChild(el('p', { class: 'pcard-note', text: 'No projects yet. Start the first one.' }));
    else if (!hits.length) list.appendChild(el('p', { class: 'pcard-note', text: 'No project matches. Try fewer words, or show all projects.' }));
    hits.slice(0, state.shown).forEach(function (p) {
      list.appendChild(el('button', { type: 'button', class: 'prj-item', onclick: function () { open(p.id); } }, [
        el('span', { class: 'prj-item-t', text: p.title }),
        el('span', { class: 'prj-item-m', text: [p.type_label, p.parent, p.status_label, p.my_role ? (p.my_role === 'lead' ? 'You lead it' : 'You took part') : '',
          p.people + (p.people === 1 ? ' person' : ' people'), p.evidence + ' evidence'].filter(Boolean).join(' · ') })
      ]));
    });
    var n = Math.min(hits.length, state.shown);
    count.textContent = state.all.length ? (filtered ? hits.length + ' of ' + state.all.length + ' projects match' : state.all.length + ' projects') + (n < hits.length ? ', showing ' + n : '') : '';
    more.hidden = n >= hits.length;
    more.textContent = 'Show ' + Math.min(PAGE, hits.length - n) + ' more projects';
  }
  q.addEventListener('input', function () { state.shown = PAGE; drawList(); });
  show.addEventListener('change', function () { state.shown = PAGE; drawList(); });
  more.addEventListener('click', function () { state.shown += PAGE; drawList(); });

  $('[data-prj-new]').addEventListener('click', function () { createForm.hidden = false; createForm.elements.title.focus(); });
  [].forEach.call(document.querySelectorAll('[data-prj-cancel]'), function (b) { b.addEventListener('click', function () { createForm.hidden = true; $('[data-prj-new]').focus(); }); });
  createForm.addEventListener('input', function (e) { if (e.target.hasAttribute('data-prj-sum')) $('[data-prj-sum-n]').textContent = e.target.value.trim().length; });
  createForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var f = createForm.elements;
    post('create', { title: f.title.value, kind: f.kind.value, summary: f.summary.value, parent_id: +f.parent_id.value, starts_on: f.starts_on.value, ends_on: f.ends_on.value, location: f.location.value })
      .then(function (r) { if (done(r, 'Project started. Tag the people involved, and add evidence.')) { createForm.reset(); $('[data-prj-sum-n]').textContent = '0'; createForm.hidden = true; load().then(function () { open(r.id); }); } });
  });

  /* ── one project ──────────────────────────────────────────────── */
  function open(id) {
    state.open = id;
    return get('?id=' + id).then(function (d) {
      if (!d.ok) { say(d.error); return; }
      draw(d.project); detail.hidden = false; detail.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
  }
  function reopen() { return open(state.open); }

  function draw(p) {
    detail.textContent = '';
    detail.appendChild(el('header', { class: 'prj-head' }, [
      el('h2', { text: p.title }),
      el('p', { class: 'prj-meta', text: [p.parent ? 'Under ' + p.parent : '', p.status_label, p.starts_on ? p.starts_on + (p.ends_on ? ' to ' + p.ends_on : '') : '', p.location].filter(Boolean).join(' · ') }),
      p.summary ? el('p', { class: 'prj-summary', text: p.summary }) : null,
      btn('Close project', function () { detail.hidden = true; }, 'btn-ghost')
    ]));
    if (p.public) detail.appendChild(publicBlock(p));
    if (p.may_edit) detail.appendChild(editForm(p));
    detail.appendChild(peopleBlock(p));
    detail.appendChild(evidenceBlock(p));
    detail.appendChild(reportsBlock(p));
    detail.appendChild(eventsBlock(p));
    detail.appendChild(partnersBlock(p));
    detail.appendChild(docsBlock(p));
    detail.appendChild(timelineBlock(p));
  }

  /* The public record on /projects/ (ADR 0042): a lead asks, staff not on the project decide. */
  function publicBlock(p) {
    var pub = p.public, box = el('section', { class: 'prj-block prj-public' }, [el('h3', { text: 'On the public projects page' })]);
    var words = { '': 'Not on the public projects page.', asked: 'Waiting for review by a member of staff who is not on the project.',
      published: 'Published. Anybody can read its record.', returned: 'Sent back before publishing.', withdrawn: 'Taken off the public projects page.' };
    box.appendChild(el('p', { text: words[pub.state] || pub.label }));
    if (pub.note) box.appendChild(el('p', { class: 'pcard-note', text: 'Note from the reviewer: ' + pub.note }));
    if (pub.state === 'published') box.appendChild(el('p', {}, [el('a', { href: pub.url, target: '_blank', rel: 'noopener', text: 'Open the public record' })]));
    if (pub.is_lead && pub.state !== 'published' && pub.state !== 'asked') {
      if (pub.ready) box.appendChild(el('p', { class: 'pcard-note', text: 'Before you ask: ' + pub.ready }));
      else box.appendChild(btn('Ask to publish this project', function () {
        if (!confirm('Ask for this project to go on the public projects page? A member of staff reviews it first. Choose below which photos and documents the public sees.')) return;
        post('publish_ask', { id: p.id }).then(function (r) { if (done(r, 'Asked. You will hear when it is reviewed.')) reopen(); });
      }));
    }
    if (pub.is_lead) box.appendChild(el('p', { class: 'pcard-note', text: 'Only what you mark "On the public record" in Evidence is shown. People are named when they have a public People page. A photo needs everyone\'s consent, and a parent\'s or guardian\'s for any child in it. Faces never need to be found or tagged for a project to be published.' }));
    return box;
  }

  function editForm(p) {
    var f = el('form', { class: 'prj-edit' }, [
      el('h3', { text: 'Change the project' }),
      el('label', { class: 'avp-fld' }, [el('span', { text: 'Title' }), el('input', { name: 'title', value: p.title, maxlength: 120 })]),
      el('label', { class: 'avp-fld' }, [el('span', { text: 'What it is about' }), (function () { var t = el('textarea', { name: 'summary', rows: 3, maxlength: 2000 }); t.value = p.summary; return t; })()]),
      el('label', { class: 'avp-fld' }, [el('span', { text: 'Type' }), (function () {
        var s = el('select', { name: 'kind' }); Object.keys(p.types || {}).forEach(function (k) { s.appendChild(el('option', { value: k, text: p.types[k] })); }); s.value = p.type; return s; })()]),
      el('label', { class: 'avp-fld' }, [el('span', { text: 'Status' }), (function () {
        var s = el('select', { name: 'status' }); Object.keys(state.statuses).forEach(function (k) { s.appendChild(el('option', { value: k, text: state.statuses[k] })); }); s.value = p.status; return s; })()]),
      el('button', { type: 'submit', class: 'btn btn-outline btn-sm', text: 'Save changes' })
    ]);
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      post('update', { id: p.id, title: f.elements.title.value, kind: f.elements.kind.value, summary: f.elements.summary.value, status: f.elements.status.value, parent_id: p.parent_id,
        starts_on: p.starts_on, ends_on: p.ends_on, location: p.location }).then(function (r) { if (done(r, 'Saved.')) { reopen(); load(); } });
    });
    return f;
  }

  function peopleBlock(p) {
    var box = el('section', { class: 'prj-block' }, [el('h3', { text: 'People involved' })]);
    var ul = el('ul', { class: 'prj-people' });
    p.people.forEach(function (m) {
      var li = el('li', {}, [el('span', { text: m.name + ' · ' + m.role_label + (m.source === 'photo' ? ' (from a photo)' : '') })]);
      var mine = state.me === m.id;
      if (p.may_edit && m.role !== 'lead') li.appendChild(btn('Make lead', function () { post('tag', { id: p.id, user_id: m.id, role: 'lead' }).then(function (r) { if (done(r)) reopen(); }); }, 'btn-ghost'));
      if (p.may_edit && !mine) li.appendChild(btn('Remove', function () { post('untag', { id: p.id, user_id: m.id }).then(function (r) { if (done(r, m.name + ' is off the project.')) reopen(); }); }, 'btn-ghost'));
      ul.appendChild(li);
    });
    box.appendChild(ul);
    if (p.my_role) box.appendChild(btn('I was not part of this', function () {
      if (!confirm('Take yourself off this project? It leaves your profile.')) return;
      post('untag', { id: p.id, user_id: state.me }).then(function (r) { if (done(r, 'You are off the project.')) { detail.hidden = true; load(); } });
    }, 'btn-ghost'));
    if (p.may_edit) box.appendChild(memberPicker('Tag somebody who took part', function (m) {
      post('tag', { id: p.id, user_id: m.id, role: 'member' }).then(function (r) { if (done(r, m.name + ' is tagged. They have been told.')) reopen(); });
    }));
    return box;
  }

  /* A name box that finds members and hands back the one chosen. */
  function memberPicker(label, pick) {
    var input = el('input', { type: 'search', autocomplete: 'off', placeholder: 'Type a name' }), out = el('ul', { class: 'prj-found' }), t;
    input.addEventListener('input', function () {
      clearTimeout(t);
      t = setTimeout(function () {
        if (input.value.trim().length < 2) { out.textContent = ''; return; }
        get('?find=' + encodeURIComponent(input.value.trim())).then(function (d) {
          out.textContent = '';
          (d.members || []).forEach(function (m) { out.appendChild(el('li', {}, [btn(m.name, function () { input.value = ''; out.textContent = ''; pick(m); }, 'btn-ghost')])); });
        });
      }, 250);
    });
    return el('div', { class: 'prj-picker' }, [el('label', { class: 'avp-fld' }, [el('span', { text: label }), input]), out]);
  }

  function evidenceBlock(p) {
    var box = el('section', { class: 'prj-block' }, [el('h3', { text: 'Evidence' })]);
    if (p.may_add) box.appendChild(uploadForm(p));
    var grid = el('div', { class: 'prj-evidence' });
    if (!p.evidence.length) grid.appendChild(el('p', { class: 'pcard-note', text: 'No evidence yet.' }));
    p.evidence.forEach(function (e) { grid.appendChild(evidenceItem(p, e)); });
    box.appendChild(grid);
    return box;
  }

  function uploadForm(p) {
    var kind = el('select', { name: 'kind' }, [el('option', { value: 'photo', text: 'Photo' }), el('option', { value: 'document', text: 'Document (PDF)' }), el('option', { value: 'link', text: 'Link' })]);
    var file = el('input', { type: 'file', name: 'file', accept: 'image/jpeg,image/png,image/webp' });
    var url = el('input', { type: 'url', name: 'url', placeholder: 'https://…', hidden: true });
    var cap = el('input', { name: 'caption', maxlength: 300, placeholder: 'What it shows (optional)' });
    kind.addEventListener('change', function () {
      url.hidden = kind.value !== 'link'; file.hidden = kind.value === 'link';
      file.accept = kind.value === 'document' ? 'application/pdf' : 'image/jpeg,image/png,image/webp';
    });
    var f = el('form', { class: 'prj-upload' }, [el('label', { class: 'avp-fld' }, [el('span', { text: 'Add' }), kind]), file, url, cap,
      el('button', { type: 'submit', class: 'btn btn-outline btn-sm', text: 'Add evidence' })]);
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      var fd = new FormData(); fd.append('id', p.id); fd.append('kind', kind.value); fd.append('caption', cap.value);
      if (kind.value === 'link') fd.append('url', url.value); else if (file.files[0]) fd.append('file', file.files[0]);
      say('Adding…');
      var k = kind.value;
      post('evidence', fd, true).then(function (r) {
        if (!done(r, 'Added.')) return;
        f.reset(); url.hidden = true; file.hidden = false;
        /* A new group photo is read for faces straight away, here in the browser. */
        if (k === 'photo') readPhoto(r.id, r.url).then(reopen, reopen); else reopen();
      });
    });
    return f;
  }

  function evidenceItem(p, e) {
    var fig = el('figure', { class: 'prj-ev prj-ev--' + e.kind });
    if (e.kind === 'photo') {
      var wrap = el('div', { class: 'prj-photo' }, [el('img', { src: e.url, alt: e.caption || 'Project photo', loading: 'lazy' })]);
      e.faces.forEach(function (f) { if (f.box) wrap.appendChild(faceBox(p, e, f)); });
      fig.appendChild(wrap);
    } else {
      fig.appendChild(el('a', { href: e.url, target: '_blank', rel: 'noopener noreferrer', text: e.kind === 'document' ? 'Open the document' : e.url }));
    }
    var onPublic = p.public && (p.public.shown || []).indexOf(e.id) !== -1;
    fig.appendChild(el('figcaption', { text: [e.caption, 'Added by ' + e.by, onPublic ? 'On the public record' : ''].filter(Boolean).join(' · ') }));
    var ops = el('div', { class: 'prj-ops' });
    if (e.kind === 'photo' && e.may_decide) ops.appendChild(btn(e.analysed ? 'Read faces again' : 'Find people in this photo', function () { readPhoto(e.id, e.url).then(reopen, reopen); }, 'btn-ghost'));
    if (p.public && p.public.is_lead) {
      var shown = (p.public.shown || []).indexOf(e.id) !== -1;
      if (shown) fig.classList.add('is-public');
      ops.appendChild(btn(shown ? 'Take off the public record' : 'Show on the public record', function () {
        var consent = false;
        if (!shown && e.kind === 'photo') {
          consent = confirm('Everyone recognisable in this photo agreed to being shown publicly, and a parent agreed for any child?');
          if (!consent) return;
        }
        var send = function (guardian) {
          post('evidence_public', { evidence_id: e.id, show: !shown, consent: consent, guardian: guardian }).then(function (r) {
            /* A child is recognised: ask once more, for their parent's or guardian's consent. */
            if (!r.ok && r.code === 'guardian_consent' && !guardian) {
              if (confirm('A child is recognised in this photo. Did their parent or guardian agree to it being shown publicly?')) send(true);
              return;
            }
            if (done(r, shown ? 'Taken off the public record.' : 'Shown on the public record.')) reopen();
          });
        };
        send(false);
      }, 'btn-ghost'));
    }
    if (e.may_remove) ops.appendChild(btn('Remove', function () { if (confirm('Remove this evidence?')) post('evidence_remove', { evidence_id: e.id }).then(function (r) { if (done(r, 'Removed.')) reopen(); }); }, 'btn-ghost'));
    fig.appendChild(ops);
    return fig;
  }

  /* A face in a photo: who it is, a suggestion to confirm, or a question. */
  function faceBox(p, e, f) {
    var b = f.box, s = el('div', { class: 'prj-face prj-face--' + f.status, style: 'left:' + b[0] * 100 + '%;top:' + b[1] * 100 + '%;width:' + b[2] * 100 + '%;height:' + b[3] * 100 + '%' });
    var tip = el('div', { class: 'prj-face-tip' });
    if (f.status === 'confirmed') tip.appendChild(el('span', { text: f.name }));
    if (f.status === 'suggested') tip.appendChild(el('span', { text: 'Is this ' + f.name + '?' }));
    if (f.status === 'suggested' && e.may_decide) {
      tip.appendChild(btn('Yes', function () { post('face_confirm', { face_id: f.id }).then(function (r) { if (done(r, f.name + ' is tagged.')) reopen(); }); }, 'btn-primary'));
      tip.appendChild(btn('No', function () { post('face_reject', { face_id: f.id }).then(function (r) { if (done(r)) reopen(); }); }, 'btn-ghost'));
    }
    if (f.mine) tip.appendChild(btn('Not me', function () { post('face_not_me', { face_id: f.id }).then(function (r) { if (done(r, 'Taken off. You will not be suggested for this face again.')) reopen(); }); }, 'btn-ghost'));
    if (f.status === 'unknown' && e.may_decide) tip.appendChild(memberPicker('Who is this?', function (m) {
      post('face_confirm', { face_id: f.id, user_id: m.id }).then(function (r) { if (done(r, m.name + ' is tagged.')) reopen(); });
    }));
    s.appendChild(tip);
    s.tabIndex = 0;
    return s;
  }

  function reportsBlock(p) {
    var box = el('section', { class: 'prj-block' }, [el('h3', { text: 'Reports' })]);
    if (p.may_add) box.appendChild(reportForm(p, null));
    if (!p.reports.length) box.appendChild(el('p', { class: 'pcard-note', text: 'No reports yet.' }));
    p.reports.forEach(function (r) {
      var art = el('article', { class: 'prj-report' }, [
        el('h4', { text: r.title + (r.status === 'draft' ? ' (draft)' : '') }),
        el('p', { class: 'prj-meta', text: [r.period_on, 'By ' + r.by].filter(Boolean).join(' · ') }),
        el('div', { class: 'prj-report-body', text: r.body })
      ]);
      if (r.may_publish) art.appendChild(btn('Publish report', function () { post('report_publish', { report_id: r.id }).then(function (x) { if (done(x, 'Published.')) reopen(); }); }));
      if (r.may_edit) art.appendChild(btn('Edit', function () { art.replaceWith(reportForm(p, r)); }, 'btn-ghost'));
      if (r.may_edit || r.may_publish) art.appendChild(btn('Remove', function () { if (confirm('Remove this report?')) post('report_remove', { report_id: r.id }).then(function (x) { if (done(x, 'Removed.')) reopen(); }); }, 'btn-ghost'));
      box.appendChild(art);
    });
    return box;
  }

  function reportForm(p, r) {
    var body = el('textarea', { name: 'body', rows: 6, maxlength: 10000 }); body.value = r ? r.body : '';
    var f = el('form', { class: 'prj-report-form' }, [
      el('h4', { text: r ? 'Edit the report' : 'Write a report' }),
      el('label', { class: 'avp-fld' }, [el('span', { text: 'Title' }), el('input', { name: 'title', maxlength: 120, value: r ? r.title : '' })]),
      el('label', { class: 'avp-fld' }, [el('span', { text: 'Date it covers (optional)' }), el('input', { type: 'date', name: 'period_on', value: r ? r.period_on : '' })]),
      el('label', { class: 'avp-fld' }, [el('span', { text: 'What happened' }), body]),
      el('button', { type: 'submit', class: 'btn btn-outline btn-sm', text: r ? 'Save report' : 'Save as draft' })
    ]);
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      post('report', { id: p.id, report_id: r ? r.id : 0, title: f.elements.title.value, period_on: f.elements.period_on.value, body: body.value })
        .then(function (x) { if (done(x, r ? 'Saved.' : 'Saved as a draft. A lead publishes it.')) reopen(); });
    });
    return f;
  }

  /* ── events, collaborations, documentation, timeline (lib/ProjectActivity.php) ── */
  function kindSelect(name, kinds, val) {
    var s = el('select', { name: name });
    Object.keys(kinds || {}).forEach(function (k) { var o = el('option', { value: k, text: kinds[k] }); if (k === val) o.selected = true; s.appendChild(o); });
    return s;
  }
  function fld(label, input) { return el('label', { class: 'avp-fld' }, [el('span', { text: label }), input]); }

  function eventsBlock(p) {
    var box = el('section', { class: 'prj-block' }, [el('h3', { text: 'Events' })]);
    if (p.may_add) box.appendChild(eventForm(p, null));
    if (!(p.events || []).length) box.appendChild(el('p', { class: 'pcard-note', text: 'No events yet.' }));
    (p.events || []).forEach(function (e) {
      var art = el('article', { class: 'prj-report' }, [
        el('h4', { text: e.title }),
        el('p', { class: 'prj-meta', text: [e.on_date, e.kind_label, e.place, e.attendance ? e.attendance + ' came' : ''].filter(Boolean).join(' · ') }),
        e.summary ? el('div', { class: 'prj-report-body', text: e.summary }) : null
      ]);
      if (e.may_edit) {
        art.appendChild(btn('Edit event', function () { art.replaceWith(eventForm(p, e)); }, 'btn-ghost'));
        art.appendChild(btn('Remove event', function () { if (confirm('Remove this event?')) post('event_remove', { event_id: e.id }).then(function (x) { if (done(x, 'Removed.')) reopen(); }); }, 'btn-ghost'));
      }
      box.appendChild(art);
    });
    return box;
  }
  function eventForm(p, e) {
    var sum = el('textarea', { name: 'summary', rows: 3, maxlength: 3000 }); sum.value = e ? e.summary : '';
    var f = el('form', { class: 'prj-report-form' }, [
      el('h4', { text: e ? 'Change the event' : 'Add an event' }),
      fld('What it was', el('input', { name: 'title', maxlength: 160, required: true, value: e ? e.title : '' })),
      el('div', { class: 'prj-row' }, [fld('Kind', kindSelect('kind', p.event_kinds, e ? e.kind : 'meeting')), fld('Date', el('input', { type: 'date', name: 'on_date', required: true, value: e ? e.on_date : '' }))]),
      el('div', { class: 'prj-row' }, [fld('Where (optional)', el('input', { name: 'place', maxlength: 160, value: e ? e.place : '' })), fld('How many came (optional)', el('input', { type: 'number', name: 'attendance', min: 0, max: 100000, value: e ? String(e.attendance || '') : '' }))]),
      fld('What happened (optional)', sum),
      el('button', { type: 'submit', class: 'btn btn-outline btn-sm', text: e ? 'Save event' : 'Add event' })
    ]);
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var E = f.elements;
      post('event', { id: p.id, event_id: e ? e.id : 0, title: E.title.value, kind: E.kind.value, on_date: E.on_date.value, place: E.place.value, attendance: Number(E.attendance.value || 0), summary: sum.value })
        .then(function (x) { if (done(x, 'Saved.')) reopen(); });
    });
    return f;
  }

  function partnersBlock(p) {
    var box = el('section', { class: 'prj-block' }, [el('h3', { text: 'Collaborations' }),
      el('p', { class: 'pcard-note', text: 'Organisations, communities and people outside Afrovanguard who worked on this project.' })]);
    if (p.may_add) box.appendChild(partnerForm(p, null));
    var ul = el('ul', { class: 'prj-people' });
    (p.partners || []).forEach(function (c) {
      var name = c.url ? el('a', { href: c.url, rel: 'noopener nofollow ugc', target: '_blank', text: c.name }) : el('strong', { text: c.name });
      var li = el('li', {}, [name, el('span', { class: 'prj-meta', text: [c.kind_label, c.contribution].filter(Boolean).join(' · ') })]);
      if (c.may_edit) {
        li.appendChild(btn('Edit collaboration', function () { li.replaceWith(partnerForm(p, c)); }, 'btn-ghost'));
        li.appendChild(btn('Remove collaboration', function () { if (confirm('Take ' + c.name + ' off this project?')) post('partner_remove', { partner_id: c.id }).then(function (x) { if (done(x, 'Removed.')) reopen(); }); }, 'btn-ghost'));
      }
      ul.appendChild(li);
    });
    box.appendChild((p.partners || []).length ? ul : el('p', { class: 'pcard-note', text: 'No collaborations listed yet.' }));
    return box;
  }
  function partnerForm(p, c) {
    var f = el('form', { class: 'prj-report-form' }, [
      el('h4', { text: c ? 'Change the collaboration' : 'Add a collaboration' }),
      el('div', { class: 'prj-row' }, [fld('Name', el('input', { name: 'name', maxlength: 160, required: true, value: c ? c.name : '' })), fld('Kind', kindSelect('kind', p.partner_kinds, c ? c.kind : 'organisation'))]),
      fld('What they gave (optional)', el('input', { name: 'contribution', maxlength: 300, value: c ? c.contribution : '' })),
      fld('Their website (optional, https://)', el('input', { type: 'url', name: 'url', maxlength: 500, value: c ? c.url : '' })),
      el('button', { type: 'submit', class: 'btn btn-outline btn-sm', text: c ? 'Save collaboration' : 'Add collaboration' })
    ]);
    f.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var E = f.elements;
      post('partner', { id: p.id, partner_id: c ? c.id : 0, name: E.name.value, kind: E.kind.value, contribution: E.contribution.value, url: E.url.value })
        .then(function (x) { if (done(x, 'Saved.')) reopen(); });
    });
    return f;
  }

  function docsBlock(p) {
    var box = el('section', { class: 'prj-block' }, [el('h3', { text: 'Documentation' }),
      el('p', { class: 'pcard-note', text: 'The documents and links in the evidence, and the published reports. Add a document or link under Evidence.' })]);
    var docs = p.documentation || [];
    if (!docs.length) { box.appendChild(el('p', { class: 'pcard-note', text: 'Nothing documented yet.' })); return box; }
    var ul = el('ul', { class: 'prj-docs' });
    docs.forEach(function (d) {
      var label = { document: 'Document', link: 'Link', report: 'Report' }[d.kind] || '';
      ul.appendChild(el('li', {}, [
        d.url && /^(https:\/\/|\/)/.test(d.url) ? el('a', { href: d.url, rel: 'noopener nofollow', target: '_blank', text: d.title }) : el('span', { text: d.title }),
        el('span', { class: 'prj-meta', text: [label, d.date].filter(Boolean).join(' · ') })
      ]));
    });
    box.appendChild(ul);
    return box;
  }

  function timelineBlock(p) {
    var box = el('section', { class: 'prj-block' }, [el('h3', { text: 'Timeline' })]);
    var t = p.timeline || [];
    if (!t.length) { box.appendChild(el('p', { class: 'pcard-note', text: 'Nothing on the timeline yet.' })); return box; }
    var ol = el('ol', { class: 'prj-timeline' });
    t.forEach(function (i) { ol.appendChild(el('li', { class: 'prj-tl prj-tl--' + i.kind }, [el('time', { datetime: i.date, text: i.date }), el('span', { text: i.text })])); });
    box.appendChild(ol);
    return box;
  }

  /* ── faces, in this browser ───────────────────────────────────── */
  var ready = null;
  function faceApi() {
    if (ready) return ready;
    ready = new Promise(function (res, rej) {
      if (window.faceapi) return res();
      var s = document.createElement('script'); s.src = '/assets/vendor/face-api/face-api.js'; s.onload = res; s.onerror = function () { rej(new Error('The face reader did not load.')); };
      document.head.appendChild(s);
    }).then(function () {
      return Promise.all([faceapi.nets.ssdMobilenetv1.loadFromUri(MODELS), faceapi.nets.faceLandmark68Net.loadFromUri(MODELS), faceapi.nets.faceRecognitionNet.loadFromUri(MODELS)]);
    });
    ready.catch(function () { ready = null; });
    return ready;
  }
  function image(src) {
    return new Promise(function (res, rej) {
      var i = new Image(); i.crossOrigin = 'anonymous';
      i.onload = function () { res(i); }; i.onerror = function () { rej(new Error('The photo could not be read.')); }; i.src = src;
    });
  }
  function c01(v) { return Math.max(0, Math.min(1, v)); }
  /* Smarter reading (P50). One pass over a whole group photo misses small and distant faces,
     so the photo is read more than once: whole, then in overlapping tiles when it is large
     (each tile is read at full detail), or enlarged when it is small. Detections of the same
     face from different passes are merged (the most confident kept). A face too small to
     identify reliably is left out and counted, so nobody is suggested from a blur.
     Everything stays in this browser; only boxes and descriptors are sent, as before. */
  var FACE_MIN_PX = 28, FACE_CONF = 0.45, TILE_FROM = 1200, TILE_OVERLAP = 0.2, ENLARGE_BELOW = 700;
  function iou(a, b) {
    var x1 = Math.max(a.x, b.x), y1 = Math.max(a.y, b.y), x2 = Math.min(a.x + a.w, b.x + b.w), y2 = Math.min(a.y + a.h, b.y + b.h);
    var i = Math.max(0, x2 - x1) * Math.max(0, y2 - y1);
    return i ? i / (a.w * a.h + b.w * b.h - i) : 0;
  }
  function mergeFaces(list) {
    list.sort(function (a, b) { return b.score - a.score; });
    var kept = [];
    list.forEach(function (f) { if (!kept.some(function (k) { return iou(k, f) > 0.4; })) kept.push(f); });
    return kept;
  }
  function regions(W, H) {
    var out = [{ x: 0, y: 0, w: W, h: H, scale: W < ENLARGE_BELOW && H < ENLARGE_BELOW ? 2 : 1 }];
    if (Math.max(W, H) >= TILE_FROM) {
      var n = Math.max(W, H) >= 2400 ? 3 : 2, tw = W / (n - (n - 1) * TILE_OVERLAP), th = H / (n - (n - 1) * TILE_OVERLAP);
      for (var i = 0; i < n; i++) for (var j = 0; j < n; j++)
        out.push({ x: Math.round(i * tw * (1 - TILE_OVERLAP)), y: Math.round(j * th * (1 - TILE_OVERLAP)), w: Math.round(tw), h: Math.round(th), scale: 1 });
    }
    return out;
  }
  function readRegion(img, r) {
    var c = document.createElement('canvas');
    c.width = Math.min(Math.round(r.w * r.scale), 4096); c.height = Math.min(Math.round(r.h * r.scale), 4096);
    var k = c.width / r.w;
    c.getContext('2d').drawImage(img, r.x, r.y, r.w, r.h, 0, 0, c.width, c.height);
    return faceapi.detectAllFaces(c, new faceapi.SsdMobilenetv1Options({ minConfidence: FACE_CONF, maxResults: 100 })).withFaceLandmarks().withFaceDescriptors().then(function (rs) {
      return rs.map(function (d) {
        var b = d.detection.box;
        return { x: r.x + b.x / k, y: r.y + b.y / k, w: b.width / k, h: b.height / k, score: d.detection.score, descriptor: d.descriptor };
      });
    });
  }
  function measure(img) {
    var W = img.naturalWidth, H = img.naturalHeight, all = [];
    /* One region at a time: a phone has little memory for several big canvases at once. */
    return regions(W, H).reduce(function (chain, r) {
      return chain.then(function () { return readRegion(img, r).then(function (fs) { all = all.concat(fs); }); });
    }, Promise.resolve()).then(function () {
      var faces = mergeFaces(all), small = 0, out = [];
      faces.forEach(function (f) {
        if (Math.min(f.w, f.h) < FACE_MIN_PX) { small++; return; }
        var x = c01(f.x / W), y = c01(f.y / H);
        out.push({ box: [x, y, Math.min(f.w / W, 1 - x), Math.min(f.h / H, 1 - y)], descriptor: Array.prototype.slice.call(f.descriptor) });
      });
      return { faces: out, small: small };
    });
  }
  function photoSaid(n, suggested, small) {
    var tail = small ? ' ' + small + (small === 1 ? ' more face is' : ' more faces are') + ' too small to identify: tag them by hand if you know who they are.' : '';
    if (!n) return (small ? 'No face is clear enough to identify.' : 'No faces found.') + ' That is fine: a photo needs no faces to count as evidence or to be published.' + tail;
    return n + (n === 1 ? ' face' : ' faces') + ' found' + (suggested ? ', ' + suggested + ' recognised: confirm or correct each.' : '. Choose who each one is, or leave them untagged.') + tail;
  }
  function readPhoto(eid, url) {
    say('Looking for people in the photo…');
    var small = 0;
    return faceApi().then(function () { return image(url); }).then(measure).then(function (m) {
      small = m.small;
      return post('faces', { evidence_id: eid, faces: m.faces.slice(0, 60) });
    }).then(function (r) {
      if (r.ok) say(photoSaid(r.faces, r.suggested, small));
      else say(r.error);
    }).catch(function (err) { say(((err && err.message) || 'The photo could not be read.') + ' The photo is saved all the same, and faces are not needed to publish.'); });
  }

  function drawFaces() {
    var f = state.faces, st = $('[data-prj-faces-state]'), on = $('[data-prj-faces-on]'), off = $('[data-prj-withdraw]');
    $('[data-prj-consent]').textContent = f.consent || '';
    if (!f.may) { st.textContent = 'Recognition in group photos is for members aged 18 and over.'; on.hidden = true; off.hidden = true; return; }
    var by = f.status && f.status.added_by ? ' An admin (' + f.status.added_by + ') turned this on for you' + (f.status.since ? ' on ' + f.status.since : '') + (f.status.basis ? ': "' + f.status.basis + '"' : '') + '. You can turn it off below.' : '';
    st.textContent = f.on ? 'On: people adding project photos may be shown a suggestion that a face is you. Nothing is tagged until somebody confirms it, and you can say "Not me".' + by
      : 'Off: you are never suggested in a photo. Somebody can still tag you by hand.';
    on.hidden = !!f.on; off.hidden = !f.on;
  }
  $('[data-prj-enrol]').addEventListener('click', function () {
    var files = Array.prototype.slice.call($('[data-prj-selfies]').files || [], 0, 5);
    if (!$('[data-prj-agree]').checked) { say('Tick the box to say you agree, or leave it off.'); return; }
    if (!files.length) { say('Choose one to five photos of yourself.'); return; }
    say('Reading your photos in this browser…');
    faceApi().then(function () {
      return Promise.all(files.map(function (f) {
        var u = URL.createObjectURL(f);
        return image(u).then(measure).then(function (fs) { URL.revokeObjectURL(u); if (fs.length !== 1) throw new Error('Each photo must show exactly one face: yours. "' + f.name + '" shows ' + fs.length + '.'); return fs[0].descriptor; });
      }));
    }).then(function (ds) { return post('face_on', { descriptors: ds, agree: true }); })
      .then(function (r) { if (done(r, 'Recognition is on.')) { state.faces.on = true; drawFaces(); } })
      .catch(function (err) { say(err.message); });
  });
  $('[data-prj-withdraw]').addEventListener('click', function () {
    if (!confirm('Turn off recognition? Your template is deleted now, with any suggestion of you nobody has confirmed.')) return;
    post('face_off', {}).then(function (r) { if (done(r, 'Recognition is off and your template is deleted.')) { state.faces.on = false; drawFaces(); } });
  });

  state.me = +(app.getAttribute('data-me') || 0);
  load();
})();
