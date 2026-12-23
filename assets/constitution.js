/* assets/constitution.js — /constitution/ contents rail.
 *
 * Without this script the rail is a plain nested list of links (every Article
 * shown) with a "Skip the contents" link, which is complete and usable.
 *
 * With it:
 *   - each Part has a toggle (a real button with aria-expanded) to show or
 *     hide its Articles; only the Part being read starts open, so the rail is
 *     short enough to read at a glance and rarely needs its own scrollbar;
 *   - the Article in view is marked aria-current="location" (and shown by a
 *     bar and weight, not colour alone), and its Part opens;
 *   - a focused rail link is always scrolled into view: the rail scrolls
 *     inside itself, and without this the browser could leave the focused
 *     link below the bottom of the window (measured: 108 tab stops off-screen);
 *   - following a rail link moves keyboard focus to that heading, so reading
 *     carries on from there;
 *   - on phones and tablets (under 1040px) the whole list folds behind one
 *     "Show contents" button, so the text starts near the top of the page,
 *     and it folds again once a link is followed (ADR 0115).
 */
(function () {
  'use strict';
  var nav = document.querySelector('[data-const-toc]');
  if (!nav) return;
  var parts = [].slice.call(nav.querySelectorAll('.const-toc-part'));
  var links = [].slice.call(nav.querySelectorAll('a[href^="#"]')).filter(function (a) { return !a.classList.contains('const-toc-skip'); });
  var opened = {}; /* Parts the reader opened themselves stay open */

  function setOpen(part, on) {
    var b = part.querySelector('.const-toc-tog'), list = part.querySelector('ol');
    if (!b || !list) return;
    b.setAttribute('aria-expanded', String(on));
    list.hidden = !on;
  }

  parts.forEach(function (part) {
    var b = part.querySelector('.const-toc-tog');
    if (!b) return;
    b.hidden = false;
    setOpen(part, false);
    b.addEventListener('click', function () {
      var on = b.getAttribute('aria-expanded') !== 'true';
      setOpen(part, on);
      opened[b.getAttribute('aria-controls')] = on;
    });
  });
  nav.classList.add('is-enhanced');

  /* ── Phones and tablets: the list folds behind one button ─────── */
  var all = nav.querySelector('.const-toc-all'), list = nav.querySelector('#const-toc-list');
  var narrow = window.matchMedia ? window.matchMedia('(max-width: 1039px)') : null;
  function fold(on) {
    if (!all || !list) return;
    all.setAttribute('aria-expanded', String(!on));
    all.setAttribute('aria-label', on ? 'Show contents' : 'Hide contents');
    list.hidden = on;
    nav.classList.toggle('is-folded', on);
  }
  function fit() {
    if (!all) return;
    var isNarrow = !!(narrow && narrow.matches);
    all.hidden = !isNarrow;
    fold(isNarrow);
  }
  if (all) all.addEventListener('click', function () { fold(all.getAttribute('aria-expanded') === 'true'); });
  if (narrow) { if (narrow.addEventListener) narrow.addEventListener('change', fit); else if (narrow.addListener) narrow.addListener(fit); }
  fit();

  /* ── Where the reader is ─────────────────────────────────────── */
  var targets = links.map(function (a) { return document.getElementById(decodeURIComponent(a.getAttribute('href').slice(1))); });
  var current = null;
  function mark(a) {
    if (a === current) return;
    if (current) current.removeAttribute('aria-current');
    current = a;
    if (!a) return;
    a.setAttribute('aria-current', 'location');
    var part = a.closest('.const-toc-part');
    /* The reading bar (narrow screens) names the Part being read. */
    var now = nav.querySelector('.const-toc-now'), head = part && part.querySelector('.const-toc-head > a');
    if (now) now.textContent = head ? head.textContent : a.textContent;
    parts.forEach(function (p) {
      var tog = p.querySelector('.const-toc-tog'), id = tog ? tog.getAttribute('aria-controls') : null;
      if (p === part) setOpen(p, true);
      else if (id && !opened[id]) setOpen(p, false);
    });
    /* Keep the marker visible inside the rail, without moving the page. */
    if (nav.scrollHeight > nav.clientHeight) {
      var nr = nav.getBoundingClientRect(), ar = a.getBoundingClientRect();
      if (ar.top < nr.top + 40 || ar.bottom > nr.bottom - 40) nav.scrollTop += ar.top - nr.top - nav.clientHeight / 3;
    }
  }
  /* Where the sticky header (and, on narrow screens, the reading bar) ends. */
  function barBottom() {
    var head = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--avh-head-h')) || 64;
    return narrow && narrow.matches ? head + nav.querySelector('.const-toc-top').offsetHeight : head;
  }
  function spy() {
    var line = Math.max(120, barBottom() + 40), best = null;
    for (var i = 0; i < targets.length; i++) {
      var t = targets[i];
      if (!t) continue;
      if (t.getBoundingClientRect().top - line <= 0) best = links[i]; else break;
    }
    mark(best || null);
  }
  var queued = false;
  window.addEventListener('scroll', function () {
    if (queued) return;
    queued = true;
    (window.requestAnimationFrame || setTimeout)(function () { queued = false; spy(); });
  }, { passive: true });
  spy();

  /* ── Focus always visible ────────────────────────────────────── */
  nav.addEventListener('focusin', function (e) {
    var el = e.target;
    var r = el.getBoundingClientRect(), h = window.innerHeight || document.documentElement.clientHeight;
    var nr = nav.getBoundingClientRect();
    /* A cookie notice along the bottom counts as the bottom of the window. */
    var cc = parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--av-cc-h')) || 0;
    if (r.top < Math.max(0, nr.top) || r.bottom > Math.min(h - cc, nr.bottom)) el.scrollIntoView({ block: 'nearest' });
  });

  /* ── Following a link moves focus to the heading ─────────────── */
  links.forEach(function (a, i) {
    a.addEventListener('click', function (e) {
      var t = targets[i];
      if (!t) return;
      /* Narrow: fold first, then go, or the shorter page would land the reader in the wrong place. */
      if (narrow && narrow.matches && all && !all.hidden) {
        e.preventDefault();
        var now = nav.querySelector('.const-toc-now'); if (now) now.textContent = a.closest('.const-toc-part').querySelector('.const-toc-head > a').textContent;
        fold(true);
        if (history.pushState) history.pushState(null, '', a.getAttribute('href'));
        /* Measure after the fold, and land below the fixed header (the page's scroll-padding). */
        var go = function () { window.scrollTo({ top: Math.max(0, t.getBoundingClientRect().top + window.pageYOffset - barBottom() - 16), behavior: 'instant' }); };
        go();
        /* The header can change height once the page has scrolled: settle once more. */
        (window.requestAnimationFrame || setTimeout)(function () { go(); spy(); });
      }
      setTimeout(function () {
        if (!t.hasAttribute('tabindex')) t.setAttribute('tabindex', '-1');
        t.focus({ preventScroll: true });
      }, 0);
    });
  });
})();
