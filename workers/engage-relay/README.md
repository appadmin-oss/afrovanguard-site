# Engage relay: Afrovanguard's Cloudflare Worker

Takes two jobs off the website, which runs on shared hosting:

1. **The site's cron.** Every `SITE_CRON_EVERY` minutes (default 5) it calls
   `/tasks/cron.php` with the cron key. Reminders, the daily affirmation, the digest,
   broadcasts, NGV fine sweeps and webhook retries all run from there, so no cPanel
   cron or outside pinger is needed. (Keep the cPanel cron if you prefer: set
   `SITE_CRON_EVERY = "0"`.)
2. **SMS and WhatsApp sending.** With **System → Member messages → Who sends SMS and
   WhatsApp = worker**, the site checks every limit and queues the message instead
   of calling the provider. Each minute the Worker pulls up to 50 queued sends, sends
   them one at a time through Termii (then Africa’s Talking) or Kapso, and reports
   each result. A slow provider never holds up a page on the site.

The limits stay on the site (`lib/EngageGuard.php`): quiet hours, SMS only
08:00–20:00 Lagos, each member’s weekly SMS/WhatsApp cap, WhatsApp’s daily tier and
per-minute rate, and 6 seconds between two WhatsApp messages to one person. The Worker
stops a batch at the first “too many requests”; the site pauses that channel for a
minute and retries later.

## Set up (once)

Workers Paid ($5 a month) is needed: the free plan’s 10 ms of CPU and 50 outbound
calls per run are not enough for a batch.

```bash
cd workers/engage-relay
npx wrangler login
npx wrangler secret put WORKER_SECRET        # 32+ random characters; the same value in Studio → System → Member messages → Worker shared secret
npx wrangler secret put CRON_KEY             # the site's cron key (Studio shows it), for job 1
npx wrangler secret put TERMII_API_KEY       # and TERMII_SENDER_ID
npx wrangler secret put AT_USERNAME          # and AT_API_KEY, AT_SENDER_ID (optional)
npx wrangler secret put KAPSO_API_KEY        # and KAPSO_PHONE_NUMBER_ID
npx wrangler deploy
```

Change `SITE_URL` in `wrangler.toml` for a staging site. Watch it with
`npx wrangler tail`: each minute logs `relay {"pulled":…,"sent":…,"failed":…}`.

Then set **Who sends SMS and WhatsApp** to `worker` in the Studio. To go back, set
it to `site`: anything still queued is sent by the Worker until the queue is empty,
or by the site once the five-minute lease runs out.

## The protocol

`POST /tasks/engage-worker.php`, JSON, headers `X-AV-Timestamp` (unix seconds) and
`X-AV-Signature` = hex HMAC-SHA256(`WORKER_SECRET`, timestamp + "." + raw body).
The site refuses a timestamp more than 300 s from its clock.

- `{"action":"pull","max":50}` → `{"ok":true,"jobs":[{"id","channel","to","title","text"}]}`.
  Each job is leased for five minutes.
- `{"action":"report","results":[{"id","ok","provider","error","code"}]}` → `{"ok":true,"written":n}`.
  `code` is the provider’s error code (`429`, `131049`, `131056`) when there is one.
