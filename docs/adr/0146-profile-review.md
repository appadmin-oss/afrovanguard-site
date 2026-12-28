# 0146: Members edit their own profile, and the AI reads the change first; the Circle of Influence moves under Today

- **Status:** Accepted (2026-12-28).

## Context

Members had no place to change their details after joining: the joining step filled the profile once. The owner asked for a place to edit it and said a profile update "must be analysed by AI". The owner also could not find the Circle of Influence: it sat inside the Vanguard Quest group, which can be folded shut. The sidebar foot repeated Sign out (now under the photo) and Accessibility (wanted in Settings), and the Tasks page's form and empty cards were untidy.

## Decision

1. **"Your profile"** is the first page in the You menu (`portal/views/profile.php`, `portal/profile.js`, `portal/profile-update.php`). It edits:
   - first and last name, gender, profession and place;
   - "About you";
   - phone, and the emergency contact's name, relation and phone.

   The date of birth is shown but not edited, because the office corrects it (the birthday gift depends on it). The email is shown.
2. **The check** (`lib/ProfileReview.php`, table `profile_reviews`, migration 0078):
   - The joining rules apply as before (`MemberSetup::check`).
   - A phone number or email in "About you" is refused before anything else, because other members read it.
   - If only numbers or list choices changed, the change is saved at once.
   - If a name, the place or "About you" changed, the AI (bulk route) reads the old and new words:
     - **apply:** saved;
     - **decline** (rude, sexual, hateful, an advert, a joke name, a claimed office): not saved, and the member is told why;
     - **office** (a new name that looks like a different person, or unsure): waits for a person.
   - While the AI cannot answer, the change waits and the cron asks again.
   - The member sees their old details until a change passes, and gets a notification when a waiting change is decided.
   - A newer edit replaces one still waiting.
3. **Privacy.** The AI sees only names, place and "About you", never a phone, the birthday or the emergency contact. The office list shows the same words, never phones. The audit names fields, not values.
4. **The office** decides waiting changes in the Studio (Members, "Profile changes"; `profile_reviews`, `profile_review_decide`, management-only):
   - Nobody decides their own change.
   - A decline needs a reason, which the member is shown.
   - Every decision is audited.
   - It is not money and is undone by another edit, so it needs no second approver.
5. **The Circle of Influence** moves to the top of the sidebar, straight under Today, for everyone.
6. **The sidebar foot** keeps only Main site and dark mode. Sign out is under the photo. Accessibility is in Settings, in the card now called "Appearance and accessibility".
7. **Tasks page:**
   - every field in the add form has one height, font and border;
   - the labels are in sentence case;
   - the "Open to anyone" checkbox is a bordered row;
   - empty cards take one line;
   - status chips look alike;
   - filter tabs scroll on a phone instead of being cut off.

## Consequences

- A member can fix their own details without asking the office, and the office sees only what the AI could not settle.
- A name change to a different person always reaches a person.
- With no AI configured, every word change waits for the office or the cron.

## Amendment 1 (2026-12-28): the Tasks page, redesigned

The owner found the restyled Tasks page still "terrible": five full cards, most of them empty, and an add form of seven fields always open. Now:

1. **The page leads with My tasks.**
   - The add bar is one line: "Add a task" and its button.
   - Due, priority, size, who and "Done when" open in a panel below it once you type or tab in, and close when it is empty and you move away.
2. **Nothing shows until there is something to show.**
   - "Everything you owe" appears only when something is owed.
   - The counters show only when one is above zero, as one line of small pills.
   - The filter tabs show only when there are tasks.
3. **Empty cards shrink.** An empty commitments, report or pool card shows just its title and a grey chip ("None", "Nothing yet", "Empty").
4. **Task rows.** The title gets the room. On a phone, the controls move to a line of their own instead of squeezing the title to one word a line.

