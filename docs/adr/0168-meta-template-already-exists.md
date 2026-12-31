# ADR 0168: a template Meta already has is not a failure

- **Status:** Accepted
- **Date:** 2026-12-31

## Context

"Send all templates to Meta" showed `av_circle_seat` as *Not sent: HTTP 400: There is already English content for this template.* Meta already held the template in English, either from an earlier press whose answer was lost or because it was made in Kapso. The Studio still had no status for it. Because the circle invitation's button is only used once the template is `APPROVED` in our records, the button would never be used, even after Meta approved the template.

## Decision

When Meta answers "already … content for this template" or "already exists", `EngageTemplates::submitAllToMeta` asks Meta for its list of templates once, using `EngageChannels::templateStatuses`, and records Meta's own status and reason for that name. It counts the template as already there, not as failed.

If Meta says it exists but doesn't list it, the template stays `NOT_SENT` with the reason, as before.

## Consequences

- Pressing the button again fixes the record.
- If our wording changed after Meta approved the old one, Meta keeps the old wording under that name. A new wording needs a new template name.

## Amendment: the reason beside the count

The Studio's "Last 30 days" table now has a **Commonest reason** column. For each message type and channel it shows the commonest failure, with Meta's code in words where there is one (from `EngageChannels::WA_CODES`). Staff no longer need to find a separate button to see why sends fail.
