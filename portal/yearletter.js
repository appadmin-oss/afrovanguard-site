/* portal/yearletter.js — the year-end letter (portal/_year-letter.php, ADR 0097).
   Opens by itself the first time in the season (data-auto), and from "A letter
   for you" at any time. Closing it tells the site it was read
   (portal/yearletter.php), so it does not open by itself again this season.
   "Share my year" turns the letter over to their year card: on a phone the
   share sheet gets the picture itself (WhatsApp Status, chats); elsewhere
   WhatsApp gets the caption and the card is saved to attach.

   The opening (owner, 2026-12-22: "make people feel Wow!"): a sealed envelope
   drops in, the seal pops in a burst of gold, the flap opens, the letter rises
   out of it, the lines arrive one by one, the gift lands and its numbers count
   up, and the seal stamps by the signature. Under three seconds.
     - Played with the Web Animations API only. The stylesheet never hides
       anything, so if motion cannot run the letter is simply there.
     - A tap or any key skips to the end; a safety stop ends it at 4.5 s regardless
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
  var played = false, playing = false, anims = [], timers = [], sparkStop = null, counts = [];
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
    play(paper, [{ opacity: 0, transform: 'translateY(18px)' }, { opacity: 1, transform: 'none' }], { duration: 320 });
    if (gift) play(gift, [{ opacity: 0, transform: 'translateY(-10px)' }, { opacity: 1, transform: 'none' }], { duration: 320, delay: 80 });
  }
  function opening() {
    var env = q('.yl-env'), flap = q('.yl-env-flap'), wax = q('.yl-env-seal'), mini = q('.yl-env-letter'), skip = q('.yl-skip');
    if (!env || !mini) { rise(); return; }
    playing = true;
    env.hidden = false; if (skip) skip.hidden = false;
    /* The room goes dark while it opens, then comes back up. */
    try {
      var to = getComputedStyle(dlg, '::backdrop').backgroundColor || 'rgba(14,15,18,.5)';
      anims.push(dlg.animate([{ backgroundColor: 'rgba(8,12,10,.92)' }, { backgroundColor: 'rgba(8,12,10,.92)', offset: .55 }, { backgroundColor: to }],
        { duration: 2400, pseudoElement: '::backdrop' }));
    } catch (err) {}
    /* 1. The envelope drops in, and the seal pulses as it lands: no idle wait. */
    play(env, [{ opacity: 0, transform: 'translateY(-70px) scale(.78) rotate(-5deg)' }, { opacity: 1, transform: 'translateY(6px) scale(1.03) rotate(1deg)', offset: .7 }, { opacity: 1, transform: 'none' }], { duration: 480 });
    play(wax, [{ transform: 'scale(1)' }, { transform: 'scale(1.18)' }, { transform: 'scale(1)' }], { duration: 280, delay: 380 });
    /* 2. The seal pops in a burst of gold. */
    play(wax, [{ transform: 'scale(1)', opacity: 1 }, { transform: 'scale(2) rotate(25deg)', opacity: 0 }], { duration: 240, delay: 660, fill: 'forwards', easing: 'ease-in' });
    later(function () { var r = wax.getBoundingClientRect(); sparks(r.left + r.width / 2, r.top + r.height / 2); }, 670);
    /* 3. The flap opens and folds behind the letter. */
    play(flap, [{ transform: 'rotateX(0deg)', zIndex: 3 }, { transform: 'rotateX(90deg)', zIndex: 3, offset: .5 }, { transform: 'rotateX(90deg)', zIndex: 0, offset: .5 }, { transform: 'rotateX(180deg)', zIndex: 0 }],
      { duration: 340, delay: 720, fill: 'forwards', easing: 'cubic-bezier(.5,0,.3,1)' });
    /* 4. The letter slides up out of the envelope … */
    play(mini, [{ transform: 'none' }, { transform: 'translateY(-95%)' }], { duration: 440, delay: 980, fill: 'forwards', easing: 'cubic-bezier(.3,.7,.3,1)' });
    play(mini, [{ opacity: 1 }, { opacity: 0 }], { duration: 120, delay: 1440, fill: 'forwards' });
    /* … and becomes the real letter: one sheet growing from exactly where the small one stands (a shared-element
       move), already carrying its greeting, so it reads as the same paper coming closer, never a blank card. */
    /* Measured from layout, not from the screen: the envelope is still mid-drop when this runs. */
    var eL = (window.innerWidth - env.offsetWidth) / 2, eT = (window.innerHeight - env.offsetHeight) / 2, pr = paper.getBoundingClientRect();
    var k = mini.offsetWidth / pr.width, lx = eL + mini.offsetLeft - pr.left, ly = eT + mini.offsetTop - mini.offsetHeight * .95 - pr.top;
    play(paper, [{ opacity: 0, transform: 'translate(' + lx + 'px,' + ly + 'px) scale(' + k + ')', transformOrigin: '0 0' },
                 { opacity: 1, transform: 'translate(' + lx + 'px,' + ly + 'px) scale(' + k + ')', transformOrigin: '0 0', offset: .1 },
                 { opacity: 1, transform: 'none', transformOrigin: '0 0' }], { duration: 700, delay: 1400, easing: 'cubic-bezier(.45,0,.15,1)' });
    play(env, [{ opacity: 1, transform: 'none' }, { opacity: 0, transform: 'translateY(' + Math.round(window.innerHeight - eT) + 'px) rotate(6deg)' }], { duration: 520, delay: 1420, fill: 'forwards', easing: 'ease-in' });
    /* The close button waits until the letter has landed, so it never balloons with it. */
    play(q('.yl-x'), [{ opacity: 0 }, { opacity: 1 }], { duration: 240, delay: 2050 });
    /* 5. The rest of the letter arrives line by line as it lands. */
    Array.prototype.forEach.call(dlg.querySelectorAll('.yl-p'), function (el, i) {
      play(el, [{ opacity: 0, transform: 'translateY(8px)' }, { opacity: 1, transform: 'none' }], { duration: 380, delay: 1880 + i * 90 });
    });
    /* 6. The gift lands, and its numbers count up. */
    play(gift, [{ opacity: 0, transform: 'translateY(-48px) scale(.9) rotate(-3deg)' }, { opacity: 1, transform: 'translateY(4px) scale(1.02) rotate(.5deg)', offset: .7 }, { opacity: 1, transform: 'none' }],
      { duration: 520, delay: 1980, easing: 'cubic-bezier(.3,1.3,.5,1)' });
    later(countUp, 2150);
    /* 7. The seal stamps by the signature; the actions come last. */
    play(q('.yl-seal'), [{ opacity: 0, transform: 'scale(2.2) rotate(-30deg)' }, { opacity: 1, transform: 'scale(.92)', offset: .8 }, { opacity: 1, transform: 'none' }], { duration: 400, delay: 2300, easing: 'ease-in' });
    play(q('.yl-sign p'), [{ opacity: 0 }, { opacity: 1 }], { duration: 360, delay: 2300 });
    play(q('.yl-acts'), [{ opacity: 0, transform: 'translateY(8px)' }, { opacity: 1, transform: 'none' }], { duration: 340, delay: 2420 });
    later(finish, 2850);
    later(finish, 4500);   /* the safety stop */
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
  function sparks(x, y) {
    var cv = q('.yl-sparks'); if (!cv || !cv.getContext) return;
    var dpr = Math.min(2, window.devicePixelRatio || 1), W = window.innerWidth, H = window.innerHeight, ctx = cv.getContext('2d');
    cv.hidden = false; cv.width = W * dpr; cv.height = H * dpr; ctx.scale(dpr, dpr);
    var cols = ['#F3B416', '#F6D77E', '#FFF4D6', '#C98A0B'], ps = [];
    for (var i = 0; i < 90; i++) {
      var a = Math.random() * Math.PI * 2, v = 2.5 + Math.random() * 6.5;
      ps.push({ x: x, y: y, vx: Math.cos(a) * v, vy: Math.sin(a) * v - 2.5, r: 1.5 + Math.random() * 3, c: cols[i % 4], life: 1, star: i % 5 === 0 });
    }
    var alive = true; sparkStop = function () { alive = false; ctx.clearRect(0, 0, W, H); cv.hidden = true; };
    (function frame() {
      if (!alive) return;
      ctx.clearRect(0, 0, W, H);
      var any = false;
      ps.forEach(function (p) {
        p.vx *= .985; p.vy = p.vy * .985 + .16; p.x += p.vx; p.y += p.vy; p.life -= .014;
        if (p.life <= 0) return; any = true;
        ctx.globalAlpha = Math.max(0, p.life); ctx.fillStyle = p.c; ctx.beginPath();
        if (p.star) { ctx.save(); ctx.translate(p.x, p.y); ctx.rotate(p.life * 6); ctx.fillRect(-p.r * 1.6, -.8, p.r * 3.2, 1.6); ctx.fillRect(-.8, -p.r * 1.6, 1.6, p.r * 3.2); ctx.restore(); }
        else { ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2); ctx.fill(); }
      });
      ctx.globalAlpha = 1;
      if (any) requestAnimationFrame(frame); else sparkStop();
    })();
  }
  /* Skip, end or stop: everything lands where it belongs. */
  function finish() {
    timers.forEach(clearTimeout); timers = [];
    anims.forEach(function (a) { try { a.cancel(); } catch (e) {} }); anims = [];
    if (sparkStop) { sparkStop(); sparkStop = null; }
    counts.forEach(function (dd) { var t = dd.getAttribute('data-n'); if (t) dd.textContent = t; dd.removeAttribute('data-n'); }); counts = [];
    Array.prototype.forEach.call(dlg.querySelectorAll('.yl-gift-stats dd[data-n]'), function (dd) { dd.textContent = dd.getAttribute('data-n'); dd.removeAttribute('data-n'); });
    var env = q('.yl-env'), skip = q('.yl-skip');
    if (env) env.hidden = true; if (skip) skip.hidden = true;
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
    if (playing) { finish(); e.preventDefault(); e.stopPropagation(); return; }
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
