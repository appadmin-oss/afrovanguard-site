/* portal/visits.js — tells the site which portal section a member opened (portal/visit.php,
   lib/MemberVisits.php), once per section per page, so staff can see what members use. */
(function () {
  'use strict';
  var w = document.getElementById('notifWrap');
  var csrf = w ? w.getAttribute('data-csrf') : '';
  if (!csrf || !window.fetch) return;
  var sent = {};
  function note(section) {
    if (!section || sent[section]) return;
    sent[section] = true;
    try {
      fetch('/portal/visit.php', { method: 'POST', credentials: 'same-origin', keepalive: true,
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
        body: JSON.stringify({ section: section }) }).catch(function () {});
    } catch (e) {}
  }
  document.addEventListener('portal:view', function (e) { var d = e.detail || {}; note(d.section || d.asked || d.view); });
  /* The first view was shown before this script ran (portal/avp.js sets avpSection). */
  note(window.avpSection || (location.hash || '').replace('#', '') || 'overview');
})();
