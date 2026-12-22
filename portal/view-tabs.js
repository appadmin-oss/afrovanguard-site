/* portal/view-tabs.js — tabs inside a portal view, for any [data-pv-tabs] bar
 * (Membership: portal/views/membership.php). The Circle of Influence keeps its
 * own (portal/coi-tabs.js); this is the same pattern for every other view.
 *
 * One panel shows at a time. A tab click shows its panel and puts #<panel id>
 * in the address, so Back returns to the tab before. When the portal opens the
 * view for an anchor inside a panel (#your-card, #memberRequests: portal/avp.js
 * resolves it and fires portal:view), the panel holding it is shown first; the
 * view itself opens on the first tab. Arrow keys, Home and End move between
 * tabs (the ARIA tabs pattern). Without this script every panel shows. */
(function () {
  'use strict';
  [].forEach.call(document.querySelectorAll('[data-pv-tabs]'), function (bar) {
    var view = bar.closest('.pview[data-view]');
    if (!view) return;
    var name = view.getAttribute('data-view');
    var tabs = [].slice.call(bar.querySelectorAll('[role="tab"]'));
    if (!tabs.length) return;
    function panelOf(tab) { return document.getElementById(tab.getAttribute('aria-controls')); }
    function tabFor(panel) { return tabs.filter(function (t) { return t.getAttribute('aria-controls') === panel.id; })[0] || null; }
    function show(tab, focus) {
      tabs.forEach(function (t) {
        var on = t === tab, p = panelOf(t);
        t.setAttribute('aria-selected', on ? 'true' : 'false');
        t.tabIndex = on ? 0 : -1;
        if (p) p.hidden = !on;
      });
      if (focus) tab.focus();
    }
    function panelHolding(id) {
      var el = id ? document.getElementById(id) : null;
      var p = el && el.closest ? el.closest('[role="tabpanel"]') : null;
      return p && view.contains(p) && tabFor(p) ? { panel: p, el: el } : null;
    }

    bar.addEventListener('click', function (e) {
      var t = e.target.closest && e.target.closest('[role="tab"]');
      if (!t) return;
      show(t, false);
      var h = '#' + t.getAttribute('aria-controls');
      if (location.hash !== h) { try { history.pushState(null, '', h); } catch (err) { /* old browser */ } }
    });
    bar.addEventListener('keydown', function (e) {
      var i = tabs.indexOf(document.activeElement);
      if (i < 0) return;
      var n = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[e.key];
      if (n === undefined) return;
      e.preventDefault();
      show(tabs[(n + tabs.length) % tabs.length], true);
    });
    document.addEventListener('portal:view', function (e) {
      var d = e.detail || {};
      if (d.view !== name) return;
      var hit = d.asked && d.asked !== name ? panelHolding(d.asked) : null;
      show(hit ? tabFor(hit.panel) : tabs[0], false);
    });
    /* Deferred: the first portal:view may have fired already. */
    var hit0 = panelHolding((location.hash || '').slice(1));
    show(hit0 ? tabFor(hit0.panel) : tabs[0], false);
    if (hit0 && !hit0.el.matches('[role="tabpanel"]')) setTimeout(function () { hit0.el.scrollIntoView({ block: 'start' }); }, 0);
  });
})();
