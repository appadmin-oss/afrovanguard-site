# 0121: What a page left unsaid is said

- **Status:** Accepted (2026-12-24)

## Context

After the busy layer (ADR 0119) and uploads (ADR 0120), the owner said: "There's a lot more". A count across the scripts found:

- 81 empty `.catch` handlers in 37 files;
- 43 places that act on `if (d.ok)` and say nothing otherwise;
- 106 browser `alert()` and `confirm()` boxes;
- lists that say "Loading…" until a request answers, and keep saying it when the request fails.

Two of these hurt people most:

- **Chat:** the box was cleared before a message was sent, so a failed send lost the message without a word.
- **Silent failures:** a refusal from the server ("There are no seats left", "Not allowed") often never reached the screen.

## Decision

`assets/site/busy.js` now also:

- **Says an error reply the page left unsaid.** For a request a person started, a reply of `{ok:false, error}` (or `success:false`) is shown in the note, but only if, 0.9 seconds later, its words are not already on screen. A page that says it itself is never doubled.
- **Replaces `alert()`** with the same quiet note: marked as a problem when it reads like one, and timed to its length. `confirm()` is left alone, because a question must still be answered.
- **Explains 401 and 429:**
  - 401: "You have been signed out. Sign in again, then try once more."
  - 429: the server's own words, or "Too many tries just now…".
- **Runs the bar after a link is followed**, until the next page arrives. It does not run for a `#section` link, a new tab, a download (stopped after 12 seconds) or a link a script took over.
- **Asks before leaving** while a save or an upload is still going.
- **Ends a stuck "Loading…".** When nothing at all has loaded for 4 seconds, a "Loading…" on screen is not coming. It becomes "This didn't load." with a **Reload page** button. Only the exact text "Loading…", only on screen, and never while any request is still out. `data-no-busy` opts out.
- **Counts as an action only what a person did.** A click on a button, a link or a control, Enter, or Space on a button. Clicking into a text box and typing are not actions, so what typing sends by itself (the chat's "is typing…" ping, search as you type) stays silent even when refused.

`portal/chat-panel.js`: a message, or an edit, that did not send comes back into the box, unless something new was typed since. The layer says why it failed.

## Consequences

- Most of the swallowed errors and unshown refusals now reach the person without editing each script. The rest are background calls (view counts, badges, polls), which should stay silent.
- A page that shows an error in different words from the server's may show both. This is rare, and better than neither.
- `tests/a11y/busy-ci.js` checks each rule in Chromium, including that the rules stay quiet where they should. Real pages were swept for false alarms: 7 public pages, 15 portal sections, the Studio and admin, 12 seconds each, with none.
