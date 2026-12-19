<?php
/**
 * tests/enforcement26.test.php — reminders, part 3: courses, reading,
 * mentorship goals, NGV visits, events.
 *
 *   • An assignment's due date passed with no reminder to the learner.
 *   • A book claim sent back for more work sat untouched with no reminder.
 *   • A mentorship goal's date came and went with neither person reminded.
 *   • An NGV applicant was not reminded the day before their visit, nor
 *     before their invitation lapsed.
 *   • Members heard about events only if they went looking.
 *
 * Behaviour. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e26 = Database::pdo();
Notifications::ensure(); Prefs::ensure(); Grading::ensure(); MentorPortal::ensure(); SiteEvents::ensure();
NgvDb::pdo(); NgvReading::ensure();
$sent26 = [];
$cap26 = static function (array $m) use (&$sent26): bool { $sent26[] = $m; return true; };
Mailer::fakeRoads(['smtp' => $cap26, 'resend' => $cap26, 'relay' => $cap26, 'host' => $cap26]);
$mailWas26 = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_DISABLED=0'); unset($_ENV['AV_MAIL_DISABLED'], $_SERVER['AV_MAIL_DISABLED']);
$u26 = static function (string $name) use ($e26): int {
    $e26->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p26.test', 'x', 'member', 'active']);
    return (int) $e26->lastInsertId();
};
$b26 = static function (int $id, string $like = '%') use ($e26): int {
    $st = $e26->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?'); $st->execute([$id, $like]); return (int) $st->fetchColumn();
};
$at26 = static fn(int $secs): string => gmdate('Y-m-d H:i:s', time() + $secs);
$mailsTo = static function (string $email) use (&$sent26): array {
    return array_values(array_filter($sent26, static fn($m) => str_contains((string) json_encode($m), $email)));
};

/* ── An assignment due ──────────────────────────────────────────────── */
$slug = 'p26-' . bin2hex(random_bytes(3));
$e26->prepare("INSERT INTO courses (slug, title, access_type, status) VALUES (?, 'Public Speaking', 'open', 'published')")->execute([$slug]);
$course = (int) $e26->lastInsertId();
$e26->prepare("INSERT INTO graded_items (course_id, kind, title, due_at, status) VALUES (?, 'assignment', 'A two-minute talk', ?, 'published')")->execute([$course, $at26(30 * 3600)]);
$item = (int) $e26->lastInsertId();
$e26->prepare("INSERT INTO graded_items (course_id, kind, title, due_at, status) VALUES (?, 'assignment', 'A later essay', ?, 'published')")->execute([$course, $at26(10 * 86400)]);
$e26->prepare("INSERT INTO graded_items (course_id, kind, title, due_at, status) VALUES (?, 'assignment', 'A draft task', ?, 'draft')")->execute([$course, $at26(30 * 3600)]);
$l1 = $u26('Learner TwentySix'); $l2 = $u26('Handed TwentySix'); $out = $u26('Outsider TwentySix');
foreach ([$l1, $l2] as $l) $e26->prepare('INSERT INTO course_enrolment (user_id, course_id, created_at) VALUES (?, ?, ?)')->execute([$l, $course, $at26(-86400)]);
$e26->prepare("INSERT INTO grade_submissions (item_id, course_id, user_id, submitted_at) VALUES (?, ?, ?, ?)")->execute([$item, $course, $l2, $at26(-60)]);
Nudges::assignmentsDue(); Nudges::assignmentsDue();
ck('reminders P26: a learner is reminded, once, of an assignment due within two days', $b26($l1, 'Due %: A two-minute talk') === 1);
ck('reminders P26: …not of one due later, nor of a draft', $b26($l1) === 1);
ck('reminders P26: …not once handed in, and not if not enrolled', $b26($l2) === 0 && $b26($out) === 0);

/* ── Reading ────────────────────────────────────────────────────────── */
$r1 = $u26('Reader TwentySix'); $r2 = $u26('Fresh Reader TwentySix');
$lagos = static fn(int $secs): string => gmdate('Y-m-d H:i:s', time() + 3600 + $secs);
NgvDb::pdo()->prepare("INSERT INTO ngv_book_claims (member_id, slot, title, author, status, reviewed_at, review_note, created_at, updated_at) VALUES (?, 1, 'Things Fall Apart', 'Achebe', 'resubmit', ?, 'Say what you would do differently.', ?, ?)")
    ->execute([$r1, $lagos(-4 * 86400), $lagos(-9 * 86400), $lagos(-4 * 86400)]);
NgvDb::pdo()->prepare("INSERT INTO ngv_book_claims (member_id, slot, title, author, status, reviewed_at, review_note, created_at, updated_at) VALUES (?, 1, 'Purple Hibiscus', 'Adichie', 'resubmit', ?, 'More.', ?, ?)")
    ->execute([$r2, $lagos(-86400), $lagos(-5 * 86400), $lagos(-86400)]);
Nudges::readingResubmit(); Nudges::readingResubmit();
ck('reminders P26: a book claim sent back days ago is chased, once, with the reviewer\'s note', $b26($r1, 'Your book claim is waiting%') === 1
   && (function () use ($r1, $e26): bool { $st = $e26->prepare("SELECT body FROM user_notifications WHERE user_id = ? AND title LIKE 'Your book claim%'"); $st->execute([$r1]); return str_contains((string) $st->fetchColumn(), 'differently'); })());
ck('reminders P26: …not one sent back yesterday', $b26($r2) === 0);

