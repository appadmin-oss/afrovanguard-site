# 0019 — The promotion path: the Lead nominates, someone outside the circle assesses, the committee decides

- **Status:** Accepted (2026-12). Phase 7 of `docs/circle-of-influence-PLAN.md`; Batch C7 in `docs/enforcement.md`; `tests/leadershippath.test.php`; runbook `docs/circles.md`.

## Context

The framework sets out eight stages from member to Lead (formation, evaluation, nomination, leadership assessment, training, certification and promotion, deployment, continuous development) and asks for a recommendation from the Circle Lead plus an independent reviewer before promotion (§8, §10). The site already promotes through the committee, two people: one recommends with the evidence, a different one assesses and changes the level (`QuestDesk::recommend` and `promote`, Constitution Art. V §3). The framework also says its numbers are recommendations and that "numerical targets alone must not guarantee promotion".

## Decision

- **The journey is read from records.** "My leadership journey" on `/mentorship/` shows the eight stages for any member in a circle or leading one. Each is worked out from circle places, attendance, final Influence Reports, nominations, certificates and the circles a person leads. Nobody types a stage in. Stages count in order: one is done only when every stage before it is.
- **The framework's numbers are guides, not gates.** Two final reports, 85% attendance and 80% of commitments kept are shown beside the facts to the member, the reviewer and the committee. None of them blocks or triggers anything.
- **Only the member's own Circle Lead nominates**, one level up, and only when the member's latest final Influence Report says "Ready to be considered for the next level". The Lead writes why. One nomination at a time; the Lead may withdraw it until it reaches the committee.
- **An independent reviewer comes next.** The committee names someone outside the member's circle chain: not the member, anyone in their circle, the nominating Lead or any Lead above that Lead up the circles. The reviewer must already hold the level the member is nominated for. They assess in practice and write what they found. "Not yet" ends the nomination; the member and Lead are told, and the Lead may nominate again later. Members and Leads never see who the reviewer is or what they wrote.
- **The committee decides as it always has.** A supported nomination is put to the committee by someone who took no part in it, as a normal `QuestDesk` recommendation carrying the Lead's statement, the reviewer's finding and the record counts. A different committee member assesses it and promotes or declines. A declined member can ask for a review as before (Art. V §4).
- **Required training is checked when the level changes.** The committee or a superadmin names Academy courses for each level. `QuestDesk::promote`, and a review that promotes after all, refuse while any of them is unfinished. The recommendation stays open, so the promotion goes through once the courses are done.
- **Deployment fills a circle from people waiting.** For a promoted nominee, the committee opens a circle led by them at the level below theirs and places members waiting for a circle there, oldest account first, up to the circle size. Leads never recruit their own members (ADR 0013). Their mentor profile must be approved first, like any Lead. They keep their own place in their old circle until staff find them one led from a level above.

## Consequences

- A member can reach the committee only through the Lead who sees them every week, and only with an outside view, so a Lead cannot promote a favourite alone and a member is not held back by one person's opinion of them.
- The existing committee queue still works for people outside circles; nominations sit beside it under Promotions on the compliance desk.
- With few people at the higher levels, finding a reviewer outside the chain may be hard. The desk lists only eligible people; if it lists none, the committee must wait or ask leadership.
- The training list is empty until the committee fills it, so nothing is required by default.

## Addendum, 2026-12-14 (code review)

Deploying a promoted Lead ends their place in their old circle (`Circles::endOutgrownPlace`): that circle is for the level they have left, and its Lead may now be their peer. The board then flags them until staff give them a place in a circle led from above. The journey still counts the Formation stage as done for a promoted Lead.
