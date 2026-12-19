/* people/impact.js — the impact record's print button (people/impact.php). */
(function () {
  var b = document.querySelector('[data-imp-print]'); if (!b || !window.print) return;
  b.hidden = false;
  b.addEventListener('click', function () { window.print(); });
})();
