# 0050 — One bio limit, and bios tidied on save

**Status:** Accepted (2026-12-16)

## Context

A person's bio had three limits. The joining step ("A few lines about you") allowed 600 characters. The portal's "Your bio" allowed 1,200, and the Studio allowed 2,000. Someone who wrote 700 characters at joining was told it was too long, while staff could write three times that for them. The joining text was also squashed onto one line, so paragraphs were lost.

## Decision

- `lib/Bio.php` holds the one limit, `Bio::MAX` = 2,000, the Studio's limit. The joining step (`MemberSetup::LIMITS['about']`), the portal bio (`av_team_set_bio`), the directory's "what you do" (`MemberRoster`), the Studio (`ProfileAdmin::LIMITS['bio']`) and the AI draft (`ProfileAi::BIO_MAX`) all read it. Every bio box writes it as `maxlength` and shows a live count (`assets/site/bio-count.js`).
- `member_profiles.about` becomes TEXT (migration 0031, plus `MemberRoster::ensure()`).
- Every save path runs `Bio::tidy()`, so people can just type. It fixes form, never words:
  - spacing, and stray or repeated punctuation;
  - brackets and `--` dashes;
  - a capital at each sentence start, but not after e.g., i.e., titles or initials;
  - "i" becomes "I";
  - a full stop at the end of a line of four or more words;
  - `-`, `*` and `•` lines become bullets;
  - text typed with caps lock on becomes sentence case.
  
  Paragraphs stay. Tidying twice changes nothing. The portal puts the tidied text back in the box after saving.

## Consequences

- Sentence-casing caps-lock text also lowers names in it ("LAGOS" becomes "lagos"). Only text that is mostly capitals, with at least 20 of them, is treated this way. Acronyms in ordinary text are left alone.
- The tidy does not split a word from a known domain ending ("site.com"), and links are still refused in bios.
- To change the limit, change `Bio::MAX` alone. `tests/bio.test.php` fails if any screen keeps its own limit.
