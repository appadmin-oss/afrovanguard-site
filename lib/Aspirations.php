<?php
/**
 * lib/Aspirations.php — what a member wants to become this year, in their own words (ADR 0060).
 *
 * Distinct from team goals (lib/TeamGoals), circle commitments and the Quest:
 * those are about the organisation's work. An aspiration is the person's own
 * ("finish my degree", "start a poultry business", "learn to code").
 *
 * Privacy is the design, not a setting bolted on:
 *   · private (the default): only the member reads it.
 *   · mentor: the member's active mentors and their circle lead also read it,
 *     so the people who walk with them can help.
 *   · Staff never read the text. staffSummary() gives counts by category and
 *     how many were achieved, which is what planning needs.
 *   · Only the member writes, reviews or closes their own aspirations.
 */
declare(strict_types=1);

final class Aspirations
{
    public const CATEGORIES = [
        'education'  => 'Education',
        'career'     => 'Career',
        'enterprise' => 'Business & enterprise',
        'technology' => 'Technology & digital skills',
        'leadership' => 'Leadership',
        'creativity' => 'Creative work',
        'community'  => 'Community & service',
        'personal'   => 'Personal & wellbeing',
        /* The 2027 framework's eight areas (ADR 0125): the four the list lacked. */
        'spiritual'    => 'Spiritual growth',
        'financial'    => 'Financial growth',
        'family'       => 'Relationships & family',
        'intellectual' => 'Intellectual development',
    ];
    /** Daily Alignment's eight focus areas (ADR 0062): its library holds one version for each,
        so the four areas ADR 0125 added read as the nearest of these (focusFor). */
    public const FOCUSES = [
        'education' => 'Education', 'career' => 'Career', 'enterprise' => 'Business & enterprise',
        'technology' => 'Technology & digital skills', 'leadership' => 'Leadership', 'creativity' => 'Creative work',
        'community' => 'Community & service', 'personal' => 'Personal & wellbeing',
    ];
    public const FOCUS_OF = ['spiritual' => 'personal', 'financial' => 'enterprise', 'family' => 'personal', 'intellectual' => 'education'];
    public const SHARES = ['private', 'mentor'];
    public const STATUSES = ['open' => 'Working on it', 'achieved' => 'Achieved', 'dropped' => 'Set aside'];
    public const PER_YEAR = 8;
    public const TEXT_MAX = 600;
    /** A review is due when the last one is older than this. */
    public const REVIEW_DAYS = 90;

    public static function ensure(): void { Appointments::ensure(); }

    /** The Daily Alignment focus a goal area reads as ('' when it is not an area). */
    public static function focusFor(string $category): string
    {
        if (isset(self::FOCUSES[$category])) return $category;
        return self::FOCUS_OF[$category] ?? '';
    }

