# ADR 0152: See a broadcast before it goes, and fixes from the member-messages audit

- **Status:** accepted, 2026-12-29.

## Context

Staff picked a template for a broadcast without seeing it, and could not see what a member would get on each channel until it went out. An audit of the member-message code then found faults that could spoil the 2027 plans: wasted AI calls, WhatsApps cut off by Meta, a way round the second approver, lists changing under approved messages, caps that missed queued sends, and results that said more than they knew.

## Decision

**Preview.** The template picked shows in full under the select. "Preview the message" (`engage_bc_preview`, POST, reads only) shows the email, the WhatsApp inside its Meta template, the SMS with its length, and the portal copy. The real sending code builds them, for the list's first member (or a sample member). The email shows in a sandboxed frame; the stop link is a placeholder, and nothing is saved or tracked.

**Fixes.**
- A member's AI-written copy is kept with their portal copy and reused. A member is skipped before any copy is built when nothing could go to them this run: quiet hours, the email limit for the run reached, or no phone for SMS and WhatsApp.
- The link goes once, tracked, at the end of the SMS and WhatsApp. Before, `{portal}` in the text sent it twice, once untracked. A long WhatsApp is cut at a word, never at its link or stop link, so the filled template stays inside Meta's 1,024 characters.
- Whoever last changed a broadcast cannot approve it, as with whoever wrote it (`edited_by`, migration 0081). A campaign is checked whole before any of it is approved.
- Changing who is on a list sends approved messages to it back for approval. A list cannot change or be removed while a message to it is going out.
- "Signed in" counts portal visits, the last sign-in and sessions, so a member who signed out still counts.
- Sends queued for the Worker count toward the weekly and daily caps. A broadcast's copy held by a cap tries again twelve hours later, not never.
- Results count members reached outside the portal, and a campaign counts each member once. A night owl's best time is 19:00, not 08:00. A link starting `//` is refused. "Has a phone" means a number that would send.

## Consequences

- Staff see what members will get before approving. A preview uses the first member on the list, so personal details in it are real; it is shown only to staff who can write broadcasts.
- A member near their cap gets the broadcast a day later rather than not at all.
- Still open, and recorded here so nobody thinks it is done:
  - building a list still costs one look-up per member;
  - recomputing levels and the member loop still read every member each run;
  - SMS carries no stop wording (WhatsApp and email do).
