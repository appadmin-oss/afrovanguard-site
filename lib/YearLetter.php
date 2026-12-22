<?php
/**
 * lib/YearLetter.php — the year-end letter to each member (ADR 0097).
 *
 * The owner, 2026-12-22, sent a holiday note from another product as a
 * reference ("build something like this … do NOT copy the style"), then asked
 * for it "smarter and better", with "a content for everyone". So the letter is
 * written from this member's own record for the year, and never from a figure
 * we did not count:
 *
 *   - what they did: tasks, meetings on time, gate check-ins, lessons, goal
 *     steps and goals reached, circle sessions led, mentees, Quest points,
 *     days on the site; zeros are left out;
 *   - their busiest month (days on the site), and one word for their year
 *     (Builder, Learner, Guide, Present, Quester) from where most of it went;
 *   - "together": what all members did, so a member with nothing counted
 *     still reads something true about the year they belong to;
 *   - one next step for the new year: their own written goal step if there is
 *     one, else a step that fits their word, else an open invitation.
 *
 * The private parts (a goal's words, the next step) stay in the letter. The
 * share card (lib/YearWrapped.php) and the WhatsApp line ({year}, via
 * EngagePersonal::render) use numbers and the word only.
 *
 *   - Season: 15 December to 6 January. In January it is about the year that
 *     just ended.
 *   - It opens by itself once per season on Today; seen is kept in Prefs.
 *   - It gives no money or dues credit: that would move money (Approvals).
 */
declare(strict_types=1);

final class YearLetter
{
    /** Season bounds, month-day, inclusive. */
    public const FROM = '12-15';
    public const UNTIL = '01-06';
    public const SIGNED = 'The Afrovanguard team';

    /** The one word, what earns it, and the step it suggests for the new year. */
    public const WORDS = [
        'Builder' => 'Take one task with someone you have not worked with yet.',
        'Learner' => 'Finish one course in the Academy before the end of March.',
        'Guide'   => 'Bring one new person into your circle in the first quarter.',
        'Present' => 'Keep showing up, and bring one friend to a meeting in January.',
        'Quester' => 'Set yourself a Quest target for the first quarter, and tell your circle.',
    ];

    /** WhatsApp and SMS starters for the Studio's broadcast form. Saved as drafts; a second person approves. */
    public const TEMPLATES = [
        'yearend' => [
            'label' => 'Year-end thank-you (every member)',
            'title' => 'Your year with Afrovanguard, {first}',
            'body'  => "Dear {first},\n\nThank you for being part of Afrovanguard this year. {year}\n\nWe wrote you a letter about your year, with a card you can share. It is waiting on Today in your portal.\n\nRest well. We cannot wait to build with you next year.",
            'sms'   => 'Dear {first}, thank you for this year with Afrovanguard. {year} Your letter and your year card are waiting: {portal}',
            'url'   => '{portal}',
            'cta'   => 'Read my letter',
        ],
        'comeback' => [
            'label' => 'Year-end welcome back (quiet members)',
            'title' => 'There is a seat for you next year, {first}',
            'body'  => "Dear {first},\n\nWe have missed you this year, and the work is better when you are in it. Members finished hundreds of tasks, held meetings in every centre and welcomed new faces.\n\nYour letter is waiting in your portal, with one small first step for the new year. Open it when you are ready.",
            'sms'   => 'Dear {first}, there is a seat for you at Afrovanguard next year. Your letter, with one small first step, is waiting: {portal}',
            'url'   => '{portal}',
            'cta'   => 'Open my letter',
        ],
        'wrapped' => [
            'label' => 'Share your year card (Status nudge)',
            'title' => 'Your year with Afrovanguard, on one card',
            'body'  => "Hi {first},\n\nYour year with Afrovanguard is ready as a card: your numbers and your word for the year. {year}\n\nPut it on your WhatsApp Status and tell your people what you built this year.",
            'sms'   => 'Hi {first}, your year with Afrovanguard is ready as a card. {year} Share it on your Status: {portal}',
            'url'   => '{portal}',
            'cta'   => 'Get my card',
        ],
    ];

