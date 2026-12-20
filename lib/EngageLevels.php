<?php
/**
 * lib/EngageLevels.php — each member's message level, from how they engage with
 * the broadcasts and what they actually do.
 *
 * SIGNALS (engage_signals, one row per member, kind, ref and day):
 *   click     followed a link in a message (lib/Engage.php wraps links: /e/)    3
 *   reply     replied by SMS or WhatsApp                                          3
 *   declare   pressed "I declare it" on Today's affirmation                       2
 *   read      opened a message in the portal                                      2
 *   login     signed in to the portal (read from lms_sessions)                    2
 *   visit     opened the site while signed in (lib/MemberVisits.php); a day with
 *             a visit and a sign-in scores once                                   2
 *   attend    checked in at a centre (read from gate_attendance)                  5
 * Email opens score nothing: Apple Mail Privacy Protection reports every message
 * as opened, so an open says nothing about the person.
 *
 * LEVELS (research brief 2026-12; see docs/member-messages.md):
 *   new       joined in the last 14 days
 *   champion  90-day score 25+ and active in the last 14 days
 *   active    score 8–24, or active in the last 30 days
 *   at_risk   no activity for 31–60 days
 *   dormant   no activity for 61–120 days
 *   sunset    more than 120 days, and nothing after the welcome-back series ("Resting")
 * A click, reply, sign-in or check-in moves a member up at the next recompute.
 *
 * POLICY says what each level receives, and the weekly paid-channel budget
 * (SMS + WhatsApp together). Nobody is cut off: a quiet or resting member still
 * gets the affirmation weekly and the digest monthly, so Afrovanguard keeps
 * reaching people who have drifted, without flooding them.
 */
declare(strict_types=1);

final class EngageLevels
{
    public const POINTS = ['click' => 3, 'reply' => 3, 'declare' => 2, 'read' => 2, 'login' => 2, 'visit' => 2, 'attend' => 5];
    public const LEVELS = ['new', 'champion', 'active', 'at_risk', 'dormant', 'sunset'];
    public const LABELS = ['new' => 'New', 'champion' => 'Champion', 'active' => 'Active', 'at_risk' => 'At risk', 'dormant' => 'Quiet', 'sunset' => 'Resting'];

    /**
     * affirm: 'daily' | 'thrice' (Mon, Wed, Fri) | 'weekly' (Monday)
     * digest: 'weekly' | 'monthly' (first Monday) | 'none'
     * paid:   SMS + WhatsApp messages a week at most (broadcasts only)
     * winback: gets the welcome-back series
     */
    public const POLICY = [
        'new'      => ['affirm' => 'daily',  'digest' => 'weekly',  'paid' => 2, 'winback' => false],
        'champion' => ['affirm' => 'daily',  'digest' => 'weekly',  'paid' => 7, 'winback' => false],
        'active'   => ['affirm' => 'daily',  'digest' => 'weekly',  'paid' => 2, 'winback' => false],
        'at_risk'  => ['affirm' => 'thrice', 'digest' => 'weekly',  'paid' => 1, 'winback' => false],
        'dormant'  => ['affirm' => 'weekly', 'digest' => 'monthly', 'paid' => 1, 'winback' => true],
        'sunset'   => ['affirm' => 'weekly', 'digest' => 'monthly', 'paid' => 1, 'winback' => false],
    ];

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS engage_signals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL DEFAULT 0,
            kind VARCHAR(12) NOT NULL DEFAULT '',
            ref VARCHAR(60) NOT NULL DEFAULT '',
            day VARCHAR(10) NOT NULL DEFAULT '',
            at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS engage_levels (
            user_id INTEGER PRIMARY KEY,
            level VARCHAR(12) NOT NULL DEFAULT 'active',
            score30 INTEGER NOT NULL DEFAULT 0,
            score90 INTEGER NOT NULL DEFAULT 0,
            last_active VARCHAR(10) NOT NULL DEFAULT '',
            best_hour INTEGER NOT NULL DEFAULT -1,
            since VARCHAR(10) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        foreach (['CREATE UNIQUE INDEX IF NOT EXISTS ux_engage_signals_once ON engage_signals(user_id, kind, ref, day)',
                  'CREATE INDEX IF NOT EXISTS ix_engage_signals_day ON engage_signals(day)'] as $ix) { try { Database::execSchema($pdo, $ix); } catch (Throwable $e) {} }
    }

    /** Record a signal once per member, kind, ref and day. Returns true when it was new. */
    public static function record(int $uid, string $kind, string $ref = ''): bool
    {
        if ($uid <= 0 || !isset(self::POINTS[$kind])) return false;
        self::ensure();
        try {
            Database::pdo()->prepare('INSERT INTO engage_signals (user_id, kind, ref, day, at) VALUES (?,?,?,?,?)')
                ->execute([$uid, $kind, mb_substr($ref, 0, 60), Engage::hqToday(), Engage::stamp()]);
            return true;
        } catch (Throwable $e) { return false; }   // already recorded today
    }

