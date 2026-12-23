# 0105: Volunteer of the Month is a recent pick or nobody

- **Status:** Accepted
- **Date:** 2026-12-23

## Context

`av_votm()` showed this month's pick, or else the most recent pick of any age. No one had been picked since November 2017, so the People page, the profile badge and the API still crowned that pick in December 2026. The owner noticed it.

## Decision

- **Who is "Volunteer of the Month":** only this month's pick, or failing that last month's. Last month's counts because a pick is often announced after its month ends.
- **When there is no recent pick, nobody is shown.**
  - The homepage section stays hidden.
  - The People page shows no strip.
  - No profile carries the badge.
- **Older picks are history.** They stay on the person's own record, in their timeline and in "Member since" (ADR 0103), dated to their month.

## Consequences

Studio staff need to record a pick each month for the highlight to appear. The test is in `peopledirectory`.
