<?php
/**
 * lib/CourseSchedule.php — when an Academy course is available (ADR 0077).
 *
 * Four optional dates on a course, each stored in UTC as 'Y-m-d H:i:s' (the
 * same form as lessons.available_at) and entered and shown in Lagos time:
 *
 *   enrol_opens_at   before it nobody new can enrol ("Enrolment opens …")
 *   enrol_closes_at  from it nobody new can enrol ("Enrolment closed")
 *   starts_at        before it enrolled learners cannot open lessons
 *   ends_at          from it nobody new can enrol, and graded work closes:
 *                    lessons stay readable, nothing more is submitted
 *
 * Empty means no limit, so a course with no dates behaves exactly as before.
 * Somebody already enrolled stays enrolled when enrolment closes.
 *
 * Who is held: learners. Staff who teach the course are not (CourseRules::
 * isStaff), and staff can lift the dates for one learner with a written
 * reason: the 'dates' exception (CourseRules::EXCEPTIONS). 'all' does not
 * include it: letting someone work after a course has closed is its own
 * decision.
 *
 * Every check is on the server: CourseRules::start (enrolment),
 * CourseRules::lessonState (lessons, quizzes, assignments, completion) and
 * academy/pay.php (no payment for a course nobody can enrol on). The pages only
 * say what those decided.
 */
declare(strict_types=1);

final class CourseSchedule
{
    public const FIELDS = ['enrol_opens_at', 'enrol_closes_at', 'starts_at', 'ends_at'];
    public const LABELS = [
        'enrol_opens_at'  => 'Enrolment opens',
        'enrol_closes_at' => 'Enrolment closes',
        'starts_at'       => 'Course starts',
        'ends_at'         => 'Course ends',
    ];

    /** Stands in for the clock in tests. */
    public static ?int $now = null;

    private static bool $ready = false;

    private static function now(): int { return self::$now ?? time(); }

    private static function tz(): DateTimeZone
    {
        try { return new DateTimeZone(defined('AV_TZ') ? (string) AV_TZ : 'Africa/Lagos'); }
        catch (Throwable $e) { return new DateTimeZone('Africa/Lagos'); }
    }

