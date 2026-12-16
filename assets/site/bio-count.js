/* assets/site/bio-count.js — a live count under every bio box (textarea[data-bio]).
   The limit is the one in lib/Bio.php (Bio::MAX), written on the box as maxlength.
   Spacing, capitals and full stops are tidied on the server when it is saved, so
   people can just type. */
(function () {
  function fmt(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
  function attach(t) {
    if (t._bioCount) return; t._bioCount = true;
    var max = +t.getAttribute('maxlength') || 2000, p = document.createElement('p');
    p.className = 'bio-count'; p.setAttribute('aria-live', 'polite');
    if (!t.id) t.id = 'bio' + Math.random().toString(36).slice(2, 8);
    p.id = t.id + 'Count';
    t.setAttribute('aria-describedby', ((t.getAttribute('aria-describedby') || '') + ' ' + p.id).trim());
    (t.closest('label') || t).insertAdjacentElement('afterend', p);
    function draw() {
      var n = t.value.length;
      p.textContent = fmt(n) + ' of ' + fmt(max) + ' characters. Just type: spacing, capitals and full stops are tidied when you save.';
      p.classList.toggle('is-near', n > max * 0.9);
    }
    t.addEventListener('input', draw); draw();
    /* Filled in later by script (an edit form): redraw when the box gets focus. */
    t.addEventListener('focus', draw);
  }
  function scan() { [].forEach.call(document.querySelectorAll('textarea[data-bio]'), attach); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan); else scan();
  window.avBioCount = scan;
})();
