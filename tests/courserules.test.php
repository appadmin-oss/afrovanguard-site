<?php
/**
 * tests/courserules.test.php — Phase 2, proper course-taking (lib/CourseRules,
 * lib/QuizEngine, lib/CourseFacts). One block per rule:
 *
 *   enrolment ("Start learning", idempotent; nothing without it, certificates
 *   included; earlier work grandfathered) · lessons in order · minimum time on
 *   a lesson · staff exceptions · the quiz bank, the draw and the shuffle ·
 *   attempts and the wait · one pass mark · hiding which answers were wrong ·
 *   staff resets · the integrity pledge · the AI-use declaration · publishing
 *   blocked by a small bank · the data migration · the course facts · the
 *   certificate hook · the page and API wiring.
 *
 * Runbook: docs/academy/course-taking-rules.md. Run via tests/run.php.
 */
declare(strict_types=1);
require_once AV_ROOT . '/academy/_avac.php';
require_once __DIR__ . '/_grading.php';

$db = Database::pdo();
$ac = new AcademyRepository();
$lms = new LmsRepository();
$cw = new LmsCourseware(null, $lms);
CourseRules::migrateOnce();

$crUser = function (string $email) use ($db, $lms): array {
    $db->prepare('INSERT INTO lms_users (name, email, password_hash, role, email_verified, has_password) VALUES (?,?,?,?,1,1)')
        ->execute([ucfirst(strtok($email, '@')) . ' Rules', $email, password_hash('x', PASSWORD_BCRYPT), 'learner']);
    return $lms->userByEmail($email);
};
/* A bank of $n single-answer questions; question k's right answer is option k % 3. */
$bank = static function (int $n, bool $graded = true): string {
    $qs = [];
    for ($i = 0; $i < $n; $i++) $qs[] = ['q' => "Rules question $i?", 'options' => ["A$i", "B$i", "C$i"], 'answer' => $i % 3, 'explain' => "Because $i."];
    return json_encode(['graded' => $graded, 'questions' => $qs]);
};
$ago = static fn(int $s): string => gmdate('Y-m-d H:i:s', time() - $s);

/* ══ A course: three readings (10, 30 and 100 minutes), a graded quiz, an assignment ══ */
$slug = $ac->save(['title' => 'Rules Civic Course', 'summary' => 'Rules.', 'status' => 'draft', 'access_type' => 'open', 'pass_mark' => 70]);
$c = $ac->bySlug($slug, true); $cid = (int) $c['id'];
$m = $lms->addModule($cid, 'One');
$l1 = $lms->saveLesson(['module_id' => $m, 'title' => 'Read one', 'slug' => '', 'body_html' => '<p>One.</p>', 'duration_min' => 10]);
$l2 = $lms->saveLesson(['module_id' => $m, 'title' => 'Read two', 'slug' => '', 'body_html' => '<p>Two.</p>', 'duration_min' => 30]);
$l3 = $lms->saveLesson(['module_id' => $m, 'title' => 'Read three', 'slug' => '', 'body_html' => '<p>Three.</p>', 'duration_min' => 100]);
$lq = $lms->saveLesson(['module_id' => $m, 'title' => 'Rules quiz', 'slug' => '', 'body_html' => '', 'quiz_json' => $bank(12), 'duration_min' => 5]);
$la = $lms->saveLesson(['module_id' => $m, 'title' => 'Rules essay', 'slug' => '', 'body_html' => '<p>Write.</p>', 'kind' => 'assignment', 'assignment_pass' => 50]);
$L = fn(int $id) => $lms->lessonById($id);
$C = function () use ($ac, $slug) { CourseRules::forget(); return $ac->bySlug($slug, true); };
$ac->setStatus($slug, 'published'); $c = $C();

/* ══ Enrolment ═══════════════════════════════════════════════════════════ */
$u = $crUser('rules-ada@test.invalid'); $uid = (int) $u['id'];
ck('rules: a learner who has not started is not enrolled', !CourseRules::enrolled($uid, $cid));
$st = CourseRules::lessonState($u, $c, $L($l1));
ck('rules: without an enrolment a lesson is shut, and says Start learning', !$st['read'] && !$st['open'] && $st['code'] === 'enrol' && str_contains($st['message'], 'Start learning'));
ck('rules: a visitor is asked to sign in', CourseRules::lessonState(null, $c, $L($l1))['code'] === 'signin');
ck('rules: completion is refused without an enrolment', CourseRules::canComplete($u, $c, $L($l1))['code'] === 'enrol');
ck('rules: no certificate without an enrolment', !CourseRules::certificateAllowed($uid, $cid) && $lms->issueCertificate($uid, $cid) === null);
$s1 = CourseRules::start($u, $c);
ck('rules: Start learning enrols', $s1['ok'] && $s1['newly'] && CourseRules::enrolled($uid, $cid));
$s2 = CourseRules::start($u, $c);
ck('rules: Start learning twice is idempotent', $s2['ok'] && !$s2['newly'] && (int) $db->query("SELECT COUNT(*) FROM course_enrolment WHERE user_id = $uid AND course_id = $cid")->fetchColumn() === 1);
$paidSlug = $ac->save(['title' => 'Rules Paid Course', 'summary' => 's', 'status' => 'published', 'access_type' => 'paid', 'price_ngn' => 5000]);
$paid = $ac->bySlug($paidSlug);
ck('rules: Start learning on a paid course without paying is refused', ($r = CourseRules::start($u, $paid)) && !$r['ok'] && $r['code'] === 'access' && !CourseRules::enrolled($uid, (int) $paid['id']));
$draftSlug = $ac->save(['title' => 'Rules Draft Course', 'summary' => 's', 'status' => 'draft', 'access_type' => 'open']);
ck('rules: a draft course cannot be started', !CourseRules::start($u, $ac->bySlug($draftSlug, true))['ok']);
$prev = $lms->saveLesson(['module_id' => $m, 'title' => 'Free preview', 'slug' => '', 'body_html' => '<p>P</p>', 'is_preview' => 1]);
$ps = CourseRules::lessonState($crUser('rules-pre@test.invalid'), $c, $L($prev));
ck('rules: a preview is readable but not workable before enrolling', $ps['read'] && !$ps['open'] && $ps['code'] === 'preview');
$lms->deleteLesson($prev);

