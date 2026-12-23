# 0108: Wishes sent in the portal are held

- **Status:** Superseded by [0109](0109-birthdays-reach-everyone-and-ai-checks-wishes.md)
- **Date:** 2026-12-23
- **Decided by:** the owner

## Context

On a member's birthday, the people near them can send a wish from the portal (ADR 0093). The wish reached the birthday member at once, with a bell. Nobody in the office saw it first.

## Decision

A wish sent in the portal is **held**.

- **Where it waits:** in the Studio, under Members > Birthday wishes (`#members/bdaywish`).
- **What the office does:** somebody passes it on or declines it (`BirthdayGifts::decideWish`).
  - Only a wish that was passed on is shown to the birthday member, and only then does their bell ring.
  - A declined wish is never shown.
- **Who decides:** nobody decides a wish they sent or one sent to them. Every decision is audited.
- **What the sender is told:** their wish is with the office and reaches the birthday member once it is passed on.

Wishes sent before this change had already been delivered, so they are recorded as `released`. Migration 0060 adds the columns.

## Consequences

- A wish can arrive after the day if nobody reviews it in time.
- Releasing is a review, not money, so it needs no Approvals hold.
