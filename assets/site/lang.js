/* assets/site/lang.js — read Afrovanguard in an African language (P51, ADR 0056).
 *
 * The picker is ours: a globe button in the header and the phone menu ([data-lang-open]) opens a
 * panel with a search box, the languages spoken in Nigeria first, then every other African
 * language, each by its own name. The translating is Google's free website engine, and it is
 * loaded ONLY once a visitor picks a language: nobody who reads in English sends anything to
 * Google. The choice is kept (Google's own `googtrans` cookie, so the next page opens in it),
 * and Google's bar, balloons and highlights are hidden (lang.css).
 *
 * Smart touches:
 *   - a browser set to an African language is offered it once ("Read this site in Kiswahili?");
 *   - right-to-left for Arabic; the page's lang attribute follows the language;
 *   - "Show the original" is one tap, and the panel says the translation is automatic;
 *   - names (the brand, people) are kept: anything with class notranslate is left alone.
 *
 * LANGS is the one list: code (Google's), own name, English name, where it is spoken. Every code
 * here was checked against the engine's own list (tests/sitelanguages.test.php pins the set).
 * Vanilla ES5, no dependencies.
 */
(function () {
  'use strict';
  if (window.AvLang) return;
  var LANGS = [
    ['ha', 'Hausa', 'Hausa', 'Nigeria, Niger, Ghana', 1], ['yo', 'Yorùbá', 'Yoruba', 'Nigeria, Benin', 1], ['ig', 'Asụsụ Igbo', 'Igbo', 'Nigeria', 1],
    ['ff', 'Fulfulde', 'Fulani', 'Nigeria, Sahel, West Africa', 1], ['kr', 'Kanuri', 'Kanuri', 'Nigeria, Niger, Chad', 1], ['tiv', 'Tiv', 'Tiv', 'Nigeria', 1],
    ['aa', 'Qafaraf', 'Afar', 'Ethiopia, Eritrea, Djibouti'], ['af', 'Afrikaans', 'Afrikaans', 'South Africa, Namibia'], ['am', 'አማርኛ', 'Amharic', 'Ethiopia'],
    ['ar', 'العربية', 'Arabic', 'North Africa, Sudan', 0, 'rtl'], ['bm', 'Bamanankan', 'Bambara', 'Mali'], ['bci', 'Baoulé', 'Baoulé', "Côte d'Ivoire"],
    ['ny', 'Chichewa', 'Chichewa', 'Malawi, Zambia'], ['din', 'Thuɔŋjäŋ', 'Dinka', 'South Sudan'], ['dyu', 'Julakan', 'Dyula', "Burkina Faso, Côte d'Ivoire"],
    ['ee', 'Eʋegbe', 'Ewe', 'Ghana, Togo'], ['fon', 'Fɔngbè', 'Fon', 'Benin'], ['gaa', 'Gã', 'Ga', 'Ghana'], ['kg', 'Kikongo', 'Kikongo', 'DR Congo, Congo, Angola'],
    ['rw', 'Ikinyarwanda', 'Kinyarwanda', 'Rwanda'], ['ktu', 'Kituba', 'Kituba', 'DR Congo, Congo'], ['kri', 'Krio', 'Krio', 'Sierra Leone'],
    ['ln', 'Lingála', 'Lingala', 'DR Congo, Congo'], ['lg', 'Luganda', 'Luganda', 'Uganda'], ['luo', 'Dholuo', 'Luo', 'Kenya, Tanzania'],
    ['mg', 'Malagasy', 'Malagasy', 'Madagascar'], ['ndc-ZW', 'Ndau', 'Ndau', 'Zimbabwe, Mozambique'], ['nr', 'isiNdebele', 'Ndebele (South)', 'South Africa'],
    ['nus', 'Thok Naath', 'Nuer', 'South Sudan, Ethiopia'], ['om', 'Afaan Oromoo', 'Oromo', 'Ethiopia, Kenya'], ['sg', 'Sängö', 'Sango', 'Central African Republic'],
    ['nso', 'Sesotho sa Leboa', 'Sepedi', 'South Africa'], ['st', 'Sesotho', 'Sesotho', 'Lesotho, South Africa'], ['sn', 'chiShona', 'Shona', 'Zimbabwe'],
    ['so', 'Soomaali', 'Somali', 'Somalia, Ethiopia, Kenya'], ['sw', 'Kiswahili', 'Swahili', 'Kenya, Tanzania, Uganda, East Africa'], ['ss', 'siSwati', 'Swati', 'Eswatini, South Africa'],
    ['ber-Latn', 'Tamaziɣt', 'Tamazight', 'Morocco, Algeria'], ['ber', 'ⵜⴰⵎⴰⵣⵉⵖⵜ', 'Tamazight (Tifinagh)', 'Morocco, Algeria'], ['ti', 'ትግርኛ', 'Tigrinya', 'Eritrea, Ethiopia'],
    ['lua', 'Tshiluba', 'Tshiluba', 'DR Congo'], ['ts', 'Xitsonga', 'Tsonga', 'South Africa, Mozambique'], ['tn', 'Setswana', 'Tswana', 'Botswana, South Africa'],
    ['tum', 'Chitumbuka', 'Tumbuka', 'Malawi, Zambia'], ['ak', 'Twi', 'Twi (Akan)', 'Ghana'], ['ve', 'Tshivenḓa', 'Venda', 'South Africa, Zimbabwe'],
    ['wo', 'Wolof', 'Wolof', 'Senegal, Gambia'], ['xh', 'isiXhosa', 'Xhosa', 'South Africa'], ['zu', 'isiZulu', 'Zulu', 'South Africa'],
    ['fr', 'Français', 'French', 'West and Central Africa', 2], ['pt', 'Português', 'Portuguese', 'Angola, Mozambique, Cabo Verde', 2]
  ];
  var BY = {}; LANGS.forEach(function (l) { BY[l[0]] = l; });
  var ORIGIN = 'en', ENGINE = 'https://translate.google.com/translate_a/element.js?cb=avLangReady';
  var doc = document, root = doc.documentElement, panel = null, opener = null, engine = null;

  /* ── the choice: Google's own cookie, so its engine and the next page agree ── */
  function cookieDomains() {
    var h = location.hostname, out = [''];
    if (/(^|\.)afrovanguard\.org\.ng$/.test(h)) out.push('; domain=.afrovanguard.org.ng');
    return out;
  }
  function current() {
    var m = doc.cookie.match(/(?:^|;\s*)googtrans=\/[a-z-]+\/([A-Za-z-]+)/);
    return m && BY[m[1]] ? m[1] : ORIGIN;
  }
  function remember(code) {
    cookieDomains().forEach(function (d) {
      doc.cookie = code === ORIGIN ? 'googtrans=; path=/; max-age=0' + d : 'googtrans=/' + ORIGIN + '/' + code + '; path=/; max-age=31536000; samesite=lax' + d;
    });
    try { localStorage.setItem('av.lang', code); } catch (e) {}
  }

  /* ── Google's engine: loaded on the first choice, never before ── */
  function loadEngine() {
    if (engine) return engine;
    engine = new Promise(function (res, rej) {
      var holder = doc.createElement('div'); holder.id = 'av-gt'; holder.className = 'notranslate av-gt'; holder.setAttribute('aria-hidden', 'true');
      doc.body.appendChild(holder);
      window.avLangReady = function () {
        try {
          /* eslint-disable-next-line no-new */
          new window.google.translate.TranslateElement({ pageLanguage: ORIGIN, includedLanguages: LANGS.map(function (l) { return l[0]; }).join(','), autoDisplay: false }, 'av-gt');
          res();
        } catch (e) { rej(e); }
      };
      var s = doc.createElement('script'); s.src = ENGINE; s.async = true;
      s.onerror = function () { engine = null; rej(new Error('engine')); };
      doc.head.appendChild(s);
    });
    return engine;
  }
  /* The engine's own (hidden) list: setting it translates the page in place, without a reload. */
  function drive(code, tries) {
    var sel = doc.querySelector('#av-gt select.goog-te-combo');
    if (!sel || !sel.options.length) { if ((tries || 0) < 40) setTimeout(function () { drive(code, (tries || 0) + 1); }, 150); return; }
    sel.value = code; sel.dispatchEvent(new Event('change'));
  }
  function shape(code) {
    var l = BY[code];
    root.setAttribute('dir', l && l[5] === 'rtl' ? 'rtl' : (root.getAttribute('data-dir-orig') || 'ltr'));
    root.classList.toggle('av-translated', code !== ORIGIN);
    [].forEach.call(doc.querySelectorAll('[data-lang-code]'), function (el) { el.textContent = code === ORIGIN ? 'EN' : code.split('-')[0].toUpperCase(); });
    [].forEach.call(doc.querySelectorAll('[data-lang-open]'), function (b) { b.setAttribute('aria-label', 'Language: ' + (l ? l[2] : 'English') + '. Change language'); if (!b.hasAttribute('aria-expanded')) b.setAttribute('aria-expanded', 'false'); });
  }
  function choose(code) {
    var was = current();
    if (code === was) { close(); return; }
    remember(code);
    if (code === ORIGIN) { location.reload(); return; }   // the engine's own restore is unreliable: a clean page is certain
    shape(code); close();
    say('Translating into ' + BY[code][2] + '…');
    loadEngine().then(function () { drive(code); setTimeout(function () { say(''); }, 2500); }, function () {
      remember(ORIGIN); shape(ORIGIN);
      say('The translator could not be reached. Check the connection and try again.');
    });
  }

  /* ── the panel ── */
  function el(tag, attrs, kids) {
    var n = doc.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) { if (k === 'text') n.textContent = attrs[k]; else n.setAttribute(k, attrs[k]); });
    (kids || []).forEach(function (c) { if (c) n.appendChild(c); });
    return n;
  }
  function item(l, on) {
    var b = el('button', { type: 'button', 'class': 'av-lang-i' + (on ? ' is-on' : ''), 'data-lang': l[0], 'aria-pressed': on ? 'true' : 'false' }, [
      el('span', { 'class': 'av-lang-own notranslate', lang: l[0].split('-')[0], dir: l[5] === 'rtl' ? 'rtl' : 'auto', text: l[1] }),
      el('span', { 'class': 'av-lang-en', text: l[2] === l[1] ? l[3] : l[2] + ' · ' + l[3] })
    ]);
    b.setAttribute('data-find', (l[1] + ' ' + l[2] + ' ' + l[3] + ' ' + l[0]).toLowerCase());
    return b;
  }
  function group(title, list, cur) {
    if (!list.length) return null;
    return el('div', { 'class': 'av-lang-g', role: 'group', 'aria-label': title }, [el('p', { 'class': 'av-lang-gh', text: title })].concat(list.map(function (l) { return item(l, l[0] === cur); })));
  }
  function build() {
    var cur = current();
    var byName = function (a, b) { return a[2].localeCompare(b[2]); };
    var list = el('div', { 'class': 'av-lang-list', id: 'av-lang-list' }, [
      group('Original', [['en', 'English', 'English', 'The site as written']], cur),
      group('Spoken in Nigeria', LANGS.filter(function (l) { return l[4] === 1; }), cur),
      group('Across Africa', LANGS.filter(function (l) { return !l[4]; }).sort(byName), cur),
      group('Also used across Africa', LANGS.filter(function (l) { return l[4] === 2; }), cur)
    ]);
    var find = el('input', { type: 'search', 'class': 'av-lang-find', placeholder: 'Find a language or country', 'aria-label': 'Find a language or country', 'aria-controls': 'av-lang-list', autocomplete: 'off' });
    var none = el('p', { 'class': 'av-lang-none', hidden: '', text: 'No language by that name. Try its English name or a country.' });
    var p = el('div', { 'class': 'av-lang notranslate', id: 'av-lang', role: 'dialog', 'aria-modal': 'false', 'aria-labelledby': 'av-lang-h', hidden: '' }, [
      el('div', { 'class': 'av-lang-top' }, [el('h2', { id: 'av-lang-h', 'class': 'av-lang-h', text: 'Read in your language' }),
        el('button', { type: 'button', 'class': 'av-lang-x', 'data-lang-close': '', 'aria-label': 'Close' }, [el('span', { 'aria-hidden': 'true', text: '×' })])]),
      find, list, none,
      el('p', { 'class': 'av-lang-note', text: 'Translations are made automatically by Google Translate when you choose a language, and may contain mistakes. Names are kept as written.' })
    ]);
    find.addEventListener('input', function () {
      var q = find.value.trim().toLowerCase(), any = false;
      [].forEach.call(list.querySelectorAll('.av-lang-i'), function (b) { var hit = !q || (b.getAttribute('data-find') || b.textContent.toLowerCase()).indexOf(q) !== -1; b.hidden = !hit; any = any || hit; });
      [].forEach.call(list.querySelectorAll('.av-lang-g'), function (g) { g.hidden = !g.querySelector('.av-lang-i:not([hidden])'); });
      none.hidden = any;
    });
    find.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { var first = list.querySelector('.av-lang-i:not([hidden])'); if (first) { e.preventDefault(); choose(first.getAttribute('data-lang')); } }
      if (e.key === 'ArrowDown') { var f = list.querySelector('.av-lang-i:not([hidden])'); if (f) { e.preventDefault(); f.focus(); } }
    });
    list.addEventListener('keydown', function (e) {
      if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
      var all = [].slice.call(list.querySelectorAll('.av-lang-i:not([hidden])')), i = all.indexOf(doc.activeElement);
      if (i === -1) return;
      e.preventDefault();
      if (e.key === 'ArrowUp' && i === 0) { find.focus(); return; }
      (all[i + (e.key === 'ArrowDown' ? 1 : -1)] || all[i]).focus();
    });
    p.addEventListener('click', function (e) {
      var b = e.target.closest ? e.target.closest('[data-lang]') : null;
      if (b) choose(b.getAttribute('data-lang'));
      else if (e.target.closest && e.target.closest('[data-lang-close]')) close();
    });
    doc.body.appendChild(p);
    return p;
  }
  function open(btn) {
    if (panel) panel.remove();
    panel = build(); opener = btn || null;
    panel.hidden = false;
    [].forEach.call(doc.querySelectorAll('[data-lang-open]'), function (b) { b.setAttribute('aria-expanded', 'true'); b.setAttribute('aria-controls', 'av-lang'); });   // named only once the panel exists
    var on = panel.querySelector('.av-lang-i.is-on');
    if (on && on.scrollIntoView) on.scrollIntoView({ block: 'center' });
    var f = panel.querySelector('.av-lang-find');
    if (f && !(window.matchMedia && matchMedia('(pointer: coarse)').matches)) f.focus({ preventScroll: true }); else panel.querySelector('.av-lang-x').focus({ preventScroll: true });
  }
  function close() {
    if (!panel || panel.hidden) return;
    panel.hidden = true;
    [].forEach.call(doc.querySelectorAll('[data-lang-open]'), function (b) { b.setAttribute('aria-expanded', 'false'); });
    if (opener && doc.body.contains(opener) && opener.offsetParent !== null) opener.focus({ preventScroll: true });
  }

  /* A short spoken and shown line (polite), for "Translating…" and failures. */
  var live = null;
  function say(t) {
    if (!live) { live = el('p', { 'class': 'av-lang-say notranslate', role: 'status', 'aria-live': 'polite' }); doc.body.appendChild(live); }
    live.textContent = t; live.hidden = !t;
  }

  /* Offered once: the browser is set to an African language we read in. */
  function suggest(waited) {
    /* One prompt at a time: while the cookie banner or Chioma's greeting is up, wait (up to two minutes). */
    if (doc.querySelector('.av-cc:not([hidden]), .chioma-greet.show')) { if ((waited || 0) < 120) setTimeout(function () { suggest((waited || 0) + 1); }, 1000); return; }
    try { if (localStorage.getItem('av.lang.asked') || localStorage.getItem('av.lang')) return; } catch (e) { return; }
    if (current() !== ORIGIN) return;
    var want = null;
    (navigator.languages || [navigator.language || '']).some(function (t) {
      var c = String(t || '').toLowerCase(), base = c.split('-')[0];
      if (base === 'en') return true;                    // English comes first for them: nothing to offer
      var hit = BY[c] || BY[base];
      if (hit && hit[4] !== 2) { want = hit; return true; }
      return false;
    });
    if (!want) return;
    var bar = el('div', { 'class': 'av-lang-ask notranslate', role: 'region', 'aria-label': 'Language suggestion' }, [
      el('p', {}, [el('span', { lang: want[0].split('-')[0], text: want[1] }), doc.createTextNode('? Read Afrovanguard in ' + want[2] + '.')]),
      el('button', { type: 'button', 'class': 'av-lang-ask-y', text: 'Translate' }),
      el('button', { type: 'button', 'class': 'av-lang-ask-n', text: 'No thanks' })
    ]);
    var done = function () { try { localStorage.setItem('av.lang.asked', '1'); } catch (e) {} bar.remove(); };
    bar.querySelector('.av-lang-ask-y').addEventListener('click', function () { done(); choose(want[0]); });
    bar.querySelector('.av-lang-ask-n').addEventListener('click', done);
    doc.body.appendChild(bar);
  }

  function boot() {
    if (!root.hasAttribute('data-dir-orig')) root.setAttribute('data-dir-orig', root.getAttribute('dir') || 'ltr');
    var cur = current();
    shape(cur);
    /* A language chosen on an earlier page: carry it on (the engine reads its cookie). */
    if (cur !== ORIGIN) loadEngine().catch(function () { remember(ORIGIN); shape(ORIGIN); });
    doc.addEventListener('click', function (e) {
      var b = e.target.closest ? e.target.closest('[data-lang-open]') : null;
      if (b) { e.preventDefault(); if (panel && !panel.hidden) close(); else open(b); return; }
      if (panel && !panel.hidden && !panel.contains(e.target)) close();
    });
    doc.addEventListener('keydown', function (e) { if (e.key === 'Escape' && panel && !panel.hidden) { e.stopPropagation(); close(); } }, true);
    setTimeout(suggest, 1200);
  }
  window.AvLang = { langs: LANGS, current: current, choose: choose, open: open };
  if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', boot); else boot();
})();
