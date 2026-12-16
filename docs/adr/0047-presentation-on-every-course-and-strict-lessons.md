# ADR 0047: The presentation is required on every course; a lesson is finished only when read or watched to the end

- **Status:** Accepted
- **Date:** 2026-12
- **Amends:** ADR 0044 ("Courses with the presentation off are not swept")

## Context

ADR 0044 made the panel presentation required for certification, but only on courses where staff had turned it on. Learners on every other course could still hold a certificate without presenting. The owner asked that "those that got the certificate without the presentation should have theirs revoked", and chose to make the presentation required on every course.

The owner also found that lessons "are not strict". A reading lesson could be marked complete once 40% of its stated length (at most 20 minutes) had passed since it was first opened, whether or not the learner had read it. A video lesson finished itself once the playhead reached 90%, even if the learner had skipped ahead.

## Decision

- **Presentation everywhere.**
  - `PanelReview::REQUIRED_ON_EVERY_COURSE = true`. Every course requires the presentation, including a course nobody has set up, which gets the generated brief and the default rubric.
  - It cannot be turned off. `saveSettings` keeps it on whatever the form sends, and the Studio shows "Required on every course" instead of a tickbox.
- **One more sweep.**
  - `SWEEP_META` moves to `panel_unpresented_sweep_v2`, so every site sweeps once more.
  - This time the sweep covers every course with a valid certificate, not only courses with the presentation turned on.
  - Each certificate held without a released, passing result is revoked with `PanelReview::NO_PRESENTATION`. As before, it is reinstated automatically when the learner passes, and no override or manual reinstatement skips the rule.
- **Reach the end.**
  - "Mark complete" needs the learner to have reached the end of the lesson. The page reports this (`lesson_reached`) and the server records it in `lesson_visits.reached_end_at` / `reached_how` (migration 0028).
  - For a reading, or a lesson with an embedded video we cannot measure, the end is the end of the lesson on the page.
  - For a video file, the learner must have played at least 90% of it. Played time counts, not the playhead position, and plays on earlier visits add up.
  - A scroll does not stand in for a video.
  - Staff can lift the rule for one learner with a new exception kind, `end`. `all` now lifts order, time and the end.
- **More time.** The default minimum time is now 75% of a lesson's stated length (was 40%), capped at 30 minutes (was 20). Each course can still set its own.
- **Not changed** (the owner did not choose these):
  - Time counts from the first opening, not only while the tab is active.
  - Practice quizzes still complete on any submission.

## Consequences

- **Certificates revoked.** The first web request after deploy revokes every certificate held without a passing presentation, on every course. Verify pages show those certificates as revoked until the learner presents and passes. Learners are not emailed by the sweep.
- **Sessions needed.** Learners on courses with no sessions scheduled cannot be certified until staff schedule sessions.
- **Earlier progress stands.** Lessons already marked complete stay complete. The end rule applies to completions from now on.
- **What the end check can and cannot do.**
  - "Reached the end" is reported by the learner's browser. It stops clicking through without reading or watching, but it does not prove attention. A learner who scripts the request can still send it.
  - The minimum time is kept on the server, so a script cannot shorten it.
- **Undoing it.**
  - To restore per-course choice, set `REQUIRED_ON_EVERY_COURSE` to false. Revoked certificates would still need reinstating by hand.
  - To relax lessons, change `CourseRules::DEFAULTS`, or grant `end` exceptions.
