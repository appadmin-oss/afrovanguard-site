# 0145: One "You" menu, opened from the member's photo in the portal's top bar

- **Status:** Accepted (2026-12-28).

## Context

ADR 0140, amendment 1, withdrew the portal redesign. The redesign's sidebar hid sections inside tabs, and members lost links. The old sidebar came back with two groups about the member: **You** (My growth, Membership) and **Money** (Bills & appeals, Fines, Wallet, Finance requests). Settings sat alone in the footer, and the top bar repeated the member's photo.

The owner asked to combine You.

The research pointed the same way:
- Apple's settings guidance suggests putting settings in a profile or account view.
- Account-area research (Baymard) favours a few direct links over a deep hierarchy.
- Sidebar guidance says to group by what the person is doing and to keep every link one click away.

## Decision

1. **One You group:** Membership, Wallet, Bills & appeals, Fines, Finance requests, My growth and Settings, in that order (`PortalNav::YOU_ORDER`). The Money group is gone (`GROUPS`, `GROUPS_NGV`).
2. **You opens from the photo in the top bar, not from the sidebar.** The owner rejected a You group in the sidebar headed by the member's row ("The you should just display when you click the profile icon on the nav").
   - The photo, with its gold ring, is a button. It opens a menu with the member's name and email, every You page with its status (such as "Due"), and Sign out.
   - A red dot on the photo shows when something there needs them.
   - The menu is a disclosure. Esc, a click outside or choosing a page closes it, and Esc gives focus back to the photo (`portal/shell.js`, "me").
3. **The sidebar holds the work:** Home, Work, Vanguard Quest, Learn and the rest, with every link in its own row. Its footer has Accessibility, Main site, dark mode and Sign out. Settings is in the You menu.
4. **On a phone** the top bar has no photo. The More sheet starts with the member and lists the same You pages.

## Consequences

- The sidebar is shorter, and every page still has one click to it: work in the sidebar, the member's own things under their photo.
- A member's money and their account are in one place.
- A vanguard's programme fees stay in their NextGen Vanguard group, as before.
