# ADR 0039: Weekly reminders for a circle member's next onboarding step

- **Status:** Accepted
- **Date:** 2026-12

## Context

ADR 0037 made the five first steps read themselves from records, but only on `/coi/start/`. A member who joined a circle and then stalled heard nothing, and their Lead could not see who was stuck without asking each person.

## Decision

- **One reminder a week, for the next step only** (`CoiOnboarding::nudge()`, run by the daily cron). The email says how many of the five are done, names the next step and links to it.
- **Who is written to:** active members of an open circle who have not done all five steps. Never someone waiting for their Lead to accept them, someone on a break (ADR 0034), someone without an email address, or the Lead.
- **At most three times for the same step** (`NUDGE_MAX`). After that the email stops and the Lead takes it up in person. A new step starts its own count.
- **Every reminder is recorded** in `coi_onboarding_nudges` (migration 0025), which holds the step and the time, nothing else.
- **The Lead sees each member's progress** next to their name on `/coi/`: "Getting started 3/5 · next: Meet your COI partner". It disappears once all five are done.

## Consequences

- A member who stalls hears from the site three times at most per step, a week apart, and then from a person.
- The count of reminders is visible only through the database; staff see progress through the Lead's view.
