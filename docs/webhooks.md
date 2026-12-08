# Webhooks & events

The site tells other systems when things happen here: domain code emits an
event (`lib/Events.php`), and the outbound webhook dispatcher
(`lib/Webhooks.php`) sends it, signed, to every endpoint subscribed to it.
Endpoints are managed in **Studio → Webhooks** (admins; every change is in the
audit trail). Tests: `tests/webhooks.test.php`.

## Setting up an endpoint (Studio)

1. **Add endpoint**: a public `https://` address and the events it wants
   (tick *All events in the catalogue*, or pick some).
2. The **signing secret** (`whsec_…`) is shown **once**, with a *Copy secret*
   button. The Studio only ever shows its last four characters after that.
3. **Send test event** posts a signed `webhook.test` at once and shows the HTTP
   code and the time it took; the row appears in *Recent deliveries*.
4. **Rotate secret** makes a new secret (shown once). For 24 hours the old one
   still signs too, in `X-AV-Signature-Previous`, so the receiver can be
   switched over without missing a delivery.
5. *Recent deliveries* lists the event, endpoint, result, HTTP code, time,
   attempts, error and next try. **Retry delivery** sends a failed, given-up or
   held one again now.
6. An endpoint that fails **10 attempts in a row** (`Webhooks::PAUSE_AFTER`) is
   **paused**: nothing more is queued for it, what was waiting is *held*, the
   Super Admins (and whoever added it) are emailed, and the trail records it.
   Fix the receiver, send a test event, then **Resume endpoint**: the held
   deliveries go out on the next run.

Where a webhook may go: `https://` only, and only to public addresses. Every
address the host name resolves to is checked; private (10/8, 172.16/12,
192.168/16, fc00::/7), loopback, link-local (169.254/16, the cloud metadata
address, fe80::/10), CGNAT, multicast and reserved ranges are refused, both
when the endpoint is saved and before every send. cURL is pinned to the
address that was checked (no DNS rebinding) and redirects are not followed.
For local development only, `AV_WEBHOOKS_ALLOW_LOCAL=1` on a non-production
host lets `http://localhost` through.

## Delivery

- **Never inside the request that emitted the event.** `Events::emit` only
  queues a row per endpoint. On PHP-FPM or LiteSpeed the rows are tried after
  the response has been sent (`fastcgi_finish_request`); everywhere else the
  scheduled jobs send them: `tasks/cron.php` (every five minutes, which runs
  `Webhooks::runQueue`), or `php db/webhooks_run.php`, or *Run queue now* in the
  Studio.
- **Short timeouts**: 3 s to connect, 8 s in all.
- **Retries** with exponential backoff and a cap: 1 min, 4 min, 16 min, 64 min,
  ~4 h, then 6 h (`backoffSeconds`), 8 attempts in all, then *Failed*. Any
  2xx is success; a 3xx is a failure (redirects are not followed).
- Only one sender gets a row (it is claimed with a 2-minute lease), so the
  post-response attempt, a cron tick and a button never send it twice.
- Delivered and failed rows are kept 30 days.
- **At least once.** A receiver that times out may get the same delivery
  again: de-duplicate on `X-AV-Event-Id` (the same for every endpoint and
  every retry of one event).

## Events

`*` means every event in this catalogue (`Events::catalog()`), never an
internal one. An endpoint can also name an event exactly, or a prefix such as
`engage.*`. Sign-in, security and settings events (`auth.*`, `security.*`,
`superadmin.*`, `member.password.*`, `settings.*`) are never sent anywhere.

| Event | When | `data` |
|---|---|---|
| `diary.published` | a Diary article is published | `slug`, `title`, `url` |
| `member.created` | an account is created (register, sign-in by code or Google, invite, admin) | `email`, `name`, `role`, `via` |
| `donation.completed` | a donation is recorded (once per reference) | `reference`, `amount`, `currency`, `campaign`, `name`, `email` |
| `contact.received` | a contact form is submitted | `reference`, `name`, `email`, `purpose`, `subject` |
| `enrollment.created` | a learner enrols in a course | `user_id`, `course_id` |
| `community.post` / `community.reply` | a community post or reply | post: `id`, `space`, `author_id`, `excerpt`; reply: `id`, `post_id`, `author_id` |
| `member.level.changed` | a member moves level | `user_id`, `level`, `from`, `by` |
| `mentorship.requested` / `.accepted` / `.declined` / `.assigned` | mentorship requests and pairings | `id`, `mentor_id`, `mentee_id` |
| `mentorship.session_scheduled` | a mentorship session is booked | `mentorship_id`, `at` |
| `meeting.scheduled` | a meeting is scheduled | `id`, `by`, `at` |
| `minutes.published` | meeting minutes are published | `meeting`, `occurrence`, `minutes` |
| `content.published` | Studio content goes live | `ref`, `by`, `revision` |
| `ngv.application` | a NextGen Vanguard application | `id` |
| `summit.registration` | a summit seat is claimed | `id`, `edition` |
| `engage.affirmation.published` | the day's affirmation is published | see below |
| `engage.digest.sent` | the weekly digest has gone out | see below |
| `engage.broadcast.sent` | a broadcast to members has finished sending | see below |
| `engage.message.failed` | a message to a member failed for good on a channel | see below |
| `webhook.test` | *Send test event* in the Studio (sent to that endpoint only) | `message`, `endpoint_id` |

