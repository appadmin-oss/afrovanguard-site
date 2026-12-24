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
  var bar, toast, live;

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
    + '.av-busy-sr{position:absolute;width:1px;height:1px;margin:-1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}'
    + '@media (prefers-reduced-motion:reduce){.av-busy-bar i{animation-duration:2.4s}.av-busy>.av-busy-spin{animation-duration:1.6s}}';

  function ready(fn) { if (document.body) fn(); else document.addEventListener('DOMContentLoaded', fn); }
  ready(function () {
    var st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);
    bar = document.createElement('div'); bar.className = 'av-busy-bar'; bar.setAttribute('aria-hidden', 'true'); bar.appendChild(document.createElement('i'));
    toast = document.createElement('div'); toast.className = 'av-busy-toast'; toast.setAttribute('role', 'status');
    live = document.createElement('div'); live.className = 'av-busy-sr'; live.setAttribute('aria-live', 'polite');
    document.body.appendChild(bar); document.body.appendChild(toast); document.body.appendChild(live);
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

  /* ── Who started it ── */
  function gesture(el) {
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
  document.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') gesture(e.target); }, true);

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
    slowTimer = setTimeout(function () { if (active > 0) showToast('Still working… this is taking longer than usual.', false, 0); }, SLOW_MS);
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
    var now = Date.now();
    var mine = (now - gestureAt < GESTURE_MS) || (active > 0 && now - gestureAt < CHAIN_MS);
    var p = orig.apply(this, arguments);
    if (!mine || (init && init.avQuiet)) return p;
    /* A button its own script already disabled ("Saving…") keeps its own wording: only the bar is added. */
    var el = trigger && !trigger.disabled ? trigger : null, held = hold(el);
    var looks = held ? setTimeout(function () { look(el); }, SHOW_MS) : 0;
    start();
    function done() { clearTimeout(looks); if (held) release(el); stop(); }
    p.then(function (r) {
      done();
      if (r && r.status >= 500) showToast('Something went wrong on our side. Please try again in a moment.', true, 7000);
    }, function (err) {
      done();
      if (err && err.name === 'AbortError') return;
      showToast(navigator.onLine === false
        ? 'You are offline. Nothing was sent. Try again when you are back online.'
        : 'We could not reach Afrovanguard. Check your connection and try again.', true, 8000);
    });
    return p;
  };

  /* ── A classic form post: the next page is on its way ── */
  document.addEventListener('submit', function (e) {
    var f = e.target, by = e.submitter || (f.querySelector && f.querySelector('[type=submit]'));
    if (optedOut(f) || (f.target && f.target !== '_self')) return;
    trigger = by && !optedOut(by) ? by : null; gestureAt = Date.now();   /* Enter in a field submits too */
    setTimeout(function () {
      if (e.defaultPrevented) return;            /* a script took it over: fetch() covers it */
      var held = by && !optedOut(by) && hold(by);
      if (held) setTimeout(function () { look(by); }, SHOW_MS);
      start();
      /* A form that answers with a download never leaves the page: give the button back. */
      setTimeout(function () { if (held) release(by); stop(); }, FORM_MS);
    }, 0);
  }, true);
  /* Back to a page from the cache: nothing is pending any more. */
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) return;
    document.querySelectorAll('[data-av-busy]').forEach(release);
    active = 0; stop();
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
