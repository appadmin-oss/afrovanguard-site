<?php
/**
 * academy/api.php — public Academy + LMS API.
 *
 *  Catalogue:  GET list | GET course&slug | POST enroll {slug,name,email}
 *  Accounts:   GET me | POST register | POST login | POST logout
 *  Learning:   POST join {slug} | POST lesson_complete {course,lesson}
 *              POST lesson_uncomplete | POST lesson_reached {course,lesson,how} | GET progress&course=slug
 *              POST pledge {course} — the integrity pledge (lib/CourseRules)
 *  Courseware: POST quiz_submit {course,lesson,draw,answers} · assignment_submit
 *              {course,lesson,body,url,ai_use,ai_use_note} · assignment_grade (teacher)
 *
 *  Course-taking rules (enrolment, lesson order, minimum time, quiz attempts,
 *  the pledge, AI-use declarations) are lib/CourseRules.php and
 *  lib/QuizEngine.php; runbook docs/academy/course-taking-rules.md.
 *              POST forum_thread · forum_reply · forum_moderate (teacher)
 *              POST review_save · GET grades&course=slug
 *  Coach:      POST coach_ask {course,lesson,q,mode,history}
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_GET['action'] ?? 'list');
$body = [];
if ($method === 'POST') { $body = json_decode(file_get_contents('php://input') ?: '', true) ?: $_POST; }
$slug = preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($_GET['slug'] ?? $_GET['course'] ?? $body['slug'] ?? $body['course'] ?? '')));

/** Org accounts (@afrovanguard.org.ng) must sign in with Google. Refuse the
 *  email/code/password paths — but only when Google is actually configured, so
 *  org members are never locked out if SSO isn't set up. The login page also
 *  redirects them client-side; this is the fail-closed server guard. The reply
 *  carries google:true + the hint so the client can bounce to Google. */
function av_require_google_for_org(string $email): void {
    $email = trim($email);
    if ($email !== '' && GoogleAuth::configured() && LmsAuth::isOrgEmail($email)) {
        json_out(['ok' => false, 'google' => true, 'hint' => $email,
            'error' => 'Afrovanguard accounts sign in with Google — redirecting you now.'], 403);
    }
}

