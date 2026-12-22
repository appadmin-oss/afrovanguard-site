/* portal/yearletter.js — the year-end letter (portal/_year-letter.php, ADR 0097).
   Opens by itself the first time in the season (data-auto), and from "A letter
   for you" at any time. Closing it tells the site it was read
   (portal/yearletter.php), so it does not open by itself again this season.
   "Share my year" turns the letter over to their year card: on a phone the
   share sheet gets the picture itself (WhatsApp Status, chats); elsewhere
   WhatsApp gets the caption and the card is saved to attach.

   The opening (owner, 2026-12-22: "make people feel Wow!"; the envelope
   version was "terrible"). Short, ease-out, and one moment of celebration,
   as good interface motion is: the letter rises, a soft gold light passes
   over it once, the lines settle in, the gift drops on with its numbers
   counting up, and the seal stamps by the signature with a single gold
   ripple. About 1.3 seconds, and the letter can be read from the first frame.
     - Played with the Web Animations API only. The stylesheet never hides
       the letter, so if motion cannot run it is simply there.
     - A tap or any key skips to the end (and a tap on a button still works); a safety stop ends it at 2.5 s regardless
       (an earlier version left the letter hidden until a click).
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
  var played = false, playing = false, anims = [], timers = [], counts = [];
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
  var OUT = 'cubic-bezier(.16,1,.3,1)';   /* a strong ease-out: quick to arrive, soft to settle */
  function opening() {
    playing = true;
    /* 1. The letter rises; it is readable from the first frame. */
    play(paper, [{ opacity: 0, transform: 'translateY(28px) scale(.97)' }, { opacity: 1, transform: 'none' }], { duration: 520, easing: OUT });
    /* 2. A soft gold light passes over the paper, once. */
    var sh = paper.querySelector('.yl-sheen i');
    if (!sh) { var layer = document.createElement('span'); layer.className = 'yl-sheen'; layer.setAttribute('aria-hidden', 'true'); sh = document.createElement('i'); layer.appendChild(sh); paper.appendChild(layer); }
    play(sh, [{ opacity: 1, transform: 'translateX(-120%) skewX(-12deg)' }, { opacity: 1, transform: 'translateX(560%) skewX(-12deg)' }], { duration: 760, delay: 260, easing: 'cubic-bezier(.4,0,.2,1)', fill: 'none' });
    /* 3. The lines settle in, one after another. */
    Array.prototype.forEach.call(dlg.querySelectorAll('.yl-greet, .yl-p, .yl-sign p'), function (el, i) {
      play(el, [{ opacity: 0, transform: 'translateY(8px)' }, { opacity: 1, transform: 'none' }], { duration: 420, delay: 120 + i * 60, easing: OUT });
    });
    /* 4. The gift drops onto the letter's edge with one small settle, and counts up. */
    play(gift, [{ opacity: 0, transform: 'translateY(-22px) rotate(-1.5deg)' }, { opacity: 1, transform: 'none' }], { duration: 560, delay: 300, easing: 'cubic-bezier(.34,1.45,.64,1)' });
    later(countUp, 420);
    /* 5. The seal stamps by the signature, with one gold ripple: the moment of celebration. */
    play(q('.yl-seal'), [{ opacity: 0, transform: 'scale(1.9) rotate(-18deg)' }, { opacity: 1, transform: 'scale(.94)', offset: .7 }, { opacity: 1, transform: 'none' }], { duration: 380, delay: 640, easing: 'cubic-bezier(.5,0,.75,0)' });
    play(q('.yl-ripple'), [{ opacity: .85, transform: 'scale(1)' }, { opacity: 0, transform: 'scale(2.6)' }], { duration: 700, delay: 900, easing: OUT, fill: 'none' });
    play(q('.yl-acts'), [{ opacity: 0, transform: 'translateY(6px)' }, { opacity: 1, transform: 'none' }], { duration: 360, delay: 760, easing: OUT });
    later(finish, 1650);
    later(finish, 2500);   /* the safety stop */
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
    if (playing) finish();   /* a tap ends the motion and still does what it says */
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