Member messages (`lib/Engage.php`, `docs/member-messages.md`). These carry ids,
never a member's email or phone number:

```json
{ "event": "engage.affirmation.published", "data": { "affirmation_id": 42, "day": "2026-12-08", "source": "scheduled", "body": "…", "card_url": "https://…" } }
{ "event": "engage.digest.sent", "data": { "digest_id": 7, "week": "2026-12-07", "subject": "…", "recipients": 1180, "sent_at": "2026-12-07 08:00:12" } }
{ "event": "engage.broadcast.sent", "data": { "id": 12, "title": "…", "sends": 1180 } }
{ "event": "engage.message.failed", "data": { "kind": "affirm", "ref": "2026-12-08", "member_id": 311, "channel": "sms", "provider": "termii", "error": "…" } }
```

`kind` is the kind of message (`affirm`, `digest`, `onboard`, `bcast`, `winback`); `source` is `scheduled`, `reserve` or `library`; `week` is the Monday it went out, and `sent_at` is UTC;
`channel` is `email`, `sms`, `whatsapp` or `portal`; `provider` is the
service that refused it. `engage.message.failed` is sent only when a send has
failed for good, not on each retry. The Engage code queues these with
`Webhooks::dispatch($event, $data)` directly; the envelope is the same.

Add other in-process listeners (Slack, a digest mailer, analytics) without
touching domain code: `Events::on('diary.published', fn($payload) => …)`.

## Request format

`POST`, `Content-Type: application/json`, headers:

| Header | Value |
|---|---|
| `X-AV-Event` | the event name |
| `X-AV-Event-Id` | the event's id (`evt_…`), the same as `id` in the body |
| `X-AV-Delivery` | this delivery's number (one per endpoint) |
| `X-AV-Timestamp` | unix seconds when this attempt was signed |
| `X-AV-Signature` | `sha256=` + hex HMAC-SHA256 of `"{X-AV-Timestamp}.{raw body}"`, keyed with the endpoint's secret |
| `X-AV-Signature-Previous` | the same with the previous secret, for 24 hours after a rotation |

Body (the envelope):

```json
{
  "id": "evt_3f9c0a1b2c3d4e5f60718293",
  "event": "diary.published",
  "created_at": "2026-12-08T12:00:00+00:00",
  "site": "https://afrovanguard.org.ng",
  "data": { "slug": "…", "title": "…" },
  "at": "2026-12-08T12:00:00+00:00"
}
```

`at` repeats `created_at` for receivers written before December 2026.

## Verifying a delivery

1. Read the **raw** body, before any JSON parsing.
2. Refuse a timestamp more than **5 minutes** from your clock (replay).
3. Compute `sha256=` + HMAC-SHA256(`timestamp + "." + rawBody`, secret) and
   compare with `X-AV-Signature` in constant time. While rotating, also accept
   a match on `X-AV-Signature-Previous`.
4. De-duplicate on `X-AV-Event-Id`, then answer `2xx` quickly and do the work
   afterwards (8 seconds is the limit).

PHP:

```php
$raw = file_get_contents('php://input');
$ts  = $_SERVER['HTTP_X_AV_TIMESTAMP'] ?? '';
$sig = $_SERVER['HTTP_X_AV_SIGNATURE'] ?? '';
$secret = getenv('AFROVANGUARD_WEBHOOK_SECRET');

$fresh = ctype_digit($ts) && abs(time() - (int) $ts) <= 300;
$want  = 'sha256=' . hash_hmac('sha256', $ts . '.' . $raw, $secret);
if (!$fresh || !hash_equals($want, $sig)) { http_response_code(401); exit; }

$event = json_decode($raw, true);   // ['id' => 'evt_…', 'event' => …, 'data' => […]]
http_response_code(204);
```

Node (Express; keep the raw body):

```js
const crypto = require('crypto');
app.post('/hooks/afrovanguard', express.raw({ type: 'application/json' }), (req, res) => {
  const ts = req.get('X-AV-Timestamp') || '';
  const sig = req.get('X-AV-Signature') || '';
  const want = 'sha256=' + crypto.createHmac('sha256', process.env.AFROVANGUARD_WEBHOOK_SECRET)
    .update(ts + '.' + req.body).digest('hex');
  const fresh = /^\d+$/.test(ts) && Math.abs(Date.now() / 1000 - Number(ts)) <= 300;
  const same = sig.length === want.length && crypto.timingSafeEqual(Buffer.from(sig), Buffer.from(want));
  if (!fresh || !same) return res.sendStatus(401);
  const event = JSON.parse(req.body.toString('utf8'));
  res.sendStatus(204);
});
```

