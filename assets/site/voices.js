/* assets/site/voices.js — the homepage wall, in motion (ADR 0042).
   [data-vx] is filled from /testimonials/feed.php?for=wall:
     - the feature: one testimony at a time beside a photograph, turning every 8 s;
     - two rails, words one way and photographs the other, looping (the clones are hidden from
       screen readers and the keyboard);
     - Google's rating as a chip, when the Places key is set.
   Motion stops with "Pause motion" (remembered on this device), on hover and keyboard focus,
   and never starts for prefers-reduced-motion (WCAG 2.2.2). Words go in as text, never HTML.
   What the page already holds stays if the feed fails. */
(function () {
  'use strict';
  var root = document.querySelector('[data-vx]');
  if (!root || !window.fetch) return;
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var TURN = 8000, KEY = 'av.motion';
  var paused = false;
  try { paused = localStorage.getItem(KEY) === 'off'; } catch (e) {}

  function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }
  function safeUrl(u, local) {
    u = String(u || '');
    if (/^https:\/\/[^\s"<>]+$/.test(u)) return u;
    if (local && /^\/[A-Za-z0-9._~%\/()\-]+$/.test(u) && u.indexOf('//') !== 0) return u;
    return '';
  }
  function stars(n) {
    var s = el('span', 'tm-stars-show'); s.setAttribute('role', 'img'); s.setAttribute('aria-label', n + ' out of 5 stars');
    s.appendChild(document.createTextNode('★★★★★'.slice(0, n)));
    if (n < 5) s.appendChild(el('span', 'tm-off', '★★★★★'.slice(0, 5 - n)));
    return s;
  }
  function initials(name) { return String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(function (p) { return p.charAt(0).toUpperCase(); }).join(''); }
  function who(cls, t) {
    var p = el(cls === 'vx-by' ? 'figcaption' : 'p', cls), ini = el('span', 'tm-ini', initials(t.name)); ini.setAttribute('aria-hidden', 'true');
    var tx = el('span'); tx.appendChild(el('b', '', t.name)); if (t.line || t.relation) tx.appendChild(document.createTextNode(t.line || t.relation));
    if (cls === 'vx-by' && t.rating > 0) tx.appendChild(stars(t.rating));
    p.appendChild(ini); p.appendChild(tx); return p;
  }
  function clip(s, n) { s = String(s || ''); return s.length <= n ? s : s.slice(0, n).replace(/\s+\S*$/, '') + '…'; }

  var words = root.querySelector('[data-vx-words]'), pic = root.querySelector('[data-vx-pic]');
  var nav = root.querySelector('[data-vx-nav]'), count = root.querySelector('[data-vx-count]'), bar = root.querySelector('[data-vx-bar]');
  var pauseBtn = root.querySelector('[data-vx-pause]'), pauseT = root.querySelector('[data-vx-pause-t]');
  var items = [], pics = [], at = 0, timer = 0;

  /* ── The feature ── */
  function show(i, user) {
    if (!items.length) return;
    at = (i + items.length) % items.length;
    var t = items[at];
    var box = el('div', 'vx-feature-words vx-swap'); box.setAttribute('data-vx-words', '');
    if (t.about && t.about.name) box.appendChild(el('p', 'vx-kicker', 'About ' + t.about.name));
    var q = el('blockquote', 'vx-quote'); q.appendChild(el('p', '', clip(t.body, 320))); box.appendChild(q);
    box.appendChild(who('vx-by', t));
    words.replaceWith(box); words = box;
    if (pics.length) {
      var p = pics[at % pics.length], src = safeUrl(p.url, true);
      if (src) {
        var holder = el('div', 'vx-feature-pic'); holder.setAttribute('data-vx-pic', '');
        var im = el('img', 'vx-swap'); im.src = src; im.alt = p.alt || p.caption || ''; im.decoding = 'async';
        holder.appendChild(im); pic.replaceWith(holder); pic = holder;
      }
    }
    count.textContent = (at + 1) + ' of ' + items.length;
    count.setAttribute('aria-live', user ? 'polite' : 'off');
    run();
  }
  function run() {
    clearTimeout(timer);
    bar.classList.remove('is-run'); void bar.offsetWidth;
    if (reduce || paused || items.length < 2) return;
    bar.classList.add('is-run');
    timer = setTimeout(function () { show(at + 1, false); }, TURN);
  }
  root.querySelector('[data-vx-prev]').addEventListener('click', function () { show(at - 1, true); });
  root.querySelector('[data-vx-next]').addEventListener('click', function () { show(at + 1, true); });
  /* Hovering or focusing the feature holds it, so nobody loses the words mid-sentence. */
  var feature = root.querySelector('[data-vx-feature]'), held = false;
  function hold(on) { if (held === on) return; held = on; if (on) { clearTimeout(timer); bar.style.animationPlayState = 'paused'; } else { bar.style.animationPlayState = ''; if (!paused) run(); } }
  feature.addEventListener('mouseenter', function () { hold(true); });
  feature.addEventListener('mouseleave', function () { hold(false); });
  feature.addEventListener('focusin', function () { hold(true); });
  feature.addEventListener('focusout', function (e) { if (!feature.contains(e.relatedTarget)) hold(false); });

  /* ── The rails ── */
  function fill(rail, nodes, speed) {
    var track = rail.querySelector('.vx-track');
    if (nodes) { track.textContent = ''; nodes.forEach(function (n) { track.appendChild(n); }); }
    if (!track.children.length) return;
    rail.hidden = false;
    if (reduce) return;
    Array.prototype.slice.call(track.children).forEach(function (n) {   /* the loop's second half */
      var c = n.cloneNode(true); c.setAttribute('aria-hidden', 'true'); c.setAttribute('inert', '');
      Array.prototype.forEach.call(c.querySelectorAll('a,button'), function (a) { a.tabIndex = -1; });
      track.appendChild(c);
    });
    var set = function () { track.style.setProperty('--vx-dur', Math.max(30, Math.round(track.scrollWidth / 2 / speed)) + 's'); };
    set(); window.addEventListener('load', set);
  }
  function card(t) {
    var li = el('li'), c = el('article', 'vx-card');
    if (t.rating > 0) c.appendChild(stars(t.rating));
    var q = el('blockquote', 'tm-quote'); q.appendChild(el('p', '', t.body)); c.appendChild(q);
    c.appendChild(who('tm-who', t)); li.appendChild(c); return li;
  }
  function picture(p) {
    var u = safeUrl(p.url, true); if (!u) return null;
    var li = el('li'), f = el('figure', 'vx-pic'), im = el('img');
    im.src = u; im.alt = p.alt || p.caption || 'Afrovanguard at work'; im.loading = 'lazy'; im.decoding = 'async';
    im.addEventListener('error', function () { li.remove(); });
    f.appendChild(im); if (p.caption) f.appendChild(el('figcaption', '', p.caption)); li.appendChild(f); return li;
  }

  /* ── Pause ── */
  function setPaused(on, save) {
    paused = on;
    root.classList.toggle('is-paused', on);
    pauseBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
    pauseT.textContent = on ? 'Play motion' : 'Pause motion';
    if (save) { try { localStorage.setItem(KEY, on ? 'off' : 'on'); } catch (e) {} }
    if (on) { clearTimeout(timer); bar.classList.remove('is-run'); } else run();
  }
  pauseBtn.addEventListener('click', function () { setPaused(!paused, true); });

  function start() {
    if (reduce) return;
    root.classList.add('is-moving');
    pauseBtn.hidden = false;
    setPaused(paused, false);
  }

  fetch('/testimonials/feed.php?for=wall', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (d) {
      if (!d || !d.ok) { fill(root.querySelector('[data-vx-rail="pics"]'), null, 30); start(); return; }
      pics = (d.pictures || []).filter(function (p) { return safeUrl(p.url, true); });
      var t = (d.testimonies || []).filter(function (x) { return x && x.body; });
      var g = d.google;
      if (g && g.reviews) g.reviews.forEach(function (r) { if (r.body) t.push({ name: r.name, line: 'Review on Google', body: r.body, rating: r.rating }); });
      /* The feature takes the ones that read well large: not too short, not too long. */
      items = t.filter(function (x) { return x.body.length >= 40 && x.body.length <= 420; }).slice(0, 8);
      if (!items.length) items = t.slice(0, 8);
      if (items.length) { nav.hidden = items.length < 2; show(0, false); }
      if (t.length > 1) fill(root.querySelector('[data-vx-rail="words"]'), t.map(card), 36);
      var pn = pics.map(picture).filter(Boolean);
      fill(root.querySelector('[data-vx-rail="pics"]'), pn.length ? pn : null, 28);
      if (g && g.count > 0) {
        var chip = root.querySelector('[data-vx-google]'), u = safeUrl(g.url, false);
        var a = el(u ? 'a' : 'div', 'vx-google'); if (u) { a.href = u; a.target = '_blank'; a.rel = 'noopener'; }
        a.appendChild(el('b', '', Number(g.rating).toFixed(1)));
        var tx = el('span'); tx.appendChild(stars(Math.round(g.rating))); tx.appendChild(el('span', '', ' ' + g.count + ' Google review' + (g.count === 1 ? '' : 's')));
        a.appendChild(tx); chip.replaceWith(a);
      }
      start();
    })
    .catch(function () { fill(root.querySelector('[data-vx-rail="pics"]'), null, 30); start(); });
})();
