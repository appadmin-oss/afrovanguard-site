/* portal/circle-board.js — a circle's own board (coi/_hub.php #circle-board, lib/CircleBoard.php, ADR 0098).
   Loads the posts, posts a new one, answers one with a tap, and takes one down
   (the author, or the circle's Lead). Everything is written with textContent. */
(function () {
  'use strict';
  var box = document.querySelector('[data-circle-board]');
  if (!box) return;
  var list = box.querySelector('[data-cb-list]'), form = box.querySelector('[data-cb-form]'), msg = box.querySelector('.cb-msg'),
      csrf = box.getAttribute('data-csrf') || '', API = '/portal/circle-board.php?action=';
  function call(action, body) {
    var o = { credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf } };
    if (body) { o.method = 'POST'; o.body = JSON.stringify(body); }
    return fetch(API + action, o).then(function (r) { return r.json(); }).catch(function () { return { ok: false, error: 'Network error. Try again.' }; });
  }
  function el(tag, cls, text) { var x = document.createElement(tag); if (cls) x.className = cls; if (text != null) x.textContent = text; return x; }
  function when(at) { var d = new Date(at.replace(' ', 'T') + 'Z'); return isNaN(d) ? '' : d.toLocaleDateString(undefined, { day: 'numeric', month: 'short' }); }
  function draw(posts) {
    list.textContent = '';
    if (!posts.length) { list.appendChild(el('li', 'cb-empty', 'Nothing yet. Be the first: ask, share or pass something on.')); return; }
    posts.forEach(function (p) {
      var li = el('li', 'cb-post cb-post--' + p.kind);
      var head = el('p', 'cb-head'); head.appendChild(el('span', 'cb-tag', p.heading)); head.appendChild(document.createTextNode(' ' + (p.mine ? 'You' : p.name) + ' · ' + when(p.at)));
      li.appendChild(head);
      li.appendChild(el('p', 'cb-body', p.body));
      var foot = el('p', 'cb-acts');
      if (!p.mine) {
        if (p.answered) foot.appendChild(el('span', 'cb-said', 'You said: ' + p.answer));
        else { var b = el('button', 'cb-ans', p.answer); b.type = 'button'; b.setAttribute('data-cb-answer', p.id); foot.appendChild(b); }
      }
      if (p.answers.length) foot.appendChild(el('span', 'cb-who', (p.mine ? p.answer + ': ' : 'Answered: ') + p.answers.join(', ')));
      if (p.can_remove) { var r = el('button', 'cb-rm', 'Take it down'); r.type = 'button'; r.setAttribute('data-cb-remove', p.id); foot.appendChild(r); }
      li.appendChild(foot);
      list.appendChild(li);
    });
  }
  function load() { call('list').then(function (d) { if (d.ok) draw(d.posts); else { list.textContent = ''; list.appendChild(el('li', 'cb-empty', d.error || 'The board could not be loaded.')); } }); }
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var kind = (form.querySelector('input[name=kind]:checked') || {}).value, body = form.body.value, btn = form.querySelector('button[type=submit]');
    btn.disabled = true; msg.textContent = '';
    call('post', { kind: kind, body: body }).then(function (d) {
      btn.disabled = false;
      if (!d.ok) { msg.textContent = d.error || 'Not posted.'; return; }
      form.body.value = ''; msg.textContent = 'Posted to your circle.'; load();
    });
  });
  list.addEventListener('click', function (e) {
    var a = e.target.closest('[data-cb-answer]'), r = e.target.closest('[data-cb-remove]');
    if (a) { a.disabled = true; call('answer', { id: +a.getAttribute('data-cb-answer') }).then(function (d) { if (!d.ok) { a.disabled = false; msg.textContent = d.error || ''; } else load(); }); }
    if (r && confirm('Take this post down? Your circle will no longer see it.')) call('remove', { id: +r.getAttribute('data-cb-remove') }).then(function (d) { if (d.ok) load(); else msg.textContent = d.error || ''; });
  });
  load();
})();
