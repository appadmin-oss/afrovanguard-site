<?php
/**
 * lib/TaskCalendar.php — dates for tasks that people can actually meet (ADR 0080).
 *
 * The planner used to turn "days from today" into a date and stop there: a
 * task could fall due on a Sunday, on a holiday the gate knows about, on a
 * day its holder said they cannot give time, or the day after they come back
 * from leave. This file holds what Afrovanguard's calendar says about a date
 * and moves a due date to the first day that works:
 *
 *   working day   one of the programme days (gate.programme_days, Monday to
 *                 Friday by default) and not one of the holidays
 *                 (gate.holidays). Both are the rules the gate already uses.
 *   their days    the days the holder said they can give time
 *                 (lib/MemberDetails.php), when they said
 *   away          nothing falls due while they are away (TaskLedger)
 *   size          an S task is due no sooner than the next working day, an M
 *                 no sooner than two days out, an L no sooner than four
 *   far           nothing is set more than MAX_DAYS out
 *
 * context() writes the calendar for the planner's prompt: holidays, the
 * programme session on now and when it ends, project dates and events in
 * the weeks ahead, so the model plans around them instead of guessing.
 */
declare(strict_types=1);

final class TaskCalendar
{
    public const MAX_DAYS = 120;
    /** Earliest due date, in days from today, by size. */
    public const MIN_DAYS = ['S' => 1, 'M' => 2, 'L' => 4, '' => 1];
    /** When the planner gives no usable date. */
    public const DEFAULT_DAYS = ['S' => 3, 'M' => 6, 'L' => 12, '' => 6];

    /** @var array{days?:string[], holidays?:string[]} */
    private static array $rules = [];

    /** For tests: forget the cached calendar rules. */
    public static function forget(): void { self::$rules = []; }

    /** @return string[] three-letter days people are expected in */
    public static function workDays(): array
    {
        if (!isset(self::$rules['days'])) {
            $d = class_exists('GateAttendance') ? GateAttendance::programmeDays() : [];
            self::$rules['days'] = $d ?: ['mon', 'tue', 'wed', 'thu', 'fri'];
        }
        return self::$rules['days'];
    }

    /** @return string[] YYYY-MM-DD */
    public static function holidays(): array
    {
        if (!isset(self::$rules['holidays'])) self::$rules['holidays'] = class_exists('GateAttendance') ? GateAttendance::holidays() : [];
        return self::$rules['holidays'];
    }

    public static function isWorkingDay(string $day): bool
    {
        $t = strtotime($day . 'T12:00:00Z');
        if ($t === false || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) return false;
        return in_array(strtolower(gmdate('D', $t)), self::workDays(), true) && !in_array($day, self::holidays(), true);
    }

    /** The days a member said they can give time, three-letter; [] when they did not say. */
    public static function memberDays(int $uid): array
    {
        if ($uid <= 0 || !class_exists('MemberDetails')) return [];
        try { $d = MemberDetails::of($uid); } catch (Throwable $e) { return []; }
        return empty($d['consented']) ? [] : array_values(array_intersect((array) ($d['days'] ?? []), MemberDetails::DAYS));
    }

    /** The first day on or after $day that is a working day and, when they said, one of their days. */
    public static function nextWorkingDay(string $day, array $theirDays = []): string
    {
        $t = strtotime($day . 'T12:00:00Z');
        if ($t === false) return $day;
        $fallback = '';
        for ($i = 0; $i < 28; $i++) {
            $d = gmdate('Y-m-d', $t + $i * 86400);
            if (!self::isWorkingDay($d)) continue;
            if ($fallback === '') $fallback = $d;
            if (!$theirDays || in_array(strtolower(gmdate('D', $t + $i * 86400)), $theirDays, true)) return $d;
        }
        /* Their days never meet a working day in four weeks: the first working day will do. */
        return $fallback !== '' ? $fallback : $day;
    }

    /**
     * A due date that works: from what was proposed (YYYY-MM-DD, or '' for none), the
     * task's size and who holds it. Never before the size allows, never past MAX_DAYS,
     * never while they are away, always on a working day (and one of theirs).
     */
    public static function due(string $proposed, string $today, string $size = '', int $holder = 0): string
    {
        $size = strtoupper(trim($size));
        if (!isset(self::MIN_DAYS[$size])) $size = '';
        $base = strtotime($today . 'T12:00:00Z') ?: time();
        $min = gmdate('Y-m-d', $base + self::MIN_DAYS[$size] * 86400);
        $max = gmdate('Y-m-d', $base + self::MAX_DAYS * 86400);
        $due = preg_match('/^\d{4}-\d{2}-\d{2}$/', $proposed) ? $proposed : gmdate('Y-m-d', $base + self::DEFAULT_DAYS[$size] * 86400);
        if ($due < $min) $due = $min;
        if ($due > $max) $due = $max;
        if ($holder > 0 && class_exists('TaskLedger')) {
            $away = TaskLedger::awayUntil($holder);
            if ($away !== '' && $away >= $due) $due = gmdate('Y-m-d', (strtotime($away . 'T12:00:00Z') ?: $base) + 86400);
        }
        return self::nextWorkingDay($due, self::memberDays($holder));
    }

