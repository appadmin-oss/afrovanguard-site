/* assets/site/records.js — the published project record (ADR 0042).
 *
 * On every page that loads it (/projects/, a project's record, an initiative's page, the
 * partner page):
 *   - .rv blocks rise into view once as they are scrolled to. Nothing is hidden until this
 *     script runs (it adds .rv-on to <html>), and never for people who ask for less motion;
 *   - [data-count] numbers count up once as they come into view (same rule);
 *   - [data-pr-print] buttons print the page, with every report opened first.
 * On /projects/ ([data-pl]) it also reads /projects/feed.php and
 *   - adds an "On the record" line to each initiative card that has published work (never a
 *     row of zeros);
 *   - lays out the published records: the newest wide, the rest beside it, or a calm
 *     "in review" panel when there are none;
 *   - fills the ledger with the totals that are more than zero.
 * Built with textContent; links are checked as site paths or https. If the feed fails, the
 * page keeps its static text.
 */
(function () {
  'use strict';
  var doc = document, html = doc.documentElement;
  var still = !!(window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches);
  var canWatch = 'IntersectionObserver' in window;

  function el(tag, cls, text) { var n = doc.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }
  function safe(u) { u = String(u || ''); return (/^\/(?!\/)/.test(u) || /^https:\/\//i.test(u)) ? u : ''; }
  function num(n) { return Number(n || 0).toLocaleString('en-NG'); }
  function link(href, text, cls) { var a = el('a', cls || '', text); a.href = safe(href) || '#'; if (/^https:/i.test(href)) { a.target = '_blank'; a.rel = 'noopener'; } return a; }
  var MON = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  function month(d) { var m = /^(\d{4})-(\d{2})/.exec(String(d || '')); return m ? MON[+m[2] - 1] + ' ' + m[1] : ''; }
  function span(a, b, status) {
    var s = month(a), e = month(b);
    if (s && e && s !== e) return s + ' to ' + e;
    if (s && !e && status === 'active') return 'Since ' + s;
    return s || e;
  }
  var ICON = {
    when: 'M7 3v3M17 3v3M4 9h16M5 5h14a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1Z',
    where: 'M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21Zm0-9a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5Z'
  };
  function icon(k) {
    var ns = 'http://www.w3.org/2000/svg', s = doc.createElementNS(ns, 'svg'), p = doc.createElementNS(ns, 'path');
    s.setAttribute('viewBox', '0 0 24 24'); s.setAttribute('fill', 'none'); s.setAttribute('stroke', 'currentColor'); s.setAttribute('stroke-width', '1.8');
    s.setAttribute('stroke-linecap', 'round'); s.setAttribute('stroke-linejoin', 'round'); s.setAttribute('aria-hidden', 'true');
    p.setAttribute('d', ICON[k]); s.appendChild(p); return s;
  }

  /* ── Reveal and count-up ──────────────────────────────────────────── */
  var io = null;
  function countTo(n) {
    var to = Number(n.getAttribute('data-count')) || 0, t0 = null;
    function step(t) { if (t0 === null) t0 = t; var p = Math.min(1, (t - t0) / 1400); n.textContent = num(Math.round(to * (1 - Math.pow(1 - p, 3)))); if (p < 1) requestAnimationFrame(step); }
    n.textContent = '0'; requestAnimationFrame(step);
  }
  if (!still && canWatch) {
    html.classList.add('rv-on');
    io = new IntersectionObserver(function (es) {
      es.forEach(function (e) {
        if (!e.isIntersecting) return;
        io.unobserve(e.target);
        if (e.target.hasAttribute('data-count')) countTo(e.target); else e.target.classList.add('rv-in');
      });
    }, { threshold: 0.12, rootMargin: '0px 0px -6% 0px' });
  }
  function watch(scope) {
    if (!io) return;
    Array.prototype.forEach.call((scope || doc).querySelectorAll('.rv:not(.rv-in), [data-count]'), function (n) {
      if (n.__rvw) return; n.__rvw = 1;
      if (n.hasAttribute('data-count')) n.textContent = '0';
      io.observe(n);
    });
  }
  watch(doc);

  /* ── Print ────────────────────────────────────────────────────────── */
  Array.prototype.forEach.call(doc.querySelectorAll('[data-pr-print]'), function (b) { b.addEventListener('click', function () { window.print(); }); });
  addEventListener('beforeprint', function () {
    Array.prototype.forEach.call(doc.querySelectorAll('.pr details, .pl details'), function (d) { d.open = true; });
    Array.prototype.forEach.call(doc.querySelectorAll('.rv'), function (n) { n.classList.add('rv-in'); });
    Array.prototype.forEach.call(doc.querySelectorAll('[data-count]'), function (n) { n.textContent = num(n.getAttribute('data-count')); });
  });

  /* ── /projects/ ───────────────────────────────────────────────────── */
  var root = doc.querySelector('[data-pl]');
  if (!root) return;

  function recordCard(c, inits, i) {
    var li = el('li', 'rc rv'), box = el('div', 'rc-in');
    li.style.setProperty('--d', (Math.min(i, 4) * 0.08) + 's');
    /* Its own photo, else a made cover: year and expression on a tone picked by id
       (PublicProjects::coverHtml draws the same), never one stock photo on every card. */
    var src = safe(c.cover && c.cover.url), pic = el('div', src ? 'rc-pic' : 'rc-pic rc-made rc-made--t' + ((((Number(c.id) || 0) % 6) + 6) % 6));
    if (src) { var img = el('img'); img.src = src; img.alt = ''; img.loading = 'lazy'; img.decoding = 'async'; pic.appendChild(img); }
    else {
      var y1 = /^\d{4}/.exec(c.starts_on || '') || /^\d{4}/.exec(c.ends_on || ''), y2 = /^\d{4}/.exec(c.ends_on || '');
      var yr = y1 ? (y2 && y2[0] > y1[0] ? y1[0] + '\u2013' + y2[0].slice(2) : y1[0]) : '';
      var mk = el('span', 'rc-made-k', (c.initiative && c.initiative.abbr) || ''); mk.setAttribute('aria-hidden', 'true'); pic.appendChild(mk);
      var my = el('span', 'rc-made-y', yr); my.setAttribute('aria-hidden', 'true'); pic.appendChild(my);
    }
    var tag = el('span', 'rc-tag rc-tag--' + (c.status || '')); tag.appendChild(el('i')); tag.appendChild(doc.createTextNode(c.status_label || 'On the record'));
    pic.appendChild(tag);
    box.appendChild(pic);
    var b = el('div', 'rc-body');
    b.appendChild(el('p', 'rc-kick', c.initiative.name));
    var h = el('h3'); h.appendChild(link(c.url, c.title)); b.appendChild(h);
    var when = span(c.starts_on, c.ends_on, c.status), meta = el('p', 'rc-meta');
    if (when) { var s1 = el('span'); s1.appendChild(icon('when')); s1.appendChild(doc.createTextNode(when)); meta.appendChild(s1); }
    if (c.location) { var s2 = el('span'); s2.appendChild(icon('where')); s2.appendChild(doc.createTextNode(c.location)); meta.appendChild(s2); }
    if (meta.childNodes.length) b.appendChild(meta);
    if (c.excerpt) b.appendChild(el('p', 'rc-ex', c.excerpt));
    var k = c.counts || {}, dl = el('dl', 'rc-n');
    [['reached', 'people came'], ['events', 'events', 'event'], ['partners', 'partners', 'partner'], ['reports', 'reports', 'report'], ['photos', 'photographs', 'photograph']].forEach(function (x) {
      var v = Number(k[x[0]] || 0); if (v <= 0 || dl.childNodes.length >= 4) return;
      var d = el('div'); d.appendChild(el('dt', '', v === 1 && x[2] ? x[2] : x[1])); d.appendChild(el('dd', '', num(v))); dl.appendChild(d);
    });
    if (dl.childNodes.length) b.appendChild(dl);
    var go = el('p', 'rc-go', 'Read the record '); go.appendChild(el('span', '', '→')).setAttribute('aria-hidden', 'true'); go.setAttribute('aria-hidden', 'true');
    b.appendChild(go);
    box.appendChild(b);
    li.appendChild(box);
    return li;
  }

  function emptyPanel() {
    var p = el('div', 'rc-empty rv'), m = el('div', 'rc-empty-mark');
    m.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5Z"/><path d="M14 3v5h5M9 13l2 2 4-4"/></svg>';
    p.appendChild(m);
    var t = el('div');
    t.appendChild(el('h3', '', 'The first project records are in review'));
    t.appendChild(el('p', '', 'A record goes up here once a member of staff who is not on the project has checked it: its events and who came, its partners, its reports and its photographs. Until then, each expression above says what it runs.'));
    var a = el('div', 'pl-actions');
    a.appendChild(link('/projects/partners/', 'Read our record for partners', 'pr-btn'));
    var how = link('#accountability', 'See how a record is kept ', 'pr-link'); how.appendChild(el('span', '', '→')).setAttribute('aria-hidden', 'true');
    a.appendChild(how);
    t.appendChild(a);
    p.appendChild(t);
    return p;
  }

  /* An initiative card on this page (.avpj-prog) gets its record line when there is one. */
  function markInitiatives(inits) {
    Object.keys(inits).forEach(function (slug) {
      var x = inits[slug], t = x.totals || {};
      if (!(t.projects > 0)) return;
      var card = null;
      Array.prototype.forEach.call(doc.querySelectorAll('.avpj-prog'), function (a) { if (a.getAttribute('href') === x.href) card = a; });
      if (!card || card.querySelector('.pl-onrec')) return;
      var p = el('p', 'pl-onrec');
      p.appendChild(el('span', 'pl-onrec-k', 'On the public record'));
      [[t.projects, 'project', 'projects'], [t.events, 'event', 'events'], [t.reached, 'person reached', 'people reached'], [t.reports, 'report', 'reports']].forEach(function (k) {
        if (!(k[0] > 0)) return;
        var s = el('span'); s.appendChild(el('b', '', num(k[0]))); s.appendChild(doc.createTextNode(' ' + (k[0] === 1 ? k[1] : k[2]))); p.appendChild(s);
      });
      var cta = card.querySelector('.avpj-prog-cta');
      if (cta) cta.parentNode.insertBefore(p, cta); else card.appendChild(p);
    });
  }

  fetch('/projects/feed.php', { headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (d) {
    if (!d || !d.ok) throw new Error('feed');
    var inits = d.initiatives || {}, latest = d.latest || [], box = root.querySelector('[data-pl-records]');
    markInitiatives(inits);
    if (box) {
      box.textContent = '';
      if (latest.length) {
        var ul = el('ul', 'rc-list');
        latest.forEach(function (c, i) { ul.appendChild(recordCard(c, inits, i)); });
        box.appendChild(ul);
      } else box.appendChild(emptyPanel());
      watch(box);
    }
    var ledger = d.ledger || {}, dl = doc.querySelector('[data-pl-ledger]'), wait = doc.querySelector('[data-pl-wait]');
    if (dl && ledger.projects > 0) {
      Array.prototype.forEach.call(dl.querySelectorAll('[data-k]'), function (dd) {
        var v = Number(ledger[dd.getAttribute('data-k')] || 0);
        /* "3 completed" beside "3 projects" says nothing new: shown only when some are still running. */
        if (v <= 0 || (dd.getAttribute('data-k') === 'completed' && v >= Number(ledger.projects || 0))) { dd.parentNode.hidden = true; return; }
        dd.setAttribute('data-count', String(v)); dd.textContent = num(v); dd.__rvw = 0;
        var dt = dd.parentNode.querySelector('dt'); if (dt && v === 1 && dt.getAttribute('data-one')) dt.textContent = dt.getAttribute('data-one');
      });
      /* Columns that leave no empty cell: 4 → 2×2, 5 → 3 with the first spanning two, 6 → 3×2. */
      var shown = Array.prototype.filter.call(dl.children, function (x) { return !x.hidden; }), cnt = shown.length;
      dl.style.setProperty('--c', String(cnt <= 3 ? cnt : (cnt === 4 ? 2 : 3)));
      dl.style.setProperty('--cm', String(cnt === 1 ? 1 : 2));
      if (shown[0]) { if (cnt === 5) shown[0].setAttribute('data-wide', ''); if (cnt % 2 === 1 && cnt > 1) shown[0].setAttribute('data-wide-m', ''); }
      dl.hidden = false; if (wait) wait.hidden = true;
      watch(dl);
    } else if (dl) { dl.hidden = true; if (wait) wait.hidden = false; }
  }).catch(function () {
    var box = root.querySelector('[data-pl-records]');
    if (!box) return;
    box.textContent = '';
    var p = el('p', 'rc-loading', 'The record could not be loaded just now. ');
    p.appendChild(link('/projects/partners/', 'Read it on the partners page', 'pr-link'));
    box.appendChild(p);
  });
})();

/* A project record's "On this page" bar (ADR 0079): marks the section being read, and keeps
   that link in view when the bar scrolls sideways on a phone. */
(function () {
  var bar = document.querySelector('.pr-x .avpj-jump');
  if (!bar || !('IntersectionObserver' in window)) return;
  var links = {}, cur = null;
  [].forEach.call(bar.querySelectorAll('a[href^="#"]'), function (a) { links[a.getAttribute('href').slice(1)] = a; });
  var mark = function (id) {
    if (id === cur || !links[id]) return;
    if (cur && links[cur]) links[cur].removeAttribute('aria-current');
    cur = id;
    links[id].setAttribute('aria-current', 'location');
    var ul = links[id].parentNode.parentNode, a = links[id];
    if (ul.scrollWidth > ul.clientWidth) ul.scrollTo({ left: a.parentNode.offsetLeft - 16, behavior: 'smooth' });
  };
  var io = new IntersectionObserver(function (es) {
    es.forEach(function (e) { if (e.isIntersecting) mark(e.target.id); });
  }, { rootMargin: '-30% 0px -60% 0px' });
  Object.keys(links).forEach(function (id) { var s = document.getElementById(id); if (s) io.observe(s); });
})();