try {
    CourseRules::migrateOnce();
    $ac = new AcademyRepository();
    $lms = new LmsRepository();
    $cw = new LmsCourseware(null, $lms);
    /* Progress as the player paints it: `certified` says whether the certificate
       is actually earned — finishing every item is not passing the course. */
    $prog = fn(int $uid, int $cid): array => $lms->progress($uid, $cid) + ['certified' => (bool) $lms->getCertificate($uid, $cid)];
    /** The course + lesson named in the request, with access checked, or a JSON refusal. */
    $item = function (array $u) use ($ac, $lms, $slug, $body): array {
        $c = $slug ? $ac->bySlug($slug) : null;
        $l = $c ? $lms->lesson((int) $c['id'], preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['lesson'] ?? '')))) : null;
        if (!$l) json_out(['ok' => false, 'error' => 'Lesson not found.'], 404);
        /* Working on an item needs an enrolment and the lesson before it done (CourseRules). */
        $st = CourseRules::lessonState($u, $c, $l);
        if (!$st['open']) json_out(['ok' => false, 'code' => $st['code'], 'error' => $st['message'] !== '' ? $st['message'] : 'No access to this lesson.'], 403);
        return [$c, $l];
    };

    switch ($action) {
        case 'list':    json_out(['ok' => true, 'courses' => $ac->all()]);
        case 'course':
            $c = $slug ? $ac->bySlug($slug) : null;
            if (!$c) json_out(['ok' => false, 'error' => 'Not found.'], 404);
            json_out(['ok' => true, 'course' => AcademyRepository::publicView($c)]);

        case 'enroll': // lead-capture form (non-account)
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('enroll', 8, 600)) json_out(['ok' => false, 'error' => 'Too many submissions — please try later.'], 429);
            if (!$ac->enroll($slug, $body)) json_out(['ok' => false, 'error' => 'Please provide a valid name and email.'], 422);
            json_out(['ok' => true, 'message' => 'Application received — we will be in touch shortly.']);

        /* ── Accounts ── */
        case 'me':
            $u = LmsAuth::user();
            json_out(['ok' => true, 'user' => $u ? LmsAuth::publicUser($u) + ['photo' => CardPhoto::headerPhoto((int) $u['id'])] : null, 'member' => $u ? $lms->isMember((int) $u['id']) : false,
                'teaches' => $u ? (LmsAuth::atLeast($u, 'coordinator') || CourseTeam::teachesAnything((int) $u['id'])) : false]);
        case 'register':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            av_require_google_for_org((string) ($body['email'] ?? ''));
            if (!av_rate_ok('lms_register', 6, 900)) json_out(['ok' => false, 'error' => 'Too many attempts — try again later.'], 429);
            json_out(LmsAuth::register((string) ($body['name'] ?? ''), (string) ($body['email'] ?? ''), (string) ($body['password'] ?? '')));
        case 'login':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            av_require_google_for_org((string) ($body['email'] ?? ''));
            if (!av_rate_ok('lms_login', 10, 900)) json_out(['ok' => false, 'error' => 'Too many attempts — try again later.'], 429);
            json_out(LmsAuth::login((string) ($body['email'] ?? ''), (string) ($body['password'] ?? '')));
        case 'logout':
            LmsAuth::logout(); json_out(['ok' => true]);

        /* ── Passwordless: email one-time code ── */
        case 'auth-methods':   // which sign-in methods the page should offer
            json_out(['ok' => true, 'methods' => AuthPolicy::publicMethods()]);
        case 'otp-request':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!AuthPolicy::allows('otp')) json_out(['ok' => false, 'error' => 'Code sign-in is turned off.'], 403);
            av_require_google_for_org((string) ($body['email'] ?? ''));
            if (!av_rate_ok('otp_request', 6, 900)) json_out(['ok' => false, 'error' => 'Too many code requests — wait a few minutes.'], 429);
            $r = Otp::request((string) ($body['email'] ?? ''), 'login');
            // Enumeration-safe: a valid address always reports "sent".
            json_out($r['ok'] ? ['ok' => true, 'message' => 'If that address can receive mail, a code is on its way.'] : $r, $r['ok'] ? 200 : 422);
        case 'otp-verify':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('otp_verify', 12, 900)) json_out(['ok' => false, 'error' => 'Too many attempts — try again later.'], 429);
            av_require_google_for_org((string) ($body['email'] ?? ''));
            json_out(LmsAuth::loginWithOtp((string) ($body['email'] ?? ''), (string) ($body['code'] ?? ''), (string) ($body['name'] ?? '')));
        /* ── Forgotten password ──
           Rate-limited harder than login: this one sends mail, so it is the
           endpoint somebody would use to bury an address under reset links. */
        case 'reset-request':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('pwd_reset_req', 5, 900)) json_out(['ok' => false, 'error' => 'Too many reset requests — wait a few minutes.'], 429);
            json_out(LmsAuth::requestPasswordReset((string) ($body['email'] ?? '')));
        case 'reset-complete':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('pwd_reset_done', 12, 900)) json_out(['ok' => false, 'error' => 'Too many attempts — try again later.'], 429);
            $r = LmsAuth::completePasswordReset((string) ($body['token'] ?? ''), (string) ($body['password'] ?? ''));
            json_out($r, $r['ok'] ? 200 : 422);

        case 'set-password':   // add/replace a password (after signing in by code)
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            $u = LmsAuth::require();
            json_out(LmsAuth::setPassword((int) $u['id'], (string) ($body['password'] ?? '')));

        case 'verify-email': {
            // The emailed link is a GET (browser navigation, no same-origin) →
            // verify + redirect into the portal. A POST returns JSON. The 64-hex
            // token is the secret, so no same-origin check is needed here.
            $token = preg_replace('/[^a-f0-9]/', '', (string) ($_GET['token'] ?? $body['token'] ?? ''));
            $vu = $token !== '' ? LmsAuth::verifyEmailToken($token) : null;
            if ($method === 'GET') {
                header('Location: ' . ($vu ? '/portal/?verified=1' : '/login/?verify_error=1'), true, 302);
                exit;
            }
            json_out($vu
                ? ['ok' => true, 'user' => LmsAuth::publicUser($vu)]
                : ['ok' => false, 'error' => 'This verification link is invalid or has expired.'],
                $vu ? 200 : 400);
        }

        case 'resend-verification':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('lms_resend', 5, 900)) json_out(['ok' => false, 'error' => 'Too many attempts — try again later.'], 429);
            LmsAuth::resendVerification((string) ($body['email'] ?? ''));
            json_out(['ok' => true, 'message' => 'If that account still needs verifying, a new link is on its way.']);

        /* ── Learning ── */
        case 'join':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            $u = LmsAuth::require();
            $c = $ac->bySlug($slug);
            if (!$c) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            /* "Start learning": enrol if the access rule lets them in. Idempotent. */
            $r = CourseRules::start($u, $c);
            if (empty($r['ok'])) json_out($r, ($r['code'] ?? '') === 'access' ? 402 : 403);
            json_out($r);
        case 'notify_open': {
            /* "Tell me when enrolment opens" (ADR 0077): the cron tick sends the email. */
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('notify_open', 20, 600)) json_out(['ok' => false, 'error' => 'Too many attempts — please try again shortly.'], 429);
            $u = LmsAuth::require();
            $c = $ac->bySlug($slug);
            if (!$c) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $r = CourseSchedule::remember((int) $u['id'], $c);
            json_out($r, !empty($r['ok']) ? 200 : 409);
        }
        case 'pledge': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            $u = LmsAuth::require();
            $c = $ac->bySlug($slug);
            if (!$c) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            if (empty($body['agree'])) json_out(['ok' => false, 'code' => 'agree', 'error' => 'Tick the box to make the pledge.'], 422);
            $r = CourseRules::makePledge((int) $u['id'], (int) $c['id'], av_client_ip());
            json_out($r, $r['ok'] ? 200 : 403);
        }
        case 'lesson_complete':
        case 'lesson_uncomplete':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            $u = LmsAuth::require();
            $c = $ac->bySlug($slug);
            $lesson = $c ? $lms->lesson((int) $c['id'], preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['lesson'] ?? '')))) : null;
            if (!$lesson) json_out(['ok' => false, 'error' => 'Lesson not found.'], 404);
            if ($action === 'lesson_complete') {
                $lt = LmsRepository::lessonType($lesson);
                if ($lt === 'assignment') json_out(['ok' => false, 'error' => 'Submit this assignment to complete it.'], 409);
                if ($lt === 'discussion') json_out(['ok' => false, 'error' => 'Post your reply to complete this discussion.'], 409);
                if ($lms->needsQuiz($lesson)) json_out(['ok' => false, 'error' => 'Submit this lesson’s quiz to complete it.'], 409);
                /* Enrolled, in order, and open long enough (CourseRules::canComplete). */
                $can = CourseRules::canComplete($u, $c, $lesson);
                if (empty($can['ok'])) json_out(['ok' => false] + $can, ($can['code'] ?? '') === 'min_time' ? 409 : 403);
                $lms->markComplete((int) $u['id'], $lesson);
                $done = $lms->completeIfDone((int) $u['id'], (int) $c['id']);
                if (!empty($done['newly'])) Notify::completed($u, $c, academy_url($c['slug'] . '/certificate'));
            } else {
                if (!CourseRules::enrolled((int) $u['id'], (int) $c['id']) && !CourseRules::isStaff($u, $c)) json_out(['ok' => false, 'code' => 'enrol', 'error' => 'No access to this lesson.'], 403);
                $lms->unmark((int) $u['id'], (int) $lesson['id']);
            }
            json_out(['ok' => true, 'progress' => $prog((int) $u['id'], (int) $c['id'])]);
        case 'lesson_reached': {
            /* The page saw the learner reach the end of the lesson (scrolled to it, or played
               90% of its video). Kept once; "Mark complete" asks for it (CourseRules::reachedEnd). */
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('lesson_reached', 60, 600)) json_out(['ok' => false, 'error' => 'Too many requests — try again shortly.'], 429);
            $u = LmsAuth::require();
            $c = $ac->bySlug($slug);
            $lesson = $c ? $lms->lesson((int) $c['id'], preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['lesson'] ?? '')))) : null;
            if (!$lesson) json_out(['ok' => false, 'error' => 'Lesson not found.'], 404);
            $r = CourseRules::recordReachedEnd($u, $c, $lesson, (string) ($body['how'] ?? ''));
            json_out($r, $r['ok'] ? 200 : 409);
        }
        case 'quiz_submit':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            $u = LmsAuth::require();
            $c = $ac->bySlug($slug);
            $lesson = $c ? $lms->lesson((int) $c['id'], preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['lesson'] ?? '')))) : null;
            if (!$lesson) json_out(['ok' => false, 'error' => 'Lesson not found.'], 404);
            $st = CourseRules::lessonState($u, $c, $lesson);
            if (!$st['open']) json_out(['ok' => false, 'code' => $st['code'], 'error' => $st['message'] !== '' ? $st['message'] : 'No access.'], 403);
            /* An answer is an option index AS SHOWN in the drawn set, or a list
               of them for a multi-select; `draw` names the set (QuizEngine). */
            $answers = array_map(static fn($a) => is_array($a) ? array_map('intval', $a) : (int) $a, array_values((array) ($body['answers'] ?? [])));
            $res = QuizEngine::submit($u, $c, $lesson, (int) ($body['draw'] ?? 0), $answers);
            if (empty($res['ok'])) json_out(['ok' => false, 'error' => (string) ($res['error'] ?? 'This lesson has no quiz.')] + $res, in_array($res['code'] ?? '', ['no_attempts', 'cooldown', 'passed', 'stale', 'pledge'], true) ? 409 : 400);
            if (!empty($res['passed']) || empty($res['graded'])) {
                $done = $lms->completeIfDone((int) $u['id'], (int) $c['id']);
                /* Finishing the course is the bigger news, so when the quiz
                   that passed is also the last thing outstanding, only the
                   certificate email goes — not both in the same minute. */
                if (!empty($done['newly'])) Notify::completed($u, $c, academy_url($c['slug'] . '/certificate'));
                elseif (!empty($res['graded'])) Notify::quizPassed($u, $lesson, $res, academy_url($c['slug'] . '/learn/'));
            }
            $res['progress'] = $prog((int) $u['id'], (int) $c['id']);
            json_out($res);

        /* ── Assignments ── */
        case 'assignment_submit': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('asg_submit', 20, 600)) json_out(['ok' => false, 'error' => 'Too many submissions — try again shortly.'], 429);
            $u = LmsAuth::require();
            [$c, $l] = $item($u);
            if (CourseRules::needsPledge($u, $c)) json_out(['ok' => false, 'code' => 'pledge', 'error' => 'Make the integrity pledge before your first graded work in this course.'], 409);
            $ai = CourseRules::aiDeclaration($body['ai_use'] ?? null, $body['ai_use_note'] ?? '');
            if (empty($ai['ok'])) json_out($ai, 422);
            $r = $cw->submit((int) $u['id'], $l, (string) ($body['body'] ?? ''), (string) ($body['url'] ?? ''), $ai);
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'assignment_grade': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            $u = LmsAuth::require();
            $sub = $cw->submissionById((int) ($body['id'] ?? 0));
            $gc = null;
            if ($sub) { $q = Database::pdo()->prepare('SELECT * FROM courses WHERE id = ?'); $q->execute([(int) $sub['course_id']]); $gc = $q->fetch() ?: null; }
            if (!$sub || !$gc) json_out(['ok' => false, 'error' => 'Submission not found.'], 404);
            // A lesson-assignment grade reaches the learner at once, so it is a lead's or instructor's call (CourseTeam 'grade_lessons').
            if (!LmsAuth::atLeast($u, 'coordinator') && !CourseTeam::can((int) $gc['id'], (int) $u['id'], 'grade_lessons')) json_out(['ok' => false, 'error' => 'Only this course’s lead or an instructor on its team can grade lesson assignments.'], 403);
            $ret = !empty($body['return']);
            $score = isset($body['score']) && $body['score'] !== '' ? (int) $body['score'] : null;
            $r = $cw->grade((int) $sub['id'], $score, (string) ($body['feedback'] ?? ''), (int) $u['id'], $ret);
            if (!empty($r['newly'])) {
                $learner = $lms->memberById((int) $sub['user_id']);
                if ($learner) Notify::completed($learner, $gc, academy_url($gc['slug'] . '/certificate'));
            }
            $lms->audit($ret ? 'assignment_return' : 'assignment_grade', (string) $gc['slug'], 'submission ' . (int) $sub['id'] . ($ret ? '' : ' · ' . (int) $score), (string) $u['email']);
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'grades': {
            $u = LmsAuth::require();
            $c = $slug ? $ac->bySlug($slug) : null;
            if (!$c) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            json_out(['ok' => true, 'grades' => $cw->grades((int) $u['id'], $c)]);
        }

        /* ── Discussions ── */
        case 'forum_thread':
        case 'forum_reply': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('forum_post', 20, 600)) json_out(['ok' => false, 'error' => 'You’re posting quickly — wait a few minutes.'], 429);
            $u = LmsAuth::require();
            $c = $slug ? $ac->bySlug($slug) : null;
            if (!$c) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            /* The forum is for the people taking the course. */
            if (!$lms->canAccess($u, $c, ['is_preview' => 0]) && !$lms->teaches($u, $c)) json_out(['ok' => false, 'error' => 'Join this course to take part in its discussions.'], 403);
            if ($action === 'forum_thread') {
                $r = $cw->createThread((int) $u['id'], (int) $c['id'], (string) ($body['title'] ?? ''), (string) ($body['body'] ?? ''));
                json_out($r, $r['ok'] ? 200 : 422);
            }
            if (!empty($body['lesson'])) {          // a discussion item: reply to its prompt
                [, $l] = $item($u);
                if (LmsRepository::lessonType($l) !== 'discussion') json_out(['ok' => false, 'error' => 'This item is not a discussion.'], 400);
                $t = $cw->promptThread($l);
            } else {
                $t = $cw->thread((int) ($body['thread'] ?? 0));
            }
            if (!$t || (int) $t['course_id'] !== (int) $c['id']) json_out(['ok' => false, 'error' => 'Discussion not found.'], 404);
            $r = $cw->reply((int) $u['id'], (int) $t['id'], (string) ($body['body'] ?? ''));
            if (!empty($r['completed_item'])) {
                $done = $lms->completeIfDone((int) $u['id'], (int) $c['id']);
                if (!empty($done['newly'])) Notify::completed($u, $c, academy_url($c['slug'] . '/certificate'));
                $r['progress'] = $prog((int) $u['id'], (int) $c['id']);
            }
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'forum_moderate': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            $u = LmsAuth::require();
            $c = $slug ? $ac->bySlug($slug) : null;
            if (!$c || !$lms->teaches($u, $c)) json_out(['ok' => false, 'error' => 'Only this course’s instructor can moderate.'], 403);
            $what = ($body['what'] ?? '') === 'post' ? 'post' : 'thread';
            $id = (int) ($body['id'] ?? 0);
            $own = $what === 'post' ? $cw->postById($id) : $cw->thread($id);
            if (!$own || (int) $own['course_id'] !== (int) $c['id']) json_out(['ok' => false, 'error' => 'Not found.'], 404);
            json_out(['ok' => $cw->moderate($what, $id, (string) ($body['op'] ?? ''))]);
        }

        /* ── Ratings and reviews ── */
        case 'review_save': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('review_save', 10, 600)) json_out(['ok' => false, 'error' => 'Too many attempts — try again shortly.'], 429);
            $u = LmsAuth::require();
            $c = $slug ? $ac->bySlug($slug) : null;
            if (!$c) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            $r = $cw->saveReview((int) $u['id'], (int) $c['id'], (int) ($body['rating'] ?? 0), (string) ($body['body'] ?? ''));
            json_out($r, $r['ok'] ? 200 : 422);
        }
        case 'review_hide': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            $u = LmsAuth::require();
            $c = $slug ? $ac->bySlug($slug) : null;
            if (!$c || !$lms->teaches($u, $c)) json_out(['ok' => false, 'error' => 'Only this course’s instructor can moderate.'], 403);
            json_out(['ok' => $cw->hideReview((int) ($body['id'] ?? 0), empty($body['show']), (int) $c['id'])]);
        }

        /* ── The study coach ──────────────────────────────────────────────
           Grounded in the lesson the learner is reading, gated on the same
           access as the lesson, and rate-limited because each question is a
           model call somebody pays for. It never marks work — see
           lib/LmsCoach.php, which has no path to a grade. */
        case 'coach_ask': {
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            $u = LmsAuth::require();
            /* PUBLISHED only, like every other learner action: a draft is
               not a lesson anybody is taking, and the coach must not read
               one out. */
            $c = $slug ? $ac->bySlug($slug) : null;
            $lesson = $c ? $lms->lesson((int) $c['id'], preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['lesson'] ?? '')))) : null;
            if (!$lesson) json_out(['ok' => false, 'error' => 'Lesson not found.'], 404);
            if (!$lms->canAccess($u, $c, $lesson)) json_out(['ok' => false, 'error' => 'No access to this lesson.'], 403);
            if (!LmsCoach::available()) json_out(['ok' => false, 'error' => 'The study coach is not switched on.'], 503);
            // Per learner (the allowance is theirs wherever they are) and per address (one person, many accounts).
            if (!av_rate_ok_for('lms_coach', 'u' . (int) $u['id'], LmsCoach::RATE_ASKS, LmsCoach::RATE_WINDOW)
                || !av_rate_ok('lms_coach', LmsCoach::RATE_ASKS * 5, LmsCoach::RATE_WINDOW)) {
                json_out(['ok' => false, 'error' => 'That is a lot of questions in a short time. Take a few minutes, or ask in the discussion.'], 429);
            }
            $r = LmsCoach::ask($lesson, $c, (string) ($body['q'] ?? ''), [
                'actor'   => 'u' . (int) $u['id'],
                /* The mode is matched against a server-side list inside
                   LmsCoach — a free string reaching the model's instructions
                   would be somebody else's prompt running on our bill. */
                'mode'    => (string) ($body['mode'] ?? 'ask'),
                'history' => is_array($body['history'] ?? null) ? $body['history'] : [],
            ]);
            json_out($r, empty($r['ok']) ? 400 : 200);
        }

        case 'progress':
            $u = LmsAuth::user();
            $c = $slug ? $ac->bySlug($slug) : null;
            if (!$u || !$c) json_out(['ok' => true, 'progress' => null]);
            json_out(['ok' => true, 'progress' => $prog((int) $u['id'], (int) $c['id'])]);

        /* ── Restricted-course pass redemption ── */
        case 'pass_redeem':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            if (!av_rate_ok('pass_redeem', 10, 900)) json_out(['ok' => false, 'error' => 'Too many attempts — try again later.'], 429);
            $u = LmsAuth::require();
            $c = $slug ? $ac->bySlug($slug) : null;
            if (!$c) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            if (($c['access_type'] ?? 'open') !== 'restricted') json_out(['ok' => false, 'error' => 'This course is not pass-restricted.'], 400);
            $code = slugify((string) ($body['code'] ?? ''));
            $want = slugify((string) ($c['pass_code'] ?? ''));
            if ($want === '') json_out(['ok' => false, 'error' => 'This course has no pass — ask an Academy admin for access.'], 400);
            if ($code === '' || $code !== $want) json_out(['ok' => false, 'error' => 'That pass code is not valid for this programme.'], 422);
            $lms->grantPass((int) $u['id'], $want, $c['title'] ?? '', '', 0);
            json_out(['ok' => true, 'message' => 'Pass accepted — this programme is now unlocked.']);

        /* ── Lesson notes (cross-device, signed-in) ── */
        case 'note_save':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            $u = LmsAuth::require();
            $c = $slug ? $ac->bySlug($slug) : null;
            $lesson = $c ? $lms->lesson((int) $c['id'], preg_replace('/[^a-z0-9\-]/', '', strtolower((string) ($body['lesson'] ?? '')))) : null;
            if (!$lesson) json_out(['ok' => false, 'error' => 'Lesson not found.'], 404);
            if (!$lms->canAccess($u, $c, $lesson)) json_out(['ok' => false, 'error' => 'No access to this lesson.'], 403);
            $lms->saveNote((int) $u['id'], (int) $lesson['id'], (int) $c['id'], (string) ($body['body'] ?? ''));
            json_out(['ok' => true]);
        case 'notes_all':
            $u = LmsAuth::require();
            $c = $slug ? $ac->bySlug($slug) : null;
            if (!$c) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
            json_out(['ok' => true, 'course' => $c['title'], 'notes' => $lms->notesForCourse((int) $u['id'], (int) $c['id'])]);

        /* ── Payments (our own Paystack, or CACENTRE's checkout) ── */
        case 'pay_init':
            if ($method !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
            require_same_origin();
            /* `canCollect()`, not `configured('paystack')`. The narrow
               question — do WE hold keys — turned a willing enrolment into
               "please contact us", which is a dead end dressed as a
               message. CACENTRE can collect on our behalf; our own keys are
               still preferred when present. */
            if (!Payments::canCollect()) json_out(['ok' => false, 'error' => 'Online payment is not available yet — please contact us to enrol.'], 503);
            if (!av_rate_ok('pay_init', 12, 600)) json_out(['ok' => false, 'error' => 'Too many attempts — please try again shortly.'], 429);
            $u = LmsAuth::require();
            $kind = (($body['kind'] ?? '') === 'membership') ? 'membership' : 'course';
            $courseId = null; $amountNgn = 0; $meta = ['user_id' => (int) $u['id'], 'kind' => $kind];
            /* The kind of money, in CACENTRE's vocabulary rather than ours.
               A course fee is tuition and a membership is membership; they
               land in different income accounts, and a checkout opened with
               a stream nobody set up is refused outright — which is the
               right failure, because money swept into a default account is
               money nobody finds until the year-end review. */
            $stream = $kind === 'membership' ? 'membership' : 'tuition';
            if ($kind === 'membership') {
                if ($lms->isMember((int) $u['id']) || LmsAuth::isOrgMember($u)) json_out(['ok' => true, 'already' => true, 'message' => 'You are already a member.']);
                /* A donation the learner chooses, from the minimum (lib/AcademyDonation.php).
                   The figure charged is what is recorded, so the payment check grants access
                   only when that whole amount arrives. */
                $gift = AcademyDonation::check($body['amount_usd'] ?? '');
                if (!$gift['ok']) json_out(['ok' => false, 'error' => $gift['error']], 400);
                $amountNgn = (int) $gift['ngn'];
                if ($gift['usd'] !== null) {
                    $meta['purpose'] = 'Afrovanguard Academy — membership donation (' . AcademyDonation::usdText($gift['usd']) . ')';
                    $meta['donation_usd'] = $gift['usd'];
                    $meta['usd_ngn_rate'] = AcademyDonation::rate();
                } else {
                    $meta['purpose'] = 'Afrovanguard Academy — annual membership';
                }
            } else {
                $c = $slug ? $ac->bySlug($slug) : null;
                if (!$c) json_out(['ok' => false, 'error' => 'Course not found.'], 404);
                if (($c['access_type'] ?? 'open') !== 'paid') json_out(['ok' => false, 'error' => 'This course does not require payment.'], 400);
                if ($lms->isEnrolled((int) $u['id'], (int) $c['id']) || $lms->isMember((int) $u['id']) || LmsAuth::isOrgMember($u))
                    json_out(['ok' => true, 'already' => true, 'message' => 'You already have access to this course.']);
                /* No payment for a course nobody can enrol on now (ADR 0077). */
                if (!CourseSchedule::canEnrol($c) && !CourseRules::hasException((int) $u['id'], (int) $c['id'], 'dates'))
                    json_out(['ok' => false, 'code' => 'dates', 'error' => CourseSchedule::enrolMessage($c)], 409);
                $courseId = (int) $c['id'];
                $amountNgn = (int) ($c['price_ngn'] ?? 0);
                $meta['purpose'] = $c['title'];
                $meta['course'] = $c['slug'];
            }
            if ($amountNgn <= 0) json_out(['ok' => false, 'error' => 'This item is not available for purchase right now.'], 400);
            $reference = Payments::reference($kind);
            /* The provider is recorded FROM THE ROUTE, not assumed. pay.php
               verifies against whatever this says; verifying a CACENTRE
               charge against Paystack finds nothing and would tell somebody
               who paid that they did not. */
            $route = Payments::route();
            $lms->createPayment((int) $u['id'], $kind, $courseId, $amountNgn * 100, $reference, $route);
            $callback = rtrim(SITE_URL, '/') . '/academy/pay.php';
            $started = Payments::startCheckout(
                (string) $u['email'], $amountNgn * 100, $reference, $callback,
                $stream, (string) ($meta['purpose'] ?? ''), (string) ($u['name'] ?? ''), $meta
            );
            if (empty($started['ok'])) {
                json_out(['ok' => false, 'error' => (string) ($started['error'] ?? 'Could not start the payment.')], 502);
            }
            json_out(['ok' => true, 'authorization_url' => $started['url'], 'reference' => $reference]);

        default: json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
    }
} catch (Throwable $ex) {
    error_log('[academy api] ' . $ex->getMessage());
    json_out(['ok' => false, 'error' => av_is_prod() ? 'Server error.' : ('Server error: ' . $ex->getMessage())], 500);
}
