/* projects/sts/lcasp/lcasp.js — the interactive parts of /projects/sts/lcasp/ (its index.php).
 *
 * Without this file every part is shown in full: every stage of the year,
 * both target figures, every way to help, all four money panes, each value's
 * meaning, and a gift worked out for one amount. This adds the play:
 *   [data-lc-funnel]   stages as tabs, with 100 dots (one per 30 children)
 *                      that light up for the children each stage carries
 *   [data-lc-tabs]     tabs (how to help; money and accountability)
 *   [data-lc-scope]    targets for all 10 centres or for one
 *   [data-lc-gift]     a slider: what an amount pays for, from the budget
 *   [data-lc-flip]     value cards that turn over to show their meaning
 *   [data-lc-sponsor]  pick a package; the email button names it
 *   [data-lc-acc]      accordions in a group open one at a time
 */
(function () {
  'use strict';
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };
  var still = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* Tabs, with arrow keys. onShow(i) lets a widget react. */
  function tabs(box, onShow) {
    var list = box.querySelector('[data-lc-tablist]'); if (!list) return;
    var tabs = $$('[role="tab"]', list);
    var panels = tabs.map(function (t) { return document.getElementById(t.getAttribute('aria-controls')); });
    if (!tabs.length || panels.some(function (p) { return !p; })) return;
    panels.forEach(function (p, i) { p.setAttribute('role', 'tabpanel'); p.setAttribute('aria-labelledby', tabs[i].id); p.tabIndex = 0; });
    var show = function (i, focus) {
      tabs.forEach(function (t, j) { var on = i === j; t.setAttribute('aria-selected', String(on)); t.tabIndex = on ? 0 : -1; panels[j].hidden = !on; });
      if (focus) { tabs[i].focus(); tabs[i].scrollIntoView({ block: 'nearest', inline: 'nearest' }); }
      if (onShow) onShow(i, tabs[i]);
    };
    tabs.forEach(function (t, i) {
      t.addEventListener('click', function () { show(i, false); });
      t.addEventListener('keydown', function (e) {
        var n = tabs.length, k = e.key, to = null;
        if (k === 'ArrowRight' || k === 'ArrowDown') to = (i + 1) % n;
        else if (k === 'ArrowLeft' || k === 'ArrowUp') to = (i - 1 + n) % n;
        else if (k === 'Home') to = 0; else if (k === 'End') to = n - 1;
        if (to !== null) { e.preventDefault(); show(to, true); }
      });
    });
    list.hidden = false;
    box.classList.add('is-tabs', 'is-live');
    show(0, false);
  }

  /* The dot funnel: 100 dots; a stage lights as many as it carries. */
  $$('[data-lc-funnel]').forEach(function (box) {
    var grid = box.querySelector('[data-lc-dots]');
    if (grid) {
      for (var i = 0; i < 100; i++) { var d = document.createElement('i'); d.style.setProperty('--i', still ? 0 : i); grid.appendChild(d); }
      grid.hidden = false;
    }
    var dots = grid ? $$('i', grid) : [];
    tabs(box, function (i, tab) {
      var lit = parseInt(tab.getAttribute('data-lit'), 10) || 0;
      dots.forEach(function (d, j) {
        d.classList.toggle('is-off', j >= lit);
        d.classList.toggle('is-gold', j < lit && i >= 3);   // after the summer: the leaders we raise
      });
    });
  });

  $$('[data-lc-tabs]').forEach(function (box) { tabs(box); });

  /* Targets: all 10 centres or one. */
  $$('[data-lc-scope]').forEach(function (box) {
    var sw = box.querySelector('[data-lc-switch]'); if (!sw) return;
    var btns = $$('button[data-scope]', sw);
    var set = function (scope) {
      btns.forEach(function (b) { b.setAttribute('aria-pressed', String(b.getAttribute('data-scope') === scope)); });
      $$('.lc-tiles b', box).forEach(function (b) { b.textContent = b.getAttribute('data-' + scope); });
      $$('.lc-tiles small', box).forEach(function (s) { s.textContent = s.getAttribute('data-other-' + scope); });
    };
    btns.forEach(function (b) { b.addEventListener('click', function () { set(b.getAttribute('data-scope')); }); });
    sw.hidden = false;
  });

  /* What a gift does: the slider walks a list of amounts; each result is the
     amount ÷ the budget's cost per child for that line. */
  $$('[data-lc-gift]').forEach(function (box) {
    var range = box.querySelector('[data-lc-gift-range]'), amt = box.querySelector('[data-lc-gift-amt]');
    var units, gifts;
    try { units = JSON.parse(box.getAttribute('data-units')); gifts = JSON.parse(box.getAttribute('data-gifts')); } catch (e) { return; }
    if (!range || !amt || !gifts.length) return;
    var fmt = function (n) { return '₦' + n.toLocaleString('en-NG'); };
    var count = function (el, to) {
      var from = parseInt((el.textContent || '0').replace(/\D/g, ''), 10) || 0;
      if (still || from === to) { el.textContent = to.toLocaleString('en-NG'); return; }
      var t0 = null, dur = 360;
      var step = function (t) { if (!t0) t0 = t; var p = Math.min(1, (t - t0) / dur); el.textContent = Math.round(from + (to - from) * (1 - Math.pow(1 - p, 3))).toLocaleString('en-NG'); if (p < 1) requestAnimationFrame(step); };
      requestAnimationFrame(step);
    };
    var update = function () {
      var g = gifts[parseInt(range.value, 10)] || gifts[0];
      amt.textContent = fmt(g);
      range.setAttribute('aria-valuetext', fmt(g));
      if (!still) { amt.classList.add('is-bump'); setTimeout(function () { amt.classList.remove('is-bump'); }, 180); }
      $$('[data-lc-unit]', box).forEach(function (el) { var u = units[el.getAttribute('data-lc-unit')]; if (u) count(el, Math.floor(g / u)); });
    };
    range.addEventListener('input', update);
    range.hidden = false;
    update();
  });

  /* Values: tap to turn over. */
  $$('[data-lc-flip]').forEach(function (b) {
    b.addEventListener('click', function () { b.setAttribute('aria-pressed', String(b.getAttribute('aria-pressed') !== 'true')); });
  });

  /* Sponsorship: the chosen package goes into the email's subject and the button. */
  $$('[data-lc-sponsor]').forEach(function (set) {
    var link = document.querySelector('[data-lc-sponsor-link]'); if (!link) return;
    var mail = link.getAttribute('data-mail') || '';
    var sync = function () {
      var c = set.querySelector('input:checked'); if (!c) return;
      var pkg = c.value;
      link.href = 'mailto:' + mail + '?subject=' + encodeURIComponent('LCASP 2027 sponsorship: ' + pkg)
        + '&body=' + encodeURIComponent('Hello,\n\nWe would like to talk about becoming a ' + pkg + ' of LCASP 2027.\n\nName:\nOrganisation:\nPhone:\n');
      link.textContent = 'Ask about ' + pkg.replace(/ \(.*\)$/, '');
    };
    set.addEventListener('change', sync);
    set.classList.add('is-live');
    sync();
  });

  /* Accordions: in a group, opening one closes the others. */
  document.addEventListener('toggle', function (e) {
    var d = e.target;
    if (!d || d.tagName !== 'DETAILS' || !d.open || !d.hasAttribute('data-lc-acc')) return;
    var g = d.getAttribute('data-lc-acc');
    $$('details[data-lc-acc="' + g + '"]').forEach(function (o) { if (o !== d) o.open = false; });
  }, true);
})();

