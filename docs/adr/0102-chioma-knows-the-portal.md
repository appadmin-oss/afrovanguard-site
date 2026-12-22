# 0102: Chioma knows the member portal

- **Status:** accepted, 2026-12-22
- **Owner:** Chioma, the site guide

## Context

The owner said: "Chioma has no idea what is going on and cannot find a page."

- **Search:** she searched only the public site index. The portal is one signed-in page with views, so it is not in that index. "Where do I pay my dues", "my tasks", "wallet", "fines" and "birthday" all came back "Nothing on the site matches".
- **Links:** she could not read a /portal/#… link.
- **The member's record:** her `my_overview` knew only courses and NextGen Vanguard. It had nothing on dues, the member's circle or their to-do list.
- **In the portal:** the portal did not load her at all, so a member had nobody to ask there.
- **Without AI:** her fallback answer did not know the portal either.

## Decision

1. **`PortalNav::ABOUT`** says what each portal page is for, in the words members ask with. It also lists the tabs worth reaching directly: My circle, Find a circle, the card, Ask for a change.
   - `PortalNav::find()` matches a question against it: a page's name or keywords count; a word only in a description counts little.
   - `PortalNav::about()` reads one page by its link.
   - A test makes sure every portal page with a view has an entry, so a new page is never invisible to her.
2. **Her tools:**
   - `site_search` returns matching portal pages first, typed "Portal".
   - `page_read` reads a /portal/#… link, keeping the part after the `#`.
   - `my_overview` adds membership (dues state, what is owed, member since), the Circle of Influence (their circle or the one they lead, partners, next step, what to do now) and their to-do list.
3. **Her instructions:** she is told the portal exists, to link its pages exactly as found, and never to say a page does not exist without searching.
4. **The portal loads her.**
   - She is told the page the member is on: the view in the `#` part of the link, and the highlighted menu item.
   - Her button stands above the To do button.
5. **Without AI:** inside the portal, her fallback answer tries the portal map first and answers with a link. Elsewhere it does so only when the question is about the member's own things.
6. **Dues:** `Membership::obligation()` now makes sure the level column exists. Asking about dues on a fresh database failed.

## Consequences

- When a portal page is added, add its entry to `ABOUT`. The test fails until it is there.
- Tests: `tests/chiomaportal.test.php`.
