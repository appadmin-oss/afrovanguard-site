<?php
/**
 * lib/CourseRules.php — how a course is taken: enrolment, lesson order, the
 * minimum time on a lesson, the integrity pledge, staff exceptions, and the
 * course's own limits for quizzes (lib/QuizEngine.php applies those).
 *
 * Runbook: docs/academy/course-taking-rules.md (owner: Academy Registrar).
 *
 * The rules, each checked on the server whatever the page shows:
 *
 *   · ENROLMENT. Lessons (other than free previews), quizzes, assignments and
 *     the certificate need an enrolment. "Start learning" makes one, once, for
 *     anybody the course's access rule lets in (LmsRepository::canAccess).
 *     Somebody who has already done work on a course is enrolled the first time
 *     it is checked ("grandfathered"), so nobody mid-course is locked out.
 *   · ORDER. A lesson opens once the one before it is complete. A lesson the
 *     learner has already completed always opens, so progress made before
 *     this rule existed keeps working.
 *   · MINIMUM TIME. A lesson can be marked complete only after a share of its
 *     stated length (min_time_pct of duration_min, between a floor and a cap)
 *     has passed since the learner FIRST opened it. The first opening is
 *     written here, on the server, when the page is drawn, so no clock in the
 *     browser can be wound forward.
 *   · THE END. A reading lesson is complete only once the learner has reached
 *     the end of it on the page; a lesson with a video file, once they have
 *     played at least 90% of it (not skipped to the end). The page reports it
 *     (lesson_reached), the server keeps when, and "Mark complete" asks.
 *   · PLEDGE. Before the first graded work in a course the learner makes a
 *     short integrity pledge. It is stored with the time it was made.
 *   · EXCEPTIONS. Staff can lift the order, minimum-time or end rule for one
 *     learner on one course, with a written reason. Every exception is kept,
 *     including after it is withdrawn.
 *
 * Staff who teach the course (LmsRepository::teaches) are not held by any of
 * it: somebody has to be able to check a course before learners arrive.
 *
 * Schema: the "Phase 2" blocks in db/schema*.sql.
 */
declare(strict_types=1);

final class CourseRules
{
    /** The defaults every course starts with. A course overrides them in courses.rules_json. */
    public const DEFAULTS = [
        'quiz_attempts'      => 3,     // graded attempts per quiz
        'quiz_wait_hours'    => 24,    // wait after an attempt that did not pass
        'quiz_draw'          => 10,    // questions drawn for each attempt
        'quiz_bank_min'      => 10,    // a NEW graded quiz needs at least this many questions to publish
        'min_time_pct'       => 75,    // share of a lesson's stated minutes before it can be marked complete
        'min_time_floor_sec' => 60,    // never less than this…
        'min_time_cap_sec'   => 1800,  // …and never more than this (30 minutes)
    ];
    /** What staff may set each to, inclusive. */
    public const LIMITS = [
        'quiz_attempts'      => [1, 10],
        'quiz_wait_hours'    => [0, 168],
        'quiz_draw'          => [1, 100],
        'quiz_bank_min'      => [1, 100],
        'min_time_pct'       => [0, 100],
        'min_time_floor_sec' => [0, 3600],
        'min_time_cap_sec'   => [0, 7200],
    ];
    public const LABELS = [
        'quiz_attempts'      => 'Graded attempts per quiz',
        'quiz_wait_hours'    => 'Hours to wait after an attempt that did not pass',
        'quiz_draw'          => 'Questions drawn for each attempt',
        'quiz_bank_min'      => 'Smallest question bank a new graded quiz may publish with',
        'min_time_pct'       => 'Minimum time on a lesson, as a % of its stated length',
        'min_time_floor_sec' => 'Minimum time floor (seconds)',
        'min_time_cap_sec'   => 'Minimum time cap (seconds)',
    ];

    public const PLEDGE_VERSION = '2026-12';
    public const PLEDGE_TEXT = 'I will do the graded work in this course myself. I will not copy answers, share them, or let anyone else do the work for me. If I use an AI tool on an assignment, I will say so when I submit it.';

    /** Exception kinds staff can grant, and what each lifts. */
    public const EXCEPTIONS = [
        'order'    => 'Lesson order — the learner may open lessons in any order',
        'min_time' => 'Minimum time — the learner may mark lessons complete without waiting',
        'end'      => 'Reaching the end — the learner may mark lessons complete without reaching the end of the page or video',
        'all'      => 'Lesson order, minimum time and reaching the end',
        /* Not part of 'all': letting someone in after a course has closed is its own decision (ADR 0077). */
        'dates'    => 'Course dates — the learner may enrol and work outside the dates set for the course',
    ];
    public const REASON_MIN = 5;

    /** courses rows by id, for this request. */
    private static array $courses = [];

