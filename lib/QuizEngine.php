<?php
/**
 * lib/QuizEngine.php — taking a quiz: the draw, the attempt limits, the wait,
 * the pass mark, and what a learner is told afterwards.
 *
 * Runbook: docs/academy/course-taking-rules.md (owner: Academy Registrar).
 *
 *   · A quiz's questions are its BANK (lessons.quiz_json). For each attempt
 *     the server draws `quiz_draw` questions from the bank, shuffles them and
 *     shuffles each question's options, and keeps that set in quiz_draws. The
 *     page shows the set; the answers are read against the set kept here, so
 *     the browser cannot choose questions or reorder them back.
 *   · Graded quizzes: `quiz_attempts` attempts (default 3), and after an
 *     attempt that did not pass, `quiz_wait_hours` (default 24) before the
 *     next. The pass mark is the course's (CourseRules::passMark).
 *   · Which answers were wrong is not said until the learner passes or has
 *     used every attempt — before that, a retake would be copying out a key.
 *     The score is always said.
 *   · Practice quizzes draw the whole bank, shuffled, and are not limited;
 *     they say what was right and wrong straight away.
 *   · Every attempt is a row in quiz_draws (what was asked, what was given,
 *     what was right) and in quiz_attempts (the score the grades read). Staff
 *     reset attempts by voiding them, with a reason; nothing is deleted.
 *   · Attempts made before these rules (quiz_attempts rows with no draw) do
 *     not count against the limit, so nobody is locked out mid-course; a pass
 *     among them still counts as a pass.
 */
declare(strict_types=1);

final class QuizEngine
{
    private static function db(): PDO { return Database::pdo(); }
    private static function now(): string { return gmdate('Y-m-d H:i:s'); }
    private static function ts(string $t): int { return $t === '' ? 0 : (int) (strtotime($t . ' UTC') ?: 0); }

    /** A stable fingerprint of the bank, so a draw made before an edit is not answered against the new bank. */
    public static function bankHash(array $quiz): string
    {
        return sha1((string) json_encode($quiz['questions'], JSON_UNESCAPED_UNICODE));
    }

    /** Attempts submitted under these rules (not voided), oldest first. */
    public static function attempts(int $userId, int $lessonId): array
    {
        $s = self::db()->prepare("SELECT * FROM quiz_draws WHERE user_id = ? AND lesson_id = ? AND status = 'submitted' ORDER BY id");
        $s->execute([$userId, $lessonId]);
        return $s->fetchAll() ?: [];
    }

    /** Every draw, voided ones included, newest first — the audit view. */
    public static function history(int $userId, int $lessonId): array
    {
        $s = self::db()->prepare('SELECT * FROM quiz_draws WHERE user_id = ? AND lesson_id = ? ORDER BY id DESC');
        $s->execute([$userId, $lessonId]);
        return $s->fetchAll() ?: [];
    }

    private static function legacyPassed(int $userId, int $lessonId): bool
    {
        $s = self::db()->prepare('SELECT 1 FROM quiz_attempts WHERE user_id = ? AND lesson_id = ? AND passed = 1 AND draw_id IS NULL LIMIT 1');
        $s->execute([$userId, $lessonId]);
        return (bool) $s->fetchColumn();
    }

    /** The most graded attempts this quiz allows (0 = unlimited, practice). */
    public static function maxAttempts(array $course, array $quiz): int
    {
        if (!$quiz['graded']) return 0;
        $limit = CourseRules::settings($course)['quiz_attempts'];
        return (int) $quiz['attempts'] > 0 ? min((int) $quiz['attempts'], $limit) : $limit;
    }

