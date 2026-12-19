/* assets/site/impact.js — the impact report's "Print this report" button (reports/impact/). */
document.querySelectorAll('[data-imp-print]').forEach(function (b) {
  b.addEventListener('click', function () { window.print(); });
});