    /** The member's own aspirations for a year (all years when $year is 0). */
    public static function mine(int $uid, int $year = 0): array
    {
        self::ensure();
        $sql = 'SELECT * FROM aspirations WHERE user_id = ?' . ($year > 0 ? ' AND year = ?' : '') . ' ORDER BY year DESC, id';
        $st = Database::pdo()->prepare($sql);
        $st->execute($year > 0 ? [$uid, $year] : [$uid]);
        return array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** What $viewer may read of $owner's aspirations: everything if theirs, shared ones if a mentor or circle lead, else nothing. */
    public static function visibleTo(int $viewer, int $owner, int $year = 0): array
    {
        if ($viewer <= 0) return [];
        if ($viewer === $owner) return self::mine($owner, $year);
        if (!self::walksWith($viewer, $owner)) return [];
        return array_values(array_filter(self::mine($owner, $year), static fn($a) => $a['share'] === 'mentor'));
    }

    /** Is $viewer an active mentor of $owner, or the lead of $owner's circle? */
    public static function walksWith(int $viewer, int $owner): bool
    {
        if ($viewer <= 0 || $viewer === $owner) return false;
        try {
            $st = Database::pdo()->prepare("SELECT 1 FROM mentorships WHERE mentor_id = ? AND mentee_id = ? AND status = 'active' LIMIT 1");
            $st->execute([$viewer, $owner]);
            if ($st->fetchColumn()) return true;
        } catch (Throwable $e) { /* no mentorships table yet */ }
        try {
            if (class_exists('Circles')) {
                $c = Circles::mine($owner);
                if ($c && ($c['my_status'] ?? '') === 'active' && (int) ($c['lead_id'] ?? 0) === $viewer) return true;
            }
        } catch (Throwable $e) { /* circles not set up */ }
        return false;
    }

    public static function add(int $uid, array $in): array
    {
        self::ensure();
        $year = (int) ($in['year'] ?? 0) ?: self::planningYear();
        if ($year < self::year() - 1 || $year > self::year() + 1) return self::no('invalid', 'Choose this year or next.');
        $v = self::clean($in);
        if (!$v['ok']) return $v;
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM aspirations WHERE user_id = ? AND year = ? AND status != 'dropped'");
        $st->execute([$uid, $year]);
        if ((int) $st->fetchColumn() >= self::PER_YEAR) return self::no('limit', 'Keep it to ' . self::PER_YEAR . ' aspirations a year: set one aside first.');
        $now = gmdate('Y-m-d H:i:s');
        Database::pdo()->prepare('INSERT INTO aspirations (user_id, year, category, text, share, status, progress, reviewed_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$uid, $year, $v['category'], $v['text'], $v['share'], 'open', '', $now, $now, $now]);
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId()];
    }

    public static function update(int $uid, int $id, array $in): array
    {
        $a = self::own($uid, $id);
        if (!$a) return self::no('not_found', 'No such aspiration of yours.');
        $v = self::clean($in + ['category' => $a['category'], 'text' => $a['text'], 'share' => $a['share']]);
        if (!$v['ok']) return $v;
        Database::pdo()->prepare('UPDATE aspirations SET category = ?, text = ?, share = ?, updated_at = ? WHERE id = ? AND user_id = ?')
            ->execute([$v['category'], $v['text'], $v['share'], gmdate('Y-m-d H:i:s'), $id, $uid]);
        return ['ok' => true];
    }

    /** The quarterly look back: a line of progress, and achieved / set aside / still open. */
    public static function review(int $uid, int $id, string $progress, string $status = 'open'): array
    {
        $a = self::own($uid, $id);
        if (!$a) return self::no('not_found', 'No such aspiration of yours.');
        if (!isset(self::STATUSES[$status])) return self::no('invalid', 'Choose a status.');
        $progress = self::text($progress);
        if (mb_strlen($progress) > self::TEXT_MAX) return self::no('invalid', 'Keep it under ' . self::TEXT_MAX . ' characters.');
        $now = gmdate('Y-m-d H:i:s');
        Database::pdo()->prepare('UPDATE aspirations SET progress = ?, status = ?, reviewed_at = ?, updated_at = ? WHERE id = ? AND user_id = ?')
            ->execute([$progress, $status, $now, $now, $id, $uid]);
        return ['ok' => true];
    }

    /** Counts for planning; never the words. */
    public static function staffSummary(int $year = 0): array
    {
        self::ensure();
        $year = $year ?: self::planningYear();
        $by = array_fill_keys(array_keys(self::CATEGORIES), 0);
        $st = Database::pdo()->prepare("SELECT category, COUNT(*) AS n FROM aspirations WHERE year = ? AND status != 'dropped' GROUP BY category");
        $st->execute([$year]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) if (isset($by[$r['category']])) $by[$r['category']] = (int) $r['n'];
        $q = static function (string $sql) use ($year): int { $s = Database::pdo()->prepare($sql); $s->execute([$year]); return (int) $s->fetchColumn(); };
        return [
            'year' => $year,
            'by_category' => $by,
            'members' => $q("SELECT COUNT(DISTINCT user_id) FROM aspirations WHERE year = ? AND status != 'dropped'"),
            'achieved' => $q("SELECT COUNT(*) FROM aspirations WHERE year = ? AND status = 'achieved'"),
            'total' => $q("SELECT COUNT(*) FROM aspirations WHERE year = ? AND status != 'dropped'"),
        ];
    }

    /** Members with an open aspiration not reviewed for REVIEW_DAYS: a gentle nudge, once a quarter (cron). */
    public static function remindReviews(?string $today = null): int
    {
        self::ensure();
        $today ??= gmdate('Y-m-d');
        $cut = (new DateTimeImmutable($today))->modify('-' . self::REVIEW_DAYS . ' days')->format('Y-m-d');
        $st = Database::pdo()->prepare("SELECT DISTINCT user_id FROM aspirations WHERE status = 'open' AND reviewed_at < ?");
        $st->execute([$cut]);
        $n = 0;
        $quarter = substr($today, 0, 4) . 'Q' . (int) ceil((int) substr($today, 5, 2) / 3);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $uid) {
            if (class_exists('Notifications') && Notifications::push((int) $uid, 'aspirations', 'Time to look back on your goals',
                'A few minutes: what moved, what is next, what to set aside.', '/portal/?view=growth', 'aspire-review:' . $quarter . ':' . $uid)) $n++;
        }
        return $n;
    }

    private static function own(int $uid, int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM aspirations WHERE id = ? AND user_id = ?');
        $st->execute([$id, $uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    private static function clean(array $in): array
    {
        $cat = (string) ($in['category'] ?? '');
        if (!isset(self::CATEGORIES[$cat])) return self::no('invalid', 'Choose what kind of goal this is.');
        $text = self::text((string) ($in['text'] ?? ''));
        if (mb_strlen($text) < 5) return self::no('invalid', 'Write the goal in a few words.');
        if (mb_strlen($text) > self::TEXT_MAX) return self::no('invalid', 'Keep it under ' . self::TEXT_MAX . ' characters.');
        $share = (string) ($in['share'] ?? 'private');
        if (!in_array($share, self::SHARES, true)) $share = 'private';
        return ['ok' => true, 'category' => $cat, 'text' => $text, 'share' => $share];
    }

    private static function text(string $s): string { return trim((string) preg_replace('/[ \t]+/u', ' ', strip_tags($s))); }

    private static function shape(array $r): array
    {
        return [
            'id' => (int) $r['id'], 'year' => (int) $r['year'],
            'category' => (string) $r['category'], 'category_label' => self::CATEGORIES[$r['category']] ?? '',
            'text' => (string) $r['text'], 'share' => (string) $r['share'],
            'status' => (string) $r['status'], 'status_label' => self::STATUSES[$r['status']] ?? '',
            'progress' => (string) $r['progress'], 'reviewed_at' => (string) $r['reviewed_at'],
            'review_due' => $r['status'] === 'open' && substr((string) $r['reviewed_at'], 0, 10) < gmdate('Y-m-d', time() - self::REVIEW_DAYS * 86400),
        ];
    }

    private static function year(): int { return (int) (class_exists('Engage') ? substr(Engage::hqToday(), 0, 4) : gmdate('Y')); }

    /** The year members are planning: from December, the coming one. */
    public static function planningYear(): int
    {
        $d = class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d');
        return (int) substr($d, 0, 4) + (substr($d, 5, 2) === '12' ? 1 : 0);
    }
    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
