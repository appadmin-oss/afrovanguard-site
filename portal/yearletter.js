/* portal/yearletter.js — the year-end letter (portal/_year-letter.php, ADR 0097).
   Opens by itself the first time in the season (data-auto), and from "A letter
   for you" at any time. Closing it tells the site it was read
   (portal/yearletter.php), so it does not open by itself again this season.
   "Share my year" turns the letter over to their year card: on a phone the
   share sheet gets the picture itself (WhatsApp Status, chats); elsewhere
   WhatsApp gets the caption and the card is saved to attach.

   The opening (owner, 2026-12-22: "make people feel Wow!", then "it needs
   to be logical"). It goes the way a real letter is opened, one step after
   the other:
     1. the envelope rises into view, sealed;
     2. the seal breaks;
     3. the flap opens;
     4. the letter itself slides out of it (no stand-in, nothing swapped);
     5. the envelope drops away;
     6. the gift lands with its numbers counting up, and the seal stamps by
        the signature.
   About two and a half seconds, ease-out, nothing thrown around and the room never dimmed.
     - Played with the Web Animations API only. The stylesheet never hides
       the letter, so if motion cannot run it is simply there.
     - A tap or any key skips to the end (and a tap on a button still works);
       a safety stop ends it regardless (an earlier version left the letter
       hidden until a click).
     - Full the first time a page opens it; a short rise after that; none at all
       for people who ask for reduced motion. */