    /** The same, from "days from today". */
    public static function dueInDays(int $days, string $today, string $size = '', int $holder = 0): string
    {
        $base = strtotime($today . 'T12:00:00Z') ?: time();
        return self::due($days > 0 && $days <= 400 ? gmdate('Y-m-d', $base + $days * 86400) : '', $today, $size, $holder);
    }

    /**
     * What the planner should know about the weeks ahead, as prompt lines: working days,
     * holidays, the programme session and when it ends, project dates and events.
     */
    public static function context(string $today, int $days = 60): string
    {
        $to = gmdate('Y-m-d', (strtotime($today . 'T12:00:00Z') ?: time()) + $days * 86400);
        $lines = ['Working days: ' . implode(', ', array_map('ucfirst', self::workDays())) . '. Nothing is due on any other day.'];
        $hol = array_values(array_filter(self::holidays(), static fn($d) => $d >= $today && $d <= $to));
        if ($hol) $lines[] = 'Holidays (nothing due): ' . implode(', ', $hol) . '.';
        if (class_exists('EventsCalendar')) {
            foreach (array_slice(EventsCalendar::sessions($today, $to), 0, 3) as $s) {
                $lines[] = 'Programme session ' . $s['title'] . ': ' . $s['start_date'] . ' to ' . $s['end_date'] . '. Work that belongs to the session should be done before it ends.';
            }
        }
        foreach (self::projectDates($today, $to) as $p) {
            $lines[] = 'Project "' . $p['title'] . '"' . ($p['initiative'] !== '' ? ' (' . $p['initiative'] . ')' : '') . ': ' . $p['starts_on'] . ($p['ends_on'] !== '' && $p['ends_on'] !== $p['starts_on'] ? ' to ' . $p['ends_on'] : '') . '. Preparation must finish before it starts.';
        }
        foreach (self::events($today, $to) as $e) $lines[] = 'Event "' . $e['title'] . '" on ' . $e['day'] . '.';
        return "\n\nCALENDAR (today is " . $today . "):\n- " . implode("\n- ", array_slice($lines, 0, 16));
    }

    /** @return list<array{title:string, initiative:string, starts_on:string, ends_on:string}> */
    private static function projectDates(string $from, string $to): array
    {
        if (!class_exists('ProjectCalendar') || !Database::tableExists('work_projects')) return [];
        try {
            return array_slice(array_map(static fn($p) => ['title' => (string) $p['title'], 'initiative' => (string) $p['initiative'], 'starts_on' => (string) $p['starts_on'], 'ends_on' => (string) $p['ends_on']],
                ProjectCalendar::forRange(Database::pdo(), $from, $to, null)), 0, 6);
        } catch (Throwable $e) { return []; }
    }

    /** @return list<array{title:string, day:string}> */
    private static function events(string $from, string $to): array
    {
        if (!class_exists('SiteEvents')) return [];
        try {
            SiteEvents::ensure();
            $st = Database::pdo()->prepare("SELECT title, starts_at FROM av_site_events WHERE status = 'published' AND substr(starts_at, 1, 10) >= ? AND substr(starts_at, 1, 10) <= ? ORDER BY starts_at LIMIT 6");
            $st->execute([$from, $to]);
            return array_map(static fn($r) => ['title' => (string) $r['title'], 'day' => substr((string) $r['starts_at'], 0, 10)], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        } catch (Throwable $e) { return []; }
    }

    /**
     * Projects starting in [$from, $to] that touch this member: they are on the project's
     * people, or it sits under a volunteer project they serve. For Nudges::projectsAhead.
     * @return list<array{id:int, title:string, starts_on:string, location:string}>
     */
    public static function projectsFor(int $uid, string $from, string $to): array
    {
        if ($uid <= 0 || !Database::tableExists('work_projects')) return [];
        try {
            $sql = "SELECT DISTINCT p.id, p.title, p.starts_on, p.location FROM work_projects p
                    WHERE p.status <> 'archived' AND p.starts_on >= ? AND p.starts_on <= ?
                      AND (EXISTS (SELECT 1 FROM work_project_people w WHERE w.project_id = p.id AND w.user_id = ?)"
                 . (Database::tableExists('vol_assignments') ? " OR EXISTS (SELECT 1 FROM vol_assignments a WHERE a.project_id = p.parent_id AND a.user_id = ? AND a.status = 'active')" : '')
                 . ') ORDER BY p.starts_on, p.id';
            $st = Database::pdo()->prepare($sql);
            $st->execute(Database::tableExists('vol_assignments') ? [$from, $to, $uid, $uid] : [$from, $to, $uid]);
            return array_map(static fn($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'starts_on' => (string) $r['starts_on'], 'location' => (string) $r['location']], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        } catch (Throwable $e) { return []; }
    }
}
