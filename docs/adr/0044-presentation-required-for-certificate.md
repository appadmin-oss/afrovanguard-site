# ADR 0044: Where a course requires the panel presentation, no certificate stands without it

- **Status:** Accepted; amended by ADR 0047 (required on every course)
- **Date:** 2026-12
- **Supersedes:** part of the Phase 3 rule in `lib/PanelReview.php`

## Context

Phase 3 gated new certificates on a released, passing panel result, but left certificates "already issued untouched". It also let an admin's override (`CertRegister::issue`) and a reinstatement skip the presentation. The organisation's rule is stricter: for a course that requires the presentation, the presentation MUST be done for certification. Certificates held without it are to be revoked.

## Decision

- **Sweep.** `PanelReview::revokeUnpresented()` revokes every valid certificate on a course with the presentation on whose learner has no released, passing result. The fixed reason is `PanelReview::NO_PRESENTATION`. It runs once on every site (`bootSweep`, meta `panel_unpresented_sweep_v1`) and again whenever staff turn a course's presentation on. Each revocation goes on the certificate's trail and the panel log. The Studio reports the count.
- **No way around it.** A staff override cannot issue the certificate without the presentation, and a reinstatement is refused until the learner passes.
- **Coming back.** When a learner's passing result is released (or amended to a pass), a certificate revoked with exactly that reason is reinstated by the system. A certificate revoked for any other reason stays with staff.
- **Unchanged.** Courses with the presentation off are not swept.

## Consequences

Learners on such courses lose certificates they held. The public verify page then shows them as revoked, until they present and pass. Learners are not emailed by the sweep. Turning the presentation on is now a heavier act, and the Studio says so before saving. Undoing this means turning the presentation off (with a reason) and reinstating certificates by hand.