/* Grandfathering: work from before the cut-over is an enrolment; work after it is not. */
$cut = (string) Database::metaGet('academy_phase2_cutover');
ck('rules: the migration recorded a cut-over time', $cut !== '');
$g = $crUser('rules-old@test.invalid'); $gid = (int) $g['id'];
$db->prepare('INSERT INTO lesson_progress (user_id, course_id, lesson_id, completed_at) VALUES (?,?,?,?)')->execute([$gid, $cid, $l1, '2020-01-01 00:00:00']);
ck('rules: a learner with progress from before the rules is enrolled (grandfathered)', CourseRules::enrolled($gid, $cid));
$h = $crUser('rules-new@test.invalid'); $hid = (int) $h['id'];
$db->prepare('INSERT INTO lesson_progress (user_id, course_id, lesson_id, completed_at) VALUES (?,?,?,?)')->execute([$hid, $cid, $l1, gmdate('Y-m-d H:i:s', time() + 60)]);
ck('rules: progress made after the cut-over is not a back door to enrolment', !CourseRules::enrolled($hid, $cid));

/* ══ Lessons in order ════════════════════════════════════════════════════ */
ck('rules: the first lesson is open', CourseRules::lessonState($u, $c, $L($l1))['open']);
$o2 = CourseRules::lessonState($u, $c, $L($l2));
ck('rules: the second waits for the first, and says so', !$o2['open'] && !$o2['read'] && $o2['code'] === 'order' && $o2['message'] === 'Opens after you finish Lesson 1: Read one.');
ck('rules: the API refuses work on a lesson out of order', CourseRules::canComplete($u, $c, $L($l2))['code'] === 'order');
ck('rules: the per-lesson list carries every state', count(CourseRules::lessonStates($u, $c)) === 5 && CourseRules::lessonStates($u, $c)[$l3]['code'] === 'order');
ck('rules: a grandfathered learner with lesson 1 done may go on to lesson 2', CourseRules::lessonState($g, $c, $L($l2))['open']);

/* ══ Minimum time ════════════════════════════════════════════════════════ */
ck('rules: 75% of 10 minutes is 450 seconds', CourseRules::requiredSeconds($c, $L($l1)) === 450);
ck('rules: a 1-minute lesson waits the floor of 60 seconds', CourseRules::requiredSeconds($c, ['duration_min' => 1]) === 60);
ck('rules: a 100-minute lesson waits the cap of 30 minutes', CourseRules::requiredSeconds($c, $L($l3)) === 1800);
$cc = CourseRules::canComplete($u, $c, $L($l1));
ck('rules: a lesson never opened cannot be reached to its end either', CourseRules::recordReachedEnd($u, $c, $L($l1), 'scroll')['code'] === 'visit');
ck('rules: a lesson never opened cannot be completed', !$cc['ok'] && $cc['code'] === 'min_time' && $cc['seconds_left'] === 450);
CourseRules::recordOpen($uid, $L($l1));
$first = CourseRules::firstOpened($uid, $l1);
CourseRules::recordOpen($uid, $L($l1));
ck('rules: the first open is kept; a second open does not restart the clock', $first !== null && CourseRules::firstOpened($uid, $l1) === $first);
$cc = CourseRules::canComplete($u, $c, $L($l1));
ck('rules: just opened, it says how long is left in words', !$cc['ok'] && str_contains($cc['error'], 'you can mark it complete in 8 min'));
$db->prepare('UPDATE lesson_visits SET first_opened_at = ? WHERE user_id = ? AND lesson_id = ?')->execute([$ago(460), $uid, $l1]);
$cc = CourseRules::canComplete($u, $c, $L($l1));
ck('rules: the time alone is not enough — the learner must reach the end of the lesson', !$cc['ok'] && $cc['code'] === 'end' && $cc['need'] === 'scroll' && str_contains($cc['error'], 'Read to the end of this lesson'));
ck('rules: a reading lesson is not finished by a video signal', CourseRules::recordReachedEnd($u, $c, $L($l1), 'video')['code'] === 'how' && !CourseRules::reachedEnd($uid, $c, $L($l1)));
ck('rules: reaching the end out of order is refused', CourseRules::recordReachedEnd($u, $c, $L($l2), 'scroll')['code'] === 'open');
ck('rules: reaching the end is recorded', CourseRules::recordReachedEnd($u, $c, $L($l1), 'scroll')['ok'] && CourseRules::reachedEnd($uid, $c, $L($l1)));
ck('rules: after 75% of the time and the end reached, it may be completed', CourseRules::canComplete($u, $c, $L($l1))['ok']);
ck('rules: a lesson with a video file is finished by watching it; one with an embed, by the page', CourseRules::endSignal(['kind' => '', 'video_url' => '/uploads/lessons/talk.mp4']) === 'video'
   && CourseRules::endSignal(['kind' => '', 'video_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ']) === 'scroll' && CourseRules::endSignal(['kind' => '', 'video_url' => '']) === 'scroll');
