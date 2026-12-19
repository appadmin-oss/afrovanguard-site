# ADR 0064: The member's and the institution's dashboards, read from the records

- **Status:** Accepted
- **Date:** 2026-12
- **Context document:** the 2027 framework (sections 16 and 16.1)

## Context

The framework asks for two dashboards:

- **"My Afrovanguard"** for each member: profile, goals, cycles, roles, tasks, achievements, learning, opportunities, Daily Alignment and community updates.
- **An institutional view** for the leadership.

Every figure they need already exists in the spine (ADR 0060) and in ADRs 0061–0063. A dashboard that kept its own copies would drift from those records.

## Decision

- **`lib/PeopleDashboard.php`** owns no table and writes nothing.
  - Each source is read only where it exists on the install. A missing table shows as a zero, never an error.
- **`member($uid)`** returns ten tiles. Each tile has a value, a one-line hint and a link to its portal section, and is flagged when it needs the member's attention: an overdue task, an invitation waiting, no goals yet, a profile under 60%, or today not yet affirmed.
  - The Today view shows the tiles to organisation members.
  - A tile links only where that section is visible to the member.
- **`institution()`** returns counts only, never a name, a goal, a task title, a role title or an email. Tests check all five. It covers:
  - members by status and new registrations;
  - roles by department and by project, people with nobody to report to, and vacant directory roles;
  - cycles;
  - goals by area;
  - opportunities and sign-ups;
  - task completion, overdue tasks and the on-time rate;
  - training;
  - volunteering;
  - affirmations this week.
- **Where staff see it:** Studio → People → *People dashboard*, `$managementOnly`, read-only.

## Consequences

- Department-scoped dashboards and department-scoped Studio access were not chosen. They would need their own ADR.
- Tests: `peopledashboard` (39). Mutations: 13 of 13 caught.
