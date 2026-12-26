# 0131: The engagement board: every member's journey steps and use of the portal, on one screen

- **Status:** Accepted (2026-12-26)

## Context

The owner asked: "Where and how can we see the level of engagement of people? Like what they've done on the portal." Each member's activity was already recorded, but staff could only see it one member at a time, in the member drawer: visits from `MemberVisits` (ADR 0098 era), tasks and gate visits. The twelve journey steps (ADR 0125) were shown only to the member. The People desk covers the team directory, not members, and the holiday gift report covers only the campaign.

## Decision

The Studio gets **People → Engagement board** (`lib/EngagementBoard.php`; actions `engagement_board` and `engagement_export`).

- **Who is on it:** active accounts that count as members (`LmsAuth::isOrgMember`). Learners and suspended accounts are left off.
- **Per member:**
  - the twelve journey steps, from `MemberJourney::done`: each step counts only when its proving record exists;
  - the next step not yet done;
  - days on the site and pages in the last 30 days;
  - when they were last seen: from visits, else the last sign-in;
  - their standing: active (within 30 days), quiet (31–90), gone quiet (over 90), never seen.
- **Totals for every member**, whatever the filter:
  - members by standing;
  - steps done on average;
  - all steps done, and no step yet;
  - per step, how many have done it, so stalls show. Clicking a step lists those who have not done it.
- **Filters:** centre, level, standing, a step not done, part of a name.
- **Sorts:**
  - "needs a nudge" (the default): those who still come but are stuck first, then the quiet, fewest steps first;
  - most steps, seen most recently, most days, name.
- **Each row** opens the member drawer with the full Activity.
- **CSV export** of the filtered list, one column per step, formula-safe.
- **Guards:**
  - management-only (it names members with their activity, like the member desk);
  - every export is audited before the file is sent.
- **No score and no ranking value:** only counts.

## Consequences

- It reads only. It computes the journey for every member on each load. That is fine for hundreds of members. Thousands would want a cache.
- Steps come from records, so a member who did something the site does not record (for example a task done offline) shows it as not done until staff record it.