$vRow = ['id' => $l1, 'course_id' => $cid, 'kind' => '', 'video_url' => '/uploads/lessons/talk.mp4'];
ck('rules: a scroll recorded for a lesson that is now a video does not count for it', !CourseRules::reachedEnd($uid, $c, $vRow));
$lms->markComplete($uid, $L($l1));
ck('rules: finishing lesson 1 opens lesson 2', CourseRules::lessonState($u, $c, $L($l2))['open']);
ck('rules: waits are said plainly', CourseRules::wait(30) === 'under a minute' && CourseRules::wait(600) === '10 min' && CourseRules::wait(23 * 3600 - 10) === '23 h' && CourseRules::wait(3 * 86400) === '3 days');

/* ══ Staff exceptions ════════════════════════════════════════════════════ */
ck('rules: an exception needs a reason', !CourseRules::grantException($uid, $cid, 'order', 'no', 'staff@test.invalid')['ok']);
ck('rules: an exception needs a known kind', !CourseRules::grantException($uid, $cid, 'everything', 'A good reason', 'staff@test.invalid')['ok']);
$ex = CourseRules::grantException($uid, $cid, 'order', 'Joined late; did the first module in person', 'staff@test.invalid');
ck('rules: an order exception opens lessons out of order', $ex['ok'] && CourseRules::lessonState($u, $c, $L($l3))['open']);
ck('rules: but not the minimum time', CourseRules::canComplete($u, $c, $L($l3))['code'] === 'min_time');
$ex2 = CourseRules::grantException($uid, $cid, 'min_time', 'Screen reader user; reads offline first', 'staff@test.invalid');
ck('rules: a minimum-time exception lifts the wait, and only the wait', $ex2['ok'] && CourseRules::canComplete($u, $c, $L($l3))['code'] === 'end');
$ex3 = CourseRules::grantException($uid, $cid, 'end', 'Reads the lesson from the printed pack', 'staff@test.invalid');
ck('rules: an end exception lifts reaching the end', $ex3['ok'] && CourseRules::canComplete($u, $c, $L($l3))['ok']);
$row = CourseRules::exceptions($uid, $cid)[1];   // newest first: the end exception, then this one
ck('rules: who granted it, when and why is recorded', $row['granted_by'] === 'staff@test.invalid' && $row['reason'] === 'Screen reader user; reads offline first' && $row['granted_at'] !== '');
ck('rules: withdrawing needs a reason', !CourseRules::revokeException($ex['id'], '', 'staff@test.invalid')['ok']);
CourseRules::revokeException($ex['id'], 'Caught up with the class', 'staff@test.invalid');
CourseRules::revokeException($ex2['id'], 'No longer needed now', 'staff@test.invalid');
CourseRules::revokeException($ex3['id'], 'No longer needed now', 'staff@test.invalid');
ck('rules: a withdrawn exception no longer applies, and stays on the record', !CourseRules::lessonState($u, $c, $L($l3))['open'] && count(CourseRules::exceptions($uid, $cid)) === 3);
ck('rules: an exception for one course does not open another', !CourseRules::hasException($uid, (int) $paid['id'], 'order'));
foreach ([$l2, $l3] as $lx) $lms->markComplete($uid, $L($lx));

/* ══ The quiz: bank, draw, shuffle ═══════════════════════════════════════ */
$quiz = $lms->quiz($L($lq));
ck('rules: a quiz is passed at the course pass mark, not its own', $lms->quiz(['course_id' => $cid, 'quiz_json' => json_encode(['pass' => 50, 'questions' => [['q' => 'a', 'options' => ['x', 'y'], 'answer' => 0]]])])['pass'] === 70);
Grading::setPassMark($cid, 80, CourseTeam::STUDIO); $c = $C();
ck('rules: one source of truth — the Grading pass mark is the quiz pass mark and the page pass mark', $lms->quiz($L($lq))['pass'] === 80 && CourseRules::passMark($c) === 80 && CourseFacts::of($c)['pass_mark'] === 80);
Grading::setPassMark($cid, 70, CourseTeam::STUDIO); $c = $C();
ck('rules: with no course, a quiz falls back to 70%', $lms->quiz(['quiz_json' => json_encode(['questions' => [['q' => 'a', 'options' => ['x', 'y'], 'answer' => 0]]])])['pass'] === 70);
$qs = QuizEngine::state($u, $c, $L($lq));
ck('rules: the first graded work asks for the pledge', $qs['status'] === 'pledge' && QuizEngine::open($u, $c, $L($lq)) === null);
ck('rules: submitting before the pledge is refused', QuizEngine::submit($u, $c, $L($lq), 0, [])['code'] === 'pledge');
ck('rules: a pledge needs an enrolment', !CourseRules::makePledge($hid, $cid)['ok']);
$pl = CourseRules::makePledge($uid, $cid, '203.0.113.9');
ck('rules: the pledge is stored with a time and version', $pl['ok'] && $pl['pledge']['pledged_at'] !== '' && $pl['pledge']['pledge_version'] === CourseRules::PLEDGE_VERSION);
$again = CourseRules::makePledge($uid, $cid);
ck('rules: pledging twice keeps the first time', $again['pledge']['pledged_at'] === $pl['pledge']['pledged_at']);
$d1 = QuizEngine::open($u, $c, $L($lq));
ck('rules: an attempt draws 10 of the 12 questions', $d1 && count($d1['questions']) === 10 && $d1['attempt'] === 1);
ck('rules: opening again gives the same draw (kept per attempt)', QuizEngine::open($u, $c, $L($lq))['id'] === $d1['id']);
$row = $db->query('SELECT * FROM quiz_draws WHERE id = ' . (int) $d1['id'])->fetch();
$set = json_decode((string) $row['questions_json'], true);
ck('rules: the draw is stored: which bank questions, in which order, with which option order', count($set) === 10 && count(array_unique(array_column($set, 'i'))) === 10 && $row['status'] === 'open');
/* Over many draws, questions and options both come out in different orders. */
$orders = []; $optOrders = [];
for ($i = 0; $i < 30; $i++) { $dd = QuizEngine::draw($quiz, 10); $orders[implode(',', array_column($dd, 'i'))] = 1; foreach ($dd as $it) $optOrders[implode(',', $it['o'])] = 1; }
ck('rules: questions are shuffled', count($orders) > 20);
ck('rules: options are shuffled', count($optOrders) > 1);
$tf = QuizEngine::draw(['questions' => [['type' => 'truefalse', 'q' => 't', 'options' => ['True', 'False'], 'answer' => 0]]], 1);
ck('rules: true/false keeps True before False', $tf[0]['o'] === [0, 1]);
/* Answer by display position: work out the right and a wrong answer from the stored draw. */
$right = static function (array $set, array $quiz): array { return array_map(static fn($it) => array_search($quiz['questions'][$it['i']]['answer'], $it['o'], true), $set); };
$wrong = static function (array $set, array $quiz): array { return array_map(static fn($it) => array_search(($quiz['questions'][$it['i']]['answer'] + 1) % 3, $it['o'], true), $set); };
ck('rules: an answer sheet for another draw is refused', QuizEngine::submit($u, $c, $L($lq), (int) $d1['id'] + 999, $right($set, $quiz))['code'] === 'stale');

