# 0018 — Members give their Lead confidential feedback; a concern about a circle never reaches its Lead

- **Status:** Accepted (2026-12). Phase 6 of `docs/circle-of-influence-PLAN.md`; Batch C6 in `docs/enforcement.md`; `tests/leadfeedback.test.php`; runbook `docs/circles.md`.

## Context

A Circle Lead holds real power over five younger members: who is paired with whom, what goes in their Influence Report, the recommendation that feeds promotion. The plan asks that members can say how their Lead is doing without fear, and that a grievance never has to go through the person it is about. The Academy's own rule for instructors is "feedback, not ratings": no stars, a staff check on comments, and nothing shown until enough people answered (`lib/LearnerFeedback.php`). The safeguarding desk already keeps a concern away from anyone named in it (`lib/Safeguarding.php`).

## Decision

- **Six statements, three answers.** "My Lead listens to me", "Our sessions are well run and start on time", "My Lead treats everyone in the circle fairly", "My Lead follows up on my commitments and helps me keep them", "I feel safe and respected in this circle", "I am growing because of this circle". Each is answered Yes, Mostly or Not yet. Answers are only ever counted, never turned into a score.
- **Who and when.** An active member of a circle, about its Lead, once they have attended an Influence Session in that programme session. Open from then until 14 days after the session ends; changeable until it closes. One per member, Lead and session.
- **The Lead sees nothing until the window closes**, so they cannot watch totals move as each member answers. Then they see totals only, and only from 3 or more members; below that, only that there were too few. Never a name, a date or one member's answers.
- **An optional comment** reaches the Lead only once staff approve it, under the same rules, sorted so the order says nothing about who wrote first. Staff hide a comment that could identify its writer, is abusive or is off topic. A changed comment waits for staff again. Nobody decides feedback about themselves.
- **Safety is not held back.** Staff see, at once and whatever the threshold, how many members answered "Not yet" to feeling safe and respected. Never who. A member who answers that way is shown the way to the safeguarding desk.
- **A concern from a circle goes to the safeguarding desk with the Lead named in it**, whatever it is about (`Safeguarding::report`, source `circle`). The desk already keeps a concern from anyone named in it, so the Lead can never read it, even if they hold a safeguarding role. It can be sent without a name.
- **Other grievances** stay where they are: a member who wants another circle asks staff to move them (ADR 0015); a sanction is appealed through the conduct process, which the Lead does not decide.

## Consequences

- In a circle of three, a Lead learns the circle's totals, which three people gave. That is the threshold the plan set; a smaller circle shows nothing.
- Staff see per-Lead totals from 3 and the safety count from 1. A staff member could, with other knowledge, guess at a single "Not yet". The board says not to ask the circle who it was.
- Phase 7 can use the released totals as one input to a Lead's own promotion, never one member's answers.