    /**
     * Where the learner stands on the quiz.
     *
     *   status   ready | cooldown | exhausted | passed | pledge
     *   used / max / left   attempts (max 0 = unlimited)
     *   next_at  unix time the next attempt opens (cooldown)
     *   wait     "23 h" until then
     *   reveal   whether right and wrong may be shown
     *   last     the latest attempt: score, passed, and marks when reveal
     *   best     best score under these rules or before them
     */
    public static function state(array $user, array $course, array $lesson): ?array
    {
        $lms = new LmsRepository();
        $quiz = $lms->quiz($lesson);
        if (!$quiz) return null;
        $uid = (int) $user['id']; $lid = (int) $lesson['id'];
        $s = CourseRules::settings($course);
        $tries = self::attempts($uid, $lid);
        $used = count($tries);
        $max = self::maxAttempts($course, $quiz);
        $last = $tries ? $tries[$used - 1] : null;
        $passed = (bool) array_filter($tries, static fn($t) => (int) $t['passed'] === 1) || self::legacyPassed($uid, $lid);
        $best = $lms->quizStats($uid, $lid)['best'];
        $out = ['quiz' => $quiz, 'graded' => $quiz['graded'], 'pass' => $quiz['pass'], 'used' => $used, 'max' => $max,
                'left' => $max > 0 ? max(0, $max - $used) : null, 'next_at' => null, 'wait' => '', 'best' => $best,
                'draw_size' => $quiz['graded'] ? min($s['quiz_draw'], count($quiz['questions'])) : count($quiz['questions']),
                'wait_hours' => $s['quiz_wait_hours']];
        if (!$quiz['graded']) $status = 'ready';
        elseif ($passed) $status = 'passed';
        elseif ($max > 0 && $used >= $max) $status = 'exhausted';
        else {
            $status = 'ready';
            if ($last && !(int) $last['passed'] && $s['quiz_wait_hours'] > 0) {
                $next = self::ts((string) $last['submitted_at']) + $s['quiz_wait_hours'] * 3600;
                if ($next > time()) { $status = 'cooldown'; $out['next_at'] = $next; $out['wait'] = CourseRules::wait($next - time()); }
            }
            if ($status === 'ready' && CourseRules::needsPledge($user, $course)) $status = 'pledge';
        }
        $out['status'] = $status;
        $out['reveal'] = !$quiz['graded'] || $passed || $status === 'exhausted';
        $out['last'] = $last ? self::result($last, $quiz, $out['reveal']) : null;
        return $out;
    }

