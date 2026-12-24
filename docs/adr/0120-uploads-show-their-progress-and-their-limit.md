# 0120: Uploads show their progress and their limit

- **Status:** Accepted (2026-12-24)

## Context

After ADR 0119, the owner asked: "How about uploads". An upload showed a spinner and then "Still working…", and nothing more. On mobile data, a photo or video takes minutes, and people could not tell whether it was moving, how long was left, or how to stop it.

A file over the host's limit was worse. PHP drops the whole body of a form post over `post_max_size`, or keeps out a file over `upload_max_filesize`. The endpoint then saw an empty form and answered accordingly, with "Choose a photo" or even "Bad token.", and only after every byte had gone up.

## Decision

- **Progress.** An upload a person starts through `fetch()` (a body with a file, to this site) is sent by `assets/site/busy.js` through `XMLHttpRequest`, which can count the bytes going up. The page script still gets an ordinary `Response`. While it goes:
  - a note says "Uploading “photo.jpg” · 45% · 1.2 of 2.7 MB", with a filling bar and a **Cancel upload** button;
  - once every byte is up, the note says "Processing…";
  - the gold bar at the top fills to the same point.
- **Cancel upload** aborts the upload. The page gets an `AbortError` and the note says "Upload cancelled. Nothing was saved." The page's own abort signal still works.
- **The limit, said first.** Every page carries `<meta name="av-upload-max">`, the smaller of the two PHP limits (`UploadLimit::maxBytes()`). A file over it is refused at three points:
  - the moment it is chosen;
  - before a script sends it (the page gets a 413 it can read);
  - before a classic form posts it.

  The message gives the file's name and size and the limit.
- **The limit, said after.** `UploadLimit::guard()` runs early in `lib/bootstrap.php`. A form post that PHP dropped for its size, or one carrying a file PHP kept out, gets a 413 in plain words: JSON for a page script, a short "File too big" page with "Go back" for a form. Raw bodies (JSON, recordings) are untouched.
- **Classic form posts** with a file keep the browser's own submission and show "Uploading “photo.jpg” (3 MB)… Keep this page open until it finishes". To show their progress, the layer would have to take over the next page. That breaks page scripts, so it was not done.
- `busy.js` now loads before `csrf-renew.js`, so the token renewal wraps it and an upload carries a fresh token.
- Background uploads (the meeting recorder's chunks) are not taken over. Only an upload a person just started is.

## Consequences

- No upload script changed.
- `tests/uploadlimit.test.php` covers the limit, the guard and the wiring. `tests/a11y/busy-ci.js` uploads to a real endpoint over a slowed connection and checks:
  - progress;
  - Cancel upload;
  - the real answer reaching the page;
  - the refusals;
  - axe.
- To undo, remove the upload branch in `busy.js`'s `fetch` wrapper. Uploads then go through `fetch()` again, with the spinner only.