    public static function forget(): void { self::$courses = []; }

    private static function db(): PDO { return Database::pdo(); }
    private static function now(): string { return gmdate('Y-m-d H:i:s'); }
    private static function ts(string $t): int { return $t === '' ? 0 : (int) (strtotime($t . ' UTC') ?: 0); }

    public static function course(int $courseId): ?array
    {
        if ($courseId <= 0) return null;
        if (!array_key_exists($courseId, self::$courses)) {
            $s = self::db()->prepare('SELECT * FROM courses WHERE id = ?');
            $s->execute([$courseId]);
            self::$courses[$courseId] = $s->fetch() ?: null;
        }
        return self::$courses[$courseId];
    }

    /* ── The course's limits: the one source ─────────────────────────────── */

    /**
     * The course's rules, defaults filled in, each clamped to LIMITS, plus
     * `pass_mark` — the course's pass mark (Grading::passMark), which is the
     * one pass mark: the overall grade AND every quiz.
     */
    public static function settings(array $course): array
    {
        $raw = json_decode((string) ($course['rules_json'] ?? ''), true);
        $out = self::DEFAULTS;
        if (is_array($raw)) {
            foreach (self::DEFAULTS as $k => $_) {
                if (isset($raw[$k]) && is_numeric($raw[$k])) $out[$k] = self::clamp($k, (int) $raw[$k]);
            }
        }
        if ($out['min_time_cap_sec'] < $out['min_time_floor_sec']) $out['min_time_cap_sec'] = $out['min_time_floor_sec'];
        $out['pass_mark'] = self::passMark($course);
        return $out;
    }

    private static function clamp(string $k, int $v): int
    {
        [$lo, $hi] = self::LIMITS[$k];
        return max($lo, min($hi, $v));
    }

    /**
     * The pass mark: Grading::passMark — course_grading.pass_mark, falling
     * back to courses.pass_mark, then 70. Not a second copy: quizzes read the
     * course's one pass mark through here.
     */
    public static function passMark(array $course): int
    {
        if (!empty($course['id'])) return max(1, min(100, Grading::passMark((int) $course['id'])));
        $p = isset($course['pass_mark']) && $course['pass_mark'] !== '' && $course['pass_mark'] !== null ? (int) $course['pass_mark'] : 70;
        return max(1, min(100, $p));
    }

    /** The pass mark for a course by id (70 when the course is unknown). */
    public static function passMarkFor(int $courseId): int
    {
        return $courseId > 0 ? max(1, min(100, Grading::passMark($courseId))) : 70;
    }

    /**
     * Turn submitted settings into rules_json: only known keys, clamped, and
     * only the ones that differ from the defaults (so a later change to a
     * default reaches every course that never chose otherwise). '' = none.
     */
    public static function encodeSettings(array $in): string
    {
        $out = [];
        foreach (self::DEFAULTS as $k => $d) {
            if (!isset($in[$k]) || $in[$k] === '' || !is_numeric($in[$k])) continue;
            $v = self::clamp($k, (int) $in[$k]);
            if ($v !== $d) $out[$k] = $v;
        }
        return $out ? (string) json_encode($out) : '';
    }

    /* ── Enrolment ───────────────────────────────────────────────────────── */

    /** Does this person teach the course (and so stand outside these rules)? */
    public static function isStaff(?array $user, array $course): bool
    {
        return $user !== null && (new LmsRepository())->teaches($user, $course);
    }

    /**
     * Is this learner enrolled? A learner with work on the course already
     * (a completed lesson, a quiz attempt, a submission, a certificate) but no
     * enrolment row is enrolled now, quietly: they started before enrolment
     * was a rule, and must not be locked out of what they began.
     */
    public static function enrolled(int $userId, int $courseId): bool
    {
        if ($userId <= 0 || $courseId <= 0) return false;
        $db = self::db();
        $s = $db->prepare('SELECT 1 FROM course_enrolment WHERE user_id = ? AND course_id = ?');
        $s->execute([$userId, $courseId]);
        if ($s->fetchColumn()) return true;
        if (!self::hasPriorWork($userId, $courseId)) return false;
        $db->prepare(Database::insertIgnore('course_enrolment', ['user_id', 'course_id']))->execute([$userId, $courseId]);
        return true;
    }