    /**
     * The open draw for the learner's next attempt, made now if there is
     * none (or the bank changed since it was made). Null unless the quiz is
     * ready to be taken. The questions come back in the shape the page draws:
     * [{type, q, options: [text, …]}] in the drawn order.
     */
    public static function open(array $user, array $course, array $lesson): ?array
    {
        $st = self::state($user, $course, $lesson);
        if (!$st || $st['status'] !== 'ready') return null;
        $quiz = $st['quiz'];
        $uid = (int) $user['id']; $lid = (int) $lesson['id'];
        $hash = self::bankHash($quiz);
        $db = self::db();
        $s = $db->prepare("SELECT * FROM quiz_draws WHERE user_id = ? AND lesson_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
        $s->execute([$uid, $lid]);
        $draw = $s->fetch() ?: null;
        if ($draw && (string) $draw['bank_hash'] !== $hash) {
            $db->prepare("UPDATE quiz_draws SET status = 'void', voided_at = ?, voided_by = 'system', void_reason = 'The question bank changed before this attempt was submitted.' WHERE id = ?")
               ->execute([self::now(), (int) $draw['id']]);
            $draw = null;
        }
        if (!$draw) {
            $picked = self::draw($quiz, (int) $st['draw_size']);
            $db->prepare('INSERT INTO quiz_draws (user_id, lesson_id, course_id, attempt_no, status, questions_json, bank_hash, pass_mark, started_at) VALUES (?,?,?,?,?,?,?,?,?)')
               ->execute([$uid, $lid, (int) $course['id'], $st['used'] + 1, 'open', json_encode($picked), $hash, (int) $quiz['pass'], self::now()]);
            $s->execute([$uid, $lid]);
            $draw = $s->fetch() ?: null;
            if (!$draw) return null;
        }
        $set = json_decode((string) $draw['questions_json'], true) ?: [];
        $qs = [];
        foreach ($set as $item) {
            $q = $quiz['questions'][(int) $item['i']] ?? null;
            if (!$q) continue;
            $qs[] = ['type' => $q['type'], 'q' => $q['q'], 'options' => array_map(static fn($o) => $q['options'][(int) $o], $item['o'])];
        }
        return ['id' => (int) $draw['id'], 'attempt' => (int) $draw['attempt_no'], 'questions' => $qs] + $st;
    }

    /**
     * Pick $n questions from the bank and shuffle each one's options:
     * [{i: bank index, o: [bank option index in the order shown]}]. A true or
     * false question keeps True before False — shuffling two words helps nobody.
     */
    public static function draw(array $quiz, int $n): array
    {
        $idx = array_keys($quiz['questions']);
        self::shuffle($idx);
        $idx = array_slice($idx, 0, max(1, min($n, count($idx))));
        $out = [];
        foreach ($idx as $i) {
            $q = $quiz['questions'][$i];
            $o = array_keys($q['options']);
            if ($q['type'] !== 'truefalse') self::shuffle($o);
            $out[] = ['i' => $i, 'o' => $o];
        }
        return $out;
    }

    private static function shuffle(array &$a): void
    {
        for ($i = count($a) - 1; $i > 0; $i--) { $j = random_int(0, $i); [$a[$i], $a[$j]] = [$a[$j], $a[$i]]; }
    }

    /**
     * Submit the open draw. $answers[k] is the option the learner picked for
     * the k-th question AS SHOWN (an index into the shown options), or a list
     * of them for a choose-all question. $drawId must be the open draw's id:
     * an answer sheet for some other set is refused.
     */
    public static function submit(array $user, array $course, array $lesson, int $drawId, array $answers): array
    {
        $st = self::state($user, $course, $lesson);
        if (!$st) return ['ok' => false, 'code' => 'no_quiz', 'error' => 'This lesson has no quiz.'];
        if ($st['status'] !== 'ready') return self::refusal($st);
        $uid = (int) $user['id']; $lid = (int) $lesson['id'];
        $db = self::db();
        $s = $db->prepare("SELECT * FROM quiz_draws WHERE id = ? AND user_id = ? AND lesson_id = ? AND status = 'open'");
        $s->execute([$drawId, $uid, $lid]);
        $draw = $s->fetch() ?: null;
        $quiz = $st['quiz'];
        if (!$draw || (string) $draw['bank_hash'] !== self::bankHash($quiz)) {
            return ['ok' => false, 'code' => 'stale', 'error' => 'This quiz changed since you opened it. Reload the page to get your questions.'];
        }
        $set = json_decode((string) $draw['questions_json'], true) ?: [];
        $total = count($set); $correct = 0; $marks = []; $given = [];
        foreach ($set as $k => $item) {
            $q = $quiz['questions'][(int) $item['i']];
            $shown = $item['o'];
            $a = $answers[$k] ?? null;
            if ($q['type'] === 'multi') {
                $g = array_values(array_unique(array_map(static fn($d) => (int) ($shown[(int) $d] ?? -1), array_filter((array) ($a ?? []), static fn($d) => is_numeric($d)))));
                $g = array_values(array_filter($g, static fn($x) => $x >= 0)); sort($g);
                $ok = $g === $q['answer'];
            } else {
                $g = ($a === null || is_array($a) || !is_numeric($a) || !isset($shown[(int) $a])) ? null : (int) $shown[(int) $a];
                $ok = $g !== null && $g === (int) $q['answer'];
            }
            if ($ok) $correct++;
            $given[] = $g;
            $marks[] = ['i' => (int) $item['i'], 'correct' => $ok];
        }
        $score = $total ? (int) round($correct / $total * 100) : 0;
        $passed = $score >= (int) $quiz['pass'];
        $now = self::now();
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $up = $db->prepare("UPDATE quiz_draws SET status = 'submitted', answers_json = ?, marks_json = ?, score = ?, passed = ?, pass_mark = ?, submitted_at = ? WHERE id = ? AND status = 'open'");
            $up->execute([json_encode($given), json_encode($marks), $score, $passed ? 1 : 0, (int) $quiz['pass'], $now, (int) $draw['id']]);
            if ($up->rowCount() !== 1) { if ($own) $db->rollBack(); return ['ok' => false, 'code' => 'stale', 'error' => 'This attempt was already submitted. Reload the page.']; }
            $db->prepare('INSERT INTO quiz_attempts (user_id, lesson_id, score, passed, draw_id) VALUES (?,?,?,?,?)')
               ->execute([$uid, $lid, $score, $passed ? 1 : 0, (int) $draw['id']]);
            if ($own) $db->commit();
        } catch (Throwable $e) { if ($own && $db->inTransaction()) $db->rollBack(); throw $e; }
        $lms = new LmsRepository();
        if ($passed || !$quiz['graded']) $lms->markComplete($uid, $lesson);
        $after = self::state($user, $course, $lesson);
        $s2 = $db->prepare('SELECT * FROM quiz_draws WHERE id = ?'); $s2->execute([(int) $draw['id']]);
        $res = self::result($s2->fetch() ?: $draw, $quiz, (bool) $after['reveal']);
        return ['ok' => true, 'score' => $score, 'passed' => $passed, 'correct' => $correct, 'total' => $total,
                'pass' => (int) $quiz['pass'], 'graded' => $quiz['graded'], 'attempts_used' => $after['used'],
                'attempts_left' => $after['left'], 'status' => $after['status'], 'wait' => $after['wait'],
                'next_at' => $after['next_at'], 'best' => $after['best'], 'reveal' => $after['reveal'],
                'marks' => $res['marks'], 'message' => self::message($after, $score)];
    }

