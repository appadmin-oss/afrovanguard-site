# 0091 — Member visits are counted once a day, by section only

**Status:** Accepted · 2026-12-20

## Context

The message level (`EngageLevels`) counted a member as active only on a fresh sign-in (a new `lms_sessions` row). Sessions last weeks, so a member who stayed signed in and came every day looked absent and got "we miss you" copy. Staff also had no way to see when a member last used the site, or which parts.

## Decision

`MemberVisits` keeps one row per member per day (`member_visits`): first and last time, a page count, and the portal sections opened that day.

- Every portal page load counts (`portal/index.php`, after the sign-in and setup checks), as do the Circle of Influence, mentor and community pages.
- Opening a portal section sends one beacon (`portal/visits.js` → `portal/visit.php`). It is the member's own write: CSRF-checked, rate-limited, and only names in `PortalNav::SECTIONS` are kept.
- The first visit of a day records the `visit` signal (2 points). A sign-in on a day already counted as a visit adds nothing, so a day is never counted twice.
- Nothing about the device, address or page URL is stored: only a section name that matches `[a-z][a-z0-9-]{0,23}`.
- Rows older than 400 days are deleted (on a 1-in-200 chance per new row).
- Staff see it in the member drawer (`MemberDesk::activity()['online']`): last seen, days and pages in 30 days, sections used most, and the recent days.

## Consequences

- Levels now follow real use, so daily copy fits members who never sign out.
- One small write per member per page load. It is an upsert on a primary key and is skipped when the same request already counted.
- Undoing this means dropping the visit signal from `EngageLevels::POINTS` and the login skip in `measure()` together, or a day would be counted twice or not at all.
- Tests: `membervisits` (counting, dedupe, section filter, signal once a day, no double count, summary, prune, every hook).
