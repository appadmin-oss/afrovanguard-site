# 0012 — Public forms are guarded in layers, and refused senders are told it worked

- **Status:** Accepted (2026-12). Batch F1 in `docs/enforcement.md`; how to run it: `docs/form-protection.md`.

## Context

The public forms (contact, mentor sign-up, Diary, birthday wishes, NGV registration, summit tickets) had a honeypot and a few per-IP limits each. Spam reached staff inboxes and the Diary, and staff had no way to block a sender, a range or a phrase without a code change.

## Decision

- **One guard for every public form.** `FormGuard::check()` runs before a form does anything. Its layers run cheapest first: honeypot, the staff block list, rate limits, automatic blocks, Cloudflare Turnstile when its keys are set, then a spam score from the text.
- **Refused senders are told it worked.** A blocked or held submission gets the form's success reply. A spammer learns nothing about which check caught them. Only a sender who is going too fast is told the truth ("please wait"), because that is usually a real person.
- **Doubt is held, not dropped.** A middling score (5 to 8) waits for a person to release or discard it. Only a high score, the block list, the honeypot or a failed "required" Turnstile drop a submission.
- **Automatic blocks are short.** 5 refusals in 24 hours block an IP or email for 7 days, never for good. A shared IP (a school, a café, a mobile network) recovers by itself.
- **The safeguarding report form is not guarded.** A report about harm to a child or a vulnerable person must reach the safeguarding desk at once. Holding one for a person to release could delay it by days, and the desk already reads every report. `never_drop` exists in `FormGuard` for any future form that must hold rather than drop; the safeguarding form does not use it.
- **Headers are only believed from a proxy.** The country (`CF-IPCountry`) is used only when the request came from a Cloudflare address or one in `AV_TRUSTED_PROXIES`, as the client IP already was (`av_peer_is_proxy()` in `lib/security.php`).
- **Little is kept, briefly.** Decisions and their IPs are kept 30 days and pruned daily by cron. Full fields are kept only for held submissions, until a person acts.

## Consequences

- A real person caught by mistake gets no error to report. Staff must check the Held queue, and the runbook says so.
- A released NGV application or summit ticket is emailed, not processed: someone enters it by hand.
- Spam aimed at the safeguarding form reaches the desk. That is accepted as the cost of never delaying a report.
- Country blocks do nothing when the site is not behind Cloudflare.
- Turnstile in "required" mode stops visitors whose browsers block Cloudflare's script, so it stays on "score" except during an attack.
