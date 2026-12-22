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
- **Look:** Afrovanguard's own design, calm and still:
  - cream paper in a thin gold frame;
  - Cormorant for the greeting, the site's sans for the body;
  - the seal by the signature;
  - a small dark gift card laid straight across the letter's top edge.
  It is a native `<dialog>`, so focus stays inside, Escape closes it and focus returns. **Nothing moves.** The first version had the letter rise in and the card drop after a 0.7 s delay. The owner found it too animated, and the letter stayed hidden until they clicked. It now opens at once and stands still, and a test pins that.

## Revision, 2026-12-22: smarter, Wrapped, WhatsApp

The owner asked for it "smarter and better", for "a content for everyone", for an Afrovanguard Wrapped share card, and for a WhatsApp engagement template.

- **Smarter letter:** more facts:
  - gate check-ins, Academy lessons, goal steps, goals reached (in their own words), mentees and days on the site;
  - their busiest month;
  - one word for their year (Builder, Learner, Guide, Present or Quester), from where most of it went;
  - a "together" paragraph with what all members did;
  - one next step: their own written goal step, else one that fits their word, else an open invitation.
- **Content for everyone:** a member with nothing counted gets:
  - a welcome that does not say what they missed;
  - the together paragraph;
  - an invitation to choose one thing for the new year.
  Their card reads "Beginning".
- **Afrovanguard Wrapped** (`lib/YearWrapped.php`, `portal/wrapped-card.php`):
  - a 1080 × 1920 PNG, the shape of a Status;
  - shows their photo or the seal, first name, word, up to four numbers, a first-person line and the together numbers;
  - only for the member themselves, only in season, cached privately.
  "Share my year" turns the letter over to the card:
  - on a phone, the share sheet gets the picture itself;
  - elsewhere, WhatsApp opens with the caption, and "Download my card" saves the card to attach.
  The card and caption never show a goal's words or the next step.
- **WhatsApp:**
  - `{year}` in broadcasts is each member's own line, empty out of season;
  - three starters sit in `YearLetter::TEMPLATES`: thank-you, welcome back and a Wrapped nudge. Picking one in the Studio's broadcast form ("Start from a template") only fills the form, so a second person still approves before anything goes.
  - `docs/templates/whatsapp-member-engagement.md` has the copy-paste versions for groups.
- The Pulse card is no longer what "Share my year" opens.

## Revision 2, 2026-12-22: the opening, the name, {portal}, everyday templates

- **The opening:** the owner asked for an opening that makes people say "Wow!". It plays in under three seconds:
  1. A sealed envelope drops in.
  2. The seal bursts into gold.
  3. The flap opens and a small letter slides out.
  4. That letter grows into the real one, already carrying its greeting (a shared-element move), so it never shows as a blank card.
  5. The lines arrive, the gift lands with its numbers counting up, and the seal stamps by the signature.

  It is safe by construction:
  - It runs on the Web Animations API from `portal/yearletter.js`. The stylesheet never hides anything, so if motion fails the letter is simply there. (v1 hid the letter until a click; that must not come back.)
  - A tap or any key skips it, and a safety stop ends it at 4.5 s.
  - People who ask for reduced motion get none. A second opening is a short rise.
- **On a phone** the letter is a full sheet. The close button stays at the top and the actions stay at the bottom, both always in reach.
- **The name:** no member reads "Wrapped". The card is "My year with Afrovanguard" and the messages say "your year card". The class name `YearWrapped` is internal only.
- **{portal}:** a placeholder for the link to the member's portal, built from the site's address.
  - It works in the heading, the message, the SMS/WhatsApp text and the Link box.
  - The Studio's "Insert the portal link" button puts it at the cursor.
  - The broadcast save check now accepts `{year}` and `{portal}` (it had refused `{year}`, so the year-end templates could not be saved).
- **Templates are data** (`lib/EngageTemplates.php`, table `engage_templates`, migration 0056):
  - Seeded with 16 everyday templates in four groups (Everyday; Meetings and events; Learning and growth; Membership) plus the 3 year-end ones.
  - Seeding is by key and never overwrites an edit or brings back a retired template.
  - Staff can save the form as a new template, update one, or retire one. These are editor capabilities, CSRF-checked and audited.
  - A template never sends.
  - Words in `[square brackets]` are for the writer to fill in, and a broadcast cannot be saved while any remain.

## Revision 3, 2026-12-22: the opening and the card, rebuilt

The owner found the envelope opening and the first card design "terrible", so both were rebuilt from research, not patched:
- **Motion:** keep it short, use ease-out, give it one purposeful moment of celebration, and never block the content.
- **Share cards:** a tight palette, one type system, a clear structure, and the member's own data as the hero.

- **Opening (about 1.3 s; readable from the first frame):**
  1. The letter rises.
  2. A narrow light passes over it once.
  3. The lines settle in.
  4. The gift drops on with one small settle and counts up.
  5. The seal stamps by the signature with a single gold ripple.

  The envelope, the confetti and the dimmed room are gone.
  - It ends by 1.65 s, and a safety stop ends it at 2.5 s.
  - A tap on a button during it still works.
- **Card:** a poster, in three colours (deep green, gold, cream) and two typefaces.
  - A gold sun with radiating rings holds the photo or the seal.
  - The member's word is the hero, sized to always fit.
  - Up to four numbers sit in tiles.
  - The "together" numbers and the address close it.
  - It is laid out from the bottom up, so short and long cards both fill the space, and drawn at double size and scaled down, so the curves are smooth.
  - The zigzag bands and stacked centred headings are gone.

## Revision 4, 2026-12-22: the opening follows the order of opening a real letter

Revision 3 dropped the envelope, and the owner pointed out that it no longer showed a letter being opened: "it needs to be logical". The envelope is back, built differently.

- **The steps run in a fixed order:**
  1. the sealed envelope rises;
  2. the seal breaks;
  3. the flap opens, and past upright it falls behind the letter;
  4. the letter itself slides out;
  5. the envelope drops away;
  6. the gift lands and counts up, and the seal stamps by the signature.
- **One named timeline holds the steps** (`T` in portal/yearletter.js), and a test fails if they fall out of order or the opening runs past 2.6 s.
- **No stand-in letter:** the real letter starts inside the envelope, which is sized and placed around it. The swap from a small letter to the real one, which caused the earlier "ballooning", is gone.
- **Gone for good:** the confetti and the dimmed room.
- **A tap during the opening only skips it:** a tap on a button still works, and a tap anywhere else never closes the letter.

### Revision 4a, the same day: the envelope polished

The owner's verdict was "cool, but could be better", so the envelope got three changes:
- **Whole envelope:** it floats in the lower part of the screen instead of being cut off by its bottom edge. While part of the letter is still inside, that part is hidden below the envelope's bottom edge, which is tracked every frame.
- **Drawn as SVG:** the envelope has gold-edged folds, a soft shadow and a warm light inside that shows when the flap opens.
- **Seal and letter:** the seal cracks in two and the halves fall away, and the letter lifts slightly toward the reader as it comes out.

When the opening ends, the halves are removed and the letter is never left cut off. Tests guard both.

## Consequences

- No schema change. `user_prefs` already exists.
- To change the wording, edit `YearLetter::compose`. To change the season, edit `FROM` and `UNTIL`.
- To remove the letter, drop the include in `portal/views/today.php`.
