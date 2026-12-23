# 0117: People who have passed stay on the People page, with a "Late" badge

- **Status:** Accepted (2026-12-23)

## Context

The owner asked that the People page include people who have passed: "their names would be there with a late badge". They asked to add Elizabeth Soares Obiageli, an STS Volunteer, who has passed.

Until now, a profile was either shown or hidden. Hiding someone who has passed would erase them from the page. Leaving them as they were would send them birthday greetings, list them in office and invite visitors to write to them.

## Decision

- `team.late` (0/1) and `team.late_on` (a year or date, optional) are added by migration 0063 and `av_team_ensure()`.
- **Still on the page, in their place:** a late person is listed in their body and office as before. Their card and profile carry a quiet "Late" badge, in ink rather than a colour, with the year when known.
- **The profile:**
  - "In memory" replaces "Get in touch".
  - There are no contact links, AI questions or testimony form.
  - The About line is in the past tense ("served as").
  - "Member since" is not shown, because it would be the day the profile was typed in.
- **Never celebrated or contacted:**
  - no Team birthday (the list, the email, the calendar);
  - no member birthday (Birthdays::on, so no wishes, gift, card or email) for a member account with the same email;
  - not Volunteer of the Month.
  - The server refuses AI questions and testimonies, not only the page.
- **Holds no post:** the organogram leaves them out of office holders. The assistants' team brief calls them "the late …, remembered by the team, no longer holding any post".
- **The Studio:**
  - The people editor has an "In memory" box: a checkbox and the date or year of passing.
  - It saves through `ProfileAdmin::save`, with its CSRF check, management capability and own-record refusal. Marking and unmarking each have their own audit line (`profile_late`, `profile_late_undo`).
  - A save that does not mention it never changes it.
  - Marking someone late is undone the same way, so it is not held for a second person.
- **Migration 0063** adds Elizabeth Soares Obiageli: STS, Volunteer, late. If a row with her name already exists, it marks that row instead.

## Consequences

- Someone marked late in error would miss birthday greetings until it is undone. The audit trail shows who marked them.
- A late person's earlier testimonies stay visible, and no new ones are taken.
