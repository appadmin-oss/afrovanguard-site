# ADR 0048: Partnership enquiries go through a form and a Studio inbox, not a mailbox

- **Status:** Accepted
- **Date:** 2026-12

## Context

The partners page asked organisations to email info@. Enquiries landed in a shared mailbox with no owner, no due date and no record of what was said. Nobody could see from the Studio how many were waiting. The owner asked for "a partnership dir to contact instead of people sending in email", and chose a form with a Studio inbox.

## Decision

- Every partnership call to action points to `/partner/`, a form. No partner `mailto:` link stays on the site.
- Each enquiry is stored (`partner_enquiries`), given a reference and put on an owned queue (`partners`) with a five-day target, shown on Today.
- Staff reply from the Studio. The email is sent by the site with replies going to the team, and the reply is kept on the enquiry's log. A failed send records nothing.
- Statuses: new, talking, agreed, declined, closed. Declining or closing needs a reason.
- Staff cannot act on an enquiry sent from their own email.
- The team is alerted by email (`PARTNERS_NOTIFY_EMAIL`, default info@), so the mailbox still hears of each enquiry, but the Studio holds the record.

## Consequences

- Putting a `mailto:` back would bypass the queue and the record; `partnerships` tests fail if one returns.
- Staff can also add a project in the Studio and name its lead, so a partnership that becomes a project needs no member to start it.
