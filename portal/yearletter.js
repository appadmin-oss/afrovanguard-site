/* portal/yearletter.js — the year-end letter (portal/_year-letter.php, ADR 0097).
   Opens by itself the first time in the season (data-auto), and from "A letter
   for you" at any time. Closing it tells the site it was read
   (portal/yearletter.php), so it does not open by itself again this season.
   "Share my year" turns the letter over to the Wrapped card: on a phone the
   share sheet gets the picture itself (WhatsApp Status, chats); elsewhere
   WhatsApp gets the caption and the card is saved to attach. */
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
    view('letter');
    if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
  }
  function close() {
    if (dlg.close) dlg.close(); else { dlg.removeAttribute('open'); seen(); }
  }
  var paper = dlg.querySelector('.yl-paper'), gift = dlg.querySelector('.yl-gift'), wrap = dlg.querySelector('.yl-wrap'),
      img = dlg.querySelector('.yl-wrap-img'), msg = dlg.querySelector('.yl-wrap-msg'), card = dlg.getAttribute('data-card') || '',
      caption = dlg.getAttribute('data-caption') || '', year = dlg.getAttribute('data-year') || '';
  function view(which) {
    var w = which === 'wrap';
    if (wrap) wrap.hidden = !w;
    if (paper) paper.hidden = w;
    if (gift) gift.hidden = w;
    if (w) {
      if (img && !img.getAttribute('src')) img.setAttribute('src', card);
      var h = dlg.querySelector('.yl-wrap-h'); if (h) h.focus();
    }
  }
  function say(t) { if (msg) msg.textContent = t; }
  function waText() { window.open('https://wa.me/?text=' + encodeURIComponent(caption), '_blank', 'noopener'); }
  function share() {
    say('');
    if (!window.fetch || !navigator.share) { waText(); say('WhatsApp has your caption. Download the card to attach it.'); return; }
    fetch(card, { credentials: 'same-origin' }).then(function (r) { if (!r.ok) throw new Error('card'); return r.blob(); }).then(function (b) {
      var file = new File([b], 'afrovanguard-wrapped-' + year + '.png', { type: 'image/png' });
      if (navigator.canShare && navigator.canShare({ files: [file] })) return navigator.share({ files: [file], text: caption });
      return navigator.share({ text: caption });
    }).catch(function (e) { if (!e || e.name !== 'AbortError') { waText(); say('WhatsApp has your caption. Download the card to attach it.'); } });
  }
  dlg.addEventListener('close', function () { seen(); if (opener && opener.focus) opener.focus(); });
  dlg.addEventListener('click', function (e) {
    if (e.target === dlg || e.target.classList.contains('yl-stage')) { close(); return; }
    var c = e.target.closest('[data-yl-close]');
    if (c) { close(); return; }
    if (e.target.closest('[data-yl-wrap]')) { view('wrap'); return; }
    if (e.target.closest('[data-yl-back]')) { view('letter'); if (paper) paper.focus(); return; }
    if (e.target.closest('[data-yl-share]')) { share(); return; }
  }, true);
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-yl-open]');
    if (b) open(b);
  });
  /* Only on Today, and straight away: no delay, no motion (owner, 2026-12-22). */
  if (dlg.hasAttribute('data-auto')) {
    var h = (location.hash || '#overview').slice(1);
    if (h === '' || h === 'overview') open(null);
  }
})();
