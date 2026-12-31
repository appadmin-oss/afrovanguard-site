# ADR 0169: member messages may go by Apps Script, and Kapso's monthly use is visible

- **Status:** Accepted
- **Date:** 2026-12-31

## Context

The Studio's "Commonest reason" column (ADR 0168) showed two problems.

1. **Every member email failed:** "SMTP … Username and Password not accepted", and later "Too many login attempts". The organisation's mail goes through Google Apps Script ("my emails send via app script"). However, `Mailer::plan` never offered Apps Script to bulk mail, to keep MailApp's daily allowance free for sign-in codes. So member messages had only SMTP to try, and SMTP was broken.
2. **Every WhatsApp send failed:** "HTTP 402 Free plan message limit (2,000/month) reached". The site's own log holds only a handful of WhatsApp messages, and nothing else is set up on the Kapso project. Nobody could see where the 2,000 went.

## Decision

**Bulk mail by Apps Script.**
- `Mailer::plan` now offers `gas` to bulk mail: `auto` is smtp → gas → resend → host, and `gas` is gas alone.
- Apps Script carries a bulk message only while the allowance the script last reported (`mail.send` returns `remaining`; kept for 24 hours in Database meta `mail_gas_remaining`) stays above `AV_GAS_BULK_RESERVE`. That setting defaults to 100 and is in Rules & AI → Setup → Email.
- An unknown allowance allows a send. The next answer from the script sets the count.
- The legacy relay reports no allowance, so it still never carries bulk mail.

**Kapso's use.** "Show this month's WhatsApp use" (`engage_wa_usage`, management-only, POST, audited) reads Kapso's own message list for the number since the 1st of the month, newest first, up to 3,000 messages. It counts them:
- by direction;
- by status;
- by kind (template name, or text);
- by day;
- and lists the ten numbers written to most, masked.

## Consequences

- Member messages go out by Apps Script on a Workspace account. Set Sending road to `gas` so the broken SMTP isn't tried first, which also stops the failed logins that locked the Gmail account.
- Sign-in codes always keep the last 100 sends of the day.
- The 2,000 can be traced to a direction, kind, day or number.
