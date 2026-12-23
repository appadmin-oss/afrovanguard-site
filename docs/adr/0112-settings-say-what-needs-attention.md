# 0112: Settings say what needs attention, and who changed them

- **Status:** Accepted
- **Date:** 2026-12-23
- **Decided by:** the owner ("Improve settings")

## Context

ADR 0110 put the settings in one place. Using them still had these gaps:

- **A feature could be on with its key missing.** For example, web search set to Brave with no Brave key, mail sent only through Apps Script with no secret, or the AI switched on with no provider key at all. Nothing said so until the feature failed quietly in use.
- **Test results were thrown away.** A Test button showed its answer once. Nobody could tell whether a connection had worked yesterday.
- **A refused value was wiped.** When one field was refused on save, the screen redrew and lost what had been typed, together with the reason.
- **Leaving the page lost unsaved changes,** with no warning.
- **Changes were recorded as "admin",** not as the person who made them, and the log called every change an "AI setup value".
- **Rules could not be searched,** and there was no way to see which ones had been changed from their defaults.

## Decision

- **`AvSettings::NEEDS`** lists what each choice needs: about 30 rules covering mail, SMS, WhatsApp, Turnstile, Google sign-in, Workspace sync, recordings, reviews, web search, read aloud, the notetaker and the assistant's provider.
- **`AvSettings::health()`** lists what needs attention, worst first:
  - stored keys this site cannot read back;
  - the AI switched on with no provider key;
  - a choice whose key is missing, naming the missing settings;
  - a connection whose last test failed.
- **The attention list comes first on Setup.** Each line links to the field that fixes it, or to its test. When everything is fine, it says so.
- **Test results are kept** in `av_settings_checks` (migration 0062), one row per test: the result, who ran it and when. Each Test button shows its last result. Running a test updates the attention list.
- **Your typing is kept:**
  - The Save button says how many changes are waiting ("Save 2 changes").
  - Leaving the page with unsaved changes asks first.
  - A refused field keeps what was typed, shows the reason beside it, and stays unsaved. The message names the setting as the screen does, not by its key.
- **Changes carry a name.** Each value is saved under the person who changed it, and the field shows "Changed (date) by (person)". The log entry reads "Updated N setup values".
- **Rules** get a search box and an "Only rules changed from their default" filter.

## Consequences

- A new setting that only works with another one should add a line to `NEEDS`. The test checks that every name in it exists.
- The attention list is advisory: it never blocks a save.
- Test details are kept for 500 characters. They are the humanised answer, which never holds a key.
