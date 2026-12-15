# ADR 0038: Every document is checked at verify.afrovanguard.org.ng

- **Status:** Accepted
- **Date:** 2026-12

## Context

Each system checked its own documents at its own address. The Academy used `/academy/verify.php`, and its certificate email linked there with `?id=`, which the page never read: every emailed link opened an empty form. Commitment certificates, reference letters, NGV certificates and receipts each had a page. NextGen Genius used `next…/verify/<number>?c=`. CACENTRE's certificates of service and payslips had their own links. CACENTRE has no letter generator at all, so its letters could not be checked. A person handed one of these papers had to know which site to ask.

## Decision

- **One address.** `verify.afrovanguard.org.ng/<CODE>` or `/<CODE>.<extra>`. The extra is the check part a code needs: an NGV id, an NGG check code, a CACENTRE id and month. The page also takes a pasted code or any older verify link. `VerifyHub::url()` builds every new printed link. `VERIFY_URL` overrides the address.
- **Routing.** The cPanel subdomain points at the site folder. `.htaccess` (mirrored in `router.php`) sends every path on that host to `verify/index.php`, except assets. Nothing else of the main site answers there. `/verify/` works on the main site too.
- **Each prefix is answered by its issuer** (`lib/VerifyHub.php`):
  - Here: AV-, AVP-, AVC-, AVR-, AVD- (the register), AVQR- (cards), NGV-, NGVR-.
  - NextGen Genius: NGG-, NGGV-, NGGS-, MEMQR-. The hub asks `api/hooks/verify.php`, signed with the NGG shared secret under the purpose `verify.`.
  - CACENTRE: CAC- (certificates of service), PS- (payslips). The hub asks `api/verify.php` over the bridge the two sites already share: a v1 token from `CacSso::sign()` on `AV_SSO_SECRET`, for its own door (`aud: verify`, `typ: verify.doc`), with the code inside the signature. That is how the tasks, leads, inventory and Wi-Fi doors work. A token for this door is refused at every other, including sign-in. Faults reach the administrators through `CacBridge`, as on the other doors.
- **No new keys.** Each site is asked on the connection it already has with Afrovanguard: NextGen on its shared secret, CACENTRE on its bridge. A separate verification secret was considered and dropped: one more key to set and rotate, for no gain in separation, since the door name already keeps tokens apart.
  - SUMQR- and VOLQR- are short gate tokens and are not checkable in public.
- **One answer shape, minimal.** Issuer, kind, holder, title, issued, status (valid, revoked, void, replaced) and a few facts. A member card gives only a first name and initial, and NextGen cards no name at all, because their holders may be children. A payslip gives the month, net pay and whether it was paid, never deductions or the bank account.
- **Honest states.** A revoked document says revoked, with the day, never "not found". A wrong check code is "not found", the same as an unknown code. A site that does not answer, or has no secret set, is "could not check", never "fake".
- **The document register** (Studio > People > Document register, migration 0024): letters and papers no system generates, from Afrovanguard, CACENTRE, NGV or NextGen Genius. Each gets a random AVD- code. Never your own document. Withdrawing needs a reason and a second admin (`Approvals`, op `verify_withdraw`), and a withdrawn document still answers, as withdrawn. Both are audited.
- **Old links keep working.** Every earlier verify page stays. `academy/verify.php` now also reads `?id=`, so certificate emails already sent open correctly.

## Consequences

- The subdomain must exist before printed links point at it. Until it does, set `VERIFY_URL` to `https://afrovanguard.org.ng/verify`.
- NextGen's printed documents point at the hub by default. Its config `afrovanguard.verify_url = "self"` restores its own page.
- CACENTRE codes work as soon as CACENTRE runs the branch with `api/verify.php`, if the bridge (`AV_SSO_SECRET`) is already set up. Without it they show "could not check".
- Undoing this means pointing `VERIFY_URL` back at a site page. It does not mean deleting the hub, because printed papers carry its address.
