/**
 * Give (/give/) behaviour. Vanilla ES2019, no dependencies. Nav, footer and contour texture come from avh.js.
 *
 * One sheet, three ways in, all paid on this page through window.avGive (assets/site/give-pay.js):
 *   - an item: whole units with the stepper, or ANY amount toward it;
 *   - one urgent target from "Where a gift goes first" (a need or an item), any amount up to what it needs;
 *   - "Give an amount, we place it": the amount is laid over the urgency queue and the lines shown before paying.
 * Every gift travels as { amount, place: { only? } }. The server plans again from those two values
 * (process-donation.php → GivePlace::plan), holds the plan against the payment, and places it only once
 * the payment is verified — nothing here decides where money lands.
 * An item that cannot be placed ("any number welcome", or its appeal is not live) carries data-avgv-plain
 * instead of a target: it is sent as an ordinary gift to that appeal, named for the item.
 * Runs on /give/ (main.avgv) and on each appeal's page ([data-avgv-root], give/appeal.php).
 * Every opener keeps a real href, so without this script there is still a way to give.
 */
(() => {
  'use strict';
  const root = document.querySelector('main.avgv') || document.querySelector('[data-avgv-root]');
  const sheet = document.querySelector('[data-avgv-sheet]'), scrim = document.querySelector('[data-avgv-scrim]');
  if (!root || !sheet || !scrim) return;
  const $ = (s, el = sheet) => el.querySelector(s);
  const run = (name, fn) => { try { fn(); } catch (err) { console.error('[avgv] ' + name, err); } };
  const naira = n => '₦' + Number(n).toLocaleString('en-NG');
  const digits = v => parseInt(String(v || '').replace(/[^0-9]/g, ''), 10) || 0;
  const plural = (n, w) => n + ' ' + (n === 1 || /s$/.test(w) ? w : w + 's');
  const MIN = 100;

  /* Ask the server what an amount buys. Read-only; the same planner init_payment uses. */
  const preview = (amount, only) => fetch('/process-donation.php', {
    method: 'POST', headers: { 'Content-Type': 'application/json' }, credentials: 'same-origin',
    body: JSON.stringify({ action: 'place_preview', amount, only: only || '' })
  }).then(r => r.json());

  const linesHtml = (lines) => lines.map(l => {
    const li = document.createElement('li');
    const a = document.createElement('span'); a.className = 'av-num'; a.textContent = naira(l.amount);
    const t = document.createElement('span');
    const b = document.createElement('b'); b.textContent = l.title;
    const sm = document.createElement('small'); sm.textContent = l.says;
    t.append(b, sm); li.append(a, t); return li;
  });

  let openSheet = null;

  run('sheet', () => {
    const form = $('[data-avgv-form]'), done = $('[data-avgv-done]'), errEl = $('[data-avgv-err]');
    const go = $('[data-avgv-go]'), amtEl = $('[data-avgv-amt]'), qtyEl = $('[data-avgv-qty-n]');
    const email = form.elements.email, name = form.elements.name, amountIn = form.elements.amount;
    const down = $('[data-avgv-qty="-1"]'), up = $('[data-avgv-qty="1"]');
    const modeBox = $('[data-avgv-mode]'), unitsBox = $('[data-avgv-units]'), amountBox = $('[data-avgv-amount]');
    const linesEl = $('[data-avgv-lines]'), hint = $('[data-avgv-amount-hint]');
    /* it = { kind: 'units'|'target'|'place', title, key, campaign, each, unit, left, next, max, amount } — no key: a plain gift to `campaign` */
    let it = null, qty = 1, mode = 'units', opener = null, busy = false, paid = false;

    const err = m => { errEl.textContent = m || ''; errEl.hidden = !m; };
    /* What this gift is, in naira, right now. Units: the first one may already be part-paid. */
    const total = () => {
      if (mode === 'units') return Math.max(0, it.each * qty - (it.next > 0 ? it.each - it.next : 0));
      return digits(amountIn.value);
    };
    const paint = () => {
      unitsBox.hidden = mode !== 'units'; amountBox.hidden = mode !== 'amount' || it.kind === 'place'; // placed: the amount is in the title, the lines are for it
      if (mode === 'units') { qtyEl.textContent = String(qty); down.disabled = qty <= 1; up.disabled = qty >= it.left; }
      const t = total();
      amtEl.textContent = t > 0 ? naira(t) : '';
      if (mode === 'amount' && it.kind !== 'place') {
        const bits = [];
        if (it.each > 0 && t > 0) {
          const start = it.next > 0 ? it.each - it.next : 0, whole = Math.floor((start + Math.min(t, it.max)) / it.each);
          bits.push(t >= it.max ? 'finishes this' : (whole > 0 ? 'covers ' + plural(whole, it.unit) : 'toward the next ' + it.unit));
        } else if (t > 0 && t >= it.max) bits.push('finishes this');
        hint.textContent = (it.max < 50000000 ? 'up to ' + naira(it.max) : '') + (bits.length ? ' · ' + bits.join(' · ') : '');
      }
    };
    const focusables = () => Array.from(sheet.querySelectorAll('button:not([disabled]),input,a[href]')).filter(x => x.offsetParent !== null);

    const open = (o, from) => {
      it = o; qty = 1; opener = from; paid = false; busy = false;
      $('[data-avgv-kicker]').textContent = o.kind === 'place' ? 'Placed where it is needed most' : (o.kind === 'units' ? 'Give' : 'Give toward this');
      $('[data-avgv-pay-item]').textContent = o.kind === 'place' ? 'Your ' + naira(o.amount) + ' would go to' : o.title;
      /* Units only make sense for a priced item; a need, and "place", take an amount. */
      const canUnits = o.each > 0 && o.left > 0 && o.kind !== 'place';
      modeBox.hidden = !canUnits;
      if (canUnits) $('[data-avgv-mode-units]').textContent = 'Whole ' + (o.unit ? o.unit + 's' : 'items').replace(/ss$/, 's');
      mode = canUnits && o.kind === 'units' ? 'units' : 'amount';
      form.elements.mode.value = mode;
      amountIn.value = o.amount ? String(o.amount) : '';
      linesEl.hidden = o.kind !== 'place'; linesEl.replaceChildren(...(o.lines ? linesHtml(o.lines) : []));
      hint.textContent = '';
      form.hidden = false; done.hidden = true; err(''); go.disabled = false; go.classList.remove('is-busy'); go.removeAttribute('aria-busy');
      $('[data-avgv-go-idle]').hidden = false; $('[data-avgv-go-busy]').hidden = true;
      paint();
      sheet.hidden = scrim.hidden = false; document.documentElement.style.overflow = 'hidden';
      $('[data-avgv-pay-item]').focus();
    };
    openSheet = open;
    const close = () => {
      if (sheet.hidden || busy) return;
      sheet.hidden = scrim.hidden = true; document.documentElement.style.overflow = '';
      if (paid) { location.reload(); return; } // the lists re-read the verified totals
      if (opener && opener.focus) opener.focus();
    };

    /* Openers: items and the urgent list. */
    root.querySelectorAll('[data-avgv-target],[data-avgv-plain]').forEach(a => a.addEventListener('click', e => {
      if (!window.avGive) return; // let the href do its job
      e.preventDefault();
      const d = a.dataset, isItemRow = d.avgvKind === 'units' || a.closest('.avgv-item') !== null;
      open({
        kind: isItemRow ? 'units' : 'target', title: d.avgvItem || '', key: d.avgvTarget || '', campaign: d.avgvPlain || 'general',
        each: parseInt(d.avgvEach, 10) || 0, unit: d.avgvUnit || 'item', left: Math.max(0, parseInt(d.avgvLeft, 10) || 0),
        next: parseInt(d.avgvNext, 10) || 0, max: parseInt(d.avgvMax, 10) || 50000000,
        amount: isItemRow ? 0 : (parseInt(d.avgvPay, 10) || 0)
      }, a);
    }));
    form.querySelectorAll('input[name=mode]').forEach(r => r.addEventListener('change', () => {
      mode = r.value;
      if (mode === 'amount' && !digits(amountIn.value)) amountIn.value = String(Math.min(it.max, it.each || 5000));
      paint(); (mode === 'amount' ? amountIn : up).focus();
    }));
    amountIn.addEventListener('input', () => { if (!errEl.hidden) err(''); paint(); });
    down.addEventListener('click', () => { if (qty > 1) { qty--; paint(); } });
    up.addEventListener('click', () => { if (qty < it.left) { qty++; paint(); } });
    sheet.querySelectorAll('[data-avgv-close]').forEach(b => b.addEventListener('click', close));
    $('[data-avgv-finish]').addEventListener('click', close);
    scrim.addEventListener('click', close);
    document.addEventListener('keydown', e => {
      if (sheet.hidden) return;
      if (e.key === 'Escape') { e.stopImmediatePropagation(); close(); return; }
      if (e.key !== 'Tab') return;
      const f = focusables(); if (!f.length) return;
      const first = f[0], last = f[f.length - 1];
      if (!sheet.contains(document.activeElement)) { e.preventDefault(); first.focus(); return; }
      if (e.shiftKey && (document.activeElement === first || document.activeElement === $('[data-avgv-pay-item]'))) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }, true);
    email.addEventListener('input', () => { if (!errEl.hidden) err(''); });

    form.addEventListener('submit', e => {
      e.preventDefault();
      if (busy || !it) return;
      const amount = total();
      if (amount < MIN) { err('Give at least ' + naira(MIN) + '.'); (mode === 'amount' ? amountIn : go).focus(); return; }
      if (it.kind !== 'place' && amount > it.max) { err('This one needs ' + naira(it.max) + ' to finish. Give up to that, or let us place the rest.'); amountIn.focus(); return; }
      const em = email.value.trim();
      if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em)) { err('We need an email address to send you the receipt.'); email.setAttribute('aria-invalid', 'true'); email.focus(); return; }
      email.removeAttribute('aria-invalid');
      const whole = name.value.trim(), sp = whole.indexOf(' '), o = it;
      busy = true; go.disabled = true; go.classList.add('is-busy'); go.setAttribute('aria-busy', 'true'); err('');
      const idle = $('[data-avgv-go-idle]'), wait = $('[data-avgv-go-busy]');
      idle.hidden = true; wait.hidden = false;
      const reset = () => { busy = false; go.disabled = false; go.classList.remove('is-busy'); go.removeAttribute('aria-busy'); idle.hidden = false; wait.hidden = true; };
      window.avGive.give({
        amount, email: em, firstName: sp > 0 ? whole.slice(0, sp) : whole, lastName: sp > 0 ? whole.slice(sp + 1) : '',
        frequency: 'One-time',
        place: o.kind === 'place' ? {} : (o.key ? { only: o.key } : undefined),
        campaign: o.key || o.kind === 'place' ? undefined : o.campaign,
        message: o.key || o.kind === 'place' ? '' : 'For: ' + o.title,
        onDone: (state, data) => {
          busy = false; paid = true; form.hidden = true; done.hidden = false;
          const placed = (data && Array.isArray(data.placed)) ? data.placed : [];
          const ul = $('[data-avgv-done-lines]');
          ul.replaceChildren(...placed.map(p => { const li = document.createElement('li'); li.textContent = naira(p.amount) + ' — ' + p.title; return li; }));
          ul.hidden = !placed.length;
          $('[data-avgv-done-p]').textContent = state !== 'paid'
            ? 'Your gift is with Paystack. It is placed, and the receipt sent, as soon as it settles.'
            : (placed.length ? 'A receipt is on its way. Here is where your ' + naira(amount) + ' went:' : 'A receipt is on its way, and the list will show your gift when you close this.');
          $('[data-avgv-done-h]').focus();
        },
        onError: msg => { reset(); if (msg) err(msg); else go.focus(); }, // empty message = they closed Paystack themselves
        fallback: () => { location.href = '/donate.html?amount=' + amount; }
      });
    });
  });

  /* "Give an amount, we place it": chips and Other → live preview → the sheet. */
  run('place', () => {
    const f = root.querySelector('[data-avgv-place-form]'), out = root.querySelector('[data-avgv-plan]');
    if (!f || !out) return;
    const other = f.querySelector('[data-avgv-other]');
    const forKey = (f.elements.for && f.elements.for.value) || '';
    let seq = 0, timer = null, last = null;

    const draw = (amount, d) => {
      out.replaceChildren();
      if (!d || !d.success) {
        const p = document.createElement('p'); p.className = 'avgv-err'; p.setAttribute('role', 'alert');
        p.textContent = (d && d.message) || 'We could not work that out just now. Try again, or give to the general fund.';
        out.append(p); last = null; return;
      }
      last = { amount, lines: d.lines };
      const h = document.createElement('h3'); h.textContent = 'Your ' + naira(amount) + ' would go to';
      const ol = document.createElement('ol'); ol.append(...linesHtml(d.lines));
      out.append(h, ol);
      if (d.rest > 0) { const p = document.createElement('p'); p.className = 'avgv-plan-rest'; p.textContent = naira(d.rest) + ' more than the open needs add up to goes to the general fund.'; out.append(p); }
      const b = document.createElement('button'); b.type = 'button'; b.className = 'avgv-go';
      const fig = document.createElement('span'); fig.className = 'av-num'; fig.textContent = naira(amount);
      b.append('Give ', fig);
      b.addEventListener('click', () => { if (openSheet && last) openSheet({ kind: 'place', title: '', key: '', each: 0, left: 0, next: 0, max: 50000000, amount: last.amount, lines: last.lines }, b); });
      out.append(b);
    };
    const ask = amount => {
      if (amount < MIN) return;
      const mine = ++seq;
      out.setAttribute('aria-busy', 'true');
      preview(amount, forKey).then(d => { if (mine === seq) draw(amount, d); })
        .catch(() => { if (mine === seq) draw(amount, null); })
        .finally(() => { if (mine === seq) out.removeAttribute('aria-busy'); });
    };
    f.querySelectorAll('input[name=give]').forEach(r => r.addEventListener('change', () => { other.value = ''; ask(digits(r.value)); }));
    other.addEventListener('input', () => {
      f.querySelectorAll('input[name=give]').forEach(r => { r.checked = false; });
      clearTimeout(timer); timer = setTimeout(() => ask(digits(other.value)), 350);
    });
    f.addEventListener('submit', e => { e.preventDefault(); ask(digits(other.value) || digits((f.querySelector('input[name=give]:checked') || {}).value)); });
    /* Arrived with ?give= (a link, or the no-script form): the server drew it — make its button open the sheet. */
    const go = out.querySelector('[data-avgv-place-go]');
    if (go) {
      const amount = digits(go.textContent);
      const lines = Array.from(out.querySelectorAll('ol li')).map(li => ({ amount: digits(li.querySelector('.av-num').textContent), title: li.querySelector('b').textContent, says: li.querySelector('small').textContent }));
      go.addEventListener('click', e => { if (!window.avGive || !openSheet) return; e.preventDefault(); openSheet({ kind: 'place', title: '', key: '', each: 0, left: 0, next: 0, max: 50000000, amount, lines }, go); });
    }
  });

  /* "Ask Chioma where to give": open her with the question asked. She answers from GivePlace's own queue
     (ChiomaTools give_where) and links back here with ?give= or ?for=. */
  run('ask', () => {
    const b = root.querySelector('[data-avgv-ask]');
    if (!b) return;
    b.addEventListener('click', () => {
      const other = root.querySelector('[data-avgv-other]'), chip = root.querySelector('input[name=give]:checked');
      const amount = digits((other && other.value) || (chip && chip.value));
      const q = amount ? 'Where would ' + naira(amount) + ' do the most good right now?' : 'Where would my gift do the most good right now?';
      if (window.chioma && window.chioma.open) window.chioma.open(q);
      else location.href = '/contact.html?about=' + encodeURIComponent(q);
    });
  });
})();