/* Phones: the sticky section chips sit under the site header and mark the
   section on screen. */
(function () {
  'use strict';
  var bar = document.querySelector('[data-lc-jump]'); if (!bar) return;
  var head = document.querySelector('.avh-head, header');
  var setTop = function () { if (head) document.documentElement.style.setProperty('--lc-head', Math.round(head.getBoundingClientRect().height) + 'px'); };
  setTop(); window.addEventListener('resize', setTop);
  if (!('IntersectionObserver' in window)) return;
  var links = Array.prototype.slice.call(bar.querySelectorAll('a'));
  var byId = {}; links.forEach(function (a) { byId[a.getAttribute('href').slice(1)] = a; });
  var io = new IntersectionObserver(function (entries) {
    entries.forEach(function (en) {
      if (!en.isIntersecting) return;
      links.forEach(function (a) { a.classList.remove('is-here'); a.removeAttribute('aria-current'); });
      var a = byId[en.target.id]; if (!a) return;
      a.classList.add('is-here'); a.setAttribute('aria-current', 'true');
      a.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    });
  }, { rootMargin: '-45% 0px -50% 0px' });
  Object.keys(byId).forEach(function (id) { var el = document.getElementById(id); if (el) io.observe(el); });
})();

/* Phones: "Read more" and "Show all" open what the phone layout folds away
   (lcasp.css). On a wide screen there is nothing folded, so the buttons stay hidden. */
(function () {
  'use strict';
  var mq = window.matchMedia('(max-width: 759px)');
  Array.prototype.forEach.call(document.querySelectorAll('[data-lc-more]'), function (b) {
    var box = b.closest('[data-lc-more-box]'); if (!box) return;
    var label = b.textContent;
    var sync = function () { b.hidden = !mq.matches; };
    box.classList.add('is-folded');
    b.addEventListener('click', function () {
      var open = box.classList.toggle('is-open');
      b.setAttribute('aria-expanded', String(open));
      b.textContent = open ? (label.indexOf('Show') === 0 ? 'Show fewer' : 'Read less') : label;
    });
    sync(); (mq.addEventListener ? mq.addEventListener('change', sync) : mq.addListener(sync));
  });
})();
