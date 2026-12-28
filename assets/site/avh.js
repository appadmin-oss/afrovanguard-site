/**
 * Home (/index.html) behaviour. Vanilla ES2019, no dependencies.
 * Each feature is an isolated init; a missing element skips that feature instead of breaking the page.
 */
/* Browser proof (lib/BotShield.php, ADR 0041): /shield.php sets the av_pass cookie that every
   public form is checked for. Fetched once a week, after the page is idle; the cookie itself
   is HttpOnly, so the date of the last fetch is kept here. */
(() => {
  try {
    const k = 'av.pass', last = +(localStorage.getItem(k) || 0);
    if (!window.fetch || Date.now() - last < 7 * 864e5) return;
    const go = () => fetch('/shield.php', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(r => { if (r.ok) localStorage.setItem(k, String(Date.now())); }).catch(() => {});
    (window.requestIdleCallback || ((f) => setTimeout(f, 1500)))(go);
  } catch (e) { /* storage off: avshield.js still fetches on form pages */ }
})();

(() => {
  'use strict';
  const root = document.body;
  if (!root || !root.classList.contains('avh')) return;

  const $ = (s, el = root) => el.querySelector(s);
  const $$ = (s, el = root) => Array.from(el.querySelectorAll(s));
  /* Less motion: the device's "reduce motion", or the Accessibility panel's
     "stop animation and moving content" (html.a11y-still, assets/site/a11y.js,
     which says when it changes with an av:a11y event). Shaped like a
     MediaQueryList so every feature below reads it the same way. */
  const reduceMq = (() => {
    const mq = matchMedia('(prefers-reduced-motion: reduce)'), fns = [];
    const still = () => document.documentElement.classList.contains('a11y-still');
    const fire = () => { const e = { matches: mq.matches || still() }; fns.forEach(f => f(e)); };
    if (mq.addEventListener) mq.addEventListener('change', fire); else mq.addListener(fire);
    document.addEventListener('av:a11y', fire);
    return { get matches() { return mq.matches || still(); }, addEventListener: (t, f) => fns.push(f), addListener: f => fns.push(f) };
  })();
  const deskMq = matchMedia('(min-width: 1180px)');
  const onMq = (mq, fn) => (mq.addEventListener ? mq.addEventListener('change', fn) : mq.addListener(fn));
  const layers = []; // Esc closes the top-most layer only: [{close}]
  const pushLayer = l => { if (!layers.includes(l)) layers.push(l); };
  const dropLayer = l => { const i = layers.indexOf(l); if (i > -1) layers.splice(i, 1); };
  const run = (name, fn) => { try { fn(); } catch (err) { console.error('[avh] ' + name, err); } };
  // A disclosure that opens moves focus to the first link in what it opened, so a
  // keyboard or screen-reader user lands in the panel rather than having to find it.
  const focusFirst = panel => { const t = panel && panel.querySelector('a[href],button:not([disabled]),input'); if (t) t.focus(); };
  const panelOf = b => document.getElementById(b.getAttribute('aria-controls'));

  run('nav', () => {
    const nav = $('[data-avh-nav]'); if (!nav) return;
    let ticking = false;
    const paint = () => { nav.classList.toggle('is-scrolled', scrollY > 8); ticking = false; };
    addEventListener('scroll', () => { if (!ticking) { ticking = true; requestAnimationFrame(paint); } }, { passive: true });
    paint();

    /* Fit: the wide row shows only when every label fits on one line. A translation or a larger
       text size can make it longer than the screen, so measure the real row: tighten the spacing
       first, and if it still overflows, use the menu button instead. */
    const inner = nav.querySelector('.avh-nav-in'), wide = nav.querySelector('.avh-wide');
    if (inner && wide) {
      const brand = nav.querySelector('.avh-brand');
      const over = () => inner.scrollWidth > inner.clientWidth + 1 || (brand && brand.getBoundingClientRect().right + 8 > wide.getBoundingClientRect().left) || wide.getBoundingClientRect().right > inner.getBoundingClientRect().right + 1;
      let queued = false;
      const fit = () => {
        queued = false;
        nav.classList.toggle('avh-snug', false);
        nav.classList.toggle('avh-tight', false);
        if (!deskMq.matches || getComputedStyle(wide).display === 'none') return;
        if (!over()) return;
        nav.classList.add('avh-snug');
        if (over()) nav.classList.add('avh-tight');
      };
      const later = () => { if (!queued) { queued = true; requestAnimationFrame(fit); } };
      fit();
      onMq(deskMq, later);
      addEventListener('resize', later, { passive: true });
      if (document.fonts && document.fonts.ready) document.fonts.ready.then(later);
      document.addEventListener('av:a11y', later);
      /* The translator rewrites the labels in place; the page's lang attribute follows it. */
      if (window.MutationObserver) {
        new MutationObserver(later).observe(wide, { subtree: true, childList: true, characterData: true });
        new MutationObserver(later).observe(document.documentElement, { attributes: true, attributeFilter: ['lang', 'class'] });
      }
    }

    const btns = $$('[data-avh-menu]'), panels = $$('[data-avh-panel]');
    let open = null;
    const layer = { close: () => { const b = btns.find(x => x.dataset.avhMenu === open); set(null); b && b.focus(); } };
    const set = k => {
      open = k;
      btns.forEach(b => b.setAttribute('aria-expanded', String(b.dataset.avhMenu === k)));
      panels.forEach(p => { p.hidden = p.dataset.avhPanel !== k; });
      k ? pushLayer(layer) : dropLayer(layer);
    };
    // A mouse reaches a button before it clicks it, so hover has already opened
    // the panel when the click lands, and a plain toggle shut it again under the
    // pointer: clicking a menu left it closed. A click within moments of a
    // hover-open keeps the panel; a later click, or a key press, still toggles.
    let hoverAt = 0;
    btns.forEach(b => {
      b.addEventListener('mouseenter', () => { if (deskMq.matches && open !== b.dataset.avhMenu) { set(b.dataset.avhMenu); hoverAt = Date.now(); } });
      b.addEventListener('click', () => {
        const k = b.dataset.avhMenu;
        if (open === k && Date.now() - hoverAt < 600) { focusFirst(panelOf(b)); return; }
        set(open === k ? null : k);
        if (open === k) focusFirst(panelOf(b));
      });
    });
    // A click anywhere outside the nav closes an open menu (Esc does too: the layers below).
    document.addEventListener('click', e => { if (open && !nav.contains(e.target)) set(null); });

    // Where you are, said in words and not only in colour. PHP pages are marked on the
    // server (av_site_nav) and static pages at build time (tools/build-avh-chrome.php);
    // this catches any page that was neither.
    const here = location.pathname.replace(/index\.html$/, '');
    $$('a[href]', nav).concat($$('a[href]', $('[data-avh-drawer]') || nav)).forEach(a => {
      const h = a.getAttribute('href');
      if (!h || h.includes('#') || h.includes('?') || /^[a-z]+:/i.test(h)) return;
      if (h.replace(/index\.html$/, '') === here && !a.hasAttribute('aria-current')) a.setAttribute('aria-current', 'page');
    });
    $$('[data-avh-close]').forEach(a => a.addEventListener('mouseenter', () => open && set(null)));
    nav.addEventListener('mouseleave', () => { if (open && deskMq.matches) set(null); });
    nav.addEventListener('focusout', e => { if (open && !nav.contains(e.relatedTarget)) set(null); });
    onMq(deskMq, () => set(null));
  });

  run('member', () => {
    // Same endpoints as assets/site/nav.js: GET /academy/api.php?action=me → {ok, user:{name,email}}; POST ?action=logout.
    // html.av-si (the av_si cookie hint, read before first paint) shows "My portal" until this call confirms
    // the member; body.is-member then swaps in the account button. A confirmed "no user" drops the hint.
    const next = encodeURIComponent(location.pathname + location.search);
    if (!/^\/login(\/|$)/.test(location.pathname)) $$('[data-avh-login]').forEach(a => a.setAttribute('href', '/login?next=' + next));
    const btn = $('[data-avh-acct-btn]'), menu = $('[data-avh-acct-menu]'), wrap = $('[data-avh-acct]');
    if (btn && menu && wrap) {
      const layer = { close: () => { set(false); btn.focus(); } };
      const set = on => { menu.hidden = !on; btn.setAttribute('aria-expanded', String(on)); on ? pushLayer(layer) : dropLayer(layer); };
      btn.addEventListener('click', () => { set(menu.hidden); if (!menu.hidden) focusFirst(menu); });
      document.addEventListener('click', e => { if (!menu.hidden && !wrap.contains(e.target)) set(false); });
      wrap.addEventListener('focusout', e => { if (!menu.hidden && e.relatedTarget && !wrap.contains(e.relatedTarget)) set(false); });
      onMq(deskMq, () => set(false));
    }
    document.addEventListener('click', e => {
      const out = e.target.closest('[data-avh-logout]'); if (!out) return;
      e.preventDefault(); out.disabled = true;
      fetch('/academy/api.php?action=logout', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: '{}' })
        .catch(() => {}).then(() => location.reload());
    });
    const apply = u => {
      const name = String(u.name || '').trim() || 'Member', first = name.split(/\s+/)[0], initial = name.charAt(0).toUpperCase();
      /* Their photo when they have one (card or team profile, lib/CardPhoto.php headerPhoto); the initial if it fails to load. */
      const photo = /^(https:\/\/res\.cloudinary\.com\/|\/uploads\/|\/assets\/img\/people\/)/.test(String(u.photo || '')) ? String(u.photo) : '';
      $$('[data-avh-me-initial]').forEach(n => {
        n.textContent = initial;
        if (!photo) return;
        const img = document.createElement('img');
        img.alt = ''; img.decoding = 'async'; img.src = photo;
        img.addEventListener('error', () => { n.classList.remove('avh-av--photo'); n.textContent = initial; });
        n.textContent = ''; n.appendChild(img); n.classList.add('avh-av--photo');
      });
      $$('[data-avh-me-name]').forEach(n => { n.textContent = name; });
      $$('[data-avh-me-first]').forEach(n => { n.textContent = first; });
      $$('[data-avh-me-email]').forEach(n => { n.textContent = u.email || ''; n.hidden = !u.email; });
      /* The button's name is its visible first name plus a hidden ", your account" (WCAG 2.5.3). */
      root.classList.add('is-member');
    };
    fetch('/academy/api.php?action=me', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(r => (r.ok ? r.json() : null))
      .then(d => {
        if (d && d.ok && d.user) apply(d.user);
        // Someone already on a course team goes to the teach console: "Teaching", not the recruitment pitch.
        if (d && d.ok && d.teaches) $$('a[href="/academy/teach/"]').forEach(a => { if (a.textContent.trim() === 'Teach with us') a.textContent = 'Teaching'; });
        else if (d) document.documentElement.classList.remove('av-si');
      })
      .catch(() => {});
  });

  run('drawer', () => {
    const drawer = $('[data-avh-drawer]'), backdrop = $('[data-avh-backdrop]'), burger = $('[data-avh-burger]');
    if (!drawer || !backdrop || !burger) return;
    const focusables = () => $$('a[href],button:not([disabled])', drawer).filter(el => el.offsetParent !== null);
    const layer = { close: () => close(true) };
    const setBurger = on => {
      burger.classList.toggle('is-open', on);
      burger.setAttribute('aria-expanded', String(on));
      burger.setAttribute('aria-label', on ? 'Close menu' : 'Open menu');
    };
    const open = () => {
      drawer.hidden = backdrop.hidden = false; setBurger(true);
      document.documentElement.style.overflow = 'hidden';
      document.documentElement.classList.add('avh-drawer-on');   // hides the floating buttons that sat on Donate
      pushLayer(layer);
      (focusables()[0] || drawer).focus();
    };
    const close = (returnFocus = true) => {
      if (drawer.hidden) return;
      drawer.hidden = backdrop.hidden = true; setBurger(false);
      document.documentElement.style.overflow = '';
      document.documentElement.classList.remove('avh-drawer-on');
      // Next time it opens on the five sections, not inside the last one.
      $$('[data-avh-acc]', drawer).forEach(o => { o.setAttribute('aria-expanded', 'false'); const p = panelOf(o); if (p) p.hidden = true; });
      dropLayer(layer);
      if (returnFocus) burger.focus();
    };
    burger.addEventListener('click', () => (drawer.hidden ? open() : close()));
    $('[data-avh-drawer-close]', drawer)?.addEventListener('click', () => close());
    // Search from the drawer: close it first, so the search palette is not under it.
    $('[data-search-open]', drawer)?.addEventListener('click', () => close(false), true);
    // Ask Chioma from the drawer: close it first, or the drawer would hide the panel it opens.
    $('[data-chioma-open]', drawer)?.addEventListener('click', () => close(false), true);
    // The language picker from the drawer: close it first, so the panel is not under it.
    $('[data-lang-open]', drawer)?.addEventListener('click', () => close(false), true);
    backdrop.addEventListener('click', () => close());
    drawer.addEventListener('keydown', e => {
      if (e.key !== 'Tab') return;
      const f = focusables(); if (!f.length) return;
      const first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    });
    const accs = $$('[data-avh-acc]', drawer);
    accs.forEach(b => b.addEventListener('click', () => {
      const willOpen = b.getAttribute('aria-expanded') !== 'true';
      accs.forEach(o => { o.setAttribute('aria-expanded', 'false'); const p = panelOf(o); if (p) p.hidden = true; });
      if (willOpen) { b.setAttribute('aria-expanded', 'true'); const p = panelOf(b); if (p) p.hidden = false; }
      // A section opens as its own screen (avh.css): start it at the top.
      const body = b.closest('.avh-drawer-body'); if (body) body.scrollTop = 0;
    }));
    onMq(deskMq, () => close(false));
  });

  /* The highlights ticker (WCAG 2.2.2): a Pause/Play button, remembered in
     av.ticker. With less motion asked for, the strip is already still (CSS)
     and the button is not needed. */
  run('ticker', () => {
    const tk = $('[data-avh-ticker]'); if (!tk) return;
    const btn = $('[data-avh-tick-toggle]', tk); if (!btn) return;
    const label = $('[data-avh-tick-label]', btn), icon = $('[data-avh-tick-icon]', btn);
    const PAUSE = 'M4 3h3v10H4zM9 3h3v10H9z', PLAY = 'M4.5 2.5v11l9-5.5z';
    const set = paused => {
      tk.classList.toggle('is-paused', paused);
      label.textContent = paused ? 'Play' : 'Pause';
      icon.setAttribute('d', paused ? PLAY : PAUSE);
    };
    let stored = ''; try { stored = localStorage.getItem('av.ticker') || ''; } catch (e) {}
    set(stored === 'paused');
    const sync = () => { btn.hidden = reduceMq.matches; };
    sync(); onMq(reduceMq, sync);
    btn.addEventListener('click', () => {
      const paused = !tk.classList.contains('is-paused');
      set(paused);
      try { localStorage.setItem('av.ticker', paused ? 'paused' : 'playing'); } catch (e) {}
    });
  });

  run('hero', () => {
    const hero = $('[data-avh-hero]'); if (!hero) return;
    /* A seasonal slide (the anniversary) shows only between its dates, by the
       calendar in Lagos (lib/SiteHome.php::SEASONS). Out of season, it and its
       dot leave before anything below reads the slides, and the next slide
       becomes the first. Without the script, every slide stays. */
    (() => {
      let today = '';
      try { today = new Date().toLocaleDateString('en-CA', { timeZone: 'Africa/Lagos' }).slice(5); } catch (e) { return; }
      if (!/^\d{2}-\d{2}$/.test(today)) return;
      const all = $$('.avh-hero-img', hero), dotEls = $$('[data-avh-dot]', hero);
      const off = all.map(s => { const f = s.dataset.seasonFrom, t = s.dataset.seasonTo;
        if (!f || !t) return false;
        return f <= t ? (today < f || today > t) : (today < f && today > t); });
      if (!off.some(Boolean) || off.every(Boolean)) return;   // never empty the hero
      const wasOn = all.findIndex(s => s.classList.contains('is-on'));
      all.forEach((s, k) => { if (off[k]) { s.remove(); if (dotEls[k]) dotEls[k].remove(); } });
      const left = $$('.avh-hero-img', hero), dl = $$('[data-avh-dot]', hero);
      dl.forEach((d, k) => { d.dataset.avhDot = String(k); d.setAttribute('aria-label', 'Story ' + (k + 1) + ' of ' + dl.length); d.toggleAttribute('aria-current', k === 0); if (k === 0) d.setAttribute('aria-current', 'true'); });
      if (off[wasOn] && left[0]) {
        left[0].classList.add('is-on'); left[0].loading = 'eager'; left[0].setAttribute('fetchpriority', 'high');
        const d = left[0].dataset, a = $('[data-avh-hero-link]', hero);
        if (a) { a.href = d.href; $('[data-avh-hero-eyebrow]', hero).textContent = d.eyebrow; $('[data-avh-hero-title]', hero).textContent = d.title; $('[data-avh-hero-sub]', hero).textContent = d.sub; }
      }
    })();
    const slides = $$('.avh-hero-img', hero);
    const link = $('[data-avh-hero-link]', hero), eb = $('[data-avh-hero-eyebrow]', hero);
    const title = $('[data-avh-hero-title]', hero), sub = $('[data-avh-hero-sub]', hero);
    const nextBtn = $('[data-avh-next]', hero), playBtn = $('[data-avh-play]', hero), vid = $('video', hero);
    const videoMode = hero.dataset.mode === 'video' && !!hero.dataset.video && !!vid;
    let i = 0, playing = !reduceMq.matches, hold = false, timer = 0;
    const dotsWrap = $('[data-avh-dots]', hero), dots = $$('[data-avh-dot]', hero), copy = link;
    const syncDots = () => {
      dots.forEach((d, k) => { d.toggleAttribute('aria-current', k === i); if (k === i) d.setAttribute('aria-current', 'true'); d.classList.toggle('is-done', k < i); });
      const cur = dots[i]?.querySelector('span'); if (cur) { cur.style.animation = 'none'; void cur.offsetWidth; cur.style.animation = ''; }
      dotsWrap?.classList.toggle('is-paused', !playing || hold);
    };

    const render = d => { link.href = d.href; eb.textContent = d.eyebrow; title.textContent = d.title; sub.textContent = d.sub; };
    const show = (n, manual) => {
      if (!slides.length) return;
      i = (n + slides.length) % slides.length;
      slides.forEach((s, k) => s.classList.toggle('is-on', k === i));
      link.setAttribute('aria-live', manual || !playing ? 'polite' : 'off'); // no announcements while auto-rotating
      render(slides[i].dataset);
      syncDots();
      if (!reduceMq.matches) { copy.classList.remove('avh-hero-copy-anim'); void copy.offsetWidth; copy.classList.add('avh-hero-copy-anim'); }
      const nx = slides[(i + 1) % slides.length]; if (nx && nx.loading === 'lazy') nx.loading = 'eager';
    };
    const syncPlayBtn = () => {
      if (!playBtn) return;
      playBtn.setAttribute('aria-label', videoMode ? (playing ? 'Pause video' : 'Play video') : (playing ? 'Pause slideshow' : 'Play slideshow'));
      playBtn.textContent = playing ? '❚❚' : '▶';
    };
    const tick = () => { if (playing && !hold && !document.hidden) show(i + 1); };
    hero.addEventListener('mouseleave', () => { if (!videoMode) { schedule(); syncDots(); } });
    const every = Math.max(3, Math.min(20, Number(hero.dataset.interval) || 6)) * 1000;   // seconds, set in the Studio
    const schedule = () => { clearInterval(timer); if (!videoMode) timer = setInterval(tick, every); };

    if (videoMode) {
      slides.forEach(s => s.remove());
      vid.poster = hero.dataset.poster || ''; vid.src = hero.dataset.video; vid.hidden = false;
      if (playing) vid.play().catch(() => { playing = false; syncPlayBtn(); });
      render({ href: hero.dataset.videoHref || '/about.html', eyebrow: hero.dataset.videoEyebrow || '', title: hero.dataset.videoTitle || '', sub: hero.dataset.videoSub || '' });
      if (nextBtn) nextBtn.hidden = true;
      if (dotsWrap) dotsWrap.hidden = true;
    } else {
      nextBtn?.addEventListener('click', () => { show(i + 1, true); schedule(); });
      dots.forEach((d, k) => d.addEventListener('click', () => { show(k, true); schedule(); }));
      syncDots();
      // WCAG 2.2.2: pause while the user hovers or focuses inside the hero
      const setHold = v => { hold = v; dotsWrap?.classList.toggle('is-paused', !playing || hold); };
      hero.addEventListener('mouseenter', () => setHold(true));
      hero.addEventListener('mouseleave', () => setHold(false));
      hero.addEventListener('focusin', () => setHold(true));
      hero.addEventListener('focusout', e => { if (!hero.contains(e.relatedTarget)) setHold(false); });
      schedule();
    }
    playBtn?.addEventListener('click', () => {
      playing = !playing; syncPlayBtn(); dotsWrap?.classList.toggle('is-paused', !playing || hold);
      link.setAttribute('aria-live', playing ? 'off' : 'polite');
      if (videoMode) playing ? vid.play().catch(() => {}) : vid.pause();
    });
    document.addEventListener('visibilitychange', () => { if (videoMode && playing) document.hidden ? vid.pause() : vid.play().catch(() => {}); });
    onMq(reduceMq, e => { if (e.matches && playing) playBtn?.click(); });
    syncPlayBtn();
  });

  /* "Watch our story" opens the video in a modal <dialog> (showModal: the page behind goes inert,
     focus stays inside, Esc closes, focus returns to the button). The player is made only when it
     opens and taken away when it closes, so nothing plays or loads in the background. */
  run('story', () => {
    const band = $('[data-avh-story-src]'), story = $('[data-avh-story]'), btn = $('[data-avh-story-play]');
    if (!band || !story || !btn) return;
    const TITLE = 'Our story — Afrovanguard';
    const player = () => {
      const src = (band.dataset.avhStorySrc || '').trim(); if (!src) return null;
      const yt = src.match(/(?:youtu\.be\/|v=|embed\/|shorts\/)([\w-]{11})/), vm = src.match(/vimeo\.com\/(\d+)/);
      const embed = yt ? 'https://www.youtube-nocookie.com/embed/' + yt[1] + '?autoplay=1&rel=0&modestbranding=1&playsinline=1'
        : vm ? 'https://player.vimeo.com/video/' + vm[1] + '?autoplay=1' : '';
      let el;
      if (embed) {
        el = document.createElement('iframe');
        Object.assign(el, { src: embed, title: TITLE, allowFullscreen: true });
        el.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
        el.referrerPolicy = 'strict-origin-when-cross-origin';
      } else {
        if (!/^(\/|https:\/\/)/.test(src)) return null; // same-origin path or https only
        el = document.createElement('video');
        Object.assign(el, { src, poster: '/Images/summer1.png', controls: true, autoplay: true, playsInline: true });
        el.setAttribute('aria-label', TITLE);
      }
      return { el, watch: yt ? 'https://www.youtube.com/watch?v=' + yt[1] : vm ? 'https://vimeo.com/' + vm[1] : src };
    };
    const inPlace = () => { const p = player(); if (!p) return; p.el.tabIndex = -1; story.replaceChildren(p.el); p.el.focus(); };

    const dlg = document.createElement('dialog');
    if (typeof dlg.showModal !== 'function') { btn.addEventListener('click', inPlace, { once: true }); return; }   // very old browsers: play in place, as before
    dlg.className = 'avh-vdlg';
    dlg.setAttribute('aria-labelledby', 'avh-vdlg-t');
    dlg.innerHTML = '<div class="avh-vdlg-bar"><p class="avh-vdlg-t" id="avh-vdlg-t"></p>'
      + '<button type="button" class="avh-vdlg-x" autofocus aria-label="Close the video"><span aria-hidden="true">×</span></button></div>'
      + '<div class="avh-vdlg-frame"></div><p class="avh-vdlg-alt"><a target="_blank" rel="noopener">Watch it on its own site</a></p>';
    $('.avh-vdlg-t', dlg).textContent = (story.querySelector('.avh-story-txt b') || {}).textContent || 'Our story';
    document.body.appendChild(dlg);
    const frame = $('.avh-vdlg-frame', dlg), alt = $('.avh-vdlg-alt a', dlg);
    btn.setAttribute('aria-haspopup', 'dialog');
    btn.addEventListener('click', () => {
      const p = player(); if (!p) return;
      frame.replaceChildren(p.el);
      alt.href = p.watch; alt.textContent = /youtube/.test(p.watch) ? 'Watch it on YouTube' : /vimeo/.test(p.watch) ? 'Watch it on Vimeo' : 'Open the video file';
      dlg.showModal();
    });
    $('.avh-vdlg-x', dlg).addEventListener('click', () => dlg.close());
    dlg.addEventListener('click', e => {   // a click on the backdrop (outside the box) closes it
      if (e.target !== dlg) return;
      const r = dlg.getBoundingClientRect();
      if (e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom) dlg.close();
    });
    dlg.addEventListener('close', () => { const v = frame.querySelector('video'); if (v) v.pause(); frame.replaceChildren(); });   // stop it, and unload it
  });

  run('quote', () => {
    const box = $('[data-avh-quote]'); if (!box) return;
    // Rotation list — the only one: /quote-card.php reads this array (lib/QuoteOfWeek.php). Keep the [text, who, where] shape.
    const QUOTES = [
      ['The trouble with Nigeria is simply and squarely a failure of leadership.', 'Chinua Achebe', 'The Trouble with Nigeria, 1983'],
      ['It always seems impossible until it’s done.', 'Nelson Mandela', 'Statesman, South Africa'],
      ['It’s the little things citizens do. That’s what will make the difference.', 'Wangari Maathai', 'Nobel Peace laureate, Kenya'],
      ['We face neither East nor West; we face forward.', 'Kwame Nkrumah', 'First president of Ghana'],
      ['Come as you are. But don’t stay as you are.', 'Afrovanguard', 'From our member pledge']
    ];
    const SITE = 'https://afrovanguard.org.ng';

    const now = new Date();
    const isoWeek = d => {
      const t = new Date(Date.UTC(d.getFullYear(), d.getMonth(), d.getDate()));
      t.setUTCDate(t.getUTCDate() + 4 - (t.getUTCDay() || 7));
      return Math.ceil(((t - Date.UTC(t.getUTCFullYear(), 0, 1)) / 864e5 + 1) / 7);
    };
    const wk = isoWeek(now);
    const mon = new Date(now); mon.setDate(now.getDate() - ((now.getDay() + 6) % 7));
    const sun = new Date(mon); sun.setDate(mon.getDate() + 6);
    const fmt = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short' });
    const [text, who, where] = QUOTES[wk % QUOTES.length];
    const week = 'Week ' + wk + ' · ' + fmt.format(mon) + ' – ' + fmt.format(sun);
    const url = SITE + '/quote/week-' + wk, line = '“' + text + '” — ' + who;
    const E = encodeURIComponent;
    const Q = k => $('[data-avh-q="' + k + '"]', box);
    const setText = (k, v) => { const el = Q(k); if (el) el.textContent = v; };
    const setHref = (k, v) => { const el = Q(k); if (el) el.href = v; };

    setText('text', text); setText('who', who); setText('where', where); setText('week', week);
    setText('ini', who.split(/\s+/).map(w => w[0]).join('').slice(0, 2));
    setHref('wa', 'https://wa.me/?text=' + E(line + ' ' + url));
    setHref('x', 'https://x.com/intent/post?text=' + E(line) + '&url=' + E(url));
    setHref('li', 'https://www.linkedin.com/sharing/share-offsite/?url=' + E(url));

    const share = $('[data-avh-share]', box), btn = $('[data-avh-share-btn]', box), menu = $('#avh-share-menu', box);
    if (!share || !btn || !menu) return;
    const items = () => $$('[role="menuitem"]', menu);
    const layer = { close: () => { set(false); btn.focus(); } };
    const set = open => {
      menu.hidden = !open; btn.setAttribute('aria-expanded', String(open));
      open ? pushLayer(layer) : dropLayer(layer);
    };
    btn.addEventListener('click', () => set(menu.hidden));
    btn.addEventListener('keydown', e => { if (e.key === 'ArrowDown') { e.preventDefault(); set(true); items()[0]?.focus(); } });
    menu.addEventListener('keydown', e => {
      const list = items(), at = list.indexOf(document.activeElement);
      if (e.key === 'ArrowDown') { e.preventDefault(); list[(at + 1) % list.length].focus(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); list[(at - 1 + list.length) % list.length].focus(); }
      else if (e.key === 'Tab') set(false);
    });
    share.addEventListener('mouseleave', () => { if (!menu.hidden && !share.contains(document.activeElement)) set(false); });
    document.addEventListener('click', e => { if (!menu.hidden && !share.contains(e.target)) set(false); });

    const copyBtn = Q('copy');
    const copy = async str => {
      if (navigator.clipboard && window.isSecureContext) return navigator.clipboard.writeText(str);
      const ta = Object.assign(document.createElement('textarea'), { value: str, readOnly: true });
      ta.style.cssText = 'position:fixed;opacity:0;pointer-events:none';
      document.body.appendChild(ta); ta.select();
      try { document.execCommand('copy'); } finally { ta.remove(); }
    };
    let reset = 0;
    copyBtn?.addEventListener('click', () => {
      copy(url).catch(() => {}).finally(() => {
        copyBtn.textContent = 'Link copied';
        clearTimeout(reset); reset = setTimeout(() => { copyBtn.textContent = 'Copy link'; }, 2000);
      });
    });
  });

  run('subscribe', () => {
    // Endpoint + payload match repo assets/site/chrome.js (.diary-subscribe). Messages: server first, repo fallbacks second.
    const form = $('[data-avh-sub-form]'), ok = $('[data-avh-sub-ok]'), err = $('[data-avh-sub-err]');
    if (!form || !ok || !window.fetch) return;
    const input = $('input[type="email"]', form), btn = $('button[type="submit"]', form), hp = $('[name="hp"]', form);
    const fail = msg => { if (err) { err.textContent = msg; err.hidden = false; } input?.setAttribute('aria-invalid', 'true'); input?.focus(); };
    let busy = false;
    form.addEventListener('submit', e => {
      e.preventDefault();
      if (busy) return;
      const email = (input?.value || '').trim();
      if (err) err.hidden = true; input?.removeAttribute('aria-invalid');
      if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) return fail('Please enter a valid email address.');
      busy = true; if (btn) btn.disabled = true;
      const ctl = window.AbortController ? new AbortController() : null, to = ctl && setTimeout(() => ctl.abort(), 10000);
      fetch(form.getAttribute('action'), {
        method: 'POST', credentials: 'same-origin', signal: ctl?.signal,
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify(Object.assign({ email, hp: hp?.value || '' }, window.AvShield ? window.AvShield.fields() : {}))
      })
        .then(r => r.json())
        .then(d => {
          if (d && d.ok) { form.hidden = true; ok.hidden = false; ok.focus(); }
          else fail((d && d.error) || 'Could not subscribe.');
        })
        .catch(() => fail('Network error — please try again.'))
        .finally(() => { clearTimeout(to); busy = false; if (btn) btn.disabled = false; });
    });
  });

  run('top', () => {
    $('[data-avh-top]')?.addEventListener('click', e => {
      e.preventDefault();
      scrollTo({ top: 0, behavior: reduceMq.matches ? 'auto' : 'smooth' });
      $('.avh-brand')?.focus({ preventScroll: true });
    });
  });


  run('topo', () => {
    // Contour texture: families of wavy rings meeting at soft boundaries. Behaviour ported from the design's texture; static, so it also shows under reduced motion.
    const NS = 'http://www.w3.org/2000/svg';
    const build = (W, H, seed) => {
      let s = (seed || 7) * 9973;
      const R = () => { s = (s * 1664525 + 1013904223) % 4294967296; return s / 4294967296; };
      const C = [[.08, .1, 1], [.96, .5, 1.2], [.3, 1.1, .95], [.75, -.2, .85], [-.1, .7, .9], [.55, .45, .7]]
        .map(p => ({ x: W * p[0], y: H * p[1], k: p[2] * Math.max(1, W / 1400), a: R() * 6.28, b: R() * 6.28, c: R() * 6.28 }));
      const mine = (px, py, me) => { const dm = Math.hypot(px - me.x, py - me.y) / me.k; return C.every(o => o === me || Math.hypot(px - o.x, py - o.y) / o.k >= dm); };
      const f = Math.round, maxR = Math.hypot(W, H) * 1.1; let soft = '', sharpD = '';
      C.forEach(cn => {
        for (let r = 14, ri = 0; r < maxR; r += 22, ri++) {
          const sharp = ri % 5 === 2, n = sharp ? Math.max(48, Math.round(r / 5)) : Math.max(28, Math.round(r / 12));
          let seg = [];
          const flush = () => {
            if (seg.length > 2) {
              if (sharp) sharpD += 'M' + seg.map(p => f(p[0]) + ' ' + f(p[1])).join('L');
              else {
                soft += 'M' + f(seg[0][0]) + ' ' + f(seg[0][1]);
                for (let i = 1; i < seg.length - 1; i++) soft += 'Q' + f(seg[i][0]) + ' ' + f(seg[i][1]) + ' ' + f((seg[i][0] + seg[i + 1][0]) / 2) + ' ' + f((seg[i][1] + seg[i + 1][1]) / 2);
                soft += 'L' + f(seg[seg.length - 1][0]) + ' ' + f(seg[seg.length - 1][1]);
              }
            }
            seg = [];
          };
          for (let i = 0; i <= n; i++) {
            const t = i / n * 6.2832, k = 1 + .085 * Math.sin(3 * t + cn.a) + .05 * Math.sin(5 * t + cn.b) + .022 * Math.sin(9 * t + cn.c + r * .012) + (sharp ? .016 * (i % 2 ? 1 : -1) : 0);
            const x = cn.x + Math.cos(t) * r * k, y = cn.y + Math.sin(t) * r * k * .9;
            if (x > -30 && x < W + 30 && y > -30 && y < H + 30 && mine(x, y, cn)) seg.push([x, y]); else flush();
          }
          flush();
        }
      });
      const svg = document.createElementNS(NS, 'svg');
      svg.setAttribute('width', W); svg.setAttribute('height', H); svg.setAttribute('viewBox', '0 0 ' + W + ' ' + H); svg.setAttribute('focusable', 'false');
      [[soft, '1.6', 'round'], [sharpD, '1.1', 'miter']].forEach(([d, w, j]) => {
        const p = document.createElementNS(NS, 'path');
        p.setAttribute('d', d); p.setAttribute('fill', 'none'); p.setAttribute('stroke', 'currentColor');
        p.setAttribute('stroke-width', w); p.setAttribute('stroke-linecap', 'round'); p.setAttribute('stroke-linejoin', j);
        svg.appendChild(p);
      });
      return svg;
    };
    $$('[data-avh-topo]').forEach(layer => {
      const host = layer.parentElement; if (!host) return;
      let last = '', t = 0;
      const draw = () => {
        const W = Math.round(host.clientWidth), H = Math.round(host.clientHeight), key = W + 'x' + H;
        if (!W || !H || key === last) return; last = key;
        layer.replaceChildren(build(W, H, +layer.dataset.seed || (W % 13) + 3));
      };
      const idle = window.requestIdleCallback || (fn => setTimeout(fn, 1));
      idle(draw);
      if ('ResizeObserver' in window) new ResizeObserver(() => { clearTimeout(t); t = setTimeout(draw, 150); }).observe(host);
      addEventListener('beforeprint', draw);
    });
  });

  /* ===== Effects (all off under reduced motion) ===== */
  run('reveal', () => {
    const els = $$('[data-avh-reveal]'); if (!els.length) return;
    if (reduceMq.matches || !('IntersectionObserver' in window)) { els.forEach(e => e.classList.add('is-in')); return; }
    const io = new IntersectionObserver(es => es.forEach(en => {
      if (!en.isIntersecting) return;
      const el = en.target, sibs = Array.from(el.parentElement?.children || []), k = Math.max(0, sibs.indexOf(el));
      el.style.transitionDelay = Math.min(k, 5) * 70 + 'ms';
      el.classList.add('is-in'); io.unobserve(el);
    }), { rootMargin: '0px 0px -8% 0px', threshold: 0.12 });
    els.forEach(e => io.observe(e));
  });

  run('countup', () => {
    const els = $$('[data-avh-count]'); if (!els.length || reduceMq.matches || !('IntersectionObserver' in window)) return;
    const parse = s => { const m = s.match(/^([^\d]*)([\d,]+)(.*)$/); return m ? { pre: m[1], n: +m[2].replace(/,/g, ''), post: m[3], comma: m[2].includes(',') } : null; };
    const fmt = (v, comma) => comma ? v.toLocaleString('en-GB') : String(v);
    const io = new IntersectionObserver(es => es.forEach(en => {
      if (!en.isIntersecting) return; io.unobserve(en.target);
      const el = en.target, p = parse(el.dataset.avhCount); if (!p) return;
      const t0 = performance.now(), dur = 1400;
      el.setAttribute('aria-label', el.dataset.avhCount);
      const step = t => { const k = Math.min(1, (t - t0) / dur), e = 1 - Math.pow(1 - k, 3);
        el.textContent = p.pre + fmt(Math.round(p.n * e), p.comma) + p.post; if (k < 1) requestAnimationFrame(step); };
      el.textContent = p.pre + '0' + p.post; requestAnimationFrame(step);
    }), { threshold: 0.6 });
    els.forEach(e => io.observe(e));
  });

  run('parallax', () => {
    const layer = $('[data-avh-parallax]'); if (!layer || reduceMq.matches) return;
    let raf = 0;
    const paint = () => { raf = 0; const y = Math.min(scrollY, innerHeight); layer.style.setProperty('--avh-py', (y * -0.18).toFixed(1) + 'px'); };
    addEventListener('scroll', () => { if (!raf) raf = requestAnimationFrame(paint); }, { passive: true });
  });

  run('spotlight', () => {
    if (reduceMq.matches || !matchMedia('(hover: hover)').matches) return;
    $$('[data-avh-spot]').forEach(layer => {
      const host = layer.parentElement; let raf = 0, x = 0, y = 0;
      host.addEventListener('pointermove', e => {
        const r = host.getBoundingClientRect(); x = e.clientX - r.left; y = e.clientY - r.top;
        if (!raf) raf = requestAnimationFrame(() => { raf = 0; layer.style.setProperty('--mx', x + 'px'); layer.style.setProperty('--my', y + 'px'); });
      });
      host.addEventListener('pointerleave', () => { layer.style.removeProperty('--mx'); layer.style.removeProperty('--my'); });
    });
  });

  /* ===== Restored data sections ===== */
  run('appeals', () => {
    // Feed + fields as repo assets/site/appeals-band.js. Text only, never markup.
    const band = $('[data-avh-appeals]'); if (!band || !window.fetch) return;
    const list = $('[data-avh-appeals-list]', band), needs = $('[data-avh-needs-list]', band);
    const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null && text !== '') n.textContent = String(text); return n; };
    const safe = u => (typeof u === 'string' && /^(\/(?!\/)|https:\/\/)/.test(u)) ? u : '/give/';
    const appeal = a => {
      const card = el('a', 'avh-card'); card.href = safe(a.url);
      /* The cover photo only. An appeal without one gets a plain branded panel: its share
         poster has the title printed on it, which a card crops to nonsense ("xchange"). */
      const photo = a.photo ? safe(a.photo) : '';
      if (photo && photo !== '/give/') { const img = el('img'); Object.assign(img, { src: photo, alt: '', loading: 'lazy', decoding: 'async', width: 580, height: 387 }); card.appendChild(img); }
      else { const art = el('div', 'av-appeal-art avh-card-art'); art.setAttribute('aria-hidden', 'true'); card.appendChild(art); }
      const body = el('div', 'avh-card-body');
      const dl = a.days_left;
      body.appendChild(el('div', 'avh-kicker', a.urgent ? 'Urgent' : a.match_live ? 'Gifts doubled'
        : (dl != null && dl >= 0 && dl <= 7) ? dl + (dl === 1 ? ' day left' : ' days left') : (a.location || a.kind || 'Appeal')));
      body.appendChild(el('h3', null, a.title));
      if (a.tagline) body.appendChild(el('p', null, a.tagline));
      if (a.percent != null) {
        const m = el('div', 'avh-meter' + (a.percent >= 100 ? ' is-met' : ''));
        m.setAttribute('role', 'progressbar'); m.setAttribute('aria-valuemin', '0'); m.setAttribute('aria-valuemax', '100');
        m.setAttribute('aria-valuenow', String(a.percent)); m.setAttribute('aria-label', a.percent + '% raised');
        const f = el('span'); f.style.width = Math.max(0, Math.min(100, +a.percent || 0)) + '%'; m.appendChild(f); body.appendChild(m);
      }
      const meta = el('div', 'avh-raised'); meta.appendChild(el('strong', null, a.raised_label));
      meta.appendChild(el('span', null, a.goal_label ? 'of ' + a.goal_label : (a.donors > 0 ? a.donors + (a.donors === 1 ? ' donor' : ' donors') : 'raised so far')));
      body.appendChild(meta); card.appendChild(body); return card;
    };
    const need = n => { const a = el('a', 'avh-need'); a.href = safe(n.url);
      a.append(el('span', 'avh-need-when', n.when), el('span', 'avh-need-fig av-num', n.figure), el('span', 'avh-need-title', n.title));
      if (n.unit) a.appendChild(el('span', 'avh-need-unit', n.unit)); a.appendChild(el('span', 'avh-need-for', n.for)); return a; };
    fetch('/give/feed.json?limit=3', { headers: { Accept: 'application/json' } })
      .then(r => r.ok ? r.json() : Promise.reject(r.status))
      .then(d => {
        const ap = (d && d.appeals) || [], nd = (d && d.needs) || [];
        if (nd.length && needs) { nd.slice(0, 4).forEach(n => needs.appendChild(need(n))); needs.hidden = false; }
        if (ap.length && list) { ap.forEach(a => list.appendChild(appeal(a))); list.hidden = false; }
        if ((ap.length && list) || (nd.length && needs)) band.hidden = false; // nothing live → section stays out of the page
      })
      .catch(() => {});
  });

  run('events', () => {
    // GET /events-feed.php → {events:[…]} (our events, Africa GATES' and projects with dates: lib/SiteEvents.php::listFor).
    // Nothing coming up → a card saying so. An error or offline → the undated fallback card stays. Text only, never markup.
    const rail = $('[data-avh-events]'); if (!rail || !window.fetch) return;
    const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null && text !== '') n.textContent = String(text); return n; };
    const safe = (u, d) => (typeof u === 'string' && /^(\/(?!\/)|https:\/\/)/.test(u)) ? u : d;
    const card = x => {
      const a = el('a', 'avh-card'); a.href = safe(x.url, '/events/');
      if (/^https:\/\//.test(a.href) && a.host !== location.host) { a.target = '_blank'; a.rel = 'noopener'; }
      if (x.image) { const img = el('img'); Object.assign(img, { src: safe(x.image, ''), alt: '', loading: 'lazy', decoding: 'async', width: 580, height: 387 }); a.appendChild(img); }
      else { const d = el('div', 'avh-card-date'); d.append(el('b', null, x.day), el('span', null, x.month)); d.setAttribute('aria-hidden', 'true'); a.appendChild(d); }
      const body = el('div', 'avh-card-body');
      const proj = x.source === 'project';   // projects share the one calendar (ADR 0076)
      const tag = el('div', 'avh-tag', x.ongoing ? (proj ? 'Under way' : 'On now') : x.cancelled ? 'Cancelled' : proj ? 'Project' : 'Event');
      const by = proj ? (x.host !== 'Afrovanguard' ? x.host : '') : x.category || (x.host && x.host !== 'Afrovanguard' ? x.host : '');
      if (by) { tag.append(' ', el('i', null, '|'), ' ' + by); }
      body.append(tag, el('h3', null, x.title));
      body.appendChild(el('div', 'avh-card-meta', [x.repeats ? 'Next: ' + x.when : x.when, x.repeats, x.location].filter(Boolean).join(' · ')));
      a.appendChild(body); return a;
    };
    fetch('/events-feed.php', { headers: { Accept: 'application/json' } })
      .then(r => r.ok ? r.json() : Promise.reject(r.status))
      .then(d => {
        /* A mix (ADR 0083): one-off events and projects first, and at most one repeating event
           (the weekly club would otherwise fill the rail every week). Then back in date order. */
        const all = ((d && d.events) || []).filter(x => x && x.title && !x.cancelled);
        const once = all.filter(x => !x.repeats), rep = all.filter(x => x.repeats);
        const ev = once.slice(0, rep.length ? 3 : 4).concat(rep.slice(0, 4 - Math.min(once.length, rep.length ? 3 : 4)))
          .slice(0, 4).sort((a, b) => String(a.iso).localeCompare(String(b.iso)));
        if (!ev.length) {   // nothing coming up: say so, rather than leave an undated card that reads like a promise
          const none = el('a', 'avh-card avh-card--none'); none.href = '/events/';
          const body = el('div', 'avh-card-body');
          body.append(el('div', 'avh-tag', 'Events'), el('h3', null, 'Nothing scheduled right now'), el('div', 'avh-card-meta', 'See the events we have held, and check back soon'));
          none.appendChild(body); rail.replaceChildren(none); return;
        }
        rail.replaceChildren(...ev.map(card));
      })
      .catch(() => {});
  });

  /* The sticky header's height, for bars that stick just below it (a project's tabs):
     stuck at top:0 they sat on the header, which showed through them. */
  run('headh', () => {
    const head = $('.avh-head'); if (!head) return;
    const set = () => document.documentElement.style.setProperty('--avh-head-h', Math.round(head.getBoundingClientRect().height) + 'px');
    set();
    if (window.ResizeObserver) new ResizeObserver(set).observe(head); else addEventListener('resize', set, { passive: true });
  });

  run('votm', () => {
    // GET /api.php?action=votm → {status, votm|null}. Shape: lib/people.php av_votm().
    const box = $('[data-avh-votm]'); if (!box || !window.fetch) return;
    const q = k => $('[data-avh-votm-' + k + ']', box);
    const set = s => { box.hidden = s !== 'ready'; }; // no honouree, error or offline → the section is not shown at all
    const slug = n => String(n || '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
    const ini = n => String(n || '').trim().split(/\s+/).slice(0, 2).map(w => w[0] || '').join('').toUpperCase();
    fetch('/api.php?action=votm', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(r => r.ok ? r.json() : Promise.reject(r.status))
      .then(d => {
        const v = d && d.status === 'ok' && d.votm; if (!v) return set('empty');
        const month = v.month ? new Intl.DateTimeFormat('en-GB', { month: 'long' }).format(new Date(2000, v.month - 1, 1)) : '';
        q('month').textContent = [month, v.year].filter(Boolean).join(' ');
        q('name').textContent = v.name || ''; q('role').textContent = v.role || '';
        if (v.reason) { q('reason').textContent = v.reason; q('reason').hidden = false; }
        if (v.quote) { q('qtext').textContent = v.quote + '”'; q('quote').hidden = false; }
        const ph = q('photo'), ini$ = q('ini'); ini$.textContent = ini(v.name);
        if (v.photo && /^(\/(?!\/)|https:\/\/)/.test(v.photo)) {
          const img = new Image(); img.alt = 'Portrait of ' + (v.name || 'our Volunteer of the Month'); img.decoding = 'async';
          img.onload = () => ph.replaceChildren(img); img.src = v.photo;
        }
        if (v.id) q('link').href = '/people/' + encodeURIComponent(v.id) + '-' + slug(v.name) + '/';
        set('ready');
      })
      .catch(() => set('empty'));
  });

  addEventListener('keydown', e => {
    if (e.key !== 'Escape' || !layers.length) return;
    layers[layers.length - 1].close();
  });
})();
