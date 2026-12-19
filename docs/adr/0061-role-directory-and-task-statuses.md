# ADR 0061: The role directory and the ten task statuses

- **Status:** Accepted
- **Date:** 2026-12
- **Context document:** the People Development, Engagement & Mobilisation Framework 2027 (sections 4, 9, 10); builds on ADR 0060

## Context

ADR 0060 left two of the framework's lists out: its catalogue of about ninety roles, and its ten task statuses. The organisation approved building both.

- Appointments held a free-text title. The same role was spelled several ways, so nobody could ask "who is our photographer?" or "which roles are empty?".
- The task system already tracked giving, accepting, doing, blocking, review and completion. It did so in separate fields, and a task could not be withdrawn.

## Decision

- **Role directory** (`lib/RoleDirectory.php`): the framework's 93 roles in sections A–I. Each role has a title, a department, a kind and a one-line duty.
  - An appointment may name a `role_key`. The directory then fills in the department, the kind, the title and the duties. Staff may still change the title and duties.
  - A new department, `programmes`, holds the specialised programme roles.
  - Appointments add deliverables (at most 1,000 characters) and a review date, which may not fall before the start date. The nightly run reminds whoever the person reports to, or else the person, once for each date.
  - **Security:** the second-admin hold for roles that carry authority now reads the kind from the directory (`Appointments::kindOf`). Without this, a form that only named a role could skip the hold.
- **Ten task statuses** (`lib/TaskStatus.php`): New, Assigned, Acknowledged, In progress, Under review, Returned, Overdue, Completed, Cancelled and Closed.
  - They are derived from the fields that already exist. Only two states are new: withdrawn (`done = 2`, with a reason) and `review_state = 'reviewing'`.
  - Only the giver withdraws a task, and only before it is done. A withdrawn task leaves My tasks and goal progress, and is kept with its reason.
  - The portal shows a status chip on each task and a strip of counts.

## Consequences

- Titles on existing appointments stay as they are. The directory applies when a role is chosen.
- The Studio's role picker shows which directory roles are held and which are vacant. The institutional dashboard (ADR 0064) counts the vacant ones.
- Tests: `roledirectory` (43), `taskstatus` (51). Every mutation was caught, apart from one equivalent mutant.
