<?php
/**
 * lib/EngageLibrary.php — reads lib/engage_messages.php: which season a day is in,
 * which declaration suits it, and filling the queue from the library.
 *
 *   season($day, $diaspora)   the season in force (highest priority wins), or null
 *   suggest($day, $diaspora)  the line for that day: seasonal first, else the
 *                              evergreen line least used lately, spread across the ethos
 *   fill($days, $by)          drafts for the coming days that have nothing scheduled;
 *                              a second person approves them as usual (lib/Engage.php)
 *   fallback($day)            the line for a day nobody filled, when the reserve is empty
 *   motto($day)               the motto under the greeting on Today: a new one each day,
 *                              in turn, so none repeats until the list has gone round
 *
 * Pure apart from fill() and the usage count it reads; the test walks every season.
 */
declare(strict_types=1);

final class EngageLibrary
{
    /**
     * How a season dresses the email: the top band's colour, the small line above the heading,
     * and the banner, when one has been made (assets/engage/seasons/<key>.jpg or .png, 1200×400,
     * see docs/member-messages.md for the image prompt). No banner file: the colour band alone.
     * A third element is the banner's alt text when words are drawn into the image.
     */
    public const THEMES = [
        'new_year'       => ['#C8A24A', 'A new year'],
        'bhm_us'         => ['#7A3B2E', 'Black History Month'],
        'bhm_uk'         => ['#7A3B2E', 'Black History Month'],
        'ramadan'        => ['#2F5D50', 'Ramadan'],
        'eid_fitr'       => ['#2F7A5A', 'Eid al-Fitr'],
        'eid_adha'       => ['#2F7A5A', 'Eid al-Adha'],
        'easter'         => ['#8E6FB5', 'Easter'],
        'workers_day'    => ['#B5482E', 'Workers’ Day'],
        'africa_day'     => ['#1F7A3F', 'Africa Day'],
        'childrens_day'  => ['#E0782F', 'Children’s Day'],
        'democracy_day'  => ['#008751', 'Democracy Day'],
        'youth_day'      => ['#D9533C', 'International Youth Day'],
        'back_to_school' => ['#2D5C9A', 'Back to school'],
        'independence'   => ['#008751', 'Independence Day'],
        'christmas'      => ['#B3261E', 'Christmas', 'Season’s greetings: Merry Christmas. Thank you for showing up this year. From all of us at Afrovanguard.'],
        'year_end'       => ['#8A6406', 'Year-end reflection'],
    ];

    /** The email dressing for a season key: ['accent', 'eyebrow', 'banner' (absolute URL or '')], or [] for none. */
    public static function theme(string $key): array
    {
        if (!isset(self::THEMES[$key])) return [];
        [$accent, $eyebrow] = self::THEMES[$key];
        $alt = self::THEMES[$key][2] ?? $eyebrow;   // a banner with words in it says them in its alt text
        $banner = '';
        $root = defined('AV_ROOT') ? AV_ROOT : dirname(__DIR__);
        foreach (['jpg', 'png', 'webp'] as $ext) {
            if (is_file($root . '/assets/engage/seasons/' . $key . '.' . $ext)) { $banner = (defined('SITE_URL') ? rtrim(SITE_URL, '/') : '') . '/assets/engage/seasons/' . $key . '.' . $ext; break; }
        }
        return ['accent' => $accent, 'eyebrow' => $eyebrow, 'banner' => $banner, 'alt' => $alt];
    }

    private static ?array $lib = null;

    public static function lib(): array
    {
        return self::$lib ??= (array) require __DIR__ . '/engage_messages.php';
    }

