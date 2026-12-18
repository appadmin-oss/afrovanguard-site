# Speed and accessibility — what keeps pages light and usable

## Weight
- **Fonts**: browsers get WOFF2 subsets (`assets/site/fonts/*.woff2`, about 0.4 MB
  for all eleven, against 2.8 MB of TTF). The TTFs stay: dompdf and the card
  renderer read TrueType, and `fonts.css` lists WOFF2 first, TTF second, so each
  reader takes what it can. Source Sans 3's subsets are `AfrovanguardSans-<w>.woff2`,
  built and renamed by `python3 tools/fonts/build_sans_subsets.py` ("Source" is a
  Reserved Font Name, and a subset may not carry it). Cormorant Garamond's TTFs and
  WOFF2s are compiled together with the Africa files by
  `python3 tools/fonts/build_cormorant.py` (below); their ranges are in
  `tools/fonts/cormorant-coverage.json`.
  The ranges keep Latin Extended Additional and combining marks (Yorùbá's ẹ ọ ṣ
  and tones) and the naira sign.
- **The serif is Gentium Book Plus** (ADR 0066): `GentiumBookPlus-<Style>.woff2`
  (Regular, Bold, Italic, BoldItalic; about 70–80 KB each), built from SIL's TTFs by
  `python3 tools/fonts/build_gentium.py`. A page normally loads Regular only (weights
  400–600), Bold only where a rule asks for 700. It carries the African letters itself,
  so it needs no AfricaSerif file. The Cormorant files above are kept unused, as the
  way back.
- **African letters and scripts** (`assets/site/fonts/africa/`, ADR 0057) are separate
  files, declared in `fonts.css` under the same family names with a `unicode-range`, so
  a page downloads one only when it holds one of its letters (an English page downloads
  none). Declare each at the exact weights of the core faces: Chrome never mixes a
  range-weighted face (`300 800`) into an exact `400`. To rebuild:
  - `AfricaSans-<w>.woff2`: Source Sans 3's own African letters,
    `pyftsubset SourceSans3-<w>.ttf --flavor=woff2 --layout-features='*' --no-hinting --unicodes="$AFR"`,
    then rename the font (name IDs 1–6) to "Afrovanguard Africa Sans": "Source" is a
    reserved name, and the licence forbids it on a modified copy.
  - `NotoSans-africa.woff2`: Noto Sans (variable, latin-ext) subset to `$AFR`.
  - `AfricaSerif-<w>.woff2` (400, 500, 600, 700, 500 italic) and every
    `CormorantGaramond-*` file: `python3 tools/fonts/build_cormorant.py` (needs
    glyphsLib, fontmake, fonttools, brotli). It downloads the designer's Glyphs master
    sources (sha256-pinned), adds the African letters in both masters from his own
    strokes (`tools/fonts/cormorant_africa.py`, `tools/fonts/strokes.py`), compiles the
    Garamond instances with fontmake, then subsets. It refuses to finish if a letter
    `fonts.css` sends to AfricaSerif is missing. Check new letters at large size before
    shipping (ADR 0059).
  - Ge'ez, Tifinagh and Arabic: Noto Sans/Serif Ethiopic, Noto Sans Tifinagh, Noto Sans
    Arabic, Noto Naskh Arabic, as Google Fonts serves them.

      AFR="U+0181,U+0186,U+0189-018A,U+018E-0192,U+0194,U+0198-0199,U+01B2-01B4,U+01DD,U+0250-02AF,U+02BC,U+1E12-1E13,U+1E3C-1E3D,U+1E4A-1E4B,U+1E70-1E71"

  Each face's `unicode-range` is the letters its file actually has (read its cmap), so
  a letter one file lacks falls to the next. Licences: `fonts/licenses/africa-fonts-OFL.txt`.
- **The seal**: the nav uses `av-seal-96.png` (18 KB); screen cards and
  celebrations `av-seal-256.png`. `av-seal.png` (640 px) is for print and the
  NGG card export only (CardBundle finds it by that path).
- **Libraries load when needed**, not with the page: in the Volunteer dashboard
  FullCalendar (the Calendar view), uPlot (My record's chart), Tom Select (adding
  somebody to a team) and SortableJS (the minutes editor) are fetched on first use.
  The organogram's drawn chart (`/people/organogram/`) fetches d3-org-chart 3.1.1
  (MIT) on d3 7.9.0 (ISC) and d3-flextree 2.1.2 (WTFPL), self-hosted under
  `assets/vendor/<name>@<version>/` with their licences, only when the chart is
  shown (wide screens); phones and large text use the navigator and never load it.
- Every local CSS/JS URL is stamped with its hash (`av_asset()`,
  `tools/stamp-assets.php`), so a cached copy is never the wrong one.

## Accessibility (WCAG 2.1 AA, checked with axe-core)
- Announcements go through live regions that exist from page load (a region
  added at the moment it speaks is often not read); errors are assertive.
- Toggle groups (filters, channels) are `role="group"` with `aria-pressed`,
  not tablists; real tabs move with the arrow keys.
- Anything you can drag you can also move with buttons (“Move up / Move
  down”), and the new position is spoken.
- Charts have a table view; calendar events and month changes are named.
- The dashboard's minute-by-minute refresh waits while focus is inside it, so
  a screen reader's place is not moved.
- Colour contrast at least 4.5:1 for text, in light and dark themes.
