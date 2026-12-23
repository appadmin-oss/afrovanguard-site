# 0104: WhatsApp templates go to Meta in short rounds

- **Status:** Accepted
- **Date:** 2026-12-23

## Context

"Send all templates" in Studio → Channels sent all 20 templates to Kapso one after another, in one request. Kapso passes each one on to Meta, which can take a few seconds. Shared hosts stop a PHP request at about 30 seconds. The owner reported that the templates were "not sending to Kapso". On a test copy, against a fake Kapso, every template arrived, so the send itself works and the live failure comes from the host.

## Decision

- **One request sends only what fits in about 12 seconds.**
  - Each request sends at least one template, so a press always moves on.
  - The answer lists the templates it `tried` and how many are `left`.
- **The Studio asks again until none are left.**
  - It passes the names already tried as `skip`, so nothing is sent twice in one press. A template that was refused is not retried in a loop.
  - The button shows "Sending… N done, M to go".
- **Every answer is HTTP 200.** Send all, Check, the single-template submit and the test message answer 200 even when Meta or Kapso says no, with the reasons in the reply. A host swaps a 5xx for its own error page, which loses the reasons.
- **"Check Meta's decisions" reads 100 templates a page and follows the pages.** Kapso's limit is 100.

## Consequences

A press now makes several requests, about one for every eight templates, instead of one. Going back to a single request would bring back the host's time limit.

Tests in `engagetemplates`:
- the rounds;
- each template sent once;
- at least one template per request;
- no endless loop on refusals;
- paging;
- the 200 answers.
