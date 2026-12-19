<?php
/**
 * tests/courseschedule.test.php — when an Academy course is available
 * (lib/CourseSchedule, ADR 0077).
 *
 *   the Studio's values: Lagos time in, UTC stored, the order checked
 *   enrolment refused before it opens and after it closes or the course ends
 *   enrolled learners: lessons shut before the start, read-only after the end
 *   who is not held: staff, anyone already enrolled, a 'dates' exception
 *   ('all' does not lift the dates)
 *   "Email me when enrolment opens", and the three emails the cron tick sends,
 *   each once
 *   the wiring: pay_init, learn.php, course.php, ac_save, the Studio
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$db = Database::pdo();
$ac = new AcademyRepository();
$lms = new LmsRepository();
CourseRules::migrateOnce();
CourseSchedule::ensure();
LmsDrip::ensure();
Notifications::ensure();
$rand = bin2hex(random_bytes(3));

$mkUser = function (string $who, string $role = 'learner') use ($db, $lms, $rand): array {
    $email = "sched-$who-$rand@test.invalid";
    $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, email_verified, has_password) VALUES (?,?,?,?, 'active', 1, 1)")
        ->execute([ucfirst($who) . ' Dates', $email, 'x', $role]);
    return $lms->userByEmail($email);
};
$utc = static fn(int $ts): string => gmdate('Y-m-d H:i:s', $ts);
$T0 = 1798000000;                      // a fixed "now" (2026-12-23 UTC) for every phase check
CourseSchedule::$now = $T0;
$D = 86400;

/* ══ The Studio's values ═════════════════════════════════════════════════ */

$in = CourseSchedule::fromInput(['enrol_opens_at' => '2027-01-05T09:00', 'enrol_closes_at' => '', 'starts_at' => '2027-01-10', 'ends_at' => '2027-03-01T17:30']);
ck('dates: Lagos time is stored as UTC (9:00am WAT is 08:00 UTC)', $in['ok'] && $in['fields']['enrol_opens_at'] === '2027-01-05 08:00:00');
ck('dates: a date with no time means midnight Lagos time', $in['ok'] && $in['fields']['starts_at'] === '2027-01-09 23:00:00');
ck('dates: an empty box is no limit', $in['ok'] && $in['fields']['enrol_closes_at'] === '');
ck('dates: the stored value goes back to the Studio as it was typed', CourseSchedule::toLocal($in['fields']['enrol_opens_at']) === '2027-01-05T09:00');
ck('dates: and is shown in words, in Lagos time', CourseSchedule::when(CourseSchedule::ts($in['fields']['enrol_opens_at'])) === '5 January 2027, 9:00am'
    && CourseSchedule::when(CourseSchedule::ts($in['fields']['starts_at'])) === '10 January 2027');
$bad = CourseSchedule::fromInput(['starts_at' => 'next tuesday']);
ck('dates: something that is not a date is refused, naming the box', !$bad['ok'] && $bad['field'] === 'starts_at' && str_contains($bad['error'], 'Course starts'));
ck('dates: an impossible date is refused, not rolled over', !CourseSchedule::fromInput(['starts_at' => '2027-02-30T09:00'])['ok']);
ck('dates: a year outside 2000–2100 is refused', !CourseSchedule::fromInput(['ends_at' => '3027-01-01T09:00'])['ok']);
$order = [
    'enrolment closing before it opens' => ['enrol_opens_at' => '2027-02-01T09:00', 'enrol_closes_at' => '2027-01-01T09:00'],
    'enrolment closing as it opens'     => ['enrol_opens_at' => '2027-02-01T09:00', 'enrol_closes_at' => '2027-02-01T09:00'],
    'an end before the start'           => ['starts_at' => '2027-02-01T09:00', 'ends_at' => '2027-01-01T09:00'],
    'enrolment opening after the end'   => ['enrol_opens_at' => '2027-04-01T09:00', 'ends_at' => '2027-03-01T09:00'],
    'enrolment closing after the end'   => ['enrol_closes_at' => '2027-04-01T09:00', 'ends_at' => '2027-03-01T09:00'],
];
foreach ($order as $what => $vals) ck("dates: $what is refused", !CourseSchedule::fromInput($vals)['ok']);
ck('dates: enrolment may close after the course starts (late joiners)', CourseSchedule::fromInput(['enrol_closes_at' => '2027-01-20T09:00', 'starts_at' => '2027-01-10T09:00', 'ends_at' => '2027-03-01T09:00'])['ok']);

