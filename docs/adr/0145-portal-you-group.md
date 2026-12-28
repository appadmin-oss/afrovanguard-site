# 0145: One "You" group in the portal sidebar, headed by the member's own row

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
2. **The member's own row heads it.** It shows their photo with the gold ring, their full name and "Your account". It is the group's fold button (`.avn-gh.avn-you`), so it opens and closes the group like any other heading, and every page under it keeps its own link.
3. **Settings moves from the footer to the end of You** (`FOOT` is empty). The footer keeps Accessibility, Main site, dark mode and Sign out on one line.
4. **The top bar drops the photo when the sidebar is on screen** (960px and wider). On a tablet the sidebar is a drawer, so the photo stays in the top bar there.

## Consequences

- Nothing is hidden: every page still has its own row in the sidebar.
- A member's money and their account are in one place, under their own name.
- A vanguard's programme fees stay in their NextGen Vanguard group, as before.
