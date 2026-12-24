# 0122: Errors reach screen readers, and writing is not lost

- **Status:** Accepted (2026-12-24)

## Context

The owner asked for another audit after ADR 0121 ("Audit. There's more"). That ADR made sure failures are said. This audit looked for what each screen still left out.

Most screens handle their own saves well. Diary comments, mentoring messages, the wallet's bank details and payments all keep what was typed when a save fails, and say why. The gaps were shared ones:

- **Errors only the eye is told.** 56 places reveal an error box and 37 error boxes in the page markup are not live regions. A screen reader user pressed Send and heard nothing.
- **Writing never sent.** Nothing asked before a page with a long, unsent reply was closed or left.
- **Writing a classic form post took with it.** When the post failed (signed out meanwhile, an expired token, the server down), the next page was all that was left. The writing was gone.
- **A button that does nothing.** A required field in a closed section, or one that is hidden, stops the form. The browser says nothing about a field it cannot show.

## Decision

`assets/site/busy.js` now also does these four things:

- **Tells screen readers about errors.**
  - When a page puts an error reply on screen itself, the reply is also said in the live region, unless the page's own box is already one.
  - Text that appears in an error box (`.err`, `.error`, `.bad`, `[data-err]`, `*-err*`) is said too.
  - Never the site's own note, and never a live region already.
- **Asks before leaving with unsent writing.** A text box or editor holding 30 or more characters that changed since the page opened or since the last save asks before the page is left. Any save that went through counts as saved, including an autosave. `data-no-draft` opts a box out.
- **Gives back writing a failed post took.** On a classic post, each named text box of 40 or more characters is kept for this tab only (`sessionStorage`, never `localStorage`) for 30 minutes.
  - It is dropped the moment the post's page shows it worked.
  - It is kept when that page answered 4xx or 5xx, or is the sign-in page.
  - It goes back, into an empty box only, when the person returns to the form, with the note: "What you wrote was not sent, so it is back in the box."
- **Shows the field that stopped a form.** A closed section holding the field is opened and the field gets focus. A field that cannot be shown is named: "Fill in “Member code” first."

The error pages (403, 404, 429, 500 and 503, built from `lib/errors.php`) now load the script. They are where a refused post lands, and without it they could not mark the writing as not sent.

## Consequences

- **The writing is stored as soon as the post is sent, not after a timer.** In Chrome, the next page can start before a timer runs, and can read storage a moment late, so it is read after the page has loaded.
- **The closed-section check is for other browsers.** In Chromium, the browser's own visibility check already treats a closed `<details>` as hidden. The explicit check is for browsers without `checkVisibility` (Safari before 17.4), where the field still has a box. Only the source checks cover it.
- **Pages that keep drafts still ask on leaving.** The Studio keeps lesson drafts in the browser. Its question on leaving is still right, because a browser draft is not a saved lesson.
- **No false alarms on real pages.** A sweep of real public, portal and admin pages found no stray announcements, notes or questions on leaving. A real chat send asked on leaving before it was sent and not after.
