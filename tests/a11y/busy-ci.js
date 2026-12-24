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
