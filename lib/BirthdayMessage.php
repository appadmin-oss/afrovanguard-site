<?php
/**
 * lib/BirthdayMessage.php — what the site says to a member on their birthday, and the
 * wishes it suggests to the people celebrating them (ADR 0093, addendum).
 *
 * The owner wanted the birthday message to have "intelligence and context": it should
 * be about this member's year, not a line everyone gets.
 *
 *   facts()       the member's own year: time with Afrovanguard, their project and track,
 *                 tasks finished, goal steps done, goals reached, centre check-ins, the
 *                 next step of an open goal, their engagement level, and one trait the
 *                 site works out from the birthday (never the sign).
 *   compose()     pure, rule-based: a short line for the card (nothing private: no goal,
 *                 no counts of tasks) and a longer, private message for Today that looks
 *                 back on their year and ahead to the next.
 *   forMember()   AI when it is switched on (EngageAi), checked line by line, else the
 *                 rules; kept for the year so the card and the page agree all day.
 *   suggestions() wishes a celebrating member can tap, from what the two share: a
 *                 circle, a mentorship, a project, tasks done together, a centre.
 *
 * Tone follows ADR 0088: never "overdue", "missed" or "behind", never counts what was
 * not done, and a quiet year is met with welcome, not numbers. Never the age, never
 * the sign. Goal and step titles are never sent to the AI (EngagePersonal's rule).
 */
declare(strict_types=1);

