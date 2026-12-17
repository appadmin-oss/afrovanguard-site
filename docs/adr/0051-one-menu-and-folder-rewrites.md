# ADR 0051: One site menu for desk and phone, and every folder .htaccess carries its pretty URLs

- **Status:** Accepted
- **Date:** 2026-12

## Context

Three problems were reported together:

- Each person's impact page (`/people/<id>-<slug>/impact/`) returned 404 on the live site, although `/people/impact.php?id=3` worked. Apache gives a folder's own `.htaccess` with `RewriteEngine On` priority over the root rules for every path under it. `people/.htaccess` had no impact rule, so the root's copy never ran. The local server uses `router.php`, so it never showed the fault. `diary/.htaccess` had the same gap for `/diary/AVD-2608-0003/`.
- The menus were disorganised:
  - links were repeated across menus (the Diary under About, "Become a mentor" under Academy);
  - the Diary menu linked to Ethos and Academy;
  - Projects was split into "Projects" and "More projects", with partner pages and the Gallery mixed in;
  - the phone drawer's lists did not match the desk menus.
- On a phone, a long trustee name ran past its card, because names were held to one line from 960px up. The page also showed up to sixteen names for each directorate, above a directory that lists everyone again.

## Decision

- A folder `.htaccess` that turns rewriting on must carry every root rewrite rule for paths under it. `tests/htaccessdirs.test.php` checks this for every folder. It skips off-site redirects and blocking rules, and a deeper folder with its own rules answers for its paths.
- The menus are one menu. Each section has two named columns:
  - **About:** Who we are; People & contact.
  - **Academy:** Learn; Members.
  - **Projects:** Our projects, which lists every project including Africa GATES and Next Generation Genius; Record & partners.
  - **Get involved:** Give; Give your time.
  - **Diary:** Browse; Follow the Diary.
- The phone drawer lists exactly the desk links, in the same order. A link sits in one menu only. The exceptions are "Become a member", which appears under both Academy and Get involved, and "Partner with us", under both Projects and Get involved. `tests/avhchrome.test.php` checks this.
- Leaders' names wrap. The cards in a row keep their "View profile" links level.
- On a phone (600px or less), each list above the directory shows its first six people (`PPL_PHONE_CAP`), then a "See all N" link to the directory filtered to that team. On wider screens that link appears only for lists longer than sixteen, as before.

## Consequences

- A new pretty URL under `people/` or `diary/` must be added to that folder's `.htaccess`, or the test fails.
- Adding a link to a desk menu without adding it to the drawer, or the reverse, fails the test.
- The phone cap is in two places, `PPL_PHONE_CAP` and the `nth-child(n+7)` rule in `people/people.css`. `tests/peoplephone.test.php` keeps them in step.