    /** The columns, on a database that predates migration 0039. */
    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        try {
            $pdo = Database::pdo();
            foreach (self::FIELDS as $f) {
                if (!Database::columnExists('courses', $f)) $pdo->exec("ALTER TABLE courses ADD COLUMN $f VARCHAR(32) NOT NULL DEFAULT ''");
            }
            Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS course_interest (id INTEGER PRIMARY KEY AUTOINCREMENT, course_id INTEGER NOT NULL, user_id INTEGER NOT NULL, created_at VARCHAR(32) NOT NULL DEFAULT '', notified_at VARCHAR(32) NOT NULL DEFAULT '')");
            Database::execSchema($pdo, 'CREATE UNIQUE INDEX IF NOT EXISTS uq_course_interest ON course_interest(course_id, user_id)');
        } catch (Throwable $e) { error_log('[academy] schedule columns: ' . $e->getMessage()); }
    }

    /* ── "Tell me when enrolment opens" ──────────────────────────────────── */

    /**
     * Put a learner on the list for a course whose enrolment has not opened.
     * LmsDrip::sweepSchedule emails and rings everyone on it once it opens.
     */
    public static function remember(int $userId, array $course): array
    {
        $cid = (int) ($course['id'] ?? 0);
        if ($userId <= 0) return ['ok' => false, 'code' => 'signin', 'error' => 'Sign in so we know who to tell.'];
        if ($cid <= 0 || ($course['status'] ?? 'published') !== 'published') return ['ok' => false, 'code' => 'missing', 'error' => 'Course not found.'];
        if (self::phase($course)['enrol'] !== 'soon') return ['ok' => false, 'code' => 'not_soon', 'error' => self::enrolMessage($course) ?: 'Enrolment is already open. Choose Start learning.'];
        self::ensure();
        $db = Database::pdo();
        $db->prepare(Database::insertIgnore('course_interest', ['course_id', 'user_id', 'created_at']))
            ->execute([$cid, $userId, gmdate('Y-m-d H:i:s', self::now())]);
        return ['ok' => true, 'message' => 'Done. We will email you when enrolment opens on ' . self::when(self::times($course)['enrol_opens_at']) . '.'];
    }

    public static function waiting(int $userId, int $courseId): bool
    {
        if ($userId <= 0 || $courseId <= 0) return false;
        try {
            self::ensure();
            $s = Database::pdo()->prepare("SELECT 1 FROM course_interest WHERE course_id = ? AND user_id = ? AND notified_at = '' LIMIT 1");
            $s->execute([$courseId, $userId]);
            return (bool) $s->fetchColumn();
        } catch (Throwable $e) { return false; }
    }

    /* ── Reading ─────────────────────────────────────────────────────────── */

    /** A stored UTC value as a Unix time, or 0 for none. */
    public static function ts(?string $utc): int
    {
        $utc = trim((string) $utc);
        if ($utc === '' || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $utc)) return 0;
        return (int) (strtotime($utc . ' UTC') ?: 0);
    }

    /** The four dates as Unix times (0 = not set). */
    public static function times(array $course): array
    {
        $out = [];
        foreach (self::FIELDS as $f) $out[$f] = self::ts($course[$f] ?? '');
        return $out;
    }

    public static function hasDates(array $course): bool
    {
        return (bool) array_filter(self::times($course));
    }

    /**
     * Where the course stands now.
     *
     *   enrol    'soon' | 'open' | 'closed'   may somebody new enrol?
     *   run      'soon' | 'running' | 'ended' may enrolled learners work?
     */
    public static function phase(array $course, ?int $at = null): array
    {
        $t = self::times($course);
        $now = $at ?? self::now();
        $ended = $t['ends_at'] && $now >= $t['ends_at'];
        if ($ended) $enrol = 'closed';
        elseif ($t['enrol_opens_at'] && $now < $t['enrol_opens_at']) $enrol = 'soon';
        elseif ($t['enrol_closes_at'] && $now >= $t['enrol_closes_at']) $enrol = 'closed';
        else $enrol = 'open';
        $run = $ended ? 'ended' : (($t['starts_at'] && $now < $t['starts_at']) ? 'soon' : 'running');
        return ['enrol' => $enrol, 'run' => $run, 'times' => $t];
    }

    public static function canEnrol(array $course, ?int $at = null): bool
    {
        return self::phase($course, $at)['enrol'] === 'open';
    }

    /* ── Words ───────────────────────────────────────────────────────────── */

    /** "5 January 2027, 9:00am" in Lagos time ("5 January 2027" at midnight). */
    public static function when(int $ts): string
    {
        if ($ts <= 0) return '';
        $d = (new DateTimeImmutable('@' . $ts))->setTimezone(self::tz());
        return $d->format('H:i') === '00:00' ? $d->format('j F Y') : $d->format('j F Y, g:ia');
    }

    /** The shorter form for a card: "5 Jan 2027". */
    public static function day(int $ts): string
    {
        return $ts > 0 ? (new DateTimeImmutable('@' . $ts))->setTimezone(self::tz())->format('j M Y') : '';
    }

    /** Why somebody cannot enrol now, as a sentence; '' when they can. */
    public static function enrolMessage(array $course, ?int $at = null): string
    {
        $p = self::phase($course, $at); $t = $p['times'];
        if ($p['enrol'] === 'open') return '';
        if ($p['run'] === 'ended') return 'This course ended on ' . self::when($t['ends_at']) . '. It is not taking new learners.';
        if ($p['enrol'] === 'soon') return 'Enrolment opens on ' . self::when($t['enrol_opens_at']) . '.';
        return 'Enrolment for this course closed on ' . self::when($t['enrol_closes_at']) . '.';
    }

    /**
     * Everything a page needs to show the dates: one short status for a badge,
     * one sentence, and the rows of a dates list. Rows only for dates that are set.
     */
    public static function view(array $course, ?int $at = null): array
    {
        $p = self::phase($course, $at); $t = $p['times'];
        $rows = [];
        foreach (self::FIELDS as $f) if ($t[$f]) $rows[] = [self::LABELS[$f], self::when($t[$f])];
        if ($p['run'] === 'ended') { $badge = 'Ended'; $line = 'This course ended on ' . self::when($t['ends_at']) . '.'; }
        elseif ($p['enrol'] === 'soon') { $badge = 'Enrolment opens ' . self::day($t['enrol_opens_at']); $line = self::enrolMessage($course, $at); }
        elseif ($p['enrol'] === 'closed') { $badge = 'Enrolment closed'; $line = self::enrolMessage($course, $at); }
        elseif ($p['run'] === 'soon') { $badge = 'Starts ' . self::day($t['starts_at']); $line = 'The course starts on ' . self::when($t['starts_at']) . '.' . ($t['enrol_closes_at'] ? ' Enrol by ' . self::when($t['enrol_closes_at']) . '.' : ''); }
        elseif ($t['enrol_closes_at']) { $badge = 'Enrol by ' . self::day($t['enrol_closes_at']); $line = 'Enrolment is open until ' . self::when($t['enrol_closes_at']) . '.'; }
        elseif ($t['ends_at']) { $badge = 'Runs until ' . self::day($t['ends_at']); $line = 'The course runs until ' . self::when($t['ends_at']) . '.'; }
        else { $badge = ''; $line = ''; }
        return ['has' => (bool) $rows, 'enrol' => $p['enrol'], 'run' => $p['run'], 'badge' => $badge, 'line' => $line, 'rows' => $rows];
    }

    /* ── Writing (the Studio) ────────────────────────────────────────────── */

    /** A stored UTC value as the Studio's datetime-local value in Lagos time ('' for none). */
    public static function toLocal(?string $utc): string
    {
        $ts = self::ts($utc);
        return $ts ? (new DateTimeImmutable('@' . $ts))->setTimezone(self::tz())->format('Y-m-d\TH:i') : '';
    }

    /**
     * The Studio's four values (Lagos time, 'Y-m-d\TH:i', or '' for none) as
     * the columns to store, or the first thing wrong with them.
     *
     * @return array{ok:bool, fields?:array<string,string>, error?:string, field?:string}
     */
    public static function fromInput(array $in): array
    {
        $out = []; $ts = [];
        foreach (self::FIELDS as $f) {
            $v = trim((string) ($in[$f] ?? ''));
            if ($v === '') { $out[$f] = ''; $ts[$f] = 0; continue; }
            $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $v, self::tz())
              ?: DateTimeImmutable::createFromFormat('!Y-m-d', $v, self::tz());
            $errs = DateTimeImmutable::getLastErrors();
            if (!$d || ($errs && ($errs['warning_count'] || $errs['error_count']))) {
                return ['ok' => false, 'field' => $f, 'error' => self::LABELS[$f] . ': enter a date and time.'];
            }
            $y = (int) $d->format('Y');
            if ($y < 2000 || $y > 2100) return ['ok' => false, 'field' => $f, 'error' => self::LABELS[$f] . ': enter a year between 2000 and 2100.'];
            $u = $d->setTimezone(new DateTimeZone('UTC'));
            $out[$f] = $u->format('Y-m-d H:i:s'); $ts[$f] = $u->getTimestamp();
        }
        foreach ([['enrol_opens_at', 'enrol_closes_at', 'Enrolment must close after it opens.'],
                  ['starts_at', 'ends_at', 'The course must end after it starts.'],
                  ['enrol_opens_at', 'ends_at', 'Enrolment must open before the course ends.']] as [$a, $b, $msg]) {
            if ($ts[$a] && $ts[$b] && $ts[$b] <= $ts[$a]) return ['ok' => false, 'field' => $b, 'error' => $msg];
        }
        if ($ts['enrol_closes_at'] && $ts['ends_at'] && $ts['enrol_closes_at'] > $ts['ends_at']) {
            return ['ok' => false, 'field' => 'enrol_closes_at', 'error' => 'Enrolment cannot close after the course ends.'];
        }
        return ['ok' => true, 'fields' => $out];
    }
}
