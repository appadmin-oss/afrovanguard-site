# ADR 0077: Expression pages use the site's hero; staff change its photo and words; photos are always sharp

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** ADR 0075 (the seven are expressions).

## Context

Every expression page (`/projects/<slug>/`, drawn by `projects/_detail.php`) had the same hero, and only a developer could change its photo or words. The owner asked for two things: each page should look like itself, and staff should be able to change the hero.

Two tries were rejected:

1. **A colour per expression** (indigo, plum, teal, clay red): "their hero is so inconsistent with the brand".
2. **Three layouts on ink, gold and cream grounds:** "Use the website's brand. The Afrovanguard website's hero style throughout … a bit different with image, not like the about tho."

The owner also said: "We need high quality images … Images should never feel blurry."

## Decision

- **One hero, the site's own.** Every expression page opens like the home page:
  - a full-width photo under the shade, with the words over it;
  - a gold eyebrow, a white serif headline, a short intro;
  - the gold call-to-action.

  There are no layouts or colours to choose. The pages differ by their photo and words, never by style, and never by the cream text hero of About and Contact.
- **What staff can change** (Studio, Project records, Expression pages, "Change hero"; management only):
  - the photo, either uploaded here or an `https://` link that passes `av_safe_asset_url`;
  - the headline (up to 120 characters) and the intro (up to 300).

  Each field falls back on its own when it is cleared. "Reset hero to default" asks for confirmation, then removes the row.
- **Storage:** migration 0039 adds `expression_hero`, one row per expression, holding only what staff set.
- **Audit:** every change is audited as `expression_hero_set` or `expression_hero_reset`, with what each field was and what it became. Saving a hero that is already set logs nothing.
- **Never blurry, never heavy:**
  - **The photo comes at the size it is shown.** `ExpressionHero::picture()` gives the page a `srcset` from 640 to 2560 wide (`sizes="100vw"`), and the preload carries the same set. A phone fetches 640. A high-density laptop (1366 at 2x, 2732 pixels) fetches 2560. Nobody downloads the 4–5 MB phone original.
  - **`Thumbs::WIDTHS` gains 1920 and 2560.** Resizing never upscales, so a photo is never stretched.
  - **A photo narrower than 1600 pixels is refused**, because across the page it would look soft. The server checks uploads of ours (`too_small`). The Studio checks every photo in the browser before uploading it, and warns on any hero that is already too narrow. Links to other hosts cannot be measured here and are drawn as they are.
- **The Studio list** shows 320-wide copies, not the full photos.

## No own-record refusal

An expression page belongs to the organisation, not to a person, in the same way as the Gallery's albums. The guards are:

- the capability: `expression_hero_save` is in `$managementOnly`;
- the central CSRF check;
- the audit.

If expression pages ever get named leads who should not edit their own, add the refusal in `ExpressionHero::set`.

## Consequences

- Adding layouts or colours back reverses the owner's decision. The test `expressionhero` fails if any return.
- The default photos are the content's `/Images/…` files. They are drawn as they are, with no `srcset`. Where one is under 1600 pixels wide, the Studio flags it, and staff should replace it.
- Generative "upscaling" redraws faces. It is not used on photos of real participants. Use the original photo, at least 1600 pixels wide.

## Amendment: card covers and committed width sets

Expression cards (home page, /projects/, the "others" row on each expression page, the partners page) show a flat abstract cover made with Canva AI in the brand colours, with no people. Since P71 the page hero uses the same art (the user preferred it to the photos on hand); staff can still set a photo per page in the Studio. The cover lives in `art` in `lib/projects_content.php` and the photo stays in `img`, so undoing this means pointing the cards back at `img`.

Committed images sit in `/assets/img/<dir>/<name>-<width>.webp` sets. `Thumbs::url()` and `Thumbs::srcset()` pick from those sets and label each file with its real width, so a set that stops at 1920 never claims 2560.

The desktop nav keeps every label on one line. When the row is too wide (long labels, a translation, larger text), `avh.js` first tightens the spacing (`avh-snug`) and then falls back to the menu button (`avh-tight`).
