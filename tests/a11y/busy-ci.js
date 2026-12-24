/**
 * tests/a11y/busy-ci.js — something is always seen to be happening
 * (assets/site/busy.js, ADR 0119). In Chromium, with requests held back or
 * failed on purpose:
 *
 *   - the button pressed shows a spinner and aria-busy, and a second press
 *     sends nothing; the gold bar runs; both go when the answer comes;
 *   - a fast answer shows nothing (no flicker); a background request with no
 *     press shows nothing;
 *   - after 8 seconds a quiet "Still working…" note, gone with the answer;
 *   - no connection, a 5xx: a plain alert; offline and back online announced;
 *   - a button its own script disabled keeps its own "Saving…" wording;
 *   - data-no-busy opts out; a classic form post marks its button;
 *   - loaded on the site pages, the Studio and (with MEMBER_TOKEN) the portal;
 *   - axe on the note open.
 *
 *   BASE=http://127.0.0.1:8000 MEMBER_TOKEN=<…> node busy-ci.js
 */
'use strict';
const { chromium } = require('playwright'); const fs = require('fs');
const BASE = (process.env.BASE || 'http://127.0.0.1:8000').replace(/\/$/, ''), TOK = process.env.MEMBER_TOKEN || '';
const AXE = fs.readFileSync(require.resolve('axe-core/axe.min.js'), 'utf8');
let pass = 0; const fail = [];
const ck = (name, ok) => { if (ok) pass++; else fail.push(name); };
const wait = ms => new Promise(r => setTimeout(r, ms));

