# 0115: The constitution says the COO leads the Executive, and it is public; the birthday email speaks as Afrovanguard

- **Status:** Accepted (2026-12-23). Completes the constitution part of 0114.

## Context

ADR 0114 put the Chief Operating Officer at the head of the Executive in the directory and the organogram, but left the constitution alone. Article X still vested executive administration in the President and called the COO the President's "principal operational deputy". The owner asked for the constitution to be fixed, for its page's layout to be fixed, and for it to go live.

The /constitution/ page was members only (`ConstitutionDoc::PUBLIC = false`, noindex). On a phone, the whole contents list came before any text, followed by an empty gap: the rail kept room for the cookie notice even when it did not scroll by itself. The "Not yet in force" note cited Article XXV, but adoption is under Article XXVI.

The owner also said the redesigned birthday email (0114) "needs improvements" and that its message "does not feel Afrovanguard": it read like a greeting from any organisation.

## Decision

**The constitution** (docs/governance/constitution.md):
- Article X §1(1): the Executive comprises the COO and the other Chief Officers, and is led by the COO.
- Article X §1(2): the President and Chief Servant is the principal leader, sets direction, and the COO answers to them for the Executive's work. Board oversight and the Trustees' powers are unchanged.
- Article X §2(1)(c) and (e): the President gives direction through the COO and holds the COO to account, instead of coordinating or supervising the Chief Officers directly.
- Article X §4(1) and (2)(a): the COO leads the Executive and the Chief Officers as the executive leadership team. §4(4) is unchanged: the COO may not override the independent finance, compliance or audit functions.
- Schedule B: "Principal leadership and direction" is the President; "Leadership of the Executive" is the COO.
- The Explanatory Note records the change. The version date is now 23 December 2026, and the classification is Public.
- The status is still "Draft for adoption": only the bodies in Article XXVI can adopt it. The owner asked for the page's "Not yet in force" notice to be removed, so the status shows only in the line under the title and on the PDF.
- The organogram cites X §1(1), X §4(2)(a) and X §2(1)(e) where it describes these lines.

**Live:** `ConstitutionDoc::PUBLIC = true`. That one switch opens the page and the PDF to everyone, lets search engines index them, and adds the text to site search. The constitution is also in the sitemap.

**Layout:**
- Under 1040px, there is no card above the text. The contents are a slim reading bar that stays under the site header, names the Part being read, and opens the list from an arrow. The listen control is a plain row. (A first version folded the card behind a "Show contents" button; the owner called it terrible.)
- A tapped link folds the list first, measures, then jumps instantly. Without this, the shorter page landed the reader in the previous Part.
- The cookie-notice padding applies only to the desktop rail, which scrolls by itself.
- Desktop is unchanged.

**The birthday email speaks as Afrovanguard:**
- The member's card line (the one on their birthday card) sits in the panel under their name, in italic Cormorant.
- The message is headed "From your Afrovanguard family".
- A line of the Afrovanguard Creed, "for your new year", sits in a cream panel. The line is chosen per person and per year from the Creed's first six lines, the ones that read as a blessing (`BirthdayMessage::creedLine`, read from lib/anthem_content.php).
- The button says "See your birthday wishes", and the note names "your fellow Vanguards".
- The sign-off is the anthem's call, "Africa arise, {name}. Take your place.", then "With love, your Afrovanguard family".
- The AI prompt now gives the movement's voice (warm, dignified, proud of African identity; Vanguards; a force for good) and allows at most one echo of the Creed or the anthem.
- The rule-based closes now say "another year as a force for good" and "the force for good you already are", instead of generic lines.
- The fallback message names the mission: a generation of incorruptible African leaders.

## Consequences

- Anyone can read and download the constitution, and Google can index it. The "Not yet in force" note stays until Schedule G records adoption, and setting Status to "Adopted" is for the adopting bodies.
- The constitution, the directory and the organogram now agree on who leads the Executive.
- With no notice above the text, a reader learns that it is a draft only from the status line under the title and the PDF.
- To make the constitution private again, set `PUBLIC = false`. The page, PDF, robots and search all follow. Then remove the sitemap entry and set the classification back.
- The Creed in emails comes from the one source the anthem page uses, so a Creed edit reaches emails too.
