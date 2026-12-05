<?php
/**
 * lib/Milestones.php — celebrating people: how long they have been here, and
 * what they have done.
 *
 * Birthdays have their own class (lib/Birthdays.php) and their own email; this
 * adds the rest, so that a person is noticed on the days that matter to them:
 *
 *   every member   each year with Afrovanguard (from when the account began)
 *   a vanguard     day one, the first week, 30 and 100 days ON the programme,
 *                  halfway, 300 days, the final month, completing NGV, and each
 *                  year after as an alumnus. Programme days come from NgvClock,
 *                  so time suspended or away does not bring a milestone sooner.
 *   a reader       6, 12 and 24 books verified (NgvReading)
 *
 * Each milestone is reached once (member_milestones, unique per person and
 * key) and the person is told once: a notification and an email. One reached
 * long ago, when this first ran, is recorded quietly — nobody is congratulated
 * on a 100th day that was in March.
 *
 * What other vanguards see (the cohort wall) is the milestone and a first
 * name. A birthday is shown to others only if the person said so (Prefs
 * `celebrate_birthday`), because lib/Birthdays.php promises it is private.
 */
declare(strict_types=1);

final class Milestones
{
    /** Reached more than this many days ago when first seen: recorded, not announced. */
    public const ANNOUNCE_WITHIN_DAYS = 3;
    public const PREF_BIRTHDAY = 'celebrate_birthday';

