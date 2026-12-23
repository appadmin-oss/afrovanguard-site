# 0116: A quiet constitution page, and the birthday email as a short plain letter

- **Status:** Accepted (2026-12-23). Changes the layout and email parts of 0115.

## Context

The owner said the constitution page was "terrible" on a phone and "horrible" on desktop, and that the birthday email from 0115 (card line, a Creed box, section labels, "Africa arise" twice) felt "too stupid". When asked which direction to take the email, they answered: "How would Anthropic do it?"

## Decision

**The constitution page:**
- One quiet reading surface.
- The hero is the paper colour with a hairline, not a grey band.
- On desktop, the contents are plain text beside a thin rule, with no grey card and no arrows. Only the Part being read shows its Articles, marked by a thin gold bar.
- The text is slightly larger and darker.
- The listen control is a plain row.
- On phones and tablets, the contents are the reading bar from 0115. The "Not yet in force" notice is gone.

**The birthday email:**
- Say less, and make it theirs: the birthday card (seal, "Happy birthday", the name), then "Dear {name}," and their own year (BirthdayMessage).
- Then "Have a wonderful day.", one button ("See your birthday wishes") with one quiet line, and "With love, The Afrovanguard family".
- There are no labels, no Creed box, no slogans and no card line in the panel. `BirthdayMessage::creedLine` is removed.
- The AI is asked for plain, warm, specific words with no slogans, mottos, quotations or exclamation marks. The rule-based closes are plain too.

## Consequences

- Readers of the constitution see the text first, on every width.
- The email's character now comes from the card and the member's own year, not from the movement's slogans. Adding slogans back would go against this decision.