    /** The year the letter is about on $today (Y-m-d), or null outside the season. */
    public static function yearFor(string $today): ?int
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $today, $m)) return null;
        $md = $m[2] . '-' . $m[3];
        if ($md >= self::FROM) return (int) $m[1];
        if ($md <= self::UNTIL) return (int) $m[1] - 1;
        return null;
    }

    private static function prefKey(int $year): string { return 'year_letter_' . $year; }

    public static function seen(int $uid, int $year): bool
    {
        return class_exists('Prefs') && Prefs::get($uid, self::prefKey($year), '') !== '';
    }

    /** Mark this season's letter read. Only the current season's year is accepted. */
    public static function markSeen(int $uid, string $today): bool
    {
        $year = self::yearFor($today);
        if ($uid <= 0 || $year === null || !class_exists('Prefs')) return false;
        return Prefs::set($uid, self::prefKey($year), gmdate('Y-m-d H:i:s'));
    }

    /**
     * What this member did in $year, counted the way the rest of the site counts it.
     * Every count is its own try: a missing table is a zero, never an error.
     */
    public static function facts(int $uid, int $year): array
    {
        $out = ['tasks' => 0, 'meetings' => 0, 'points' => 0, 'sessions' => 0, 'joined' => '', 'lessons' => 0, 'steps' => 0,
                'goals' => 0, 'goal' => '', 'checkins' => 0, 'days' => 0, 'best_month' => '', 'best_days' => 0, 'mentees' => 0, 'next_step' => ''];
        if ($uid <= 0) return $out;
        $db = Database::pdo();
        $from = sprintf('%04d-01-01', $year); $to = sprintf('%04d-01-01', $year + 1);
        $one = static function (string $sql, array $args) use ($db): string {
            try { $st = $db->prepare($sql); $st->execute($args); return (string) ($st->fetchColumn() ?: ''); } catch (Throwable $e) { return ''; }
        };
        $n = static fn (string $sql, array $args): int => (int) $one($sql, $args);
        /* Tasks finished (PersonRecord::tasksDone's rule, within the year). */
        $out['tasks'] = $n('SELECT COUNT(*) FROM collab_tasks WHERE done = 1 AND (assignee_id = ? OR (assignee_id = 0 AND creator_id = ?)) AND done_at >= ? AND done_at < ?', [$uid, $uid, $from, $to]);
        /* Meetings they joined on time and that counted (PersonRecord::meetingsAttended). */
        $out['meetings'] = $n('SELECT COUNT(DISTINCT a.diary_id) FROM meeting_diary_attendance a JOIN meeting_diaries d ON d.id = a.diary_id WHERE a.member_id = ? AND a.on_time = 1 AND a.counted = 1 AND d.held_on >= ? AND d.held_on < ?', [$uid, $from, $to]);
        /* Quest points earned (gains only: a fine is not "earned"). */
        $out['points'] = $n('SELECT COALESCE(SUM(points), 0) FROM quest_points WHERE member_id = ? AND points > 0 AND day >= ? AND day < ?', [$uid, $from, $to]);
        /* Circle of Influence sessions held that they led. */
        $out['sessions'] = $n('SELECT COUNT(*) FROM circle_sessions WHERE lead_id = ? AND held_at IS NOT NULL AND held_at >= ? AND held_at < ?', [$uid, $from, $to]);
        /* Academy lessons completed. */
        $out['lessons'] = $n('SELECT COUNT(*) FROM lesson_progress WHERE user_id = ? AND completed_at >= ? AND completed_at < ?', [$uid, $from, $to]);
        /* Their own goal: steps ticked, goals reached (the words stay in the letter only). */
        $out['steps'] = $n("SELECT COUNT(*) FROM aspiration_steps WHERE user_id = ? AND done_at <> '' AND done_at >= ? AND done_at < ?", [$uid, $from, $to]);
        try {
            $st = $db->prepare("SELECT text FROM aspirations WHERE user_id = ? AND status = 'achieved' AND updated_at >= ? AND updated_at < ? ORDER BY updated_at DESC");
            $st->execute([$uid, $from, $to]);
            $done = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $out['goals'] = count($done);
            $out['goal'] = trim((string) ($done[0] ?? ''));
        } catch (Throwable $e) {}
        $out['next_step'] = $one("SELECT s.title FROM aspiration_steps s JOIN aspirations a ON a.id = s.aspiration_id WHERE s.user_id = ? AND s.done_at = '' AND a.status = 'open' ORDER BY s.due_on = '', s.due_on, s.seq, s.id LIMIT 1", [$uid]);
        /* Days at a centre (the gate), and days on the site. */
        $out['checkins'] = $n("SELECT COUNT(*) FROM gate_attendance WHERE member_id = ? AND status IN ('present','late') AND day >= ? AND day < ?", [$uid, $from, $to]);
        $out['days'] = $n('SELECT COUNT(*) FROM member_visits WHERE user_id = ? AND day >= ? AND day < ?', [$uid, $from, $to]);
        try {
            $st = $db->prepare('SELECT SUBSTR(day, 6, 2) AS m, COUNT(*) AS c FROM member_visits WHERE user_id = ? AND day >= ? AND day < ? GROUP BY m ORDER BY c DESC, m DESC LIMIT 1');
            $st->execute([$uid, $from, $to]);
            if (($r = $st->fetch(PDO::FETCH_ASSOC)) && (int) $r['c'] >= 3) {
                $out['best_month'] = date('F', mktime(0, 0, 0, (int) $r['m'], 1, $year));
                $out['best_days'] = (int) $r['c'];
            }
        } catch (Throwable $e) {}
        /* People they mentor now. */
        $out['mentees'] = $n("SELECT COUNT(*) FROM mentorships WHERE mentor_id = ? AND status = 'active'", [$uid]);
        /* Joined this year (MemberRoster::joined: the recorded date, else the year in their
           ID, else the account), never only because the account is new. The month only when known. */
        $j = class_exists('MemberRoster') ? MemberRoster::joined($uid) : ['date' => $one('SELECT created_at FROM lms_users WHERE id = ?', [$uid]), 'year' => '', 'exact' => true];
        $c = (string) $j['date'];
        if ($c !== '' && str_starts_with($c, (string) $year) && $j['exact']) $out['joined'] = date('F', strtotime($c) ?: time());
        return $out;
    }

    /** Active people who joined in $year, by MemberRoster::joined (the same answer the profile gives). */
    private static function joinedIn(int $year): int
    {
        if (!class_exists('MemberRoster')) return 0;
        try {
            MemberRoster::ensure();
            $n = 0;
            foreach (Database::pdo()->query("SELECT u.id, u.created_at, p.joined_on FROM lms_users u LEFT JOIN member_profiles p ON p.user_id = u.id WHERE u.status = 'active'")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r)
                if (MemberRoster::joined((int) $r['id'], $r)['year'] === (string) $year) $n++;
            return $n;
        } catch (Throwable $e) { return 0; }
    }

    /** What all members did together in $year. Counts only; nobody named. */
    public static function together(int $year): array
    {
        static $memo = [];
        if (isset($memo[$year])) return $memo[$year];
        $db = Database::pdo();
        $from = sprintf('%04d-01-01', $year); $to = sprintf('%04d-01-01', $year + 1);
        $n = static function (string $sql) use ($db, $from, $to): int {
            try { $st = $db->prepare($sql); $st->execute([$from, $to]); return (int) $st->fetchColumn(); } catch (Throwable $e) { return 0; }
        };
        return $memo[$year] = [
            'tasks'    => $n('SELECT COUNT(*) FROM collab_tasks WHERE done = 1 AND done_at >= ? AND done_at < ?'),
            'meetings' => $n('SELECT COUNT(*) FROM meeting_diaries WHERE held_on >= ? AND held_on < ?'),
            'joined'   => self::joinedIn($year),
            'lessons'  => $n('SELECT COUNT(*) FROM lesson_progress WHERE completed_at >= ? AND completed_at < ?'),
        ];
    }

    /** The one word for their year, or '' when nothing was counted. */
    public static function word(array $f): string
    {
        $score = [
            'Builder' => $f['tasks'] * 3,
            'Learner' => $f['lessons'] + $f['steps'] * 2 + $f['goals'] * 6,
            'Guide'   => $f['sessions'] * 6 + $f['mentees'] * 6,
            'Present' => $f['meetings'] * 3 + $f['checkins'],
            'Quester' => intdiv($f['points'], 10),
        ];
        arsort($score);
        $top = (string) array_key_first($score);
        return $score[$top] > 0 ? $top : '';
    }

    /** "12 tasks", "1 meeting" … */
    private static function n(int $n, string $one, string $many): string
    {
        return number_format($n) . ' ' . ($n === 1 ? $one : $many);
    }

    /** "a, b and c" */
    private static function andList(array $xs): string
    {
        if (count($xs) < 2) return (string) ($xs[0] ?? '');
        $last = array_pop($xs);
        return implode(', ', $xs) . ' and ' . $last;
    }

    /** The things they did, as clauses after "you". */
    private static function did(array $f): array
    {
        $d = [];
        if ($f['tasks'] > 0)    $d[] = 'finished ' . self::n($f['tasks'], 'task', 'tasks');
        if ($f['meetings'] > 0) $d[] = 'were on time to ' . self::n($f['meetings'], 'meeting', 'meetings');
        if ($f['checkins'] > 0) $d[] = 'checked in at a centre ' . self::n($f['checkins'], 'time', 'times');
        if ($f['sessions'] > 0) $d[] = 'led ' . self::n($f['sessions'], 'circle session', 'circle sessions');
        if ($f['lessons'] > 0)  $d[] = 'completed ' . self::n($f['lessons'], 'lesson', 'lessons');
        if ($f['steps'] > 0)    $d[] = 'ticked off ' . self::n($f['steps'], 'step', 'steps') . ' toward your goal';
        if ($f['points'] > 0)   $d[] = 'earned ' . self::n($f['points'], 'Quest point', 'Quest points');
        return $d;
    }

    /** One public line about their year, for WhatsApp and SMS ({year}). Numbers only, never a goal's words. */
    public static function summaryLine(array $f, int $year): string
    {
        $d = array_slice(self::did($f), 0, 2);
        if ($d) return 'In ' . $year . ' you ' . self::andList($d) . '.';
        if ($f['joined'] !== '') return 'You joined us in ' . $f['joined'] . ', and we are glad you did.';
        return 'Your seat at the table is ready for ' . ($year + 1) . '.';
    }

    /** {year} for a member, for EngagePersonal::render. Out of season it is ''. */
    public static function lineFor(int $uid, ?string $today = null): string
    {
        $year = self::yearFor($today ?? (class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d')));
        if ($year === null || $uid <= 0) return '';
        try { return self::summaryLine(self::facts($uid, $year), $year); } catch (Throwable $e) { return ''; }
    }

    /** Up to $max of their numbers, biggest story first. */
    public static function stats(array $f, int $max = 3): array
    {
        $rows = [
            ['tasks', 'task done', 'tasks done'], ['meetings', 'meeting on time', 'meetings on time'], ['lessons', 'lesson completed', 'lessons completed'],
            ['sessions', 'session led', 'sessions led'], ['checkins', 'centre check-in', 'centre check-ins'], ['steps', 'goal step', 'goal steps'],
            ['points', 'Quest point', 'Quest points'], ['days', 'day with us', 'days with us'],
        ];
        $out = [];
        foreach ($rows as [$k, $one, $many]) {
            if ((int) $f[$k] > 0) $out[] = ['n' => number_format((int) $f[$k]), 'label' => (int) $f[$k] === 1 ? $one : $many];
            if (count($out) >= $max) break;
        }
        return $out;
    }

    /**
     * The letter: greeting, paragraphs, sign-off, the word, the gift card's numbers.
     * Pure: the test walks every branch without a database.
     */
    public static function compose(string $firstName, array $f, int $year, array $together = []): array
    {
        $f += ['lessons' => 0, 'steps' => 0, 'goals' => 0, 'goal' => '', 'checkins' => 0, 'days' => 0, 'best_month' => '', 'best_days' => 0, 'mentees' => 0, 'next_step' => ''];
        $name = trim($firstName) !== '' ? trim($firstName) : 'friend';
        $word = self::word($f);
        $did = self::did($f);
        $paras = [];

        /* 1. Thanks, and how long they have been with us this year. */
        $quiet = !$did && $f['days'] === 0 && $f['mentees'] === 0;
        if ($f['joined'] !== '') $paras[] = 'You joined us in ' . $f['joined'] . ', and ' . $year . ' was better for it. Thank you for choosing to build with us.';
        elseif ($quiet) $paras[] = 'Thank you for spending ' . $year . ' with us. Busy year or quiet one, your place at Afrovanguard is the same, and it is waiting for you.';
        else $paras[] = 'Thank you for spending ' . $year . ' with us. What you gave this year is part of everything Afrovanguard did.';

        /* 2. What they did, in words, with their busiest month and a goal reached. */
        if ($did) {
            $p = 'This year you ' . self::andList($did) . '.';
            if ($f['best_month'] !== '') $p .= ' ' . $f['best_month'] . ' was your busiest month: you were with us on ' . self::n($f['best_days'], 'day', 'days') . '.';
            if ($f['goals'] > 0 && $f['goal'] !== '') $p .= ' And you reached your goal: “' . mb_substr($f['goal'], 0, 120) . '”.';
            elseif ($f['goals'] > 0) $p .= ' And you reached ' . self::n($f['goals'], 'goal', 'goals') . ' you set yourself.';
            if ($f['mentees'] > 0) $p .= ' ' . ($f['mentees'] === 1 ? 'One person now calls you their mentor.' : number_format($f['mentees']) . ' people now call you their mentor.');
            $paras[] = $p;
        } elseif ($f['days'] > 0) {
            $paras[] = 'You came back to the portal on ' . self::n($f['days'], 'day', 'days') . ' this year. Every visit kept you close to the work, even in the busy months.';
        }

        /* 3. Their word. */
        if ($word !== '') {
            $why = ['Builder' => 'you turned plans into finished work', 'Learner' => 'you kept growing, one lesson and one step at a time',
                    'Guide' => 'you made room for others to grow', 'Present' => 'you showed up, again and again', 'Quester' => 'you took on the Quest and kept climbing'][$word];
            $paras[] = 'If we had to choose one word for your year, it would be ' . $word . ', because ' . $why . '.';
        }

        /* 4. Together: true for every member, whatever they did. */
        $t = array_filter($together + ['tasks' => 0, 'meetings' => 0, 'joined' => 0, 'lessons' => 0]);
        if ($t) {
            $bits = [];
            if (!empty($t['tasks']))    $bits[] = 'finished ' . self::n($t['tasks'], 'task', 'tasks');
            if (!empty($t['meetings'])) $bits[] = 'held ' . self::n($t['meetings'], 'meeting', 'meetings');
            if (!empty($t['lessons']))  $bits[] = 'completed ' . self::n($t['lessons'], 'lesson', 'lessons');
            if (!empty($t['joined']))   $bits[] = 'welcomed ' . self::n($t['joined'], 'new member', 'new members');
            if ($bits) $paras[] = 'Together, Afrovanguard members ' . self::andList($bits) . ' in ' . $year . '. ' . ($did ? 'Your part is in every one of those numbers.' : 'All of it is waiting for you to join in.');
        }

        /* 5. One next step. */
        if ($f['next_step'] !== '') $next = 'Your next step for ' . ($year + 1) . ' is already written: “' . mb_substr($f['next_step'], 0, 120) . '”. Start there in January.';
        elseif ($word !== '') $next = 'For ' . ($year + 1) . ', one suggestion: ' . lcfirst(self::WORDS[$word]);
        else $next = 'Choose one thing for ' . ($year + 1) . ': join a circle, start a course or take a task. Tell us which, and we will walk it with you.';
        $paras[] = 'Rest well over the holidays. ' . $next;

        return ['year' => $year, 'greeting' => 'Dear ' . $name . ',', 'paras' => $paras, 'signed' => self::SIGNED,
                'word' => $word, 'stats' => self::stats($f, 3), 'line' => self::summaryLine($f, $year)];
    }
}
