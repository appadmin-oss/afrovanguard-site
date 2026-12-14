# 0025 — AI on People profiles: a bio draft the person approves, and the assistants know the public team

- **Status:** Accepted (2026-12). Batch P6 in `docs/enforcement.md`; `lib/ProfileAi.php`; `tests/profileai.test.php`.

## Context

People profiles fill themselves in from the record (ADR 0023), but most have no bio. Until now only staff could write a bio, in the Studio.

Chioma (the site guide) and AvBot (the community bot) are given a brief of current facts (`lib/AiKnowledge.php`). That brief said nothing about who holds which post. `AiKnowledge` already listened for a `people.updated` event, but nothing sent it.

## Decision

1. **Members write their own bio.** The portal's "Your People profile" card has a bio box and a "Save my bio" button (`av_team_set_bio`).
   - It changes only the person's own row. The address comes from the session.
   - The request needs a CSRF token, is rate-limited and is written to the audit log.
   - Plain text only, at most 1,200 characters, and no links. Links go in the social links instead.

2. **AI writes a first draft; the person decides.** "Draft my bio with AI" (`ProfileAi::draftBio`) fills the box and saves nothing. The person edits it and saves it themselves.
   - **What the draft may use:** only what the profile already shows:
     - post and where it sits;
     - location;
     - member since;
     - the record (counts and the dated journey), and only when the profile shows it.
   - **What it never uses:**
     - the record of someone who hid their activity, or of anyone under 18;
     - an email address;
     - a task title.
   - **The person's notes:** they may type notes, which the prompt marks as data, not instructions.
   - **Checks before the person sees the draft.** It is refused if:
     - it fails the house checks (`EngageAi::clean`: no links, no religious or stock AI words, no dashes);
     - it does not name them;
     - it contains any number that the facts or their notes did not give.
   - **Cost:** six drafts an hour per person; every draft is logged. It runs on the `reason` job class through `AvRouter`, so the Studio rule `ai.enabled` switches it off. With no provider, the button is hidden.

3. **The assistants know the public team.** `ProfileAi::teamBlock` adds "THE TEAM" to the brief. It lists each person's name, post, where the post sits and profile link, in constitutional order, under its own 2,400-character budget.
   - **Who is listed:** only people on the public People page. Nobody under 18.
   - **What is left out:** emails, phone numbers, birthdays, bios and taglines. Names and posts are flattened to one line, so a name cannot add a line of its own to the prompt.
   - **Rules in the block:** never give contact details or age, and do not guess at a post that is not listed.

4. **Changes reach the assistants.** These now call `av_team_changed()`, which emits `people.updated`; `AiKnowledge` then rebuilds the brief:
   - every Studio save or delete;
   - opting in or out of the People page;
   - saving a bio;
   - the team register import.

## Consequences

- A member can publish their own bio without review, as they already could with their social links. Staff can still edit or clear it in the Studio, and every change is in the audit log.
- The number check is strict. A draft that says "two projects" passes, and one that says "2 projects" passes only when 2 is in the facts.
- The brief grows by up to about 2.5 KB. The team is cut off at the budget, with "…and N more on /people/".

## Alternatives considered

- **Bios in the brief:** they are written by members, so they would bring other people's text into every assistant prompt. Names and posts are enough to answer "who leads X?", and the profile link carries the rest.
- **Saving the draft straight to the profile:** a model's words would go out under a person's name without them reading it.
- **Staff approval for every bio:** this adds a queue for something the person owns. The audit log and the Studio cover misuse.
