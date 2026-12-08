# 0011 — Engagement levels, provider limits and a copy for each member

- **Status:** Accepted (2026-12). Batch M2 in `docs/enforcement.md`; how to run it: `docs/member-messages.md`.

## Context

Batch M1 sent the same words to everyone, on the channels they chose, with no idea who was reading and no protection against provider limits. Afrovanguard asked for messages that are tailored to each person (not only their name), timed for seasons, sent to lists the team can change, paced by how engaged each member is, careful with SMS and WhatsApp limits, helped by AI, and partly run off the website by a Cloudflare Worker. Afrovanguard is not religious, and nobody should stop getting messages for being quiet.

## Decision

- **Levels from behaviour, not opens.** `EngageLevels` scores the last 90 days: clicks and replies 3, “I declare it”, reading Today and signing in 2, a centre check-in 5. Opens are ignored (Apple Mail Privacy Protection opens everything). Six levels (New, Champion, Active, At risk, Quiet, Resting) change only how often email/SMS/WhatsApp carry the affirmation and the digest, and the weekly SMS/WhatsApp cap. The portal has everything every day for everyone. Quiet members get two “we miss you” notes, then a monthly rhythm; nobody is removed.
- **Limits are checked where the data is.** `EngageGuard` runs before every send on the site, in both delivery modes, against the send log itself: quiet hours, the SMS window (08:00–20:00 Lagos), each member’s weekly cap, WhatsApp’s daily tier, per-minute rates, Meta’s 6-second and 24-hour rules, and a one-minute pause after any 429. Held messages wait; only passing failures are retried, three times at most.
- **Personal by facts, checked.** `EngagePersonal` reads a small set of true facts (centre, months, project, track, check-ins, promises, birthday week) and adds one sentence chosen from them. AI personalising is opt-in (`AV_ENGAGE_AI=personalise`), sees only those facts, and its output is refused if it adds a number, uses religious or banned words, keeps a placeholder or runs long; the written copy then goes.
- **Two people for every broadcast**, as for declarations. Lists are rules plus named exceptions, worked out at send time.
- **AI suggests, people decide.** Drafts land as drafts; rewrites and times are suggestions; all of it through `AvRouter`.
- **The Worker carries, the site decides.** With `AV_ENGAGE_DELIVERY=worker` the site queues SMS/WhatsApp after the guard; the Worker leases, sends and reports over HMAC-signed calls. The Worker can also run the site’s cron.
- **Seasons in the library, not in code paths.** `lib/engage_messages.php` holds the words; `EngageLibrary` finds the season (fixed or moving dates, correctable) and dresses the email.

## Consequences

- Members who act more hear from Afrovanguard more; quiet members are not pushed away by volume.
- A big broadcast cannot exceed a provider’s limit or reach someone at night; it takes longer instead.
- A mail scanner that follows links can raise a member’s level a little; it can never lower it.
- AI costs and risks stay off until someone turns them on, and a bad AI line never reaches a member.
- Two copies of the provider calls exist (PHP and the Worker’s JS); the provider tests cover the PHP side and the README documents the protocol.
