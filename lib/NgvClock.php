<?php
/**
 * lib/NgvClock.php — how long somebody has actually been on NGV, and when
 * their programme really ends.
 *
 * NGV is twelve months ON the programme, not twelve calendar months from the
 * day somebody enrolled. Time a vanguard was not on it does not count, and the
 * end moves out by that much:
 *
 *   paused / withdrawn   their NGV status (ngv_status_log), however it got there
 *   suspended            an account suspension case (av_sanctions) for the days
 *                        it was in force, an account suspended outside a case
 *                        (logged as 'suspended' when the desk suspends a
 *                        participant), and a Quest suspension week
 *   away without word    a run of unexcused absences on programme days that
 *                        spans ABSENCE_RUN_DAYS or more: a missed day here and
 *                        there is the register's business (a fine), not the
 *                        clock's; disappearing for weeks is time not on it
 *   leave                approved leave counts as time on the programme on the
 *                        terms agreed when it was approved (LEAVE_KINDS):
 *                          allowance  up to the kind's yearly allowance counts,
 *                                     the rest is added to the end
 *                          all        all of it counts (agreed exception)
 *                          none       the place is held; all of it is added
 *
 * A suspension is never forgiven by leave: on a suspended day the leave is
 * moot. Approved leave that has not started yet already moves the projected
 * end, so a vanguard going on academic leave knows their new end date the day
 * it is approved.
 *
 * Money is not this file's business. Fees still run on the standard year
 * (NgvMember::programmeEnd), so time added for a suspension never adds a
 * charge. This decides when the PROGRAMME is complete.
 */
declare(strict_types=1);

final class NgvClock
{
    /** Consecutive unexcused absences spanning this many calendar days or more stop the clock. */
    public const ABSENCE_RUN_DAYS = 14;
    /** Days with no mark are not programme days; a run of absences survives a gap up to this long (a week), and breaks after. */
    public const RUN_GAP_DAYS = 8;

    /**
     * Kinds of leave, with the agreed defaults.
     *   counted   days a programme year that count as time on the programme
     *   max       the longest one request may be (calendar days)
     *   ahead     how far ahead it may be asked for (days)
     *   evidence  what the office will want to see
     */
    public const LEAVE_KINDS = [
        'personal' => ['label' => 'Personal',                         'counted' => 10, 'max' => 31,  'ahead' => 90,  'evidence' => ''],
        'family'   => ['label' => 'Family or bereavement',            'counted' => 10, 'max' => 31,  'ahead' => 90,  'evidence' => ''],
        'medical'  => ['label' => 'Medical',                          'counted' => 21, 'max' => 60,  'ahead' => 90,  'evidence' => 'A doctor’s or hospital note'],
        'academic' => ['label' => 'Academic (exams, school term, IT)', 'counted' => 28, 'max' => 120, 'ahead' => 180, 'evidence' => 'A letter or timetable from your school'],
        'other'    => ['label' => 'Other',                            'counted' => 0,  'max' => 31,  'ahead' => 90,  'evidence' => ''],
    ];
    public const TERMS = ['allowance' => 'Within the yearly allowance', 'all' => 'Counts in full (agreed)', 'none' => 'Place held — time added to the end'];

    public const REASONS = ['paused' => 'Paused', 'withdrawn' => 'Withdrawn', 'suspended' => 'Suspended',
                            'absent' => 'Away without word', 'leave' => 'Leave beyond what counts'];

    /* ── dates ── */
    private static function today(): string { return function_exists('av_today_tz') ? av_today_tz() : gmdate('Y-m-d'); }
    public static function addDays(string $d, int $n): string { return gmdate('Y-m-d', (int) strtotime($d . ' 00:00:00 UTC ' . ($n >= 0 ? '+' : '') . $n . ' days')); }
    public static function daysFrom(string $a, string $b): int { return (int) round((strtotime($b . ' 00:00:00 UTC') - strtotime($a . ' 00:00:00 UTC')) / 86400); }
    private static function valid(string $d): string { $d = substr(trim($d), 0, 10); return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : ''; }

