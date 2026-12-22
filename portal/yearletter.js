/* portal/yearletter.js — the year-end letter (portal/_year-letter.php, ADR 0097).
   Opens by itself the first time in the season (data-auto), and from "A letter
   for you" at any time. Closing it tells the site it was read
   (portal/yearletter.php), so it does not open by itself again this season. */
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
  function open(from) {
    opener = from || null;
    if (dlg.open) return;
    if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
  }
  function close() {
    if (dlg.close) dlg.close(); else { dlg.removeAttribute('open'); seen(); }
  }
  dlg.addEventListener('close', function () { seen(); if (opener && opener.focus) opener.focus(); });
  dlg.addEventListener('click', function (e) {
    if (e.target === dlg || e.target.classList.contains('yl-stage')) { close(); return; }
    var c = e.target.closest('[data-yl-close]');
    if (c) { close(); return; }
    /* Share my year opens the Pulse card, another dialog: put the letter away first. */
    if (e.target.closest('[data-hv-pulse]')) close();
  }, true);
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-yl-open]');
    if (b) open(b);
  });
  /* Only on Today, and only once the page has settled. */
  if (dlg.hasAttribute('data-auto')) {
    var onToday = function () { var h = (location.hash || '#overview').slice(1); return h === '' || h === 'overview'; };
    if (onToday()) setTimeout(function () { if (onToday()) open(null); }, 700);
  }
})();