/* ══ Where a course stands ═══════════════════════════════════════════════ */

$p = CourseSchedule::phase(['enrol_opens_at' => $utc($T0 + $D)]);
ck('dates: before enrolment opens it is "soon"', $p['enrol'] === 'soon' && !CourseSchedule::canEnrol(['enrol_opens_at' => $utc($T0 + $D)]));
ck('dates: at the moment it opens, it is open', CourseSchedule::canEnrol(['enrol_opens_at' => $utc($T0)]));
ck('dates: at the moment it closes, it is closed', !CourseSchedule::canEnrol(['enrol_closes_at' => $utc($T0)]));
ck('dates: once the course has ended nobody new enrols, with no closing date set', CourseSchedule::phase(['ends_at' => $utc($T0 - 1)])['enrol'] === 'closed');
ck('dates: a course with no dates is open and running, as before', CourseSchedule::phase([]) === ['enrol' => 'open', 'run' => 'running', 'times' => array_fill_keys(CourseSchedule::FIELDS, 0)]
    && !CourseSchedule::hasDates([]) && CourseSchedule::view([])['badge'] === '');
ck('dates: the page says when enrolment opens', str_contains(CourseSchedule::view(['enrol_opens_at' => $utc($T0 + $D)])['line'], 'Enrolment opens on'));

/* ══ A course with dates ═════════════════════════════════════════════════ */

$slug = $ac->save(['title' => "Dates Course $rand", 'summary' => 'Dates.', 'status' => 'published', 'access_type' => 'open',
    'enrol_opens_at' => $utc($T0 + 2 * $D), 'starts_at' => $utc($T0 + 10 * $D), 'ends_at' => $utc($T0 + 40 * $D)]);
$C = function () use ($ac, $slug) { CourseRules::forget(); return $ac->bySlug($slug, true); };
$c = $C(); $cid = (int) $c['id'];
ck('dates: the repository stores the dates', $c['enrol_opens_at'] === $utc($T0 + 2 * $D) && $c['ends_at'] === $utc($T0 + 40 * $D));
$ac->save(['title' => "Dates Course $rand", 'status' => 'published', '_editing' => $slug, 'slug' => $slug, 'starts_at' => 'whenever']);
ck('dates: the repository will not store a value that is not a UTC date', $C()['starts_at'] === '');
$ac->save(['title' => "Dates Course $rand", 'status' => 'published', '_editing' => $slug, 'slug' => $slug, 'starts_at' => $utc($T0 + 10 * $D)]);
$c = $C();
ck('dates: the catalogue read carries the dates', ($all = array_values(array_filter($ac->all(), fn($r) => $r['slug'] === $slug))) && $all[0]['starts_at'] === $utc($T0 + 10 * $D));
$m = $lms->addModule($cid, 'One');
$l1 = $lms->saveLesson(['module_id' => $m, 'title' => 'Dates one', 'slug' => '', 'body_html' => '<p>One.</p>', 'duration_min' => 5]);
$lp = $lms->saveLesson(['module_id' => $m, 'title' => 'Dates preview', 'slug' => '', 'body_html' => '<p>P.</p>', 'is_preview' => 1]);
$L = fn(int $id) => $lms->lessonById($id);

$ada = $mkUser('ada'); $aid = (int) $ada['id'];
$r = CourseRules::start($ada, $c);
ck('enrol: refused before enrolment opens, saying when', !$r['ok'] && $r['code'] === 'not_yet' && str_contains($r['error'], 'Enrolment opens on') && !CourseRules::enrolled($aid, $cid));
$st = CourseRules::lessonState($ada, $c, $L($l1));
ck('enrol: the lesson page does not offer Start learning before enrolment opens', $st['code'] === 'enrol' && !str_contains($st['message'], 'Start learning') && str_contains($st['message'], 'Enrolment opens'));
$ex = CourseRules::grantException($aid, $cid, 'all', 'Order, time and end only', 'staff@test.invalid');
ck("enrol: an 'all' exception does not lift the dates", $ex['ok'] && !CourseRules::start($ada, $c)['ok']);
CourseRules::revokeException((int) $ex['id'], 'Test over', 'staff@test.invalid');
$coord = $mkUser('coord', 'coordinator');
ck('enrol: staff who teach the course are not held', CourseRules::start($coord, $c)['ok']);

