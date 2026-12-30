# ADR 0163: A "Claim my seat" button on the circle invitation

- **Status:** accepted, 2026-12-30.

## Context

Leadership expected the WhatsApp circle invitation to have a button, not a long link in the text. WhatsApp only allows buttons in a template that Meta has approved, and the current template (`av_member_love`) has none.

## Decision

- **A second template, `av_circle_seat` (MARKETING).** Its body is "Afrovanguard, with love: {{1}} / From our hearts to yours: {{2}} / Tap the button below to claim it. You can change what you receive in your member portal." It has one URL button, "Claim my seat", whose URL is `<site>/portal/go.php?{{1}}`. The member's own signed, tracked link fills `{{1}}`, so taps are still counted and still open their COI page.
- **It is in the Studio's "send all to Meta" list**, with a sample link. The next press submits it, and "check with Meta" records the decision. The button is part of the change check, so a changed button is sent again.
- **It switches itself on.** When the template is recorded as APPROVED, an invitation with an open seat is sent with it: the words carry no link, and the button carries the link. Until then, and for the "every circle is full" invitation, the message goes as now, with "👉 Claim your seat:" and the link in the text. The Studio preview shows "[ Claim my seat ]" when the button will be used.

## Consequences

- Nothing changes for members until Meta approves the template. Approval usually takes minutes to a day, and Meta can refuse it. If it does, the reason shows in the Studio list.
- Template fixed text can have line breaks, so with the button the message is also laid out in three short paragraphs.
