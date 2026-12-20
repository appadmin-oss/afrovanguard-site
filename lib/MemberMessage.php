<?php
/**
 * lib/MemberMessage.php — the one line on Today that is about this member's day (ADR 0092).
 *
 * The greeting says hello and the motto is everyone's. This line says what to do
 * next, and how it says it follows the member's status (EngageLevels):
 *
 *   new        welcome, and one first thing (write a goal, or its first step)
 *   champion   thanks for the steady work, then the next real thing
 *   active     the most concrete next thing: today's task, the next goal step
 *   at_risk    one small thing is enough this week
 *   dormant    welcome back, no catching up asked; pick up where you left off
 *   sunset     same as dormant, and lighter still
 *
 * What it reads, all the member's own: their goals and goal steps (Aspirations,
 * GoalCoach), their tasks (Collab, passed in by the page that already has them),
 * their days on the site (MemberVisits) and centre check-ins this month.
 *
 * The tone follows ADR 0088: it never says "overdue", "missed", "late" or "behind",
 * never counts what was not done, and offers one thing, not a list. pick() is pure,
 * so the test walks every branch without a database.
 */
declare(strict_types=1);

final class MemberMessage
{
    /** Words this line must never use (tests/membermessage.test.php checks every branch). */
    public const NEVER = ['overdue', 'missed', 'late', 'behind', 'failed', 'yet to', 'still have not', "haven't"];

