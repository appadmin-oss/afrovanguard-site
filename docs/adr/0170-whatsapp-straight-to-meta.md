# ADR 0170: WhatsApp can go straight to Meta's Cloud API

- **Status:** Accepted
- **Date:** 2026-12-31

## Context

Kapso's free plan stopped every WhatsApp send in December with "Free plan message limit (2,000/month) reached". The office number was also linked to the WhatsApp Business app, and Kapso counts every message on the number, sent or received. Office chats over Christmas used up the 2,000, although the site had sent 7. Pro (about $25 a month for 100,000) would lift the cap, but the user chose not to keep a middleman between the site and Meta.

Meta's Cloud API takes the same message format Kapso forwards. Kapso's paths are Meta's under `api.kapso.ai/meta/whatsapp`. So the site can call `graph.facebook.com` directly, with a System User token, and keep its templates, its phone number ID and its WhatsApp Business Account ID. Meta has no platform cap; it bills each delivered template to the card in Business Manager.

What Kapso also gave us was a record of each message's fate (delivered, or refused with a code). Going direct, that record exists only if Meta can tell us, and Meta tells us through a webhook.

## Decision

- **Provider setting.** `AV_WA_PROVIDER`: `kapso` (the default, unchanged) or `meta`.
  - With `meta`, sending, template submission and template status go to `graph.facebook.com` with `Authorization: Bearer <AV_META_WA_TOKEN>`. The Kapso key is never sent.
  - WhatsApp is not ready until the chosen provider's key and the phone number ID are both set.
- **Webhook.** `integrations/whatsapp.php` → `WhatsAppWebhook`.
  - The GET handshake answers only if a verify token is set and matches, and echoes only a plain challenge.
  - Every POST must carry Meta's `X-Hub-Signature-256` over the exact body, made with the app secret. With no secret set, nothing is kept.
  - Only events for our own phone number ID are kept.
  - Numbers are stored masked (`+234 ••• ••• 1234`). Records are kept 120 days.
- **Studio checks.** Under `meta`, the three checks (one message's delivery, recent failures, this month's use) read `wa_events` instead of Kapso, in the same shapes, so the Studio is unchanged.
- **Schema.** Migration `0084_wa_events` + `WhatsAppWebhook::ensure()`.

## Consequences

- No cap and no platform fee. Meta's per-delivery charge for marketing templates remains, whoever is chosen.
- Delivery history begins when the webhook is subscribed. Earlier messages are not in it.
- Meta's webhook is unauthenticated except for the signature, so the app secret must be set before subscribing. Until then reports are refused (503), not stored.
- Switching back is one setting. Kapso's readers are untouched.
