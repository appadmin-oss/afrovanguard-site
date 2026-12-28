# 0142: The COI register seeds the founding circles

- **Status:** Accepted (2026-12-28). Amends ADR 0141: the daily run forms nothing until the register is loaded.

## Context

The organisation set out its founding circles in the Generational COI document (22 December 2026): nine circles, COI 001 to 009, with 46 people over three generations. Each Lead also sits in the circle above (Rule of Continuity). Under ADR 0141 the site forms circles by itself, oldest account first. If it ran first, it would build a lineage that contradicts the register.

## Decision

- `lib/CoiRegister.php` holds the register as data: the code, the generation, the Lead and five members of each circle. Nothing in it is an account.
- **Names link to existing member accounts; no account is created.**
  - A name matches when an account has the same words in any order (ignoring "Van." and case).
  - If only one account contains all the words of the name (for example "Simeon"), that is a part match, shown for staff to check.
  - When two or more accounts fit, or none, staff choose, either from a list or by member number. Nothing is guessed.
  - A name left unresolved is skipped and reported.
- **Loading** (Studio > Mentorship > Circles > The COI register):
  - Each Lead's circle opens under its COI name. A circle the Lead already leads is reused and renamed.
  - Each circle's members are placed. Anyone the site seated elsewhere moves. Anyone else in these circles is told, and the daily run places them again.
  - Leads keep their seat above.
  - Loading again changes only what differs.
- **Refusals:**
  - the same account matched to two places (other than being a Lead and a member of the circle above);
  - staff who are themselves in the register, who must have another member of staff load it.
  The action is management-only, CSRF-checked and audited.
- **Until the register is loaded, the daily run forms no circle and hands over no Lead.** The hand-over count (`circles_generational_since`) starts from the first daily run after loading.

## Consequences

- The register's PCD approval rule for new Leads is replaced by ADR 0141: every member leads the next generation. Omolola and Olajumoke are placed as listed. The four patrons aren't in the register.
- The site's generation numbers start at 1, so the register's Generation 0 shows as Generation 1.
- To change the founding circles later, staff place, move or hand over in the Studio as usual. The register is a one-time load, not a constraint.

## Amendment 1 (2026-12-28): patrons stand outside the circles

The team confirmed that patrons are kept out of circles.

- A patron is an account whose email is on an active People-page row with the Patron tier (`Circles::isPatron`). The team register links that email.
- The site never places a patron and never makes one a Lead, even an approved mentor.
- Their COI onboarding shows only the profile and the charter steps, and the COI page tells them they stand outside the circles.
- Staff can still place a patron by hand if one asks to join.
- A patron with no email on the People page isn't recognised, so link the row's email for each patron.

## Amendment 2 (2026-12-28): the site loads the register itself

The owner asked for the register to load automatically, and for members not to be promised a place "within a day" while it hadn't loaded.

- **The first scheduled run after upload loads it** (`CoiRegister::autoLoad`, from `Circles::daily`, before the once-a-day gate). It is audited as "the site".
- **Only exact name matches are placed.**
  - The site places a name only when it matches one account word for word.
  - A part match (such as "Simeon"), a name with two accounts or a name with none waits for staff.
  - A circle whose Lead waits is not opened, and its members are listed as waiting for it.
- **Staff are emailed** (admins and superadmins) with the names that wait. They choose the accounts in the Studio and load again, which changes only what differs.
- **If one account is matched twice,** nothing loads and staff are told once.
- **The site holds back while founding names wait** (`CoiRegister::holding`, meta `coi_register_pending`). It places nobody else, so a founding seat is never given to someone off the list. The hold ends when staff resolve every name, or after 7 days (`HOLD_DAYS`), whichever comes first. After that the usual daily placing resumes.
- **The wording is honest.** While the register waits or holds, a member with no circle reads "Your circle is being set up from the founding list. You get an email when you are placed." (`Circles::waitLine`, used on the COI page, by its next step and in onboarding). Afterwards it reads "within a day".
- **There is an off switch.** `circles.register_auto` (Studio > Rules, default 1) turns this off, and the register then waits for staff as before.
- **Staff-action rules.** The load is the site's action, not a member of staff's, so there is no CSRF check and no own-record check. A staff load in the Studio keeps all four guards.

## Amendment 3 (2026-12-28): the first load annuls earlier circles; full names from the People page

- **Earlier circles are annulled on the first load.** The owner asked for the circles formed before the register to be annulled. The first load, by the site or by staff, closes every open circle (`Circles::annulAll`) before it opens COI 001 to 009, which now always open fresh.
  - Members' places and their mentorships end.
  - Pending requests are declined, and sessions still to come are cancelled.
  - The circle's record, including sessions held and attendance, is kept.
  - Once the founding circles are placed, anyone who had a place and is still without one is emailed. They are told their circle was annulled and that the site will place them.
  - The annulment is audited as "the site". Later loads annul nothing.
- **Full names.** The register document gave four people only part of their names. The live People page gives them in full: Simeon Rekedei, Joseph Whensu, Akanla Kehinde Clara and Rhodar Ojo Aduragbemi. The register now uses those names, so they match an account exactly when the account carries the same name.
- **Not on the People page.** "Christiana" (COI 009) and "Talabi Oluwaseyi" (COI 007) aren't there, and "Temitope Adebayo" is listed twice. Staff choose these accounts in the Studio if they don't match.
- **To undo:** annulled circles can't be reopened automatically. Staff open and place by hand.


## Amendment 4 (2026-12-28): "Your circle" no longer says "Find a circle"

- **What was wrong:** the "Your circle" box on My circle (in the Circle of Influence and in the portal) still said "You are not in a circle yet … Find a circle". With generational circles the site places members, so this sent them looking for a circle they cannot join on their own.
- **Decision:** both boxes now use `Circles::notPlaced()`. It gives the same wording as the Overview:
  - while the founding list loads: "Your circle is being set up from the founding list";
  - afterwards: "The site places you in a circle within a day";
  - for a patron: that they stand outside the circles.
- **The button** now reads "How you are placed" (for a patron, "How circles work"). "Find a circle" stays only where generational circles are off.
- **Proof:** `tests/coinotplaced.test.php`. Breaking any of its cases fails 2 checks.

## Amendment 5 (2026-12-28): opening the Circle of Influence runs the circle job when it is due

- **What was wrong:** after the upload, members still saw no circle. Only the host's scheduled task (`tasks/cron.php`) loaded the founding list and placed people. Where that task does not run, or runs without the right key, nothing ever happens.
- **Decision:** `Circles::catchUp()` runs `Circles::daily()` when it is due: the founding list has not loaded, or the job has not run today.
  - It runs from the page when a member opens the Circle of Influence or the portal's circle section (`Circles::catchUpLater()`), after the page has been sent, so nobody waits.
  - It runs at most once every 15 minutes.
  - It is taken with a compare-and-set on `circles_catchup_at` (`Circles::claimCatchUp()`), so two page views never run it at once.
  - The scheduled task still runs it as before. Whichever comes first does the day's work.
- **Proof:**
  - `tests/coicatchup.test.php`: 8 checks. Breaking any of its five guards fails at least 1.
  - On a dev copy, one visit loaded the register and opened its circles.
