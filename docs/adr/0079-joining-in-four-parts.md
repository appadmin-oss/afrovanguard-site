# ADR 0079: Joining in four parts: a profession from a list, time and skills, a goal with steps, a role and a project

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** ADR 0030 (everyone gives a profile on joining), ADR 0060 (My growth: aspirations and member details).

## Context

The joining step asked for a typed profession, a location, a few lines and a phone. The owner asked for:

1. "Yes, they should and also make it generic, yet understandable. NO other" (professions as a list).
2. "Both roles and project. A member may also propose a project idea and select a project to volunteer for and sticks to it throughout a session."
3. Onboarding that learns what Afrovanguard needs "to celebrate them, grow them and ensure a tailored experience", and that asks for their goals and helps them reach it "automatedly", with "all free effective resources".

Most of what the owner wanted to know was already kept (ADR 0060): skills, interests, days and hours, education, a member's own goals. It was only asked for later, under My growth, so most members never gave it.

## Decision

- **Four parts, one screen each** (`lib/MemberOnboarding.php`, `portal/setup-step.php`): About you, Your time and skills, Your goal, How you will serve. A learner gives the first part only. Everything is sent once and checked in full before anything is saved; a refusal names the part to fix.
- **Profession** comes from `MemberSetup::PROFESSIONS`, 19 broad lines and no "Other". A profile typed before the list still counts as complete, and the People page keeps its own wording: the list only fills an empty one there, and only a list value flows back.
- **Time and skills** reuse `MemberDetails`. The part can be skipped, because consent under the NDPA must be free.
- **Goal**: one aspiration (`Aspirations`, private by default) is turned into four to six dated steps by `lib/GoalCoach.php`:
  - Each step has a "done when" line and, where one fits, a resource from `GoalCoach::FREE`, a fixed list of free courses and services plus Afrovanguard's own (Academy, mentors, Career Hub).
  - The AI may write the steps but may only point at that list; a step with a link in it is dropped, an unknown resource is cleared, and too few good steps fall back to a plan by kind of goal.
  - Steps fall on the days the member gives time, never on a Sunday when they gave none.
  - One bell on the day a step is due, one more three days late, never more than one a day. Re-planning is once a week.
  - My growth shows the next step only; the rest fold away.
- **Role and project** (`lib/MemberPicks.php`):
  - Only roles that carry no authority are offered; a lead or coordinator is appointed by staff.
  - One role request at a time, changeable while it waits, locked once confirmed.
  - The project is for the programme session on now (else the next); it holds until the session ends unless staff decline it. NGG's projects are not offered.
  - Up to three project ideas waiting at a time.
  - Staff confirm or decline in Studio → Members → Approvals. Confirming a role appoints; confirming a project places. A decline needs a reason the member sees. Nobody decides their own request. Every pick and decision is audited, and the member hears back in their bell.
  - Members who joined before this pick under My growth → How I serve.

## Not done

- **Birthdays** stay recorded by the office (ADR on `lib/Birthdays.php`); members still choose who sees theirs. Asking members for the date at joining would undo that decision and needs the owner's word.

## Consequences

- New tables: `member_role_picks`, `member_project_picks`, `member_project_ideas` (migration 0040), `aspiration_steps` (0041).
- Staff now get role and project requests from every new member: the queue in Approvals must be worked.
- The free list must be checked once a year: a course that starts charging leaves the list.
