# ADR 0049: Anyone on the People page can also be a partner

- **Status:** Accepted
- **Date:** 2026-12
- **Amends:** ADR 0046 ("Partners = past members")

## Context

ADR 0046 made Partners a body on the People page for past members, so a person was either in their body or under Partners. The owner then asked for "the people that are also categorized as partners": current members, directors, trustees, who also partner with Afrovanguard, shown under Partners without leaving their place.

## Decision

- A profile has an **Also a partner** flag (`team.also_partner`), set in the Studio's profile editor.
- A flagged person keeps their place and is also listed in the People page's Partners section and its Partners filter. This applies even if they are already shown higher on the page (trustees, patrons).
- The Partners body stays for past members. Only they are labelled "past member".

## Consequences

- A person can appear twice on the People page: once where they sit and once under Partners. This is intended.
- Removing the flag, or going back to an exclusive Partners body, would drop current members from Partners. `publicprojects` tests fail if that happens.
