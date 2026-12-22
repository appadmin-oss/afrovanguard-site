<?php
/**
 * lib/YearLetter.php — the year-end letter to each member (ADR 0097).
 *
 * The owner, 2026-12-22, sent a holiday note from another product as a
 * reference ("build something like this … do NOT copy the style"): a short
 * letter by name, and a gift card laid over it. Ours is in Afrovanguard's
 * own look (portal/yearletter.css) and says what this member actually did
 * this year, from their record — never a figure we did not count.
 *
 *   - Season: 15 December to 6 January. In January it is about the year
 *     that just ended.
 *   - It opens by itself once per season on Today, then stays one click away
 *     ("Read your letter") until the season ends. Seen is kept in Prefs.
 *   - The gift card on top is the member's year in numbers, with a way to
 *     share it (the Vanguard Pulse card Today already makes). It promises
 *     nothing else: a money or dues gift would move money and go through
 *     Approvals, so it is not here.
 *   - Facts that are zero are left out, and with none at all the letter
 *     still thanks them, without inventing a reason.
 */
declare(strict_types=1);

final class YearLetter
{
    /** Season bounds, month-day, inclusive. */
    public const FROM = '12-15';
    public const UNTIL = '01-06';
    public const SIGNED = 'The Afrovanguard team';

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
     * @return array{tasks:int, meetings:int, points:int, sessions:int, joined:string}
     */
    public static function facts(int $uid, int $year): array
    {
        $out = ['tasks' => 0, 'meetings' => 0, 'points' => 0, 'sessions' => 0, 'joined' => ''];
        if ($uid <= 0) return $out;
        $db = Database::pdo();
        $from = sprintf('%04d-01-01', $year); $to = sprintf('%04d-01-01', $year + 1);
        $one = static function (string $sql, array $args) use ($db): int {
            try { $st = $db->prepare($sql); $st->execute($args); return (int) $st->fetchColumn(); } catch (Throwable $e) { return 0; }
        };
        /* Tasks finished (PersonRecord::tasksDone's rule, within the year). */
        if (Database::tableExists('collab_tasks')) {
            $out['tasks'] = $one('SELECT COUNT(*) FROM collab_tasks WHERE done = 1 AND (assignee_id = ? OR (assignee_id = 0 AND creator_id = ?)) AND done_at >= ? AND done_at < ?', [$uid, $uid, $from, $to]);
        }
        /* Meetings they joined on time and that counted (PersonRecord::meetingsAttended). */
        if (Database::tableExists('meeting_diary_attendance') && Database::tableExists('meeting_diaries')) {
            $out['meetings'] = $one('SELECT COUNT(DISTINCT a.diary_id) FROM meeting_diary_attendance a JOIN meeting_diaries d ON d.id = a.diary_id WHERE a.member_id = ? AND a.on_time = 1 AND a.counted = 1 AND d.held_on >= ? AND d.held_on < ?', [$uid, $from, $to]);
        }
        /* Quest points earned (gains only: a fine is not "earned"). */
        if (Database::tableExists('quest_points')) {
            $out['points'] = $one('SELECT COALESCE(SUM(points), 0) FROM quest_points WHERE member_id = ? AND points > 0 AND day >= ? AND day < ?', [$uid, $from, $to]);
        }
        /* Circle of Influence sessions held that they led. */
        if (Database::tableExists('circle_sessions')) {
            $out['sessions'] = $one("SELECT COUNT(*) FROM circle_sessions WHERE lead_id = ? AND held_at IS NOT NULL AND held_at >= ? AND held_at < ?", [$uid, $from, $to]);
        }
        try {
            $st = $db->prepare('SELECT created_at FROM lms_users WHERE id = ?'); $st->execute([$uid]);
            $c = (string) ($st->fetchColumn() ?: '');
            if ($c !== '' && str_starts_with($c, (string) $year)) $out['joined'] = date('F', strtotime($c) ?: time());
        } catch (Throwable $e) {}
        return $out;
    }

    /** "12 tasks", "1 meeting" … */
    private static function n(int $n, string $one, string $many): string
    {
        return number_format($n) . ' ' . ($n === 1 ? $one : $many);
    }

    /**
     * The letter: greeting, paragraphs, sign-off, and the numbers for the gift card.
     * @return array{year:int, greeting:string, paras:string[], signed:string, stats:array<int,array{n:string,label:string}>}
     */
    public static function compose(string $firstName, array $f, int $year): array
    {
        $name = trim($firstName) !== '' ? trim($firstName) : 'friend';
        $paras = [];
        $paras[] = $f['joined'] !== ''
            ? 'You joined us in ' . $f['joined'] . ', and ' . $year . ' was better for it. Thank you for choosing to build with us.'
            : 'Thank you for spending ' . $year . ' with us. What you gave this year is part of everything Afrovanguard did.';

        $did = [];
        if ($f['tasks'] > 0)    $did[] = 'finished ' . self::n($f['tasks'], 'task', 'tasks');
        if ($f['meetings'] > 0) $did[] = 'were on time to ' . self::n($f['meetings'], 'meeting', 'meetings');
        if ($f['sessions'] > 0) $did[] = 'led ' . self::n($f['sessions'], 'circle session', 'circle sessions');
        if ($f['points'] > 0)   $did[] = 'earned ' . self::n($f['points'], 'Quest point', 'Quest points');
        if ($did) {
            $last = array_pop($did);
            $paras[] = 'This year you ' . ($did ? implode(', ', $did) . ' and ' : '') . $last . '. Every one of those is in your record, and every one moved someone forward.';
        }
        $paras[] = 'Rest well over the holidays. We cannot wait to see what you build in ' . ($year + 1) . '.';

        $stats = [];
        if ($f['tasks'] > 0)    $stats[] = ['n' => number_format($f['tasks']), 'label' => $f['tasks'] === 1 ? 'task done' : 'tasks done'];
        if ($f['meetings'] > 0) $stats[] = ['n' => number_format($f['meetings']), 'label' => $f['meetings'] === 1 ? 'meeting on time' : 'meetings on time'];
        if ($f['sessions'] > 0) $stats[] = ['n' => number_format($f['sessions']), 'label' => $f['sessions'] === 1 ? 'session led' : 'sessions led'];
        if ($f['points'] > 0)   $stats[] = ['n' => number_format($f['points']), 'label' => 'Quest points'];

        return ['year' => $year, 'greeting' => 'Dear ' . $name . ',', 'paras' => $paras, 'signed' => self::SIGNED, 'stats' => array_slice($stats, 0, 3)];
    }
}
