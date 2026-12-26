<?php
/**
 * lib/EngagementBoard.php — every member's engagement on the portal, on one board (ADR 0131).
 *
 *   journey   which of the twelve steps they have done (MemberJourney::done: each step is
 *             proven by a record, never ticked), and the next one;
 *   use       days on the site and pages in the last 30 days, and when they were last seen
 *             (MemberVisits), falling back to the last sign-in;
 *   standing  active (seen within 30 days), quiet (31–90), gone quiet (over 90), never.
 *
 * Reads only. It ranks nobody by a score: the list is sorted by plain counts, and the
 * per-step totals show where members stall. Members are active accounts that count as
 * members (LmsAuth::isOrgMember): verified, or a member role or above.
 */
declare(strict_types=1);

final class EngagementBoard
{
    public const ACTIVE_DAYS = 30;
    public const QUIET_DAYS = 90;
    public const STANDINGS = ['active' => 'Active', 'quiet' => 'Quiet', 'gone' => 'Gone quiet', 'never' => 'Never seen'];
    public const SORTS = ['nudge', 'steps', 'recent', 'days', 'name'];

    /** Test seam: the steps a member has done, in place of MemberJourney::done. */
    public static ?Closure $stepsFor = null;
    /** Test seam: today, Y-m-d. */
    public static ?string $today = null;

