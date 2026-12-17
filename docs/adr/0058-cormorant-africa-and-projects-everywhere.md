# ADR 0058: Africa's letters in Cormorant's own strokes; renamed Source Sans subsets; Projects in every portal

- **Status:** Accepted
- **Date:** 2026-12
- **Supersedes:** ADR 0057's serif choice and its note on the core subsets

## Context

- ADR 0057 drew Africa's letters in headings with Gentium Book Plus. It sat beside Cormorant but was not Cormorant, and the organisation wants headings that are Cormorant.
- No published cut of Cormorant has ɓ ɗ ƙ ƴ ɛ ɔ ǝ ɖ ɣ ʋ and the rest.
- The site served subsets of Source Sans 3 under that name. "Source" is a Reserved Font Name under the SIL OFL, and a subset is a Modified Version, which may not carry it. Licence files for Cormorant Garamond and Source Sans 3 were missing.
- Projects appeared in the portal only for confirmed members, volunteers and Studio staff. Anyone else (an account still waiting for confirmation, a NextGen Vanguard whose account is a learner record) found the section gone with no explanation.

## Decision

- **Serif.** `tools/fonts/build_africa_serif.py` builds the missing letters from Cormorant Garamond's own outlines at every weight the site uses (400, 500, 600, 700, 500 italic):
  - twins Cormorant already has: ә for ə ǝ, Ә for Ə, ӡ Ӡ for ʒ Ʒ, Đ for Ɖ;
  - mirrors: c C for ɔ Ɔ, з З for ɛ Ɛ, E for Ǝ;
  - f's hook on b d k h B D K; j's tail on d n N F, and for ʃ; r's flag on y Y; u and o halves for ʋ Ʋ; v V with Cormorant's ring for ɣ Ɣ; Cormorant's circumflex below for ḓ ḽ ṱ.
  - Each file is about 5.5 KB (Gentium's were up to 32 KB), named "Cormorant Garamond Africa" (Cormorant reserves no name). Gentium is gone.
- **Sans.** `tools/fonts/build_sans_subsets.py` rebuilds the web subsets from Adobe's TTFs as `AfrovanguardSans-<w>.woff2`, named "Afrovanguard Sans" inside. The TTFs stay unmodified for dompdf. The CSS family alias stays 'Source Sans 3' so no stylesheet changes.
- **Licences.** `cormorant-garamond-OFL.txt` and `source-sans-3-OFL.txt` are added; `africa-fonts-OFL.txt` describes the built serif.
- **Projects.** The section is listed in every portal. Who may run projects is `WorkProjects::allowed`: members, volunteers, Studio staff and now active NextGen Vanguards, unless declined as a member. Anyone else sees why and a link to their membership, never the form; the endpoint still refuses them.

- The face also carries combining tone marks with anchors on each built letter, and ɍ Ɍ ɵ Ɵ.

## Consequences

- A letter the script does not build (most of the IPA block) falls back past Cormorant to the next serif in the stack. Add it to the script, look at it large, and the range follows the cmap.
- Constructed letters are good, not hand-drawn. A type designer could refine them later without touching the CSS.
- A vanguard can lead and be tagged in projects. Publishing still needs staff review, and nobody decides a project they are on.
