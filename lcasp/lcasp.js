/* lcasp/lcasp.js — the interactive parts of /lcasp/ (lcasp/index.php).
 *
 * Without this file every part is shown in full: all five stages of a
 * child's year, both target figures on each tile, both money tables, every
 * package's description and every answer. This only adds ways to move
 * through them:
 *   [data-lc-tabs]     tabs (a child's year; the money) with arrow keys
 *   [data-lc-scope]    targets for all 10 centres or for one
 *   [data-lc-sponsor]  pick a package; the email button names it
 *   [data-lc-acc]      accordions in a group open one at a time
 */
(function () {
  'use strict';
  var $$ = function (sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); };

  /* Tabs. */
  $$('[data-lc-tabs]').forEach(function (box) {
    var list = box.querySelector('[data-lc-tablist]'); if (!list) return;
    var tabs = $$('[role="tab"]', list);
    var panels = tabs.map(function (t) { return document.getElementById(t.getAttribute('aria-controls')); });
    if (panels.some(function (p) { return !p; })) return;
    panels.forEach(function (p, i) { p.setAttribute('role', 'tabpanel'); p.setAttribute('aria-labelledby', tabs[i].id); p.tabIndex = 0; });
    var show = function (i, focus) {
      tabs.forEach(function (t, j) {
        var on = i === j;
        t.setAttribute('aria-selected', String(on)); t.tabIndex = on ? 0 : -1;
        panels[j].hidden = !on;
      });
      if (focus) { tabs[i].focus(); tabs[i].scrollIntoView({ block: 'nearest', inline: 'nearest' }); }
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
    box.classList.add('is-tabs');
    show(0, false);
  });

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
