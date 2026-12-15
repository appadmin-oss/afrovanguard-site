# 0033 — Love Exchange needs in the weekly newsletter

- **Status:** Accepted (2026-12). Batch P17 in `docs/enforcement.md`; `lib/LoveExchangeFeed.php`; `tests/loveexchangefeed.test.php`.

## Context

The organisation asked that Love Exchange requests appear in the newsletters, to bring in helpers and donors. Love Exchange is Africa GATES' neighbour-to-neighbour giving. A need is checked in person by a Love Station before it is public. Only its short summary, kind and station are ever shown; names, phones and details stay with the station. GATES forbids reading its LX tables from outside the module (`Tables.php`, LexBoundaryTest). GATES has no feed of needs yet, only HTML pages.

## Decision

- **Source.** Afrovanguard reads a public JSON feed at `LOVEX_SITE_URL/love-exchange/needs.json`. It never reads the GATES database.
  - `LOVEX_SITE_URL` is set in `.env` and must be https.
  - The feed is read at most every six hours, and the result is cached.
- **What shows.** At most three needs that are open for help (status `checked`), and a link to every open need.
- **Trust nothing in the feed.**
  - References must be in the LX form.
  - Links are built here from the site and the reference, never taken from the feed.
  - Tags are stripped and text is cut short. Unknown kinds are dropped.
- **Failure is silent.** A feed that is down, slow or broken leaves the section out and raises no error.
- **Approval.** The section goes into the weekly digest draft, which a publisher still approves before it goes out.

## Consequences

- Nothing shows until GATES serves `/love-exchange/needs.json`. That feed should be built on `Needs::openNeeds()` with its existing column whitelist, and should be empty while operations are closed.
- If GATES later sends signed webhooks from its outbox, they can replace the six-hourly read.