CourseSchedule::$now = $T0 + 3 * $D;      // enrolment open, course not started
ck('enrol: once enrolment opens, Start learning enrols', ($r = CourseRules::start($ada, $c)) && $r['ok'] && $r['newly']);
$st = CourseRules::lessonState($ada, $c, $L($l1));
ck('lessons: enrolled before the start, a lesson is shut and says when it opens', !$st['read'] && !$st['open'] && $st['code'] === 'not_started' && str_contains($st['message'], 'starts on'));
$sp = CourseRules::lessonState($ada, $c, $L($lp));
ck('lessons: a free preview stays readable before the start', $sp['read'] && !$sp['open']);
ck('lessons: nothing is marked complete before the start', empty(CourseRules::canComplete($ada, $c, $L($l1))['ok']));
ck('lessons: staff can open lessons before the start', CourseRules::lessonState($coord, $c, $L($l1))['open']);

CourseSchedule::$now = $T0 + 41 * $D;     // ended
$bo = $mkUser('bola'); $bid = (int) $bo['id'];
$r = CourseRules::start($bo, $c);
ck('enrol: refused after the course ends, saying it ended', !$r['ok'] && $r['code'] === 'closed' && str_contains($r['error'], 'ended'));
$r = CourseRules::start($ada, $c);
ck('enrol: somebody already enrolled stays enrolled after the end', $r['ok'] && !$r['newly'] && CourseRules::enrolled($aid, $cid));
$st = CourseRules::lessonState($ada, $c, $L($l1));
ck('lessons: after the end a lesson is readable but closed for work', $st['read'] && !$st['open'] && $st['code'] === 'ended');
ck('lessons: after the end nothing is marked complete', empty(CourseRules::canComplete($ada, $c, $L($l1))['ok']));
$ex = CourseRules::grantException($bid, $cid, 'dates', 'Missed the window through illness', 'staff@test.invalid');
ck("enrol: a 'dates' exception lets one learner enrol after the end", $ex['ok'] && CourseRules::start($bo, $c)['ok']);
ck("lessons: and work, with its own reason recorded", CourseRules::lessonState($bo, $c, $L($l1))['open']);
CourseRules::revokeException((int) $ex['id'], 'Finished now', 'staff@test.invalid');
ck('lessons: revoking it closes the work again', !CourseRules::lessonState($bo, $c, $L($l1))['open']);
ck("exceptions: 'dates' is a kind staff can grant, and is not part of 'all'", isset(CourseRules::EXCEPTIONS['dates']) && !str_contains(CourseRules::EXCEPTIONS['all'], 'dates'));

$closeSlug = $ac->save(['title' => "Dates Closed $rand", 'summary' => 's', 'status' => 'published', 'access_type' => 'open', 'enrol_closes_at' => $utc($T0 + 41 * $D - 60)]);
$r = CourseRules::start($mkUser('cara'), $ac->bySlug($closeSlug, true));
ck('enrol: refused once enrolment has closed, saying when it closed', !$r['ok'] && $r['code'] === 'closed' && str_contains($r['error'], 'closed on'));

/* ══ "Email me when enrolment opens" ═════════════════════════════════════ */

CourseSchedule::$now = $T0;
$c = $C();
$dee = $mkUser('dee'); $did = (int) $dee['id'];
$r = CourseSchedule::remember($did, $c);
ck('interest: a learner can ask to be told when enrolment opens', $r['ok'] && CourseSchedule::waiting($did, $cid) && str_contains($r['message'], 'We will email you'));
CourseSchedule::remember($did, $c);
ck('interest: asking twice keeps one entry', (int) $db->query("SELECT COUNT(*) FROM course_interest WHERE user_id = $did AND course_id = $cid")->fetchColumn() === 1);
ck('interest: refused for a visitor', !CourseSchedule::remember(0, $c)['ok']);
ck('interest: refused for a draft course', !CourseSchedule::remember($did, ['status' => 'draft'] + $c)['ok']);
CourseSchedule::$now = $T0 + 3 * $D;
ck('interest: refused once enrolment is already open', ($r = CourseSchedule::remember($did, $C())) && !$r['ok'] && $r['code'] === 'not_soon');