/* ══ Attempts, the wait, and hiding the key ══════════════════════════════ */
$w = $wrong($set, $quiz); $w[0] = $right($set, $quiz)[0];       // 1 of 10 right
$r1 = QuizEngine::submit($u, $c, $L($lq), (int) $d1['id'], $w);
ck('rules: a failed attempt says the score', $r1['ok'] && $r1['score'] === 10 && !$r1['passed'] && str_contains($r1['message'], 'You scored 10%'));
ck('rules: while attempts remain, which answers were wrong stays hidden', $r1['marks'] === null && !$r1['reveal']);
ck('rules: 3 attempts by default, 2 left', $r1['attempts_used'] === 1 && $r1['attempts_left'] === 2);
ck('rules: then a 24-hour wait, said as hours', $r1['status'] === 'cooldown' && $r1['wait'] === '24 h' && str_contains($r1['message'], 'Available again in 24 h'));
$qs = QuizEngine::state($u, $c, $L($lq));
ck('rules: during the wait no new draw is made', $qs['status'] === 'cooldown' && QuizEngine::open($u, $c, $L($lq)) === null);
ck('rules: submitting during the wait is refused', QuizEngine::submit($u, $c, $L($lq), (int) $d1['id'], [])['code'] === 'cooldown');
ck('rules: the attempt is stored for audit: answers, marks, score and pass mark', ($a = $db->query('SELECT * FROM quiz_draws WHERE id = ' . (int) $d1['id'])->fetch()) && $a['status'] === 'submitted' && (int) $a['score'] === 10 && (int) $a['pass_mark'] === 70 && count(json_decode($a['answers_json'], true)) === 10 && count(json_decode($a['marks_json'], true)) === 10);
ck('rules: and in quiz_attempts, linked to the draw', (int) $db->query('SELECT COUNT(*) FROM quiz_attempts WHERE draw_id = ' . (int) $d1['id'])->fetchColumn() === 1);
$db->prepare('UPDATE quiz_draws SET submitted_at = ? WHERE id = ?')->execute([$ago(23 * 3600), (int) $d1['id']]);
ck('rules: an hour before the wait ends it says 1 h', QuizEngine::state($u, $c, $L($lq))['wait'] === '1 h');
$db->prepare('UPDATE quiz_draws SET submitted_at = ? WHERE id = ?')->execute([$ago(25 * 3600), (int) $d1['id']]);
$d2 = QuizEngine::open($u, $c, $L($lq));
ck('rules: after the wait the next attempt is a new draw', $d2 && $d2['id'] !== $d1['id'] && $d2['attempt'] === 2);
$set2 = json_decode((string) $db->query('SELECT questions_json FROM quiz_draws WHERE id = ' . (int) $d2['id'])->fetchColumn(), true);
$r2 = QuizEngine::submit($u, $c, $L($lq), (int) $d2['id'], $wrong($set2, $quiz));
ck('rules: the second failed attempt still hides the key', !$r2['passed'] && $r2['marks'] === null && $r2['attempts_left'] === 1);
$db->prepare('UPDATE quiz_draws SET submitted_at = ? WHERE id = ?')->execute([$ago(25 * 3600), (int) $d2['id']]);
$d3 = QuizEngine::open($u, $c, $L($lq));
$set3 = json_decode((string) $db->query('SELECT questions_json FROM quiz_draws WHERE id = ' . (int) $d3['id'])->fetchColumn(), true);
$r3 = QuizEngine::submit($u, $c, $L($lq), (int) $d3['id'], $wrong($set3, $quiz));
ck('rules: using every attempt reveals which answers were wrong', $r3['status'] === 'exhausted' && $r3['reveal'] && is_array($r3['marks']) && count($r3['marks']) === 10 && $r3['marks'][0]['correct'] === false && $r3['marks'][0]['answer'] !== null);
ck('rules: the revealed key gives positions as shown', $r3['marks'][0]['key'] === [$right($set3, $quiz)[0]]);
ck('rules: no fourth attempt', QuizEngine::state($u, $c, $L($lq))['status'] === 'exhausted' && QuizEngine::submit($u, $c, $L($lq), (int) $d3['id'], [])['code'] === 'no_attempts');
ck('rules: the failed quiz is not complete', !in_array($lq, $lms->progress($uid, $cid)['ids'], true));

