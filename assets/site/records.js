/* assets/site/records.js — the published project record on /projects/ (ADR 0042).
 *
 * Fills "What each initiative has done", the accountability ledger and "Recently published"
 * from /projects/feed.php. Numbers count up once as the ledger comes into view, except for
 * people who ask for less motion. Built with textContent; links are checked as site paths or
 * https. If the feed fails, the page keeps its static text. Before the first record is
 * published the ledger says so instead of showing a row of zeros.
 */
(function () {
  'use strict';
  var root = document.querySelector('[data-pl]');
  if (!root) return;
  var still = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }
  function safe(u) { u = String(u || ''); return (/^\/(?!\/)/.test(u) || /^https:\/\//i.test(u)) ? u : ''; }
  function num(n) { return Number(n || 0).toLocaleString('en-NG'); }
  function plural(n, one, many) { return num(n) + ' ' + (n === 1 ? one : many); }
  function link(href, text, cls) { var a = el('a', cls || '', text); a.href = safe(href) || '#'; if (/^https:/i.test(href)) { a.target = '_blank'; a.rel = 'noopener'; } return a; }

  function initCard(slug, x) {
    var li = el('li', 'pl-init'), pic = el('div', 'pl-init-pic');
    if (safe(x.img)) { var img = el('img'); img.src = safe(x.img); img.alt = ''; img.loading = 'lazy'; img.decoding = 'async'; pic.appendChild(img); }
    pic.appendChild(el('span', 'pl-init-abbr', x.abbr || x.name));
    li.appendChild(pic);
    var inn = el('div', 'pl-init-in'), h = el('h3');
    h.appendChild(link(x.href, x.name));
    inn.appendChild(h);
    if (x.about) inn.appendChild(el('p', '', x.about));
    var t = x.totals || {}, n = el('p', 'pl-init-n');
    [[t.projects, 'project', 'projects'], [t.events, 'event', 'events'], [t.reached, 'person reached', 'people reached']].forEach(function (k) {
      var s = el('span'); s.appendChild(el('b', '', num(k[0]))); s.appendChild(document.createTextNode(' ' + (k[0] === 1 ? k[1] : k[2]))); n.appendChild(s);
    });
    inn.appendChild(n);
    if (x.latest && x.latest.length) {
      var ul = el('ul', 'pl-init-list');
      x.latest.forEach(function (c) {
        var it = el('li'); it.appendChild(link(c.url, c.title));
        it.appendChild(el('span', '', [c.status_label, c.location].filter(Boolean).join(' · ')));
        ul.appendChild(it);
      });
      inn.appendChild(ul);
    } else inn.appendChild(el('p', 'pl-init-list', 'No project record is published here yet.'));
    var f = el('p', 'pl-init-foot');
    f.appendChild(link(x.ext ? x.href : x.href, (x.ext ? 'Visit ' : 'More about ') + x.name + ' →', 'pr-link'));
    inn.appendChild(f);
    li.appendChild(inn);
    return li;
  }

  function card(c) {
    var li = el('li', 'pl-card');
    if (c.cover && safe(c.cover.url)) { var img = el('img'); img.src = safe(c.cover.url); img.alt = ''; img.loading = 'lazy'; li.appendChild(img); }
    var inn = el('div', 'pl-card-in');
    inn.appendChild(el('span', 'pl-card-kick', c.initiative.name + (c.status_label ? ' · ' + c.status_label : '')));
    var h = el('h3'); h.appendChild(link(c.url, c.title)); inn.appendChild(h);
    var k = c.counts || {};
    inn.appendChild(el('p', '', [k.events ? plural(k.events, 'event', 'events') : '', k.reached ? num(k.reached) + ' reached' : '', k.reports ? plural(k.reports, 'report', 'reports') : '', c.location].filter(Boolean).join(' · ')));
    li.appendChild(inn);
    return li;
  }

  function countUp(dl, ledger) {
    var dds = dl.querySelectorAll('[data-k]');
    function set(f) { Array.prototype.forEach.call(dds, function (d) { d.textContent = num(Math.round((ledger[d.getAttribute('data-k')] || 0) * f)); }); }
    if (still || !('IntersectionObserver' in window)) { set(1); return; }
    set(0);
    var io = new IntersectionObserver(function (es) {
      if (!es[0].isIntersecting) return;
      io.disconnect();
      var t0 = null;
      function step(t) { if (t0 === null) t0 = t; var p = Math.min(1, (t - t0) / 1400); set(1 - Math.pow(1 - p, 3)); if (p < 1) requestAnimationFrame(step); }
      requestAnimationFrame(step);
    }, { threshold: 0.4 });
    io.observe(dl);
  }

  fetch('/projects/feed.php', { headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (d) {
    if (!d || !d.ok) throw new Error('feed');
    var box = root.querySelector('[data-pl-inits]');
    box.textContent = '';
    Object.keys(d.initiatives || {}).forEach(function (slug) { box.appendChild(initCard(slug, d.initiatives[slug])); });
    var dl = document.querySelector('[data-pl-ledger]');
    if (dl && (d.ledger || {}).projects > 0) countUp(dl, d.ledger);
    else if (dl) { dl.hidden = true; dl.parentNode.insertBefore(el('p', 'pl-sub', 'The first project records are in review. The totals appear here, counted, as each one is published.'), dl); }
    var latest = d.latest || [], sec = document.querySelector('[data-pl-latest-sec]');
    if (sec && latest.length) {
      var ul = sec.querySelector('[data-pl-latest]');
      latest.forEach(function (c) { ul.appendChild(card(c)); });
      sec.hidden = false;
    }
  }).catch(function () {
    var box = root.querySelector('[data-pl-inits]');
    if (box) { box.textContent = ''; var li = el('li', 'pl-empty'); li.appendChild(document.createTextNode('The record could not be loaded just now. ')); li.appendChild(link('/projects/partners/', 'Read it on the partners page', 'pr-link')); box.appendChild(li); }
  });
})();
