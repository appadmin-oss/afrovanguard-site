/* assets/site/busy.js — something is always seen to be happening (ADR 0119).
 *
 * Ninety-odd page scripts call fetch(), and most showed nothing while they waited:
 * a person pressed Save and could not tell whether anything had happened, so they
 * pressed it again. This one layer, loaded on every page, gives every action the
 * same feedback without touching those scripts:
 *
 *   · the button that started a request shows a spinner and cannot be pressed
 *     again until the request settles (no double saves, no double payments);
 *   · a thin gold bar runs at the top while anything the person started is out
 *     for longer than SHOW_MS (fast requests show nothing: no flicker);
 *   · after SLOW_MS a quiet note says it is still working;
 *   · a request that cannot reach the server, or that the server fails (5xx),
 *     says so in plain words;
 *   · going offline, and coming back, is announced;
 *   · a classic form post marks its button and runs the bar until the next page.
 *
 * What a page script left unsaid (ADR 0121):
 *   · an error reply ({ok:false, error}) the page did not put on screen is said;
 *   · alert() becomes the same quiet note instead of a blocking browser box;
 *   · signed out (401) and too many tries (429) are explained;
 *   · following a link runs the bar until the next page arrives;
 *   · leaving while a save or an upload is still going asks first;
 *   · an error a page shows only to the eye is said to screen readers too;
 *   · leaving with 30+ characters written and not yet saved asks first;
 *   · writing a form post lost (signed out, expired, server down) is given back;
 *   · a required field hidden in a closed section is opened, or named;
 *   · a "Loading…" left on screen with nothing loading becomes "This didn't
 *     load." with Reload page (its request failed and the page never said).
 *
 * Uploads (ADR 0120): fetch() cannot say how much has gone up, so an upload a
 * person started is sent through XMLHttpRequest instead, and the page script
 * still gets an ordinary Response. While it goes: the bar fills, a note says
 * "Uploading “photo.jpg” · 45% · 1.2 of 2.7 MB" with Cancel upload, then
 * "Processing…" once every byte is up. A file over the host's limit
 * (<meta name="av-upload-max">) is refused when it is chosen and before it is
 * sent, in plain words, instead of after the whole wait.
 *
 * Only requests a person started count: those begun within GESTURE_MS of a click,
 * a key press or a submit, or while one of those is still out. Background polling
 * stays silent. Opt out with data-no-busy on an element or any ancestor.
 */
