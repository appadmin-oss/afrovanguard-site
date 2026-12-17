# ADR 0057: Translated pages keep Afrovanguard's names, and the site's own faces carry Africa's letters

- **Status:** Accepted
- **Date:** 2026-12
- **Builds on:** ADR 0056 (the language picker)

## Context

After the picker (ADR 0056), the owner asked for two more things.

- "The projects and CACENTRE and other Afrovanguard related terms should not be [translated]."
  - Google translated product names ("Afrovanguard Diary" became "Ìwé Ìròyìn Afrovanguard").
  - It translated project titles ("Saturday reading drive") and could turn names such as Blessing or Precious into words.
- "Sort font issues/limitations."
  - The site's faces are subset to keep pages light, and neither has every letter African languages use.
  - Cormorant Garamond (headings) has none of ɛ ɔ ɓ ɗ ɣ ʋ.
  - Source Sans 3 (text) has most of them in its full files, but the site's subset left them out. Even the full files lack Hausa's ƙ ƴ and Venda's ḓ ḽ ṋ ṱ.
  - Neither face has Ge'ez (Amharic, Tigrinya), Tifinagh (Tamazight) or Arabic.
  - A Hausa heading drew "miliyan ɗaya" with one letter in the phone's own font, bolder than the rest. A phone without Ge'ez showed Amharic as boxes.

## Decision

**Names**

- `lang.js` holds one list of Afrovanguard's terms (`KEEP`): CACENTRE, NextGen Vanguard, VanQuest, Africa GATES, Circle of Influence, the Diary, the Academy, Chioma, the programmes and others.
- It also keeps any project or person the page names in its structured data (`Project`, `Person`, `Organization`).
- It also keeps the words of any link whose words are its own address. For example, `/projects/record/2-saturday-reading-drive/` reading "Saturday reading drive". A link reading "Read the record" is still translated.
- Every person's name is marked where it is drawn (`av_name_html`).
- Kept words are wrapped `notranslate` / `translate="no"` before Google's engine runs. Content added later (search results, Chioma's replies) is kept the same way, before Google reaches it.
- The spaces either side go inside the kept word. Google trims the words it translates, and "with Afrovanguard" would otherwise read "withAfrovanguard".
- Nothing is touched on an English page.

**Letters and scripts**

- Separate faces are declared under the same family names ('Source Sans 3', 'Cormorant Garamond'), each limited by `unicode-range` to the letters it brings.
  - Every existing rule gets them without change.
  - A page downloads one only when it holds one of its letters, so an English page downloads none.
- **Sans:**
  - first Source Sans 3's own African letters (a renamed subset);
  - then Noto Sans for the few it lacks.
- **Serif:** Gentium Book Plus (SIL, made for African languages; an old-style face that sits beside Cormorant), as a renamed subset.
- **Scripts:**
  - Ge'ez: Noto Sans and Noto Serif Ethiopic;
  - Tifinagh: Noto Sans Tifinagh;
  - Arabic: Noto Sans Arabic and Noto Naskh Arabic.
- Each face is declared at the exact weights of the core faces. Chrome first picks the faces whose weight matches best, and a face declared as a range never joins an exact weight. This was found and fixed in testing.
- **Script styles:** `lang.js` names the script on the page.
  - Arabic loses the site's letter-spacing, which pulls joined letters apart.
  - Arabic, Ge'ez and Tifinagh get no faked italics, and headings get a little more line height.
- **RTL:** the header seal's gap uses `margin-inline-end`, so it holds in right-to-left.
- **Licences:** all SIL OFL, in `fonts/licenses/africa-fonts-OFL.txt`. Gentium and Source Sans reserve their names, so their subsets are renamed "Afrovanguard Africa Serif" and "Afrovanguard Africa Sans".

## Consequences

- A new programme name must be added to `KEEP`. The test pins the main ones.
- A name the page neither lists nor links (a person mentioned in an article's text) can still be translated. Rarely, a common word that is also a kept name (Vanguard) stays in English inside a translated sentence.
- Translated pages draw African letters in a matching face. Amharic and Arabic readers download about 400 KB of fonts once; nobody else downloads any.
- The core files (`SourceSans3-*.woff2`, `CormorantGaramond-*.woff2`) are unchanged and keep their names. They are subsets that predate this decision. If Adobe's reserved name "Source" matters to the organisation, they should be renamed the same way.
