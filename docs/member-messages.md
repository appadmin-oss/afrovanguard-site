# Member messages — runbook

- **Version:** 2026-12-08 (batches M1 and M2).
- **Owner:** the affirmation editor (named in `AV_ENGAGE_PUBLISHERS`, first). **Backup:** the second name there. Systems owns the keys and the cron; PCD owns what members experience.
- **Code:** `lib/Engage.php` (what is sent, when, to whom), `lib/EngageChannels.php` (how: portal, email, SMS, WhatsApp), `lib/EngageLevels.php` (engagement levels), `lib/EngageLists.php` and `lib/EngageBroadcasts.php` (broadcasts to lists), `lib/EngagePersonal.php` (each member's own copy), `lib/EngageGuard.php` (provider limits), `lib/EngageAi.php` (AI help), `lib/EngageLibrary.php` + `lib/engage_messages.php` (the words and seasons), `lib/EngageWorker.php` + `workers/engage-relay/` (the Cloudflare Worker). **Why it is built this way:** ADR 0009 and ADR 0011.

## What members get

| Message | When | Default |
|---|---|---|
| Today’s affirmation | Fixed at 05:00 Lagos time; on Today in the portal for everyone. Sent at the time each member chooses, in their own time zone. | Not sent until a member asks |
| Weekly digest | Built by itself on Friday; goes out Monday from 09:00 member time, **only once approved**. | On, with a one-click stop |
| Welcome series | Six messages over a new member’s first 14 days (days 0, 1, 3, 7, 10, 14), one at a time. | On, with a one-click stop |
| Broadcasts | Written by the team for a list, approved by a second person, sent at a set time in each member’s own zone, never in quiet hours. | Portal always; other channels as each member chose |
| “We miss you” | Two gentle notes a fortnight apart when a member goes quiet. | On |

**Every copy is the member’s own.** Placeholders (`{first}`, `{centre}`, `{project}`, `{months}`, `{track}`) are filled from their record, and one true sentence about them is added: their birthday week, check-ins this month, their volunteer project, their NGV track, promises in progress, a membership milestone, or their centre. With AI set to *personalise*, the whole broadcast is rewritten for them from those facts only; a rewrite that adds a number it was not given, uses religious words, or runs long is dropped and the written copy goes.

**Seasons.** The library (`lib/engage_messages.php`) holds evergreen declarations tagged by tenet, and words for 16 seasons: New Year, Black History Month (US and UK, for the diaspora), Ramadan, both Eids, Easter, Workers’ Day, Africa Day, Children’s Day, Democracy Day, Youth Day, back to school, Independence, Christmas and the year’s end. There are no weather or school-calendar seasons (harmattan, rains, exams): they lasted months and pushed the ethos declarations out with a handful of weather lines. Every seasonal line names the movement or its ethos. Afrovanguard is not religious: festival words celebrate people and community, never faith. When nothing is approved for a day, the library supplies a declaration so Today is never empty. Each email wears the season: a coloured band, a line above the heading, and the season’s banner when `assets/engage/seasons/<key>.jpg` exists (1200×400; the prompt to make them is below).

## Engagement levels

Worked out once a day from the last 90 days (`EngageLevels`): a click or reply in a message 3 points, “I declare it” on Today, reading Today or signing in 2, checking in at a centre 5. Opens count for nothing (Apple Mail opens everything).

| Level | Who | Affirmation by email/SMS/WhatsApp | Digest | SMS + WhatsApp a week |
|---|---|---|---|---|
| New | Joined in the last 14 days | Daily | Weekly | 2 |
| Champion | 25+ points, active in the last 14 days | Daily | Weekly | 7 |
| Active | Steady | Daily | Weekly | 2 |
| At risk | Quiet 30–60 days | Mon, Wed, Fri | Weekly | 1 |
| Quiet | Quiet 60–120 days | Mondays | First Monday | 1 |
| Resting | Quiet longer, after the two “we miss you” notes | Mondays | First Monday | 1 |

Nobody is cut off. The affirmation is on Today in the portal every day for everyone.

## Limits (`EngageGuard`)

| Limit | Default | Setting |
|---|---|---|
| Quiet hours for broadcasts, welcome and “we miss you” (member’s own time) | 21:00–07:00 | *Quiet hours* |
| SMS only between (Lagos; MTN drops promotional SMS at night) | 08:00–20:00 | fixed |
| SMS a minute | 100 | *SMS: messages a minute* |
| WhatsApp: different people in 24 hours (Meta’s tier: 250, 2,000, 10,000, 100,000) | 250 | *WhatsApp: people a day* |
| WhatsApp a minute (Kapso: 100 Free, 2,000 Pro) | 100 | *WhatsApp: messages a minute* |
| Between two WhatsApp messages to one person (Meta 131056) | 6 s | fixed |
| After Meta’s per-person marketing cap (131049) | wait 24 h | fixed |
| “Too many requests” (429) from any provider | pause that channel 1 minute | fixed |

A message held by a limit waits for a later tick; nothing is dropped. A send refused for a reason that passes (429, network, 5xx) is retried up to three times. A member past their weekly SMS/WhatsApp cap still gets the portal and email copy.

## Broadcasts and lists

Studio → Member messages → **Broadcasts**: write the heading and message, pick a list, a day and a time (each member’s own, or Lagos for everyone at once) and the channels. *Suggest rewrites* gives three AI versions (clearer, shorter, warmer, bolder, or one SMS); *Suggest a time* picks the hour this list usually acts on messages and, with AI on, a day that avoids holidays and clashing events. Save it; a second person approves it. *Stop broadcast* stops it at any point.

**Lists**: rules (centres, engagement levels, NextGen Vanguards or active volunteers, joining dates) plus people added or left out by member number. Worked out again each time, so a list stays current. “All members” is built in.

## AI (off until switched on)

System → Member messages → *AI for member messages*: `off`, `assist` (drafting declarations, rework, the digest note, timing; a person approves everything) or `personalise` (also each broadcast copy, with the checks above). Every AI call goes through the AI layer (`AvRouter`), so it is metered and stops when AI is switched off for the site.

## The Cloudflare Worker

`workers/engage-relay/README.md`. It runs the site’s cron every 5 minutes, and with *Who sends SMS and WhatsApp* = `worker` it sends the SMS and WhatsApp the site queued, so a slow provider never holds up the site. The limits stay on the site. Needs Workers Paid.

## Holiday banners

One banner per season in `assets/engage/seasons/<key>.jpg` (keys in `EngageLibrary::THEMES`), 1200×400, under 200 KB. Prompt for an image model, changing the bracketed parts:

> A clean, modern editorial banner, 3:1 wide, for a pan-African youth leadership movement’s email. Theme: **[season, e.g. Christmas in Lagos]**. Flat, warm illustration with subtle texture; confident young Africans in everyday modern clothes **[doing something that fits: sharing food with neighbours / studying together / planting / celebrating with family]**; Adire- and Kente-inspired geometric patterns as a quiet border. Palette led by **[season colour, e.g. deep red #B3261E]** with gold #F3B416 accents on warm off-white. No text, no logos, no religious symbols, no flags unless the day is a national day. Generous empty space on the left third for overlaid text. Soft daylight, optimistic, dignified, not cartoonish.

## Tests (part two)

`php tests/run.php engagelevels`: levels from signals and activity (quiet members still get messages), cadence, lists (rules, added, left out), each member’s own copy, a broadcast needing a second person and going at member time, once, outside quiet hours, every provider limit and retry, tracked links that cannot be turned into an open redirect, the AI off by default and its output checked, seasons and moving holidays, no religious words in the library, the NGV escalation mailboxes, the Worker’s queue/lease/report and signatures, and the seasonal email.

Members change all of this in the portal: **Membership → Messages from Afrovanguard** (`portal/views/membership.php`). They can choose email, SMS or WhatsApp, pick a time, or pause everything until a date. Every email has a stop link (`portal/engage-stop.php`) that works without signing in.

## Setting it up (Systems, once)

1. **Run the schema step.** The cron does it by itself (`tasks/cron.php` runs migrations first); by hand: `php tools/migrate.php up`. Migrations `0002_member_engagement` and `0004_engagement_levels` add the tables.
2. **Check the cron runs** every 5–10 minutes (DEPLOY.md). Member messages go out on the cron tick; nothing is sent without it.
3. **Name two publishers** in Studio → System → Member messages → *Affirmation publishers*: the editor and the backup, by email. Two people are required: nobody approves their own declaration.
4. **SMS (optional).** Termii is usually cheapest for Nigerian numbers. Set *Termii API key*, *Termii sender ID* (approved by Termii), and *Termii base URL* from your dashboard. For a fallback, also set the Africa’s Talking username and API key, and leave *SMS provider* on `auto`: Termii is tried first, then Africa’s Talking.
5. **WhatsApp (optional).** Set *Kapso API key*, *WhatsApp phone number ID*, *WhatsApp Business Account ID* and *WhatsApp template* (its name), then press **Create the WhatsApp template** under Channels: Kapso sends it to Meta, which usually reviews it within a day. (Or create it in Kapso’s dashboard: two body parameters, `{{1}}` the heading, `{{2}}` the message, not at the very start or end.) Set *WhatsApp: people a day* to your number’s current Meta tier.
6. **Test each channel** from Studio → Member messages → Channels → *Send test message* (admins only). Send to your own phone or address. The result names the provider that carried it, or why it failed. Each test is in the audit log.

> The Africa’s Talking adapter uses their long-standing `/version1/messaging` endpoint. Send a test before relying on it; if Africa’s Talking has moved it, set *Africa’s Talking base URL*.

## The daily routine (the editor and the backup)

Studio → **Member messages**:

- The top shows **days scheduled ahead**, **the reserve**, **drafts waiting** and **days published**. Keep at least 14 days scheduled and 7 in the reserve. Below that, both publishers get one email a day until it is fixed.
- **Write a declaration:** first person, one to three sentences. Give it a day to schedule it, or leave the day empty for the reserve. Optionally link a branded card.
- **Approve:** the other publisher approves it under *Waiting for a second person*. Editing an approved declaration sends it back for approval.
- **Remove** takes a declaration out of the queue; a day already published keeps what went out.

## Each week (Friday to Monday)

1. On Friday the digest for next Monday appears under *This week’s digest*, with “Coming up”, “New on the Diary” and “Where help is needed” filled in from events, the Diary and projects.
2. Write **a note from the team** (what members read first) and check the subject.
3. **Approve digest.** It goes out on Monday from 09:00 in each member’s own time zone. If nobody approves it, it does not go out.

## When something goes wrong

| What you see | What to do |
|---|---|
| “Nothing is approved: tomorrow has no affirmation.” | Approve anything waiting, or write one and ask the backup to approve it today. Add to the reserve so this does not recur. |
| The editor is away | The backup writes and the other remaining publisher approves; the reserve covers days nobody filled. Name a temporary second publisher in System if needed. |
| SMS failures in *Last 30 days* | Read the most common failure listed. “Insufficient balance”: top up Termii (Africa’s Talking carries it meanwhile, if set). “Sender ID”: wait for or fix Termii’s approval. |
| WhatsApp failures | Usually the template: it must be approved, with exactly two body parameters, and its name must match the setting. |
| A member says they keep getting messages | Their settings are in their portal; they can pause or stop. An admin can check their sends in the audit and change nothing on their behalf without asking. |
| Days published below 100% | The cron did not run at 05:00 Lagos, or nothing was approved and the reserve was empty. Check the cron first (System → health). |

## What is measured

Studio → Member messages → *Last 30 days*: days the affirmation was published, sends and failures by message and channel, and the most common failures (`Engage::measures`). Affirmation reads, digest opens and service are measured separately: a member who only reads the declaration has a valid relationship with Afrovanguard.

## Tests

`php tests/run.php engage` covers the framework’s stress tests: the editor away, two-person approval, an edition fixed once, delivery at each member’s own time, a pause or a setting changed just before sending, the stop link, SMS falling over from Termii to Africa’s Talking, the WhatsApp template, the welcome series one step at a time, and the digest held until approved.
