# ADR 0085: The month page fits one screen, with the chosen day beside the grid

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** ADR 0071 (the month page), ADR 0076 (one calendar for events and projects).

## Context

The owner asked for the calendar to have a better structure and better accessibility. They also asked that "the whole thing be visible in just one page so I do not have to scroll".

At 1366×768 the page was 2,745 px tall. Several things pushed the grid down or the content past the fold:

- a full hero;
- a large month heading;
- the Programme and Projects lists;
- the key.

The grid only started near the bottom of the first screen. Each week was 92 px tall or more, and the whole "Day by day" agenda sat below the grid. On a phone the grid was hidden altogether.

## Decision

- **One screen on a desktop** (at least 1025 px wide and 560 px tall):
  - A compact header across the top. It holds the breadcrumb, a small "Calendar" h1, the month as h2, the month links, and the links to subscribe and to see the events list.
  - Below the header, two panes. The month grid is on the left, with the key under it. The "Day by day" list, the Programme and Projects lists and the footnote are on the right.
  - The calendar's height is `100dvh` minus where it starts. `avcal.js` measures that as `--avcal-top`; the fallback is 73 px.
  - Each pane scrolls on its own if it must, so the page itself never needs to. The site footer still follows below.
  - At 1366×768, 1440×900 and 1920×1080, a December with a project and a programme break fits with nothing overflowing.
- **The chosen day.** Every day in the grid is a link to its own entry in the list (`#d-YYYY-MM-DD`). Each link is named, for example "Today, Saturday 19 December, 1 event".
  - With JavaScript, the list shows one day, the chosen one. It starts on the day in the address, else today, else the first day with something on. "Show the whole month" (`aria-pressed`) shows every day.
  - Without JavaScript, the list is the whole month, as before. A day with nothing new ("quiet") or nothing at all ("empty") stays out of that list unless it is asked for by address.
  - A chosen day also shows the events that carry on through it.
- **Keyboard, after the WAI-ARIA date grid pattern.**
  - The days are one tab stop (roving `tabindex`). The arrow keys move a day or a week, and Home and End go to the ends of the week.
  - Page Up and Page Down change the month and put the focus back on the grid.
  - The month links end in `#avcal-h`, so the new month's heading (`tabindex="-1"`) takes focus.
  - A polite status line says which day is showing. The table's caption explains the keys.
- **Kept as it was:** the grid stays a real `<table>` with a caption, column headers and the programme gutter. We did not use `role="grid"`, because its cells hold links to events, and a data table with ordinary links reads better in every screen reader we know. `aria-current="date"` stays on today.
- **Phone:** a compact grid of numbers, with a dot per event (up to three, hidden from screen readers because the name gives the count) and a 44 px target, sits above the chosen day. The week gutter, project bars and event text are hidden there; the lists below the day name them all.
- **Not colour alone:** the chosen day has a gold rule and an underlined number. Private items keep their dashed outline, and every kind keeps its words.

## Consequences

- `events/calendar.php` renders an entry for every day of the month, so a chosen day always has somewhere to show. The whole-month list hides the extra entries with CSS (`.avcal-aday--empty`, `--quiet`, `.avcal-acont`).
- The hero is gone from this page only; the events list keeps its own.
- Pinned by `tests/calendarscreen.test.php`. `eventscalendar` now expects the compact phone grid rather than a hidden one.
- To undo: restore the hero and drop the desktop media block in `avcal.css`. The page then works as a long page again, with the script still choosing days.
