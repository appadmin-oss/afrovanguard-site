# ADR 0046: Certificates wait for completion; presentation scoring judges every criterion; Partners are past members

- **Status:** Accepted
- **Date:** 2026-12

## Context

The owner reported two faults in the Academy presentations: "certificates are given before completion", and "the overall scoring structure is not smart enough".

- `LmsRepository::courseworkMet()` returned early when a course had graded items. A learner who passed the quizzes and assignments, but had not finished every lesson, was certified.
- A panel agreed one overall percentage. A presenter could pass on the total while failing one criterion outright. A single outlying panellist moved the starting score. Two sheets with equal totals but opposite judgements looked like "agreement".

The owner also asked for Partners on the People page ("we consider partners as past members") and on project pages ("those that actually partnered").

## Decision

- **Completion first.** A certificate needs a complete course, every lesson finished, before graded standing or the panel is considered. `issueCertificate()` checks this itself, so no caller can skip it.
- **Per-criterion floor.** `PanelReview::CRITERION_FLOOR = 40`. A presentation passes only if the agreed score reaches the pass mark and no criterion's panel mean is below 40% of its points. The result names each criterion below the floor.
- **Median start.** With three or more panellists, the suggested agreed score is the median, not the mean, so one outlier does not move it. With fewer panellists, it is the mean.
- **Reasons for outliers.** An agreed score outside the panellists' range, or any criterion the panel split on, needs a written note. A split is a spread greater than max(2 × threshold, 25) points.
- **Partners = past members.** The People page has a Partners group (body `partners`). Staff place people there, and a role beginning "Former …"/"Ex-…" or containing "past member"/"alumni" is placed there without a body set. Each partner card lists the published projects they partnered on, matched by name.
- **Project partners from published records only.** An initiative's page lists the partners named on its published, not archived, project records. Nothing is listed from records under review, returned or withdrawn.

## Consequences

- Learners certified before this change keep their certificates. Only new issues are gated.
- The 40% floor and median are policy constants. Changing them changes who passes.
- People are matched to project partners by name, with case, accents and spacing ignored. Two people with the same name would share a project list.
- The project pages have a new layout: a sticky section nav, at-a-glance stats, the team, partners, and how to join. Published records stay the only source for counts and partners.

## Amendment (2026-12, batch P38)

Partners remain people whose time with Afrovanguard has ended. The pages do not describe them that way: no "past member", "former member" or "from outside" in public text. A partner is shown simply as "Partner", among "people whose work with Afrovanguard keeps making a difference". An "Also a partner" flag for current members was tried and reverted.

## Amendment (2026-12, batch P40)

The People page's Partners and the partners on project pages are kept apart. Project partners are the real partners named on published records. People-page Partners are people whose time with Afrovanguard has ended. Neither is matched to the other by name: the People page no longer lists "projects partnered on", and project pages no longer link a partner to a People profile.
