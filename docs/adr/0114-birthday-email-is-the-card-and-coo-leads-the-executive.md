# 0114: The birthday email is the birthday card; the COO leads the Executive

- **Status:** Accepted

## Context

**The birthday email.** ADR 0113's first look was a small line-drawn cake. A second, "livelier" try used balloons and a pink and coral page. The brand owner rejected both. The second was "completely off our brand": it brought in colours the brand does not use (coral, teal, violet, pink).

The brand already has a birthday look: the member's birthday card (`BirthdayGifts::cardPng`, ADR 0093). It is night (`#111014`) with a warm glow, a thin gold frame, the seal, "Happy birthday" in spaced gold capitals, the name in large cream (`#F5EDDA`) Cormorant, a short gold rule, and the card's own confetti.

**The Executive.** The site said the Executive is "led by the President and Chief Servant". The organogram put the Chief Officers under the President. The brand owner said the Executive is led by the COO.

## Decision

- **The email is the card, in motion,** inside the standard email frame:
  - two pictures, drawn by `tools/make-birthday-email-art.py`. `birthday-head` is the seal with a gold halo and confetti falling slowly; `birthday-foot` is a strip of confetti. Each is an animated GIF with a still PNG for Outlook;
  - the gold frame is a table border, and every word is live text: "Happy birthday", the name, and "Afrovanguard · {year}";
  - below the card come the member's own message, the ink button and a sign-off;
  - only the card's colours are used. A test fails if coral, teal, violet or the pink page come back.
- **The COO leads the Executive:**
  - the people directory says so, and lists the COO first among its offices;
  - in the organogram, the President and Chief Servant answers to the Board and sets direction. Under the President is the COO, who leads the Executive: the Chief Officers, the Directorates and the institutions sit under the COO.
- `docs/governance/constitution.md` is not changed here. Article X still vests the executive administration in the President. Changing the constitution is for the bodies that amend it. (Later: the owner asked for the text to be amended. See ADR 0115.)

## Consequences

- To change the email's art, edit the script and re-run it. Never edit the GIFs by hand.
- The organogram's notes still cite the constitution's articles. Until the constitution is amended, the chart and Article X disagree on who leads the Executive. (Resolved in ADR 0115.)
