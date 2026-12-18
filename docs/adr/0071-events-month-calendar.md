# ADR 0071: A month calendar of every event, at /events/calendar/

- **Status:** Accepted
- **Date:** 2026-12

## Context

The events page listed what's coming up, and the `.ics` feed let people subscribe, but nowhere on the site showed a month at a glance. There was no way to see what falls on one day, or to see how a multi-day camp or the summit sits across a week. Africa GATES events, the summit and our own events were each shown in their own place.

## Decision

`/events/calendar/` shows one month at a time (`?m=YYYY-MM`). It is a grid of whole weeks, Monday first, with an agenda for the month beneath it. On a phone (under 760px) the agenda replaces the grid.

- **One source.** `SiteEvents::month($viewer, $ym)` in `lib/` builds the month. The page only renders it. The month holds:
  - our own events, published or cancelled, never drafts;
  - Africa GATES events from the cached feed (`AvEvents`), which open on their site;
  - the summit (`Summit`).

  An event that runs over several days is on each of its days, up to 31, marked as continuing after its first. In the agenda it is listed once, on its first day, with its span.
- **Who sees what.** The audience rules are the same as everywhere else (`SiteEvents::audiencesFor`). A visitor sees public events. A member also sees members' events, and the team also sees team events.
  - The page looks for a session only when the `av_si` hint cookie is set.
  - A signed-in page is sent `private, no-store`, so a shared cache never serves one person's calendar to another.
  - Signed-out pages are cached for 5 minutes.
- **Which months.** The month a stranger can ask for is checked: from 2020 to three years ahead. Anything else shows this month.
- **Route.** The existing `/events/{slug}/` rewrite already sends `/events/calendar/` to `events/view.php`, which hands slug `calendar` to `events/calendar.php`. So neither `.htaccess` nor the dev router changes. No event can take that slug, because `slugFor()` ends every slug with `-YYYYMMDD`.
- **Links.** The page is linked from `/events/`, the footer and the sitemap. Only this month is indexed; other months are `noindex, follow`.

## Consequences

- If someone ever lets event slugs lose their date suffix, an event called "calendar" would be shadowed by this page. `tests/eventscalendar.test.php` checks the suffix.
- An Africa GATES event whose feed gives an end before its start is shown as a one-day event.
- The grid shows three events in a day; beyond that it says "+N more" and links to that day in the agenda, which lists them all.
