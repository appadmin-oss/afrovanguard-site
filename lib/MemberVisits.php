<?php
/**
 * lib/MemberVisits.php — when members use the site, and what they use.
 *
 * A visit used to be counted only when somebody signed in afresh
 * (lms_sessions.created_at, lms_users.last_login). Sessions last for weeks,
 * so a member who opened the portal every day looked as if they had not been
 * seen since the day they signed in: their message level slid to "at risk",
 * and the Studio's "last signed in" said nothing about whether they came.
 *
 * Now each signed-in page load and each portal section opened is counted:
 *
 *   member_visits   one row per member per day (Lagos time): the first and last
 *                   time seen, how many pages, and which portal sections
 *
 * What it feeds:
 *   - EngageLevels: a day with a visit scores like a sign-in day (never both),
 *     so the message level follows real use (signal 'visit').
 *   - The Studio member drawer (MemberDesk::activity): last seen, days active
 *     in the last 30, pages, the sections used most, and the last 14 days.
 *
 * Kept small on purpose: no URLs, no IP addresses, no device; a section name
 * from a fixed list and a count. Rows older than KEEP_DAYS are deleted.
 */
declare(strict_types=1);

final class MemberVisits
{
    public const KEEP_DAYS = 400;
    public const SECTIONS_MAX = 24;
    /** What a section name may look like: the portal's view ids and a few page names. */
    private const SECTION_RE = '/^[a-z][a-z0-9-]{0,23}$/';

    private static bool $ready = false;
    /** Sections already counted in this request, so one page counts once. */
    private static array $seen = [];

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS member_visits (
            user_id INTEGER NOT NULL,
            day VARCHAR(10) NOT NULL,
            first_at VARCHAR(32) NOT NULL DEFAULT '',
            last_at VARCHAR(32) NOT NULL DEFAULT '',
            hits INTEGER NOT NULL DEFAULT 0,
            sections VARCHAR(400) NOT NULL DEFAULT '',
            PRIMARY KEY (user_id, day)
        )");
        try { Database::execSchema(Database::pdo(), 'CREATE INDEX IF NOT EXISTS ix_member_visits_day ON member_visits(day)'); } catch (Throwable $e) {}
    }

    private static function today(): string { return class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d'); }
    private static function now(): string { return class_exists('Engage') ? Engage::stamp() : gmdate('Y-m-d H:i:s'); }

    /**
     * Count a visit: a page load ($page = true) and/or a section opened. Never
     * throws: a visit is not worth a broken page. Returns whether it was recorded.
     */
    public static function touch(int $uid, string $section = '', bool $page = true): bool
    {
        if ($uid <= 0) return false;
        $section = strtolower(trim($section));
        if ($section !== '' && !preg_match(self::SECTION_RE, $section)) $section = '';
        $key = $uid . '|' . $section . '|' . ($page ? 1 : 0);
        if (isset(self::$seen[$key])) return false;
        self::$seen[$key] = true;
        try {
            self::ensure();
            $db = Database::pdo();
            $day = self::today(); $now = self::now();
            $st = $db->prepare('SELECT sections FROM member_visits WHERE user_id = ? AND day = ?');
            $st->execute([$uid, $day]);
            $have = $st->fetchColumn();
            if ($have === false) {
                try {
                    $db->prepare('INSERT INTO member_visits (user_id, day, first_at, last_at, hits, sections) VALUES (?,?,?,?,?,?)')
                       ->execute([$uid, $day, $now, $now, $page ? 1 : 0, $section]);
                } catch (Throwable $e) {   // another request made the row first
                    return self::touchExisting($uid, $day, $now, $section, $page);
                }
                if (class_exists('EngageLevels')) EngageLevels::record($uid, 'visit');
                if (random_int(1, 200) === 1) self::prune();
                return true;
            }
            return self::touchExisting($uid, $day, $now, $section, $page, (string) $have);
        } catch (Throwable $e) {
            error_log('[visits] ' . $e->getMessage());
            return false;
        }
    }

    private static function touchExisting(int $uid, string $day, string $now, string $section, bool $page, ?string $have = null): bool
    {
        $db = Database::pdo();
        if ($have === null) {
            $st = $db->prepare('SELECT sections FROM member_visits WHERE user_id = ? AND day = ?');
            $st->execute([$uid, $day]);
            $have = (string) ($st->fetchColumn() ?: '');
        }
        $list = $have === '' ? [] : explode(',', $have);
        if ($section !== '' && !in_array($section, $list, true) && count($list) < self::SECTIONS_MAX) $list[] = $section;
        $db->prepare('UPDATE member_visits SET last_at = ?, hits = hits + ?, sections = ? WHERE user_id = ? AND day = ?')
           ->execute([$now, $page ? 1 : 0, implode(',', $list), $uid, $day]);
        return true;
    }

    /** The days a member visited between $from and $to (inclusive), for EngageLevels. */
    public static function days(int $uid, string $from, string $to): array
    {
        try {
            self::ensure();
            $st = Database::pdo()->prepare('SELECT day FROM member_visits WHERE user_id = ? AND day >= ? AND day <= ? ORDER BY day');
            $st->execute([$uid, $from, $to]);
            return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        } catch (Throwable $e) { return []; }
    }

    /**
     * For the Studio: last seen, days active and pages in the last 30 days, the
     * sections used most, and the last 14 days (newest first).
     */
    public static function summary(int $uid): array
    {
        $out = ['last_seen' => '', 'days_30' => 0, 'pages_30' => 0, 'sections' => [], 'recent' => []];
        if ($uid <= 0) return $out;
        try {
            self::ensure();
            $db = Database::pdo();
            $st = $db->prepare('SELECT MAX(last_at) FROM member_visits WHERE user_id = ?');
            $st->execute([$uid]);
            $out['last_seen'] = (string) ($st->fetchColumn() ?: '');
            $since = (new DateTimeImmutable(self::today()))->modify('-29 days')->format('Y-m-d');
            $st = $db->prepare('SELECT day, first_at, last_at, hits, sections FROM member_visits WHERE user_id = ? AND day >= ? ORDER BY day DESC');
            $st->execute([$uid, $since]);
            $count = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $i => $r) {
                $out['days_30']++;
                $out['pages_30'] += (int) $r['hits'];
                $secs = (string) $r['sections'] === '' ? [] : explode(',', (string) $r['sections']);
                foreach ($secs as $s) $count[$s] = ($count[$s] ?? 0) + 1;
                if ($i < 14) $out['recent'][] = ['day' => (string) $r['day'], 'pages' => (int) $r['hits'], 'sections' => $secs,
                    'from' => substr((string) $r['first_at'], 11, 5), 'to' => substr((string) $r['last_at'], 11, 5)];
            }
            arsort($count);
            foreach (array_slice($count, 0, 8, true) as $s => $n) $out['sections'][] = ['section' => (string) $s, 'days' => (int) $n];
        } catch (Throwable $e) { error_log('[visits] summary: ' . $e->getMessage()); }
        return $out;
    }

    /** Delete rows older than KEEP_DAYS. Returns how many went. */
    public static function prune(): int
    {
        try {
            self::ensure();
            $cut = (new DateTimeImmutable(self::today()))->modify('-' . self::KEEP_DAYS . ' days')->format('Y-m-d');
            $st = Database::pdo()->prepare('DELETE FROM member_visits WHERE day < ?');
            $st->execute([$cut]);
            return $st->rowCount();
        } catch (Throwable $e) { return 0; }
    }
}
