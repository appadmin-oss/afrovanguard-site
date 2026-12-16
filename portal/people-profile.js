/* portal/people-profile.js — the "Your People profile" card: on or off the People page,
   your bio (with an AI first draft, ADR 0025), and whether the profile shows your activity. Talks to portal/people-listing.php (own row only). */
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
    /* Hidden by the Studio: their yes is kept, and only the Studio shows it again (ADR 0027). */
    var held = card.querySelector('[data-ppl-held]');
    held.hidden = d.held == null;
    held.textContent = d.held != null ? 'The Studio has hidden your profile for now. The reason given: ' + d.held + ' Ask the Studio when you want it shown again.' : '';
    if (d.held != null && d.consented) state.textContent = 'You said yes to the People page, but your profile is hidden for now.';
    btn('on').hidden = !!d.listed || (d.held != null && !!d.consented); btn('off').hidden = !d.listed && !(d.held != null && d.consented);
    var df = card.querySelector('form[data-ppl-details]');
    if (df) {
      if (!df._filled) { df._filled = true; df.elements.profession.value = d.profession || ''; df.elements.tagline.value = d.tagline || ''; df.elements.location.value = d.location || ''; }
      df.querySelector('[data-ppl-cardphoto]').hidden = !d.card_photo;
      df.elements.photo.value = 'keep';
    }
    act.hidden = !d.listed;
    btn('activity_hide').hidden = !d.activity; btn('activity_show').hidden = !!d.activity;
    if (d.url) view.href = d.url;
    var f = card.querySelector('form[data-ppl-soc]');
    var seo = card.querySelector('[data-ppl-seo]');
    if (seo) {
      seo.hidden = !d.search;
      if (d.search) {
        seo.querySelector('[data-ppl-seo-state]').textContent = d.search.indexable
          ? 'Search engines such as Google and Bing can list your profile.'
          : 'Search engines cannot list your profile yet: ' + d.search.why + '.';
        var ul = seo.querySelector('[data-ppl-seo-list]'); ul.textContent = '';
        d.search.items.forEach(function (it) { var li = document.createElement('li'); li.textContent = (it.ok ? 'Done: ' : 'To do: ') + it.text; ul.appendChild(li); });
      }
    }
    var bf = card.querySelector('form[data-ppl-bio]');
    if (bf) {
      if (!bf._filled && typeof d.bio === 'string') { bf._filled = true; bf.elements.bio.value = d.bio; }
      bf.querySelector('[data-ppl-ai]').hidden = !d.bio_ai;
    }
    if (f && d.socials && !f._filled) { f._filled = true; [].forEach.call(f.elements, function (el) { if (el.name && d.socials[el.name]) el.value = d.socials[el.name]; }); }
  }
  function say(t) { msg.hidden = false; msg.textContent = t; }
  fetch('/portal/people-listing.php', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(render).catch(function () {});
  function post(action, body) {
    return fetch('/portal/people-listing.php?action=' + action, { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': card.getAttribute('data-csrf') || '' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); });
  }
  card.addEventListener('submit', function (e) {
    var bf = e.target.closest('form[data-ppl-bio]'); if (!bf) return;
    e.preventDefault();
    var b = bf.querySelector('button[type="submit"]'); b.disabled = true;
    post('bio', { bio: bf.elements.bio.value })
      .then(function (d) { if (d.ok) { var tidied = typeof d.bio === 'string' && d.bio !== bf.elements.bio.value.trim(); if (typeof d.bio === 'string') { bf.elements.bio.value = d.bio; bf.elements.bio.dispatchEvent(new Event('input')); } render(d); say(!d.bio ? 'Your bio is cleared.' : tidied ? 'Your bio is saved, tidied as shown.' : 'Your bio is saved.'); } else say(d.error || 'Not saved.'); })
      .catch(function () { say('Not saved: network error.'); })
      .finally(function () { b.disabled = false; });
  });
  card.addEventListener('click', function (e) {
    var b = e.target.closest('[data-ppl-draft]'); if (!b) return;
    var bf = b.closest('form'), box = bf.elements.bio;
    if (box.value.trim() && !confirm('Replace what is in the box with a new draft? Your saved bio does not change until you save.')) return;
    b.disabled = true; say('Drafting…');
    post('bio_draft', { notes: bf.elements.notes.value.trim() })
      .then(function (d) { if (d.ok) { box.value = d.draft; box.focus(); say('Here is a draft. Check every word, change what is not right, then choose Save my bio.'); } else say(d.error || 'No draft.'); })
      .catch(function () { say('No draft: network error.'); })
      .finally(function () { b.disabled = false; });
  });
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
  card.addEventListener('submit', function (e) {
    var f = e.target.closest('form[data-ppl-details]'); if (!f) return;
    e.preventDefault();
    var b = f.querySelector('button[type="submit"]'); b.disabled = true;
    post('details', { profession: f.elements.profession.value.trim(), tagline: f.elements.tagline.value.trim(), location: f.elements.location.value.trim(), photo: f.elements.photo.value })
      .then(function (d) { if (d.ok) { render(d); say('Your details are saved.'); } else say(d.error || 'Not saved.'); })
      .catch(function () { say('Not saved: network error.'); })
      .finally(function () { b.disabled = false; });
  });
  card.addEventListener('click', function (e) {
    var b = e.target.closest('[data-ppl-act]'); if (!b) return;
    var a = b.getAttribute('data-ppl-act');
    if (a === 'on' && !confirm('Show your name, role and photo on the public People page? You can take yourself off at any time.')) return;
    if (a === 'remove' && !confirm('Remove your profile? You come off the People page and out of search engines, and your bio, tagline, location, photo and links are cleared. Your name and post stay with the Studio. You can make a new profile later.')) return;
    b.disabled = true;
    fetch('/portal/people-listing.php?action=' + encodeURIComponent(a), { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-Token': card.getAttribute('data-csrf') || '' } })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.ok) { say(d.error || 'Not saved.'); return; }
        if (a === 'remove') { [].forEach.call(card.querySelectorAll('form'), function (f) { f._filled = false; f.reset(); }); }
        render(d); say(a === 'remove' ? 'Your profile is removed and what you wrote is cleared.' : 'Saved.');
      })
      .catch(function () { say('Not saved: network error.'); })
      .finally(function () { b.disabled = false; });
  });
})();