    /** key => [label, emoji, line]. Year keys (member_y3, alumni_y1) are built by label(). */
    public const DEFS = [
        'ngv_day1'    => ['Day one on NextGen Vanguard', '🚀', 'Your programme year has begun. Welcome to the cohort.'],
        'ngv_week1'   => ['Your first week on NGV', '🌱', 'Seven programme days in. The habit starts here.'],
        'ngv_days30'  => ['30 days on NGV', '🔥', 'A month on the programme. Keep showing up.'],
        'ngv_days100' => ['100 days on NGV', '💯', 'One hundred programme days. That is commitment.'],
        'ngv_half'    => ['Halfway through NGV', '⛰️', 'You are past the middle of your programme year.'],
        'ngv_days300' => ['300 days on NGV', '🏃', 'Three hundred programme days. The finish is in sight.'],
        'ngv_last30'  => ['Your final month on NGV', '⏳', 'About a month to go. Finish strong.'],
        'ngv_done'    => ['You completed NextGen Vanguard', '🎓', 'You finished the programme. You are a vanguard for life.'],
        'books6'      => ['Six books verified', '📚', 'A quarter of the 24-book challenge.'],
        'books12'     => ['Twelve books verified', '📖', 'Halfway through the 24-book challenge.'],
        'books24'     => ['All 24 books verified', '🏆', 'You completed the 24-book challenge.'],
    ];

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS member_milestones (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id    INTEGER NOT NULL,
            mkey       VARCHAR(24) NOT NULL,
            reached_on VARCHAR(10) NOT NULL DEFAULT '',
            told_at    VARCHAR(32) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, 'CREATE UNIQUE INDEX IF NOT EXISTS idx_member_milestone ON member_milestones (user_id, mkey)');
        Database::execSchema($pdo, 'CREATE INDEX IF NOT EXISTS idx_member_milestone_day ON member_milestones (reached_on)');
    }

    private static function day(): string { return function_exists('av_today_tz') ? av_today_tz() : gmdate('Y-m-d'); }
    private static function addDays(string $d, int $n): string { return gmdate('Y-m-d', (int) strtotime($d . ' 00:00:00 UTC ' . ($n >= 0 ? '+' : '') . $n . ' days')); }
    private static function daysFrom(string $a, string $b): int { return (int) round((strtotime($b . ' 00:00:00 UTC') - strtotime($a . ' 00:00:00 UTC')) / 86400); }

    /** [label, emoji, line] for any key, year keys included. */
    public static function label(string $key): array
    {
        if (isset(self::DEFS[$key])) return self::DEFS[$key];
        if (preg_match('/^member_y(\d+)$/', $key, $m)) {
            $n = (int) $m[1];
            return [$n . ' year' . ($n === 1 ? '' : 's') . ' with Afrovanguard', '🎉', 'Thank you for ' . ($n === 1 ? 'your first year' : $n . ' years') . ' with us.'];
        }
        if (preg_match('/^alumni_y(\d+)$/', $key, $m)) {
            $n = (int) $m[1];
            return [$n . ' year' . ($n === 1 ? '' : 's') . ' since you completed NGV', '🌟', 'Once a vanguard, always a vanguard.'];
        }
        return [$key, '🎉', ''];
    }

    /**
     * What this person has reached by $asOf, worked out from the record:
     * key => the day it was reached.
     * @return array<string,string>
     */
    public static function due(int $uid, ?string $asOf = null): array
    {
        $today = $asOf ?: self::day();
        $out = [];
        /* Years with Afrovanguard. */
        try {
            $st = Database::pdo()->prepare('SELECT created_at FROM lms_users WHERE id = ?');
            $st->execute([$uid]);
            $joined = substr((string) $st->fetchColumn(), 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $joined)) {
                for ($n = 1; $n <= 60; $n++) {
                    $on = gmdate('Y-m-d', (int) strtotime($joined . ' 00:00:00 UTC +' . $n . ' years'));
                    if ($on > $today) break;
                    $out['member_y' . $n] = $on;
                }
            }
        } catch (Throwable $e) {}
        /* The programme, by days ON it. */
        if (class_exists('NgvMember') && class_exists('NgvClock') && ($p = NgvMember::participant($uid)) && in_array((string) $p['status'], ['active', 'completed', 'paused'], true)) {
            $r = NgvClock::reading($p, $today);
            if ($r['start'] !== '' && $r['start'] <= $today) {
                $served = (int) $r['served'];
                /* The day a served-day count was reached: today, less the days since. A
                   milestone crossed before a later stop is placed no later than that. */
                $at = static fn(int $target): string => self::addDays($today, -max(0, $served - $target));
                if ($served >= 1 || $r['start'] === $today) $out['ngv_day1'] = $r['start'];
                foreach (['ngv_week1' => 7, 'ngv_days30' => 30, 'ngv_days100' => 100, 'ngv_days300' => 300] as $k => $n) if ($served >= $n) $out[$k] = $at($n);
                if ($r['required'] > 0 && $served >= intdiv($r['required'], 2)) $out['ngv_half'] = $at(intdiv($r['required'], 2));
                if ((string) $p['status'] === 'active' && !$r['elapsed'] && $r['daysLeft'] <= 30) $out['ngv_last30'] = self::addDays($r['end'], -30) > $today ? $today : max($r['start'], self::addDays($r['end'], -30));
                if ($r['completedOn'] !== '') {
                    $out['ngv_done'] = $r['completedOn'];
                    for ($n = 1; $n <= 40; $n++) {
                        $on = gmdate('Y-m-d', (int) strtotime($r['completedOn'] . ' 00:00:00 UTC +' . $n . ' years'));
                        if ($on > $today) break;
                        $out['alumni_y' . $n] = $on;
                    }
                }
            }
        }
        /* Reading. */
        if (class_exists('NgvReading')) {
            try {
                $v = (int) NgvReading::verifiedCount($uid);
                foreach ([6 => 'books6', 12 => 'books12', 24 => 'books24'] as $n => $k) if ($v >= $n) $out[$k] = $today;
            } catch (Throwable $e) {}
        }
        return $out;
    }

    /** What is on record for this person: key => reached_on, oldest first. */
    public static function reached(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT mkey, reached_on FROM member_milestones WHERE user_id = ? ORDER BY reached_on, id');
        $st->execute([$uid]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(string) $r['mkey']] = (string) $r['reached_on'];
        return $out;
    }

    /**
     * Bring one person's record up to date, and tell them about anything new
     * and recent. Returns the keys announced now.
     */
    public static function catchUp(int $uid, ?string $asOf = null): array
    {
        self::ensure();
        $today = $asOf ?: self::day();
        $have = self::reached($uid);
        $told = [];
        $ins = Database::pdo()->prepare('INSERT INTO member_milestones (user_id, mkey, reached_on, told_at, created_at) VALUES (?, ?, ?, ?, ?)');
        foreach (self::due($uid, $today) as $k => $on) {
            if (isset($have[$k])) continue;
            /* The final month is about now: one that has passed is not worth recording. */
            $recent = self::daysFrom($on, $today) <= self::ANNOUNCE_WITHIN_DAYS;
            try { $ins->execute([$uid, $k, $on, $recent ? gmdate('Y-m-d H:i:s') : 'quiet', gmdate('Y-m-d H:i:s')]); }
            catch (Throwable $e) { continue; }   // raced: somebody else recorded it
            if ($recent) { self::tell($uid, $k); $told[] = $k; }
        }
        return $told;
    }

    private static function tell(int $uid, string $key): void
    {
        [$label, $emoji, $line] = self::label($key);
        $title = $emoji . ' ' . $label;
        try { if (class_exists('Notifications')) Notifications::push($uid, 'info', $title, $line, '/portal/#ngv-year', 'milestone:' . $key); } catch (Throwable $e) {}
        if (!class_exists('Mailer')) return;
        try {
            $st = Database::pdo()->prepare('SELECT name, email FROM lms_users WHERE id = ?');
            $st->execute([$uid]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if (!$u || !filter_var((string) $u['email'], FILTER_VALIDATE_EMAIL)) return;
            $first = trim(explode(' ', trim((string) $u['name']))[0]) ?: 'there';
            $html = Mailer::shell($label, ['Hi ' . htmlspecialchars($first, ENT_QUOTES, 'UTF-8') . ',', htmlspecialchars($line, ENT_QUOTES, 'UTF-8'), 'Everyone at Afrovanguard is proud of you.'],
                ['text' => 'Open your portal', 'url' => (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '') . '/portal/#ngv-year'], $label, ['eyebrow' => 'Celebrating you']);
            Mailer::send((string) $u['email'], $emoji . ' ' . $label, $html);
            /* Finishing the programme is their family's day too. */
            if ($key === 'ngv_done' && class_exists('Guardians')) Guardians::copy($uid, $label, $html);
        } catch (Throwable $e) { error_log('[milestones] tell #' . $uid . ': ' . $e->getMessage()); }
    }

    /**
     * The daily pass, from the cron: every vanguard, and every member whose
     * anniversary of joining falls in the last few days. Bounded.
     */
    public static function sweep(?string $asOf = null, int $limit = 3000): array
    {
        self::ensure();
        $today = $asOf ?: self::day();
        $ids = [];
        if (class_exists('NgvDb')) {
            try { foreach (NgvDb::pdo()->query("SELECT member_id FROM ngv_participants WHERE status IN ('active', 'completed', 'paused') ORDER BY member_id")->fetchAll(PDO::FETCH_COLUMN) as $m) $ids[(int) $m] = true; }
            catch (Throwable $e) {}
        }
        /* Joined on this month-day in an earlier year, give or take the window. */
        $mds = [];
        for ($i = 0; $i <= self::ANNOUNCE_WITHIN_DAYS; $i++) $mds[] = substr(self::addDays($today, -$i), 5, 5);
        try {
            $in = implode(',', array_fill(0, count($mds), '?'));
            $st = Database::pdo()->prepare("SELECT id FROM lms_users WHERE status = 'active' AND SUBSTR(created_at, 6, 5) IN ({$in}) AND SUBSTR(created_at, 1, 10) < ?");
            $st->execute(array_merge($mds, [self::addDays($today, -360)]));
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $m) $ids[(int) $m] = true;
        } catch (Throwable $e) {}
        $told = 0; $seen = 0;
        foreach (array_keys($ids) as $uid) {
            if ($seen++ >= $limit) break;
            $told += count(self::catchUp($uid, $today));
        }
        return ['people' => $seen, 'told' => $told];
    }

    /** What is worth celebrating for this person TODAY: their birthday and anything reached in the window. */
    public static function today(int $uid, ?string $asOf = null): array
    {
        $today = $asOf ?: self::day();
        $out = [];
        if (class_exists('Birthdays') && Birthdays::isOn($uid, $today)) $out[] = ['key' => 'birthday', 'label' => 'Happy birthday', 'emoji' => '🎂', 'line' => 'Wishing you a wonderful year ahead.'];
        foreach (self::reached($uid) as $k => $on) {
            if ($on > $today || self::daysFrom($on, $today) > self::ANNOUNCE_WITHIN_DAYS) continue;
            [$l, $e, $line] = self::label($k);
            $out[] = ['key' => $k, 'label' => $l, 'emoji' => $e, 'line' => $line, 'on' => $on];
        }
        return $out;
    }

    /**
     * The programme milestones ahead of a vanguard, with the day each is
     * expected if nothing stops the clock: [key, label, emoji, expected].
     */
    public static function ahead(array $p, ?string $asOf = null): array
    {
        if (!class_exists('NgvClock')) return [];
        $today = $asOf ?: self::day();
        $r = NgvClock::reading($p, $today);
        if ($r['start'] === '' || $r['completedOn'] !== '' || (string) ($p['status'] ?? '') === 'completed') return [];
        $served = (int) $r['served'];
        $targets = ['ngv_week1' => 7, 'ngv_days30' => 30, 'ngv_days100' => 100, 'ngv_half' => intdiv($r['required'], 2), 'ngv_days300' => 300];
        asort($targets);
        $out = [];
        foreach ($targets as $k => $n) {
            if ($served >= $n) continue;
            $out[] = ['key' => $k, 'label' => self::DEFS[$k][0], 'emoji' => self::DEFS[$k][1], 'expected' => self::addDays($today, $n - $served)];
        }
        if (!$r['elapsed'] && $r['daysLeft'] > 30) $out[] = ['key' => 'ngv_last30', 'label' => self::DEFS['ngv_last30'][0], 'emoji' => self::DEFS['ngv_last30'][1], 'expected' => self::addDays($r['end'], -30)];
        $out[] = ['key' => 'ngv_done', 'label' => 'Completing NextGen Vanguard', 'emoji' => self::DEFS['ngv_done'][1], 'expected' => $r['end']];
        return $out;
    }

    /**
     * The cohort wall: the last $days of vanguards' milestones (first name
     * only), and birthdays today of those who chose to share them.
     */
    public static function wall(int $days = 7, ?string $asOf = null, int $max = 30): array
    {
        self::ensure();
        $today = $asOf ?: self::day();
        $ngv = [];
        if (class_exists('NgvDb')) {
            try { foreach (NgvDb::pdo()->query("SELECT member_id FROM ngv_participants WHERE status IN ('active', 'completed')")->fetchAll(PDO::FETCH_COLUMN) as $m) $ngv[(int) $m] = true; }
            catch (Throwable $e) {}
        }
        if (!$ngv) return [];
        $out = [];
        $st = Database::pdo()->prepare("SELECT m.user_id, m.mkey, m.reached_on, u.name FROM member_milestones m JOIN lms_users u ON u.id = m.user_id
                                        WHERE m.reached_on >= ? AND m.reached_on <= ? AND m.told_at <> 'quiet' AND u.status = 'active' ORDER BY m.reached_on DESC, m.id DESC LIMIT 300");
        $st->execute([self::addDays($today, -$days), $today]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            if (!isset($ngv[(int) $r['user_id']]) || str_starts_with((string) $r['mkey'], 'member_y')) continue;
            [$l, $e] = self::label((string) $r['mkey']);
            $out[] = ['who' => trim(explode(' ', trim((string) $r['name']))[0]), 'label' => $l, 'emoji' => $e, 'on' => (string) $r['reached_on'], 'uid' => (int) $r['user_id']];
        }
        if (class_exists('Birthdays') && class_exists('Prefs')) {
            foreach (Birthdays::on($today) as $b) {
                if (!isset($ngv[(int) $b['id']]) || Prefs::get((int) $b['id'], self::PREF_BIRTHDAY, '') !== '1') continue;
                array_unshift($out, ['who' => trim(explode(' ', trim((string) $b['name']))[0]), 'label' => 'Birthday today', 'emoji' => '🎂', 'on' => $today, 'uid' => (int) $b['id']]);
            }
        }
        return array_slice($out, 0, $max);
    }

    /** For staff: NGV birthdays and programme milestones in the next $days. */
    public static function upcomingForStaff(int $days = 7, ?string $asOf = null): array
    {
        $today = $asOf ?: self::day();
        $out = [];
        if (!class_exists('NgvDb')) return [];
        try { $parts = NgvDb::pdo()->query("SELECT * FROM ngv_participants WHERE status = 'active' ORDER BY member_id LIMIT 3000")->fetchAll(PDO::FETCH_ASSOC) ?: []; }
        catch (Throwable $e) { return []; }
        $horizon = self::addDays($today, $days);
        foreach ($parts as $p) {
            $uid = (int) $p['member_id'];
            if (class_exists('Birthdays') && ($b = Birthdays::of($uid))) {
                for ($i = 0; $i <= $days; $i++) {
                    $d = self::addDays($today, $i);
                    if (Birthdays::matches($b['birthday'], $d)) { $out[] = ['uid' => $uid, 'name' => (string) ($p['name'] ?? ''), 'what' => 'Birthday', 'emoji' => '🎂', 'on' => $d]; break; }
                }
            }
            foreach (self::ahead($p, $today) as $a) {
                if ($a['expected'] <= $horizon) $out[] = ['uid' => $uid, 'name' => (string) ($p['name'] ?? ''), 'what' => $a['label'], 'emoji' => $a['emoji'], 'on' => $a['expected']];
            }
        }
        usort($out, static fn($a, $b) => strcmp($a['on'], $b['on']) ?: strcmp($a['name'], $b['name']));
        return $out;
    }
}
