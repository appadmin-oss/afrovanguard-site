/* avcal.js: the month page (events/calendar.php, ADR 0085).
 * Without it every day is a link to its place in the "Day by day" list, which shows the whole month.
 * With it the list shows one chosen day, the days form one tab stop moved with the arrow keys
 * (roving tabindex, after the WAI-ARIA date grid pattern), Page Up and Page Down change the month,
 * a status line says which day is showing, and on a desktop the calendar is sized to the screen. */
(function () {
  'use strict';
  var app = document.querySelector('.avcal-app');
  if (!app) return;
  var root = document.documentElement;
  var links = Array.prototype.slice.call(app.querySelectorAll('.avcal-dlink'));
  var days = document.getElementById('avcal-days');
  var live = document.getElementById('avcal-live');
  var all = app.querySelector('.avcal-all');
  var agenda = document.getElementById('avcal-agenda');
  var KEY = 'avcal-keys';

  /* Fit to the screen: the top of the calendar is wherever the site's nav ends. */
  var fit = function () {
    var top = app.getBoundingClientRect().top + window.scrollY;
    root.style.setProperty('--avcal-top', Math.round(top) + 'px');
  };
  fit();
  window.addEventListener('resize', fit);

  /* What to show (ADR 0083): each kind's button hides or shows it on the grid and in the list at
     once; "Members only" leaves members' and team items. Remembered on this device. */
  var filter = app.querySelector('.avcal-filter');
  if (filter) {
    var FKEY = 'avcal-filter';
    var saved = {};
    try { saved = JSON.parse(localStorage.getItem(FKEY) || '{}') || {}; } catch (e) { saved = {}; }
    var btns = Array.prototype.slice.call(filter.querySelectorAll('.avcal-fbtn'));
    var apply = function () {
      btns.forEach(function (b) {
        var k = b.getAttribute('data-f'), only = b.getAttribute('data-only');
        if (k) { var off = saved[k] === false; b.setAttribute('aria-pressed', off ? 'false' : 'true'); app.classList.toggle('avcal-hide-' + k, off); }
        if (only) { var on = saved['only-' + only] === true; b.setAttribute('aria-pressed', on ? 'true' : 'false'); app.classList.toggle('avcal-only-' + only, on); }
      });
    };
    btns.forEach(function (b) {
      b.addEventListener('click', function () {
        var k = b.getAttribute('data-f'), only = b.getAttribute('data-only');
        if (k) saved[k] = b.getAttribute('aria-pressed') === 'false';
        if (only) saved['only-' + only] = b.getAttribute('aria-pressed') !== 'true';
        try { localStorage.setItem(FKEY, JSON.stringify(saved)); } catch (e) {}
        apply();
        var hidden = btns.filter(function (x) { return x.getAttribute('data-f') && x.getAttribute('aria-pressed') === 'false'; }).map(function (x) { return x.textContent.trim(); });
        if (live) { live.textContent = ''; var t = (saved['only-private'] ? 'Members only. ' : '') + (hidden.length ? 'Hidden: ' + hidden.join(', ') + '.' : 'Showing everything.'); setTimeout(function () { live.textContent = t; }, 30); }
      });
    });
    apply();
    filter.hidden = false;
  }

  if (!links.length || !days) return;
  days.classList.add('is-one');
  if (all) all.hidden = false;
  var current = null;

  var itemFor = function (a) { return document.getElementById('d-' + a.getAttribute('data-day')); };
  var say = function (text) { if (live) { live.textContent = ''; setTimeout(function () { live.textContent = text; }, 30); } };

  var choose = function (a, opts) {
    opts = opts || {};
    if (current) {
      current.setAttribute('tabindex', '-1');
      current.classList.remove('is-sel');
      current.closest('td').classList.remove('avcal-day--sel');
      var was = itemFor(current); if (was) was.classList.remove('is-sel');
    }
    current = a;
    a.setAttribute('tabindex', '0');
    a.classList.add('is-sel');
    a.closest('td').classList.add('avcal-day--sel');
    var li = itemFor(a);
    if (li) {
      li.classList.add('is-sel');
      if (agenda && days.classList.contains('is-one')) agenda.scrollTop = 0;
      else if (agenda) agenda.scrollTop = li.offsetTop - agenda.offsetTop - 8;
    }
    if (opts.focus) a.focus();
    if (opts.announce) say('Showing ' + a.getAttribute('aria-label'));
  };

  links.forEach(function (a, i) {
    a.setAttribute('tabindex', '-1');
    a.addEventListener('click', function (ev) {
      ev.preventDefault();
      choose(a, { announce: true });
    });
    a.addEventListener('keydown', function (ev) {
      var to = null, step = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 }[ev.key];
      if (step) to = links[i + step] || null;
      else if (ev.key === 'Home') to = links[Math.max(0, i - (i + firstDow) % 7)];
      else if (ev.key === 'End') to = links[Math.min(links.length - 1, i + 6 - (i + firstDow) % 7)];
      else if (ev.key === 'PageUp' || ev.key === 'PageDown') {
        var nav = app.querySelector('.avcal-nav a[rel="' + (ev.key === 'PageUp' ? 'prev' : 'next') + '"]');
        ev.preventDefault();
        if (nav) { try { sessionStorage.setItem(KEY, '1'); } catch (e) {} location.href = nav.href.replace(/#.*$/, ''); }
        return;
      } else return;
      ev.preventDefault();
      if (to) choose(to, { focus: true, announce: true });
    });
  });
  /* Monday-first: how far the 1st sits into its week, for Home and End. */
  var firstDow = (new Date(links[0].getAttribute('data-day') + 'T12:00:00').getDay() + 6) % 7;

  /* "+N more" in a cell picks that day rather than jumping down the page. */
  Array.prototype.forEach.call(app.querySelectorAll('.avcal-more[data-day]'), function (m) {
    m.addEventListener('click', function (ev) {
      var a = app.querySelector('.avcal-dlink[data-day="' + m.getAttribute('data-day') + '"]');
      if (!a) return;
      ev.preventDefault();
      choose(a, { focus: true, announce: true });
    });
  });

  if (all) all.addEventListener('click', function () {
    var on = all.getAttribute('aria-pressed') !== 'true';
    all.setAttribute('aria-pressed', on ? 'true' : 'false');
    days.classList.toggle('is-one', !on);
    choose(current, {});
    say(on ? 'Showing every day this month' : 'Showing ' + current.getAttribute('aria-label'));
  });

  /* Start on the day in the address, else today, else the first day with something on. */
  var hash = location.hash.replace(/^#d-/, '');
  var start = links.filter(function (a) { return a.getAttribute('data-day') === hash; })[0]
    || links.filter(function (a) { return a.closest('td').getAttribute('aria-current') === 'date'; })[0]
    || links.filter(function (a) { var li = itemFor(a); return li && !li.classList.contains('avcal-aday--empty') && !li.classList.contains('avcal-aday--quiet'); })[0]
    || links[0];
  var keyed = false;
  try { keyed = sessionStorage.getItem(KEY) === '1'; sessionStorage.removeItem(KEY); } catch (e) {}
  choose(start, { focus: keyed });
  if (keyed) say('Showing ' + start.getAttribute('aria-label'));
  else if (location.hash === '#avcal-h') { var h = document.getElementById('avcal-h'); if (h) h.focus(); }
})();
