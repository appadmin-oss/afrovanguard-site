/* assets/site/gallery.js — the gallery's album viewer (ADR 0042).
 *
 * gallery/index.php renders every album and photograph; this adds the viewer. An album opens
 * full screen in a modal <dialog>, like a photo book: first its cover (the cover photograph,
 * title, date, place, story and the photo count), then each photograph whole (object-fit:
 * contain, never cropped) over a soft, darkened blur of itself, with its caption, a counter, a
 * progress line and a filmstrip that follows along; at the end, the next album. Arrows, arrow
 * keys, Home/End, a swipe, the filmstrip, or a slideshow the reader starts and can pause.
 *
 * Robustness: every move builds the new slide, retires the old one and removes anything older
 * at once, so rapid clicks never stack slides; animations use the Web Animations API with no
 * lasting fill on the incoming slide, and a timer removes a retired slide even if its animation
 * never reports finishing. Nothing moves for people who ask for less motion (instant swaps).
 * Everything is built with textContent; image and link URLs are checked as site paths or https.
 * Also: the initiative filter and the wall settling into view.
 */
(function () {
  'use strict';
  var root = document.querySelector('[data-gx]');
  if (!root) return;
  root.classList.add('js');
  var still = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var EASE = 'cubic-bezier(.2,.7,.2,1)';
  var SLIDESHOW_MS = 4500;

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
  function each(list, fn) { Array.prototype.forEach.call(list, fn); }
  function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }
  /* Tell CSS a picture's shape and size, so it can fill the space without cropping or blurring past 2x. */
  function fit(im, on) {
    if (!im.naturalWidth || !im.naturalHeight) return;
    on = on || im;
    on.style.setProperty('--ar', String(im.naturalWidth / im.naturalHeight));
    on.style.setProperty('--nw', im.naturalWidth + 'px');
  }
  function canAnimate(n) { return !still && typeof n.animate === 'function'; }

  /* ── The filter ─────────────────────────────────────────────────────── */
  var chips = root.querySelectorAll('[data-gx-filter]');
  each(chips, function (c) { c.hidden = false; });   // filtering needs script; without it every album shows
  /* An album's rows: a photo whose size the server could not read (a remote file) takes its
     real shape once it loads, so the row stays justified and nothing is cropped. */
  each(root.querySelectorAll('.gx-ph img'), function (im) {
    var set = function () { if (im.naturalWidth && im.naturalHeight) im.closest('.gx-ph').style.setProperty('--r', (im.naturalWidth / im.naturalHeight).toFixed(4)); };
    if (im.complete) set(); else im.addEventListener('load', set, { once: true });
  });
  each(chips, function (c) {
    c.addEventListener('click', function () {
      var want = c.getAttribute('data-gx-filter');
      each(chips, function (o) { o.setAttribute('aria-pressed', o === c ? 'true' : 'false'); });
      each(root.querySelectorAll('[data-gx-init]'), function (n) {
        n.hidden = want !== '' && n.getAttribute('data-gx-init') !== want;
      });
    });
  });

  /* ── The wall settles in as it scrolls into view ────────────────────── */
  var tiles = root.querySelectorAll('.gx-wall li');
  if (still || !('IntersectionObserver' in window)) {
    each(tiles, function (t) { t.classList.add('is-in'); });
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
    each(tiles, function (t) { io.observe(t); });
  }

  /* ── The viewer ─────────────────────────────────────────────────────── */
  var data = [];
  try { data = JSON.parse((document.getElementById('gx-data') || {}).textContent || '[]'); } catch (e) { data = []; }
  var dlg = root.querySelector('[data-gx-dialog]');
  if (!dlg || typeof dlg.showModal !== 'function' || !Array.isArray(data) || !data.length) return;

  var byKey = {};
  data.forEach(function (a, i) {
    a.i = i;
    /* Keep each photo's place in the album (the wall's data-gx-at) next to the safe list. */
    a.safe = [];
    a.map = {};
    (a.photos || []).forEach(function (p, k) { if (safeUrl(p.url)) { a.map[k] = a.safe.length; a.safe.push(p); } });
    byKey[a.key] = a;
  });

  function q(sel) { return dlg.querySelector(sel); }
  var stage = q('[data-gx-stage]'), bg = q('[data-gx-bg]'), strip = q('[data-gx-strip]');
  var title = q('[data-gx-dlg-title]'), kick = q('[data-gx-kick]'), count = q('[data-gx-count]');
  var cap = q('[data-gx-cap]'), live = q('[data-gx-live]'), bar = q('[data-gx-progress]');
  var prevB = q('[data-gx-prev]'), nextB = q('[data-gx-next]'), closeB = q('[data-gx-close]');
  var playB = q('[data-gx-play]'), playL = q('[data-gx-play-label]');

  /* pos 0 is the cover, 1..n the photographs, n+1 the end page. */
  var album = null, pos = 0, cur = null, opener = null, timer = 0, playing = false;
  function n() { return album ? album.safe.length : 0; }
  function last() { return n() + 1; }

  /* Slides. */
  function coverSlide(a) {
    var s = el('section', 'gx-v-slide gx-v-coverpage');
    s.setAttribute('aria-label', 'Album cover');
    var art = el('div', 'gx-v-cover-art');
    var book = el('div', 'gx-v-cover-book');
    var src = safeUrl(a.cover) || (a.safe[0] ? safeUrl(a.safe[0].url) : '');
    if (src) {
      var im = el('img'); im.alt = ''; im.decoding = 'async';
      var sized = function () { fit(im, book); };
      im.addEventListener('load', sized);
      im.src = src; if (im.complete) sized();
      book.appendChild(im);
    }
    art.appendChild(book);
    s.appendChild(art);
    var t = el('div', 'gx-v-cover-txt');
    if (a.initiative) t.appendChild(el('p', 'gx-v-cover-kick', a.initiative));
    t.appendChild(el('h3', 'gx-v-cover-h', a.title));
    t.appendChild(el('span', 'gx-v-rule'));
    var meta = [a.date, a.place].filter(Boolean).join(' · ');
    if (meta) t.appendChild(el('p', 'gx-v-cover-meta', meta));
    if (a.blurb) t.appendChild(el('p', 'gx-v-cover-blurb', a.blurb));
    t.appendChild(el('p', 'gx-v-cover-n', plural(a.safe.length, 'photograph', 'photographs')));
    var acts = el('div', 'gx-v-acts');
    if (a.safe.length) {
      var go1 = el('button', 'gx-v-cta', 'Start album');
      go1.type = 'button';
      go1.setAttribute('data-gx-start', '');
      go1.appendChild(el('span', 'gx-v-cta-arr', '→')).setAttribute('aria-hidden', 'true');
      go1.addEventListener('click', function () { go(1); });
      acts.appendChild(go1);
    }
    if (safeUrl(a.record)) {
      var r = el('a', 'gx-v-ghost', 'Read the project record');
      r.href = safeUrl(a.record);
      acts.appendChild(r);
    }
    t.appendChild(acts);
    s.appendChild(t);
    return s;
  }
  function photoSlide(p, k) {
    var s = el('figure', 'gx-v-slide gx-v-photo');
    var im = el('img', 'gx-v-img');
    im.alt = p.alt || p.caption || '';
    im.decoding = 'async';
    function ready() { fit(im); s.classList.add('is-loaded'); }
    im.addEventListener('load', ready);
    im.addEventListener('error', function () {
      s.classList.add('is-broken');
      s.appendChild(el('p', 'gx-v-broken', 'This photograph could not be loaded.'));
    });
    im.src = safeUrl(p.url);
    if (im.complete && im.naturalWidth) ready();
    s.appendChild(im);
    s.setAttribute('aria-label', 'Photo ' + k + ' of ' + n());
    return s;
  }
  function endSlide(a) {
    var s = el('section', 'gx-v-slide gx-v-endpage');
    s.setAttribute('aria-label', 'End of album');
    var box = el('div', 'gx-v-end-in');
    box.appendChild(el('p', 'gx-v-cover-kick', 'End of album'));
    box.appendChild(el('h3', 'gx-v-end-h', a.title));
    box.appendChild(el('p', 'gx-v-cover-meta', plural(a.safe.length, 'photograph', 'photographs')));
    var acts = el('div', 'gx-v-acts');
    var again = el('button', 'gx-v-ghost', 'Go back to the cover');
    again.type = 'button';
    again.addEventListener('click', function () { go(0); });
    acts.appendChild(again);
    box.appendChild(acts);
    var nxt = data.length > 1 ? data[(a.i + 1) % data.length] : null;
    if (nxt && nxt !== a) {
      var card = el('button', 'gx-v-nextalb');
      card.type = 'button';
      var src = safeUrl(nxt.cover);
      if (src) { var im = el('img'); im.src = src; im.alt = ''; im.loading = 'lazy'; card.appendChild(im); }
      var tx = el('span', 'gx-v-nextalb-tx');
      tx.appendChild(el('span', 'gx-v-nextalb-k', 'Open next album'));
      tx.appendChild(el('span', 'gx-v-nextalb-t', nxt.title));
      card.appendChild(tx);
      card.appendChild(el('span', 'gx-v-cta-arr', '→')).setAttribute('aria-hidden', 'true');
      card.addEventListener('click', function () { show(nxt, 0, true); });
      box.appendChild(card);
    }
    s.appendChild(box);
    return s;
  }
  function slideFor(p) {
    if (p === 0) return coverSlide(album);
    if (p > n()) return endSlide(album);
    return photoSlide(album.safe[p - 1], p);
  }
  function bgFor(p) {
    if (p >= 1 && p <= n()) return safeUrl(album.safe[p - 1].url);
    return safeUrl(album.cover) || (album.safe[0] ? safeUrl(album.safe[0].url) : '');
  }

  /* The blurred backdrop: a new layer fades in over the old, the old is removed after. */
  function setBg(url) {
    var old = bg.querySelectorAll('img');
    var top = old.length ? old[old.length - 1] : null;
    if (top && top.getAttribute('src') === url) return;
    for (var i = 0; i < old.length - 1; i++) bg.removeChild(old[i]);
    if (!url) { if (top) bg.removeChild(top); return; }
    var im = el('img');
    im.alt = '';
    im.src = url;
    bg.appendChild(im);
    if (!top) return;
    if (canAnimate(im)) {
      im.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 700, easing: 'ease' });
      setTimeout(function () { if (top.parentNode) top.parentNode.removeChild(top); }, 760);
    } else top.parentNode.removeChild(top);
  }

  /* Retire a slide: inert at once, gone after its exit (or the timer, whichever is first). */
  function retire(s, dir, fromX) {
    s.classList.add('is-leaving');
    s.setAttribute('aria-hidden', 'true');
    s.inert = true;
    var gone = function () { if (s.parentNode) s.parentNode.removeChild(s); };
    if (!canAnimate(s)) { gone(); return; }
    var from = fromX ? 'translateX(' + fromX + 'px)' : 'none';
    var frames;
    if (s.classList.contains('gx-v-coverpage') && dir > 0) {
      /* The cover opens like a book: it swings away on its spine. */
      s.style.transformOrigin = 'left center';
      frames = [{ opacity: 1, transform: 'perspective(1800px) ' + (fromX ? 'translateX(' + fromX + 'px)' : 'rotateY(0deg)') },
                { opacity: 0, transform: 'perspective(1800px) rotateY(-50deg) translateX(-3%)', offset: .6 },
                { opacity: 0, transform: 'perspective(1800px) rotateY(-62deg) translateX(-4%)' }];
    } else {
      frames = [{ opacity: 1, transform: from }, { opacity: 0, transform: 'translateX(' + (-dir * 5) + '%) scale(.97)' }];
    }
    try {
      var an = s.animate(frames, { duration: 480, easing: EASE, fill: 'forwards' });
      if (an.finished) an.finished.then(gone, gone);
    } catch (e) { gone(); return; }
    setTimeout(gone, 650);
  }

  function go(to, opt) {
    if (!album) return;
    opt = opt || {};
    to = Math.max(0, Math.min(last(), to));
    if (to === pos && cur && !opt.force) return;
    var dir = to > pos ? 1 : -1;
    /* Anything still leaving from earlier moves goes now: never more than two slides. */
    each(stage.querySelectorAll('.gx-v-slide.is-leaving'), function (s) { s.parentNode.removeChild(s); });
    var hadFocus = cur && cur.contains(document.activeElement);
    var s = slideFor(to);
    stage.insertBefore(s, prevB);
    if (cur) {
      if (opt.instant) { if (cur.parentNode) cur.parentNode.removeChild(cur); }
      else retire(cur, dir, opt.fromX || 0);
    }
    if (cur && !opt.instant && canAnimate(s)) {
      var start = to === 1 && pos === 0 ? 'translateX(0) scale(.94)' : 'translateX(' + (dir * 6) + '%) scale(.98)';
      try { s.animate([{ opacity: 0, transform: start }, { opacity: 1, transform: 'none' }], { duration: 560, easing: EASE }); } catch (e) { /* shown as is */ }
    }
    cur = s;
    pos = to;
    sync();
    var lost = document.activeElement;
    if (hadFocus || ((lost === nextB || lost === prevB) && (lost.disabled || !lost.offsetParent))) {
      var to2 = [nextB, prevB, closeB].filter(function (b) { return !b.disabled && b.offsetParent; })[0] || closeB;
      to2.focus({ preventScroll: true });
    }
    preload();
    if (playing) schedule();
  }

  function sync() {
    var k = n();
    dlg.setAttribute('data-at', pos === 0 ? 'cover' : pos > k ? 'end' : 'photo');
    prevB.disabled = pos <= 0;
    nextB.disabled = pos >= last();
    prevB.setAttribute('aria-label', pos === 1 ? 'Show the cover' : 'Previous photo');
    nextB.setAttribute('aria-label', pos === k ? 'Show the end of the album' : pos === 0 ? 'Show the first photo' : 'Next photo');
    var p = pos >= 1 && pos <= k ? album.safe[pos - 1] : null;
    count.textContent = p ? pos + ' / ' + k : pos === 0 ? plural(k, 'photo', 'photos') : 'The end';
    cap.textContent = p ? (p.caption || '') : '';
    cap.hidden = !(p && p.caption);
    live.textContent = p ? 'Photo ' + pos + ' of ' + k + (p.caption ? '. ' + p.caption : '') : pos === 0 ? 'Album cover' : 'End of album';
    bar.style.transform = 'scaleX(' + (k ? Math.min(1, Math.max(0, pos) / (k + 1)) : 0) + ')';
    setBg(bgFor(pos));
    var current = null;
    each(strip.children, function (b, i) {
      var on = i === pos;
      if (on) { b.setAttribute('aria-current', 'true'); current = b; } else b.removeAttribute('aria-current');
    });
    if (current) {
      var left = current.offsetLeft - (strip.clientWidth - current.offsetWidth) / 2;
      try { strip.scrollTo({ left: left, behavior: still ? 'auto' : 'smooth' }); } catch (e) { strip.scrollLeft = left; }
    }
  }
  function preload() {
    [pos + 1, pos + 2, pos - 1].forEach(function (p) {
      if (p >= 1 && p <= n()) { var im = new Image(); im.decoding = 'async'; im.src = safeUrl(album.safe[p - 1].url); }
    });
  }

  function buildStrip() {
    strip.textContent = '';
    var items = [{ url: album.cover, label: 'Show the cover', cover: true }].concat(album.safe.map(function (p, i) {
      return { url: p.url, label: 'Show photo ' + (i + 1) + ' of ' + album.safe.length };
    }));
    items.forEach(function (it, i) {
      var b = el('button', 'gx-v-thumb' + (it.cover ? ' gx-v-thumb--cover' : ''));
      b.type = 'button';
      b.setAttribute('aria-label', it.label);
      var src = safeUrl(it.url);
      if (src) { var im = el('img'); im.src = src; im.alt = ''; im.loading = 'lazy'; im.decoding = 'async'; b.appendChild(im); }
      if (it.cover) b.appendChild(el('span', 'gx-v-thumb-tag', 'Cover')).setAttribute('aria-hidden', 'true');
      b.addEventListener('click', function () { go(i); });
      strip.appendChild(b);
    });
  }

  function show(a, start, animate) {
    var had = !!cur;
    album = a;
    title.textContent = a.title;
    kick.textContent = [a.initiative, a.date].filter(Boolean).join(' · ');
    playB.hidden = a.safe.length < 2;
    buildStrip();
    pos = start === 0 ? -1 : 0; /* force a move to start */
    if (animate && had) { pos = -1; go(start, { force: true }); }
    else { go(start, { instant: true, force: true }); }
    if (start === 0) { var b = cur && cur.querySelector('[data-gx-start]'); if (b) b.focus({ preventScroll: true }); }
  }

  function open(key, at, from) {
    var a = byKey[key];
    if (!a) return false;
    opener = from || null;
    stage.querySelectorAll('.gx-v-slide').forEach(function (s) { s.parentNode.removeChild(s); });
    bg.textContent = '';
    cur = null;
    var start = 0;
    if (at != null && at !== '' && a.map[+at] != null) start = a.map[+at] + 1;
    dlg.showModal();
    show(a, start, false);
    if (start !== 0) (nextB.disabled ? closeB : nextB).focus({ preventScroll: true });
    return true;
  }

  /* The slideshow: started by the reader, paused by the reader, the end, or closing. */
  function schedule() {
    clearTimeout(timer);
    playB.classList.remove('is-ticking');
    void playB.offsetWidth; /* restart the button's progress ring */
    playB.classList.add('is-ticking');
    timer = setTimeout(function () {
      if (!playing || !dlg.open) return;
      if (pos >= n()) { setPlaying(false); go(last()); return; }
      go(pos + 1);
    }, SLIDESHOW_MS);
  }
  function setPlaying(on) {
    playing = !!on;
    clearTimeout(timer);
    playB.setAttribute('aria-pressed', playing ? 'true' : 'false');
    playL.textContent = playing ? 'Pause slideshow' : 'Play slideshow';
    playB.classList.toggle('is-playing', playing);
    playB.classList.remove('is-ticking');
    if (playing) {
      if (pos === 0 || pos > n()) go(1, { force: pos > n() });
      schedule();
    }
  }
  playB.addEventListener('click', function () { setPlaying(!playing); });
  document.addEventListener('visibilitychange', function () { if (document.hidden && playing) setPlaying(false); });

  /* Wiring. */
  each(root.querySelectorAll('[data-gx-open]'), function (b) {
    b.hidden = false;
    b.addEventListener('click', function (ev) {
      if (open(b.getAttribute('data-gx-open'), b.getAttribute('data-gx-at'), b)) {
        ev.preventDefault();
        if (b.hasAttribute('data-gx-autoplay') && !playB.hidden) setPlaying(true);   // "Play as a slideshow": the reader asked for it
      }
    });
  });
  closeB.addEventListener('click', function () { dlg.close(); });
  dlg.addEventListener('close', function () {
    setPlaying(false);
    each(stage.querySelectorAll('.gx-v-slide'), function (s) { s.parentNode.removeChild(s); });
    bg.textContent = '';
    strip.textContent = '';
    cur = null; album = null;
    if (opener && opener.focus) opener.focus();
  });
  prevB.addEventListener('click', function () { go(pos - 1); });
  nextB.addEventListener('click', function () { go(pos + 1); });
  document.addEventListener('keydown', function (ev) {
    if (!dlg.open || !album || ev.altKey || ev.ctrlKey || ev.metaKey || ev.defaultPrevented) return;
    var k = ev.key;
    if (k === 'ArrowRight') go(pos + 1);
    else if (k === 'ArrowLeft') go(pos - 1);
    else if (k === 'Home') go(0);
    else if (k === 'End') go(Math.max(1, n()));
    else return;
    ev.preventDefault();
  });

  /* Swipe: the slide follows the finger; past a threshold it turns, otherwise it settles back. */
  var drag = null;
  stage.addEventListener('pointerdown', function (ev) {
    if (!cur || ev.button > 0) return;
    if (ev.pointerType === 'mouse' && ev.target.closest('button, a')) return;
    drag = { x: ev.clientX, y: ev.clientY, dx: 0, on: false, s: cur };
  });
  stage.addEventListener('pointermove', function (ev) {
    if (!drag) return;
    var dx = ev.clientX - drag.x, dy = ev.clientY - drag.y;
    if (!drag.on) {
      if (Math.abs(dx) < 10 || Math.abs(dx) < Math.abs(dy)) { if (Math.abs(dy) > 14) drag = null; return; }
      drag.on = true;
    }
    if ((dx > 0 && pos <= 0) || (dx < 0 && pos >= last())) dx *= 0.25;
    drag.dx = dx;
    if (!still && drag.s === cur) drag.s.style.transform = 'translateX(' + dx + 'px)';
  });
  function endDrag() {
    if (!drag) return;
    var d = drag; drag = null;
    if (!d.on) return;
    dragEnded = Date.now();
    var s = d.s, dx = d.dx;
    if (s !== cur) return;
    s.style.transform = '';
    var to = dx < 0 ? pos + 1 : pos - 1;
    if (Math.abs(dx) > 60 && to >= 0 && to <= last()) { go(to, { fromX: dx }); return; }
    if (canAnimate(s) && dx) s.animate([{ transform: 'translateX(' + dx + 'px)' }, { transform: 'none' }], { duration: 260, easing: EASE });
  }
  /* A drag that ends over a button is not a click on it. */
  var dragEnded = 0;
  stage.addEventListener('click', function (e) {
    if (Date.now() - dragEnded < 350) { e.stopPropagation(); e.preventDefault(); }
  }, true);
  stage.addEventListener('pointerup', endDrag);
  stage.addEventListener('pointercancel', function () { if (drag && drag.s) drag.s.style.transform = ''; drag = null; });
  stage.addEventListener('pointerleave', function (ev) { if (ev.pointerType === 'mouse') endDrag(); });
})();
