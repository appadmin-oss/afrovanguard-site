# Learners, members and certificates — runbook

| | |
|---|---|
| **Owner** | Academy Registrar (placeholder role; until it is filled, the Studio admin who runs the Academy) |
| **Version** | 1.0, 5 December 2026 |
| **Applies to** | Studio → People → **Learners & certificates**; `/academy/<course>/certificate`; `/academy/verify.php` |
| **Code** | `lib/AcademyPeople.php`, `lib/CertRegister.php`, `admin/learners.js`, the `people_*` and `creg_*` actions in `admin/api.php` |
| **Review** | Every 12 months, and whenever the screens or the rules below change |

## Who may do this

- **Studio admin and Super Admin only.** Editors write content, not people records. They get *403* from every action here, and the screen is hidden from them.
- An LMS **coordinator** (`lms_users.role = coordinator`) has no access through their Academy role. If they need this screen, a Super Admin adds them as a Studio **admin** (Team & roles). That way there is one place where access to personal data is granted, and one list to review.
- Why: the list and the record hold personal data covered by the Nigeria Data Protection Act 2023. They show only what you need to support a learner: name, email, membership, Academy role, progress, grades and certificates. They show no phone number, birthday or address.
- Opening a person's full record (`people_view`), exporting (`people_export`) and downloading a certificate (`cert_download`) are each written to the audit trail (Studio → Activity, area *academy*). Open records only when you need them.

## 1. Find a learner

1. Open Studio → People → **Learners & certificates** → **People**.
2. Search by name or email. Narrow the list with the filters:
   - **Academy role**
   - **Membership**: members or not
   - **Course**
   - **Status**:
     - *in progress*: something done in the last 14 days
     - *stalled*: an unfinished course with nothing done for 14 or more days, counted from enrolment
     - *enrolled, not started*
     - *completed*: holds a valid certificate
   Then choose **Apply**.
3. Sorting and pages run on the server, so the list is complete however many people match.
4. **Export these as CSV** downloads exactly the filtered view.
   - Cells that could run as a spreadsheet formula are written as text.
   - The export is logged with its filters and row count.
   - Keep the file only as long as you need it, then delete it.

Academy accounts and organisation members are the same person record (`lms_users`), so each person appears once. Membership means:

- an account above *learner*, a NextGen Vanguard, or somebody the office has verified, and
- not somebody the office has declined.

Dues come from their membership payments.

From the **Members** drawer, the **Academy** box gives a short summary. **Open their full Academy record** opens this screen.

## 2. Read their progress

Choose the person's name. The record shows:

- **Each course**:
  - lessons done out of the total, and the date of their last activity
  - quiz attempts
  - graded items, with the standing towards the pass mark (team-graded courses use `Grading::standing`; quiz/assignment courses use the courseware grades)
  - the **final grade**: the grade recorded on the certificate when there is one
- **Certificates**, each with its status and history.
- **Membership**: member or not, dues state, centre and date joined.

## 3. Issue a certificate (staff)

Most certificates are issued automatically when a learner meets the course requirements. Issue one by hand only for a real reason, such as an offline cohort or a paper record that needs reconciling.

1. Go to **Certificate register** → **Issue a certificate**. You can also choose **Issue a certificate** on the course in a person's record.
2. Enter the learner's email, the course and a **reason**. The reason is required.
3. If the learner has **not** met the requirements, the issue is refused.
   - An admin may tick **override** and write a second reason saying why the override is justified.
   - Both reasons are stored on the certificate (`issued_by`, `issue_reason`) and recorded in the history as *Issued by override*.

## 4. Revoke a certificate

1. Find the certificate in the register or in the person's record, and choose **Revoke**.
2. Write the reason. The reason is staff-only and is **never** shown publicly or to the learner.
3. What happens:
   - **Nothing is deleted.** The row stays, with `status = revoked`, `revoked_at`, `revoked_by` and `revoke_reason`.
   - The verify page shows **"Certificate revoked — Revoked on <date>"**.
   - The learner's certificate page stops serving the image. It says the Academy has withdrawn the certificate and gives the Academy's email address.
   - Finishing the course again does not re-issue it.

The old **Revoke** and **Issue** buttons on a course roster in the Academy Studio now also need a reason. Until they ask for one, they refuse and point here.

## 5. Reinstate a certificate

1. Choose **Reinstate** on the revoked certificate and write the reason.
2. The certificate becomes valid again and verifies as authentic. The revocation stays in its history.

## 6. Names on certificates

- Before a certificate is first drawn, the learner confirms the exact name to print. The form warns: *"This cannot be changed later without contacting the Academy."* The name is stored on the certificate (`printed_name`, `name_confirmed_at`).
- If a learner writes in to correct their name:
  1. Check their identity.
  2. Choose **Correct name** and enter the new name and the reason.
  3. The old and new names are kept in the history. The verify page shows the printed name.

## 7. Download a certificate for someone

Choose **View**, **PNG** or **PDF** on any certificate, including a revoked one, kept for the record. Each download is logged.

The certificate shows:

- the confirmed name
- the course
- the final grade, when there is one
- the hours of learning (the sum of the lesson durations)
- the course's learning outcomes (one per line in the course's *Outcomes* field)
- the serial and the verify address

## 8. Answer a verification query

Someone such as an employer asks whether a certificate is genuine.

1. Ask for the serial number. It is printed at the bottom of the certificate and starts with `AV-` for a course or `AVP-` for a programme.
2. Point them to `https://afrovanguard.org.ng/academy/verify.php`, or check it there yourself. The page answers *verified*, *revoked on <date>* or *not found*.
3. If they need more detail, search the serial in the **Certificate register**. Tell the enquirer only:
   - whether the certificate is valid
   - the learner's printed name
   - the course
   - the issue date, and the revocation date if it was revoked
   Do **not** give the revocation reason or any other personal data without the learner's consent.
4. *Not found*: check the characters with the enquirer. O and 0 are easy to confuse, and serials use 0–9 and A–F. If it is still not found, the Academy did not issue it.

## The audit trail

- Every issue, override, revoke, reinstate, name confirmation and name correction is written to `certificate_events`. The register shows it under **Recent changes**, and each person's record shows their certificates' history.
- Each of those actions is also mirrored to `lms_audit` (Studio → Activity), together with views, exports and downloads.

## Deploy notes

- The schema change is additive (`db/schema.sql` and the MySQL and PostgreSQL files):
  - new columns on `certificates`: `status`, `revoked_at`, `revoked_by`, `revoke_reason`, `printed_name`, `name_confirmed_at`, `issued_by` and `issue_reason`
  - a new `certificate_events` table
- The automatic schema sync applies it on the first request after deploy. `CertRegister::ensure()` also adds the columns on demand.
- Existing certificates read as `valid`. Their learners are asked to confirm their name the next time they open the certificate.
- Programme certificates (`AVP-`) are unchanged: they cannot be revoked here and do not ask for a name.
