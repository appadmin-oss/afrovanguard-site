# 0119: Every action is seen to happen

- **Status:** Accepted (2026-12-24)

## Context

The owner said: "When things are happening you have no idea." About 96 page scripts send requests with `fetch()`, and many show nothing while they wait. A person pressed Save, saw no change, and pressed again. That risks a double save or a double payment. A failed connection often showed nothing at all, or only in the console.

Fixing each script one by one would take weeks, and every new script would bring the problem back.

## Decision

One small layer, `assets/site/busy.js`, loads on every page. The shared `render_head` loads it straight after `csrf-renew.js`, and each page with its own `<head>` loads it too. It wraps `fetch()` and form posts without changing what they send or receive.

- **The button pressed** shows a spinner and `aria-busy`. A second press is swallowed until the answer comes.
- **The gold bar** at the top runs while anything a person started is still out.
- **Nothing shows for a fast answer** (under 300 ms), so nothing flickers.
- **After 8 seconds**, a quiet "Still working…" note appears. It goes when the answer comes.
- **When it fails**, it says so in plain words, as an alert:
  - "We could not reach Afrovanguard…" when there is no connection;
  - "Something went wrong on our side…" for a 5xx error;
  - a cancelled request is not reported.
- **Offline and back online** are announced.
- **A classic form post** marks its button and runs the bar until the next page arrives. A form that answers with a download gets its button back after 12 seconds.

Only requests a person started count: those begun within 1.5 seconds of a click, a key press or a submit, or while one of those is still out. Background polling stays silent.

There are two ways out:

- A button that its own script already disabled (for example, one that says "Saving…") keeps its own wording, and only the bar is added.
- `data-no-busy` on an element or any of its ancestors opts it out.

## Consequences

- No page script changed, and every new page and script gets the same feedback for free.
- `tests/busy.test.php` fails when a page with its own `<head>` does not load the layer, unless the page is listed with a reason. The pages listed are error pages, the offline page, print sheets, embeds, JSON and the QR check-in result.
- `tests/a11y/busy-ci.js` checks the behaviour in Chromium on every push.
- A script that needs a silent request can pass `{ avQuiet: true }` in its `fetch` options.
- Screen-specific states (empty lists, a skeleton while a list loads, success wording) are still each screen's job. This layer covers the gap that every screen had: whether anything is happening at all.
