# 0100: Shorter portal pages: Today, Membership, Projects

- **Status:** accepted, 2026-12-22
- **Owner:** the portal

## Context

The portal audit (part C) found three pages too long:
- **Today:** 3 screens on a laptop and 5 on a phone. It had two headings for one thing ("Act now" and "Needs you"), and three progress blocks that were mostly 0 for a new member (growth signature, "Your journey so far", "Your record"). Ten tiles repeated the menu.
- **Membership:** 7–9 screens.
- **Projects:** about 70 projects in one flat list, with no search.

## Decision

1. **Today:**
   - "Needs you" is the one heading for what needs doing.
   - The three progress blocks become one card, "Your progress". It leaves out counts of 0, holds the record (Quest points, attendance, mentorship), and folds the growth signature behind "How you grow".
   - "Member since" is the join date (ADR 0099).
   - The My Afrovanguard tiles fold behind one line, "Everything at a glance".
   - Laptop: 2.6 screens. Phone: 3.9.
2. **Membership** has four tabs: Dues and details, Your card, Commitment, Ask for a change.
   - The tabs come from `portal/view-tabs.js`, the Circle of Influence pattern made reusable.
   - Every old link (#membership, #your-card, #commitmentCard, #memberRequests) opens the tab that holds it.
   - Without the script, every panel shows.
   - The details now say when the member joined.
3. **Projects** gets search (every word must match the title, programme, type or status), a filter (All, Mine, Under way, Completed) and a count. It shows 20 at a time with "Show more". The search bar appears only when there are more than five projects.

## Consequences

- Nothing was removed: every block is still there, one click away. Undoing this means restoring the separate blocks and the always-open tiles in `portal/views/today.php`.
- Other long views can use `data-pv-tabs` with no new script.
- Tests: `tests/portalpages.test.php`.
