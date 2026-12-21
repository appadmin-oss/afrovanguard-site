/* portal/coi-tabs.js — the tabs of the Circle of Influence view
 * (portal/views/mentorship.php): Overview, then the hub's panels (coi/_hub.php).
 *
 * One panel shows at a time. A tab click shows its panel and puts #coi-<tab>
 * in the address, so Back returns to the tab before. When the portal opens the
 * view for an anchor inside a panel (#journey, #find-a-circle: portal/avp.js
 * resolves it and fires portal:view), the panel holding it is shown first.
 * Arrow keys, Home and End move between tabs (the ARIA tabs pattern). */
(function () {
  'use strict';
  var bar = document.querySelector('#view-mentorship .coi-tabs');
  if (!bar) return;
  var tabs = [].slice.call(bar.querySelectorAll('[role="tab"]'));
  function panelOf(tab) { return document.getElementById(tab.getAttribute('aria-controls')); }

  function show(tab, focus) {
    tabs.forEach(function (t) {
      var on = t === tab, p = panelOf(t);
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      t.tabIndex = on ? 0 : -1;
      if (p) p.hidden = !on;
    });
    if (focus) tab.focus();
  }
  function tabFor(panel) {
    return tabs.filter(function (t) { return t.getAttribute('aria-controls') === panel.id; })[0] || null;
  }

  bar.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('[role="tab"]');
    if (!t) return;
    show(t, false);
    var h = '#' + t.getAttribute('aria-controls');
    if (location.hash !== h) { try { history.pushState(null, '', h); } catch (err) { /* old browser: no history entry */ } }
  });
  bar.addEventListener('keydown', function (e) {
    var i = tabs.indexOf(document.activeElement);
    if (i < 0) return;
    var n = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[e.key];
    if (n === undefined) return;
    e.preventDefault();
    show(tabs[(n + tabs.length) % tabs.length], true);
  });

  /* The portal opened this view: pick the panel that holds what was asked
     for, or Overview when the view itself (or #cycles, on Overview) was. */
  document.addEventListener('portal:view', function (e) {
    var d = e.detail || {};
    if (d.view !== 'mentorship') return;
    var el = d.asked && d.asked !== 'mentorship' ? document.getElementById(d.asked) : null;
    var panel = el && el.closest ? el.closest('#view-mentorship [role="tabpanel"]') : null;
    var t = panel ? tabFor(panel) : null;
    show(t || tabs[0], false);
  });
  /* This script runs after the first portal:view (it is deferred): catch up. */
  var first = (location.hash || '').slice(1);
  var el0 = first ? document.getElementById(first) : null;
  var p0 = el0 && el0.closest ? el0.closest('#view-mentorship [role="tabpanel"]') : null;
  if (p0 && tabFor(p0)) {
    show(tabFor(p0), false);
    if (!el0.matches('[role="tabpanel"]')) setTimeout(function () { el0.scrollIntoView({ block: 'start' }); }, 0);
  }
})();
