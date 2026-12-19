/**
 * Afrovanguard engage relay — a Cloudflare Worker that takes work off the website.
 *
 * Every minute (Cron Trigger, UTC):
 *   1. every SITE_CRON_EVERY minutes, runs the site's own cron (tasks/cron.php) so no cPanel cron
 *      or outside pinger is needed: reminders, digests, NGV fine sweeps, webhook retries;
 *   2. pulls the SMS and WhatsApp sends the site queued (tasks/engage-worker.php, AV_ENGAGE_DELIVERY
 *      = worker), sends them through Termii / Africa's Talking / Kapso, and reports each result back.
 *
 * The site has already checked every limit (quiet hours, the SMS window, each member's weekly cap,
 * WhatsApp's daily tier and per-minute rate) before queuing, so the Worker only paces itself: one
 * send at a time, and it stops the batch at the first "too many requests" (the site then pauses
 * that channel for a minute and retries). Calls to the site are signed with WORKER_SECRET:
 * HMAC-SHA256 over `timestamp + "." + body`, refused by the site when more than 300 s old.
 */

const enc = new TextEncoder();

async function hmacHex(secret, msg) {
  const key = await crypto.subtle.importKey('raw', enc.encode(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
  const sig = await crypto.subtle.sign('HMAC', key, enc.encode(msg));
  return [...new Uint8Array(sig)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

async function site(env, payload) {
  const body = JSON.stringify(payload);
  const ts = String(Math.floor(Date.now() / 1000));
  const res = await fetch(env.SITE_URL.replace(/\/$/, '') + '/tasks/engage-worker.php', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-AV-Timestamp': ts, 'X-AV-Signature': await hmacHex(env.WORKER_SECRET, ts + '.' + body) },
    body,
  });
  const j = await res.json().catch(() => ({}));
  if (!res.ok || !j.ok) throw new Error('site ' + res.status + ': ' + (j.error || 'no answer'));
  return j;
}

/* ── Providers: the same requests lib/EngageChannels.php makes ───────────── */

async function call(url, init) {
  try {
    const res = await fetch(url, { ...init, signal: AbortSignal.timeout(15000) });
    const text = await res.text();
    let json = {}; try { json = JSON.parse(text); } catch (_) {}
    return { status: res.status, json, text };
  } catch (e) {
    return { status: 0, json: {}, text: '', error: String(e && e.message || e) };
  }
}

const fail = (provider, r, why) => ({ ok: false, provider, error: r.error || ('HTTP ' + r.status + (why ? ' ' + String(why).slice(0, 200) : '')), code: r.status === 429 ? '429' : '' });

async function termii(env, to, text) {
  const r = await call(env.TERMII_BASE_URL.replace(/\/$/, '') + '/api/sms/send', {
    method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ api_key: env.TERMII_API_KEY, to: to.replace(/^\+/, ''), from: env.TERMII_SENDER_ID, sms: text, type: 'plain', channel: env.TERMII_ROUTE === 'dnd' ? 'dnd' : 'generic' }),
  });
  const j = r.json || {};
  const sent = j.message_id || j.message_id_str || /success/i.test(String(j.message || ''));
  if (r.status >= 200 && r.status < 300 && String(j.code || 'ok') === 'ok' && sent) return { ok: true, provider: 'termii', error: '', code: '' };
  return fail('termii', r, j.message || r.text);
}

async function africasTalking(env, to, text) {
  const form = new URLSearchParams({ username: env.AT_USERNAME, to, message: text });
  if (env.AT_SENDER_ID) form.set('from', env.AT_SENDER_ID);
  const r = await call(env.AT_BASE_URL.replace(/\/$/, '') + '/messaging', {
    method: 'POST', headers: { apiKey: env.AT_API_KEY, Accept: 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' }, body: form.toString(),
  });
  const rec = (((r.json || {}).SMSMessageData || {}).Recipients || [])[0];
  if (r.status >= 200 && r.status < 300 && rec && [100, 101, 102].includes(Number(rec.statusCode))) return { ok: true, provider: 'africastalking', error: '', code: '' };
  return fail('africastalking', r, rec ? rec.status : ((r.json || {}).SMSMessageData || {}).Message);
}

async function sms(env, to, text) {
  const order = env.SMS_PROVIDER === 'termii' ? ['termii'] : env.SMS_PROVIDER === 'africastalking' ? ['africastalking'] : ['termii', 'africastalking'];
  let last = { ok: false, provider: '', error: 'No SMS provider has keys on the Worker.', code: '' };
  for (const p of order) {
    if (p === 'termii' && !(env.TERMII_API_KEY && env.TERMII_SENDER_ID)) continue;
    if (p === 'africastalking' && !(env.AT_USERNAME && env.AT_API_KEY)) continue;
    last = p === 'termii' ? await termii(env, to, text) : await africasTalking(env, to, text);
    if (last.ok || last.code === '429') return last;
  }
  return last;
}

async function whatsapp(env, to, title, text) {
  if (!(env.KAPSO_API_KEY && env.KAPSO_PHONE_NUMBER_ID)) return { ok: false, provider: 'kapso', error: 'WhatsApp has no keys on the Worker.', code: '' };
  const r = await call(`${env.KAPSO_BASE_URL.replace(/\/$/, '')}/v24.0/${encodeURIComponent(env.KAPSO_PHONE_NUMBER_ID)}/messages`, {
    method: 'POST', headers: { 'X-API-Key': env.KAPSO_API_KEY, 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ messaging_product: 'whatsapp', recipient_type: 'individual', to: to.replace(/^\+/, ''), type: 'template',
      template: { name: env.WA_TEMPLATE, language: { code: env.WA_LANGUAGE }, components: [{ type: 'body', parameters: [{ type: 'text', text: title || '-' }, { type: 'text', text: text || '-' }] }] } }),
  });
  if (r.status >= 200 && r.status < 300) return { ok: true, provider: 'kapso', error: '', code: '' };
  const err = (r.json || {}).error;
  const out = fail('kapso', r, err && typeof err === 'object' ? err.message : err || (r.json || {}).message);
  if (err && typeof err === 'object' && err.code) out.code = String(err.code);
  if (r.status === 429 && out.code !== '131056' && out.code !== '131049') out.code = '429';
  return out;
}

/* ── The jobs ───────────────────────────────────────────────────────────── */

async function relay(env) {
  const { jobs } = await site(env, { action: 'pull', max: 50 });
  const results = [];
  const stopped = new Set();   // a channel that answered 429 sends nothing more this minute
  for (const j of jobs) {
    if (stopped.has(j.channel)) continue;          // left leased: back in the queue in five minutes
    const r = j.channel === 'sms' ? await sms(env, j.to, j.text) : await whatsapp(env, j.to, j.title, j.text);
    results.push({ id: j.id, ...r });
    if (r.code === '429') stopped.add(j.channel);
  }
  if (results.length) await site(env, { action: 'report', results });
  return { pulled: jobs.length, sent: results.filter((r) => r.ok).length, failed: results.filter((r) => !r.ok).length };
}

async function siteCron(env) {
  const res = await fetch(env.SITE_URL.replace(/\/$/, '') + '/tasks/cron.php', { headers: { 'X-AV-Cron-Key': env.CRON_KEY }, signal: AbortSignal.timeout(25000) });
  return res.status;
}

export default {
  async scheduled(event, env, ctx) {
    if (!env.WORKER_SECRET || env.WORKER_SECRET.length < 32) { console.error('WORKER_SECRET is not set (32+ characters).'); return; }
    const every = Number(env.SITE_CRON_EVERY || 0);
    const minute = new Date(event.scheduledTime).getUTCMinutes();
    if (every > 0 && env.CRON_KEY && minute % every === 0) {
      ctx.waitUntil(siteCron(env).then((s) => console.log('site cron', s)).catch((e) => console.error('site cron failed', String(e))));
    }
    try { console.log('relay', JSON.stringify(await relay(env))); } catch (e) { console.error('relay failed', String(e)); }
  },
  /* Nothing to see over HTTP: a health line only, so the route cannot be used to send anything. */
  async fetch() {
    return new Response('afrovanguard-engage-relay: ok\n', { headers: { 'Content-Type': 'text/plain', 'Cache-Control': 'no-store' } });
  },
};