`Webhooks::sign()` and `Webhooks::verify()` are the reference, and the tests
check the PHP snippet's arithmetic against them.

## Tables

`webhook_endpoints` (url, secret, events, enabled, previous secret and until
when, consecutive failures, paused at/why, last success/failure, created by)
and `webhook_deliveries` (event, payload, status `pending | sending | success |
failed | dead | held`, attempts, last code, last error, duration, next attempt,
test flag). The schema is in `db/migrations/0001_baseline.main.sql` and
`0003_webhook_safety`; `Webhooks::ensure()` matches it.

## The INBOUND payment webhook (Paystack)

Everything above is outbound — this site telling other systems what happened.
The payment gateway's webhook goes the other way, and it is the one address
the money arrives at.

**A gateway posts to ONE URL.** This site has two money routes, and each used
to understand only its own kind:

| Address | Understood | Did to everything else |
|---|---|---|
| `/academy/pay.php` | courses, dues | treated *any* charge carrying a plan as a dues renewal, so a recurring **donation** bought somebody a month of membership; donations were never recorded |
| `/process-donation.php` | donations, NGV fees | filed everything else as a **donation** — a dues or course charge went onto a campaign total, could appear on the public donor wall, and left the learner unenrolled |

Which one was live depended on the Paystack dashboard, and nothing in the code
said which. **Both now hand the event to `lib/PaymentWebhook::handle()`**, so
either address is correct and the same event does the same thing at both.

### How the kind is decided

`PaymentWebhook::classify()` is pure — the event and three facts in, a kind
and the reason for it out (the reason is logged, so "why did this charge go
there" is answerable without a reproduction). The order is not arbitrary:

| # | Signal | Kind | Owner |
|---|---|---|---|
| 1 | `subscription.*` event | `subscription` | `Appeals` |
| 2 | `metadata.ngv_member` | `ngv` | `NgvLedger::payOnline` (naira only) |
| 3 | a `payments` row for the reference | `lms` | `LmsRepository::finalizePayment` — a course, or dues bought from the portal, **including the first charge of a dues subscription** |
| 4 | the plan is `AV_DUES_PLAN_CODE` | `dues_renewal` | a `payments` row, then the same `finalizePayment` |
| 5 | anything else | `donation` | `Donations::recordCharge` |

The reference is the strongest signal because we created the row. The dues
plan is a **positive** signal, not "has a plan" — that was the academy route's
bug. And the donation is the **fallback**: money whose owner cannot be named
is recorded as given, never granted as bought.

### What a renewal does now

A later charge on the dues subscription has no local `payments` row — the
gateway raised it on its own schedule. It used to call
`grantMembershipByEmail()` and add a month: no de-duplication (every
redelivery added another), no amount or currency check (a subscription still
running at last year's price bought a month at today's), no `payments` row
(renewal money was missing from every dues total and from the member's own
history) and no audit. The renewal now **writes the row, keyed on the
gateway's reference**, and goes through `finalizePayment` like every other
dues charge:

- `payments.reference` is UNIQUE, so a redelivered webhook cannot insert a
  second row, and `finalizePayment` is idempotent on the one that is there;
- the amount is checked against **today's** `Membership::price(1)`. Short is
  refused, left recorded as `pending`, and written to the trail as
  `dues_renewal_short` — a subscription on an old price keeps arriving every
  month until somebody reissues it, so it is said out loud rather than left
  in an error log;
- a currency other than NGN, and an address with no account, are both
  answered **200** (a retry cannot fix either) and logged to reconcile by
  hand;
- `grantMembershipByEmail()` has been removed rather than left unused: an
  email and a number were all it took to call it.

### Donations are de-duplicated in a table, not in the file

`donations.json` keeps only the newest 500 donations, and the duplicate check
walked that list — so a webhook redelivered for an older reference (Paystack
retries for days; a restored backup replays everything) was counted again,
moving the campaign total and the donor count with it. The reference is now
claimed in `donation_refs`, whose PRIMARY KEY does the work: two webhooks
arriving at once both try the insert and exactly one succeeds. The file is the
display; the table is the ledger.

### Answering the gateway

`200` means "we have it, stop retrying". `500` is only for a failure a retry
could fix — answering 200 to a failure told Paystack it was delivered, and the
payment went silently missing.

### Setting it up

One URL in the Paystack dashboard; either of the two works. Set
`AV_DUES_PLAN_CODE` to the dues plan if the deployment offers auto-renewing
monthly dues — without it, a charge on any plan is a donation, which is the
safe direction. Tests: `tests/paywebhook.test.php` (the kinds, a renewal end
to end, and both addresses driven over HTTP with a real signature).