    /**
     * $f: centre, level, standing (a STANDINGS key), q (part of a name), sort (SORTS).
     * Returns ['rows' => [...], 'totals' => [...], 'steps' => [[key, label, done]], 'centres' => [...]].
     */
    public static function board(array $f = []): array
    {
        $pdo = Database::pdo();
        if (class_exists('MemberVisits')) MemberVisits::ensure();
        $today = self::$today ?? (class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d'));
        $since = (new DateTimeImmutable($today))->modify('-29 days')->format('Y-m-d');

        $users = $pdo->query("SELECT u.*, p.centre AS p_centre FROM lms_users u LEFT JOIN member_profiles p ON p.user_id = u.id
            WHERE (u.status = 'active' OR u.status IS NULL OR u.status = '') ORDER BY u.name, u.id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $use = [];
        try {
            $st = $pdo->prepare('SELECT user_id, MAX(last_at) AS seen, SUM(CASE WHEN day >= ? THEN 1 ELSE 0 END) AS days, SUM(CASE WHEN day >= ? THEN hits ELSE 0 END) AS pages FROM member_visits GROUP BY user_id');
            $st->execute([$since, $since]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $use[(int) $r['user_id']] = $r;
        } catch (Throwable $e) {}

        $keys = array_keys(MemberJourney::STEPS);
        $stepCount = array_fill_keys($keys, 0);
        $rows = []; $centres = [];
        $want = static fn(string $k): string => trim((string) ($f[$k] ?? ''));
        foreach ($users as $u) {
            if (!class_exists('LmsAuth') || !LmsAuth::isOrgMember($u)) continue;
            $id = (int) $u['id'];
            $centre = trim((string) ($u['p_centre'] ?? ''));
            if ($centre !== '') $centres[$centre] = true;
            $seen = (string) ($use[$id]['seen'] ?? '');
            if ($seen === '') $seen = (string) ($u['last_login'] ?? '');
            $standing = self::standing($seen, $today);
            $level = Levels::of($id);
            $done = self::$stepsFor ? (self::$stepsFor)($id) : MemberJourney::done($id);
            $n = 0; $next = '';
            foreach ($keys as $k) {
                if (!empty($done[$k])) { $n++; $stepCount[$k]++; }
                elseif ($next === '') $next = $k;
            }
            $rows[] = ['id' => $id, 'name' => (string) $u['name'], 'centre' => $centre, 'level' => $level, 'level_label' => Levels::labelOf($level),
                'standing' => $standing, 'last_seen' => substr($seen, 0, 16), 'days_30' => (int) ($use[$id]['days'] ?? 0), 'pages_30' => (int) ($use[$id]['pages'] ?? 0),
                'steps_done' => $n, 'steps' => array_map(static fn($k) => !empty($done[$k]), array_combine($keys, $keys)),
                'next' => $next, 'next_label' => $next !== '' ? (string) MemberJourney::STEPS[$next][0] : ''];
        }

        /* The totals are for every member; the filters choose the rows. */
        $totals = ['members' => count($rows), 'active' => 0, 'quiet' => 0, 'gone' => 0, 'never' => 0, 'all_steps' => 0, 'no_steps' => 0, 'avg_steps' => 0.0];
        foreach ($rows as $r) {
            $totals[$r['standing']]++;
            if ($r['steps_done'] === count($keys)) $totals['all_steps']++;
            if ($r['steps_done'] === 0) $totals['no_steps']++;
        }
        $totals['avg_steps'] = $rows ? round(array_sum(array_column($rows, 'steps_done')) / count($rows), 1) : 0.0;
        $steps = array_map(static fn($k) => ['key' => $k, 'label' => (string) MemberJourney::STEPS[$k][0], 'proof' => (string) (MemberJourney::STEPS[$k][4] ?? ''), 'done' => $stepCount[$k]], $keys);

        $q = mb_strtolower($want('q'));
        $rows = array_values(array_filter($rows, static fn($r) =>
            ($want('centre') === '' || $r['centre'] === $want('centre'))
            && ($want('level') === '' || $r['level'] === $want('level'))
            && ($want('standing') === '' || $r['standing'] === $want('standing'))
            && ($want('step') === '' || (isset($r['steps'][$want('step')]) && !$r['steps'][$want('step')]))
            && ($q === '' || str_contains(mb_strtolower($r['name']), $q))));
        $sort = in_array($want('sort'), self::SORTS, true) ? $want('sort') : 'nudge';
        $rank = array_flip(array_keys(self::STANDINGS));
        usort($rows, static function ($a, $b) use ($sort, $rank) {
            return match ($sort) {
                /* Who needs a nudge: members who come but are stuck first, then the quiet, fewest steps first. */
                'nudge'  => [$rank[$a['standing']], $a['steps_done'], $a['name']] <=> [$rank[$b['standing']], $b['steps_done'], $b['name']],
                'steps'  => [$b['steps_done'], $a['name']] <=> [$a['steps_done'], $b['name']],
                'recent' => [$b['last_seen'], $a['name']] <=> [$a['last_seen'], $b['name']],
                'days'   => [$b['days_30'], $a['name']] <=> [$a['days_30'], $b['name']],
                default  => [mb_strtolower($a['name']), $a['id']] <=> [mb_strtolower($b['name']), $b['id']],
            };
        });
        $centres = array_keys($centres); sort($centres);
        return ['rows' => $rows, 'totals' => $totals, 'steps' => $steps, 'centres' => $centres, 'today' => $today];
    }

    /** active / quiet / gone / never, from the last time seen (Y-m-d H:i:s or Y-m-d) and today. */
    public static function standing(string $seen, string $today): string
    {
        if ($seen === '') return 'never';
        $t = strtotime(substr($seen, 0, 10) . ' UTC'); $n = strtotime($today . ' UTC');
        if ($t === false || $n === false) return 'never';
        $days = (int) floor(($n - $t) / 86400);
        return $days <= self::ACTIVE_DAYS ? 'active' : ($days <= self::QUIET_DAYS ? 'quiet' : 'gone');
    }

    /** The filtered board as CSV, one column per step. A name cannot run as a spreadsheet formula. */
    public static function csv(array $f = []): string
    {
        $b = self::board($f);
        $h = fopen('php://temp', 'w+');
        fputcsv($h, array_merge(['Name', 'Centre', 'Level', 'Standing', 'Last seen', 'Days on the site (30 days)', 'Pages (30 days)', 'Steps done (of ' . count($b['steps']) . ')', 'Next step'],
            array_column($b['steps'], 'label')));
        $safe = static fn($v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v;
        foreach ($b['rows'] as $r) {
            fputcsv($h, array_map($safe, array_merge([$r['name'], $r['centre'], $r['level_label'], self::STANDINGS[$r['standing']], $r['last_seen'] ?: 'Never', $r['days_30'], $r['pages_30'], $r['steps_done'], $r['next_label'] ?: 'All done'],
                array_map(static fn($d) => $d ? 'Yes' : 'No', array_values($r['steps'])))));
        }
        rewind($h); $out = (string) stream_get_contents($h); fclose($h);
        return $out;
    }
}