    /**
     * Work on the course from BEFORE enrolment was a rule (the cutover, when
     * migrate() first ran on this database). Work after it was only possible
     * with an enrolment, so it never grandfathers anybody in: otherwise a
     * progress row written some other way would be an enrolment by the back door.
     */
    private static function hasPriorWork(int $userId, int $courseId): bool
    {
        self::migrateOnce();
        $cut = (string) (Database::metaGet('academy_phase2_cutover') ?? '');
        $db = self::db();
        foreach ([
            ['SELECT 1 FROM lesson_progress WHERE user_id = ? AND course_id = ?', 'completed_at'],
            ['SELECT 1 FROM assignment_submissions WHERE user_id = ? AND course_id = ?', 'created_at'],
            ['SELECT 1 FROM certificates WHERE user_id = ? AND course_id = ?', 'issued_at'],
            ['SELECT 1 FROM quiz_attempts q JOIN lessons l ON l.id = q.lesson_id WHERE q.user_id = ? AND l.course_id = ?', 'q.created_at'],
        ] as [$sql, $col]) {
            $args = [$userId, $courseId];
            if ($cut !== '') { $sql .= " AND $col < ?"; $args[] = $cut; }
            try { $s = $db->prepare($sql . ' LIMIT 1'); $s->execute($args); if ($s->fetchColumn()) return true; }
            catch (Throwable $e) { /* a table an old database lacks */ }
        }
        return false;
    }

    /**
     * "Start learning": enrol this learner if the course's access rule lets
     * them in. Idempotent — a second call is ['ok' => true, 'newly' => false].
     *
     * @return array{ok: bool, newly?: bool, code?: string, error?: string}
     */
    public static function start(array $user, array $course): array
    {
        $uid = (int) ($user['id'] ?? 0); $cid = (int) ($course['id'] ?? 0);
        if ($uid <= 0 || $cid <= 0) return ['ok' => false, 'code' => 'signin', 'error' => 'Sign in to start learning.'];
        if (($course['status'] ?? 'published') !== 'published' && !self::isStaff($user, $course))
            return ['ok' => false, 'code' => 'missing', 'error' => 'This course is not open yet.'];
        /* The course's dates (ADR 0077). Somebody already enrolled stays enrolled. */
        if (!CourseSchedule::canEnrol($course) && !self::isStaff($user, $course)
            && !self::enrolled($uid, $cid) && !self::hasException($uid, $cid, 'dates')) {
            return ['ok' => false, 'code' => CourseSchedule::phase($course)['enrol'] === 'soon' ? 'not_yet' : 'closed',
                    'error' => CourseSchedule::enrolMessage($course)];
        }
        $lms = new LmsRepository();
        if (!$lms->canAccess($user, $course, ['is_preview' => 0])) {
            $access = (string) ($course['access_type'] ?? 'open');
            $why = ['paid' => 'This course needs to be paid for, or an Academy membership, before you can start.',
                    'membership' => 'This course is for Academy members. Become a member to start.',
                    'restricted' => 'This course is restricted. Enter your pass code, or ask an Academy admin for access.'][$access]
                 ?? 'You do not have access to this course yet.';
            return ['ok' => false, 'code' => 'access', 'error' => $why];
        }
        $had = self::enrolled($uid, $cid);
        if ($had) return ['ok' => true, 'newly' => false];
        $lms->enrol($uid, $cid);
        if (class_exists('Notify')) {
            $facts = class_exists('CourseFacts') ? CourseFacts::of($course) : [];
            Notify::enrolled($user, $course + ['length_label' => $facts['length'] ?? 'Self-paced', 'lessons_count' => (string) ($facts['lessons'] ?? '')]);
        }
        return ['ok' => true, 'newly' => true];
    }

    /* ── Lesson order ────────────────────────────────────────────────────── */

