# ADR 0059: Africa's letters added in Cormorant's Glyphs sources, compiled with fontmake

- **Status:** Accepted
- **Date:** 2026-12
- **Supersedes:** ADR 0058's serif build (`build_africa_serif.py`)

## Context

- ADR 0058 built the letters by cutting finished TTF outlines apart and gluing them back with boolean operations (skia-pathops), one weight at a time.
- Seen large, several were faulty, the italic most of all: seams, stray serif stubs, hooks that did not follow the stroke, and weights that did not match one another.
- The established method is different:
  - SIL's font development guide, Google's African Latin work and the OmniLatin tool all work in the design sources;
  - each new glyph is drawn once per master, from the designer's own strokes;
  - every weight is then interpolated and compiled by the same toolchain that built the original.

## Decision

- `tools/fonts/build_cormorant.py` downloads Christian Thalmann's `Cormorant.glyphs` and `Cormorant-Italic.glyphs` from github.com/CatharsisFonts/Cormorant. Both files are pinned by sha256.
- `tools/fonts/cormorant_africa.py` adds 39 letters to both masters (Light, Bold):
  - Each letter is made by editing the designer's own strokes: f's hook spliced onto a stem, j's and Eng's tails, mirrored c, C and з, the question mark's curve for ʔ, and o's bowl for ɣ's loop. Nothing is cut with booleans.
  - The edits are made by `tools/fonts/strokes.py`:
    - curves are split with de Casteljau;
    - two strokes are joined with tapering straight edges;
    - the two masters must stay point-compatible, or the build stops.
  - It also adds anchors for tone marks, and a U+0329 mark.
- fontmake compiles the Garamond instances (Regular, Medium, SemiBold, Bold, Medium Italic), and every weight is interpolated.
- The same build writes all of these files:
  - `CormorantGaramond-*.ttf`, for dompdf;
  - the core `*.woff2`, using the ranges of Google's v4.001 files, from `cormorant-coverage.json`;
  - `africa/AfricaSerif-*.woff2`, for the range `fonts.css` sends to it.
- Layout features are limited to the set in Google's files, which keeps the woff2 sizes the same.

## Consequences

- Core metrics, advances and rendering of existing letters are unchanged from Google's files (checked glyph by glyph). The TTFs are smaller (about 162 KB, against 290 KB).
- The core TTFs are now a Modified Version of Cormorant Garamond. Cormorant reserves no font name, so the name stays.
- Remaining Font Bakery notes:
  - Cormorant's own glyphs;
  - deliberate 1–2° taper corners at stroke joins;
  - one 6° bend in ʋ at 600.
- New letters have no kerning classes, and there are no small caps (neither do Google's files).
- To change a letter, edit its recipe, rebuild, and look at it large in all five faces. The build refuses to finish if a letter that `fonts.css` sends to AfricaSerif is missing.
