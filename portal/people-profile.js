/* portal/people-profile.js — the "Your People profile" card: on or off the People page, and
   whether the profile shows your activity. Talks to portal/people-listing.php (own row only). */
(function () {
  var card = document.getElementById('pplCard'); if (!card) return;
  var state = card.querySelector('[data-ppl-state]'), act = card.querySelector('[data-ppl-activity]'),
      view = card.querySelector('[data-ppl-view]'), msg = card.querySelector('[data-ppl-msg]');
  function btn(a) { return card.querySelector('[data-ppl-act="' + a + '"]'); }
  function render(d) {
    if (!d || !d.ok || !d.known) { card.hidden = true; return; }   // not in the team directory: nothing to manage
    card.hidden = false;
    state.textContent = d.listed
      ? 'You are on the public People page.' + (d.activity ? ' Your activity shows on your profile.' : ' Your activity is hidden.')
      : 'You are not on the public People page.';
    btn('on').hidden = !!d.listed; btn('off').hidden = !d.listed;
    act.hidden = !d.listed;
    btn('activity_hide').hidden = !d.activity; btn('activity_show').hidden = !!d.activity;
    if (d.url) view.href = d.url;
    var f = card.querySelector('form[data-ppl-soc]');
    if (f && d.socials && !f._filled) { f._filled = true; [].forEach.call(f.elements, function (el) { if (el.name && d.socials[el.name]) el.value = d.socials[el.name]; }); }
  }
  function say(t) { msg.hidden = false; msg.textContent = t; }
  fetch('/portal/people-listing.php', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(render).catch(function () {});
  card.addEventListener('submit', function (e) {
    var f = e.target.closest('form[data-ppl-soc]'); if (!f) return;
    e.preventDefault();
    var body = {}; [].forEach.call(f.elements, function (el) { if (el.name) body[el.name] = el.value.trim(); });
    var b = f.querySelector('button'); b.disabled = true;
    fetch('/portal/people-listing.php?action=socials', { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': card.getAttribute('data-csrf') || '' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d.ok) { render(d); say('Your links are saved.'); } else say(d.error || 'Not saved.'); })
      .catch(function () { say('Not saved: network error.'); })
      .finally(function () { b.disabled = false; });
  });
  card.addEventListener('click', function (e) {
    var b = e.target.closest('[data-ppl-act]'); if (!b) return;
    var a = b.getAttribute('data-ppl-act');
    if (a === 'on' && !confirm('Show your name, role and photo on the public People page? You can take yourself off at any time.')) return;
    b.disabled = true;
    fetch('/portal/people-listing.php?action=' + encodeURIComponent(a), { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': card.getAttribute('data-csrf') || '' } })
      .then(function (r) { return r.json(); })
      .then(function (d) { if (d.ok) { render(d); say('Saved.'); } else say(d.error || 'Not saved.'); })
      .catch(function () { say('Not saved: network error.'); })
      .finally(function () { b.disabled = false; });
  });
})();