    /** First day and length of a moving season in a year, or null. */
    public static function movingWindow(string $key, int $year): ?array
    {
        if ($key === 'easter') {
            if (!function_exists('easter_days')) {
                /* Meeus/Jones/Butcher Gregorian algorithm, so no calendar extension is needed. */
                $a = $year % 19; $b = intdiv($year, 100); $c = $year % 100; $d = intdiv($b, 4); $e = $b % 4;
                $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3); $h = (19 * $a + $b - $d - $g + 15) % 30;
                $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
                $month = intdiv($h + $l - 7 * $m + 114, 31); $day = (($h + $l - 7 * $m + 114) % 31) + 1;
                $sun = sprintf('%04d-%02d-%02d', $year, $month, $day);
            } else {
                $sun = (new DateTimeImmutable("$year-03-21"))->modify('+' . easter_days($year) . ' days')->format('Y-m-d');
            }
            /* Good Friday to Easter Monday. */
            return [(new DateTimeImmutable($sun))->modify('-2 days')->format('Y-m-d'), 4];
        }
        $over = self::overrides();
        if (isset($over[$key][$year])) return $over[$key][$year];
        $t = self::lib()['moving'][$key][$year] ?? null;
        return $t ? [(string) $t[0], (int) $t[1]] : null;
    }

    /** Dates the team corrected in the Studio (an Eid announced a day later), from app_meta. */
    public static function overrides(): array
    {
        try { $j = json_decode((string) Database::metaGet('engage_moving_dates'), true); } catch (Throwable $e) { $j = null; }
        $out = [];
        foreach ((array) $j as $k => $years) foreach ((array) $years as $y => $w) {
            if (is_array($w) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($w[0] ?? '')) && (int) ($w[1] ?? 0) > 0) $out[(string) $k][(int) $y] = [(string) $w[0], (int) $w[1]];
        }
        return $out;
    }

    /** Correct a moving date for one year. */
    public static function setMoving(string $key, int $year, string $start, int $days, string $by): array
    {
        if (!isset(self::lib()['moving'][$key])) return ['ok' => false, 'error' => 'Only Ramadan and the two Eids move by announcement.'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || (int) substr($start, 0, 4) !== $year) return ['ok' => false, 'error' => 'The first day is a date in that year, like ' . $year . '-03-20.'];
        if ($days < 1 || $days > 31) return ['ok' => false, 'error' => 'The season lasts between 1 and 31 days.'];
        $o = self::overrides(); $o[$key][$year] = [$start, $days];
        Database::metaSet('engage_moving_dates', (string) json_encode($o));
        if (class_exists('AdminAudit')) AdminAudit::log('engage', 'season.date', $key . ' ' . $year, $start . ' for ' . $days . ' days', null, $by);
        return ['ok' => true];
    }

    private static function inMd(string $md, array $win): bool
    {
        [$from, $to] = $win;
        return $from <= $to ? ($md >= $from && $md <= $to) : ($md >= $from || $md <= $to);   // a window may wrap the year end
    }

    /** The season in force on a day (Y-m-d), the highest priority if several overlap. */
    public static function season(string $day, bool $diaspora = false): ?array
    {
        $md = substr($day, 5, 5); $year = (int) substr($day, 0, 4);
        $best = null;
        foreach (self::lib()['seasons'] as $key => $s) {
            if (($s['audience'] ?? 'all') === 'diaspora' && !$diaspora) continue;
            $on = false;
            if (isset($s['md'])) $on = self::inMd($md, $s['md']);
            elseif (isset($s['moving'])) {
                foreach ([$year, $year - 1] as $y) {   // a window that began last year (Ramadan across New Year)
                    $w = self::movingWindow((string) $s['moving'], $y);
                    if ($w && $day >= $w[0] && $day <= (new DateTimeImmutable($w[0]))->modify('+' . ($w[1] - 1) . ' days')->format('Y-m-d')) { $on = true; break; }
                }
            }
            if ($on && (!$best || (int) $s['priority'] > (int) $best['priority'])) $best = ['key' => $key] + $s;
        }
        return $best;
    }

    /** All seasons a day falls in, for the Studio's calendar view. */
    public static function upcoming(string $from, int $days = 60): array
    {
        $out = []; $d = new DateTimeImmutable($from); $last = null;
        for ($i = 0; $i < $days; $i++, $d = $d->modify('+1 day')) {
            $s = self::season($d->format('Y-m-d'));
            $k = $s['key'] ?? '';
            if ($k !== $last && $k !== '') $out[] = ['key' => $k, 'label' => $s['label'], 'from' => $d->format('Y-m-d')];
            $last = $k;
        }
        return $out;
    }

    /** How often each library line has gone out (by exact text), so rotation favours the least used. */
    private static function usage(): array
    {
        try {
            $rows = Database::pdo()->query("SELECT body, COUNT(*) AS n FROM engage_affirmations WHERE status <> 'retired' GROUP BY body")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return []; }
        $u = [];
        foreach ($rows as $r) $u[(string) $r['body']] = (int) $r['n'];
        return $u;
    }

    /**
     * The library line for a day: the season's line (rotating within the season by day),
     * else the evergreen line used least, rotating across the ethos tags.
     * @return array{body:string, tag:string, season:string}
     */
    public static function suggest(string $day, bool $diaspora = false, array $exclude = []): array
    {
        $lib = self::lib();
        $s = self::season($day, $diaspora);
        $seed = crc32($day);
        if ($s) {
            $lines = array_values(array_diff($s['lines'], $exclude));
            if ($lines) return ['body' => $lines[$seed % count($lines)], 'tag' => 'season:' . $s['key'], 'season' => (string) $s['label']];
        }
        $use = self::usage();
        $pool = array_values(array_filter($lib['evergreen'], static fn($e) => !in_array($e[1], $exclude, true)));
        if (!$pool) $pool = $lib['evergreen'];
        usort($pool, static function ($a, $b) use ($use, $seed) {
            $d = ($use[$a[1]] ?? 0) <=> ($use[$b[1]] ?? 0);
            return $d !== 0 ? $d : (crc32($a[1] . $seed) <=> crc32($b[1] . $seed));
        });
        return ['body' => $pool[0][1], 'tag' => $pool[0][0], 'season' => ''];
    }

    /** The line for a day nobody filled and the reserve could not cover. */
    public static function fallback(string $day): string
    {
        return self::suggest($day)['body'];
    }

    /** The motto for a day (Y-m-d): the list in turn, counted in days from 1970-01-01. */
    public static function motto(string $day): string
    {
        $list = array_values((array) (self::lib()['mottos'] ?? []));
        if (!$list) return 'Your life is becoming the evidence of your leadership.';
        $n = intdiv((int) (new DateTimeImmutable($day . ' 12:00:00', new DateTimeZone('UTC')))->format('U'), 86400);
        return (string) $list[$n % count($list)];
    }

    /**
     * Drafts for each of the next $days days (from tomorrow) that has nothing scheduled.
     * Never two identical declarations in one fill; never a draft for a day that has one.
     */
    public static function fill(int $days, string $by): array
    {
        Engage::ensure();
        $db = Database::pdo();
        $days = max(1, min(60, $days));
        $start = new DateTimeImmutable(Engage::hqToday(), new DateTimeZone(Engage::HQ_TZ));
        $taken = [];
        $st = $db->prepare("SELECT publish_on FROM engage_affirmations WHERE status IN ('draft','approved') AND publish_on >= ?");
        $st->execute([$start->format('Y-m-d')]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $d) $taken[(string) $d] = true;
        $made = []; $used = [];
        for ($i = 1; $i <= $days; $i++) {
            $day = $start->modify("+$i day")->format('Y-m-d');
            if (isset($taken[$day])) continue;
            $s = self::suggest($day, false, $used);
            $r = Engage::addAffirmation($s['body'], $day, '', $by);
            if (!empty($r['ok'])) { $made[] = ['day' => $day, 'season' => $s['season'], 'id' => $r['affirmation']['id']]; $used[] = $s['body']; }
        }
        return ['ok' => true, 'made' => $made];
    }
}
