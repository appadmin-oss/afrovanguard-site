# ADR 0072: The calendar shows more than events

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** ADR 0071 (the month calendar at /events/calendar/).

## Context

The calendar from ADR 0071 showed events only. The owner pointed out that the calendar is not just events. The site already knows other dated things: the programme sessions, the holidays it celebrates, a member's own schedule in the portal, and birthdays.

The owner chose which of these belong on the calendar:
- the programme sessions;
- of the holidays, only the Afrovanguard Anniversary;
- the member's own schedule;
- birthdays.

The owner also gave the 2027 session calendar: Toni 11 Jan–4 Apr, Medi 19 Apr–11 Jul, Summer 19 Jul–12 Sep and Domi 20 Sep–26 Dec, each with what happens in it.

## Decision

`lib/EventsCalendar.php` lays four kinds of entry over `SiteEvents::month()`. The page draws them all from it.

- **Programme sessions** come from CACENTRE (`ProgrammeSessions`), the one calendar Afrovanguard and NGG both read.
  - Each week a session covers gets a band across the grid ("Toni 2027 · week 3 of 12").
  - A session's first and last day appear in the agenda, with its weeks and theme.
  - The sessions in the month are listed under its name.
  - Everyone sees them. If CACENTRE can't be reached, the calendar still draws, without sessions.
- **The 2027 dates are set in CACENTRE, not here.** Its commit "Programme sessions: the 2027 calendar on its published dates" adds `ProgrammeSessions::PUBLISHED`. A migration corrects 2027 rows still on the defaults that nobody has edited, never one the office set. Domi's school-facing dates carry a note that they are provisional.
- **The anniversary** is on 9 November (`AV_FOUNDING_MD`), as "Afrovanguard Anniversary" with the years since 2017. No other holiday is shown.
- **The member's own schedule** comes from `TeamCalendar::feed`, the same source as the portal: mentorship and circle sessions, meetings, tasks due, reminders and the team's own events.
  - Events in that feed are dropped, so nothing appears twice.
  - Meetings, which are stored in UTC, are shown in Lagos time.
  - Each item opens in the portal, or at its own https link, such as a Meet link.
  - Only the member sees it.
- **Birthdays.** Visitors never see any.
  - A signed-in member sees their own, and other members' birthdays as each chose under "Who sees my birthday" (`MemberDetails::BIRTHDAY_SHOW`): "the whole community" is shown to members, "my team and circle" to the team, and "only the office" to nobody.
  - The Team directory's birthdays are shown to the team.
  - Names are shown as first name and initial, and a person in both lists is shown once.
  - 29 February is kept on the 28th in other years.

## Consequences

- The page still sends `private, no-store` to anyone signed in (ADR 0071). That matters more now that it holds their own schedule.
- For a team member, the page asks Google Calendar for the team calendar, as the portal does.
- "My team and circle" is read as "the team". Circle-mates who are not on the team do not see that birthday. That errs on the private side.
- `tests/eventscalendar.test.php` proves each of these rules, and that each kind of entry stays with the people it is for.
