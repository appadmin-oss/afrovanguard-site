# 0097 — A year-end letter to each member

**Status:** Accepted · 2026-12-22

## Context

The owner sent a holiday note from another product as a reference: "build something like this … Do NOT copy the style." The note is a letter that names the reader, thanks them for the year, and has a gift card laid over it.

## Decision

`lib/YearLetter.php`, drawn on Today by `portal/_year-letter.php`.

- **Season:** 15 December to 6 January. In January the letter is about the year that just ended.
- **Facts from the record only.** These are counted within the year, the way the rest of the site counts them:
  - tasks finished;
  - meetings joined on time that counted;
  - Quest points earned (gains only: fines do not count);
  - circle sessions led;
  - the month they joined, if it was this year.
  Zeros are left out. With nothing counted, the letter still thanks them and claims nothing.
- **Gift card:** "Your year, in numbers", up to three figures. "Share my year" opens the existing Vanguard Pulse card. **It gives no money or dues credit.** A real gift would move money, so it would need Approvals and a ledger entry. That is the owner's call.
- **Opens once.** It opens by itself the first time a member visits Today in the season, unless it is their birthday (the birthday pop-up has that day). Closing it calls `portal/yearletter.php?action=seen`, which:
  - takes the member's own id from the session;
  - is CSRF-checked, same-origin and rate-limited;
  - accepts only the current season.
  The read is stored in `Prefs` as `year_letter_<year>`. After that, "A letter for you" on Today reopens it until the season ends.
- **Look:** Afrovanguard's own design:
  - cream paper with a woven gold band;
  - the seal;
  - Cormorant type;
  - a deep green gift card.
  It is a native `<dialog>`, so focus stays inside, Escape closes it and focus returns. Motion is off for reduced-motion users.

## Consequences

- No schema change. `user_prefs` already exists.
- To change the wording, edit `YearLetter::compose`. To change the season, edit `FROM` and `UNTIL`.
- To remove the letter, drop the include in `portal/views/today.php`.