    /** Whether a member has given this signal (on any day). */
    public static function has(int $uid, string $kind, string $ref): bool
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT 1 FROM engage_signals WHERE user_id = ? AND kind = ? AND ref = ?');
        $st->execute([$uid, $kind, mb_substr($ref, 0, 60)]);
        return (bool) $st->fetchColumn();
    }

    /** One member's points and last active day, from signals plus sign-ins and check-ins. */
    public static function measure(int $uid, ?string $today = null): array
    {
        self::ensure();
        $db = Database::pdo();
        $today ??= Engage::hqToday();
        $d90 = (new DateTimeImmutable($today))->modify('-89 days')->format('Y-m-d');
        $d30 = (new DateTimeImmutable($today))->modify('-29 days')->format('Y-m-d');
        $s30 = 0; $s90 = 0; $last = ''; $hours = [];
        $st = $db->prepare('SELECT kind, day, at FROM engage_signals WHERE user_id = ? AND day >= ?');
        $st->execute([$uid, $d90]);
        $visitDays = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['kind'] === 'visit') $visitDays[(string) $r['day']] = true;
            $p = self::POINTS[$r['kind']] ?? 0;
            $s90 += $p; if ($r['day'] >= $d30) $s30 += $p;
            if ($r['day'] > $last) $last = (string) $r['day'];
            if (in_array($r['kind'], ['click', 'reply', 'declare', 'read'], true) && strlen((string) $r['at']) >= 13) $hours[] = (int) substr((string) $r['at'], 11, 2);
        }
        /* Sign-ins, once per day. */
        try {
            $st = $db->prepare('SELECT DISTINCT SUBSTR(created_at, 1, 10) FROM lms_sessions WHERE user_id = ? AND created_at >= ?');
            $st->execute([$uid, $d90]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $d) {
                if (isset($visitDays[(string) $d])) continue;   // already counted as that day's visit
                $s90 += self::POINTS['login']; if ($d >= $d30) $s30 += self::POINTS['login'];
                if ($d > $last) $last = (string) $d;
            }
        } catch (Throwable $e) {}
        /* Check-ins at a centre. */
        try {
            $st = $db->prepare("SELECT day FROM gate_attendance WHERE member_id = ? AND day >= ? AND status IN ('present','late')");
            $st->execute([$uid, $d90]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $d) {
                $s90 += self::POINTS['attend']; if ($d >= $d30) $s30 += self::POINTS['attend'];
                if ($d > $last) $last = (string) $d;
            }
        } catch (Throwable $e) {}
        /* The hour (UTC) they most often act on a message: when to send them things that have no fixed time. */
        $best = -1;
        if (count($hours) >= 3) { $c = array_count_values($hours); arsort($c); $best = (int) array_key_first($c); }
        return ['score30' => $s30, 'score90' => $s90, 'last_active' => $last, 'best_hour' => $best];
    }

    /** The level a member's measures put them at. $joined is their first day (Y-m-d). */
    public static function classify(array $m, string $joined, string $today, bool $winbackDone = false): string
    {
        $age = $joined !== '' ? (int) floor(((new DateTimeImmutable($today))->getTimestamp() - (new DateTimeImmutable($joined))->getTimestamp()) / 86400) : 999;
        if ($age >= 0 && $age < 14) return 'new';
        $idle = $m['last_active'] !== '' ? (int) floor(((new DateTimeImmutable($today))->getTimestamp() - (new DateTimeImmutable($m['last_active']))->getTimestamp()) / 86400) : max($age, 999);
        if ($m['score90'] >= 25 && $idle <= 14) return 'champion';
        if (($m['score90'] >= 8 && $idle <= 60) || $idle <= 30) return 'active';
        if ($idle <= 60) return 'at_risk';
        if ($idle <= 120 || !$winbackDone) return 'dormant';
        return 'sunset';
    }

    /** Recompute everyone (once a day from the cron). Returns counts per level. */
    public static function recompute(array $members): array
    {
        self::ensure();
        $db = Database::pdo();
        $today = Engage::hqToday();
        $counts = array_fill_keys(self::LEVELS, 0);
        foreach ($members as $mem) {
            $uid = (int) $mem['id'];
            $joined = (string) ($mem['joined_on'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $joined)) $joined = substr((string) ($mem['created_at'] ?? ''), 0, 10);
            $m = self::measure($uid, $today);
            $wb = self::winbackDone($uid);
            $level = self::classify($m, $joined, $today, $wb);
            $prev = self::get($uid);
            $since = ($prev && $prev['level'] === $level) ? $prev['since'] : $today;
            $db->prepare('DELETE FROM engage_levels WHERE user_id = ?')->execute([$uid]);
            $db->prepare('INSERT INTO engage_levels (user_id, level, score30, score90, last_active, best_hour, since, updated_at) VALUES (?,?,?,?,?,?,?,?)')
               ->execute([$uid, $level, $m['score30'], $m['score90'], $m['last_active'], $m['best_hour'], $since, Engage::stamp()]);
            $counts[$level]++;
        }
        return $counts;
    }

    public static function get(int $uid): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM engage_levels WHERE user_id = ?');
        $st->execute([$uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['level' => (string) $r['level'], 'score30' => (int) $r['score30'], 'score90' => (int) $r['score90'],
            'last_active' => (string) $r['last_active'], 'best_hour' => (int) $r['best_hour'], 'since' => (string) $r['since']] : null;
    }

    /** A member's level, 'active' until the first recompute has run. */
    public static function levelOf(int $uid): string
    {
        return self::get($uid)['level'] ?? 'active';
    }

    public static function policy(string $level): array
    {
        return self::POLICY[$level] ?? self::POLICY['active'];
    }

    private static function winbackDone(int $uid): bool
    {
        try {
            $st = Database::pdo()->prepare("SELECT COUNT(DISTINCT ref) FROM engage_sends WHERE user_id = ? AND kind = 'winback' AND ok = 1");
            $st->execute([$uid]);
            return (int) $st->fetchColumn() >= 2;
        } catch (Throwable $e) { return false; }
    }

    /** Counts for the Studio. */
    public static function counts(): array
    {
        self::ensure();
        $out = array_fill_keys(self::LEVELS, 0);
        foreach (Database::pdo()->query('SELECT level, COUNT(*) AS n FROM engage_levels GROUP BY level')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($out[$r['level']])) $out[$r['level']] = (int) $r['n'];
        }
        return $out;
    }
}
