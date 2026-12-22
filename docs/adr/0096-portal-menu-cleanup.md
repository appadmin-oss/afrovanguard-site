# 0096 — A shorter portal menu: Money, Settings, one search

**Status:** Accepted · 2026-12-22 · Builds on 0095

## Context

The owner said: "The portal has UX issues, navigation and layout is complex." An audit on 2026-12-22 found these problems:

- Community and Team Chat were two menu entries for one place.
- Bills, fines, the wallet and finance requests sat in three different groups.
- The footer "Settings" link opened Membership, which mixed dues with reminders, breaks, messages and privacy.
- There were two search boxes: the palette and the site search.
- The Elsewhere group repeated links that the views already had.
- The bottom tab said "Journey" but opened the Quest.

On a phone:

- the cookie notice covered the tab bar;
- the To do pill covered a More sheet tile;
- the Circle of Influence steps row scrolled sideways.

## Decision

**Quick fixes (A):**
- The phone layout no longer overlaps or scrolls sideways.
- The tab reads "Quest".
- The Meetings app heading names the app, and its Back button says where it goes.
- A theme cookie with a bad value falls back to light instead of raising a warning.

**Menu (B):**
- **Money** is one group: Bills & appeals, Wallet, Finance requests.
- **Settings** is its own view (`portal/views/settings.php`). It holds Appearance, Reminders, Taking a break, Messages, People profile and Your data. These cards moved unchanged from Membership. The notification links that pointed at them now point at their card ids, which live on Settings.
- **Team Chat** is a button inside Community (`'in' => 'community'` in `PortalNav::SECTIONS`). It is no longer a menu entry.
- **One search.** The palette also returns `SiteSearch::query` results, and ends with "Search the whole site". On a phone, the top-bar search icon opens the palette.
- **Elsewhere** keeps only CACENTRE. Learning links to the Academy dashboard, and Diary links to the public Diary page.

## Consequences

- Membership is about half its old length.
- Old `#engagePrefs`, `#breakCard`, `#pplCard` and `#privacyCard` links still land on their cards, because avp.js opens the view that holds an element.
- To undo: move the cards back from settings.php and drop the `settings` section. Nothing in the schema changed.