(function () {
  'use strict';
  var dlg = document.getElementById('ylLetter');
  if (!dlg) return;
  var csrf = dlg.getAttribute('data-csrf') || '', opener = null, told = false;

  function seen() {
    if (told || !window.fetch) return;
    told = true;
    var nw = document.querySelector('.yl-new'); if (nw) nw.remove();
    fetch('/portal/yearletter.php?action=seen', { method: 'POST', credentials: 'same-origin', keepalive: true,
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf }, body: '{}' }).catch(function () {});
  }
  var played = false, playing = false, anims = [], timers = [], counts = [], extras = [];
  function open(from) {
    opener = from || null;
    if (dlg.open) return;
    view('letter');
    if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
    dlg.scrollTop = 0;
    var still = !paper || !paper.animate || (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    if (still) return;
    try { played ? rise() : opening(); } catch (err) { finish(); }
    played = true;
  }

  /* ── The opening ─────────────────────────────────────────────────────── */
  function q(sel) { return dlg.querySelector(sel); }
  function play(el, frames, opt) {
    if (!el || !el.animate) return null;
    var a = el.animate(frames, Object.assign({ fill: 'backwards', easing: 'cubic-bezier(.2,.8,.2,1)' }, opt));
    anims.push(a);
    return a;
  }
  function later(fn, ms) { timers.push(setTimeout(fn, ms)); }
  function rise() {
    play(paper, [{ opacity: 0, transform: 'translateY(14px)' }, { opacity: 1, transform: 'none' }], { duration: 300, easing: 'cubic-bezier(.16,1,.3,1)' });
    if (gift) play(gift, [{ opacity: 0, transform: 'translateY(-10px)' }, { opacity: 1, transform: 'none' }], { duration: 320, delay: 80 });
  }
  var OUT = 'cubic-bezier(.16,1,.3,1)', INOUT = 'cubic-bezier(.65,0,.35,1)';
  /* The steps, in the order a letter is opened (ms from the start). */
  var T = { arrive: 0, seal: 380, flap: 640, out: 1000, leave: 1380, gift: 1640, stamp: 1950, end: 2450, stop: 3400 };
  var ENV = ['.yl-env-back', '.yl-env-front', '.yl-env-flap', '.yl-env-seal'];
  function opening() {
    var back = q('.yl-env-back'), front = q('.yl-env-front'), flap = q('.yl-env-flap'), wax = q('.yl-env-seal');
    if (!back || !front || !flap || !wax) { rise(); return; }
    playing = true;
    dlg.style.overflow = 'hidden';
    /* Where the letter rests; the envelope is sized and placed around it, flush with the bottom of the screen. */
    var r = paper.getBoundingClientRect(), vw = window.innerWidth, vh = window.innerHeight;
    var ew = Math.min(r.width + 28, vw - 24), eh = Math.round(Math.min(ew * 0.62, vh * 0.4)), ex = r.left + r.width / 2 - ew / 2;
    var ey = Math.round(vh - eh - Math.max(28, vh * 0.1));    /* a whole envelope, floating in the lower part of the screen */
    var fh = Math.round(eh * 0.56), below = vh - ey + 40;     /* the flap's depth; how far below the screen the envelope starts */
    function place(el, x, y, w, h) { el.style.left = x + 'px'; el.style.top = y + 'px'; el.style.width = w + 'px'; el.style.height = h + 'px'; el.hidden = false; }
    place(back, ex, ey, ew, eh); place(front, ex, ey, ew, eh); place(flap, ex, ey, ew, fh); place(wax, ex + ew / 2 - 30, ey + fh - 42, 60, 60);
    var inside = Math.round(ey + 18 - r.top);                 /* the letter's top edge just inside the envelope's mouth */
    var up = function (d) { return 'translateY(' + d + 'px)'; };

    /* 1. The sealed envelope rises, the letter inside it. */
    [back, front, wax].forEach(function (el) {
      play(el, [{ transform: up(below) }, { transform: 'none' }], { duration: 420, easing: OUT, fill: 'both' });
    });
    play(flap, [{ transform: up(below) + ' perspective(900px) rotateX(0deg)' }, { transform: 'perspective(900px) rotateX(0deg)' }], { duration: 420, easing: OUT, fill: 'both' });
    /* 2. The seal breaks: a press, then it cracks in two and the halves fall away. */
    play(wax, [{ transform: 'none', opacity: 1 }, { transform: 'scale(1.1)', opacity: 1, offset: .85 }, { transform: 'scale(1.1)', opacity: 0 }],
      { duration: 160, delay: T.seal, easing: INOUT, fill: 'forwards' });
    [['inset(0 50% 0 0)', 'translate(-22px, 26px) rotate(-34deg)'], ['inset(0 0 0 50%)', 'translate(22px, 30px) rotate(30deg)']].forEach(function (h) {
      var half = wax.cloneNode(false); half.style.clipPath = h[0]; half.style.opacity = '0'; half.classList.add('yl-env-half');
      wax.parentNode.appendChild(half); extras.push(half);
      play(half, [{ transform: 'scale(1.1)', opacity: 1 }, { transform: h[1] + ' scale(.9)', opacity: 0 }], { duration: 480, delay: T.seal + 160, easing: 'cubic-bezier(.3,0,.8,.4)', fill: 'forwards' });
    });
    /* 3. The flap opens; past upright it falls behind the letter, as a real one does. */
    play(flap, [{ transform: 'perspective(900px) rotateX(0deg)', zIndex: 3 }, { transform: 'perspective(900px) rotateX(90deg)', zIndex: 3, offset: .5 },
                { transform: 'perspective(900px) rotateX(90deg)', zIndex: 0, offset: .5 }, { transform: 'perspective(900px) rotateX(180deg)', zIndex: 0 }],
      { duration: 420, delay: T.flap, easing: INOUT, fill: 'forwards' });
    /* 4. The letter, inside from the start, slides out of the envelope to where it rests. */
    var span = T.out + 640;
    var sc = ' scale(.94)';
    play(paper, [{ transform: up(inside + below) + sc, easing: OUT }, { transform: up(inside) + sc, offset: 420 / span }, { transform: up(inside) + sc, offset: T.out / span, easing: OUT }, { transform: 'none' }],
      { duration: span, easing: 'linear', fill: 'backwards' });
    /* While any of the letter is still inside, what is below the envelope's bottom edge is hidden. */
    (function hold() {
      if (!playing) return;
      var pr = paper.getBoundingClientRect(), k = paper.offsetWidth ? pr.width / paper.offsetWidth : 1;
      var cut = Math.round((pr.bottom - front.getBoundingClientRect().bottom) / (k || 1));
      paper.style.clipPath = cut > 0 ? 'inset(-80px -80px ' + cut + 'px -80px)' : '';
      requestAnimationFrame(hold);
    })();
    /* 5. The envelope drops away. */
    [back, front].forEach(function (el) {
      play(el, [{ transform: 'none', opacity: 1 }, { transform: up(below), opacity: 0 }], { duration: 460, delay: T.leave, easing: 'cubic-bezier(.5,0,.75,0)', fill: 'forwards' });
    });
    play(flap, [{ transform: 'perspective(900px) rotateX(180deg)', opacity: 1, zIndex: 0 }, { transform: up(below) + ' perspective(900px) rotateX(180deg)', opacity: 0, zIndex: 0 }],
      { duration: 460, delay: T.leave, easing: 'cubic-bezier(.5,0,.75,0)', fill: 'forwards' });
    /* 6. The gift lands with one small settle and counts up; the seal stamps by the signature with one gold ripple. */
    play(gift, [{ opacity: 0, transform: 'translateY(-22px) rotate(-1.5deg)' }, { opacity: 1, transform: 'none' }], { duration: 560, delay: T.gift, easing: 'cubic-bezier(.34,1.45,.64,1)' });
    later(countUp, T.gift + 120);
    play(q('.yl-x'), [{ opacity: 0 }, { opacity: 1 }], { duration: 300, delay: T.gift });
    play(q('.yl-acts'), [{ opacity: 0, transform: 'translateY(6px)' }, { opacity: 1, transform: 'none' }], { duration: 360, delay: T.gift + 120, easing: OUT });
    play(q('.yl-seal'), [{ opacity: 0, transform: 'scale(1.9) rotate(-18deg)' }, { opacity: 1, transform: 'scale(.94)', offset: .7 }, { opacity: 1, transform: 'none' }], { duration: 380, delay: T.stamp, easing: 'cubic-bezier(.5,0,.75,0)' });
    play(q('.yl-ripple'), [{ opacity: .85, transform: 'scale(1)' }, { opacity: 0, transform: 'scale(2.6)' }], { duration: 700, delay: T.stamp + 260, easing: OUT, fill: 'none' });
    later(finish, T.end);
    later(finish, T.stop);   /* the safety stop */
  }
  function countUp() {
    Array.prototype.forEach.call(dlg.querySelectorAll('.yl-gift-stats dd:not(.yl-word-dd)'), function (dd) {
      var text = dd.getAttribute('data-n') || dd.textContent, n = parseInt(text.replace(/[^0-9]/g, ''), 10);
      dd.setAttribute('data-n', text);
      if (!n || n < 2) return;
      var t0 = performance.now(), dur = Math.min(1100, 500 + n * 12);
      counts.push(dd);
      (function step(now) {
        if (!dd.getAttribute('data-n')) return;
        var k = Math.min(1, (now - t0) / dur), e = 1 - Math.pow(1 - k, 3);
        dd.textContent = k < 1 ? Math.round(n * e).toLocaleString('en-GB') : text;
        if (k < 1) requestAnimationFrame(step);
      })(t0);
    });
  }
  /* Skip, end or stop: everything lands where it belongs. */
  function finish() {
    timers.forEach(clearTimeout); timers = [];
    anims.forEach(function (a) { try { a.cancel(); } catch (e) {} }); anims = [];
    counts.forEach(function (dd) { var t = dd.getAttribute('data-n'); if (t) dd.textContent = t; dd.removeAttribute('data-n'); }); counts = [];
    Array.prototype.forEach.call(dlg.querySelectorAll('.yl-gift-stats dd[data-n]'), function (dd) { dd.textContent = dd.getAttribute('data-n'); dd.removeAttribute('data-n'); });
    ENV.forEach(function (sel) { var el = q(sel); if (el) el.hidden = true; });
    extras.forEach(function (el) { if (el.parentNode) el.parentNode.removeChild(el); }); extras = [];
    if (paper) paper.style.clipPath = '';
    dlg.style.overflow = '';
    playing = false;
  }
  document.addEventListener('visibilitychange', function () { if (document.hidden && playing) finish(); });
  dlg.addEventListener('keydown', function (e) { if (playing && e.key !== 'Tab') { finish(); if (e.key !== 'Escape') e.preventDefault(); } }, true);
  function close() {
    if (dlg.close) dlg.close(); else { dlg.removeAttribute('open'); seen(); }
  }
  var paper = dlg.querySelector('.yl-paper'), gift = dlg.querySelector('.yl-gift'), wrap = dlg.querySelector('.yl-wrap'),
      img = dlg.querySelector('.yl-wrap-img'), msg = dlg.querySelector('.yl-wrap-msg'), card = dlg.getAttribute('data-card') || '',
      caption = dlg.getAttribute('data-caption') || '', year = dlg.getAttribute('data-year') || '';
  function view(which) {
    var w = which === 'wrap';
    if (wrap) wrap.hidden = !w;
    if (paper) paper.hidden = w;
    if (gift) gift.hidden = w;
    if (w) {
      if (img && !img.getAttribute('src')) img.setAttribute('src', card);
      var h = dlg.querySelector('.yl-wrap-h'); if (h) h.focus();
    }
  }
  function say(t) { if (msg) msg.textContent = t; }
  function waText() { window.open('https://wa.me/?text=' + encodeURIComponent(caption), '_blank', 'noopener'); }
  function share() {
    say('');
    if (!window.fetch || !navigator.share) { waText(); say('WhatsApp has your caption. Download the card to attach it.'); return; }
    fetch(card, { credentials: 'same-origin' }).then(function (r) { if (!r.ok) throw new Error('card'); return r.blob(); }).then(function (b) {
      var file = new File([b], 'my-' + year + '-with-afrovanguard.png', { type: 'image/png' });
      if (navigator.canShare && navigator.canShare({ files: [file] })) return navigator.share({ files: [file], text: caption });
      return navigator.share({ text: caption });
    }).catch(function (e) { if (!e || e.name !== 'AbortError') { waText(); say('WhatsApp has your caption. Download the card to attach it.'); } });
  }
  dlg.addEventListener('close', function () { finish(); seen(); if (opener && opener.focus) opener.focus(); });
  dlg.addEventListener('click', function (e) {
    /* During the opening a tap skips it. A tap on a button still does what it says; a tap anywhere else
       only skips (it must not close the letter before it has been read). */
    if (playing) { finish(); if (!e.target.closest('button, a')) { e.preventDefault(); e.stopPropagation(); return; } }
    if (e.target === dlg || e.target.classList.contains('yl-stage')) { close(); return; }
    var c = e.target.closest('[data-yl-close]');
    if (c) { close(); return; }
    if (e.target.closest('[data-yl-wrap]')) { view('wrap'); return; }
    if (e.target.closest('[data-yl-back]')) { view('letter'); if (paper) paper.focus(); return; }
    if (e.target.closest('[data-yl-share]')) { share(); return; }
  }, true);
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-yl-open]');
    if (b) open(b);
  });
  /* Only on Today, and straight away: the opening plays inside the dialog. */
  if (dlg.hasAttribute('data-auto')) {
    var h = (location.hash || '#overview').slice(1);
    if (h === '' || h === 'overview') open(null);
  }
})();