(function () {
  'use strict';
  if (!window.fetch || window.__avBusy) return;
  window.__avBusy = true;

  var SHOW_MS = 300, SLOW_MS = 8000, GESTURE_MS = 1500, CHAIN_MS = 15000, FORM_MS = 12000;
  var trigger = null, gestureAt = 0, active = 0, shownAt = 0;
  var showTimer = 0, slowTimer = 0, toastTimer = 0;
  var bar, toast, live, upl, uplText, uplTrack, uplCancel;
  var uploads = [], writes = 0, inflight = 0, stuckTimer = 0, quietSince = Date.now();                                   /* {loaded, total, name, sent, xhr} */

  /* ── Styles: one block, injected, so every page gets it with no stylesheet change ── */
  var css = ''
    + '.av-busy-bar{position:fixed;top:0;left:0;right:0;height:3px;z-index:2147483646;pointer-events:none;opacity:0;transition:opacity .2s;overflow:hidden}'
    + '.av-busy-bar.on{opacity:1}'
    + '.av-busy-bar i{position:absolute;top:0;bottom:0;left:-40%;width:40%;background:linear-gradient(90deg,#E19A0B,#F7C45A);border-radius:0 2px 2px 0;animation:av-busy-run 1.1s ease-in-out infinite}'
    + '@keyframes av-busy-run{0%{left:-40%;width:40%}60%{left:60%;width:30%}100%{left:100%;width:10%}}'
    + '.av-busy{position:relative;cursor:progress!important;color:transparent!important}'
    + '.av-busy>*{visibility:hidden}'
    + '.av-busy>.av-busy-spin{visibility:visible;position:absolute;left:50%;top:50%;width:1.05em;height:1.05em;margin:-.525em 0 0 -.525em;border:2px solid var(--av-busy-c,currentColor);border-right-color:transparent;border-radius:50%;animation:av-busy-spin .7s linear infinite}'
    + 'input.av-busy{color:inherit!important;opacity:.6}'
    + '@keyframes av-busy-spin{to{transform:rotate(360deg)}}'
    + '.av-busy-toast{position:fixed;left:50%;bottom:max(20px,env(safe-area-inset-bottom));transform:translate(-50%,12px);z-index:2147483647;max-width:min(92vw,460px);padding:11px 16px;border-radius:10px;background:#111827;color:#FAF9F6;font:500 14px/1.45 "Source Sans 3",system-ui,sans-serif;box-shadow:0 8px 28px rgba(17,24,39,.22);opacity:0;pointer-events:none;transition:opacity .2s,transform .2s}'
    + '.av-busy-toast.on{opacity:1;transform:translate(-50%,0);pointer-events:auto}'
    + '.av-busy-toast.bad{border-left:3px solid #F3B416}'
    + '.av-busy-bar.det i{animation:none;left:0;border-radius:0;transition:width .25s}'
    + '.av-busy-upl{position:fixed;left:50%;bottom:max(20px,env(safe-area-inset-bottom));transform:translate(-50%,12px);z-index:2147483647;width:min(92vw,420px);box-sizing:border-box;padding:12px 14px 12px 16px;border-radius:10px;background:#111827;color:#FAF9F6;font:500 14px/1.4 "Source Sans 3",system-ui,sans-serif;box-shadow:0 8px 28px rgba(17,24,39,.22);display:grid;grid-template-columns:1fr auto;gap:8px 12px;align-items:center;opacity:0;pointer-events:none;transition:opacity .2s,transform .2s}'
    + '.av-busy-upl.on{opacity:1;transform:translate(-50%,0);pointer-events:auto}'
    + '.av-busy-upl span{overflow-wrap:anywhere}'
    + '.av-busy-upl div{grid-column:1/-1;height:4px;border-radius:2px;background:rgba(250,249,246,.18);overflow:hidden}'
    + '.av-busy-upl div i{display:block;height:100%;width:0;background:#F3B416;transition:width .25s}'
    + '.av-busy-upl button{font:600 13px/1 "Source Sans 3",system-ui,sans-serif;color:#F7C45A;background:none;border:1px solid rgba(247,196,90,.55);border-radius:999px;padding:7px 12px;cursor:pointer}'
    + '.av-busy-upl button:focus-visible{outline:2px solid #F7C45A;outline-offset:2px}'
    + '.av-busy-upl button[hidden]{display:none}'
    + '.av-busy-retry{font:inherit;font-weight:600;color:#8A6406;background:none;border:0;padding:0;text-decoration:underline;text-underline-offset:3px;cursor:pointer}'
    + '[data-theme=dark] .av-busy-retry{color:#F7C45A}'
    + '.av-busy-sr{position:absolute;width:1px;height:1px;margin:-1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}'
    + '@media (prefers-reduced-motion:reduce){.av-busy-bar i{animation-duration:2.4s}.av-busy>.av-busy-spin{animation-duration:1.6s}}';

  function ready(fn) { if (document.body) fn(); else document.addEventListener('DOMContentLoaded', fn); }
  ready(function () {
    var st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);
    bar = document.createElement('div'); bar.className = 'av-busy-bar'; bar.setAttribute('aria-hidden', 'true'); bar.appendChild(document.createElement('i'));
    toast = document.createElement('div'); toast.className = 'av-busy-toast'; toast.setAttribute('role', 'status');
    live = document.createElement('div'); live.className = 'av-busy-sr'; live.setAttribute('aria-live', 'polite');
    upl = document.createElement('div'); upl.className = 'av-busy-upl'; upl.setAttribute('role', 'status');
    uplText = document.createElement('span');
    uplCancel = document.createElement('button'); uplCancel.type = 'button'; uplCancel.textContent = 'Cancel upload';
    uplCancel.addEventListener('click', function () { uploads.slice().forEach(function (u) { if (u.xhr) { u.cancelled = true; u.xhr.abort(); } }); });
    var tr = document.createElement('div'); tr.setAttribute('role', 'progressbar'); tr.setAttribute('aria-valuemin', '0'); tr.setAttribute('aria-valuemax', '100'); tr.setAttribute('aria-label', 'Upload progress');
    uplTrack = document.createElement('i'); tr.appendChild(uplTrack);
    upl.appendChild(uplText); upl.appendChild(uplCancel); upl.appendChild(tr);
    document.body.appendChild(bar); document.body.appendChild(toast); document.body.appendChild(live); document.body.appendChild(upl);
    watchErrors();
    /* After load: in Chrome, what the post's page stored can reach a very fast next page a moment late. */
    if (document.readyState === 'complete') setTimeout(giveBackWriting, 50); else window.addEventListener('load', function () { setTimeout(giveBackWriting, 50); });
  });

  function optedOut(el) { return !!(el && el.closest && el.closest('[data-no-busy]')); }
  function say(text) { if (live) { live.textContent = ''; setTimeout(function () { live.textContent = text; }, 30); } }
  function showToast(text, bad, ms) {
    if (!toast) return;
    toast.textContent = text; toast.classList.toggle('bad', !!bad); toast.classList.add('on');
    toast.setAttribute('role', bad ? 'alert' : 'status');
    clearTimeout(toastTimer);
    if (ms) toastTimer = setTimeout(hideToast, ms);
  }
  function hideToast() { if (toast) toast.classList.remove('on'); }

  /* alert() blocks the page and looks like a fault: the same quiet note instead. */
  var BADWORDS = /could not|couldn.t|failed|not (saved|allowed|sent|found|moved|added)|error|refused|invalid|too (big|many|long)|please (choose|enter|sign)|missing|denied|expired/i;
  var nativeAlert = window.alert;
  window.alert = function (msg) {
    var t = String(msg == null ? '' : msg).trim();
    if (!toast || !t) return nativeAlert.call(window, msg);
    showToast(t, BADWORDS.test(t), Math.min(12000, 4000 + t.length * 60));
  };

  /* Is this text already on screen (the page said it)? */
  var OURS = '.av-busy-toast, .av-busy-sr, .av-busy-upl';
  function onScreen(text) {
    var t = String(text).replace(/\s+/g, ' ').trim().slice(0, 80);
    if (!t) return true;
    var all = (document.body && document.body.innerText || '');
    document.querySelectorAll(OURS).forEach(function (o) {   /* our own note keeps its last words; it is last on the page */
      var x = o.innerText, i = x ? all.lastIndexOf(x) : -1; if (i >= 0) all = all.slice(0, i) + ' ' + all.slice(i + x.length);
    });
    return all.replace(/\s+/g, ' ').indexOf(t) >= 0;
  }

  /* Is that text in a part of the page a screen reader is told about (a live region)? */
  function heard(text) {
    var t = String(text).replace(/\s+/g, ' ').trim().slice(0, 80);
    var w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, null), n;
    while ((n = w.nextNode())) if (n.nodeValue.replace(/\s+/g, ' ').indexOf(t.slice(0, 40)) >= 0) {
      var el = n.parentElement;
      if (!el || el.closest(OURS)) continue;
      return !!el.closest('[aria-live]:not([aria-live=off]), [role=alert], [role=status]');
    }
    return false;
  }

  /* ── An error the page shows only to the eye ── */
  /* 56 places reveal an error box (bad.hidden = false) and 37 error boxes are
     not live regions: seen, never heard. Whatever text appears in one is said. */
  var ERRBOX = '.err, .error, .bad, .is-error, .field-error, .form-error, [data-err], [class*="-err"], [class*="-error"], [data-error]';
  var lastHeard = '', heardAt = 0, errQ = 0;
  function watchErrors() {
    if (!window.MutationObserver) return;
    new MutationObserver(function (ms) {
      var hit = null;
      for (var i = 0; i < ms.length && !hit; i++) {
        var t = ms[i].target, el = t.nodeType === 1 ? t : t.parentElement;
        if (ms[i].type === 'childList') for (var j = 0; j < ms[i].addedNodes.length && !hit; j++) {
          var a = ms[i].addedNodes[j]; if (a.nodeType === 1 && a.matches && a.matches(ERRBOX)) hit = a;
        }
        if (!hit && el && el.closest) hit = el.closest(ERRBOX);
      }
      if (!hit || hit.closest('.av-busy-toast, .av-busy-upl, [aria-live]:not([aria-live=off]), [role=alert], [role=status], [data-no-busy]')) return;
      clearTimeout(errQ);
      errQ = setTimeout(function () {
        var txt = (hit.innerText || '').replace(/\s+/g, ' ').trim();
        if (!txt || !hit.getClientRects().length || txt.length > 300) return;
        if (txt === lastHeard && Date.now() - heardAt < 3000) return;
        lastHeard = txt; heardAt = Date.now(); say(txt);
      }, 60);
    }).observe(document.body, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['hidden'] });
  }

  /* ── Writing not yet sent ── */
  /* Long writing (a box of 30+ characters) that has changed since the page
     opened or since the last save asks before the page is left. */
  var WRITE = 'textarea, [contenteditable=""], [contenteditable=true]';
  var clean = window.WeakMap ? new WeakMap() : null, typed = [];
  function textOf(el) { return el.tagName === 'TEXTAREA' ? el.value : (el.innerText || ''); }
  function noDraft(el) { return optedOut(el) || !!el.closest('[data-no-draft]'); }
  document.addEventListener('focusin', function (e) {
    var el = e.target && e.target.closest && e.target.closest(WRITE);
    if (el && clean && !clean.has(el)) clean.set(el, textOf(el));
  }, true);
  document.addEventListener('input', function (e) {
    var el = e.target && e.target.closest && e.target.closest(WRITE);
    if (!el || noDraft(el) || !clean) return;
    if (!clean.has(el)) clean.set(el, '');
    if (typed.indexOf(el) < 0) typed.push(el);
  }, true);
  function unsent() {
    return typed.some(function (el) {
      if (!el.isConnected || !el.getClientRects().length) return false;
      var v = textOf(el).trim();
      return v.length >= 30 && v !== String(clean.get(el) || '').trim();
    });
  }
  function settleWriting(scope) {   /* a save went through: what is in the boxes now is kept */
    typed = typed.filter(function (el) {
      if (scope && !scope.contains(el)) return true;
      clean.set(el, textOf(el)); return false;
    });
  }

  /* ── Writing lost to a form post that failed ── */
  /* A classic post can fail: signed out meanwhile, the session or token
     expired, the server down. The next page used to be all that was left.
     Long writing is kept for this tab (sessionStorage, 30 minutes) and given
     back on the form's page, unless the post plainly worked. */
  var KEY = 'av-unsent';
  function stash(f) {
    var fields = [];
    f.querySelectorAll('textarea[name]').forEach(function (t) {
      if (!t.disabled && !noDraft(t) && t.value.trim().length >= 40) fields.push({ n: t.name, v: t.value });
    });
    if (!fields.length) return;
    try { sessionStorage.setItem(KEY, JSON.stringify({ page: location.pathname + location.search, at: Date.now(), fresh: true, fields: fields })); } catch (er) {}
  }
  function giveBackWriting() {
    var d; try { d = JSON.parse(sessionStorage.getItem(KEY) || 'null'); } catch (er) { d = null; }
    if (!d || !d.fields) return;
    if (Date.now() - d.at > 30 * 60000) { sessionStorage.removeItem(KEY); return; }
    if (d.fresh) {                                       /* this page is the post's answer */
      var nav = performance.getEntriesByType && performance.getEntriesByType('navigation')[0];
      var code = nav && nav.responseStatus;
      var failed = (code && code >= 400) || !!document.querySelector('input[type=password]');
      if (!failed) { sessionStorage.removeItem(KEY); return; }
      d.fresh = false; sessionStorage.setItem(KEY, JSON.stringify(d));
    }
    if (location.pathname + location.search !== d.page) return;
    var back = 0;
    d.fields.forEach(function (x) {
      var t = document.querySelector('textarea[name="' + (window.CSS && CSS.escape ? CSS.escape(x.n) : x.n) + '"]');
      if (t && !t.value.trim()) { t.value = x.v; t.dispatchEvent(new Event('input', { bubbles: true })); back++; }
    });
    sessionStorage.removeItem(KEY);
    if (back) showToast('What you wrote was not sent, so it is back in the box. Send it again when you are ready.', false, 9000);
  }

  /* ── A required field the person cannot see ── */
  /* A required field in a closed section stops the form, and the browser says
     nothing about a field it cannot show: the button seemed to do nothing. */
  /* A field inside a closed <details> still has a box in Chrome: ask the browser, and look for one. */
  function seen(el) {
    if (el.closest('details:not([open])') && !el.closest('details:not([open]) > summary')) return false;
    return el.checkVisibility ? el.checkVisibility({ visibilityProperty: true }) : !!el.getClientRects().length;
  }
  var invalidAt = 0;
  document.addEventListener('invalid', function (e) {
    var el = e.target; if (!el || optedOut(el) || Date.now() - invalidAt < 50) return;   /* one send fires them all at once: the first is enough */
    invalidAt = Date.now();
    if (seen(el)) return;                                 /* visible: the browser points to it itself */
    for (var d = el.closest('details:not([open])'); d; d = d.parentElement && d.parentElement.closest('details:not([open])')) d.open = true;
    setTimeout(function () {
      if (seen(el)) { el.focus(); if (el.reportValidity) el.reportValidity(); return; }
      var lab = (el.labels && el.labels[0] && el.labels[0].innerText) || el.getAttribute('aria-label') || el.placeholder || el.name || 'a field';
      showToast('Fill in “' + lab.replace(/\s*\*\s*$/, '').trim() + '” first. ' + (el.validationMessage || ''), true, 8000);
    }, 0);
  }, true);

  /* ── Who started it ── */
  var TEXT = 'textarea, [contenteditable=""], [contenteditable=true], input:not([type]), input[type=text], input[type=search], input[type=email], input[type=tel], input[type=url], input[type=number], input[type=password]';
  function gesture(el) {
    /* Clicking into a box to type is not an action: what typing sends by itself stays silent. */
    if (el && el.closest && el.closest(TEXT)) { gestureAt = 0; trigger = null; return; }
    var b = el && el.closest ? el.closest('button, input[type=submit], input[type=button], [role=button], a[data-busy]') : null;
    trigger = b && !optedOut(b) ? b : null;
    gestureAt = Date.now();
  }
  document.addEventListener('click', function (e) {
    /* A button already waiting on its request swallows the second press. */
    var b = e.target && e.target.closest && e.target.closest('[data-av-busy]');
    if (b) { e.preventDefault(); e.stopImmediatePropagation(); return; }
    gesture(e.target);
  }, true);
  /* Enter acts anywhere (it submits); Space only presses a button or a link. Space typed in text is not an
     action, so what typing sends on its own (the "is typing…" ping) stays silent. */
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Enter') { gestureAt = Date.now(); trigger = null; var t = e.target; var f = t && t.closest && t.closest('form'); if (f) gesture(f.querySelector('[type=submit], button:not([type=button])') || t); }
    else if (e.key === ' ' && e.target && e.target.closest && e.target.closest('button, input[type=submit], input[type=button], [role=button], a[href]')) gesture(e.target);
  }, true);

  /* ── The button ── */
  function hold(el) {
    if (!el || el.hasAttribute('data-av-busy')) return false;
    el.setAttribute('data-av-busy', '1');
    el.setAttribute('aria-busy', 'true');
    return true;
  }
  function look(el) {
    if (!el || !el.hasAttribute('data-av-busy') || el.classList.contains('av-busy')) return;
    try { el.style.setProperty('--av-busy-c', getComputedStyle(el).color); } catch (e) { /* old browser */ }
    el.classList.add('av-busy');
    if (el.tagName !== 'INPUT') {
      var s = document.createElement('span'); s.className = 'av-busy-spin'; s.setAttribute('aria-hidden', 'true'); el.appendChild(s);
    }
  }
  function release(el) {
    if (!el) return;
    el.removeAttribute('data-av-busy'); el.removeAttribute('aria-busy');
    el.classList.remove('av-busy'); el.style.removeProperty('--av-busy-c');
    var s = el.querySelector(':scope > .av-busy-spin'); if (s) s.remove();
  }

  /* ── The bar ── */
  function start() {
    active++;
    if (active > 1) return;
    clearTimeout(showTimer); clearTimeout(slowTimer);
    showTimer = setTimeout(function () { if (active > 0 && bar) { bar.classList.add('on'); shownAt = Date.now(); say('Working…'); } }, SHOW_MS);
    slowTimer = setTimeout(function () { if (active > 0 && !uploads.length) showToast('Still working… this is taking longer than usual.', false, 0); }, SLOW_MS);
  }
  function stop() {
    active = Math.max(0, active - 1);
    if (active > 0) return;
    clearTimeout(showTimer); clearTimeout(slowTimer);
    if (bar) bar.classList.remove('on');
    if (toast && toast.classList.contains('on') && !toast.classList.contains('bad')) hideToast();
  }

  /* ── Every request a person started ── */
  var orig = window.fetch;
  window.fetch = function (input, init) {
    inflight++;
    var settle = function () { inflight = Math.max(0, inflight - 1); if (!inflight) { quietSince = Date.now(); lookForStuck(4100); } };
    var q = counted.apply(this, arguments);
    q.then(settle, settle);
    /* Any save that went through, a person's or an autosave: the writing in the boxes is kept. */
    if (!/^(GET|HEAD)$/i.test(String((init && init.method) || (input && input.method) || 'GET'))) q.then(function (r) {
      if (!r || !r.ok) return;
      if (!/json/i.test((r.headers && r.headers.get('content-type')) || '')) { settleWriting(); return; }
      r.clone().json().then(function (d) { if (!(d && (d.ok === false || d.success === false))) settleWriting(); }, function () {});
    }, function () {});
    return q;
  };
  function counted(input, init) {
    var now = Date.now();
    var mine = (now - gestureAt < GESTURE_MS) || (active > 0 && now - gestureAt < CHAIN_MS);
    if (!mine || (init && init.avQuiet)) return orig.apply(this, arguments);
    var files = filesOf(init), p;
    if (files.length && typeof input === 'string' && sameOrigin(input) && window.XMLHttpRequest) {
      var big = tooBig(files);
      if (big) {
        refuse(big);
        var no = new Response(JSON.stringify({ ok: false, error: big }), { status: 413, headers: { 'Content-Type': 'application/json' } });
        no.avRefused = true;                         /* already said: not said twice */
        p = Promise.resolve(no);
      } else {
        p = sendWithProgress(input, init, files);
      }
    } else {
      p = orig.apply(this, arguments);
    }
    /* A button its own script already disabled ("Saving…") keeps its own wording: only the bar is added. */
    var el = trigger && !trigger.disabled ? trigger : null, held = hold(el);
    var looks = held ? setTimeout(function () { look(el); }, SHOW_MS) : 0;
    start();
    var write = !/^(GET|HEAD)$/i.test(String((init && init.method) || 'GET'));
    if (write) writes++;
    function done() { clearTimeout(looks); if (held) release(el); stop(); if (write) writes = Math.max(0, writes - 1); }
    p.then(function (r) {
      done();
      if (r && r.status >= 500) showToast('Something went wrong on our side. Please try again in a moment.', true, 7000);
      else if (r && !r.avRefused && r.status !== 413) unsaid(r);
      else if (r && r.status === 413 && !r.avRefused) r.clone().json().then(function (d) { showToast((d && d.error) || tooBigText(), true, 9000); }, function () { showToast(tooBigText(), true, 9000); });
    }, function (err) {
      done();
      if (err && err.name === 'AbortError') { if (err.avCancelled) showToast('Upload cancelled. Nothing was saved.', false, 4000); return; }
      showToast(navigator.onLine === false
        ? 'You are offline. Nothing was sent. Try again when you are back online.'
        : 'We could not reach Afrovanguard. Check your connection and try again.', true, 8000);
    });
    return p;
  }

  /* ── What the page left unsaid ── */
  var SIGNED_OUT = 'You have been signed out. Sign in again, then try once more.';
  var TOO_MANY = 'Too many tries just now. Wait a minute, then try again.';
  function unsaid(r) {
    var ct = (r.headers && r.headers.get('content-type')) || '';
    var read = /json/i.test(ct) ? r.clone().json().catch(function () { return null; }) : Promise.resolve(null);
    read.then(function (d) {
      var err = d && typeof d === 'object' && (d.ok === false || d.success === false) && typeof d.error === 'string' ? d.error.trim() : '';
      var own = r.status === 401 ? SIGNED_OUT : r.status === 429 ? TOO_MANY : '';
      if (!err && !own) return;
      /* Give the page its moment to say it; only if it did not, say it here. */
      setTimeout(function () {
        if (err && onScreen(err)) { if (!heard(err)) say(err); return; }   /* seen, but a screen reader was not told */
        if (!err && own && onScreen(own)) return;
        var text = err || own;
        if (r.status === 401 && err && !/sign/i.test(err)) text = err + ' ' + SIGNED_OUT;
        showToast(text, true, Math.min(12000, 5000 + text.length * 50));
      }, 900);
    });
  }

  /* ── A "Loading…" with nothing loading ── */
  var LOADING = /^Loading(…|\.\.\.)$/;
  function lookForStuck(ms) { clearTimeout(stuckTimer); stuckTimer = setTimeout(scanStuck, ms); }
  function scanStuck() {
    if (inflight || document.hidden || !document.body) return;
    if (Date.now() - quietSince < 4000) { lookForStuck(4000 - (Date.now() - quietSince) + 50); return; }
    var w = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, null), n, hits = [];
    while ((n = w.nextNode())) {
      if (!LOADING.test(n.nodeValue.trim())) continue;
      var el = n.parentElement;
      if (!el || el.children.length || optedOut(el) || el.closest('script,style,template,[hidden],.av-busy-toast,.av-busy-upl')) continue;
      var r = el.getBoundingClientRect();
      if (!r.width || r.bottom < 0 || r.top > innerHeight) continue;            /* only what a person is looking at */
      hits.push(el);                                                            /* nothing has loaded for 4 seconds: it is not coming */
    }
    hits.forEach(function (el) {
      el.setAttribute('data-av-stuck', '');
      el.textContent = 'This didn’t load. ';
      var b = document.createElement('button'); b.type = 'button'; b.className = 'av-busy-retry'; b.textContent = 'Reload page';
      b.addEventListener('click', function () { location.reload(); });
      el.appendChild(b);
    });
    if (hits.length) say('Part of this page didn’t load.');
  }
  window.addEventListener('load', function () { lookForStuck(6000); });
  var scrollT = 0;
  window.addEventListener('scroll', function () { clearTimeout(scrollT); scrollT = setTimeout(function () { if (!inflight) lookForStuck(1500); }, 800); }, { passive: true });   /* a list scrolled to starts its own load first */

  /* ── Uploads ── */
  function sameOrigin(u) { try { return new URL(u, location.href).origin === location.origin; } catch (e) { return false; } }
  function filesOf(init) {
    var b = init && init.body, out = [];
    if (!b) return out;
    if (typeof FormData !== 'undefined' && b instanceof FormData) { b.forEach(function (v) { if (typeof Blob !== 'undefined' && v instanceof Blob && v.size > 0) out.push(v); }); }
    else if (typeof Blob !== 'undefined' && b instanceof Blob && b.size > 0) out.push(b);
    return out;
  }
  function maxBytes() { var m = document.querySelector('meta[name="av-upload-max"]'); var n = m ? parseInt(m.getAttribute('content'), 10) : 0; return n > 0 ? n : 0; }
  function mb(n) { if (n >= 1048576) { var m = n / 1048576; return (m >= 10 || Math.floor(m) === m ? Math.round(m) : m.toFixed(1)) + ' MB'; } return Math.max(1, Math.round(n / 1024)) + ' KB'; }
  function nameOf(files) { return files.length > 1 ? files.length + ' files' : '“' + (files[0].name || 'your file') + '”'; }
  function tooBigText() { var m = maxBytes(); return 'That file is too big to upload.' + (m ? ' The most you can send at once is ' + mb(m) + '.' : ''); }
  function tooBig(files) {
    var m = maxBytes(); if (!m) return '';
    var total = 0; files.forEach(function (f) { total += f.size; });
    if (total <= m) return '';
    return nameOf(files) + ' is ' + mb(total) + '. The most you can send at once is ' + mb(m) + '. Choose a smaller file and try again.';
  }
  function refuse(text) { showToast(text, true, 10000); }

  function paint() {
    if (!upl) return;
    if (!uploads.length) { upl.classList.remove('on'); if (bar) { bar.classList.remove('det'); bar.firstChild.style.width = ''; } return; }
    var loaded = 0, total = 0, sent = true;
    uploads.forEach(function (u) { loaded += u.loaded; total += u.total; sent = sent && u.sent; });
    var pct = total ? Math.min(100, Math.floor(loaded * 100 / total)) : 0;
    var name = uploads.length > 1 ? uploads.length + ' uploads' : uploads[0].name;
    uplText.textContent = sent ? 'Processing ' + name + '…' : 'Uploading ' + name + ' · ' + pct + '% · ' + mb(loaded) + ' of ' + mb(total);
    uplTrack.style.width = (sent ? 100 : pct) + '%';
    uplTrack.parentNode.setAttribute('aria-valuenow', String(sent ? 100 : pct));
    uplCancel.hidden = sent;
    if (bar) { bar.classList.add('det', 'on'); bar.firstChild.style.width = (sent ? 100 : pct) + '%'; }
    if (!upl.classList.contains('on')) { upl.classList.add('on'); say('Uploading ' + name + '.'); }
    hideToast();
  }

  /* fetch() for an upload, through XMLHttpRequest so the bytes going up can be counted. */
  function sendWithProgress(url, init, files) {
    return new Promise(function (resolve, reject) {
      var x = new XMLHttpRequest(), total = 0;
      files.forEach(function (f) { total += f.size; });
      var u = { loaded: 0, total: total, name: nameOf(files), sent: false, xhr: x, cancelled: false };
      var shown = setTimeout(function () { uploads.push(u); paint(); }, SHOW_MS);
      function end() { clearTimeout(shown); var i = uploads.indexOf(u); if (i >= 0) { uploads.splice(i, 1); } paint(); }
      x.open(String(init.method || 'POST').toUpperCase(), url, true);
      var h = init.headers;
      if (h) {
        if (typeof Headers !== 'undefined' && h instanceof Headers) h.forEach(function (v, k) { x.setRequestHeader(k, v); });
        else if (Array.isArray(h)) h.forEach(function (kv) { x.setRequestHeader(kv[0], kv[1]); });
        else Object.keys(h).forEach(function (k) { x.setRequestHeader(k, h[k]); });
      }
      x.withCredentials = init.credentials === 'include';
      x.responseType = 'blob';
      x.upload.onprogress = function (e) { u.loaded = e.loaded; if (e.lengthComputable) u.total = e.total; if (uploads.indexOf(u) >= 0) paint(); };
      x.upload.onload = function () { u.loaded = u.total; u.sent = true; if (uploads.indexOf(u) >= 0) paint(); };
      x.onload = function () {
        end();
        if (x.status < 200 || x.status > 599) { reject(new TypeError('Failed to fetch')); return; }
        var hd = new Headers();
        x.getAllResponseHeaders().trim().split(/[\r\n]+/).forEach(function (line) { var i = line.indexOf(':'); if (i > 0) { try { hd.append(line.slice(0, i).trim(), line.slice(i + 1).trim()); } catch (e) { /* a header fetch would not allow */ } } });
        var empty = [204, 205, 304].indexOf(x.status) >= 0;
        var r = new Response(empty ? null : x.response, { status: x.status, statusText: x.statusText, headers: hd });
        try { Object.defineProperty(r, 'url', { value: x.responseURL || '' }); } catch (e) { /* read-only in an old browser */ }
        resolve(r);
      };
      x.onerror = x.ontimeout = function () { end(); reject(new TypeError('Failed to fetch')); };
      x.onabort = function () { end(); var e; try { e = new DOMException(u.cancelled ? 'The upload was cancelled.' : 'The operation was aborted.', 'AbortError'); } catch (er) { e = new Error('aborted'); e.name = 'AbortError'; } e.avCancelled = u.cancelled; reject(e); };
      if (init.signal) { if (init.signal.aborted) { x.abort(); return; } init.signal.addEventListener('abort', function () { x.abort(); }); }
      x.send(init.body);
    });
  }

  /* Told when the file is chosen, not after the wait. */
  document.addEventListener('change', function (e) {
    var el = e.target;
    if (!el || el.type !== 'file' || !el.files || !el.files.length || optedOut(el)) return;
    var big = tooBig(Array.prototype.slice.call(el.files));
    if (big) refuse(big);
  }, true);

  /* ── A classic form post: the next page is on its way ── */
  document.addEventListener('submit', function (e) {
    var f = e.target, by = e.submitter || (f.querySelector && f.querySelector('[type=submit]'));
    if (optedOut(f) || (f.target && f.target !== '_self')) return;
    trigger = by && !optedOut(by) ? by : null; gestureAt = Date.now();   /* Enter in a field submits too */
    var ff = [];
    if (f.querySelectorAll) f.querySelectorAll('input[type=file]').forEach(function (i) { if (!i.disabled && i.files) ff = ff.concat(Array.prototype.slice.call(i.files)); });
    ff = ff.filter(function (x) { return x.size > 0; });
    var big = ff.length ? tooBig(ff) : '';
    if (big) { e.preventDefault(); e.stopImmediatePropagation(); refuse(big); return; }
    stash(f);                                    /* now: the next page can start before a timer runs */
    setTimeout(function () {
      if (e.defaultPrevented) { try { sessionStorage.removeItem(KEY); } catch (er) {} return; }   /* a script took it over: fetch() covers it */
      settleWriting(f);
      var held = by && !optedOut(by) && hold(by);
      if (held) setTimeout(function () { look(by); }, SHOW_MS);
      start();
      if (ff.length) { var tot = 0; ff.forEach(function (x) { tot += x.size; }); if (tot >= 262144) showToast('Uploading ' + nameOf(ff) + ' (' + mb(tot) + ')… Keep this page open until it finishes.', false, 0); }
      /* A form that answers with a download never leaves the page: give the button back. */
      if (!ff.length) setTimeout(function () { if (held) release(by); stop(); }, FORM_MS);   /* an upload takes as long as it takes */
    }, 0);
  }, true);
  /* Back to a page from the cache: nothing is pending any more. */
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) return;
    document.querySelectorAll('[data-av-busy]').forEach(release);
    active = 0; stop();
  });

  /* ── Following a link: the next page is on its way ── */
  document.addEventListener('click', function (e) {
    if (e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var a = e.target && e.target.closest && e.target.closest('a[href]');
    if (!a || optedOut(a) || a.hasAttribute('download') || (a.target && a.target !== '_self')) return;
    var u; try { u = new URL(a.href, location.href); } catch (er) { return; }
    if (u.origin !== location.origin || !/^https?:$/.test(u.protocol)) return;
    if (u.pathname === location.pathname && u.search === location.search) return;   /* a #section on this page */
    setTimeout(function () {
      if (e.defaultPrevented) return;                                              /* a script took the link over */
      start();
      setTimeout(stop, FORM_MS);                                                   /* a link that downloads never leaves */
    }, 0);
  });

  /* ── Leaving while a save or an upload is still going ── */
  window.addEventListener('beforeunload', function (e) {
    if (writes > 0 || uploads.length || unsent()) { e.preventDefault(); e.returnValue = ''; return ''; }
  });

  /* ── Connection ── */
  window.addEventListener('offline', function () { showToast('You are offline. Changes will not save until you are back online.', true, 0); });
  window.addEventListener('online', function () { showToast('Back online.', false, 2500); });

  /* For page scripts and tests: mark any element busy around a promise. */
  window.avBusy = function (el, promise) {
    var held = hold(el); if (held) look(el); start();
    return Promise.resolve(promise).finally(function () { if (held) release(el); stop(); });
  };
})();