    /**
     * Where a learner stands on one lesson.
     *
     *   read     may see the lesson's content (a free preview is readable by anyone)
     *   open     may work on it: complete it, take its quiz, submit its assignment
     *   code     staff | open | preview | drip | signin | access | enrol | order
     *            | not_started | ended   (the course's dates, ADR 0077)
     *   message  a sentence saying what is locked and why, for the page
     *   n        the lesson's number in the course; prev/prev_n the one before
     */
    public static function lessonState(?array $user, array $course, array $lesson, ?array $doneIds = null): array
    {
        $lms = new LmsRepository();
        $cid = (int) $course['id']; $lid = (int) ($lesson['id'] ?? 0);
        $ordered = $lms->orderedLessons($cid);
        $n = 0; $prev = null;
        foreach ($ordered as $i => $l) {
            if ((int) $l['id'] === $lid) { $n = $i + 1; $prev = $ordered[$i - 1] ?? null; break; }
        }
        $base = ['n' => $n, 'prev' => $prev, 'prev_n' => $n - 1];
        $preview = !empty($lesson['is_preview']);
        $staff = self::isStaff($user, $course);
        if (class_exists('LmsDrip') && !LmsDrip::lessonOpen($lesson) && !$staff) {
            $at = self::ts(trim((string) ($lesson['available_at'] ?? '')));
            return $base + ['read' => false, 'open' => false, 'code' => 'drip',
                'message' => 'This lesson opens on ' . ($at ? gmdate('j F Y', $at) : 'a later date') . '.'];
        }
        if ($staff) return $base + ['read' => true, 'open' => true, 'code' => 'staff', 'message' => ''];
        if (!$user) {
            return $base + ['read' => $preview, 'open' => false, 'code' => $preview ? 'preview' : 'signin',
                'message' => $preview ? 'This is a free preview. Sign in and start learning to save your progress.' : 'Sign in and start learning to open this lesson.'];
        }
        if (!$lms->canAccess($user, $course, ['is_preview' => 0])) {
            return $base + ['read' => $preview, 'open' => false, 'code' => $preview ? 'preview' : 'access',
                'message' => $preview ? 'This is a free preview of the course.' : 'You do not have access to this course yet.'];
        }
        $uid = (int) $user['id'];
        $datesHeld = CourseSchedule::hasDates($course) && !self::hasException($uid, $cid, 'dates');
        if (!self::enrolled($uid, $cid)) {
            if ($datesHeld && !CourseSchedule::canEnrol($course)) {
                $why = CourseSchedule::enrolMessage($course);
                return $base + ['read' => $preview, 'open' => false, 'code' => $preview ? 'preview' : 'enrol',
                    'message' => $preview ? 'This is a free preview. ' . $why : $why];
            }
            return $base + ['read' => $preview, 'open' => false, 'code' => $preview ? 'preview' : 'enrol',
                'message' => $preview ? 'This is a free preview. Choose Start learning to save your progress and go on.'
                                      : 'Choose Start learning to enrol on this course. Lessons open once you are enrolled.'];
        }
        if ($datesHeld) {
            $ph = CourseSchedule::phase($course);
            if ($ph['run'] === 'soon') {
                return $base + ['read' => $preview, 'open' => false, 'code' => 'not_started',
                    'message' => 'You are enrolled. The course starts on ' . CourseSchedule::when($ph['times']['starts_at']) . ', and this lesson opens then.'];
            }
            if ($ph['run'] === 'ended') {
                return $base + ['read' => true, 'open' => false, 'code' => 'ended',
                    'message' => 'This course ended on ' . CourseSchedule::when($ph['times']['ends_at']) . '. You can still read the lessons, but nothing more can be submitted or marked complete.'];
            }
        }
        $done = array_flip($doneIds ?? $lms->progress($uid, $cid)['ids']);
        if ($n <= 1 || isset($done[$lid]) || ($prev && isset($done[(int) $prev['id']])) || self::hasException($uid, $cid, 'order')) {
            return $base + ['read' => true, 'open' => true, 'code' => 'open', 'message' => ''];
        }
        return $base + ['read' => $preview, 'open' => false, 'code' => 'order',
            'message' => 'Opens after you finish Lesson ' . ($n - 1) . ($prev ? ': ' . (string) $prev['title'] : '') . '.'];
    }

    /**
     * Every lesson's state at once, for the contents list: id => state. One
     * progress read, one enrolment read.
     */
    public static function lessonStates(?array $user, array $course): array
    {
        $lms = new LmsRepository();
        $cid = (int) $course['id'];
        $done = ($user && self::enrolled((int) $user['id'], $cid)) ? $lms->progress((int) $user['id'], $cid)['ids'] : [];
        $out = [];
        foreach ($lms->orderedLessons($cid) as $l) $out[(int) $l['id']] = self::lessonState($user, $course, $l, $done);
        return $out;
    }

    /* ── Minimum time on a lesson ───────────────────────────────────────── */

    /** Seconds a lesson must have been open before it can be marked complete. */
    public static function requiredSeconds(array $course, array $lesson): int
    {
        $s = self::settings($course);
        $want = (int) round(max(0, (int) ($lesson['duration_min'] ?? 0)) * 60 * $s['min_time_pct'] / 100);
        return max($s['min_time_floor_sec'], min($s['min_time_cap_sec'], $want));
    }

    /** Note that the learner has the lesson open: the first time is kept, the latest is updated. */
    public static function recordOpen(int $userId, array $lesson): void
    {
        if ($userId <= 0 || empty($lesson['id'])) return;
        $now = self::now();
        try {
            $db = self::db();
            $ins = $db->prepare(Database::insertIgnore('lesson_visits', ['user_id', 'lesson_id', 'course_id', 'first_opened_at', 'last_seen_at']));
            $ins->execute([$userId, (int) $lesson['id'], (int) $lesson['course_id'], $now, $now]);
            if ($ins->rowCount() === 0) {
                $db->prepare('UPDATE lesson_visits SET last_seen_at = ? WHERE user_id = ? AND lesson_id = ?')->execute([$now, $userId, (int) $lesson['id']]);
            }
        } catch (Throwable $e) { error_log('[courserules] recordOpen: ' . $e->getMessage()); }
    }

