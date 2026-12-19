# 0021 — Give an amount, we place it: gifts placed by urgency, on verified money only

- **Status:** Accepted (2026-12). Batch G1 in `docs/enforcement.md`; `lib/GivePlace.php`; `tests/giveplace.test.php`.

## Context

The `/give` page asked a donor to do the sorting: read every appeal, need and item, decide which mattered most, then buy whole units of one thing. A payment for an item went to the general fund with the item's name in a note. Staff then pressed "Fund" by hand, so the count on the page was only as current as somebody's inbox. Most donors want to give an amount and trust us with the rest. Some want to put ₦3,000 toward a ₦4,500 set of books.

## Decision

- **One urgency order, used everywhere.** `GivePlace::queue()` lists every open target: today's and this week's needs on live appeals, then priced items on the standing list or on a live appeal. A draft appeal's items are never a target. The score is:
  - **what it is:** today's need 100, this week's 80, a one-off need 60, an item 40;
  - **its appeal:** marked urgent +25, closing within a week +15;
  - **how near done:** close enough to finish +10. That means a quarter or less left, or at most ₦20,000.
  - Ties go to the cheapest to finish. Time beats everything else, because yesterday's lunch cannot still be bought. The page's "where a gift goes first" list, the amount placer, the item order within a category and Chioma's `give_where` tool all read this one order.
- **The server plans; the browser never sends lines.** The page sends an amount and at most one target key. `init_payment` plans again from those, holds the plan against its own payment reference once a gateway has accepted the transaction, and refuses the payment if the plan cannot be held. Nothing is charged before that point.
- **Placed only on verified money, once.** `Donations::storeIfNew()` is the road every verified gift takes: `record_donation`, the webhook, a confirmed bank gift. When the donation is new, it calls `GivePlace::settle()`. Settle claims the plan first, and writes each credit under a unique (reference, target) key before applying it. A retried webhook and a racing `record_donation` therefore place a gift once. Paystack's verified amount wins over the planned one.
- **What no longer fits.** If somebody else finishes a target while the card form is open:
  - in "place" mode, the money goes to the next most urgent thing;
  - in "only" mode (the donor chose this one thing), it stays with the gift as unrestricted money, rather than going to something the donor did not pick.
  - The donation itself is always stored in full first. Placement is bookkeeping on top of it.
- **Any amount toward an item.** `av_appeal_items.pledged_ngn` holds verified money toward the next unit. `Appeals::creditItem()` rolls whole units into `qty_funded` and keeps the remainder. "Finishes this" and the progress bar both count the held money.
  - `qty_funded` has exactly two writers: `fundItem()` for what staff count by hand, and `creditItem()` for verified money. A unit closed by hand clears the money held toward it, so the bar never counts it twice.
- **Naira only.** A gift in another currency is still stored and receipted; it is not split.
- **No second-person hold.** `NgvLedger::HOLD_ABOVE` and `Approvals` are for staff moving money. Here the donor directs their own gift, the money is already verified, and every settle is logged to `AdminAudit` (`give`, `place_settle`, by `payment`).

## Consequences

- Item and need counts move by themselves when a gift is verified. Staff "Fund" stays for goods and gifts made in person.
- A gift through the CACENTRE hosted checkout keeps its plan but is placed only if that gift is ever recorded on this site. This is the gap already named in `init_payment`.
- Without JavaScript, the placer still draws the plan from `?give=`. Its "Give" link then goes to `/donate.html`, where the gift is unrestricted and not placed.
- Staff who can open the appeals console see a "Staff view" bar on `/give` with links to edit each appeal. The page is then sent `Cache-Control: private, no-store`.
- Undoing this means removing the `storeIfNew` hook and the `place` field in `init_payment`. Held plans then simply never settle.
