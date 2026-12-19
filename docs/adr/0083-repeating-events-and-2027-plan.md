# ADR 0083 — Repeating events, and the 2027 plan on the calendar

- **Status:** Accepted
- **Date:** 2026-12-19

## Context

The owner shared the 2027 public plan and "The Seven Expressions" (2027). They asked for the dates on the calendar, a calendar that runs itself, stronger member engagement, and upcoming projects shown with events on the home page. On engagement they were clear: no sign-up button. The dates are already scheduled, so it should work like Google Calendar.

## Decision

- **Repeating events, as Google Calendar keeps them.**
  - An event can carry a rule (`av_site_events.repeat_rule`, migration 0045). The rule uses `lib/Recurrence.php`, which meetings already use.
  - The Studio offers: every week, every two weeks, monthly by weekday, date or last weekday, every two or three months, and yearly. An optional last date ends the series.
  - Nobody copies dates forward. Every view works out the dates from the rule:
    - lists show the next date once, with "Every week on Tue";
    - the month grid and the portal calendar show every date;
    - the weekly digest lists the week's dates;
    - `.ics` and the shared Google Calendar get one series with its RRULE;
    - "Add to Google Calendar" adds the whole series.
  - Editing or cancelling the one event changes every date.
- **The 2027 plan (`lib/Plan2027.php`).** Each item goes where it belongs:
  - **A named day** becomes a one-off, all-day event marked "Proposed date, to be confirmed". The plan gives no times, so none are invented.
  - **A span or a month** becomes a project with those dates, announced on the calendar. A month-only item covers the month and says the day will be announced.
  - **Weekly, monthly, every-two-months and quarterly items** each become one repeating event.
  - **The seven Expressions' weekly online meetings** are repeating members' events, on the days the document gives. Where two share a day, they get separate times.
  - **Left out:** what Africa GATES already publishes on the same calendar (the 27 March summit and the 18 December Carol Concert & Awards).
  - **Times** on series and meetings are defaults for staff to change.
  - **Seeding** is idempotent, and it leaves anything staff have changed.
- **Engagement without sign-up:**
  - The weekly digest now includes the dates of repeating events.
  - A new reminder goes out the day before each one-off event (`Nudges::eventsTomorrow`), once per person.
  - Repeating events get no daily reminder, so nobody receives seven a week.
- **Home page.**
  - "Upcoming events" is now "Coming up: events and projects".
  - The rail shows one-off events and projects first, and at most one repeating event. Repeating cards say "Next: …".
- **Expressions page.**
  - New short section: "Expression, project, academy".
  - The seven one-liners now say each Expression's 2027 mandate.
  - The document itself is not published.

## Consequences

- A repeating event that is cancelled is cancelled on every date. There is no per-date exception in the Studio yet; the rule supports skip dates for when one is added.
- Undoing this means dropping the column; every event then reads as a one-off on its first date.

## Amended 2026-12-19: only what the plan says

The owner asked to remove anything that should not be there or might confuse. Migration 0050 (`Plan2027::correct`) changes the following. It touches only what staff have not edited.

- **Removed:** the eight community series. The plan says only how often each happens (weekly, monthly, every two months, quarterly), and the first seed guessed the day and the time.
  - The series were: NGG Club, Circle of Influence, Volunteer Orientation, Community Movie Night, Members' Birthday Celebration, Community Advancement Forum, Leadership Development Workshop, and CACENTRE Exhibition and Recognition Ceremony.
  - Staff add each one in the Studio once its day is decided.
- **Expression meetings:** they stay on the day the document gives, but as all-day events with no guessed time. Each team shares its own time and link. Each Expression page shows "Team meets: Every week on Tue, online", read from the calendar.
- **Programme dates:** kept to the plan's months. Toni items start on 1 January. Summer School registration ends in June. Back to School runs July–September.
- **Expressions page:** the "Expression, project, academy" section is gone. The 2027 mandate one-liners stay.

## Amended 2026-12-19: regular activities and the calendar filter

The owner wants the community series on the calendar after all. The plan says only how often they happen, not which day, so they are not guessed into dates. `Plan2027::REGULAR` lists them, with how often, in a "Regular activities" panel beside the calendar from January 2027. When staff set a day, they add the item as a repeating event and it shows on the grid like any other.

The day-by-day view now has a filter row: Events, Projects, Programme and Africa GATES, plus Yours and Birthdays for members. Members also get a "Members only" switch. Each button hides its kind on both the grid and the list. The choice is kept in the browser (`localStorage` key `avcal-filter`) and is read out to screen readers. Without JavaScript, the row stays hidden and everything shows.

## Amended 2026-12-19: projects run over the published sessions

CACENTRE published the 2027 session dates (Toni 11 Jan–4 Apr, Medi 19 Apr–11 Jul, Summer 19 Jul–12 Sep, Domi 20 Sep–26 Dec). The owner asked for the plan's session projects to match. Each project that runs through a session now runs exactly over that session; the dates are kept in `Plan2027::SESSIONS`. Projects the plan gives days or a month for keep those dates: Summer Impact School 2–27 August, October nominations, October–November voting, and the December items. Migration 0051 moves projects still on an earlier seed's dates. A project staff created, or whose dates staff changed, stays as it is. If CACENTRE moves a session again, update `SESSIONS` and `PROJECTS`, add the replaced dates to `OLD_SPANS`, and add a new migration.