    /**
     * What is true about the member today. $tasks are Collab::myTasks rows when the
     * page already holds them; null reads them here.
     */
    public static function facts(int $uid, ?array $tasks = null, bool $canGrow = true): array
    {
        $today = class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d');
        $f = ['level' => 'active', 'today' => $today, 'grow' => $canGrow,
              'goals' => 0, 'goal' => '', 'step' => '', 'step_due' => '', 'step_waiting' => 0,
              'task' => '', 'tasks_today' => 0, 'tasks_waiting' => 0, 'tasks_open' => 0,
              'days_30' => 0, 'last_seen' => '', 'checkins' => 0];
        if ($uid <= 0) return $f;
        if (class_exists('EngageLevels')) { try { $f['level'] = EngageLevels::levelOf($uid); } catch (Throwable $e) {} }
        try {
            if (class_exists('Aspirations')) {
                $open = array_values(array_filter(Aspirations::mine($uid, (int) substr($today, 0, 4)), static fn($a) => $a['status'] === 'open'));
                $f['goals'] = count($open);
                if ($open) $f['goal'] = (string) $open[0]['text'];
            }
            if ($f['goals'] > 0 && class_exists('GoalCoach')) {
                GoalCoach::ensure();
                $st = Database::pdo()->prepare("SELECT s.title, s.due_on FROM aspiration_steps s JOIN aspirations a ON a.id = s.aspiration_id
                    WHERE s.user_id = ? AND s.done_at = '' AND a.status = 'open' ORDER BY s.due_on = '', s.due_on, s.seq, s.id");
                $st->execute([$uid]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
                if ($rows) { $f['step'] = (string) $rows[0]['title']; $f['step_due'] = (string) $rows[0]['due_on']; }
                foreach ($rows as $r) if ($r['due_on'] !== '' && $r['due_on'] < $today) $f['step_waiting']++;
            }
        } catch (Throwable $e) {}
        if ($tasks === null && class_exists('Collab')) { try { $tasks = Collab::myTasks($uid); } catch (Throwable $e) { $tasks = []; } }
        foreach ($tasks ?? [] as $t) {
            if (!empty($t['done'])) continue;
            $f['tasks_open']++;
            $due = (string) ($t['due'] ?? '');
            if ($due === $today) $f['tasks_today']++;
            elseif ($due !== '' && $due < $today) $f['tasks_waiting']++;
        }
        /* The task to name: today's first, then the one waiting longest, then the next dated. */
        $open = array_values(array_filter($tasks ?? [], static fn($t) => empty($t['done']) && (string) ($t['title'] ?? '') !== ''));
        usort($open, static function ($a, $b) use ($today) {
            $ka = [(string) ($a['due'] ?? '') === $today ? 0 : 1, (string) ($a['due'] ?? '') === '' ? 1 : 0, (string) ($a['due'] ?? '')];
            $kb = [(string) ($b['due'] ?? '') === $today ? 0 : 1, (string) ($b['due'] ?? '') === '' ? 1 : 0, (string) ($b['due'] ?? '')];
            return $ka <=> $kb;
        });
        if ($open) $f['task'] = (string) $open[0]['title'];
        if (class_exists('MemberVisits')) {
            try { $v = MemberVisits::summary($uid); $f['days_30'] = (int) $v['days_30']; $f['last_seen'] = (string) $v['last_seen']; } catch (Throwable $e) {}
        }
        try {
            $st = Database::pdo()->prepare("SELECT COUNT(*) FROM gate_attendance WHERE member_id = ? AND day >= ? AND status IN ('present','late')");
            $st->execute([$uid, substr($today, 0, 8) . '01']);
            $f['checkins'] = (int) $st->fetchColumn();
        } catch (Throwable $e) {}
        return $f;
    }

    /**
     * The line: ['kind', 'text', 'cta', 'goto']. kind names the branch (the test and the
     * page's data-kind use it); cta and goto are '' when there is nothing to open.
     */
    public static function pick(array $f): array
    {
        $level = (string) ($f['level'] ?? 'active');
        $q = static fn(string $s): string => '“' . self::short($s) . '”';
        $grow = !empty($f['grow']);
        $task = (string) ($f['task'] ?? '');
        $step = (string) ($f['step'] ?? '');
        $today = (string) ($f['today'] ?? '');
        $out = static fn(string $kind, string $text, string $cta = '', string $goto = ''): array => compact('kind', 'text', 'cta', 'goto');

        /* Welcome back: no count of the days away, no list. */
        if ($level === 'dormant' || $level === 'sunset') {
            if ($task !== '') return $out('back-task', 'Welcome back. Pick up where you left off: ' . $q($task) . '. A small piece is enough.', 'Open my tasks', 'tasks');
            if ($step !== '' && $grow) return $out('back-step', 'Welcome back. Your goal is still here, and the next step is ' . $q($step) . '.', 'Open my goal', 'growth');
            return $out('back', 'Welcome back. Start small: read today’s affirmation and choose one thing to do.');
        }
        /* New: one first thing. */
        if ($level === 'new') {
            if ((int) ($f['goals'] ?? 0) === 0 && $grow) return $out('new-goal', 'Welcome. Write one thing you want this year, and we will turn it into small steps with you.', 'Write my goal', 'growth');
            if ($step !== '' && $grow) return $out('new-step', 'A good first step toward your goal: ' . $q($step) . '.', 'Open my goal', 'growth');
            if ($task !== '') return $out('new-task', 'Your first task is ' . $q($task) . '. Your team is glad you are here.', 'Open my tasks', 'tasks');
            return $out('new', 'Welcome. Look around, say hello in the community, and come back tomorrow.', 'Open the community', 'community');
        }
        /* At risk: one small thing is enough. */
        if ($level === 'at_risk') {
            if ($task !== '') return $out('light-task', 'One small thing is enough this week: ' . $q($task) . '.', 'Open my tasks', 'tasks');
            if ($step !== '' && $grow) return $out('light-step', 'One small step is enough this week: ' . $q($step) . '.', 'Open my goal', 'growth');
            return $out('light', 'One small thing is enough this week. Today’s affirmation is a good start.');
        }
        /* Active and champion: the most concrete next thing. */
        $thanks = '';
        if ($level === 'champion') {
            $d = (int) ($f['days_30'] ?? 0); $c = (int) ($f['checkins'] ?? 0);
            $thanks = $c >= 3 ? $c . ' check-ins this month. Thank you for showing up. '
                    : ($d >= 8 ? 'You were here ' . $d . ' days this month. Thank you for showing up. ' : 'Thank you for the steady work. ');
        }
        if ((int) ($f['tasks_today'] ?? 0) > 0 && $task !== '') {
            $n = (int) $f['tasks_today'];
            return $out('today-task', $thanks . ($n > 1 ? $n . ' tasks are due today. Start with ' : 'Due today: ') . $q($task) . '.', 'Open my tasks', 'tasks');
        }
        if ((int) ($f['tasks_waiting'] ?? 0) > 0 && $task !== '') return $out('task-waiting', $thanks . $q($task) . ' is waiting for you. A small piece today moves it on.', 'Open my tasks', 'tasks');
        if ($step !== '' && $grow) {
            $when = (string) ($f['step_due'] ?? '');
            $tail = $when === $today ? ' It is for today.' : ((int) ($f['step_waiting'] ?? 0) > 0 ? ' Pick a new day for it if this week is full.' : '');
            return $out('goal-step', $thanks . 'Next step toward your goal: ' . $q($step) . '.' . $tail, 'Open my goal', 'growth');
        }
        if ($task !== '') return $out('task-next', $thanks . 'Next on your list: ' . $q($task) . '.', 'Open my tasks', 'tasks');
        if ((int) ($f['goals'] ?? 0) === 0 && $grow) return $out('goal-none', $thanks . 'What do you want this year? Write one goal and we will help you plan it.', 'Write my goal', 'growth');
        if ($thanks !== '') return $out('thanks', trim($thanks));
        return $out('clear', 'Your list is clear today. A good day to help someone in your circle.', 'Open my circle', 'mentorship');
    }

    /** Long titles are cut at a word, so the line stays one line on a phone. */
    private static function short(string $s, int $max = 70): string
    {
        $s = trim((string) preg_replace('/\s+/', ' ', $s));
        if (mb_strlen($s) <= $max) return $s;
        $cut = mb_substr($s, 0, $max);
        $sp = mb_strrpos($cut, ' ');
        return rtrim($sp > 30 ? mb_substr($cut, 0, $sp) : $cut, ' ,.;:') . '…';
    }
}