    /** When the learner first opened the lesson (unix time), or null. */
    public static function firstOpened(int $userId, int $lessonId): ?int
    {
        $s = self::db()->prepare('SELECT first_opened_at FROM lesson_visits WHERE user_id = ? AND lesson_id = ?');
        $s->execute([$userId, $lessonId]);
        $t = (string) ($s->fetchColumn() ?: '');
        return $t === '' ? null : self::ts($t);
    }

    /** Seconds still to wait before the lesson can be marked complete (0 = now). */
    public static function secondsLeft(int $userId, array $course, array $lesson): int
    {
        if (self::hasException($userId, (int) $course['id'], 'min_time')) return 0;
        $need = self::requiredSeconds($course, $lesson);
        if ($need <= 0) return 0;
        $first = self::firstOpened($userId, (int) $lesson['id']);
        if ($first === null) return $need;
        return max(0, $need - (time() - $first));
    }

    /* ── Reaching the end of a lesson ───────────────────────────────────── */

    private static bool $visitColsEnsured = false;
    /** lesson_visits.reached_end_at / reached_how (migration 0028); a safety net for older databases. */
    public static function ensureVisitColumns(): void
    {
        if (self::$visitColsEnsured) return;
        self::$visitColsEnsured = true;
        try {
            if (!Database::tableExists('lesson_visits')) return;
            foreach (['reached_end_at', 'reached_how'] as $c) {
                if (!Database::columnExists('lesson_visits', $c)) self::db()->exec("ALTER TABLE lesson_visits ADD COLUMN $c VARCHAR(32) NOT NULL DEFAULT ''");
            }
        } catch (Throwable $e) { error_log('[courserules] ensureVisitColumns: ' . $e->getMessage()); }
    }

    /** What "the end" means for this lesson: 'video' when it plays a video file we can
     *  measure, otherwise 'scroll' (the end of the lesson on the page, embeds included). */
    public static function endSignal(array $lesson): string
    {
        if (LmsRepository::lessonType($lesson) === 'video' && class_exists('Embeds')) {
            $v = Embeds::lessonVideo((string) ($lesson['video_url'] ?? ''));
            if (($v['kind'] ?? '') === 'file') return 'video';
        }
        return 'scroll';
    }

    /**
     * The page says the learner reached the end. Kept the first time. Refused when the
     * lesson is not open to them, when it was never opened (the page writes that), or
     * when the signal is the wrong kind (a scroll does not stand in for a video).
     */
    public static function recordReachedEnd(array $user, array $course, array $lesson, string $how): array
    {
        $st = self::lessonState($user, $course, $lesson);
        if (!$st['open']) return ['ok' => false, 'code' => 'open', 'error' => 'This lesson is not open to you.'];
        if ($how !== self::endSignal($lesson)) return ['ok' => false, 'code' => 'how', 'error' => 'That is not how this lesson is finished.'];
        $uid = (int) $user['id'];
        if (self::firstOpened($uid, (int) $lesson['id']) === null) return ['ok' => false, 'code' => 'visit', 'error' => 'Open the lesson first.'];
        self::ensureVisitColumns();
        self::db()->prepare("UPDATE lesson_visits SET reached_end_at = ?, reached_how = ? WHERE user_id = ? AND lesson_id = ? AND reached_end_at = ''")
            ->execute([self::now(), $how, $uid, (int) $lesson['id']]);
        return ['ok' => true];
    }

    /** Has the learner reached the end of this lesson (or does a staff exception lift it)? */
    public static function reachedEnd(int $userId, array $course, array $lesson): bool
    {
        if (self::hasException($userId, (int) $course['id'], 'end')) return true;
        self::ensureVisitColumns();
        try {
            $s = self::db()->prepare('SELECT reached_end_at, reached_how FROM lesson_visits WHERE user_id = ? AND lesson_id = ?');
            $s->execute([$userId, (int) $lesson['id']]);
            $r = $s->fetch(PDO::FETCH_ASSOC);
            return $r && (string) $r['reached_end_at'] !== '' && (string) $r['reached_how'] === self::endSignal($lesson);
        } catch (Throwable $e) { error_log('[courserules] reachedEnd: ' . $e->getMessage()); return false; }
    }