    /** Mark every day from $from to $to (inclusive) in $set with $why, inside [$lo, $hi]. */
    private static function mark(array &$set, string $from, string $to, string $why, string $lo, string $hi): void
    {
        if ($from < $lo) $from = $lo;
        if ($to > $hi) $to = $hi;
        for ($d = $from, $i = 0; $d <= $to && $i < 2000; $d = self::addDays($d, 1), $i++) if (!isset($set[$d])) $set[$d] = $why;
    }

    /* ── the sources ── */

    /** Non-active stretches of the NGV status history, as [from, to, why]. 'completed' ends the record. */
    private static function statusStops(int $mid, string $hi): array
    {
        $out = [];
        try {
            $st = NgvDb::pdo()->prepare('SELECT status, since FROM ngv_status_log WHERE member_id = ? ORDER BY since, id');
            $st->execute([$mid]);
            $log = $st->fetchAll() ?: [];
        } catch (Throwable $e) { return []; }
        $n = count($log);
        for ($i = 0; $i < $n; $i++) {
            $s = (string) $log[$i]['status'];
            if (!in_array($s, ['paused', 'withdrawn', 'suspended'], true)) continue;
            $from = self::valid((string) $log[$i]['since']);
            if ($from === '') continue;
            $to = $hi;
            for ($j = $i + 1; $j < $n; $j++) {
                if ((string) $log[$j]['status'] !== $s) { $to = self::addDays((string) $log[$j]['since'], -1); break; }
            }
            if ($to >= $from) $out[] = [$from, $to, $s];
        }
        return $out;
    }

    /**
     * Account suspension cases. Returns [stops, forgiven]:
     *   stops     [from, to, 'suspended'] for a case in force on an account that is
     *             suspended NOW (one that pre-dates the status log; once the desk
     *             suspends and reactivates, ngv_status_log holds both ends)
     *   forgiven  [from, to] windows of cases rejected, withdrawn or overturned on
     *             appeal: a suspension that was never deserved costs no time, so a
     *             'suspended' stretch of the status log inside one is dropped
     */
    private static function sanctionWindows(int $mid, string $hi): array
    {
        if (!class_exists('Sanctions')) return [[], []];
        $stops = []; $forgiven = [];
        try {
            Sanctions::ensure();
            $st = Database::pdo()->prepare("SELECT status, interim, appeal_status, created_at, decided_at, heard_at FROM av_sanctions WHERE kind = 'account_suspension' AND subject_id = ?");
            $st->execute([$mid]);
            $cases = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $u = Database::pdo()->prepare('SELECT status FROM lms_users WHERE id = ?');
            $u->execute([$mid]);
            $suspendedNow = (string) $u->fetchColumn() === 'suspended';
            foreach ($cases as $c) {
                $made = self::valid((string) $c['created_at']);
                if ((int) $c['interim'] === 1) $from = $made;
                elseif ((string) $c['status'] === 'confirmed') $from = self::valid((string) $c['decided_at']);
                else continue;
                if ($from === '') continue;
                $ended = '';
                if (in_array((string) $c['status'], ['rejected', 'withdrawn'], true)) $ended = self::valid((string) $c['decided_at']);
                elseif ((string) $c['appeal_status'] === 'overturned') $ended = self::valid((string) $c['heard_at']);
                if ($ended !== '') { $forgiven[] = [min($from, $made !== '' ? $made : $from), $ended]; continue; }
                if ($suspendedNow) $stops[] = [$from, $hi, 'suspended'];
            }
        } catch (Throwable $e) { error_log('[ngvclock] sanctions: ' . $e->getMessage()); }
        return [$stops, $forgiven];
    }