final class BirthdayMessage
{
    public const CARD_MAX = 130;
    public const TODAY_MAX = 420;
    /** Never in a birthday message: ADR 0088's words, the age, and the sign. */
    public const NEVER = ['overdue', 'missed', 'late', 'behind', 'failed', 'yet to', 'still have not', "haven't", 'years old', 'turning', 'you turn', 'age', 'zodiac', 'star sign', 'horoscope'];

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS birthday_messages (
            user_id INTEGER NOT NULL DEFAULT 0,
            year INTEGER NOT NULL DEFAULT 0,
            card VARCHAR(300) NOT NULL DEFAULT '',
            body VARCHAR(1000) NOT NULL DEFAULT '',
            source VARCHAR(8) NOT NULL DEFAULT 'rules',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            PRIMARY KEY (user_id, year)
        )");
    }

    /** What is true about the member's year, ending on $day. */
    public static function facts(int $uid, ?string $day = null): array
    {
        $day = $day ?? (class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d'));
        $since = (new DateTimeImmutable($day))->modify('-1 year')->format('Y-m-d');
        $f = ['first' => '', 'centre' => '', 'months' => 0, 'project' => '', 'track' => '', 'trait' => '', 'level' => 'active',
              'tasks_done' => 0, 'steps_done' => 0, 'goals_reached' => 0, 'goal_reached' => '', 'checkins' => 0, 'next_step' => '', 'day' => $day];
        if ($uid <= 0) return $f;
        if (class_exists('EngagePersonal')) {
            try {
                $c = EngagePersonal::context($uid);
                foreach (['first', 'centre', 'months', 'project', 'track', 'trait'] as $k) $f[$k] = $c[$k];
                $f['level'] = (string) $c['engagement'];
                $f['next_step'] = (string) $c['step'];
            } catch (Throwable $e) {}
        }
        $db = Database::pdo();
        $count = static function (string $sql, array $args) use ($db): int {
            try { $st = $db->prepare($sql); $st->execute($args); return (int) $st->fetchColumn(); } catch (Throwable $e) { return 0; }
        };
        $f['tasks_done'] = $count("SELECT COUNT(*) FROM collab_tasks WHERE assignee_id = ? AND done = 1 AND done_at >= ?", [$uid, $since]);
        $f['steps_done'] = $count("SELECT COUNT(*) FROM aspiration_steps WHERE user_id = ? AND done_at <> '' AND done_at >= ?", [$uid, $since]);
        $f['checkins'] = $count("SELECT COUNT(*) FROM gate_attendance WHERE member_id = ? AND day >= ? AND status IN ('present','late')", [$uid, $since]);
        try {
            $st = $db->prepare("SELECT text FROM aspirations WHERE user_id = ? AND status = 'achieved' AND updated_at >= ? ORDER BY updated_at DESC");
            $st->execute([$uid, $since]);
            $done = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $f['goals_reached'] = count($done);
            $f['goal_reached'] = (string) ($done[0] ?? '');
        } catch (Throwable $e) {}
        return $f;
    }

    /**
     * The rule-based message: ['card' => short public line, 'today' => private message].
     * Pure: the test walks every branch without a database.
     */
    public static function compose(array $f): array
    {
        $first = (string) ($f['first'] ?? '');
        $months = (int) ($f['months'] ?? 0);
        $quiet = in_array((string) ($f['level'] ?? ''), ['dormant', 'sunset', 'at_risk'], true);
        $trait = (string) ($f['trait'] ?? '');
        $q = static fn(string $s): string => '“' . self::short($s) . '”';

        /* The card: who they are to us, then the year ahead. Nothing private. */
        if ($months >= 12) { $y = intdiv($months, 12); $back = ($y === 1 ? 'A year' : $y . ' years') . ' with Afrovanguard, and we are better for every day of ' . ($y === 1 ? 'it.' : 'them.'); }
        elseif (($f['project'] ?? '') !== '') $back = 'The ' . $f['project'] . ' team is better because you are in it.';
        elseif (($f['track'] ?? '') !== '') $back = 'Every day you give the ' . $f['track'] . ' track counts.';
        elseif ($months >= 1) $back = 'Your first birthday with the Afrovanguard family. We are glad you found us.';
        elseif (($f['centre'] ?? '') !== '') $back = $f['centre'] . ' is brighter with you in it.';
        else $back = 'The whole Afrovanguard family is celebrating you today.';
        $ahead = $trait !== '' ? 'May this year bring out even more of ' . $trait . '.' : 'Here is to another year as a force for good.';
        $card = $back . ' ' . $ahead;
        if (mb_strlen($card) > self::CARD_MAX) $card = $back;

        /* Today: their year, in their own things, then the next one. A quiet year gets no numbers. */
        $looks = [];
        if (!$quiet) {
            if ((int) ($f['goals_reached'] ?? 0) > 0 && ($f['goal_reached'] ?? '') !== '') $looks[] = 'This year you reached ' . $q((string) $f['goal_reached']) . (((int) $f['goals_reached']) > 1 ? ' and ' . ((int) $f['goals_reached'] - 1) . ' more goal' . ((int) $f['goals_reached'] > 2 ? 's' : '') : '') . '.';
            if ((int) ($f['tasks_done'] ?? 0) >= 3) $looks[] = 'You finished ' . (int) $f['tasks_done'] . ' tasks for the team' . ((int) ($f['checkins'] ?? 0) >= 5 ? ' and checked in at ' . (($f['centre'] ?? '') !== '' ? $f['centre'] : 'the centre') . ' ' . (int) $f['checkins'] . ' times' : '') . ' this year.';
            elseif ((int) ($f['checkins'] ?? 0) >= 5) $looks[] = 'You checked in at ' . (($f['centre'] ?? '') !== '' ? $f['centre'] : 'the centre') . ' ' . (int) $f['checkins'] . ' times this year.';
            if ((int) ($f['steps_done'] ?? 0) >= 3 && count($looks) < 2) $looks[] = 'You took ' . (int) $f['steps_done'] . ' steps toward your goals.';
            if (!$looks && ($f['project'] ?? '') !== '') $looks[] = 'The ' . $f['project'] . ' team is better because you are in it.';
        }
        /* The page's heading already says happy birthday with their name, so the message does not. */
        if ($quiet) $open = 'However this year has gone, we are glad you are part of us.';
        elseif ($looks) $open = implode(' ', array_slice($looks, 0, 2)) . ' Thank you' . ($first !== '' ? ', ' . $first : '') . '.';
        else $open = $months >= 12 ? $back : 'We are glad you are here' . ($first !== '' ? ', ' . $first : '') . '.';
        if (($f['next_step'] ?? '') !== '' && !$quiet) $next = 'For the year ahead, your next step toward your goal is ' . $q((string) $f['next_step']) . '.';
        elseif ($trait !== '') $next = 'May this year bring out even more of ' . $trait . '.';
        else $next = 'This new year is yours to lead, as the force for good you already are.';
        $today = $open . ' ' . $next;
        return ['card' => $card, 'today' => self::fit($today, self::TODAY_MAX)];
    }

    /**
     * A line from the Afrovanguard Creed (lib/anthem_content.php) for their new year (ADR 0115):
     * the same one all year for the same person, and only the lines that read as a blessing.
     */
    public const CREED_FOR_BIRTHDAYS = [0, 1, 2, 3, 4, 5];

    public static function creedLine(int $uid, string $year): string
    {
        static $creed = null;
        if ($creed === null) {
            try { $c = require AV_ROOT . '/lib/anthem_content.php'; $creed = is_array($c['creed'] ?? null) ? array_values($c['creed']) : []; }
            catch (Throwable $e) { $creed = []; }
        }
        $pick = array_values(array_filter(self::CREED_FOR_BIRTHDAYS, static fn($i) => isset($creed[$i])));
        if (!$pick) return 'I am a force for good and a model of our values.';
        return (string) $creed[$pick[crc32($uid . ':' . $year) % count($pick)]];
    }

    /**
     * The message for the member's birthday this year: AI when on and it passes every
     * check, else the rules. Kept for the year (birthday_messages), so the card and Today agree.
     */
    public static function forMember(int $uid, ?string $day = null): array
    {
        $day = $day ?? (class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d'));
        $year = substr($day, 0, 4);
        self::ensure();
        $db = Database::pdo();
        try {
            $st = $db->prepare('SELECT card, body, source FROM birthday_messages WHERE user_id = ? AND year = ?');
            $st->execute([$uid, (int) $year]);
            if ($r = $st->fetch(PDO::FETCH_ASSOC)) return ['card' => (string) $r['card'], 'today' => (string) $r['body'], 'source' => (string) $r['source'], 'year' => $year];
        } catch (Throwable $e) {}
        $f = self::facts($uid, $day);
        $out = self::compose($f) + ['source' => 'rules'];
        $ai = class_exists('EngageAi') ? EngageAi::birthday(self::factsForAi($f)) : [];
        foreach (['card' => self::CARD_MAX, 'today' => self::TODAY_MAX] as $k => $max) {
            $t = trim((string) ($ai[$k] ?? ''), " \n\"“”");
            if ($k === 'today') $t = trim((string) preg_replace('/^happy birthday\b[^.!]*[.!]\s*/iu', '', $t));   // the heading says it
            if ($t !== '' && self::safe($t, $max, $f)) { $out[$k] = $t; $out['source'] = 'ai'; }
        }
        $out['year'] = $year;
        try {
            $db->prepare('DELETE FROM birthday_messages WHERE user_id = ? AND year = ?')->execute([$uid, (int) $year]);
            $db->prepare('INSERT INTO birthday_messages (user_id, year, card, body, source, created_at) VALUES (?,?,?,?,?,?)')
                ->execute([$uid, (int) $year, $out['card'], $out['today'], $out['source'], gmdate('Y-m-d H:i:s')]);
        } catch (Throwable $e) {}
        return $out;
    }

    /** The facts the AI may use. Counts and names only: never a goal or step title, never the sign. */
    public static function factsForAi(array $f): string
    {
        $l = [];
        if ($f['first'] !== '') $l[] = 'First name: ' . $f['first'];
        if ($f['centre'] !== '') $l[] = 'Centre: ' . $f['centre'];
        if ($f['months'] > 0) $l[] = 'Months with Afrovanguard: ' . $f['months'];
        if ($f['project'] !== '') $l[] = 'Volunteers on: ' . $f['project'];
        if ($f['track'] !== '') $l[] = 'NextGen Vanguard track: ' . $f['track'];
        $quiet = in_array($f['level'], ['dormant', 'sunset', 'at_risk'], true);
        if ($quiet) $l[] = 'This year: quieter than before. Do not mention any numbers or activity; welcome them warmly.';
        else {
            if ($f['tasks_done'] > 0) $l[] = 'Team tasks finished in the past year: ' . $f['tasks_done'];
            if ($f['steps_done'] > 0) $l[] = 'Goal steps done in the past year: ' . $f['steps_done'];
            if ($f['goals_reached'] > 0) $l[] = 'Personal goals reached in the past year: ' . $f['goals_reached'] . ' (do not guess what they were)';
            if ($f['checkins'] > 0) $l[] = 'Centre check-ins in the past year: ' . $f['checkins'];
            if ($f['next_step'] !== '') $l[] = 'Has an open personal goal with a next step (do not guess what it is)';
        }
        if ($f['trait'] !== '') $l[] = 'A strength to name: ' . $f['trait'];
        return implode("\n", $l);
    }

    /** A line is shown only if it passes the house checks, names nothing new and keeps every rule above. */
    public static function safe(string $t, int $max, array $f): bool
    {
        if (class_exists('EngageAi') && !EngageAi::clean($t, $max)) return false;
        if (mb_strlen($t) > $max) return false;
        $low = ' ' . mb_strtolower($t) . ' ';
        foreach (self::NEVER as $w) if (preg_match('/\b' . preg_quote($w, '/') . '\b/u', $low)) return false;
        if (class_exists('Alignment')) foreach (Alignment::SIGNS as $k => $name) if (preg_match('/\b' . $k . '\b/u', $low)) return false;
        preg_match_all('/\d+/', $t, $nums);
        $known = self::factsForAi($f);
        foreach ($nums[0] as $n) if (!preg_match('/\b' . $n . '\b/', $known)) return false;   // no invented numbers
        if (in_array($f['level'] ?? '', ['dormant', 'sunset', 'at_risk'], true) && $nums[0]) return false;
        return true;
    }

    /**
     * Wishes $from might send $to, from what they share. Each fits a wish (WISH_MAX).
     * @return list<string>
     */
    public static function suggestions(int $from, int $to, string $toFirst): array
    {
        if ($from <= 0 || $to <= 0 || $from === $to) return [];
        $db = Database::pdo();
        $name = $toFirst !== '' ? $toFirst : 'friend';
        $one = static function (string $sql, array $args) use ($db): string {
            try { $st = $db->prepare($sql); $st->execute($args); return (string) ($st->fetchColumn() ?: ''); } catch (Throwable $e) { return ''; }
        };
        $out = [];
        $circle = $one("SELECT c.name FROM circles c JOIN circle_members a ON a.circle_id = c.id AND a.user_id = ? AND a.status = 'active'
            JOIN circle_members b ON b.circle_id = c.id AND b.user_id = ? AND b.status = 'active' LIMIT 1", [$from, $to]);
        if ($circle === '') $circle = $one("SELECT c.name FROM circles c JOIN circle_members m ON m.circle_id = c.id AND m.status = 'active'
            WHERE (c.lead_id = ? AND m.user_id = ?) OR (c.lead_id = ? AND m.user_id = ?) LIMIT 1", [$from, $to, $to, $from]);
        if ($circle !== '') $out[] = 'Happy birthday, ' . $name . '! ' . $circle . ' is better with you in it.';
        if ($one("SELECT 1 FROM mentorships WHERE status = 'active' AND mentor_id = ? AND mentee_id = ?", [$from, $to]) !== '') $out[] = 'Happy birthday, ' . $name . '! It is a joy to watch you grow. Here is to your best year yet.';
        elseif ($one("SELECT 1 FROM mentorships WHERE status = 'active' AND mentor_id = ? AND mentee_id = ?", [$to, $from]) !== '') $out[] = 'Happy birthday, ' . $name . '! Thank you for all you have taught me.';
        $project = $one("SELECT p.name FROM vol_assignments a JOIN vol_assignments b ON b.project_id = a.project_id JOIN vol_projects p ON p.id = a.project_id
            WHERE a.user_id = ? AND b.user_id = ? AND a.status = 'active' AND b.status = 'active' LIMIT 1", [$from, $to]);
        if ($project !== '') $out[] = 'Happy birthday, ' . $name . '! Working with you on ' . $project . ' is a gift.';
        $shared = (int) $one("SELECT COUNT(*) FROM collab_tasks WHERE done = 1 AND ((creator_id = ? AND assignee_id = ?) OR (creator_id = ? AND assignee_id = ?))", [$from, $to, $to, $from]);
        if ($shared >= 2 && $project === '') $out[] = 'Happy birthday, ' . $name . '! Thank you for everything we got done together this year.';
        $centre = $one("SELECT a.centre FROM member_profiles a JOIN member_profiles b ON b.centre = a.centre WHERE a.user_id = ? AND b.user_id = ? AND a.centre <> ''", [$from, $to]);
        if ($centre !== '' && count($out) < 2) $out[] = 'Happy birthday, ' . $name . '! All of us at ' . $centre . ' are celebrating you.';
        $out[] = 'Happy birthday, ' . $name . '! Wishing you a year of joy and good things.';
        $max = class_exists('BirthdayGifts') ? BirthdayGifts::WISH_MAX : 280;
        return array_values(array_slice(array_unique(array_filter($out, static fn($s) => mb_strlen($s) <= $max)), 0, 3));
    }

    private static function short(string $s, int $max = 70): string
    {
        $s = trim((string) preg_replace('/\s+/', ' ', $s));
        if (mb_strlen($s) <= $max) return $s;
        $cut = mb_substr($s, 0, $max); $sp = mb_strrpos($cut, ' ');
        return rtrim($sp > 30 ? mb_substr($cut, 0, $sp) : $cut, ' ,.;:') . '…';
    }

    private static function fit(string $s, int $max): string
    {
        if (mb_strlen($s) <= $max) return $s;
        $cut = mb_substr($s, 0, $max); $p = mb_strrpos($cut, '.');
        return $p !== false ? mb_substr($cut, 0, $p + 1) : $cut;
    }
}
