/* assets/site/gallery.js — the gallery's open book (ADR 0042).
 *
 * gallery/index.php renders every album and photograph; this adds the book. An album opens in
 * a <dialog>: a title page, then the photographs two to a spread (one on a phone), turned with
 * the arrows, the arrow keys or a swipe. Turning forwards lifts the right page and lays it over
 * to the left in 3D; backwards does the opposite. Nothing turns, tilts or settles for people
 * who ask for less motion. Also: the initiative filter and the wall settling into view.
 * Everything is built with textContent; image URLs are checked as site paths or https.
 */
(function () {
  'use strict';
  var root = document.querySelector('[data-gx]');
  if (!root) return;
  root.classList.add('js');
  var still = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var phone = window.matchMedia ? matchMedia('(max-width: 759px)') : { matches: false };

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }
  function safeUrl(u) {
    u = String(u || '');
    if (/^\/(?!\/)/.test(u) || /^https:\/\//i.test(u)) return u;
    return '';
  }

  /* ── The filter ─────────────────────────────────────────────────────── */
  var chips = root.querySelectorAll('[data-gx-filter]');
  Array.prototype.forEach.call(chips, function (c) {
    c.addEventListener('click', function () {
      var want = c.getAttribute('data-gx-filter');
      Array.prototype.forEach.call(chips, function (o) { o.setAttribute('aria-pressed', o === c ? 'true' : 'false'); });
      Array.prototype.forEach.call(root.querySelectorAll('[data-gx-init]'), function (n) {
        n.hidden = want !== '' && n.getAttribute('data-gx-init') !== want;
      });
    });
  });

  /* ── The wall settles in as it scrolls into view ────────────────────── */
  var tiles = root.querySelectorAll('.gx-wall li');
  if (still || !('IntersectionObserver' in window)) {
    Array.prototype.forEach.call(tiles, function (t) { t.classList.add('is-in'); });
  } else {
    var io = new IntersectionObserver(function (es) {
      es.forEach(function (en) {
        if (!en.isIntersecting) return;
        var t = en.target, sib = Array.prototype.indexOf.call(t.parentNode.children, t) % 3;
        t.style.transitionDelay = (sib * 90) + 'ms';
        t.classList.add('is-in');
        io.unobserve(t);
      });
    }, { rootMargin: '0px 0px -8% 0px' });
    Array.prototype.forEach.call(tiles, function (t) { io.observe(t); });
  }

  /* ── The book ───────────────────────────────────────────────────────── */
  var data = [];
  try { data = JSON.parse((document.getElementById('gx-data') || {}).textContent || '[]'); } catch (e) { data = []; }
  var dlg = root.querySelector('[data-gx-dialog]');
  if (!dlg || typeof dlg.showModal !== 'function' || !data.length) return;
  var byKey = {};
  data.forEach(function (a, i) { a.i = i; byKey[a.key] = a; });
  var spread = dlg.querySelector('[data-gx-spread]'), title = dlg.querySelector('[data-gx-dlg-title]');
  var prevB = dlg.querySelector('[data-gx-prev]'), nextB = dlg.querySelector('[data-gx-next]'), pageno = dlg.querySelector('[data-gx-pageno]');
  var album = null, pages = [], at = 0, busy = false, opener = null;

  function pagesOf(a) {
    var out = [{ t: 'title' }];
    (a.photos || []).forEach(function (p) { if (safeUrl(p.url)) out.push({ t: 'photo', p: p }); });
    out.push({ t: 'end' });
    if (out.length % 2) out.push({ t: 'blank' });
    return out;
  }
  function per() { return phone.matches ? 1 : 2; }

  function page(i, side) {
    var p = pages[i], n = el('div', 'gx-page gx-page--' + side);
    if (!p) { n.className += ' gx-page--blank'; return n; }
    if (p.t === 'title') {
      n.className += ' gx-page--title';
      n.appendChild(el('p', 'gx-pt-kick', album.initiative));
      n.appendChild(el('h3', '', album.title));
      n.appendChild(el('hr', 'gx-pt-rule'));
      var meta = [album.date, album.place].filter(Boolean).join(' · ');
      if (meta) n.appendChild(el('p', '', meta));
      if (album.blurb) n.appendChild(el('p', '', album.blurb));
      var count = (album.photos || []).length;
      n.appendChild(el('p', '', count + ' photograph' + (count === 1 ? '' : 's')));
      if (safeUrl(album.record)) {
        var a = el('a', '', 'Read the project record →');
        a.href = safeUrl(album.record);
        n.appendChild(el('p')).appendChild(a);
      }
    } else if (p.t === 'photo') {
      var f = el('figure', 'gx-page-pic'), img = el('img');
      img.src = safeUrl(p.p.url); img.alt = p.p.alt || p.p.caption || ''; img.decoding = 'async';
      f.appendChild(img);
      if (p.p.caption) f.appendChild(el('figcaption', '', p.p.caption));
      n.appendChild(f);
    } else if (p.t === 'end') {
      n.className += ' gx-page--end';
      n.appendChild(el('p', '', 'The end of this album'));
      var nxt = data[(album.i + 1) % data.length];
      if (nxt && nxt !== album) {
        var b = el('button', '', 'Open the next album: ' + nxt.title);
        b.type = 'button';
        b.addEventListener('click', function () { show(nxt, 0); });
        n.appendChild(b);
      }
    } else n.className += ' gx-page--blank';
    if (i > 0 && p.t !== 'blank') n.appendChild(el('span', 'gx-page-no', String(i)));
    return n;
  }

  function draw(dir) {
    spread.textContent = '';
    if (per() === 1) {
      var one = page(at, 'r');
      if (dir && !still) { one.classList.add('is-new'); if (dir < 0) one.classList.add('is-back-dir'); }
      spread.appendChild(one);
    } else {
      spread.appendChild(page(at, 'l'));
      spread.appendChild(page(at + 1, 'r'));
    }
    label();
    preload(at + per() * 2);
  }
  function label() {
    var last = pages.length - per();
    prevB.disabled = at <= 0;
    nextB.disabled = at >= last;
    var shown = per() === 1 ? 'Page ' + (at + 1) : 'Pages ' + (at + 1) + ' and ' + (at + 2);
    pageno.textContent = shown + ' of ' + pages.length;
  }
  function preload(upto) {
    for (var i = at; i < Math.min(upto, pages.length); i++) {
      if (pages[i] && pages[i].t === 'photo') { var im = new Image(); im.src = safeUrl(pages[i].p.url); }
    }
  }

  function turn(dir) {
    if (busy || !album) return;
    var step = per(), to = at + dir * step;
    if (to < 0 || to > pages.length - step) return;
    if (step === 1 || still) { at = to; draw(dir); return; }
    /* Two-page turn: under the leaf, the spread shows the page that stays and the page that
       will be uncovered; the leaf carries the page leaving on its front and the page arriving
       on its back. */
    busy = true;
    var from = at;
    spread.textContent = '';
    var leaf = el('div', 'gx-leaf ' + (dir > 0 ? 'gx-leaf--next' : 'gx-leaf--prev'));
    if (dir > 0) {
      spread.appendChild(page(from, 'l'));
      spread.appendChild(page(to + 1, 'r'));
      leaf.appendChild(page(from + 1, 'r'));
      var back = page(to, 'l'); back.classList.add('is-back'); leaf.appendChild(back);
    } else {
      spread.appendChild(page(to, 'l'));
      spread.appendChild(page(from + 1, 'r'));
      leaf.appendChild(page(from, 'l'));
      var back2 = page(to + 1, 'r'); back2.classList.add('is-back'); leaf.appendChild(back2);
    }
    spread.appendChild(leaf);
    at = to;
    label();
    var done = false;
    function finish() { if (done) return; done = true; busy = false; draw(0); }
    leaf.addEventListener('transitionend', finish);
    setTimeout(finish, 1200);
    requestAnimationFrame(function () { requestAnimationFrame(function () { leaf.classList.add('is-turning'); }); });
  }

  function show(a, start) {
    album = a; pages = pagesOf(a); at = start || 0; busy = false;
    title.textContent = a.title;
    draw(0);
  }
  function open(key, from) {
    var a = byKey[key];
    if (!a) return false;
    opener = from || null;
    show(a, 0);
    dlg.showModal();
    nextB.focus();
    return true;
  }

  Array.prototype.forEach.call(root.querySelectorAll('[data-gx-open]'), function (n) {
    n.hidden = false;
    n.addEventListener('click', function (ev) {
      if (open(n.getAttribute('data-gx-open'), n)) ev.preventDefault();
    });
  });
  dlg.querySelector('[data-gx-close]').addEventListener('click', function () { dlg.close(); });
  dlg.addEventListener('close', function () { spread.textContent = ''; if (opener && opener.focus) opener.focus(); });
  dlg.addEventListener('click', function (ev) { if (ev.target === dlg) dlg.close(); });
  prevB.addEventListener('click', function () { turn(-1); });
  nextB.addEventListener('click', function () { turn(1); });
  dlg.addEventListener('keydown', function (ev) {
    if (ev.key === 'ArrowRight') { ev.preventDefault(); turn(1); }
    else if (ev.key === 'ArrowLeft') { ev.preventDefault(); turn(-1); }
  });
  var sx = null;
  spread.addEventListener('pointerdown', function (ev) { sx = ev.clientX; });
  spread.addEventListener('pointerup', function (ev) {
    if (sx === null) return;
    var dx = ev.clientX - sx; sx = null;
    if (Math.abs(dx) > 40) turn(dx < 0 ? 1 : -1);
  });
  if (phone.addEventListener) phone.addEventListener('change', function () {
    if (!dlg.open) return;
    if (per() === 2 && at % 2) at -= 1;
    draw(0);
  });
})();