/* ══ Staff reset ═════════════════════════════════════════════════════════ */
ck('rules: a reset needs a reason', !QuizEngine::resetAttempts($uid, $lq, '', 'staff@test.invalid')['ok']);
$rs = QuizEngine::resetAttempts($uid, $lq, 'Power cut during attempts', 'staff@test.invalid');
ck('rules: a reset voids the used attempts', $rs['ok'] && $rs['voided'] === 3 && QuizEngine::state($u, $c, $L($lq))['status'] === 'ready' && QuizEngine::state($u, $c, $L($lq))['used'] === 0);
ck('rules: voided attempts are kept with who, when and why', count(QuizEngine::history($uid, $lq)) === 3 && ($hv = QuizEngine::history($uid, $lq)[0]) && $hv['status'] === 'void' && $hv['voided_by'] === 'staff@test.invalid' && $hv['void_reason'] === 'Power cut during attempts');
$d4 = QuizEngine::open($u, $c, $L($lq));
$set4 = json_decode((string) $db->query('SELECT questions_json FROM quiz_draws WHERE id = ' . (int) $d4['id'])->fetchColumn(), true);
$r4 = QuizEngine::submit($u, $c, $L($lq), (int) $d4['id'], $right($set4, $quiz));
ck('rules: a pass completes the quiz and reveals the answers', $r4['passed'] && $r4['score'] === 100 && $r4['reveal'] && is_array($r4['marks']) && in_array($lq, $lms->progress($uid, $cid)['ids'], true));
ck('rules: a passed quiz takes no more attempts', QuizEngine::state($u, $c, $L($lq))['status'] === 'passed' && QuizEngine::submit($u, $c, $L($lq), 0, [])['code'] === 'passed');
ck('rules: a reset never takes away a pass', QuizEngine::resetAttempts($uid, $lq, 'Trying to void a pass', 'x')['voided'] === 0 && QuizEngine::state($u, $c, $L($lq))['status'] === 'passed');
$sum = QuizEngine::summary($uid, $c);
ck('rules: the staff summary lists attempts, scores and resets', count($sum) === 1 && $sum[0]['used'] === 1 && $sum[0]['passed'] && $sum[0]['voided'] === 3 && $sum[0]['bank'] === 12);
$pp = AcademyPeople::person($uid);
$pc = array_values(array_filter($pp['courses'], static fn($x) => $x['id'] === $cid))[0] ?? null;
ck('rules: the learner record shows the pledge, exceptions and quiz attempts', $pc && $pc['rules']['pledged_at'] !== null && count($pc['rules']['exceptions']) === 3 && count($pc['rules']['quizzes']) === 1);

/* ══ Course-configurable limits ══════════════════════════════════════════ */
$db->prepare('UPDATE courses SET rules_json = ? WHERE id = ?')->execute([CourseRules::encodeSettings(['quiz_attempts' => 1, 'quiz_wait_hours' => 0, 'quiz_draw' => 5, 'min_time_pct' => 0, 'min_time_floor_sec' => 0, 'quiz_bank_min' => 'x']), $cid]);
$c = $C();
$sx = CourseRules::settings($c);
ck('rules: a course can change the limits', $sx['quiz_attempts'] === 1 && $sx['quiz_wait_hours'] === 0 && $sx['quiz_draw'] === 5 && $sx['quiz_bank_min'] === 10);
ck('rules: only changed limits are stored', json_decode((string) $c['rules_json'], true) === ['quiz_attempts' => 1, 'quiz_wait_hours' => 0, 'quiz_draw' => 5, 'min_time_pct' => 0, 'min_time_floor_sec' => 0]);
ck('rules: limits are clamped', CourseRules::encodeSettings(['quiz_attempts' => 99]) === '{"quiz_attempts":10}');
ck('rules: a 0% minimum time with no floor means no wait', CourseRules::requiredSeconds($c, $L($l3)) === 0);
$v = $crUser('rules-bode@test.invalid'); $vid = (int) $v['id'];
CourseRules::start($v, $c); CourseRules::makePledge($vid, $cid);
CourseRules::grantException($vid, $cid, 'order', 'Testing the course limits', 'staff@test.invalid');
$dv = QuizEngine::open($v, $c, $L($lq));
ck('rules: the draw size follows the course', count($dv['questions']) === 5);
$rv = QuizEngine::submit($v, $c, $L($lq), (int) $dv['id'], array_fill(0, 5, 99));
ck('rules: with one attempt, a fail ends it and reveals the key', $rv['status'] === 'exhausted' && $rv['reveal']);
$db->prepare('UPDATE courses SET rules_json = NULL WHERE id = ?')->execute([$cid]); $c = $C();
ck('rules: a practice quiz is never limited and reveals at once',
   ($pq = $lms->saveLesson(['module_id' => $m, 'title' => 'Rules practice', 'slug' => '', 'body_html' => '', 'quiz_json' => $bank(2, false)]))
   && ($ps = QuizEngine::state($v, $c, $L($pq))) && $ps['max'] === 0 && $ps['reveal'] && $ps['status'] === 'ready' && $ps['draw_size'] === 2);
$lms->deleteLesson($pq);

