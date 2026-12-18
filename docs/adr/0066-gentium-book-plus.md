# ADR 0066: Gentium Book Plus is the site's serif, as a quiet trial

- **Status:** Superseded by [ADR 0070](0070-cormorant-with-gentium-letters.md) (the trial ended: the serif is Cormorant again)
- **Date:** 2026-12
- **Supersedes:** the serif choice in ADRs 0058–0059 (Cormorant Garamond with African letters added in its sources). The Source Sans 3 decision stands.

## Context

The site's serif was Cormorant Garamond. Cormorant has none of the letters African languages use beyond Yoruba (ɓ ɗ ƙ ƴ ɛ ɔ ŋ …), so ADR 0059 drew them into the designer's sources and compiled our own fork. Keeping a font fork alive needs type-design skill, and nobody owns that. It fails the "repeatable" and "owned" tests. Cormorant's old-style figures also read poorly in stats.

The docs also said the body font was Montserrat. What ships is Source Sans 3 (as the renamed "Afrovanguard Sans" subsets), and Studio uses Geist.

Leadership chose Gentium Book Plus and asked for it to go live quietly, to see whether anyone notices.

## Decision

- **Gentium Book Plus** (SIL International, OFL 1.1, no Reserved Font Name) replaces Cormorant Garamond everywhere the serif is drawn:
  - every stylesheet and inline stack, and the display token;
  - mail, where the font family is named;
  - the member card PDF (dompdf), share images (GD), certificates, the organogram and the constitution.
- **Weights:** Book Regular is about as heavy and wide as Cormorant 600, so 400–600 draw Regular and only 700 draws Bold. A certificate's reference name therefore keeps its size, and layouts keep their widths.
- **Files:** SIL's TTFs, unmodified, for dompdf and GD. WOFF2 subsets for browsers come from `tools/fonts/build_gentium.py` and keep Latin with every extension, IPA, the combining marks and all OpenType features, so stacked tone marks position correctly. Ge'ez, Tifinagh and Arabic fall back to the same Noto faces, declared under Gentium's family name.
- **Unchanged:** the Cormorant files, declarations and build tools stay in the repo, unused. No rule names Cormorant, so no browser downloads it, and one `git revert` restores it.
- **Docs now match the code:** `docs/design-system.md` records the typefaces, roles and an owner line, and Montserrat is gone from it.

## Consequences

- One maintained upstream (SIL), no fork, and full African Latin coverage without patch files.
- Pages download about 70 KB of serif instead of about 38 KB per Cormorant weight. Most pages need one file.
- Gentium's line metrics are taller (1.465 em against 1.211), which matters wherever `line-height: normal` applies. The certificate and image renderers' stored metrics were re-read.
- **Review:** at the first leadership meeting after 2027-01-31, keep or revert, and record the outcome in `docs/design-system.md`. A brand owner should be named for it.