    /** Register marks: days the gate recorded as a suspension (account or Quest), and long unexcused runs. */
    private static function registerStops(int $mid, string $lo, string $hi): array
    {
        if (!class_exists('GateAttendance')) return [];
        $out = [];
        try {
            GateAttendance::ensure();
            $st = Database::pdo()->prepare('SELECT day, status, note FROM gate_attendance WHERE member_id = ? AND day >= ? AND day <= ? ORDER BY day');
            $st->execute([$mid, $lo, $hi]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) { return []; }
        $runFrom = ''; $runTo = '';
        $close = static function () use (&$runFrom, &$runTo, &$out): void {
            if ($runFrom !== '' && self::daysFrom($runFrom, $runTo) + 1 >= self::ABSENCE_RUN_DAYS) $out[] = [$runFrom, $runTo, 'absent'];
            $runFrom = $runTo = '';
        };
        foreach ($rows as $r) {
            $d = (string) $r['day']; $s = (string) $r['status']; $note = (string) $r['note'];
            if ($s === 'excused' && stripos($note, 'suspended from the quest') !== false) {
                /* A Quest suspension is a week: Monday to Sunday. */
                $dow = (int) gmdate('N', (int) strtotime($d . ' 00:00:00 UTC'));
                $out[] = [self::addDays($d, 1 - $dow), self::addDays($d, 7 - $dow), 'suspended'];
            } elseif ($s === 'excused' && stripos($note, 'account suspended') !== false) {
                $out[] = [$d, $d, 'account'];
            }
            if ($s === 'absent') {
                if ($runFrom !== '' && self::daysFrom($runTo, $d) > self::RUN_GAP_DAYS) $close();
                if ($runFrom === '') $runFrom = $d;
                $runTo = $d;
            }
            else $close();
        }
        $close();
        return $out;
    }

    /** Approved leave, one entry per request: [from, to, kind, terms]. */
    public static function leaves(int $mid, string $status = 'approved'): array
    {
        if (!class_exists('GateAttendance')) return [];
        try {
            GateAttendance::ensure();
            $st = Database::pdo()->prepare('SELECT * FROM gate_excuses WHERE member_id = ? AND status = ? ORDER BY day');
            $st->execute([$mid, $status]);
            $leaves = GateAttendance::asLeaves($st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        } catch (Throwable $e) { return []; }
        usort($leaves, static fn($a, $b) => strcmp((string) $a['from'], (string) $b['from']));
        return $leaves;
    }

    public static function kindOf(array $leave): string
    {
        $k = (string) ($leave['kind'] ?? '');
        return isset(self::LEAVE_KINDS[$k]) ? $k : 'personal';
    }

    /* ── the reading ── */

    /**
     * The whole picture for one participant.
     *
     * @return array{start:string,standardEnd:string,end:string,override:bool,away:array<string,int>,awayDays:int,
     *               leaveCounted:int,served:int,required:int,percent:int,daysLeft:int,elapsed:bool,now:string,
     *               completedOn:string,leave:?array}
     */
    public static function reading(array $p, ?string $asOf = null, array $extraLeaves = []): array
    {
        $today = $asOf ?: self::today();
        $mid = (int) ($p['member_id'] ?? 0);
        $start = class_exists('NgvLedger') ? NgvLedger::startDate($p) : self::valid((string) ($p['start_date'] ?? ''));
        $standard = NgvMember::programmeEnd(['start_date' => $start, 'created_at' => $p['created_at'] ?? '']);
        $own = self::valid((string) ($p['end_date'] ?? ''));
        $completedOn = '';
        if ((string) ($p['status'] ?? '') === 'completed') {
            try {
                $st = NgvDb::pdo()->prepare("SELECT since FROM ngv_status_log WHERE member_id = ? AND status = 'completed' ORDER BY id DESC LIMIT 1");
                $st->execute([$mid]); $completedOn = self::valid((string) $st->fetchColumn());
            } catch (Throwable $e) {}
        }
        $base = ['start' => $start, 'standardEnd' => $standard, 'end' => $own !== '' ? $own : $standard, 'override' => $own !== '',
                 'away' => [], 'awayDays' => 0, 'leaveCounted' => 0, 'served' => 0, 'required' => 0, 'percent' => 0,
                 'daysLeft' => 0, 'elapsed' => false, 'now' => '', 'completedOn' => $completedOn, 'leave' => null];
        if ($start === '' || $standard === '') return $base;
        $required = self::daysFrom($start, $standard);
        /* The record runs to today, or to the day they finished. */
        $upto = $completedOn !== '' && $completedOn < $today ? self::addDays($completedOn, -1) : self::addDays($today, -1);
        $horizon = self::addDays($standard, 800);   // far enough for any projection

        /* Days that do not count, by reason. Suspension first: leave cannot forgive it. */
        $hard = [];   // suspended — never forgiven
        $soft = [];   // paused, withdrawn, away without word — forgiven by counted leave
        [$caseStops, $forgiven] = self::sanctionWindows($mid, $upto);
        $suspendedNow = false;   // a suspension still running today
        foreach ($caseStops as [$f, $t, $w]) { self::mark($hard, $f, $t, $w, $start, $upto); $suspendedNow = true; }
        foreach (self::statusStops($mid, $upto) as [$f, $t, $w]) {
            if ($w === 'suspended') {
                foreach ($forgiven as [$gf, $gt]) if ($f >= $gf && $f <= $gt) continue 2;
                self::mark($hard, $f, $t, $w, $start, $upto);
                if ($t >= $upto) $suspendedNow = true;
            } else self::mark($soft, $f, $t, $w, $start, $upto);
        }
        foreach (self::registerStops($mid, $start, $upto) as [$f, $t, $w]) {
            if ($w === 'account') {
                foreach ($forgiven as [$gf, $gt]) if ($f >= $gf && $f <= $gt) continue 2;
                $w = 'suspended';
            }
            if ($w === 'suspended') self::mark($hard, $f, $t, $w, $start, $upto);
            else self::mark($soft, $f, $t, $w, $start, $upto);
        }

        /* Leave, on its agreed terms. The allowance is per kind per programme year. */
        $leaveStop = []; $leaveCount = []; $used = []; $current = null;
        foreach (array_merge(self::leaves($mid), $extraLeaves) as $L) {
            $kind = self::kindOf($L);
            $terms = (string) ($L['terms'] ?? '');
            if (!isset(self::TERMS[$terms])) $terms = 'allowance';
            if ((string) $L['from'] <= $today && (string) $L['to'] >= $today) $current = $L + ['kind' => $kind, 'terms' => $terms];
            for ($d = (string) $L['from'], $i = 0; $d <= (string) $L['to'] && $i < 400; $d = self::addDays($d, 1), $i++) {
                if ($d < $start || isset($hard[$d])) continue;
                $year = intdiv(max(0, self::daysFrom($start, $d)), 365);
                $k = $kind . ':' . $year;
                $counts = $terms === 'all' || ($terms === 'allowance' && ($used[$k] ?? 0) < (int) self::LEAVE_KINDS[$kind]['counted']);
                if ($counts) { $used[$k] = ($used[$k] ?? 0) + 1; $leaveCount[$d] = true; }
                else $leaveStop[$d] = 'leave';
            }
        }
        foreach ($leaveCount as $d => $_) unset($soft[$d]);           // counted leave forgives a pause or an absence run
        $stop = $hard + $soft;
        foreach ($leaveStop as $d => $w) if (!isset($stop[$d])) $stop[$d] = $w;

        /* The end: the standard end, moved out by every day that did not count
           before it — repeated, because moving the end can take in more of an
           approved future leave. A staff-set end_date is the end, as before. */
        $end = $standard;
        for ($i = 0; $i < 12; $i++) {
            $n = 0; foreach ($stop as $d => $_) if ($d < $end) $n++;
            $next = self::addDays($standard, $n);
            if ($next === $end) break;
            $end = $next;
        }
        if ($own !== '') $end = $own;

        $away = []; $awayToDate = 0;
        foreach ($stop as $d => $w) { if ($d <= $upto) { $away[$w] = ($away[$w] ?? 0) + 1; $awayToDate++; } }
        $last = min($upto, self::addDays($end, -1));
        $span = $last >= $start ? self::daysFrom($start, $last) + 1 : 0;
        $awayInSpan = 0; foreach ($stop as $d => $_) if ($d >= $start && $d <= $last) $awayInSpan++;
        $served = max(0, $span - $awayInSpan);
        if ($completedOn !== '') $served = max($served, $required);
        $now = $suspendedNow && (string) ($p['status'] ?? '') !== 'completed' ? 'suspended' : ($current ? 'leave' : (in_array((string) ($p['status'] ?? ''), ['paused', 'withdrawn', 'completed'], true) ? (string) $p['status'] : 'active'));
        return [
            'start' => $start, 'standardEnd' => $standard, 'end' => $end, 'override' => $own !== '',
            'away' => $away, 'awayDays' => $awayToDate, 'leaveCounted' => count($leaveCount),
            'served' => min($served, $required), 'required' => $required,
            'percent' => $required > 0 ? (int) min(100, floor(100 * min($served, $required) / $required)) : 0,
            'daysLeft' => max(0, self::daysFrom($today, $end)), 'elapsed' => $end <= $today,
            'now' => $now, 'completedOn' => $completedOn, 'leave' => $current,
        ];
    }

    /** What is left of each kind's counted allowance in the current programme year. */
    public static function allowanceLeft(array $p, ?string $asOf = null): array
    {
        $today = $asOf ?: self::today();
        $mid = (int) ($p['member_id'] ?? 0);
        $start = class_exists('NgvLedger') ? NgvLedger::startDate($p) : '';
        $out = [];
        foreach (self::LEAVE_KINDS as $k => $def) $out[$k] = (int) $def['counted'];
        if ($start === '') return $out;
        $year = intdiv(max(0, self::daysFrom($start, $today)), 365);
        foreach (self::leaves($mid) as $L) {
            $kind = self::kindOf($L);
            $terms = (string) ($L['terms'] ?? '') ?: 'allowance';
            if ($terms !== 'allowance') continue;
            for ($d = (string) $L['from'], $i = 0; $d <= (string) $L['to'] && $i < 400; $d = self::addDays($d, 1), $i++) {
                if ($d >= $start && intdiv(self::daysFrom($start, $d), 365) === $year && $out[$kind] > 0) $out[$kind]--;
            }
        }
        return $out;
    }

    /**
     * What approving a leave on each set of terms would do, for the person
     * deciding: how many of its days count, how many are added, and the end it
     * gives. So the terms are chosen knowing their effect, not guessed.
     */
    public static function preview(array $p, array $leave, ?string $asOf = null): array
    {
        $before = self::reading($p, $asOf);
        $days = max(1, self::daysFrom((string) $leave['from'], (string) $leave['to']) + 1);
        $out = ['before' => $before['end'], 'days' => $days, 'kind' => self::kindOf($leave), 'terms' => []];
        foreach (array_keys(self::TERMS) as $t) {
            $r = self::reading($p, $asOf, [['from' => $leave['from'], 'to' => $leave['to'], 'kind' => $leave['kind'] ?? '', 'terms' => $t]]);
            $added = max(0, self::daysFrom($before['end'], $r['end']));
            $out['terms'][$t] = ['end' => $r['end'], 'added' => $added, 'counted' => max(0, $days - $added)];
        }
        /* The suggestion: within the allowance, unless that adds nothing anyway. */
        $out['suggest'] = 'allowance';
        return $out;
    }

    public static function reasonText(array $away): string
    {
        $bits = [];
        foreach ($away as $w => $n) $bits[] = (self::REASONS[$w] ?? $w) . ': ' . $n . ' day' . ($n === 1 ? '' : 's');
        return implode(' · ', $bits);
    }
}