/* ══ AI-use declaration ══════════════════════════════════════════════════ */
ck('rules: a declaration is required', !CourseRules::aiDeclaration(null, '')['ok'] && !CourseRules::aiDeclaration('maybe', '')['ok']);
ck('rules: "assisted" needs a description', !CourseRules::aiDeclaration('assisted', 'yes')['ok']);
ck('rules: "none" needs nothing more and keeps no note', CourseRules::aiDeclaration('none', 'ignored') === ['ok' => true, 'ai_use' => 'none', 'ai_use_note' => '']);
$ai = CourseRules::aiDeclaration('assisted', 'Used a chatbot to check my grammar.');
$sub = $cw->submit($uid, $L($la), 'My essay.', '', $ai);
ck('rules: the declaration is stored with the submission', $sub['ok'] && $sub['submission']['ai_use'] === 'assisted' && $sub['submission']['ai_use_note'] === 'Used a chatbot to check my grammar.');
$qrow = array_values(array_filter($cw->queue([$cid]), static fn($r) => (int) $r['user_id'] === $uid))[0] ?? null;
ck('rules: markers see it in the queue', $qrow && $qrow['ai_use'] === 'assisted');
require_once AV_ROOT . '/academy/_teach_grading.php';
ck('rules: the marking screen prints it', str_contains(avgr_ai_line($qrow), 'I used AI tools to help') && str_contains(avgr_ai_line($qrow), 'grammar') && avgr_ai_line(['ai_use' => '']) === '');

/* ══ The certificate hook ════════════════════════════════════════════════ */
ck('rules: the Phase 3 hook exists and passes by default', method_exists('CourseRules', 'certificateExtraRequirements') && CourseRules::certificateExtraRequirements($uid, $cid));
ck('rules: an enrolled learner passes certificateAllowed', CourseRules::certificateAllowed($uid, $cid));
$lmsSrc = (string) file_get_contents(AV_ROOT . '/lib/LmsRepository.php');
ck('rules: issuing and the requirements both go through certificateAllowed', substr_count($lmsSrc, 'CourseRules::certificateAllowed') >= 2);
ck('rules: the enrolment check sits in courseworkMet, beside the Phase 3 panel gate, not in place of it',
   (bool) preg_match('/function courseworkMet\([^)]*\): bool\s*\{[^}]*CourseRules::certificateAllowed/s', $lmsSrc)
   && str_contains($lmsSrc, '$this->courseworkMet($userId, $courseId) && PanelReview::certificateGate($userId, $courseId)')
   && substr_count($lmsSrc, 'PanelReview::certificateGate') >= 2);

/* ══ Question banks and publishing ═══════════════════════════════════════ */
$bSlug = $ac->save(['title' => 'Rules Bank Course', 'summary' => 's', 'status' => 'draft', 'access_type' => 'open']);
$bc = $ac->bySlug($bSlug, true); $bm = $lms->addModule((int) $bc['id'], 'M');
$bq = $lms->saveLesson(['module_id' => $bm, 'title' => 'Small quiz', 'slug' => '', 'body_html' => '', 'quiz_json' => $bank(4)]);
$blk = CourseRules::publishBlockers($bc);
ck('rules: a new graded quiz under 10 questions blocks publishing', count($blk) === 1 && $blk[0]['size'] === 4 && $blk[0]['min'] === 10);
ck('rules: the refusal says why in words', str_contains(CourseRules::blockerSentence($blk), '“Small quiz” has 4 questions') && str_contains(CourseRules::blockerSentence($blk), 'at least 10'));
ck('rules: the Studio checklist calls it a fix', (bool) array_filter($cw->readiness($bc), static fn($i) => $i['level'] === 'fix' && $i['lesson'] === $bq && str_contains($i['text'], 'before the course can be published')));
$db->prepare('UPDATE lessons SET quiz_bank_legacy = 1 WHERE id = ?')->execute([$bq]);
ck('rules: a legacy small quiz does not block, and the Studio warns', CourseRules::publishBlockers($bc) === [] && (bool) array_filter($cw->readiness($bc), static fn($i) => $i['level'] === 'tip' && $i['lesson'] === $bq && str_contains($i['text'], 'predates this rule')));
$db->prepare('UPDATE lessons SET quiz_bank_legacy = 0, quiz_json = ? WHERE id = ?')->execute([$bank(4, false), $bq]);
ck('rules: a practice quiz is never blocked', CourseRules::publishBlockers($bc) === []);
$adminSrc = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('rules: publishing from the Studio checks the blockers', substr_count($adminSrc, 'CourseRules::publishBlockers') >= 2);
ck('rules: the Studio no longer saves a pass mark per quiz', !str_contains($adminSrc, "'pass' => max(1, min(100, (int) (\$body['quiz']['pass']"));
ck('rules: exceptions and resets are staff actions, logged', str_contains($adminSrc, "case 'people_rule_grant'") && str_contains($adminSrc, "case 'people_quiz_reset'") && str_contains($adminSrc, "'rule_exception_grant'") && str_contains($adminSrc, "'quiz_attempts_reset'"));