    /**
     * May this learner mark this lesson complete now? The server's answer to
     * "Mark complete" (academy/api.php lesson_complete and the video's
     * auto-complete both come here).
     */
    public static function canComplete(array $user, array $course, array $lesson): array
    {
        $st = self::lessonState($user, $course, $lesson);
        if (!$st['open']) {
            $code = in_array($st['code'], ['enrol', 'preview'], true) ? 'enrol' : $st['code'];
            return ['ok' => false, 'code' => $code, 'error' => $code === 'enrol' ? 'Choose Start learning to enrol before you complete lessons.' : $st['message']];
        }
        if ($st['code'] === 'staff') return ['ok' => true];
        $left = self::secondsLeft((int) $user['id'], $course, $lesson);
        if ($left > 0) {
            return ['ok' => false, 'code' => 'min_time', 'seconds_left' => $left,
                'error' => 'Take your time with this lesson — you can mark it complete in ' . self::wait($left) . '.'];
        }
        if (!self::reachedEnd((int) $user['id'], $course, $lesson)) {
            $video = self::endSignal($lesson) === 'video';
            return ['ok' => false, 'code' => 'end', 'need' => self::endSignal($lesson),
                'error' => $video ? 'Watch the video through (at least 90% of it) before you mark this lesson complete.'
                                  : 'Read to the end of this lesson before you mark it complete.'];
        }
        return ['ok' => true];
    }

    /** "under a minute" · "4 min" · "23 h" · "2 days" — how long a wait is, said plainly. */
    public static function wait(int $seconds): string
    {
        if ($seconds < 60) return 'under a minute';
        if ($seconds < 3600) { $m = (int) ceil($seconds / 60); return $m . ' min'; }
        if ($seconds < 2 * 86400) { $h = (int) ceil($seconds / 3600); return $h . ' h'; }
        return (int) ceil($seconds / 86400) . ' days';
    }

    /* ── Staff exceptions ────────────────────────────────────────────────── */

    /**
     * Does this learner hold a live exception of this kind on the course? 'all'
     * covers order, min_time and end, never 'dates'.
     */
    public static function hasException(int $userId, int $courseId, string $kind): bool
    {
        try {
            $s = self::db()->prepare($kind === 'dates'
                ? "SELECT 1 FROM course_rule_exceptions WHERE user_id = ? AND course_id = ? AND revoked_at = '' AND kind = ? LIMIT 1"
                : "SELECT 1 FROM course_rule_exceptions WHERE user_id = ? AND course_id = ? AND revoked_at = '' AND kind IN (?, 'all') LIMIT 1");
            $s->execute([$userId, $courseId, $kind]);
            return (bool) $s->fetchColumn();
        } catch (Throwable $e) { return false; }
    }

    /** Every exception for a learner on a course (or every course when $courseId = 0), newest first. */
    public static function exceptions(int $userId, int $courseId = 0): array
    {
        $sql = 'SELECT * FROM course_rule_exceptions WHERE user_id = ?' . ($courseId ? ' AND course_id = ?' : '') . ' ORDER BY id DESC';
        $s = self::db()->prepare($sql);
        $s->execute($courseId ? [$userId, $courseId] : [$userId]);
        return $s->fetchAll() ?: [];
    }

    public static function grantException(int $userId, int $courseId, string $kind, string $reason, string $actor): array
    {
        $reason = trim($reason);
        if (!isset(self::EXCEPTIONS[$kind])) return ['ok' => false, 'code' => 'kind', 'error' => 'Choose what the exception lifts.'];
        if (mb_strlen($reason) < self::REASON_MIN) return ['ok' => false, 'code' => 'reason', 'error' => 'Write a reason of at least ' . self::REASON_MIN . ' characters.'];
        if (!self::course($courseId)) return ['ok' => false, 'code' => 'missing', 'error' => 'Course not found.'];
        $u = self::db()->prepare('SELECT id FROM lms_users WHERE id = ?'); $u->execute([$userId]);
        if (!$u->fetchColumn()) return ['ok' => false, 'code' => 'missing', 'error' => 'No such learner.'];
        self::db()->prepare('INSERT INTO course_rule_exceptions (user_id, course_id, kind, reason, granted_by, granted_at) VALUES (?,?,?,?,?,?)')
            ->execute([$userId, $courseId, $kind, mb_substr($reason, 0, 1000), mb_substr($actor, 0, 191), self::now()]);
        return ['ok' => true, 'id' => (int) self::db()->lastInsertId()];
    }