    /** A sentence for the learner after an attempt. */
    public static function message(array $st, ?int $score = null): string
    {
        $sc = $score !== null ? 'You scored ' . $score . '%. ' : '';
        if (!$st['graded']) return $sc . 'Practice complete — the answers are shown below.';
        return match ($st['status']) {
            'passed'    => $sc . 'You passed (the pass mark is ' . $st['pass'] . '%). The answers are shown below.',
            'exhausted' => $sc . 'You have used all ' . $st['max'] . ' attempts without reaching the pass mark of ' . $st['pass'] . '%. The answers are shown below. Your course team can review this with you and reset your attempts.',
            'cooldown'  => $sc . 'The pass mark is ' . $st['pass'] . '%. ' . self::leftLine($st) . ' Available again in ' . $st['wait'] . '. Which answers were wrong stays hidden until you pass or use every attempt.',
            default     => $sc . 'The pass mark is ' . $st['pass'] . '%. ' . self::leftLine($st),
        };
    }

    private static function leftLine(array $st): string
    {
        if ($st['left'] === null) return '';
        return $st['left'] . ' attempt' . ($st['left'] === 1 ? '' : 's') . ' left.';
    }

    /** The refusal for a quiz that is not ready to take. */
    public static function refusal(array $st): array
    {
        return match ($st['status']) {
            'passed'    => ['ok' => false, 'code' => 'passed', 'error' => 'You have already passed this quiz.'],
            'exhausted' => ['ok' => false, 'code' => 'no_attempts', 'error' => 'You have used all ' . $st['max'] . ' attempts on this quiz. Your course team can review it with you and reset your attempts.'],
            'cooldown'  => ['ok' => false, 'code' => 'cooldown', 'wait' => $st['wait'], 'next_at' => $st['next_at'], 'error' => 'Your next attempt opens in ' . $st['wait'] . '. A day between attempts gives you time to go back over the lessons.'],
            'pledge'    => ['ok' => false, 'code' => 'pledge', 'error' => 'Make the integrity pledge before your first graded work in this course.'],
            default     => ['ok' => false, 'code' => 'closed', 'error' => 'This quiz is not open.'],
        };
    }

