/* people/profile-edit.js — edit your own profile on your own page (ADR 0029).
   The page is the same for everybody and stays cacheable. This asks the portal who is signed in
   (portal/people-listing.php answers with their own team row's id) and shows the editor only when
   that is the profile on screen. Every save goes to the same own-row-only endpoint the portal uses:
   the server takes the email from the session, never from here. */
(function () {
  var bar = document.querySelector('[data-ppl-own]'); if (!bar || !window.fetch) return;
  var pageId = +bar.getAttribute('data-ppl-own'), csrf = '', state = null;
  var LINKS = [['li', 'LinkedIn'], ['tw', 'X (Twitter)'], ['ig', 'Instagram'], ['fb', 'Facebook'], ['web', 'Website'],
               ['pl', 'Personal link'], ['biz', 'Business'], ['tt', 'TikTok'], ['yt', 'YouTube']];
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  function call(action, body, isForm) {
    var h = { 'X-CSRF-Token': csrf }; if (!isForm) h['Content-Type'] = 'application/json';
    return fetch('/portal/people-listing.php?action=' + action, { method: 'POST', credentials: 'same-origin', headers: h, body: isForm ? body : JSON.stringify(body || {}) })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server did not answer properly.' }; }); });
  }
  fetch('/portal/people-listing.php', { credentials: 'same-origin' })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (d) {
      if (!d || !d.ok || !d.known || +d.id !== pageId) return;   // not signed in, or not their profile
      state = d; csrf = d.csrf || '';
      bar.hidden = false;
      bar.innerHTML = '<div class="ppl-own-bar"><p>This is your profile.' + (d.profession ? '' : ' <strong class="ppl-own-flag">Add your profession: it matters most.</strong>') + '</p>' +
        '<button type="button" class="ppl-btn" data-ppl-edit>Edit your profile</button></div><div class="ppl-own-panel" data-ppl-panel hidden></div>';
    })
    .catch(function () {});

  function panel() { return bar.querySelector('[data-ppl-panel]'); }
  function draw() {
    var d = state, s = d.socials || {};
    panel().innerHTML =
      '<form class="ppl-own-f" data-ppl-form novalidate>' +
      '<h2 class="ppl-pblock-h">Edit your profile</h2>' +
      '<p class="ppl-own-msg" role="status" aria-live="polite" data-ppl-msg></p>' +
      '<label class="ppl-own-imp">Profession <span class="ppl-own-badge">Important</span>' +
      '<input name="profession" maxlength="120" value="' + esc(d.profession) + '" placeholder="e.g. Civil engineer, nurse, lawyer, student of economics" /></label>' +
      '<p class="ppl-own-hint">What you do for a living. It shows under your name, and people find you by it.</p>' +
      '<label>Tagline<input name="tagline" maxlength="160" value="' + esc(d.tagline) + '" /></label>' +
      '<label>Location<input name="location" maxlength="120" value="' + esc(d.location) + '" /></label>' +
      '<label>About you<textarea name="bio" rows="6" maxlength="1200">' + esc(d.bio) + '</textarea></label>' +
      '<fieldset><legend>Links</legend><p class="ppl-own-hint">Full addresses, starting https://. Social links must be on that network.</p>' +
      LINKS.map(function (l) { return '<label>' + esc(l[1]) + '<input name="s_' + l[0] + '" type="url" inputmode="url" value="' + esc(s[l[0]] || '') + '" /></label>'; }).join('') +
      '<label>Public email<input name="s_email" type="email" value="' + esc(s.email || '') + '" /></label></fieldset>' +
      '<div class="ppl-own-acts"><button type="submit" class="ppl-btn">Save your profile</button>' +
      '<button type="button" class="ppl-btn ppl-btn--ghost" data-ppl-close>Close the editor</button></div></form>' +
      '<section class="ppl-own-pics" aria-labelledby="ppl-own-pics-h"><h3 id="ppl-own-pics-h">Your pictures</h3>' +
      '<p class="ppl-own-hint">Up to 12 JPEG, PNG or WebP pictures of up to 8 MB. They show on your profile at once.</p>' +
      '<ul class="ppl-gal-l">' + (d.pictures || []).map(function (p) {
        return '<li><figure><img src="' + esc(p.url) + '" alt="' + esc(p.caption || 'Your picture') + '" loading="lazy" />' +
          (p.caption ? '<figcaption>' + esc(p.caption) + '</figcaption>' : '') +
          '<button type="button" class="ppl-btn ppl-btn--ghost" data-ppl-pic-rm="' + p.id + '">Remove this picture</button></figure></li>';
      }).join('') + '</ul>' +
      ((d.pictures || []).length < 12 ? '<form data-ppl-pic-add class="ppl-own-f"><label>Picture<input type="file" name="picture" accept="image/jpeg,image/png,image/webp" required /></label>' +
        '<label>Caption (optional)<input name="caption" maxlength="200" /></label><button type="submit" class="ppl-btn">Add the picture</button></form>' : '') +
      '</section>' +
      '<section class="ppl-own-pics" aria-labelledby="ppl-own-tm-h"><h3 id="ppl-own-tm-h">Testimonies about you</h3>' +
      ((d.testimonies || []).length ? '<p class="ppl-own-hint">You can hide any of them from your profile, and show it again later. Waiting ones are being read before they go up.</p><ul class="ppl-own-tm">' +
        d.testimonies.map(function (t) {
          return '<li><p>“' + esc(t.body) + '”</p><p class="ppl-own-hint">' + esc(t.name) + (t.line ? ', ' + esc(t.line) : '') + ' · ' + (t.status === 'pending' ? 'waiting to be read' : (t.hidden ? 'hidden from your profile' : 'on your profile')) + '</p>' +
            (t.status === 'published' ? '<button type="button" class="ppl-btn ppl-btn--ghost" data-ppl-tm="' + t.id + '" data-ppl-tm-act="' + (t.hidden ? 'testimony_show' : 'testimony_hide') + '">' + (t.hidden ? 'Show it on my profile' : 'Hide it from my profile') + '</button>' : '') + '</li>';
        }).join('') + '</ul>' : '<p class="ppl-own-hint">Nobody has written one yet. Share your profile link with people you have worked with.</p>') +
      '</section>' +
      '<p class="ppl-own-hint">Projects come from the Projects page in your portal: <a href="/portal/#projects">add one, or tag the people you did it with</a>.</p>';
  }
  function say(t) { var m = bar.querySelector('[data-ppl-msg]'); if (m) { m.textContent = t; m.scrollIntoView({ block: 'nearest' }); } }

  bar.addEventListener('click', function (e) {
    if (e.target.closest('[data-ppl-edit]')) { draw(); panel().hidden = false; var f = panel().querySelector('input[name="profession"]'); if (f) f.focus(); return; }
    if (e.target.closest('[data-ppl-close]')) { panel().hidden = true; return; }
    var tm = e.target.closest('[data-ppl-tm]');
    if (tm) {
      tm.disabled = true;
      call(tm.getAttribute('data-ppl-tm-act'), { id: +tm.getAttribute('data-ppl-tm') }).then(function (d) {
        if (d.ok) { state.testimonies = d.testimonies; draw(); say(d.hidden ? 'Hidden from your profile.' : 'Back on your profile.'); }
        else { tm.disabled = false; say(d.error || 'Not changed.'); }
      });
      return;
    }
    var rm = e.target.closest('[data-ppl-pic-rm]');
    if (rm) {
      if (!confirm('Remove this picture from your profile?')) return;
      rm.disabled = true;
      call('picture_remove', { id: +rm.getAttribute('data-ppl-pic-rm') }).then(function (d) {
        if (d.ok) { state = Object.assign(state, d); draw(); say('The picture is removed. Reload the page to see your profile as others do.'); }
        else { rm.disabled = false; say(d.error || 'Not removed.'); }
      });
    }
  });
  bar.addEventListener('submit', function (e) {
    var add = e.target.closest('[data-ppl-pic-add]');
    if (add) {
      e.preventDefault();
      var fd = new FormData(add), b = add.querySelector('button'); b.disabled = true; say('Uploading…');
      call('picture_add', fd, true).then(function (d) {
        if (d.ok) { state = Object.assign(state, d); draw(); say('Your picture is on your profile.'); }
        else { b.disabled = false; say(d.error || 'Not added.'); }
      }).catch(function () { b.disabled = false; say('Not added: network error.'); });
      return;
    }
    var f = e.target.closest('[data-ppl-form]'); if (!f) return;
    e.preventDefault();
    var el = f.elements, b2 = f.querySelector('button[type="submit"]'); b2.disabled = true; say('Saving…');
    var soc = { email: el.s_email.value.trim() };
    LINKS.forEach(function (l) { soc[l[0]] = el['s_' + l[0]].value.trim(); });
    /* Three saves, each checked by the server; the first refusal stops the rest and is shown. */
    call('details', { profession: el.profession.value.trim(), tagline: el.tagline.value.trim(), location: el.location.value.trim(), photo: 'keep' })
      .then(function (d) { if (!d.ok) throw d; return call('bio', { bio: el.bio.value }); })
      .then(function (d) { if (!d.ok) throw d; return call('socials', soc); })
      .then(function (d) { if (!d.ok) throw d; say('Saved. Reloading your profile…'); setTimeout(function () { location.reload(); }, 600); })
      .catch(function (d) { say((d && d.error) || 'Not saved: network error.'); b2.disabled = false; });
  });
})();
