/* assets/site/testimonials.js — the testimony wall and the "Write a testimony" form (ADR 0040).
   Wall:  <ul data-tm-wall data-tm-limit="12"> is filled from /testimonials/feed.php?for=wall.
          What the page already holds (pictures and the invitation) stays if the feed fails.
          Every word from the feed goes in as text, never as HTML.
   Form:  form[data-tm-form] posts FormData to /testimonials/submit.php, with av_ms and the
          Turnstile token (assets/site/avshield.js) for the spam checks in lib/FormGuard.php. */
(function () {
  'use strict';
  if (!window.fetch || !window.FormData) return;
  var LONG = 300;

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }
  function stars(n) {
    var s = el('span', 'tm-stars-show'); s.setAttribute('role', 'img'); s.setAttribute('aria-label', n + ' out of 5 stars');
    s.appendChild(document.createTextNode('★★★★★'.slice(0, n)));
    if (n < 5) s.appendChild(el('span', 'tm-off', '★★★★★'.slice(0, 5 - n)));
    return s;
  }
  function initials(name) {
    return String(name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(function (p) { return p.charAt(0).toUpperCase(); }).join('');
  }
  function safeUrl(u, local) {
    u = String(u || '');
    if (/^https:\/\/[^\s"<>]+$/.test(u)) return u;
    if (local && /^\/[A-Za-z0-9._~%\/-]+$/.test(u) && u.indexOf('//') !== 0) return u;
    return '';
  }
  function quote(body) {
    var q = el('blockquote', 'tm-quote');
    String(body || '').split(/\n{2,}/).forEach(function (para) { q.appendChild(el('p', '', para)); });
    return q;
  }
  function addBody(box, body) {
    body = String(body || '');
    if (body.length <= LONG) { box.appendChild(quote(body)); return body.length < 120; }
    var cut = body.slice(0, LONG).replace(/\s+\S*$/, '') + '…';
    var q = quote(cut); box.appendChild(q);
    var b = el('button', 'tm-more', 'Read the rest'); b.type = 'button'; b.setAttribute('aria-expanded', 'false');
    b.addEventListener('click', function () {
      var open = b.getAttribute('aria-expanded') === 'true';
      var nq = quote(open ? cut : body); box.replaceChild(nq, q); q = nq;
      b.setAttribute('aria-expanded', open ? 'false' : 'true'); b.textContent = open ? 'Read the rest' : 'Show less';
    });
    box.appendChild(b);
    return false;
  }
  function who(name, line, photo) {
    var p = el('p', 'tm-who'), ini = el('span', 'tm-ini'); ini.setAttribute('aria-hidden', 'true');
    var src = safeUrl(photo, false);
    if (src) { var im = el('img'); im.src = src; im.alt = ''; im.loading = 'lazy'; im.referrerPolicy = 'no-referrer'; ini.appendChild(im); }
    else ini.textContent = initials(name);
    var t = el('span'); t.appendChild(el('b', '', name)); if (line) t.appendChild(document.createTextNode(line));
    p.appendChild(ini); p.appendChild(t); return p;
  }

  function testimonyCard(t) {
    var li = el('li'), c = el('article', 'tm-card');
    var src = safeUrl(t.photo, true);
    if (src) { var im = el('img', 'tm-card-img'); im.src = src; im.alt = 'Picture shared by ' + t.name; im.loading = 'lazy'; im.decoding = 'async'; c.appendChild(im); }
    var inn = el('div', 'tm-card-in');
    if (t.about && t.about.name) {
      var ab = el('p', 'tm-about'); ab.appendChild(document.createTextNode('About '));
      var a = el('a', '', t.about.name); var u = safeUrl(t.about.url, true); if (u) a.href = u; ab.appendChild(a); inn.appendChild(ab);
    }
    if (t.rating > 0) inn.appendChild(stars(t.rating));
    if (addBody(inn, t.body)) c.classList.add('tm-card--short');
    inn.appendChild(who(t.name, t.line || t.relation, ''));
    c.appendChild(inn); li.appendChild(c); return li;
  }
  function googleCard(g) {
    var li = el('li'), c = el('article', 'tm-card'), inn = el('div', 'tm-card-in');
    if (g.rating > 0) inn.appendChild(stars(g.rating));
    if (g.body) { if (addBody(inn, g.body)) c.classList.add('tm-card--short'); }
    inn.appendChild(who(g.name, g.when ? 'Reviewed ' + g.when : '', g.photo));
    var s = el('p', 'tm-src'); s.appendChild(document.createTextNode('Review on Google'));
    var au = safeUrl(g.author_url, false);
    if (au) { s.appendChild(document.createTextNode(' · ')); var a = el('a', '', 'See ' + g.name + ' on Google'); a.href = au; a.rel = 'noopener nofollow'; a.target = '_blank'; s.appendChild(a); }
    inn.appendChild(s); c.appendChild(inn); li.appendChild(c); return li;
  }
  function googleTile(g) {
    var li = el('li'), d = el('div', 'tm-google');
    d.appendChild(el('span', 'tm-google-n', Number(g.rating).toFixed(1)));
    d.appendChild(stars(Math.round(g.rating)));
    d.appendChild(el('p', '', 'from ' + g.count + ' review' + (g.count === 1 ? '' : 's') + ' on Google'));
    var u = safeUrl(g.url, false);
    if (u) { var a = el('a', '', 'Read them on Google →'); a.href = u; a.target = '_blank'; a.rel = 'noopener'; d.appendChild(a); }
    li.appendChild(d); return li;
  }
  function pictureCard(p) {
    var u = safeUrl(p.url, true); if (!u) return null;
    var li = el('li'), f = el('figure', 'tm-pic'), im = el('img');
    im.src = u; im.alt = p.alt || p.caption || 'Afrovanguard at work'; im.loading = 'lazy'; im.decoding = 'async';
    im.addEventListener('error', function () { li.remove(); });
    f.appendChild(im); if (p.caption) f.appendChild(el('figcaption', '', p.caption));
    li.appendChild(f); return li;
  }

  function fillWall(wall) {
    var limit = parseInt(wall.getAttribute('data-tm-limit') || '0', 10) || 999;
    fetch('/testimonials/feed.php?for=wall', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        if (!d || !d.ok) return;
        var words = (d.testimonies || []).map(testimonyCard);
        var g = d.google;
        if (g && g.reviews) g.reviews.forEach(function (r, i) { words.splice(Math.min(words.length, 1 + i * 2), 0, googleCard(r)); });
        if (!words.length && !(g && g.count)) return;   /* nothing to say yet: keep the pictures and the invitation */
        var pics = (d.pictures || []).map(pictureCard).filter(Boolean);
        var out = [];
        if (g && g.count > 0) out.push(googleTile(g));
        var w = 0, p = 0;
        while ((w < words.length || p < pics.length) && out.length < limit) {
          if (w < words.length) out.push(words[w++]);
          if (out.length < limit && w < words.length) out.push(words[w++]);
          if (out.length < limit && p < pics.length) out.push(pics[p++]);
          if (w >= words.length && p >= pics.length) break;
          if (w >= words.length) break;   /* pictures only fill between words */
        }
        var keep = wall.querySelector('[data-tm-keep]');
        wall.textContent = '';
        out.forEach(function (n) { wall.appendChild(n); });
        if (keep) wall.appendChild(keep);
        wall.setAttribute('data-tm-filled', '1');
      })
      .catch(function () {});
  }

  function wireForm(f) {
    f.hidden = false;
    var ta = f.querySelector('textarea[name=body]'), cnt = f.querySelector('[data-tm-count]');
    var msg = f.querySelector('[data-tm-msg]'), btn = f.querySelector('[type=submit]');
    if (ta && cnt) ta.addEventListener('input', function () { cnt.textContent = String(ta.value.length); });
    function say(text, bad) { msg.hidden = false; msg.textContent = text; msg.classList.toggle('tm-msg--err', !!bad); }
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!f.checkValidity()) { f.reportValidity(); return; }
      var fd = new FormData(f);
      var sh = window.AvShield && window.AvShield.fields ? window.AvShield.fields() : null;
      if (sh) { fd.set('av_ms', String(sh.av_ms)); if (sh.turnstile) fd.set('turnstile', sh.turnstile); }
      var file = f.querySelector('input[type=file]');
      if (file && file.files && file.files[0] && file.files[0].size > 6 * 1024 * 1024) { say('That picture is over 6 MB. Choose a smaller one, or send without it.', true); return; }
      btn.disabled = true; btn.textContent = 'Sending…';
      fetch(f.action, { method: 'POST', body: fd, credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Your words are still here; try again.' }; }); })
        .then(function (d) {
          if (d && d.ok) { f.reset(); if (cnt) cnt.textContent = '0'; say(d.message || 'Thank you.'); }
          else say((d && d.error) || 'It did not send. Your words are still here; try again.', true);
        })
        .catch(function () { say('No connection. Your words are still here; try again when you are online.', true); })
        .then(function () { btn.disabled = false; btn.textContent = 'Send testimony'; });
    });
  }

  /* "Write a testimony" opens the form in a modal <dialog>: the browser keeps focus inside,
     closes it on Esc and puts focus back on the button. A click on the backdrop closes it too. */
  function wireOpener(b) {
    var d = document.getElementById(b.getAttribute('data-tm-open'));
    if (!d) return;
    if (typeof d.showModal !== 'function') { d.setAttribute('open', ''); d.classList.add('tm-dlg--inline'); return; }   /* very old browsers: the form shows in place */
    b.hidden = false;
    b.addEventListener('click', function () {
      d.showModal();
      var first = d.querySelector('textarea, input:not([type=hidden]):not([tabindex="-1"])');
      if (first) first.focus();
    });
    var x = d.querySelector('[data-tm-close]');
    if (x) x.addEventListener('click', function () { d.close(); });
    d.addEventListener('click', function (e) {
      if (e.target !== d) return;
      var r = d.getBoundingClientRect();
      if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) d.close();
    });
  }

  function start() {
    [].forEach.call(document.querySelectorAll('[data-tm-wall]'), fillWall);
    [].forEach.call(document.querySelectorAll('form[data-tm-form]'), wireForm);
    [].forEach.call(document.querySelectorAll('[data-tm-open]'), wireOpener);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