    /**
     * An attempt for the learner: score, passed and — only when $reveal —
     * per question what was asked, what they chose, whether it was right, the
     * right answer and the explanation.
     */
    public static function result(array $draw, array $quiz, bool $reveal): array
    {
        $out = ['score' => $draw['score'] !== null ? (int) $draw['score'] : null, 'passed' => (int) $draw['passed'] === 1,
                'submitted_at' => (string) $draw['submitted_at'], 'marks' => null];
        if (!$reveal) return $out;
        $set = json_decode((string) $draw['questions_json'], true) ?: [];
        $given = json_decode((string) ($draw['answers_json'] ?? ''), true) ?: [];
        $marks = json_decode((string) ($draw['marks_json'] ?? ''), true) ?: [];
        $out['marks'] = [];
        foreach ($set as $k => $item) {
            $q = $quiz['questions'][(int) $item['i']] ?? null;
            if (!$q) continue;
            $txt = static fn($i) => $i === null ? null : ($q['options'][(int) $i] ?? null);
            $g = $given[$k] ?? null;
            /* The right answer as positions in the options AS SHOWN, so the page can mark them. */
            $pos = array_flip(array_map('intval', (array) $item['o']));
            $key = array_values(array_map(static fn($a) => $pos[(int) $a] ?? -1, (array) $q['answer']));
            $out['marks'][] = [
                'q' => $q['q'], 'correct' => (bool) ($marks[$k]['correct'] ?? false), 'key' => $key,
                'chose' => is_array($g) ? array_map($txt, $g) : $txt($g),
                'answer' => is_array($q['answer']) ? array_map($txt, $q['answer']) : $txt($q['answer']),
                'explain' => $q['explain'],
            ];
        }
        return $out;
    }

    /**
     * Staff: give a learner their attempts back by voiding the ones they used.
     * Nothing is deleted — each voided attempt keeps what was asked and given,
     * with who voided it, when and why. A pass is not taken away.
     */
    public static function resetAttempts(int $userId, int $lessonId, string $reason, string $actor): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < CourseRules::REASON_MIN) return ['ok' => false, 'code' => 'reason', 'error' => 'Write a reason of at least ' . CourseRules::REASON_MIN . ' characters.'];
        $st = self::db()->prepare("UPDATE quiz_draws SET status = 'void', voided_at = ?, voided_by = ?, void_reason = ? WHERE user_id = ? AND lesson_id = ? AND status IN ('submitted', 'open') AND passed = 0");
        $st->execute([self::now(), mb_substr($actor, 0, 191), mb_substr($reason, 0, 1000), $userId, $lessonId]);
        return ['ok' => true, 'voided' => $st->rowCount()];
    }

    /** Graded quizzes on a course with this learner's attempts, for the staff record. */
    public static function summary(int $userId, array $course): array
    {
        $lms = new LmsRepository();
        $out = [];
        foreach ($lms->orderedLessons((int) $course['id']) as $l) {
            $full = $lms->lessonById((int) $l['id']);
            if (!$full || !($q = $lms->quiz($full)) || !$q['graded']) continue;
            $tries = self::attempts($userId, (int) $l['id']);
            $voided = count(array_filter(self::history($userId, (int) $l['id']), static fn($d) => $d['status'] === 'void' && $d['submitted_at'] !== ''));
            $out[] = ['lesson_id' => (int) $l['id'], 'title' => (string) $l['title'], 'used' => count($tries),
                      'max' => self::maxAttempts($course, $q), 'passed' => (bool) array_filter($tries, static fn($t) => (int) $t['passed'] === 1),
                      'scores' => array_map(static fn($t) => (int) $t['score'], $tries), 'voided' => $voided,
                      'bank' => count($q['questions'])];
        }
        return $out;
    }
}
