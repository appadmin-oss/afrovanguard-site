/* people/people.js — the People directory (/people/) at any size, and the way back to it
 * from a profile.
 *
 * Directory. The page is complete without this file: the server pages and filters
 * everybody (?q=, ?g=, ?letter=, ?page=, all plain links and a GET form). This makes
 * the same states instant: the first time the directory comes near the screen (or the
 * visitor types, or clicks a filter, a letter or a page) it fetches people/feed.php
 * once — the public card fields of every listable person — and from then on searches,
 * filters, counts and pages in the browser, by the same rules as lib/people.php:
 *   - the search folds accents, matches name, role, team, office and place, and
 *     forgives one wrong, missing or extra letter in a word of 5+ letters;
 *   - each filter's count is counted with the other filters on;
 *   - A to Z by the filed name (titles such as "Dr." skipped), 48 to a page.
 * The address stays in step (history.replaceState while typing, pushState for a click,
 * so Back goes back), the result count is spoken (a role="status" region), matches are
 * marked with <mark>, and a page change moves focus to the directory's heading.
 * Cards are built as nodes, never parsed from a string. If the feed cannot be had, a click simply
 * follows its link.
 *
 * Profile. "All our people" goes back to the directory as the visitor left it (the
 * same-origin referrer, else the last state this tab saw), never anywhere else.
 */
