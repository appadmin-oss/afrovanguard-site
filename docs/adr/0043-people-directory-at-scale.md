# ADR 0043: The people page holds 1,000+ people: one Trustees section, one Patrons section, a paged directory

- **Status:** Accepted
- **Date:** 2026-12

## Context

`/people/` printed everyone in one long page: a "Trustees" spotlight, then each constitutional body in full. The owner raised three problems:
- The Registered Trustees sat apart from the top trustees.
- Patrons were scattered through the directorates and institutions.
- The page could not hold the 1,000+ people the movement expects. With 1,198 test people the HTML was 749 KB.

## Decision

- **One Trustees section** (`av_people_trustees`): the President and Chief Servant, the Governing Council Chairperson, the COO and the CFO (`AV_PEOPLE_TOP_TRUSTEES`), then the Registered Trustees. All use the same card, and nobody is repeated in a later section.
- **One Patrons section, right after Trustees** (`av_people_patrons`): the Honorary body and every directorate's and institution's patron. Each card says what they are patron of. Patrons are left out of their team's list and count.
- **The rest by size.**
  - Council, Board and Executive are shown in full.
  - Teams (directorates, institutions, volunteer classes) are shown as cards: lead, faces and count, each linking into the directory.
  - "Everyone, A to Z" shows 48 people per page. Search, team filters with counts and an A–Z row all work as real links without script (`?q=`, `?g=`, `?letter=`, `?page=`).
  - With script, `people/feed.php` is fetched once and the same rules run instantly in the browser.
- **The feed.** It is GET only and rate-limited. It returns only listable people and only the fields a card already shows. It never returns emails, birthdays, bios or links.
- **Search engines.**
  - `/people/` is canonical for page 1. Every later page is canonical to itself, with prev/next links, so every person stays reachable.
  - Search, filter and letter views are `noindex, follow`, and their links are `nofollow`.
  - The page carries an `ItemList` of the people on it.

## Consequences

- With 1,198 people, `/people/` is 117 KB. The feed is about 36 KB gzipped.
- A patron is found under Patrons and in the A–Z, not in their team's list.
- Undoing this means restoring the old `people/index.php` directory block. The listing rules in `lib/people.php` are unchanged.
