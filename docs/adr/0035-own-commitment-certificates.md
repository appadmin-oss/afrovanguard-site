# ADR 0035: Members issue their own commitment certificate once they qualify

- **Status:** Accepted
- **Date:** 2026-12

## Context

Quarterly commitment certificates (ADR 0032) were issued in bulk by staff. The member brief asked that a member who reached the 500 CPI minimum can make their own certificate, and that certificates show on the member's profile.

## Decision

- The portal Membership page shows a "Your commitment and certificates" card. It has this quarter so far, last quarter's CPI and tier, and every valid certificate with its check link.
- A member may issue the certificate **for the previous quarter only**, and only when that quarter's CPI is 500 or more (`MeetingDiary::issueOwn`). The current quarter is not finished, so it cannot be certified.
- The account comes from the session, never from the request. The action is CSRF-checked, limited to five an hour, and audited as `commitment_certificate_self`. A second request for the same quarter is refused (`exists`).
- The People profile shows the count of commitment certificates and a link to the latest, and the timeline lists each one. Both follow the member's "show my activity" choice, like the rest of the work record.

## Consequences

- Staff bulk issue still works and uses the same code (`issueOne`), so a certificate looks the same however it was issued.
- A member who misses the window can still be issued one by staff.
- To undo: remove the button and the `issue` action in `portal/commitment.php`. Certificates already issued stay valid.
