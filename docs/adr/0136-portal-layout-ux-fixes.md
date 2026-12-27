# 0136: Portal layout and UX fixes, in the house style

- **Status:** Accepted (2026-12-27)

## Context

The owner kept the portal's styles and colours (ADR 0134 is superseded) and asked for "the layout and styling and UX issues alone". Rendering the main pages at desktop and phone widths showed these defects:

- "Needs you" stretched to the height of "Your week", leaving a tall empty card.
- A next step's button sat across a wide card from its name.
- The Tasks form's date box was half the height of the fields beside it, so the row did not line up.
- On a laptop screen the menu hid its Money group (Bills, Wallet) under Settings.
- Closing the guide's bubble lasted only for that visit; it came back on the next one.
- Members saw a red setup error on Meetings, naming a service key and Studio paths that only staff can act on.

## Decision

- **Today:**
  - On wide screens, "Needs you" keeps its own height.
  - The list of next steps is capped at 680px, so each button stays near its step.
- **Tasks:** every field in the add row is 40px, the date box included.
- **Menu:** on screens up to 980px tall with a mouse or trackpad, its rows are 36px. Touch screens keep 44px rows.
- **Guide bubble:** closing it with × is remembered on the device (`localStorage`).
- **Meetings:** staff still get the setup detail. Members are told only what it means for them: "Whoever runs the meeting adds the minutes by hand."
- No colours, typefaces or components changed.

## Consequences

- Each fix sits at the end of the sheet that owns the component (`home.css`, `portal.css`, `shell.css`), marked with this ADR's number.
- Tried and dropped: putting the two share buttons side by side on phones. Their labels do not fit half a phone's width.
