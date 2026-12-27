# 0134: A calm layer over the member portal

- **Status:** Superseded (2026-12-27): the owner kept the original styles and colours, and asked for layout, styling defects and UX only. `portal/calm.css` was removed.

## Context

The owner called the portal's layout and design "terrible" and asked it to learn from Apple, Google and Anthropic, Apple above all. The portal had grown over many batches. It used two typefaces (a serif for headings, a sans for text), and cards had outlines, tinted bands and shadows of their own. Button styles differed from page to page. Today stacked a 7-step gift list above a 12-step journey list that repeats most of it.

## Decision

- **One stylesheet, `portal/calm.css`, loaded after every other one.** It restyles the shared tokens and primitives (`.hv-`, `.avp-`, `.pcard`, `.pbtn`, `.avn-`) without changing markup, so every page changes at once and the change is easy to undo: remove one line from `portal/index.php`.
- **Type:** the device's own typeface (San Francisco, Segoe, Roboto). Large plain page titles, 19px card titles, 15px body text. The serif stays only in the wordmark.
- **Surfaces:** a grey page with white cards on it. No outlines, one soft shadow and one radius. The sidebar uses the page's own grey, the current page shows as a raised white row, and the top bar is frosted.
- **Actions:** every button is a pill. Each card has one filled primary button; the rest are quiet tinted buttons. Buttons are at least 44px tall on phones. Tabs become a segmented control. Fields are rounded, with a blue focus ring.
- **Today:**
  - The gift card shows a progress bar and the next step with one button. "See all 7 steps" folds the full list away.
  - Cards side by side keep their own height.
  - Event names read as text, not gold links.
  - The task bar is one rounded field.
  - Phone layouts keep their own rules: the wide-screen rules sit behind `min-width: 721px`.
- **Dark mode:** has its own values.

## Consequences

- The look changes on every portal page without touching any page's logic. Pages that build their own one-off styles keep them until each is reviewed.
- This is the first pass. Next: each page's content, to cut repeats, shorten pages and give one clear next action. The owner reviews the screenshots before that work starts.