/* ── Mentorship goals ───────────────────────────────────────────────── */
$mentor = $u26('Mentor TwentySix'); $mentee = $u26('Mentee TwentySix');
$e26->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status, created_at) VALUES (?, ?, 'active', ?)")->execute([$mentor, $mentee, $at26(-30 * 86400)]);
$pair = (int) $e26->lastInsertId();
$today = gmdate('Y-m-d', time() + 3600);
$e26->prepare("INSERT INTO mentor_goals (mentorship_id, title, due_on, status, created_at) VALUES (?, 'Speak at a town hall', ?, 'open', ?)")->execute([$pair, gmdate('Y-m-d', time() + 3600 + 2 * 86400), $at26(0)]);
$e26->prepare("INSERT INTO mentor_goals (mentorship_id, title, due_on, status, created_at) VALUES (?, 'Done already', ?, 'done', ?)")->execute([$pair, $today, $at26(0)]);
$e26->prepare("INSERT INTO mentor_goals (mentorship_id, title, due_on, status, created_at) VALUES (?, 'Far away', ?, 'open', ?)")->execute([$pair, gmdate('Y-m-d', time() + 30 * 86400), $at26(0)]);
Nudges::goalsDue(); Nudges::goalsDue();
ck('reminders P26: a goal due within three days reaches the mentee and the mentor, once', $b26($mentee, 'Goal due %Speak at a town hall') === 1 && $b26($mentor, 'Goal due %Speak at a town hall') === 1);
ck('reminders P26: …not a closed goal, nor one a month off', $b26($mentee) === 1);

/* ── NGV applicants ─────────────────────────────────────────────────── */
$appEmail = 'applicant' . bin2hex(random_bytes(3)) . '@p26.test';
NgvDb::pdo()->prepare("INSERT INTO ngv_applications (name, email, dob, status, created_at) VALUES ('Applicant TwentySix', ?, '2009-01-01', 'booked', ?)")->execute([$appEmail, $at26(-20 * 86400)]);
$appId = (int) NgvDb::pdo()->lastInsertId();
$tomorrow = gmdate('Y-m-d', strtotime($today . ' 00:00:00 UTC +1 day'));
NgvDb::pdo()->prepare("INSERT INTO ngv_bookings (application_id, centre, slot_date, slot_time, status) VALUES (?, 'Ikeja', ?, '10:00', 'booked')")->execute([$appId, $tomorrow]);
$invEmail = 'invited' . bin2hex(random_bytes(3)) . '@p26.test';
NgvDb::pdo()->prepare("INSERT INTO ngv_applications (name, email, dob, status, invited_at, created_at) VALUES ('Invited TwentySix', ?, '2009-01-01', 'invited', ?, ?)")
    ->execute([$invEmail, gmdate('Y-m-d', strtotime($today . ' 00:00:00 UTC -25 days')) . ' 09:00:00', $at26(-40 * 86400)]);
$newEmail = 'newinv' . bin2hex(random_bytes(3)) . '@p26.test';
NgvDb::pdo()->prepare("INSERT INTO ngv_applications (name, email, dob, status, invited_at, created_at) VALUES ('New Invite TwentySix', ?, '2009-01-01', 'invited', ?, ?)")
    ->execute([$newEmail, $today . ' 09:00:00', $at26(-40 * 86400)]);
$r = NgvRegistration::remind($today); NgvRegistration::remind($today);
ck('reminders P26: an applicant is emailed the day before their visit, once', count($mailsTo($appEmail)) === 1 && str_contains((string) json_encode($mailsTo($appEmail)[0]), 'Ikeja'));
ck('reminders P26: an invitation five days from lapsing is chased, once', count($mailsTo($invEmail)) === 1);
ck('reminders P26: …not one sent today', count($mailsTo($newEmail)) === 0);
ck('reminders P26: the daily run reaches the applicants', array_key_exists('ngvVisits', Nudges::cronTick()));

/* ── Events ─────────────────────────────────────────────────────────── */
$ev = 'p26ev-' . bin2hex(random_bytes(3));
$e26->prepare("INSERT INTO av_site_events (slug, title, starts_at, venue, audience, status, created_at) VALUES (?, 'Town hall', ?, 'Lagos', 'members', 'published', ?)")
    ->execute([$ev, gmdate('Y-m-d\TH:i', time() + 3600 + 3 * 86400), $at26(0)]);
$e26->prepare("INSERT INTO av_site_events (slug, title, starts_at, venue, audience, status, created_at) VALUES (?, 'Team retreat', ?, 'Abuja', 'org', 'published', ?)")
    ->execute([$ev . '-org', gmdate('Y-m-d\TH:i', time() + 3600 + 3 * 86400), $at26(0)]);
$e26->prepare("INSERT INTO av_site_events (slug, title, starts_at, venue, audience, status, created_at) VALUES (?, 'Draft gala', ?, 'Lagos', 'public', 'draft', ?)")
    ->execute([$ev . '-d', gmdate('Y-m-d\TH:i', time() + 3600 + 3 * 86400), $at26(0)]);
$member = $u26('Events TwentySix');
Nudges::eventsWeekly(); Nudges::eventsWeekly();
ck('reminders P26: members get the week\'s events once a week', $b26($member, '% this week') === 1);
$st = $e26->prepare("SELECT body FROM user_notifications WHERE user_id = ? AND title LIKE '% this week'"); $st->execute([$member]); $evBody = (string) $st->fetchColumn();
ck('reminders P26: …published member and public events only (not team-only, not drafts)', str_contains($evBody, 'Town hall') && !str_contains($evBody, 'Team retreat') && !str_contains($evBody, 'Draft gala'));
Prefs::set($member, 'nudge_mail:events', '0');
ck('reminders P26: events email can be switched off', !Nudges::emailOn($member, 'events'));

Mailer::fakeRoads(null);
putenv($mailWas26 === false ? 'AV_MAIL_DISABLED' : 'AV_MAIL_DISABLED=' . $mailWas26);
