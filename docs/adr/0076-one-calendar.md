# ADR 0076: One calendar for events and projects

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** ADR 0071 (the month calendar), ADR 0074 (projects on the calendar), ADR 0075 (expressions and projects).

## Context

After ADR 0074, projects with dates (such as LCASP 2027) were on the month page, `/events/calendar/`, and nowhere else. Every other place that says what is coming read events only:

- the "What's coming up" list on `/events/`;
- the home page rail;
- the portal's Today and its agenda;
- the `.ics` file people subscribe to.

`/events/` also showed a Google Calendar embed, a second calendar with its own dates. A visitor could see a project in one place and not another. The owner asked that upcoming projects and events use just one calendar.

## Decision

- **One list.** `SiteEvents::listFor()` returns projects beside the events: our events, Africa GATES' events, and projects. They are in one date order, in one shape. Projects come from `ProjectCalendar::listFor()`, shaped by `ProjectCalendar::shape()`. Everything that lists what is coming reads this one list.
- **Who sees a project** does not change (ADR 0074):
  - a visitor sees a project once its record is published or its dates are announced;
  - a member or volunteer also sees members-only projects, marked as such.
- **A project in the list:**
  - is all-day, from its first day to its last ("3 May – 25 Jun 2027"), named for its expression;
  - is "upcoming" until its last day has passed, then "past";
  - has no Join, Reserve or Add-to-calendar buttons, because a project has none of those.
- **Where it shows:**
  - **`/events/`:** the list has a "Projects" filter. A project card opens on this site and reads "Upcoming project" or "Under way".
  - **Home rail:** a project is tagged "Project".
  - **Portal Today:** the list is now "Coming up". In the portal agenda, a project's first and last day appear as "… starts" and "… ends".
  - **`.ics` subscription:** public projects are all-day entries, and the feed is named "Afrovanguard calendar". Members-only projects are never in it.
- **The second calendar is gone.** `/events/` no longer embeds the Google Calendar set by `AV_WS_CALENDAR_EMBED` or `AV_WS_CALENDAR_ID`. Its dates were kept apart from the site's own, so the two could disagree. The setting stays, but nothing public shows it.
- **Names.** The month page is "Calendar" (title and footer link), not "Events calendar".

## Consequences

- Dates that lived only in the Google Calendar must be added as events in the Studio, or they no longer appear on the site.
- A long project sits near the top of "Coming up" for as long as it runs. That is intended: it is under way.
- The volunteers' meeting calendar (meetings and shifts) is a separate tool for that team, not a list of what is coming. It is unchanged.