(async () => {
const b = await chromium.launch();
const c = await b.newContext({ viewport: { width: 1280, height: 800 } });
await c.addCookies([{ name: 'av_consent', value: 'analytics%3D0', url: BASE }]);
let sent = 0;
await c.route('**/__busy-test*', async r => {
  sent++; const u = new URL(r.request().url()), ms = +(u.searchParams.get('ms') || 0);
  await wait(ms);
  if (u.searchParams.has('fail')) return r.abort('failed');
  /* The form post is answered 204 (the page stays, as with a download): Playwright drops a page the
     moment it intercepts a navigation, which no real browser does. */
  if (u.searchParams.has('form')) return r.fulfill({ status: 204, body: '' });
  await r.fulfill({ status: u.searchParams.has('e500') ? 500 : 200, contentType: 'application/json', body: '{}' });
});
const pg = await c.newPage();
await pg.goto(BASE + '/people/', { waitUntil: 'load' });
ck('loaded on a site page', await pg.evaluate(() => !!window.__avBusy));
await pg.evaluate(() => {
  const d = document.createElement('div'); d.style.cssText = 'position:fixed;top:140px;left:20px;z-index:99;display:flex;gap:8px';
  d.innerHTML = '<button id="slow">Save changes</button><button id="fast">Fast</button><button id="bad">Fail</button>'
    + '<button id="e5">Server</button><button id="own">Save</button><span data-no-busy><button id="quiet">Quiet</button></span>'
    + '<form id="f" action="/__busy-test?form=1&ms=2000" method="post"><button id="fs">Send form</button></form>';
  document.body.appendChild(d);
  slow.onclick = () => fetch('/__busy-test?ms=1500', { method: 'POST' });
  fast.onclick = () => fetch('/__busy-test?ms=200');
  bad.onclick = () => fetch('/__busy-test?fail=1&ms=100').catch(() => {});
  e5.onclick = () => fetch('/__busy-test?e500=1&ms=100');
  own.onclick = () => { own.disabled = true; own.textContent = 'Saving…'; fetch('/__busy-test?ms=1200').then(() => { own.disabled = false; own.textContent = 'Save'; }); };
  quiet.onclick = () => fetch('/__busy-test?ms=1200');
});
const S = () => pg.evaluate(() => ({ bar: document.querySelector('.av-busy-bar').classList.contains('on'),
  toast: document.querySelector('.av-busy-toast').classList.contains('on') ? document.querySelector('.av-busy-toast').textContent : '',
  role: document.querySelector('.av-busy-toast').getAttribute('role') }));
const B = id => pg.evaluate(i => { const e = document.getElementById(i); return { busy: e.classList.contains('av-busy'), aria: e.getAttribute('aria-busy'), text: e.textContent }; }, id);

/* A slow save */
sent = 0; await pg.click('#slow'); await wait(600);
let s = await S(), bt = await B('slow');
ck('slow: the button pressed shows a spinner', bt.busy);
ck('slow: …and says aria-busy', bt.aria === 'true');
ck('slow: the bar runs', s.bar);
await pg.click('#slow', { force: true }); await pg.click('#slow', { force: true });
await wait(1300); s = await S(); bt = await B('slow');
ck('slow: a second and third press sent nothing', sent === 1);
ck('slow: the button comes back when the answer comes', !bt.busy && bt.aria === null);
ck('slow: the bar goes', !s.bar);

/* Fast: nothing */
await pg.click('#fast'); await wait(100);   /* looked at while it is still out */
ck('fast: no spinner, no bar (no flicker)', !(await B('fast')).busy && !(await S()).bar);
await wait(1800);

/* Background: nothing */
await pg.evaluate(() => { fetch('/__busy-test?ms=900'); }); await wait(500);
ck('background request with no press: no bar', !(await S()).bar);
await wait(600);

/* Opt-out */
await pg.click('#quiet'); await wait(500);
ck('data-no-busy: the button is left alone', !(await B('quiet')).busy);
await wait(900);

/* A script that already says "Saving…" */
await pg.click('#own'); await wait(500); bt = await B('own');
ck('own busy state: its "Saving…" wording is kept, no spinner over it', bt.text === 'Saving…' && !bt.busy);
ck('own busy state: the bar still runs', (await S()).bar);
await wait(900);

/* Failures */
await pg.click('#bad'); await wait(400); s = await S();
ck('no connection: a plain alert', /could not reach Afrovanguard/.test(s.toast) && s.role === 'alert');
await pg.addScriptTag({ content: AXE });
const axeV = await pg.evaluate(async () => (await axe.run('.av-busy-toast', { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'] }, resultTypes: ['violations'] })).violations.map(v => v.id));
ck('axe: the note passes WCAG 2.2 AA (' + axeV.join(',') + ')', axeV.length === 0);
await pg.click('#e5'); await wait(400); s = await S();
ck('server error: a plain alert', /went wrong on our side/.test(s.toast));

/* Slow past 8 seconds */
await pg.evaluate(() => { slow.onclick = () => fetch('/__busy-test?ms=9500', { method: 'POST' }); });
await wait(7200);
await pg.click('#slow'); await wait(8500);
ck('past 8 seconds: "Still working…"', /Still working/.test((await S()).toast));
await wait(1600);
ck('…gone with the answer', !(await S()).toast);

/* Offline */
await c.setOffline(true); await wait(300);
ck('offline: announced', /You are offline/.test((await S()).toast));
await c.setOffline(false); await wait(300);
ck('back online: announced', /Back online/.test((await S()).toast));

/* A classic form post */
await pg.evaluate(() => document.getElementById('fs').click()); await wait(500);   /* not pg.click: it waits for the next page */
ck('form post: its button shows a spinner', (await B('fs')).busy);
ck('form post: the bar runs', (await S()).bar);
await pg.close();

/* What a page script left unsaid (ADR 0121) */
{ const q = await c.newPage(); const dialogs = [];
  q.on('dialog', d => { dialogs.push(d.type()); d.dismiss().catch(() => {}); });
  await q.route('**/__unsaid*', async r => { const u = new URL(r.request().url()); await wait(150);
    if (u.searchParams.has('s401')) return r.fulfill({ status: 401, body: '' });
    if (u.searchParams.has('s429')) return r.fulfill({ status: 429, contentType: 'application/json', body: '{"ok":false,"error":"Too many attempts."}' });
    if (u.searchParams.has('typing')) return r.fulfill({ status: 403, contentType: 'application/json', body: '{"ok":false,"error":"Typing ping refused."}' });
    if (u.searchParams.has('slow')) await wait(4000);
    return r.fulfill({ status: 200, contentType: 'application/json', body: '{"ok":false,"error":"There are no seats left on this course."}' }); });
  await q.goto(BASE + '/people/', { waitUntil: 'load' });
  await q.evaluate(() => {
    const d = document.createElement('div'); d.style.cssText = 'position:fixed;top:140px;left:20px;z-index:99';
    d.innerHTML = '<button id="ig">Join course</button><button id="sh">Join course too</button><p id="msg"></p><button id="al">Save</button>'
      + '<button id="s401">Load</button><button id="s429">Retry</button><button id="sl">Save slowly</button><a id="ln" href="/about.html">About</a><a id="hs" href="#x">Here</a>';
    document.body.appendChild(d);
    ig.onclick = () => fetch('/__unsaid').then(r => r.json()).then(() => {});                 /* the reply is ignored */
    sh.onclick = () => fetch('/__unsaid').then(r => r.json()).then(j => { msg.textContent = j.error; });
    al.onclick = () => alert('Could not save it.');
    s401.onclick = () => fetch('/__unsaid?s401=1').catch(() => {});
    s429.onclick = () => fetch('/__unsaid?s429=1');
    sl.onclick = () => fetch('/__unsaid?slow=1', { method: 'POST' });
  });
  const T = () => q.evaluate(() => { const t = document.querySelector('.av-busy-toast'); return t.classList.contains('on') ? t.textContent : ''; });
  const off = () => q.evaluate(() => document.querySelector('.av-busy-toast').classList.remove('on'));
  await q.click('#ig'); await wait(1300);
  ck('unsaid: an error reply the page ignored is said', (await T()) === 'There are no seats left on this course.');
  await off(); await q.click('#sh'); await wait(1300);
  ck('unsaid: …not when the page said it itself (no double message)', (await T()) === '');
  ck('unsaid: …but a screen reader is still told it', (await q.evaluate(() => document.querySelector('.av-busy-sr').textContent)) === 'There are no seats left on this course.');
  await q.evaluate(() => { const i = document.createElement('input'); i.id = 'ty'; i.setAttribute('aria-label', 'Message'); i.style.cssText = 'position:fixed;top:400px;left:20px;z-index:99';
    document.body.appendChild(i); i.addEventListener('input', () => { fetch('/__unsaid?typing=1', { method: 'POST' }); }); });   /* an "is typing…" ping, refused */
  await q.click('#ty'); await q.keyboard.type('see you at four', { delay: 40 }); await wait(1300);
  ck('typing: what typing sends by itself stays silent, even when refused', (await T()) === '');
  await q.click('#al'); await wait(200);
  ck('alert(): no browser box', dialogs.length === 0);
  ck('alert(): …the same quiet note, marked as a problem', (await T()) === 'Could not save it.' && await q.evaluate(() => document.querySelector('.av-busy-toast').classList.contains('bad')));
  await off(); await q.click('#s401'); await wait(1300);
  ck('401: "You have been signed out…"', /You have been signed out\. Sign in again/.test(await T()));
  await off(); await q.click('#s429'); await wait(1300);
  ck('429: the server\'s own words are said', (await T()) === 'Too many attempts.');
  await off();
  await q.click('#hs'); await wait(400);
  ck('a #section link on the same page runs no bar', !(await q.evaluate(() => document.querySelector('.av-busy-bar').classList.contains('on'))));
  await q.click('#sl'); await wait(300);
  await q.close({ runBeforeUnload: true }); await wait(400);
  ck('leaving while a save is still going asks first', dialogs.includes('beforeunload'));
  if (!q.isClosed()) await q.close(); }

{ const q = await c.newPage();
  /* The next page is held for 2 seconds, then answered 204 (the page stays): Playwright swaps the page the
     moment a navigation commits, so a real slow page cannot be looked at mid-way. */
  await q.route('**/__nextpage*', async r => { await wait(2000); await r.fulfill({ status: 204, body: '' }); });
  await q.goto(BASE + '/people/', { waitUntil: 'load' });
  await q.evaluate(() => { const a = document.createElement('a'); a.id = 'ln'; a.href = '/__nextpage'; a.textContent = 'About'; a.style.cssText = 'position:fixed;top:140px;left:20px;z-index:99'; document.body.appendChild(a); });
  await q.evaluate(() => document.getElementById('ln').click()); await wait(700);
  ck('following a link runs the bar until the next page arrives', await q.evaluate(() => document.querySelector('.av-busy-bar').classList.contains('on')));
  await q.close(); }

/* What only the screen showed, writing not sent, writing a post lost, a field out of sight (ADR 0122) */
{ const q = await c.newPage(); const dialogs = [];
  q.on('dialog', d => { dialogs.push(d.type()); d.dismiss().catch(() => {}); });
  const PAGE = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Form</title><script src="/assets/site/busy.js" defer></script></head><body><main>'
    + '<form id="f" method="post" action="/__post"><label for="note">Your note</label><textarea id="note" name="note"></textarea>'
    + '<details id="more"><summary>More</summary><label for="town">Town</label><input id="town" name="town" required></details>'
    + '<button id="go">Send note</button></form><p class="err" id="e1" hidden></p><textarea id="side" aria-label="Side note"></textarea>'
    + '<div style="display:none"><label for="code">Member code</label><input id="code" form="g" name="code" required></div><form id="g"><button id="go2">Check code</button></form></main></body></html>';
  let postStatus = 403;
  await q.route('**/__form', r => r.fulfill({ status: 200, contentType: 'text/html', body: PAGE }));
  await q.route('**/__post', r => r.fulfill({ status: postStatus, contentType: 'text/html', body: '<!doctype html><html lang="en"><head><title>Refused</title><script src="/assets/site/busy.js" defer></script></head><body><main><h1>Refused</h1></main></body></html>' }));
  await q.route('**/__save', r => r.fulfill({ status: 200, contentType: 'application/json', body: '{"ok":true}' }));
  const LIVE = () => q.evaluate(() => document.querySelector('.av-busy-sr').textContent);
  const T = () => q.evaluate(() => { const t = document.querySelector('.av-busy-toast'); return t.classList.contains('on') ? t.textContent : ''; });
  const leaves = async () => q.evaluate(() => { const e = new Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; });
  await q.goto(BASE + '/__form', { waitUntil: 'load' }); await wait(300);

  await q.evaluate(() => { const e = document.getElementById('e1'); e.textContent = 'Write at least ten words.'; e.hidden = false; });
  await wait(250);
  ck('heard: an error box the page shows only to the eye is said to screen readers', (await LIVE()) === 'Write at least ten words.');

  await q.fill('#side', 'short'); ck('unsent: a few characters do not stop anyone leaving', !(await leaves()));
  await q.fill('#side', 'This is a long reply I have not sent yet, please keep it.');
  ck('unsent: leaving with long writing not yet saved asks first', await leaves());
  await q.evaluate(() => fetch('/__save', { method: 'POST', body: '{}' })); await wait(400);
  ck('unsent: …not once a save went through (an autosave too)', !(await leaves()));
  await q.fill('#side', '');

  await q.click('#go2'); await wait(300);
  ck('hidden field: a required field out of sight is named, not a silent button', /^Fill in “Member code” first\./.test(await T()));
  await q.fill('#note', 'Thank you for the session on Saturday. I would like to join the next cohort, please.');
  await q.click('#go'); await wait(300);
  ck('hidden field: …one in a closed section is opened and shown', await q.evaluate(() => document.getElementById('more').open && document.activeElement.id === 'town'));
  await q.fill('#town', 'Lagos');

  await Promise.all([q.waitForNavigation(), q.click('#go')]); await wait(300);   /* refused: 403 */
  await q.goto(BASE + '/__form', { waitUntil: 'load' }); await wait(400);
  ck('lost post: writing a refused post took is given back in its box', (await q.inputValue('#note')).startsWith('Thank you for the session'));
  ck('lost post: …and the person is told it was not sent', /was not sent, so it is back in the box/.test(await T()));
  postStatus = 200; await q.evaluate(() => { document.getElementById('more').open = true; }); await q.fill('#town', 'Lagos');
  await Promise.all([q.waitForNavigation(), q.click('#go')]); await wait(300);    /* this time it worked */
  await q.goto(BASE + '/__form', { waitUntil: 'load' }); await wait(400);
  ck('lost post: …never after a post that worked', (await q.inputValue('#note')) === '');
  await q.close(); }

/* A "Loading…" left on screen with nothing loading (ADR 0121) */
{ const q = await c.newPage();
  await q.route('**/__list*', async r => { const u = new URL(r.request().url()); await wait(+(u.searchParams.get('ms') || 100));
    if (u.searchParams.has('fail')) return r.abort('failed'); return r.fulfill({ status: 200, contentType: 'application/json', body: '{"ok":true,"items":[]}' }); });
  await q.goto(BASE + '/people/', { waitUntil: 'load' });
  await q.evaluate(() => {
    const d = document.createElement('div'); d.style.cssText = 'position:fixed;top:120px;left:20px;z-index:99;background:#fff';
    d.innerHTML = '<ul id="la"><li>Loading…</li></ul><ul id="lb"><li>Loading…</li></ul><ul id="lc" data-no-busy><li>Loading…</li></ul>';
    document.body.appendChild(d);
    const far = document.createElement('p'); far.id = 'lfar'; far.textContent = 'Loading…'; far.style.cssText = 'position:absolute;top:5000px'; document.body.appendChild(far);
    fetch('/__list?fail=1').catch(() => {});                       /* the page swallows the failure */
    fetch('/__list?ms=12000');                                     /* …while another list is still loading */
  });
  await wait(6000);
  ck('stuck: nothing is called stuck while anything is still loading', await q.evaluate(() => !document.querySelector('[data-av-stuck]')));
  await wait(11500);
  const st = await q.evaluate(() => ({ a: document.querySelector('#la li').textContent, stuck: document.querySelectorAll('[data-av-stuck]').length,
    c: document.querySelector('#lc li').textContent, far: document.getElementById('lfar').textContent }));
  ck('stuck: a "Loading…" left with nothing loading becomes "This didn’t load." with Reload page', st.a === 'This didn’t load. Reload page');
  ck('stuck: data-no-busy is left alone', st.c === 'Loading…');
  ck('stuck: only what is on screen', st.far === 'Loading…');
  ck('stuck: Reload page is a button', await q.evaluate(() => { const b = document.querySelector('#la li button'); return !!b && b.type === 'button'; }));
  await q.close(); }

/* Uploads (ADR 0120): a real endpoint, the connection slowed to 200 KB/s up */
{ const q = await c.newPage(); await q.goto(BASE + '/people/', { waitUntil: 'load' });
  const max = await q.evaluate(() => +(document.querySelector('meta[name="av-upload-max"]') || {}).content || 0);
  ck('uploads: the page knows the host limit', max > 0);
  const cdp = await c.newCDPSession(q); await cdp.send('Network.enable');
  await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 40, downloadThroughput: 500000, uploadThroughput: 200000 });
  const size = Math.min(1200000, Math.floor(max * 0.6));
  await q.evaluate(([size, max]) => {
    const d = document.createElement('div'); d.style.cssText = 'position:fixed;top:140px;left:20px;z-index:99';
    d.innerHTML = '<button id="up">Upload photo</button><button id="huge">Upload video</button><input type="file" id="fi" aria-label="Photo">'
      + '<form id="ff" action="/card/photo.php?action=upload" method="post" enctype="multipart/form-data"><input type="file" name="photo" id="ffi" aria-label="Photo"><button id="ffs">Send photo</button></form>';
    document.body.appendChild(d);
    const mk = (n, sz) => new File([new Uint8Array(sz)], n, { type: 'image/jpeg' });
    up.onclick = () => { const f = new FormData(); f.append('photo', mk('family-day.jpg', size));
      window.__r = fetch('/card/photo.php?action=upload', { method: 'POST', body: f, headers: { 'X-CSRF-Token': 't' } })
        .then(r => r.text().then(t => ({ status: r.status, text: t })), e => ({ err: e.name })); };
    huge.onclick = () => { const f = new FormData(); f.append('v', mk('concert.mp4', max + 1048576));
      window.__h = fetch('/card/photo.php?action=upload', { method: 'POST', body: f }).then(r => r.json().then(j => ({ status: r.status, j }))); };
  }, [size, max]);
  const U = () => q.evaluate(() => { const u = document.querySelector('.av-busy-upl'); return { on: u.classList.contains('on'), text: u.textContent,
    now: +u.querySelector('[role=progressbar]').getAttribute('aria-valuenow'), bar: document.querySelector('.av-busy-bar i').style.width }; });
  const T = () => q.evaluate(() => { const t = document.querySelector('.av-busy-toast'); return t.classList.contains('on') ? t.textContent : ''; });
  await q.click('#up'); await wait(2500); let u = await U();
  ck('uploads: the note names the file and says how much has gone up', u.on && /Uploading “family-day\.jpg” · \d+% · .+ of .+/.test(u.text));
  ck('uploads: the progress bar moves (' + u.now + '%)', u.now > 0 && u.now < 100);
  ck('uploads: the top bar fills to the same point', u.bar === u.now + '%');
  ck('uploads: Cancel upload is offered', /Cancel upload/.test(u.text));
  await q.click('.av-busy-upl button'); await wait(300);
  const cancelled = await q.evaluate(() => window.__r);
  ck('uploads: Cancel upload stops it, and the page is told (AbortError)', cancelled && cancelled.err === 'AbortError');
  ck('uploads: …"Upload cancelled. Nothing was saved."', /Upload cancelled\. Nothing was saved\./.test(await T()));
  ck('uploads: …and the note goes', !(await U()).on);
  await wait(400);
  await q.click('#up'); const done = await q.evaluate(() => window.__r);
  ck('uploads: the page gets the server\'s real answer when it finishes', done && done.status >= 200 && typeof done.text === 'string' && done.text.length > 0);
  ck('uploads: …and the note goes', !(await U()).on);
  await wait(1200);                              /* the server's "Refused." went unsaid by this test page: the layer says it */
  await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
  await wait(300); await q.click('#huge'); await wait(300);
  const huge = await q.evaluate(() => window.__h);
  ck('uploads: too big is refused before sending, with a 413 the page can read', huge && huge.status === 413 && /concert\.mp4” is .+ The most you can send at once is/.test(huge.j.error));
  ck('uploads: …and said once, as an alert', /The most you can send at once/.test(await T()) && await q.evaluate(() => document.querySelector('.av-busy-toast').getAttribute('role')) === 'alert');
  await q.evaluate(() => document.querySelector('.av-busy-toast').classList.remove('on'));
  await q.setInputFiles('#fi', { name: 'long-video.mp4', mimeType: 'video/mp4', buffer: Buffer.alloc(max + 1048576) }); await wait(200);
  ck('uploads: too big is said the moment the file is chosen', /long-video\.mp4” is .+ The most you can send at once is/.test(await T()));
  await q.evaluate(() => document.querySelector('.av-busy-toast').classList.remove('on'));
  await q.setInputFiles('#ffi', { name: 'big.jpg', mimeType: 'image/jpeg', buffer: Buffer.alloc(max + 1048576) });
  let stayed = false;
  try { await q.evaluate(() => document.getElementById('ffs').click()); await wait(300); stayed = new URL(q.url()).pathname === '/people/' && /big\.jpg” is/.test(await T()); }
  catch (e) { stayed = false; }                  /* it left the page: the form was sent */
  ck('uploads: a classic form with a file too big is not sent', stayed);
  if (!stayed) { await q.close(); throw new Error('the form was sent; the checks after it need the page'); }
  await q.addScriptTag({ content: AXE });
  await q.evaluate(() => { const u = document.querySelector('.av-busy-upl'); u.querySelector('span').textContent = 'Uploading “family-day.jpg” · 40% · 480 KB of 1.1 MB'; u.classList.add('on'); });
  const v = await q.evaluate(async () => (await axe.run('.av-busy-upl', { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21aa', 'wcag22aa'] }, resultTypes: ['violations'] })).violations.map(x => x.id));
  ck('axe: the upload note passes WCAG 2.2 AA (' + v.join(',') + ')', v.length === 0);
  await q.close(); }

/* Loaded elsewhere */
for (const p of ['/', '/admin/', '/give/']) {
  const q = await c.newPage(); await q.goto(BASE + p, { waitUntil: 'load' });
  ck('loaded on ' + p, await q.evaluate(() => !!window.__avBusy)); await q.close();
}
if (TOK) {
  await c.addCookies([{ name: 'av_lms', value: TOK, url: BASE }]);
  const q = await c.newPage(); await q.goto(BASE + '/portal/', { waitUntil: 'load' });
  ck('loaded on the portal', await q.evaluate(() => !!window.__avBusy)); await q.close();
}
await b.close();
console.log('PASS', pass, 'FAIL', fail.length); fail.forEach(f => console.log(' ✗', f));
if (!TOK) console.log('(no MEMBER_TOKEN: the portal check was skipped)');
if (fail.length) process.exit(1);
})().catch(e => { console.error(e); process.exit(1); });