/* ══ The data migration ══════════════════════════════════════════════════ */
$mSlug = $ac->save(['title' => 'Rules Legacy Course', 'summary' => 's', 'status' => 'published', 'access_type' => 'open']);
$mc = $ac->bySlug($mSlug); $mm = $lms->addModule((int) $mc['id'], 'Wrap up');
$mq = $lms->saveLesson(['module_id' => $mm, 'title' => 'Check your understanding', 'slug' => '', 'body_html' => '<p>A quick check before your certificate. You need 67% to pass — you can retake it.</p>', 'quiz_json' => json_encode(['pass' => 67, 'questions' => json_decode($bank(3), true)['questions']])]);
$mu = $crUser('rules-legacy@test.invalid');
$db->prepare('INSERT INTO quiz_attempts (user_id, lesson_id, score, passed, created_at) VALUES (?,?,?,?,?)')->execute([(int) $mu['id'], $mq, 33, 0, '2020-01-01 00:00:00']);
$res = CourseRules::migrate();
ck('rules: the migration enrols learners with earlier work', $res['enrolled'] >= 1 && $lms->isEnrolled((int) $mu['id'], (int) $mc['id']));
ck('rules: it keeps an existing small quiz working as legacy', (int) $L($mq)['quiz_bank_legacy'] === 1 && CourseRules::publishBlockers($mc) === []);
ck('rules: it removes the out-of-date pass-mark sentence and writes nothing new', $L($mq)['body_html'] === '<p>A quick check before your certificate.</p>');
ck('rules: running it again changes nothing', CourseRules::migrate() === ['enrolled' => 0, 'legacy_banks' => 0, 'sentences' => 0]);
ck('rules: an attempt from before the rules does not count against the limit', QuizEngine::state($mu, $mc, $L($mq))['used'] === 0);
ck('rules: the legacy 67% is not the pass mark — the course’s 70% is', $lms->quiz($L($mq))['pass'] === 70);
ck('rules: a small legacy bank draws all it has', QuizEngine::state($mu, $mc, $L($mq))['draw_size'] === 3);
ck('rules: the seed no longer sets 67% or promises retakes', !str_contains((string) file_get_contents(AV_ROOT . '/tests/fixtures/academy_sample_lessons.php'), "'pass' => 67") && !str_contains((string) file_get_contents(AV_ROOT . '/tests/fixtures/academy_sample_lessons.php'), 'you can retake it'));
ck('rules: a migration script exists for production', is_file(AV_ROOT . '/tools/academy-phase2-migrate.php') && str_contains((string) file_get_contents(AV_ROOT . '/tools/academy-phase2-migrate.php'), 'CourseRules::migrate'));

/* ══ Course facts: one source ════════════════════════════════════════════ */
$fSlug = $ac->save(['title' => 'Rules Facts Course', 'summary' => 's', 'status' => 'published', 'access_type' => 'paid', 'price_ngn' => 15000, 'price' => 'Free',
    'format' => 'In-person', 'duration' => '12 weeks', 'location' => 'Alimosho, Lagos']);
$fc = $ac->bySlug($fSlug); $fm = $lms->addModule((int) $fc['id'], 'M');
foreach ([20, 15, 60] as $i => $mins) $lms->saveLesson(['module_id' => $fm, 'title' => "F$i", 'slug' => '', 'body_html' => '<p>x</p>', 'duration_min' => $mins]);
$f = CourseFacts::of($fc);
ck('facts: length is the lessons’ minutes added up', $f['length'] === '1 hr 35 min of lessons' && $f['minutes'] === 95 && $f['lessons'] === 3);
ck('facts: no pace is made up from the module count', $f['pace'] === '');
ck('facts: a course with lessons is delivered online, self-paced', $f['delivery'] === 'Online, self-paced');
ck('facts: the in-person programme is named as such', $f['programme'] === 'In-person: 12 weeks · Alimosho, Lagos');
ck('facts: a paid course is not free, whatever its label says', $f['price']['free'] === false && $f['price']['label'] === '₦15,000' && $f['price']['currency'] === 'NGN' && $f['price']['amount'] === 15000);
ck('facts: an open course is free', CourseFacts::price(['access_type' => 'open'])['free'] === true);
ck('facts: a set pace is shown', CourseFacts::of(['id' => (int) $fc['id'], 'pace_weeks' => 4] + $fc)['pace'] === 'about 4 weeks');
ck('facts: a course with no lessons keeps its own labels', CourseFacts::of(['format' => 'In-person', 'duration' => '10 weeks'], [])['length'] === '10 weeks');
$html = render_page(AV_ROOT . '/academy/course.php', ['slug' => $fSlug]);
ck('facts: the course page states the facts once', str_contains($html, '1 hr 35 min of lessons') && str_contains($html, 'Online, self-paced') && str_contains($html, 'Also runs In-person: 12 weeks') && !str_contains($html, 'Suggested 1 week'));
ck('facts: the structured data does not call a paid course free', str_contains($html, '"isAccessibleForFree":false') && str_contains($html, '"priceCurrency":"NGN"'));
ck('facts: the course page did not throw', !str_contains($html, 'render_page: threw'));
ck('facts: a cover that is not on disk becomes the title tile', str_contains(avac_cover(['title' => 'X', 'cover_url' => '/uploads/missing-cover.jpg'], 'k'), 'avac-tile') && str_contains(avac_cover(['title' => 'X', 'cover_url' => ''], 'k'), 'avac-tile'));
ck('facts: a remote cover carries the fallback hook', str_contains(avac_cover(['title' => 'X', 'cover_url' => 'https://example.com/a.jpg'], 'k'), 'data-avac-cover="k"'));
ck('facts: the browser swaps a broken cover for the tile', str_contains((string) file_get_contents(AV_ROOT . '/academy/avac.js'), "img[data-avac-cover]"));