/* ══ The emails the cron tick sends ══════════════════════════════════════ */

$sent = [];
$cap = static function (array $msg) use (&$sent): bool { $sent[] = $msg; return true; };
Mailer::fakeRoads(['smtp' => $cap, 'resend' => $cap, 'relay' => $cap, 'host' => $cap]);
putenv('AV_MAIL_DISABLED=0'); unset($_ENV['AV_MAIL_DISABLED'], $_SERVER['AV_MAIL_DISABLED']);
$to = static function (array $u) use (&$sent): int { return count(array_filter($sent, fn($mm) => str_contains((string) ($mm['to'] ?? ''), (string) $u['email']))); };
$waitEnrolled = $mkUser('erin'); CourseSchedule::$now = $T0; CourseSchedule::remember((int) $waitEnrolled['id'], $C());

CourseSchedule::$now = $T0 + $D;          // not open yet
$sent = []; $n = LmsDrip::sweepSchedule();
ck('cron: nothing is sent before enrolment opens', $n['opened'] === 0 && $to($dee) === 0);
CourseSchedule::$now = $T0 + 3 * $D;      // open
CourseRules::start($waitEnrolled, $C());
$sent = []; $n = LmsDrip::sweepSchedule();
ck('cron: once enrolment opens, the people who asked are emailed', $to($dee) === 1 && str_contains((string) array_values(array_filter($sent, fn($mm) => str_contains((string) $mm['to'], (string) $dee['email'])))[0]['subject'], 'Enrolment is open'));
ck('cron: but not somebody who has already enrolled', $to($waitEnrolled) === 0);
ck('cron: the bell rings with the email', (int) $db->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $did AND dedupe_key = 'acdates:opened:$cid'")->fetchColumn() === 1);
$sent = []; LmsDrip::sweepSchedule();
ck('cron: and nobody is emailed twice', $to($dee) === 0 && !CourseSchedule::waiting($did, $cid));

$late = $mkUser('fola'); $lslug = $ac->save(['title' => "Dates Late $rand", 'summary' => 's', 'status' => 'published', 'access_type' => 'open',
    'enrol_opens_at' => $utc($T0 + 2 * $D), 'enrol_closes_at' => $utc($T0 + 2 * $D + 3600)]);
CourseSchedule::$now = $T0; CourseSchedule::remember((int) $late['id'], $ac->bySlug($lslug, true));
CourseSchedule::$now = $T0 + 3 * $D;      // opened and closed again between ticks
$sent = []; LmsDrip::sweepSchedule();
ck('cron: nobody is told "enrolment is open" when it has closed again', $to($late) === 0);

CourseSchedule::$now = $T0 + 10 * $D + 600;   // ten minutes after the start
$sent = []; $n = LmsDrip::sweepSchedule();
ck('cron: when the course starts, enrolled learners are emailed', $to($ada) === 1 && $to($waitEnrolled) === 1 && $n['started'] >= 2);
ck('cron: but not somebody who is not enrolled', $to($dee) === 0);
$sent = []; LmsDrip::sweepSchedule();
ck('cron: the start email goes once', $to($ada) === 0);
$g = $mkUser('gbenga'); CourseSchedule::$now = $T0 + 3 * $D; CourseRules::start($g, $C());
CourseSchedule::$now = $T0 + 10 * $D + LmsDrip::START_GRACE_DAYS * $D + 60;
$sent = []; LmsDrip::sweepSchedule();
ck('cron: a start email more than two days late is not sent', $to($g) === 0);

$fin = $mkUser('hauwa'); CourseSchedule::$now = $T0 + 3 * $D; CourseRules::start($fin, $C());
foreach ([$l1, $lp] as $lid) $db->prepare('INSERT INTO lesson_progress (user_id, course_id, lesson_id, completed_at) VALUES (?,?,?,?)')->execute([(int) $fin['id'], $cid, $lid, $utc($T0)]);
CourseSchedule::$now = $T0 + 40 * $D - 72 * 3600;
$sent = []; LmsDrip::sweepSchedule();
ck('cron: no "two days left" three days before the end', $to($ada) === 0);
CourseSchedule::$now = $T0 + 40 * $D - 47 * 3600;
$sent = []; $n = LmsDrip::sweepSchedule();
ck('cron: two days before the end, learners who have not finished are reminded', $to($ada) === 1 && $n['ending'] >= 1);
ck('cron: but not a learner who has finished', $to($fin) === 0);
$sent = []; LmsDrip::sweepSchedule();
ck('cron: the reminder goes once', $to($ada) === 0);

$db->prepare('INSERT INTO lesson_progress (user_id, course_id, lesson_id, completed_at) VALUES (?,?,?,?)')->execute([$aid, $cid, $l1, $utc(time() - 30 * $D)]);
$db->prepare("UPDATE courses SET ends_at = ? WHERE id = ?")->execute([$utc(time() - $D), $cid]);
$db->exec("DELETE FROM lms_drip_sent WHERE kind = 'continue' AND user_id = $aid");
$sent = []; LmsDrip::sweepContinue();
ck('cron: an ended course does not nudge "pick it back up"', $to($ada) === 0);
ck('cron: the tick runs the dates sweep', array_key_exists('schedule', LmsDrip::cronTick()));
Mailer::fakeRoads(null); putenv('AV_MAIL_DISABLED=1');
CourseSchedule::$now = null;

/* ══ The wiring ══════════════════════════════════════════════════════════ */

$api = (string) file_get_contents(AV_ROOT . '/academy/api.php');
ck('wiring: pay_init refuses a course nobody can enrol on now', (bool) preg_match('~case \'pay_init\':.*CourseSchedule::canEnrol\(\$c\).*CourseRules::hasException\(.*?\'dates\'\)~s', $api));
ck('wiring: "Email me when enrolment opens" is a POST, same-origin, signed-in, rate-limited action',
    (bool) preg_match("~case 'notify_open':.*?method !== 'POST'.*?require_same_origin\(\).*?av_rate_ok\('notify_open'.*?LmsAuth::require\(\).*?CourseSchedule::remember~s", $api));
$adm = (string) file_get_contents(AV_ROOT . '/admin/api.php');
preg_match('~case \'ac_save\':(.*?)case \'ac_team\':~s', $adm, $save);
ck('wiring: ac_save checks the dates before saving', isset($save[1]) && strpos($save[1], 'CourseSchedule::fromInput') < strpos($save[1], '$ac->save('));
ck('wiring: an editor cannot change the dates', isset($save[1]) && str_contains($save[1], "if (\$role === 'editor') \$notice"));
ck('wiring: a change to the dates is audited with before and after', isset($save[1]) && str_contains($save[1], "AdminAudit::log('academy', 'course_dates'"));
ck('wiring: ac_save is a CSRF-checked write', (bool) preg_match("~\\\$writing = in_array\(\\\$action, \[[^\]]*'ac_save'~", $adm));
$learn = (string) file_get_contents(AV_ROOT . '/academy/learn.php');
ck('wiring: the lesson page offers Start learning only inside the window', str_contains($learn, 'CourseSchedule::canEnrol($course) || CourseRules::hasException') && str_contains($learn, "\$mayStart ? \$startForm() : ''"));
$page = (string) file_get_contents(AV_ROOT . '/academy/course.php');
ck('wiring: the course page hides Enrol and Pay outside the window', str_contains($page, '<?php if ($datesHold):') && str_contains($page, "elseif (\$access === 'paid')") && str_contains($page, '&& !$datesHold;'));
$sjs = (string) file_get_contents(AV_ROOT . '/academy/studio/studio.js');
$shtml = (string) file_get_contents(AV_ROOT . '/academy/studio/index.php');
ck('wiring: the Studio has the four date boxes and sends them', str_contains($shtml, 'id="c_enrol_opens_at" type="datetime-local"') && str_contains($shtml, 'id="c_ends_at" type="datetime-local"') && str_contains($sjs, 'payload.schedule'));
ck('wiring: the migration adds the columns and the interest list', is_file(AV_ROOT . '/db/migrations/0039_course_schedule.php') && str_contains((string) file_get_contents(AV_ROOT . '/db/migrations/0039_course_schedule.main.sql'), 'course_interest'));
