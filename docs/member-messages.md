# Member messages — runbook

- **Version:** 2026-12-08 (batch M1).
- **Owner:** the affirmation editor (named in `AV_ENGAGE_PUBLISHERS`, first). **Backup:** the second name there. Systems owns the keys and the cron; PCD owns what members experience.
- **Code:** `lib/Engage.php` (what is sent, when, to whom), `lib/EngageChannels.php` (how: portal, email, SMS, WhatsApp). **Why it is built this way:** `docs/adr/0009-member-messages-that-keep-their-promises.md`.

## What members get

| Message | When | Default |
|---|---|---|
| Today’s affirmation | Fixed at 05:00 Lagos time; on Today in the portal for everyone. Sent at the time each member chooses, in their own time zone. | Not sent until a member asks |
| Weekly digest | Built by itself on Friday; goes out Monday from 09:00 member time, **only once approved**. | On, with a one-click stop |
| Welcome series | Six messages over a new member’s first 14 days (days 0, 1, 3, 7, 10, 14), one at a time. | On, with a one-click stop |

Members change all of this in the portal: **Membership → Messages from Afrovanguard** (`portal/views/membership.php`). They can choose email, SMS or WhatsApp, pick a time, or pause everything until a date. Every email has a stop link (`portal/engage-stop.php`) that works without signing in.

## Setting it up (Systems, once)

1. **Run the schema step.** The cron does it by itself (`tasks/cron.php` runs migrations first); by hand: `php tools/migrate.php up`. It adds `engage_affirmations`, `engage_editions`, `engage_digests` and `engage_sends`.
2. **Check the cron runs** every 5–10 minutes (DEPLOY.md). Member messages go out on the cron tick; nothing is sent without it.
3. **Name two publishers** in Studio → System → Member messages → *Affirmation publishers*: the editor and the backup, by email. Two people are required: nobody approves their own declaration.
4. **SMS (optional).** Termii is usually cheapest for Nigerian numbers. Set *Termii API key*, *Termii sender ID* (approved by Termii), and *Termii base URL* from your dashboard. For a fallback, also set the Africa’s Talking username and API key, and leave *SMS provider* on `auto`: Termii is tried first, then Africa’s Talking.
5. **WhatsApp (optional).** In Kapso, create a template with two body parameters (`{{1}}` the heading, `{{2}}` the message) and get it approved by Meta. Then set *Kapso API key*, *WhatsApp phone number ID* and *WhatsApp template* (its name).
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