/* ══ The player and the API ══════════════════════════════════════════════ */
$pv = $crUser('rules-page@test.invalid'); $pvid = (int) $pv['id'];
gt_sign_in($pvid);
$html = render_page(AV_ROOT . '/academy/learn.php', ['course' => $slug, 'lesson' => $L($l1)['slug']]);
ck('page: not enrolled, the lesson offers Start learning as a form', str_contains($html, 'name="avle_action" value="start"') && str_contains($html, 'name="csrf"') && !str_contains($html, '<p>One.</p>'));
CourseRules::start($pv, $c);
$html = render_page(AV_ROOT . '/academy/learn.php', ['course' => $slug, 'lesson' => $L($l1)['slug']]);
ck('page: enrolled, lesson 1 opens', str_contains($html, '<p>One.</p>'));
ck('page: Mark complete waits, and says how long, to assistive technology too', str_contains($html, 'aria-disabled="true" aria-describedby="avle-wait avle-need-end"') && str_contains($html, 'You can mark this complete in 8 min.'));
ck('page: it says the lesson must be read to the end, and marks the end for the player', str_contains($html, 'data-avle-need-end="scroll"') && str_contains($html, 'Read to the end of the lesson to finish it.') && str_contains($html, 'data-avle-endmark'));
ck('page: the lesson list says what is locked and why', str_contains($html, 'Opens after you finish Lesson 1: Read one.') && str_contains($html, '(locked)'));
ck('page: opening the lesson started its clock', CourseRules::firstOpened($pvid, $l1) !== null);
$html = render_page(AV_ROOT . '/academy/learn.php', ['course' => $slug, 'lesson' => $L($l2)['slug']]);
ck('page: an out-of-order lesson is shut with the reason and a way back', !str_contains($html, '<p>Two.</p>') && str_contains($html, 'Opens after you finish Lesson 1: Read one.') && str_contains($html, 'Go to Lesson 1: Read one'));
CourseRules::grantException($pvid, $cid, 'order', 'Page test: skip the order', 'staff@test.invalid');
$html = render_page(AV_ROOT . '/academy/learn.php', ['course' => $slug, 'lesson' => $L($lq)['slug']]);
ck('page: the first graded work shows the pledge, as a plain form', str_contains($html, 'Integrity pledge') && str_contains($html, 'name="avle_action" value="pledge"') && str_contains($html, 'name="agree"') && !str_contains($html, 'data-avle-quiz '));
CourseRules::makePledge($pvid, $cid);
$html = render_page(AV_ROOT . '/academy/learn.php', ['course' => $slug, 'lesson' => $L($lq)['slug']]);
ck('page: after the pledge the quiz shows a drawn set of 10, with its draw id', preg_match('/data-draw="(\d+)"/', $html, $mm1) === 1 && substr_count($html, 'class="avle-q"') === 10 && str_contains($html, 'Graded quiz · pass mark 70% · 3 attempts allowed · 10 questions drawn from 12'));
$dpage = QuizEngine::open($pv, $c, $L($lq));
QuizEngine::submit($pv, $c, $L($lq), (int) $dpage['id'], array_fill(0, 10, 99));
$html = render_page(AV_ROOT . '/academy/learn.php', ['course' => $slug, 'lesson' => $L($lq)['slug']]);
ck('page: after a failed attempt it says when the next opens, in hours', str_contains($html, 'Available again in 24 h') && !str_contains($html, 'data-avle-quiz '));
ck('page: and does not show which answers were wrong', !str_contains($html, 'class="avle-reveal"'));
$html = render_page(AV_ROOT . '/academy/learn.php', ['course' => $slug, 'lesson' => $L($la)['slug']]);
ck('page: an assignment asks for the AI-use declaration', str_contains($html, 'Did you use AI tools on this work?') && str_contains($html, 'name="ai_use" value="none"') && str_contains($html, 'name="ai_use" value="assisted"') && str_contains($html, 'name="ai_use_note"'));
ck('page: no inline handlers on the player', preg_match('/\son[a-z]+\s*=\s*"/i', $html) === 0);
gt_sign_in(0);
$html = render_page(AV_ROOT . '/academy/learn.php', ['course' => $slug, 'lesson' => $L($l1)['slug']]);
ck('page: a visitor is asked to sign in, and sees no lesson', str_contains($html, 'Sign in') && !str_contains($html, '<p>One.</p>'));

$apiSrc = (string) file_get_contents(AV_ROOT . '/academy/api.php');
ck('api: join enrols through CourseRules::start', str_contains($apiSrc, 'CourseRules::start($u, $c)'));
ck('api: completing checks enrolment, order, time and the end', str_contains($apiSrc, 'CourseRules::canComplete($u, $c, $lesson)'));
ck('api: the end is reported through CourseRules, origin-checked', (bool) preg_match('~case \'lesson_reached\':.*?require_same_origin\(\);.*?CourseRules::recordReachedEnd\(\$u, \$c, \$lesson,~s', $apiSrc));
$avleSrc = (string) file_get_contents(AV_ROOT . '/academy/avle.js');
ck('player: a video counts what was played, not where the playhead is', str_contains($avleSrc, 'v.played') && str_contains($avleSrc, "reached('video')") && !str_contains($avleSrc, 'now / v.duration >= 0.9'));
ck('api: quizzes are submitted against the draw', str_contains($apiSrc, "QuizEngine::submit(\$u, \$c, \$lesson, (int) (\$body['draw'] ?? 0), \$answers)") && !str_contains($apiSrc, '$lms->gradeQuiz('));
ck('api: assignments need the pledge and the AI declaration', str_contains($apiSrc, 'CourseRules::needsPledge($u, $c)') && str_contains($apiSrc, 'CourseRules::aiDeclaration('));
ck('api: every item action goes through the lesson state', str_contains($apiSrc, '$st = CourseRules::lessonState($u, $c, $l);'));
$learnSrc = (string) file_get_contents(AV_ROOT . '/academy/learn.php');
ck('page: its forms check the origin and a signed token', str_contains($learnSrc, 'require_same_origin();') && str_contains($learnSrc, 'av_csrf_valid('));
