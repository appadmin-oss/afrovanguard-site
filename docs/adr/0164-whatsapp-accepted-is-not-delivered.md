# ADR 0164: WhatsApp accepted is not delivered

- **Status:** Accepted
- **Date:** 2026-12-30

## Context

Members were not receiving WhatsApp messages, yet the send log showed no errors. Kapso answers 200, with a message id, as soon as Meta accepts a message. Meta can still refuse to deliver it a few seconds later, for example when the WhatsApp Business account has no payment method (131042), the template is not approved in that language (132001), or the number is not on WhatsApp (131026). That refusal exists only in the message's status history, which the site never read. So `engage_sends` recorded `ok = 1` for messages that never arrived.

## Decision

The Studio asks Kapso what became of a message. This is a read of Kapso's own record and needs no new table and no webhook.

- `EngageChannels::waDelivery($wamid)` reads `GET /platform/v1/whatsapp/messages/{id}` and returns:
  - the status;
  - Meta's error code and words;
  - a plain-language meaning from `WA_CODES`;
  - the recipient, masked.
- `EngageChannels::waFailures()` reads the number's last 20 outbound messages with status `failed`.
- In System → Member messages → Channels:
  - a WhatsApp test now follows its message for up to 40 seconds and says "Delivered" or shows Meta's reason;
  - a new button, "Show failed WhatsApp messages", lists failures with what each code means.
- Both actions are management-only and POST, which also makes them CSRF-checked, and both are audited. Phone numbers are masked to the last four digits.

## Not done

- No status webhook. Kapso can send one per number, but it needs a public endpoint with signature checks and a place to store each status. That is a larger change, and the cause has to be found first.
- `engage_sends` still records "accepted" as `ok = 1`, because it does not store the message id. If failures turn out to be routine, a later change should store the id and mark refusals.
