# ADR 0060: The people spine — appointments, one membership status, private goals, consented details

- **Status:** Accepted
- **Date:** 2026-12
- **Context document:** the People Development, Engagement & Mobilisation Framework 2027 (sections 2–8, 11, 13)

## Context

The 2027 framework asks the platform to know, for every person: who they are, whether they are active, what role they hold and who they answer to, and what they want to become. About two-thirds of that already existed, but scattered:

- **Roles in six places:**
  - the account role;
  - work roles on the profile;
  - a volunteer placement's type;
  - a team's lead or secretary;
  - an office on the People page;
  - NGG's roles.

  None says who a person reports to. No supervisor concept existed anywhere in the code.
- **"Inactive" meant five things:**
  - EngageLevels' dormant;
  - MemberBreak's 75/90 days;
  - the roster's 60-day dormant segment;
  - the People desk's 30/90 days;
  - the Quest's 30 days.
- **No place for a member's own goals:** team goals, circle commitments and the Quest are all about the organisation's work.
- **Missing profile fields:** no education, availability or skills field, and no consent record for them.

Building the framework's other components (the opportunity centre, targeted messaging, department dashboards, CV export) on top of that would multiply the duplication. They need one record to read from first.

## Decision

Add four small records (migration `0032_people_spine`), each in one class, and make new work read them. Existing screens keep working (strangler pattern), and nothing old is deleted in this batch.

1. **Appointments** (`lib/Appointments.php`):
   - The record: person × department × project (0 = organisation-wide) × title × kind × reports to × duties × start and planned end.
   - A person can hold several appointments.
   - Departments are the framework's nine functions. Kinds are lead, coordinator, officer, mentor, instructor and volunteer.
   - **Rules:**
     - nobody appoints, changes or ends their own appointment;
     - nobody reports to themselves, and a reporting line never loops (walked up to 50 levels);
     - the same active appointment is not held twice;
     - an appointment ends with a reason and is never deleted;
     - every change is audited with old and new values.
   - A **lead or coordinator** carries authority over others, so in the Studio it waits for a second admin (`Approvals`, op `appointment_create`). The approver may not be the person appointed.
   - **Volunteer placements become appointments** in a daily sync, marked `placement:<id>`:
     - an ended placement ends its appointment;
     - a placement started again later brings the appointment back;
     - a role ended by hand while the placement runs on stays ended.
2. **One membership status** (`lib/MemberStatus.php`):
   - The statuses are new, active, at risk, inactive, returning and alumni.
   - The status is derived only from the engagement level EngageLevels already computes each morning. No new definition of activity was added.
   - "Returning" applies for 60 days after inactive.
   - **Alumni** (the framework's "partner" sense of people who moved on) is set by staff with a note:
     - never on your own record;
     - the sweep never undoes it.
   - Every change is logged, so "how many came back this quarter" is a count.
   - The other four inactivity rules are left in place for now. Moving them onto this one rule is follow-up work, done one at a time.
3. **Aspirations** (`lib/Aspirations.php`):
   - The member's own goals for the year, in 8 categories, at most 8 a year.
   - Each goal is reviewed by the member, with a reminder once a quarter.
   - **Private by default.** A goal shared with "mentor" is read only by an *active* mentor (`mentorships.status = 'active'`) and the member's circle lead.
   - **Staff never read the words:** `staffSummary()` returns counts by category and how many were achieved.
   - Only the member writes, reviews or closes their goals. The portal endpoint takes no member id.
4. **Member details** (`lib/MemberDetails.php`):
   - Education, days, hours and mode of availability, past experience, skills from a fixed list of 40, interests (the goal categories), and who sees the birthday (office by default).
   - **Nothing is saved without consent** to the current text (`CONSENT_VERSION`), as the NDPA requires. A new version of the text asks again.
   - The member can clear everything.
   - The birthday date itself stays office-recorded (unchanged).

**Where they appear:**
- **Studio** → People → *Roles & reporting*:
  - the status counts, the reactivation count, goal counts by category, and the most listed skills;
  - the roles list with filters, including "nobody to report to";
  - appoint, change supervisor, end with a reason;
  - bring in placements (dry run first);
  - mark as alumni.

  All of these actions are in `$managementOnly`, require POST and named staff, and are audited.
- **Portal** → You → *My growth*: my goals, my roles (and who I report to), and about me.

## Deliberately not built (the framework's cut list)

- A zodiac sign derived from the birthday.
- A 90-role catalogue: titles are free text under nine departments and six kinds.
- Ten task statuses.
- A thirteen-tile dashboard.
- Per-member AI-written affirmations. These conflict with the two-person approval of affirmations (ADR on Engage). Tag the approved library by category instead.
- A second "Cycles of Influence" system: the existing COI circles are it.

## Consequences

- Each of the framework's next components can read one record:
  - opportunities matched by skill and availability;
  - messages to a department or project's holders;
  - "who reports to me" for leads.
- There are two sources of role until the old ones are migrated. The appointment is the one to read for "who does what". The others stay for the screens built on them.
- Department-scoped permissions are not part of this. Today an appointment grants no Studio access, on purpose. Scoped access is the riskiest change of the year and needs its own ADR.

## Tests

`tests/peoplespine.test.php` has 71 checks. They prove every refusal above. All 28 mutations, each breaking one guard, are caught.
