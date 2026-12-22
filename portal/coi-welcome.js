/* portal/coi-welcome.js — welcome to the Circle of Influence (portal/_coi-welcome.php, ADR 0098).
   Opens by itself for a member who has joined or asked to join a circle and has
   not committed yet (data-auto), after the year-end letter if that is open, and
   at most once a day if they close it with "Later". Opens at any time from a
   [data-coi-welcome] link or #coi-welcome. Three pages, Back and Next; the last
   ends with the member's commitment. Without this script every page simply
   shows, one after another. */
(function () {
  'use strict';
  var dlg = document.getElementById('coiWelcome');
  if (!dlg) return;
  var pages = [].slice.call(dlg.querySelectorAll('[data-cw-page]')), nav = dlg.querySelector('.cw-nav'),
      back = dlg.querySelector('[data-cw-back]'), next = dlg.querySelector('[data-cw-next]'), step = dlg.querySelector('.cw-step'),
      dots = [].slice.call(dlg.querySelectorAll('.cw-dots li')), at = 0, committed = false, LATER = 'av-coi-welcome-later';
  dlg.classList.add('cw-js');
  if (nav) nav.hidden = false;

  function go(i) {
    at = Math.max(0, Math.min(pages.length - 1, i));
    pages.forEach(function (p, n) { p.classList.toggle('on', n === at); });
    dots.forEach(function (d, n) { d.classList.toggle('on', n <= at); });
    if (back) back.disabled = at === 0;
    if (next) next.textContent = at === pages.length - 1 ? 'Close' : 'Next';
    if (step) step.textContent = (at + 1) + ' of ' + pages.length;
    var sheet = dlg.querySelector('.cw-sheet'); if (sheet) sheet.scrollTop = 0;
    var h = pages[at].querySelector('h2'); if (h) { h.setAttribute('tabindex', '-1'); h.focus({ preventScroll: true }); }
  }
  function open() {
    if (dlg.open) return;
    go(0);
    if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
  }
  function close() { if (dlg.close) dlg.close(); else dlg.removeAttribute('open'); }

  dlg.addEventListener('close', function () {
    if (committed) { location.reload(); return; }
    if (dlg.hasAttribute('data-auto')) { try { localStorage.setItem(LATER, String(Date.now())); } catch (e) {} }
  });
  dlg.addEventListener('click', function (e) {
    if (e.target === dlg || e.target.closest('[data-cw-close]')) { close(); return; }
    if (e.target.closest('[data-cw-back]')) { go(at - 1); return; }
    if (e.target.closest('[data-cw-next]')) { if (at === pages.length - 1) close(); else go(at + 1); return; }
    if (e.target.closest('[data-cw-go]')) { close(); return; }   /* the link goes where it says, the welcome steps aside */
    var b = e.target.closest('[data-cw-accept]');
    if (b) accept(b);
  });

  function accept(b) {
    var msg = dlg.querySelector('.cw-msg');
    b.disabled = true;
    fetch('/portal/coi-welcome.php?action=accept', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': dlg.getAttribute('data-csrf') || '' }, body: '{}' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) throw new Error(d.error || 'It was not saved.');
        committed = true;
        dlg.removeAttribute('data-auto');
        var p = document.createElement('p'); p.className = 'cw-done'; p.setAttribute('role', 'status');
        p.textContent = 'Thank you. You have committed to your circle. Welcome.';
        b.replaceWith(p); if (msg) msg.textContent = '';
      })
      .catch(function (err) { b.disabled = false; if (msg) msg.textContent = (err && err.message) || 'It was not saved. Try again.'; });
  }

  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('[data-coi-welcome]');
    if (a) { e.preventDefault(); open(); }
  });
  function fromHash() { if (location.hash === '#coi-welcome') { open(); try { history.replaceState(null, '', location.pathname + location.search); } catch (e) {} } }
  window.addEventListener('hashchange', fromHash);
  fromHash();

  /* By itself: once, after the year-end letter if it is showing, and not again the same day after "Later". */
  if (dlg.hasAttribute('data-auto') && !dlg.open) {
    var later = 0; try { later = +localStorage.getItem(LATER) || 0; } catch (e) {}
    if (Date.now() - later > 20 * 3600 * 1000) {
      var yl = document.getElementById('ylLetter');
      if (yl && yl.open) yl.addEventListener('close', function () { setTimeout(open, 400); }, { once: true });
      else setTimeout(open, 500);
    }
  }
})();
