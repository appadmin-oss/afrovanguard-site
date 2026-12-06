# Writing guide

These are the words on every button, message and empty page, for members and for staff. Where a test holds a rule, the test is named.

## Plain words, first

- **Say what happens, to whom, in their words.** Write "Your fine of ₦2,000 is paid". Do not write "Transaction status updated".
- **British spelling, Nigerian context:** colour, enrol, organisation, programme. Money is `₦2,000`, with the naira sign and thousands separators.
- **Dates:**
  - "12 Oct 2026" in a sentence;
  - ISO `2026-10-12` in tables and exports;
  - times as 24-hour with the zone when it matters, for example "09:05 UTC".
- **The people:** a *member* (Afrovanguard), a *vanguard* (an NGV member), a *guardian* or *guarantor*, *staff* or *an admin*. The admin area is *the Studio*.
- **No codes or internals.** Do not show `ERR_42`, table names or `null`. Codes go in the log.

## Buttons and links: verb + what it acts on

A control says what pressing it does, and to what:

| Write | Not |
|---|---|
| Record payment · Void fine · Save event | Submit · OK · Save |
| Show fines · Clear filters | Filter · Go |
| Preview the draft ↗ | Preview |
| Don't send · Keep the current format · Go back | Cancel |

- **No bare verbs.** These are banned on their own: review, view, open, details, more, manage, ok, continue, submit, go, save, edit, show, find, filter, send, reject, void, waive, revoke, attach, receipt, preview, reset, lift, excuse, decline, clear, enrol, cancel. `tests/ngvconsole.test.php` sweeps `academy/ngv/`, and `tests/staffui.test.php` sweeps `admin/` and `mentorship/`.
- **↗ means a new tab.**
- **A disabled control says why** in its `title`. For example: "This is your own fine. Another member of staff records a payment, waives it or voids it."
- **A problem shown in a tile links to where it is fixed.** Write "See the 3 members owing", not just "3 owing".

## Confirmations: the question, the consequence, a named way forward

Use `StaffUi.confirm(question, {body, go})`:

- **Question**: what will happen, with the count or amount. For example: "Charge 3 fines (₦6,000)?"
- **Body**: what follows that the person may not expect. For example: "Each member will be told." "This cannot be recalled." "They are NOT emailed."
- **Go button**: repeats the action ("Charge 3 fines"). Never "OK" or "Yes".
- **Back button**: "Go back". It has the focus first, and Escape also means no.

Only ask when the action is hard to undo or reaches other people. Do not ask before routine, undoable actions.

## Errors: what happened, why if known, what to do

1. **What happened**, in the past tense: "The receipt was not accepted."
2. **Why**, if the person can act on it: "The account number does not match the one on file."
3. **What to do next**: "Upload the bank's receipt, or record it as cash."

- Never blame the person. Write "That date is in the future", not "You entered an invalid date".
- A refusal on purpose (a guard) says it is on purpose, and names who can do it instead. For example: "Another admin approves amounts above ₦5,000."
- "Something went wrong" is used only when we really do not know. It always comes with what to try ("Try again in a minute") and a way to reach a person.

## Empty states: what is empty, why it may be, what to do

Use `StaffUi::emptyState(title, body, action)`:

- **Title**: what is empty. "No fines yet." "No fine matches these filters."
- **Body**: the likely reason, or what fills it. "Issue one above, or import a sheet."
- **Action**: the button that does it. "Issue a fine" or "Clear filters".

A filtered list that is empty says it is the filter, and offers "Clear filters".

## Toasts and status lines

- Past tense, a few words: "Fine issued", "Imported", "Cover removed".
- A failure says what did not happen: "Nothing changed — the server gave no reason". It stays up longer.
- Anything the person must read or act on goes on the page, not in a toast.

## Emails and notifications

- **The subject is the news.** "Your fine of ₦2,000 is paid", not "Update from Afrovanguard".
- **The first line repeats it.** The second says what, if anything, they need to do, and by when.
- **One link to act**, written out as words ("See your account"). Not "click here".
- **To a guardian or guarantor**, say why they are receiving it.
