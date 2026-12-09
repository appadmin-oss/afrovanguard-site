# 0017 — The Influence Report is written together, counted from records, and never scored

- **Status:** Accepted (2026-12). Phase 5 of `docs/circle-of-influence-PLAN.md`; Batch C5 in `docs/enforcement.md`; `tests/influencereports.test.php`; runbook `docs/circles.md`.

## Context

The framework asks for a quarterly report on each member, with an Influence Index scored per value. Leadership has not approved a scoring method, so the plan rules out the Index for now. The report also needs to be fair to the member: the framework gives them a chance to correct facts before it is final. Leadership asked for the report to be collaborative and modern rather than a form the Lead fills in alone.

## Decision

- **One report per member per programme session**, using the dates CACENTRE sends (`ProgrammeSessions`), not calendar quarters. Unique on (member, session).
- **Opened by the Lead or by the cron.** The Lead can start reports for their circle once a session has begun; the daily cron opens drafts for the most recent session that ended in the last 30 days, for every active member of an open circle.
- **Each person writes only their own part:**
  - the member: a reflection, and evidence for any of the seven values in their own words;
  - the Lead: an assessment, evidence per value, and one of three recommendations (keep growing at this level, ready to be considered for the next level, needs extra support next session);
  - each current accountability partner: one short note of what they saw, which they can update. A partner sees nothing else of the report.
- **Facts come from records**, over the session's dates: Influence Sessions attended or missed, circle commitments kept, missed or open, partner check-ins received and given, the member's territories, journal entries the member shared with the Lead or as a story, and training finished. **Private journal entries are never counted, not even as a number.**
- **No score, percentage or index anywhere.** Each value shows evidence side by side, from the member and the Lead.
- **The member and the Lead talk in one thread on the report.** Staff do not read it unless a correction is raised.
- **Review:** the Lead sends the report when the assessment and recommendation are written. The facts are frozen at that moment, and the member has 14 days. A correction is a thread message marked as such; it notifies the Lead and staff, and holds the report open until the Lead or staff resolve it with a note, which counts the facts again. The report is final when the member agrees, or when 14 days pass with no open correction. A final report cannot be edited.
- **A partner loses access** when they or the member leave the circle the report belongs to. A new circle's partners never see an old report.

## Consequences

- A Lead who never sends a report leaves it as a draft; staff see the counts in Studio > Mentorship > Circles and follow up.
- The recommendation feeds Phase 7 (the promotion path) as one input, never as a decision.
- If leadership later approves an Influence Index, it would be a new field added from records; the evidence and the thread stay as they are.