    public static function revokeException(int $id, string $reason, string $actor): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < self::REASON_MIN) return ['ok' => false, 'code' => 'reason', 'error' => 'Write a reason of at least ' . self::REASON_MIN . ' characters.'];
        $st = self::db()->prepare("UPDATE course_rule_exceptions SET revoked_at = ?, revoked_by = ?, revoke_reason = ? WHERE id = ? AND revoked_at = ''");
        $st->execute([self::now(), mb_substr($actor, 0, 191), mb_substr($reason, 0, 1000), $id]);
        return $st->rowCount() ? ['ok' => true] : ['ok' => false, 'code' => 'missing', 'error' => 'No live exception with that number.'];
    }

    /* ── Integrity pledge ────────────────────────────────────────────────── */

    /** The learner's pledge on this course ({pledge_version, pledged_at}), or null. */
    public static function pledge(int $userId, int $courseId): ?array
    {
        try {
            $s = self::db()->prepare('SELECT pledge_version, pledged_at FROM integrity_pledges WHERE user_id = ? AND course_id = ?');
            $s->execute([$userId, $courseId]);
            return $s->fetch() ?: null;
        } catch (Throwable $e) { return null; }
    }

    /** Record the pledge (once; a second call keeps the first time). */
    public static function makePledge(int $userId, int $courseId, string $ip = ''): array
    {
        if ($userId <= 0 || !self::course($courseId)) return ['ok' => false, 'error' => 'Course not found.'];
        if (!self::enrolled($userId, $courseId)) return ['ok' => false, 'code' => 'enrol', 'error' => 'Choose Start learning to enrol first.'];
        self::db()->prepare(Database::insertIgnore('integrity_pledges', ['user_id', 'course_id', 'pledge_version', 'pledged_at', 'ip']))
            ->execute([$userId, $courseId, self::PLEDGE_VERSION, self::now(), mb_substr($ip, 0, 64)]);
        return ['ok' => true, 'pledge' => self::pledge($userId, $courseId)];
    }

    /** Must the learner pledge before this graded work? (Staff never.) */
    public static function needsPledge(array $user, array $course): bool
    {
        if (self::isStaff($user, $course)) return false;
        return self::pledge((int) $user['id'], (int) $course['id']) === null;
    }

    /* ── AI-use declaration on an assignment ────────────────────────────── */

    public const AI_USE = ['none' => 'I did not use AI tools', 'assisted' => 'I used AI tools to help'];

    /**
     * Check a declaration: ['ok', 'ai_use', 'ai_use_note'] or ['ok' => false, 'error'].
     * "assisted" needs a short description of what the tool did.
     */
    public static function aiDeclaration($use, $note): array
    {
        $use = is_string($use) ? trim($use) : '';
        $note = trim(str_replace("\r\n", "\n", is_string($note) ? $note : ''));
        if (!isset(self::AI_USE[$use])) return ['ok' => false, 'code' => 'ai_use', 'error' => 'Say whether you used AI tools on this work.'];
        if ($use === 'assisted' && mb_strlen($note) < 10) return ['ok' => false, 'code' => 'ai_use', 'error' => 'Describe how you used AI tools (at least 10 characters).'];
        return ['ok' => true, 'ai_use' => $use, 'ai_use_note' => $use === 'assisted' ? mb_substr($note, 0, 2000) : ''];
    }

    /* ── The certificate ─────────────────────────────────────────────────── */

    /**
     * What these rules add to a certificate: an enrolment, and whatever
     * certificateExtraRequirements() says. Called by LmsRepository before any
     * certificate is issued or reported as earned.
     */
    public static function certificateAllowed(int $userId, int $courseId): bool
    {
        return self::enrolled($userId, $courseId) && self::certificateExtraRequirements($userId, $courseId);
    }

    /**
     * HOOK — further course-taking requirements before a certificate, beyond
     * the grades: return false while one is not met. Every route to a
     * certificate goes through LmsRepository::courseworkMet / issueCertificate,
     * which call certificateAllowed(), which calls this.
     *
     * The panel presentation is not here: it is Phase 3's own gate,
     * PanelReview::certificateGate, checked next to this one in
     * LmsRepository::requirementsMet and issueCertificate ("Phase 3 hook").
     */
    public static function certificateExtraRequirements(int $userId, int $courseId): bool
    {
        return true;
    }

    /* ── Question banks (the Studio's view) ──────────────────────────────── */

    /**
     * A graded quiz whose bank is under the course's minimum:
     * ['size' => n, 'min' => m, 'legacy' => bool] or null when it is fine
     * (or is not a graded quiz). Legacy = it existed before the rule and is
     * kept working, with a warning to staff.
     */
    public static function smallBank(array $course, array $lesson): ?array
    {
        $q = json_decode((string) ($lesson['quiz_json'] ?? ''), true);
        if (!is_array($q) || empty($q['questions']) || (array_key_exists('graded', $q) && !$q['graded'])) return null;
        if (in_array((string) ($lesson['kind'] ?? ''), ['assignment', 'discussion'], true)) return null;
        $n = 0;
        foreach ((array) $q['questions'] as $item) if (is_array($item) && LmsRepository::normaliseQuestion($item)) $n++;
        $min = self::settings($course)['quiz_bank_min'];
        if ($n >= $min) return null;
        return ['size' => $n, 'min' => $min, 'legacy' => !empty($lesson['quiz_bank_legacy'])];
    }

    /** Graded quizzes that stop the course being published: small banks that are not legacy. */
    public static function publishBlockers(array $course): array
    {
        $s = self::db()->prepare('SELECT id, title, kind, quiz_json, quiz_bank_legacy FROM lessons WHERE course_id = ? ORDER BY position, id');
        $s->execute([(int) $course['id']]);
        $out = [];
        foreach ($s->fetchAll() as $l) {
            $b = self::smallBank($course, $l);
            if ($b && !$b['legacy']) $out[] = ['lesson' => (int) $l['id'], 'title' => (string) $l['title']] + $b;
        }
        return $out;
    }

    /** "“Quiz 1” has 3 questions; a graded quiz needs at least 10. …" — why publishing is refused. */
    public static function blockerSentence(array $blockers): string
    {
        if (!$blockers) return '';
        $parts = array_map(static fn($b) => '“' . $b['title'] . '” has ' . $b['size'] . ' question' . ($b['size'] === 1 ? '' : 's'), $blockers);
        return 'This course cannot be published yet: ' . implode('; ', $parts) . '. A graded quiz needs at least ' . (int) $blockers[0]['min']
             . ' questions in its bank, so each learner gets their own set. Add questions in the Studio, or make the quiz a practice quiz.';
    }

    /* ── Data migration (idempotent) ─────────────────────────────────────── */

    /**
     * Bring existing data under the rules without taking anything away:
     *
     *   1. Enrol everybody who has work on a course but no enrolment row.
     *   2. Mark graded quizzes already smaller than the bank minimum as
     *      legacy, so they keep working (with a warning to staff).
     *   3. Remove the starter quiz's sentence "You need 67% to pass — you can
     *      retake it.", which is no longer true: the pass mark is the course's
     *      and attempts are limited. Nothing is written in its place.
     *
     * Safe to run any number of times. tools/academy-phase2-migrate.php runs
     * it; so does migrateOnce() the first time the player is used.
     *
     * @return array{enrolled: int, legacy_banks: int, sentences: int}
     */
    public static function migrate(?PDO $db = null): array
    {
        $db = $db ?? self::db();
        if ((string) (Database::metaGet('academy_phase2_cutover') ?? '') === '') Database::metaSet('academy_phase2_cutover', self::now());
        $out = ['enrolled' => 0, 'legacy_banks' => 0, 'sentences' => 0];
        $pairs = [];
        foreach ([
            'SELECT DISTINCT user_id, course_id FROM lesson_progress',
            'SELECT DISTINCT user_id, course_id FROM assignment_submissions',
            'SELECT DISTINCT user_id, course_id FROM certificates',
            'SELECT DISTINCT q.user_id, l.course_id FROM quiz_attempts q JOIN lessons l ON l.id = q.lesson_id',
        ] as $sql) {
            try { foreach ($db->query($sql)->fetchAll(PDO::FETCH_NUM) as [$u, $c]) $pairs[(int) $u . ':' . (int) $c] = [(int) $u, (int) $c]; }
            catch (Throwable $e) { /* table missing on an old database */ }
        }
        $ins = $db->prepare(Database::insertIgnore('course_enrolment', ['user_id', 'course_id']));
        foreach ($pairs as [$u, $c]) { $ins->execute([$u, $c]); $out['enrolled'] += $ins->rowCount(); }

        $courses = [];
        foreach ($db->query('SELECT * FROM courses')->fetchAll(PDO::FETCH_ASSOC) as $c) $courses[(int) $c['id']] = $c;
        $mark = $db->prepare('UPDATE lessons SET quiz_bank_legacy = 1 WHERE id = ? AND quiz_bank_legacy = 0');
        $body = $db->prepare('UPDATE lessons SET body_html = ? WHERE id = ?');
        foreach ($db->query("SELECT id, course_id, kind, quiz_json, quiz_bank_legacy, body_html FROM lessons WHERE quiz_json IS NOT NULL AND quiz_json <> ''")->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $c = $courses[(int) $l['course_id']] ?? null;
            if ($c && ($b = self::smallBank($c, $l)) && !$b['legacy']) { $mark->execute([(int) $l['id']]); $out['legacy_banks'] += $mark->rowCount(); }
            $html = (string) $l['body_html'];
            $fixed = preg_replace('/ You need \d{1,3}% to pass — you can retake it\./u', '', $html);
            if (is_string($fixed) && $fixed !== $html) { $body->execute([$fixed, (int) $l['id']]); $out['sentences']++; }
        }
        return $out;
    }

    private static bool $migrated = false;

    /** Run migrate() once per database (remembered in the meta table). */
    public static function migrateOnce(): void
    {
        if (self::$migrated) return;
        self::$migrated = true;
        try {
            if (Database::metaGet('academy_phase2_migrated') === '1') return;
            self::migrate();
            Database::metaSet('academy_phase2_migrated', '1');
        } catch (Throwable $e) { error_log('[courserules] migrate: ' . $e->getMessage()); }
    }

    /** Test seam: forget that migrateOnce() ran. */
    public static function forgetMigrated(): void { self::$migrated = false; }
}
