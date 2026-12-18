# ADR 0070: Cormorant is the serif again; its African letters are adapted from Gentium

- **Status:** Accepted
- **Date:** 2026-12
- **Supersedes:** ADR 0066 (Gentium Book Plus as the whole serif). Amends ADR 0059 for 28 letters.

## Context

ADR 0066 put Gentium Book Plus in place of Cormorant Garamond across the site as a quiet trial. The brand owner ended the trial: the face was "way off" from the brand. The site's serif is Cormorant.

The trial's reason still stands. The African letters ADR 0059 drew from Cormorant's own strokes were faulty: hooks and tails assembled from other letters (f's arch, j's tail) did not read as one design. Gentium was made by SIL for African and other minority languages, and its versions of those letters are well drawn and tested by readers.

## Decision

1. **Cormorant Garamond is the serif everywhere again**: web, mail, the PDF card, images and certificates. P57's changes are reverted. The site serves no Gentium file.
2. **28 letters are Gentium's shapes, made to sit in Cormorant**: ɓ Ɓ ɗ Ɗ ɖ Ɖ ƙ Ƙ ƴ Ƴ ɛ Ɛ ɣ Ɣ ɲ Ɲ ʋ Ʋ ʒ Ʒ ʃ ʔ ɦ Ɍ ɍ Ƒ Ɵ ɵ. `tools/fonts/africa_from_gentium.py` does this for each of the five site weights, from SIL's unmodified TTFs in `tools/fonts/src/`:
   - **Fit.** Each letter is mapped onto Cormorant through its base letter (ɓ through b, Ƙ through K). Heights are mapped zone by zone: descender, x-height, cap height and ascender. Width and advance scale by the base letter's ratio. Mark anchors move with the outline, so tone marks still land on the letter.
   - **Thin.** Gentium is a sturdier text face, with stems of 80 units where Cormorant has 59 at 400, and bars of 41 where it has 15. Unthinned, the letters stood out bold. The tool measures both fonts per weight (the stem of l, the bar of e). It insets the outline by half the stem difference across, and by half the bar difference upright (by squashing the outline, insetting, and stretching it back). Measured after the step, the stems and hairlines are within about 10% of Cormorant's own.
3. **The other letters stay Cormorant's own** (ɔ Ɔ ǝ Ǝ and the letters with marks, as in ADR 0059).
4. **Credit.** Every file holding these outlines names SIL in its copyright string (OFL condition 2). Gentium reserves no name, and Cormorant reserves none either. The patch files keep their name "Cormorant Garamond Africa". The notices are in `assets/site/fonts/licenses/`.
5. **One build.** `build_cormorant.py` runs the adaptation last, so a full rebuild keeps these letters. The adaptation can also be run on its own over the shipped TTFs, and running it again gives the same outlines.

## Consequences

- The brand looks as before. Hausa, Fulfulde, Ewe, Twi and Kanuri text uses well-formed letters at the same weight as the words around them.
- A change to the thinning must be checked by eye: render the letters next to b d k y e at 400, 600 and 500 italic. The tests guard that the script, the credit and the weight rule are in place. They cannot judge the look.
- Owner: the brand owner (to be named by the executive sponsor) decides on the serif. The script is the procedure. Anyone can rerun it with `python3 tools/fonts/africa_from_gentium.py`.
