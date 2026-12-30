# ADR 0159: The circle invitation is tailored to the member

- **Status:** accepted, 2026-12-30.

## Context

Leadership asked for the invitation (ADR 0158) to be tailored to each member.

## Decision

`Engage::coiInvite($uid, $day, $ctx)` uses the member's own record from `EngagePersonal::context`:

- **The opening fits the member.**
  - In their birthday week: "Happy birthday week, Mr. Babatunde!"
  - A new member: "Welcome to Afrovanguard, …!"
  - A member who has gone quiet (at risk, dormant, sunset): "We've missed you, …!"
  - The plain "Name," opening is replaced, so the name appears once.
- **Their goal.** When they have an open goal, its next step is named: "Your next step, "Finish my business plan", gets easier with people asking how it went." The goal is private. It goes only in the member's own message, as for other member messages (ADR 0091).
- **Their work picks the circle.** Circles whose focus words appear in the member's goal step, volunteer project or NGV track are offered first. The message then says "Its focus is close to what you're working on." When none match, circles rotate by day as before.
- The hooks from ADR 0158 (project, track, months) remain, after the goal step.

## Consequences

- Still no AI call and no invented facts.
- `$ctx` can be passed in, so tests can check each case without building goals, projects and NGV records.
