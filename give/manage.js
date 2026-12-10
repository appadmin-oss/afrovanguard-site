/* ============================================================================
 * give/manage.js — the appeals console.
 * Dependency-free. Every write goes through post(), which carries the CSRF
 * token, reports what actually happened, and re-enables the button whichever
 * way the request went — a form that stays disabled after a failed save is a
 * form somebody reloads, losing what they typed.
 * ==========================================================================*/
(function () {
  'use strict';

  var toastEl = document.getElementById('toast');
  var toastTimer = null;
  function toast(msg, isErr) {
    if (!toastEl) return;
    toastEl.textContent = msg;
    toastEl.classList.toggle('is-err', !!isErr);
    toastEl.hidden = false;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toastEl.hidden = true; }, isErr ? 6000 : 3000);
  }

  /** POST a JSON action. Resolves with the payload, rejects with an Error whose
   *  message is safe to show — the server's own wording where there is one. */
  function post(payload) {
    return fetch(location.pathname + location.search, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': window.GIVE_CSRF || '' },
      body: JSON.stringify(payload)
    }).then(function (r) {
      return r.json().catch(function () {
        /* A non-JSON body means something upstream answered instead of the app
           — a proxy error page, a redirect to a login. Saying "server error"
           is more use than a JSON parse exception. */
        throw new Error('The server did not answer properly (' + r.status + '). Are you still signed in?');
      }).then(function (j) {
        if (!r.ok || !j.ok) throw new Error(j.error || ('Request failed (' + r.status + ').'));
        return j;
      });
    });
  }

  /** Run an action with a button's state managed for the whole round trip. */
  function withButton(btn, payload, okMsg, after) {
    var label = btn ? btn.textContent : '';
    if (btn) { btn.disabled = true; btn.textContent = 'Working…'; }
    return post(payload).then(function (j) {
      if (okMsg) toast(okMsg);
      if (after) after(j);
      return j;
    }).catch(function (err) {
      toast(err.message, true);
    }).finally(function () {
      if (btn) { btn.disabled = false; btn.textContent = label; }
    });
  }

  function formData(form) {
    var out = {};
    new FormData(form).forEach(function (v, k) { out[k] = v; });
    return out;
  }

  /* ── new appeal ────────────────────────────────────────────────────────── */
  var newBtn = document.getElementById('newAppeal');
  if (newBtn) {
    newBtn.addEventListener('click', function () {
      var title = window.prompt('What is this appeal called?\n\nYou can change the wording later — the web address is fixed from this first title, so make it the real one.');
      if (title === null) return;
      title = title.trim();
      if (!title) { toast('An appeal needs a title.', true); return; }
      withButton(newBtn, { action: 'save_appeal', title: title, status: 'draft' }, 'Appeal created', function (j) {
        location.href = '?a=' + j.id;
      });
    });
  }

  /* ── tabs ──────────────────────────────────────────────────────────────── */
  var tabs = Array.prototype.slice.call(document.querySelectorAll('.gm-tab'));
  function selectTab(tab) {
    tabs.forEach(function (t) {
      var on = t === tab;
      t.classList.toggle('is-on', on);
      t.setAttribute('aria-selected', on ? 'true' : 'false');
      var pane = document.getElementById(t.getAttribute('aria-controls'));
      if (pane) pane.hidden = !on;
    });
  }
  /* #items (or any pane's name) opens that tab, so a save that reloads the
     page — and a link from the public page — lands where the work is. */
  (function () {
    var want = (location.hash || '').replace(/^#(t-)?/, '');
    var hit = want && tabs.filter(function (t) { return t.getAttribute('aria-controls') === 't-' + want; })[0];
    if (hit) selectTab(hit);
  })();
  tabs.forEach(function (t, i) {
    t.addEventListener('click', function () { selectTab(t); });
    /* Arrow keys move between tabs — the pattern a screen-reader user expects
       from role="tablist", and free to support. */
    t.addEventListener('keydown', function (ev) {
      var d = ev.key === 'ArrowRight' ? 1 : ev.key === 'ArrowLeft' ? -1 : 0;
      if (!d) return;
      ev.preventDefault();
      var next = tabs[(i + d + tabs.length) % tabs.length];
      next.focus(); selectTab(next);
    });
  });

  /* ── status chips ──────────────────────────────────────────────────────── */
  document.querySelectorAll('[data-status]').forEach(function (chip) {
    chip.addEventListener('click', function () {
      var status = chip.getAttribute('data-status');
      if (status === 'live' && !window.confirm('Publish this appeal?\n\nIt becomes a public page, enters the sitemap and starts accepting donations.')) return;
      withButton(chip, { action: 'set_status', id: window.GIVE_APPEAL, status: status }, 'Now ' + status, function () {
        document.querySelectorAll('[data-status]').forEach(function (c) { c.classList.toggle('is-on', c === chip); });
      });
    });
  });

  /* ── the appeal form ───────────────────────────────────────────────────── */
  var appealForm = document.getElementById('appealForm');
  if (appealForm) {
    appealForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var d = formData(appealForm);
      d.action = 'save_appeal';
      var btn = appealForm.querySelector('button[type=submit]');
      withButton(btn, d, 'Saved', function () {
        var saved = document.getElementById('appealSaved');
        if (saved) { saved.textContent = 'Saved'; setTimeout(function () { saved.textContent = ''; }, 2600); }
        var t = document.getElementById('selTitle');
        if (t && d.title) t.textContent = d.title;
      });
    });

    var del = document.getElementById('deleteAppeal');
    if (del) del.addEventListener('click', function () {
      if (!window.confirm('Delete this appeal for good?\n\nThis cannot be undone. An appeal that has received donations cannot be deleted at all — close it instead.')) return;
      withButton(del, { action: 'delete_appeal', id: window.GIVE_APPEAL }, 'Deleted', function () {
        location.href = '/give/manage.php';
      });
    });
  }

  /* ── needs ─────────────────────────────────────────────────────────────── */
  var needForm = document.getElementById('needForm');
  if (needForm) {
    needForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var d = formData(needForm);
      d.action = 'post_need';
      var btn = needForm.querySelector('button[type=submit]');
      withButton(btn, d, 'Need posted', function () { location.reload(); });
    });
  }
  document.querySelectorAll('[data-meet]').forEach(function (b) {
    b.addEventListener('click', function () {
      withButton(b, { action: 'meet_need', need_id: +b.getAttribute('data-meet') }, 'Marked met', function () { location.reload(); });
    });
  });
  document.querySelectorAll('[data-delneed]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (!window.confirm('Delete this need?')) return;
      withButton(b, { action: 'delete_need', need_id: +b.getAttribute('data-delneed') }, 'Deleted', function () { location.reload(); });
    });
  });

  /* ── items ─────────────────────────────────────────────────────────────── */
  /* Every item action reloads onto the Items tab, not the first one. */
  var reloadItems = function () { location.hash = 'items'; location.reload(); };
  var itemForm = document.getElementById('itemForm');
  if (itemForm) {
    /* A priced item without a price is the hand-typed list again, so the
       field goes away entirely for in-kind items rather than sitting there
       inviting a zero. */
    var kindSel = document.getElementById('itemKind');
    var costFld = document.getElementById('itemCost');
    var syncKind = function () {
      if (!kindSel || !costFld) return;
      var money = kindSel.value === 'money';
      var wrap = costFld.closest('.gm-field');
      if (wrap) wrap.style.display = money ? '' : 'none';
      costFld.required = money;
      if (!money) costFld.value = '';
    };
    if (kindSel) kindSel.addEventListener('change', syncKind);
    syncKind();

    /* Editing: "Edit item" loads that row into this same form; saving sends its
       id, so the server updates the row instead of adding one. */
    var idFld = itemForm.elements.id, submitBtn = document.getElementById('itemSubmit');
    var cancelBtn = document.getElementById('itemCancel'), editingNote = document.getElementById('itemEditing');
    var stopEditing = function () {
      itemForm.reset(); idFld.value = '';
      submitBtn.textContent = 'Add this item'; cancelBtn.hidden = true; editingNote.hidden = true;
      syncKind();
    };
    document.querySelectorAll('[data-edititem]').forEach(function (b) {
      b.addEventListener('click', function () {
        var row = b.closest('.gm-item'), it;
        try { it = JSON.parse(row.getAttribute('data-item-edit') || '{}'); } catch (e) { return; }
        itemForm.reset();
        ['id', 'kind', 'appeal_id', 'title', 'category', 'unit_cost', 'unit_label', 'qty_needed', 'sort', 'detail'].forEach(function (k) {
          var f = itemForm.elements[k];
          if (!f) return;
          if (k === 'appeal_id' && !Array.prototype.some.call(f.options, function (o) { return o.value === String(it[k]); })) {
            var o = document.createElement('option'); o.value = String(it[k]); o.textContent = 'Its current appeal'; f.appendChild(o);
          }
          f.value = it[k] == null ? '' : String(it[k]);
        });
        syncKind();
        if (it.kind === 'money') costFld.value = String(it.unit_cost || '');
        submitBtn.textContent = 'Save changes'; cancelBtn.hidden = false;
        editingNote.textContent = 'Editing “' + (it.title || 'this item') + '”. Save, or cancel to add a new item instead.';
        editingNote.hidden = false;
        itemForm.scrollIntoView({ behavior: 'smooth', block: 'start' });
        itemForm.elements.title.focus({ preventScroll: true });
      });
    });
    if (cancelBtn) cancelBtn.addEventListener('click', stopEditing);

    itemForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var d = formData(itemForm);
      d.action = 'save_item';
      if (!d.id) delete d.id;
      withButton(submitBtn, d, d.id ? 'Item saved' : 'Item added', reloadItems);
    });
  }
  /* ── item pictures: choose, drop, or paste ───────────────────────────────
     Three ways in, one path through. A file cannot travel as JSON, so this
     posts multipart and does NOT go through post(): Content-Type has to be
     left to the browser so it can write its own boundary. */

  var IMG_OK = /^image\/(jpeg|png|webp|heic)$/i;

  function uploadItemImage(id, file, row) {
    if (!id || !file) return;
    /* Refuse the obvious wrong thing here rather than spending an upload to
       be told. The server checks the bytes regardless — this is courtesy,
       not security. */
    if (file.type && !IMG_OK.test(file.type)) {
      toast('That has to be a picture — JPEG, PNG, WebP or HEIC.', false);
      return;
    }
    if (row) row.classList.add('is-uploading');
    var label = row && row.querySelector('.gm-upl');
    var was = label ? label.firstChild.nodeValue : '';
    if (label) label.firstChild.nodeValue = ' Uploading… ';

    var fd = new FormData();
    fd.append('image', file);
    fd.append('item_id', String(id));

    /* The token goes in the header, exactly as post() sends it — that is what
       the server reads. */
    fetch(location.pathname + location.search, {
      method: 'POST',
      headers: { 'X-CSRF-Token': window.GIVE_CSRF || '' },
      body: fd,
      credentials: 'same-origin'
    })
      .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server did not answer with JSON.' }; }); })
      .then(function (j) {
        if (j && j.ok) { toast('Picture added'); reloadItems(); return; }
        if (row) row.classList.remove('is-uploading');
        if (label) label.firstChild.nodeValue = was;
        toast((j && j.error) || 'Could not upload that.', false);
      })
      .catch(function () {
        if (row) row.classList.remove('is-uploading');
        if (label) label.firstChild.nodeValue = was;
        toast('Could not upload that.', false);
      });
  }

  function rowId(row) { return row ? parseInt(row.getAttribute('data-item'), 10) : 0; }

  /* 1. the file button */
  document.querySelectorAll('[data-itemimg]').forEach(function (inp) {
    inp.addEventListener('change', function () {
      var f = inp.files && inp.files[0];
      if (f) uploadItemImage(inp.getAttribute('data-itemimg'), f, inp.closest('.gm-item'));
      inp.value = '';                 /* so choosing the same file twice still fires */
    });
  });

  /* 2. drag and drop, onto the row the picture belongs to.
     The window-level handlers matter as much as the row ones: without them a
     near-miss drop makes the browser navigate away to the file, losing
     whatever was half-typed in the form above. */
  window.addEventListener('dragover', function (e) { e.preventDefault(); });
  window.addEventListener('drop', function (e) { e.preventDefault(); });

  document.querySelectorAll('.gm-item').forEach(function (row) {
    var depth = 0;                    /* dragenter/leave fire per child — count, do not toggle */
    row.addEventListener('dragenter', function (e) {
      e.preventDefault(); depth++; row.classList.add('is-drop');
    });
    row.addEventListener('dragover', function (e) {
      e.preventDefault();
      if (e.dataTransfer) e.dataTransfer.dropEffect = 'copy';
    });
    row.addEventListener('dragleave', function () {
      depth = Math.max(0, depth - 1);
      if (!depth) row.classList.remove('is-drop');
    });
    row.addEventListener('drop', function (e) {
      e.preventDefault(); e.stopPropagation();
      depth = 0; row.classList.remove('is-drop');
      var dt = e.dataTransfer;
      if (!dt) return;
      var f = null;
      if (dt.files && dt.files.length) f = dt.files[0];
      else if (dt.items) {
        for (var i = 0; i < dt.items.length; i++) {
          if (dt.items[i].kind === 'file') { f = dt.items[i].getAsFile(); break; }
        }
      }
      if (f) uploadItemImage(rowId(row), f, row);
      else toast('Drop an image file — a link or some text will not do.', false);
    });
  });

  /* 3. paste.
     A paste has no coordinates, so it needs a target chosen beforehand:
     clicking or tabbing into a row arms it, and the row says so. Without that
     the alternative is guessing which of fifteen items the screenshot was
     meant for, and guessing wrong is worse than asking. */
  var pasteRow = null;
  function armRow(row) {
    if (pasteRow === row) return;
    document.querySelectorAll('.gm-item.is-armed').forEach(function (r) { r.classList.remove('is-armed'); });
    pasteRow = row || null;
    if (pasteRow) pasteRow.classList.add('is-armed');
  }
  document.querySelectorAll('.gm-item').forEach(function (row) {
    row.addEventListener('click', function () { armRow(row); });
    row.addEventListener('focusin', function () { armRow(row); });
  });

  document.addEventListener('paste', function (e) {
    var cd = e.clipboardData;
    if (!cd) return;
    var f = null;
    for (var i = 0; i < (cd.items || []).length; i++) {
      if (cd.items[i].kind === 'file' && IMG_OK.test(cd.items[i].type || '')) { f = cd.items[i].getAsFile(); break; }
    }
    if (!f) return;                   /* an ordinary text paste — leave it alone */
    if (!pasteRow) {
      toast('Click the item you want the picture on, then paste.', false);
      return;
    }
    e.preventDefault();
    uploadItemImage(rowId(pasteRow), f, pasteRow);
  });

  document.querySelectorAll('[data-imgclear]').forEach(function (b) {
    b.addEventListener('click', function () {
      withButton(b, { action: 'clear_item_image', item_id: +b.getAttribute('data-imgclear') },
                 'Removed', reloadItems);
    });
  });

  document.querySelectorAll('[data-funditem]').forEach(function (b) {
    b.addEventListener('click', function () {
      withButton(b, { action: 'fund_item', item_id: +b.getAttribute('data-funditem'), qty: 1 },
                 'Counted', reloadItems);
    });
  });
  document.querySelectorAll('[data-hideitem]').forEach(function (b) {
    b.addEventListener('click', function () {
      withButton(b, { action: 'save_item', id: +b.getAttribute('data-hideitem'),
                      status: b.getAttribute('data-status') }, 'Saved', reloadItems);
    });
  });
  document.querySelectorAll('[data-delitem]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (!window.confirm('Delete this item? Hiding it keeps the record.')) return;
      withButton(b, { action: 'delete_item', item_id: +b.getAttribute('data-delitem') }, 'Deleted', reloadItems);
    });
  });

  /* ── updates ───────────────────────────────────────────────────────────── */
  var updForm = document.getElementById('updateForm');
  if (updForm) {
    updForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var d = formData(updForm);
      d.action = 'post_update';
      var btn = updForm.querySelector('button[type=submit]');
      withButton(btn, d, 'Update posted', function () { location.reload(); });
    });
  }
  document.querySelectorAll('[data-delupdate]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (!window.confirm('Delete this update?')) return;
      withButton(b, { action: 'delete_update', update_id: +b.getAttribute('data-delupdate') }, 'Deleted', function () { location.reload(); });
    });
  });

  /* ── emailing donors ───────────────────────────────────────────────────── */
  document.querySelectorAll('[data-mail]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (!window.confirm('Email everyone who gave to this appeal?\n\nThe first batch goes now and the cron finishes the rest. Anyone already sent this update is skipped, so pressing it twice is safe.')) return;
      withButton(b, { action: 'mail_update', update_id: +b.getAttribute('data-mail') }, null, function (j) {
        var parts = [];
        if (j.sent)      parts.push(j.sent + ' sent');
        if (j.remaining) parts.push(j.remaining + ' queued for the cron');
        if (j.skipped)   parts.push(j.skipped + ' already had it');
        toast(j.note || (parts.length ? parts.join(' · ') : 'Nothing to send'));
      });
    });
  });

  /* ── sponsorship: handing money to NGV participants ────────────────────── */
  var allocForm = document.getElementById('allocForm');
  if (allocForm) {
    allocForm.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var amt = parseInt(allocForm.querySelector('input[name=amount]').value, 10) || 0;
      if (amt <= 0) { toast('Enter how much to hand on.', true); return; }
      if (!window.confirm('Hand ' + amt.toLocaleString('en-NG') + ' naira to the Vanguards furthest behind?\n\nThis posts a real payment on each account and sends each of them a receipt. It cannot be undone from this page.')) return;
      var btn = allocForm.querySelector('button[type=submit]');
      withButton(btn, { action: 'allocate_ngv', id: window.GIVE_APPEAL, amount: amt }, null, function (j) {
        /* Say what ACTUALLY moved, not what was asked for — only what is
           currently due can be paid, so the two often differ. */
        var msg = j.allocated.toLocaleString('en-NG') + ' naira placed with ' + j.participants +
                  (j.participants === 1 ? ' Vanguard' : ' Vanguards');
        if (j.returned > 0) msg += ' · ' + j.returned.toLocaleString('en-NG') + ' stays with the appeal (nothing more is due yet)';
        toast(msg);
        setTimeout(function () { location.reload(); }, 2600);
      });
    });
  }

  /* ── recurring gifts ───────────────────────────────────────────────────── */
  document.querySelectorAll('[data-stopsub]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (!window.confirm('Cancel this recurring gift?\n\nIt stops at Paystack as well as here, and cannot be restarted from this page — the donor would have to set it up again.')) return;
      withButton(b, { action: 'stop_recurring', sub_code: b.getAttribute('data-stopsub') }, 'Cancelled', function () { location.reload(); });
    });
  });

  /* ── tiers ─────────────────────────────────────────────────────────────── */
  var rows = document.getElementById('tierRows');
  function bindDrop(scope) {
    (scope || document).querySelectorAll('[data-droprow]').forEach(function (b) {
      if (b.dataset.bound) return;
      b.dataset.bound = '1';
      b.addEventListener('click', function () {
        var row = b.closest('.gm-tier-row');
        /* Never remove the last row — an empty editor gives nowhere to type,
           and "add a tier" to get back to where you were is a puzzle. */
        if (row && rows.querySelectorAll('.gm-tier-row').length > 1) row.remove();
        else if (row) row.querySelectorAll('input').forEach(function (i) { i.value = ''; });
      });
    });
  }
  bindDrop();
  var addTier = document.getElementById('addTier');
  if (addTier && rows) addTier.addEventListener('click', function () {
    var row = document.createElement('div');
    row.className = 'gm-tier-row';
    row.innerHTML = '<input class="t-amt" type="number" min="0" step="500" placeholder="5000">'
                  + '<input class="t-label" maxlength="80" placeholder="A week of lunches">'
                  + '<input class="t-impact" maxlength="200" placeholder="Feeds one child for five school days">'
                  + '<button type="button" class="gm-btn gm-ghost gm-sm" data-droprow>Remove</button>';
    rows.appendChild(row);
    bindDrop(rows);
    var first = row.querySelector('input');
    if (first) first.focus();
  });
  var saveTiers = document.getElementById('saveTiers');
  if (saveTiers && rows) saveTiers.addEventListener('click', function () {
    var tiers = [];
    rows.querySelectorAll('.gm-tier-row').forEach(function (r) {
      var amt = parseInt(r.querySelector('.t-amt').value, 10);
      if (!amt || amt <= 0) return;                  // a blank row is not an error, it is a blank row
      tiers.push({ amount_ngn: amt,
                   label: r.querySelector('.t-label').value,
                   impact: r.querySelector('.t-impact').value });
    });
    withButton(saveTiers, { action: 'save_tiers', appeal_id: window.GIVE_APPEAL, tiers: tiers },
               tiers.length + ' tier' + (tiers.length === 1 ? '' : 's') + ' saved', function () {
      var s = document.getElementById('tierSaved');
      if (s) { s.textContent = 'Saved'; setTimeout(function () { s.textContent = ''; }, 2600); }
    });
  });
})();