(function () {
  'use strict';
  var STORE = 'ppl:dir';
  var KEYS = ['q', 'g', 'letter', 'page'];
  function store(v) { try { if (v === undefined) return sessionStorage.getItem(STORE) || ''; sessionStorage.setItem(STORE, v); } catch (e) {} return ''; }

  /* ── Profile: the way back ─────────────────────────────────────────── */
  var back = document.querySelector('[data-ppl-back]');
  if (back) {
    var search = '';
    try {
      var r = document.referrer ? new URL(document.referrer) : null;
      if (r && r.origin === location.origin && r.pathname === '/people/') search = r.search;
    } catch (e) {}
    if (!search) search = store();
    // Only our own keys, rebuilt, so nothing else from the referrer reaches the link.
    var src = new URLSearchParams(search), out = new URLSearchParams();
    KEYS.forEach(function (k) { var v = (src.get(k) || '').slice(0, 80); if (v) out.set(k, v); });
    var qs = out.toString();
    if (qs) back.setAttribute('href', '/people/?' + qs + '#ppl-directory');
  }

  /* ── Directory ─────────────────────────────────────────────────────── */
  var sec = document.querySelector('[data-ppl-dir]');
  /* Fit each name to its card. A name that wraps but would sit on one line at up
     to 20% smaller is shrunk to that line. A name too long for that keeps its size
     and wraps in balanced lines. A single word wider than the card shrinks until it
     fits, down to 60%, and only then may the CSS break inside it. Sizes start from
     the CSS step (data-nm). */
  var NM_SIZE = [1, 0.93, 0.86, 0.78];
  function nmFit(root) {
    (root || document).querySelectorAll('.nm').forEach(function (n) {
      var box = n.closest('h1,h2,h3,h4,p'); if (!box || !n.offsetParent) return;
      var base = NM_SIZE[+n.getAttribute('data-nm') || 0] || 1, size = base;
      var over = function () { return box.scrollWidth > box.clientWidth + 1; };
      n.style.fontSize = ''; n.style.overflowWrap = 'normal';
      while (size > 0.6 && over()) { size -= 0.04; n.style.fontSize = size.toFixed(2) + 'em'; }
      if (!over() && n.getClientRects().length > 1) {
        var s = size;
        while (s > base * 0.8 && n.getClientRects().length > 1) { s -= 0.02; n.style.fontSize = s.toFixed(2) + 'em'; }
        if (n.getClientRects().length > 1) n.style.fontSize = size === base ? '' : size.toFixed(2) + 'em';
      }
      n.style.overflowWrap = over() ? '' : 'normal';
    });
  }
  nmFit();
  var nmT; window.addEventListener('resize', function () { clearTimeout(nmT); nmT = setTimeout(function () { nmFit(); }, 150); });

  /* ── P47: the phone layout ───────────────────────────────────────────── */
  var phone = window.matchMedia ? window.matchMedia('(max-width:600px)') : null;
  /* The sticky "On this page" bar sits right under the sticky site header. */
  var head = document.querySelector('.avh-head');
  function headH() { if (head) document.documentElement.style.setProperty('--ppl-head', head.offsetHeight + 'px'); }
  headH(); window.addEventListener('resize', headH);

  /* Each team (Directorates, Institutions, Volunteers) becomes one row that opens
     with a tap: its name, how many, a few faces. Wider screens show them open. */
  var accN = 0;
  function accSetup() {
    document.querySelectorAll('.ppl-group .ppl-sub').forEach(function (sub) {
      var h = sub.querySelector('.ppl-sub-h'), grid = sub.querySelector('.ppl-grid');
      if (!h || !grid) return;
      if (!sub.classList.contains('is-acc') && phone && phone.matches) {
        if (!grid.id) grid.id = 'ppl-acc-' + (++accN);
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'ppl-acc';
        b.setAttribute('aria-expanded', 'false'); b.setAttribute('aria-controls', grid.id);
        var t = document.createElement('span'); t.className = 'ppl-acc-t';
        while (h.firstChild) t.appendChild(h.firstChild);
        var faces = document.createElement('span'); faces.className = 'ppl-acc-faces'; faces.setAttribute('aria-hidden', 'true');
        grid.querySelectorAll('.ppl-av').forEach(function (av, i) { if (i < 3) { var c = av.cloneNode(true); c.removeAttribute('id'); faces.appendChild(c); } });
        var ic = document.createElement('span'); ic.className = 'ppl-acc-i'; ic.setAttribute('aria-hidden', 'true'); ic.textContent = '⌄';
        b.appendChild(t); b.appendChild(faces); b.appendChild(ic); h.appendChild(b);
        sub.classList.add('is-acc', 'is-shut');
        b.addEventListener('click', function () {
          var open = b.getAttribute('aria-expanded') !== 'true';
          b.setAttribute('aria-expanded', String(open)); sub.classList.toggle('is-shut', !open);
          if (open) nmFit(sub);
        });
      } else if (sub.classList.contains('is-acc') && !(phone && phone.matches)) {
        var btn = h.querySelector('.ppl-acc'), tt = btn && btn.querySelector('.ppl-acc-t');
        if (btn && tt) { while (tt.firstChild) h.insertBefore(tt.firstChild, btn); btn.remove(); }
        sub.classList.remove('is-acc', 'is-shut');
      }
    });
  }
  accSetup();
  if (phone) { if (phone.addEventListener) phone.addEventListener('change', accSetup); else if (phone.addListener) phone.addListener(accSetup); }
  /* A link to a team (#ppl-b-sts, from the organogram) opens it. */
  function openFromHash() {
    var t = location.hash && document.getElementById(location.hash.slice(1));
    var b = t && t.classList.contains('is-shut') && t.querySelector('.ppl-acc');
    if (b) b.click();
  }
  openFromHash(); window.addEventListener('hashchange', openFromHash);

  /* "On this page" marks the section in view. */
  var jump = document.querySelector('.ppl-jump-l');
  if (jump && 'IntersectionObserver' in window) {
    var links = {};
    jump.querySelectorAll('a[href^="#"]').forEach(function (a) { links[a.getAttribute('href').slice(1)] = a; });
    var io = new IntersectionObserver(function (es) {
      es.forEach(function (e) {
        if (!e.isIntersecting || !links[e.target.id]) return;
        Object.keys(links).forEach(function (k) { links[k].removeAttribute('aria-current'); });
        var a = links[e.target.id]; a.setAttribute('aria-current', 'true');
        var l = a.offsetLeft - 16; if (Math.abs(jump.scrollLeft - l) > 4) jump.scrollTo({ left: l, behavior: 'smooth' });
      });
    }, { rootMargin: '-40% 0px -55% 0px' });
    Object.keys(links).forEach(function (id) { var el2 = document.getElementById(id); if (el2) io.observe(el2); });
  }

  if (!sec || !window.fetch || !window.history || !history.replaceState) return;
  var main = document.querySelector('.ppl-dir');
  if (main) main.classList.add('ppl-js');
  var form = sec.querySelector('[data-ppl-form]');
  var q = document.getElementById('ppl-q');
  var facetsNav = sec.querySelector('[data-ppl-facets]');
  var azNav = sec.querySelector('[data-ppl-az]');
  var status = document.getElementById('ppl-status');
  var clear = sec.querySelector('[data-ppl-clear]');
  var results = document.getElementById('ppl-results');
  var empty = document.getElementById('ppl-empty');
  var pager = sec.querySelector('[data-ppl-pager]');
  var heading = document.getElementById('ppl-dir-h');
  var hero = document.querySelector('[data-ppl-hsearch]');
  var PER = parseInt(sec.getAttribute('data-per'), 10) || 48;
  var LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ#'.split('');
  var data = null, loading = null, timer = 0;
  var state = read(location.search);
  var fmt = function (n) { return Number(n).toLocaleString('en-GB'); };

  function read(search) {
    var p = new URLSearchParams(search), st = { q: (p.get('q') || '').replace(/\s+/g, ' ').trim().slice(0, 80), g: (p.get('g') || '').toLowerCase(), letter: (p.get('letter') || '').toUpperCase(), page: parseInt(p.get('page'), 10) || 1 };
    if (!/^[A-Z#]$/.test(st.letter)) st.letter = '';
    if (st.page < 1) st.page = 1;
    return st;
  }
  function href(st) {
    var p = new URLSearchParams();
    if (st.q) p.set('q', st.q);
    if (st.g) p.set('g', st.g);
    if (st.letter) p.set('letter', st.letter);
    if (st.page > 1) p.set('page', String(st.page));
    var qs = p.toString();
    return '/people/' + (qs ? '?' + qs : '') + '#ppl-directory';
  }
  function merge(over) { var st = { q: state.q, g: state.g, letter: state.letter, page: 1 }; for (var k in over) st[k] = over[k]; return st; }

  /* ── The search, as lib/people.php av_people_match ── */
  function norm(s) {
    s = String(s || '').toLowerCase();
    return s.normalize ? s.normalize('NFD').replace(/[̀-ͯ]/g, '') : s;
  }
  /* Levenshtein distance, stopping early once it is past 1. */
  function within1(a, b) {
    if (a === b) return true;
    var la = a.length, lb = b.length;
    if (Math.abs(la - lb) > 1) return false;
    var i = 0, j = 0, edits = 0;
    while (i < la && j < lb) {
      if (a[i] === b[j]) { i++; j++; continue; }
      if (++edits > 1) return false;
      if (la > lb) i++; else if (lb > la) j++; else { i++; j++; }
    }
    return edits + (la - i) + (lb - j) <= 1;
  }
  /* A query word against one word of the text: the start of it, or (5+ letters) within one edit
     of it or of its start. Returns how many letters of the text word matched, or 0. */
  function wordHit(w, t) {
    if (t.indexOf(w) === 0) return w.length;
    if (w.length < 5 || !/^[a-z]+$/.test(w)) return 0;
    if (within1(w, t)) return t.length;
    for (var n = w.length - 1; n <= w.length + 1; n++) {
      if (n < t.length && within1(w, t.slice(0, n))) return n;
    }
    return 0;
  }
  function matches(p, words) {
    for (var i = 0; i < words.length; i++) {
      var w = words[i];
      if (p.h.indexOf(w) !== -1) continue;
      if (w.length < 5 || !/^[a-z]+$/.test(w)) return false;   // typos forgiven in words, not numbers
      var hit = false;
      for (var k = 0; k < p._tok.length && !hit; k++) if (wordHit(w, p._tok[k])) hit = true;
      if (!hit) return false;
    }
    return true;
  }

  function load() {
    if (data) return Promise.resolve(data);
    if (loading) return loading;
    loading = fetch('/people/feed.php', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (r) { if (!r.ok) throw new Error('feed ' + r.status); return r.json(); })
      .then(function (d) {
        if (!d || !d.people) throw new Error('feed');
        d.people.forEach(function (p) { p._tok = p.h.split(/[^a-z0-9]+/).filter(Boolean); });
        d.defs = {}; d.facets.forEach(function (f) { d.defs[f.k] = f; });
        PER = d.per || PER;
        data = d; return d;
      });
    loading.catch(function () { loading = null; });
    return loading;
  }

  /* ── One page, with every filter's count (lib/people.php av_people_directory) ── */
  function compute(st) {
    if (!data.defs[st.g]) st.g = '';
    var words = norm(st.q).split(/\s+/).filter(Boolean);
    var facets = {}, letters = {}, hits = [], everyone = 0;
    data.facets.forEach(function (f) { facets[f.k] = 0; });
    LETTERS.forEach(function (l) { letters[l] = 0; });
    data.people.forEach(function (p) {
      if (words.length && !matches(p, words)) return;
      var inG = !st.g || p.f.indexOf(st.g) !== -1, inL = !st.letter || p.l === st.letter;
      if (inL) { everyone++; p.f.forEach(function (f) { facets[f]++; }); }
      if (inG) letters[p.l]++;
      if (inG && inL) hits.push(p);
    });
    var pages = Math.max(1, Math.ceil(hits.length / PER));
    st.page = Math.max(1, Math.min(pages, st.page));
    return { st: st, words: words, items: hits.slice((st.page - 1) * PER, st.page * PER), total: hits.length, pages: pages, facets: facets, letters: letters, everyone: everyone };
  }

  function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text !== undefined) n.textContent = text; return n; }
  function sr(text) { return el('span', 'av-sr', text); }

  /* Wrap what matched in <mark>, built as nodes. */
  function highlight(node, text, words) {
    node.textContent = '';
    if (!words.length) { node.textContent = text; return; }
    var folded = '', at = [];
    for (var i = 0; i < text.length; i++) { var f = norm(text[i]); for (var k = 0; k < f.length; k++) { folded += f[k]; at.push(i); } }
    at.push(text.length);
    var ranges = [];
    words.forEach(function (w) {
      var p = folded.indexOf(w);
      while (p !== -1) { ranges.push([p, p + w.length]); p = folded.indexOf(w, p + w.length); }
      if (w.length >= 5) { var re = /[a-z0-9]+/g, m; while ((m = re.exec(folded))) { if (wordHit(w, m[0])) ranges.push([m.index, m.index + m[0].length]); } }
    });
    if (!ranges.length) { node.textContent = text; return; }
    ranges.sort(function (a, b) { return a[0] - b[0]; });
    var merged = [ranges[0].slice()];
    ranges.slice(1).forEach(function (r) { var l = merged[merged.length - 1]; if (r[0] <= l[1]) l[1] = Math.max(l[1], r[1]); else merged.push(r.slice()); });
    var last = 0;
    merged.forEach(function (r) {
      var s = at[r[0]], e = at[r[1]];
      if (s > last) node.appendChild(document.createTextNode(text.slice(last, s)));
      node.appendChild(el('mark', '', text.slice(s, e)));
      last = e;
    });
    if (last < text.length) node.appendChild(document.createTextNode(text.slice(last)));
  }

  /* A name's size step: the same numbers as av_name_step() in lib/people.php. */
  var NM_STEPS = [16, 22, 30], NM_LONG_WORD = 13;
  function nmStep(name) {
    var n = String(name).replace(/\s+/g, ' ').trim(), word = 0, step = 0;
    n.split(' ').forEach(function (w) { word = Math.max(word, w.length); });
    NM_STEPS.forEach(function (max, i) { if (n.length > max) step = i + 1; });
    if (word >= NM_LONG_WORD) step = Math.max(step, 2);
    return { step: step, word: word >= NM_LONG_WORD };
  }
  function nmSpan(name) {
    var s = nmStep(name), sp = el('span', 'nm');
    sp.setAttribute('data-nm', s.step); if (s.word) sp.setAttribute('data-nm-word', '');
    return sp;
  }
  /* One card, the same markup as the server's ($card in people/index.php). */
  function card(p, words, i) {
    var li = el('li', 'ppl-card'); li.setAttribute('data-id', p.id); li.style.setProperty('--i', i);
    var av = el('span', 'ppl-av ppl-tint-' + p.t + (p.p ? ' ppl-av--ph' : ''), p.i); av.setAttribute('aria-hidden', 'true');
    if (p.p) {
      var img = el('img', 'ppl-tint-' + p.t);
      img.alt = ''; img.width = 128; img.height = 128; img.loading = 'lazy'; img.decoding = 'async';
      img.setAttribute('data-ini', p.i); img.src = p.p;
      av.appendChild(img);
    }
    var b = el('div', 'ppl-card-b'), h = el('h3', 'ppl-card-n'), a = el('a');
    var nm = nmSpan(p.n); highlight(nm, p.n, words); a.href = p.u; a.appendChild(nm); h.appendChild(a); b.appendChild(h);
    var r = el('p', 'ppl-card-r'); highlight(r, p.r, words); b.appendChild(r);
    if (p.d) { var d = el('p', 'ppl-card-d'); highlight(d, p.d, words); b.appendChild(d); }
    var go = el('span', 'ppl-go', '→'); go.setAttribute('aria-hidden', 'true');
    li.appendChild(av); li.appendChild(document.createTextNode(' ')); li.appendChild(b); li.appendChild(go);
    return li;
  }

  /* A team's "See all N" opens the rest of the team in place, from the same feed, instead of
     leaving for the directory. The link stays a real link without script. */
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('.ppl-group .ppl-seeall a');
    if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.button) return;
    var sub = a.closest('.ppl-sub'), ul = sub && sub.querySelector('.ppl-grid'), g = sub && sub.id.replace(/^ppl-b-/, '');
    if (!ul || !g) return;
    e.preventDefault();
    a.setAttribute('aria-busy', 'true');
    load().then(function (d) {
      var shown = {}, n = 0;
      ul.querySelectorAll('[data-id]').forEach(function (li) { shown[li.getAttribute('data-id')] = 1; });
      d.people.forEach(function (p) { if (p.f.indexOf(g) !== -1 && !shown[p.id]) ul.appendChild(card(p, [], n++)); });
      /* On a phone people.css hides all but the first six; the whole team is wanted now. */
      ul.classList.add('ppl-grid--all');
      a.parentNode.remove();
      nmFit(ul);
      var first = ul.children[ul.children.length - n];
      if (first) { var l = first.querySelector('a'); if (l) l.focus({ preventScroll: true }); }
    }).catch(function () { window.location.href = a.href; });
  });

  function chip(f, n, st, sub) {
    var li = el('li'), a = el('a', 'ppl-fchip' + (sub ? ' ppl-fchip--sub' : ''));
    a.href = href(merge({ g: f })); a.rel = 'nofollow'; a.setAttribute('data-g', f);
    if (st.g === f) a.setAttribute('aria-current', 'true');
    a.appendChild(document.createTextNode((f ? data.defs[f].label : 'Everyone') + ' '));
    a.appendChild(el('span', 'ppl-fchip-n', fmt(n)));
    li.appendChild(a); return li;
  }

  function render(res, how) {
    var st = res.st;
    state = st;
    /* Filters: the groups with anybody (and the one that is on), then that group's teams. */
    if (facetsNav) {
      facetsNav.textContent = '';
      var row = el('ul', 'ppl-frow');
      row.appendChild(chip('', res.everyone, st, false));
      var parent = st.g ? (data.defs[st.g].parent || st.g) : '';
      data.facets.forEach(function (f) { if (!f.parent && (res.facets[f.k] > 0 || f.k === parent)) row.appendChild(chip(f.k, res.facets[f.k], st, false)); });
      facetsNav.appendChild(row);
      var kids = parent ? data.facets.filter(function (f) { return f.parent === parent && (res.facets[f.k] > 0 || f.k === st.g); }) : [];
      if (kids.length) {
        var sub = el('ul', 'ppl-frow ppl-frow--sub');
        kids.forEach(function (f) { sub.appendChild(chip(f.k, res.facets[f.k], st, true)); });
        facetsNav.appendChild(sub);
      }
      var on = facetsNav.querySelector('[aria-current]');
      if (on && on.scrollIntoView && on.parentNode.parentNode.scrollWidth > on.parentNode.parentNode.clientWidth) {
        var rowEl = on.parentNode.parentNode; rowEl.scrollLeft = Math.max(0, on.parentNode.offsetLeft - 24);
      }
    }
    /* A to Z: a link for a letter with anybody, a dimmed letter for one without. */
    if (azNav) {
      azNav.textContent = '';
      var ul = el('ul'), all = el('a', '', 'All');
      all.href = href(merge({ letter: '' })); all.rel = 'nofollow'; all.setAttribute('data-letter', '');
      if (!st.letter) all.setAttribute('aria-current', 'true');
      var li0 = el('li'); li0.appendChild(all); ul.appendChild(li0);
      LETTERS.forEach(function (L) {
        var li = el('li'), n = res.letters[L];
        if (n > 0 || st.letter === L) {
          var a = el('a', '', L); a.href = href(merge({ letter: L })); a.rel = 'nofollow'; a.setAttribute('data-letter', L);
          a.appendChild(sr(' (' + n + ')'));
          if (st.letter === L) a.setAttribute('aria-current', 'true');
          li.appendChild(a);
        } else { var s = el('span', '', L); s.setAttribute('aria-disabled', 'true'); s.setAttribute('data-letter', L); li.appendChild(s); }
        ul.appendChild(li);
      });
      azNav.appendChild(ul);
    }
    /* The people */
    var frag = document.createDocumentFragment();
    res.items.forEach(function (p, i) { frag.appendChild(card(p, res.words, i)); });
    results.textContent = '';
    results.classList.remove('is-in');
    void results.offsetWidth;   // restart the entrance
    results.appendChild(frag);
    results.classList.add('is-in');
    results.removeAttribute('aria-busy');
    if (empty) {
      empty.hidden = res.total !== 0;
      var t = empty.querySelector('.ppl-empty-t');
      if (t && res.total === 0) {
        t.textContent = 'No one matches';
        if (st.q) { t.appendChild(document.createTextNode(' “')); t.appendChild(el('span', '', st.q)); t.appendChild(document.createTextNode('”')); }
        else t.appendChild(document.createTextNode(' those filters'));
        t.appendChild(document.createTextNode('.'));
      }
    }
    var filtered = !!(st.q || st.g || st.letter);
    if (clear) clear.hidden = !filtered;
    /* Pages: the first, the last, and the ones either side of this one. */
    if (pager) {
      pager.textContent = '';
      pager.hidden = res.pages < 2;
      var pl = el('ul'), lastShown = 0;
      var add = function (n, label, cls, rel) {
        var li = el('li', cls || ''), a = el('a');
        a.href = href(merge({ page: n })); a.setAttribute('data-page', String(n));
        if (rel) a.rel = rel + (filtered ? ' nofollow' : ''); else if (filtered) a.rel = 'nofollow';
        if (label) { if (label === 'prev') { var ar = el('span', '', '← '); ar.setAttribute('aria-hidden', 'true'); a.appendChild(ar); a.appendChild(document.createTextNode('Previous')); a.appendChild(sr(' page')); }
                     else { a.appendChild(document.createTextNode('Next')); a.appendChild(sr(' page')); var ar2 = el('span', '', ' →'); ar2.setAttribute('aria-hidden', 'true'); a.appendChild(ar2); } }
        else { a.appendChild(sr('Page ')); a.appendChild(document.createTextNode(String(n))); if (n === st.page) a.setAttribute('aria-current', 'page'); }
        li.appendChild(a); pl.appendChild(li);
      };
      if (st.page > 1) add(st.page - 1, 'prev', 'ppl-pg-prev', 'prev');
      for (var n = 1; n <= res.pages; n++) {
        if (n === 1 || n === res.pages || Math.abs(n - st.page) <= 1 || (st.page <= 3 && n <= 4) || (st.page >= res.pages - 2 && n >= res.pages - 3)) {
          if (lastShown && n > lastShown + 1) { var gap = el('li', 'ppl-pg-gap', '…'); gap.setAttribute('aria-hidden', 'true'); pl.appendChild(gap); }
          add(n); lastShown = n;
        }
      }
      if (st.page < res.pages) add(st.page + 1, 'next', 'ppl-pg-next', 'next');
      pager.appendChild(pl);
    }
    /* Spoken once the typing settles (role="status"). */
    if (status) {
      var from = (st.page - 1) * PER + 1, to = from + res.items.length - 1;
      status.textContent = res.total === 0 ? 'No people match'
        : res.pages > 1 ? 'Showing ' + fmt(from) + '–' + fmt(to) + ' of ' + fmt(res.total) + (res.total === 1 ? ' person' : ' people')
        : 'Showing ' + (res.total === 1 ? '1 person' : 'all ' + fmt(res.total) + ' people');
    }
    /* The address, and this tab's memory of it for the profile's way back. */
    var url = href(st), own = url.replace(/^\/people\//, '').replace(/#.*$/, '');
    try { if (how && how.push) history.pushState({ ppl: 1 }, '', url); else history.replaceState({ ppl: 1 }, '', url); } catch (e) {}
    store(own);
    if (how && how.focus && heading) {
      heading.focus({ preventScroll: true });
      sec.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
    }
  }

  /* Show a state: at once when the feed is here, else after fetching it; if that fails, the link. */
  function go(st, how) {
    if (data) { render(compute(st), how); return; }
    results.setAttribute('aria-busy', 'true');
    load().then(function () { render(compute(st), how); })
      .catch(function () { results.removeAttribute('aria-busy'); location.href = href(st); });
  }

  sec.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
    var a = e.target.closest ? e.target.closest('a') : null;
    if (!a || !sec.contains(a)) return;
    var st;
    if (a.hasAttribute('data-g')) st = merge({ g: a.getAttribute('data-g') });
    else if (a.hasAttribute('data-letter')) st = merge({ letter: a.getAttribute('data-letter') });
    else if (a.hasAttribute('data-page')) st = merge({ page: parseInt(a.getAttribute('data-page'), 10) || 1 });
    else if (a.hasAttribute('data-ppl-clear') || a.hasAttribute('data-ppl-reset')) { st = { q: '', g: '', letter: '', page: 1 }; if (q) q.value = ''; }
    else return;
    e.preventDefault();
    go(st, { push: true, focus: a.hasAttribute('data-page') || a.hasAttribute('data-ppl-reset') });
    if (a.hasAttribute('data-ppl-reset') && q) q.focus();
  });

  function fromBox() { return merge({ q: q.value.replace(/\s+/g, ' ').trim().slice(0, 80) }); }
  if (q) {
    q.addEventListener('focus', function () { load().catch(function () {}); });
    q.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(function () { go(fromBox()); }, 200); });
    q.addEventListener('keydown', function (e) { if (e.key === 'Escape' && q.value) { q.value = ''; clearTimeout(timer); go(fromBox()); } });
  }
  if (form) form.addEventListener('submit', function (e) { e.preventDefault(); clearTimeout(timer); go(fromBox()); });
  /* The hero's search answers here, in the directory. */
  if (hero) hero.addEventListener('submit', function (e) {
    var hq = hero.querySelector('input[name="q"]');
    if (!q || !hq) return;
    e.preventDefault();
    q.value = hq.value;
    go({ q: hq.value.replace(/\s+/g, ' ').trim().slice(0, 80), g: '', letter: '', page: 1 }, { push: true });
    sec.scrollIntoView({ behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'start' });
    q.focus({ preventScroll: true });
  });
  window.addEventListener('popstate', function () {
    var st = read(location.search);
    if (q) q.value = st.q;
    if (data) render(compute(st)); else go(st);
  });
  /* Fetch the feed once the directory is near the screen, so the first click is instant. */
  if ('IntersectionObserver' in window) {
    var io = new IntersectionObserver(function (es) { if (es.some(function (x) { return x.isIntersecting; })) { io.disconnect(); load().catch(function () {}); } }, { rootMargin: '600px 0px' });
    io.observe(sec);
  }
  store(location.search.replace(/^\?/, ''));
})();

/* "Ask about <name>" on a profile (people/ask.php, ADR 0026). Hidden until this runs:
   without script there is nothing to ask with. */
(function () {
  var box = document.querySelector('[data-ppl-ask]'); if (!box || !window.fetch) return;
  var form = box.querySelector('form'), ta = form.querySelector('textarea'), btn = form.querySelector('button'),
      out = box.querySelector('.ppl-ask-a'), id = parseInt(box.getAttribute('data-ppl-ask'), 10);
  box.hidden = false;
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var q = ta.value.trim(); if (q.length < 3) { ta.focus(); return; }
    btn.disabled = true; out.hidden = false; out.textContent = 'Looking at the profile…';
    fetch('/people/ask.php', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id: id, q: q }) })
      .then(function (r) { return r.json(); })
      .then(function (d) { out.textContent = d.ok ? d.answer : (d.error || 'No answer this time.'); })
      .catch(function () { out.textContent = 'No answer: check your connection.'; })
      .finally(function () { btn.disabled = false; });
  });
})();
