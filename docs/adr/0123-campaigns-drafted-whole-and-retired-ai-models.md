# 0123: Campaigns drafted whole by AI, and retired AI models replaced

- **Status:** Accepted (2026-12-24)

## Context

The owner wrote: "The engagements is not active. We need a campaign. AI-draft completely. This is a new feature. The AI is not working."

There were two problems.

**The AI had stopped working.** Member messages use the bulk route (`AvRouter::JOB_BULK`), which tries Groq first, then Gemini. Both shipped defaults have been shut down by their providers:

- Groq retired `llama-3.3-70b-versatile` on 16 August 2026, with `openai/gpt-oss-120b` as the replacement ([Groq deprecations](https://console.groq.com/docs/deprecations)).
- Google shut down `gemini-2.0-flash` on 1 June 2026, with `gemini-3.6-flash` as the replacement ([Gemini deprecations](https://ai.google.dev/gemini-api/docs/deprecations)).

So every call on the route failed with "model decommissioned" or "model not found". The same can happen again to any model, and a model set by hand in the Studio is no safer.

**There was no campaign.** The team could write one broadcast at a time. Bringing quiet members back takes several messages that build on each other, and the team wanted the AI to write the whole series.

## Decision

### Retired models (`lib/AiModels.php`)

- Each provider has a list of models known to be retired, and an ordered list of successors.
- Every client's `model()` (Groq and other OpenAI-wire providers in `AiCompat`, `Gemini`, `OpenAi`, `AvBot`) goes through `AiModels::pick()`. A retired model, whether a default or set by hand, is replaced before anything is sent.
- When a provider answers that a model is gone (decommissioned, not found, does not exist, not supported), `AvRouter::callOne` records the model as gone for 30 days and asks the next successor *on the same call*, up to three times. The answer notes the swap.
- Gone models are kept in `ai_models_gone` (migration 0064), so every request learns from one failure.
- Only those words count. A rate limit, an outage or a bad key is never read as a retirement.
- The shipped defaults are now `openai/gpt-oss-120b` (Groq) and `gemini-3.6-flash` (Gemini).

### Campaigns (`lib/EngageCampaigns.php`)

- **The team gives:** a goal (optional; empty means "bring quiet members back"), a list, 2 to 8 messages, how many days apart, the first day (after today, so there is time to approve), a time, and the channels.
- **What the AI is told:** the list as it is now (its name, size and engagement mix), the send days, and only real things coming up: seasons, published events, and projects that need help. It is told to invent no event, date or number.
- **What the AI writes (`EngageAi::campaign`):** a name, the approach in one sentence, and for each message a heading, the text, an SMS/WhatsApp version and a button.
  - Every piece is checked by the same `clean()` as other member messages, read as a member would read it.
  - A draft that fails is asked for once more, with the reason. If it fails twice, the team is told why.
- **What is saved:** each message becomes an ordinary broadcast linked by `campaign_id` (migration 0065). Each member still gets their own copy, at their own time, outside quiet hours, on the channels they chose, within every provider limit, and never twice.
  - The save is all or nothing. A failure part-way leaves no campaign and no broadcasts.
- **Two people:**
  - A second person approves the whole campaign. The writer cannot: this is refused both here and, underneath, by every broadcast's own check.
  - A message edited after approval waits for approval again, and the campaign shows that.
  - Stopping the campaign stops every message not yet sent.
- **Admin API:** `engage_camp_draft`, `engage_camp_approve` and `engage_camp_cancel` have the broadcast actions' permissions (editor and up, CSRF on every POST). Drafting shares the AI rate limit (20 an hour per person). Each step is written to the audit log.
- **The screen:** Campaigns sits above Broadcasts in Engage, with "Draft the campaign with AI", "Approve campaign" and "Stop campaign". The draft button is off, with the reason, while AI for member messages is off.

## Consequences

- Member messages work again once a provider key is set, and the next retirement fixes itself on the first failed call.
- The retired and successor lists need a look when providers announce shutdowns. An entry that is out of date only costs one failed call.
- Production keys and the AI ledger could not be checked from here. Use the provider Test buttons in System → AI.
- A campaign is only as good as its list. "All members" works, but a list of quiet members (Engagement: Quiet, At risk) is the better first campaign.
