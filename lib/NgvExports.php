<?php
/**
 * lib/NgvExports.php — the NGV ledger, arrears and attendance as CSV.
 *
 * Audit 2026-12-05, finding 12: the office could read NGV money and attendance
 * on screen and take none of it away — no file for the treasurer, the board,
 * an auditor or a parent's complaint. These are those files.
 *
 *   · ledger(): every charge and credit (payment, waiver, write-off) in a date
 *     range, voided rows included and marked, oldest first.
 *   · arrears(): who owes what today, from the same arithmetic as the console
 *     (NgvLedger::arrears), so the file never disagrees with the screen.
 *   · attendance(): the gate register for vanguards in a date range, one row
 *     per day per person, or one row per person with their counts and rate.
 *   · Cells that a spreadsheet would run as a formula are defused.
 *   · Who may take which file is decided by the caller (admin/api.php
 *     ngv_export): money files need NGV money, attendance needs NGV attendance;
 *     a Super Admin and the auditor may take any. Every export is audited.
 */
declare(strict_types=1);

final class NgvExports
{
    public const KINDS = ['ledger' => 'ngv_money', 'arrears' => 'ngv_money', 'attendance' => 'ngv_attendance', 'attendance_summary' => 'ngv_attendance'];

    public static function cell($v): string
    {
        $v = (string) $v;
        if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !preg_match('/^-?\d+(\.\d+)?$/', $v)) $v = "'" . $v;
        return '"' . str_replace('"', '""', $v) . '"';
    }

    /** @param list<string> $head @param list<list<mixed>> $rows */
    public static function csv(array $head, array $rows): string
    {
        $out = implode(',', array_map([self::class, 'cell'], $head)) . "\r\n";
        foreach ($rows as $r) $out .= implode(',', array_map([self::class, 'cell'], $r)) . "\r\n";
        return $out;
    }

    /** A YYYY-MM-DD day, or the fallback. */
    public static function day(string $d, string $fallback): string
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d . ' UTC') !== false ? $d : $fallback;
    }

    private static function names(): array
    {
        $out = [];
        foreach (NgvDb::pdo()->query('SELECT member_id, name, cohort, status FROM ngv_participants')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) $out[(int) $p['member_id']] = $p;
        return $out;
    }

    /** Every charge and credit between two days (inclusive), oldest first. */
    public static function ledger(string $from, string $to): string
    {
        $pdo = NgvDb::pdo();
        $names = self::names();
        $rows = [];
        $st = $pdo->prepare('SELECT * FROM ngv_charges WHERE created_at >= ? AND created_at <= ?');
        $st->execute([$from . ' 00:00:00', $to . ' 23:59:59']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
            $rows[] = [(string) $c['created_at'], 'charge', (int) $c['id'], (int) $c['member_id'], (string) ($names[(int) $c['member_id']]['name'] ?? ''), (string) $c['kind'], (int) $c['amount'], (string) $c['period'],
                       '', '', (string) ($c['reason'] !== '' ? $c['reason'] . ': ' : '') . (string) $c['note'], (int) $c['voided'] ? 'yes' : '', (string) $c['void_reason']];
        }
        $st = $pdo->prepare('SELECT * FROM ngv_payments WHERE created_at >= ? AND created_at <= ?');
        $st->execute([$from . ' 00:00:00', $to . ' 23:59:59']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) {
            $rows[] = [(string) $p['created_at'], (string) ($p['credit_kind'] ?: 'payment'), (int) $p['id'], (int) $p['member_id'], (string) ($names[(int) $p['member_id']]['name'] ?? ''), (string) $p['kind'], -1 * (int) $p['amount'], (string) $p['period'],
                       (string) $p['method'], (string) $p['reference'], (string) $p['note'], (int) $p['voided'] ? 'yes' : '', (string) $p['void_reason']];
        }
        usort($rows, static fn($a, $b) => strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]) ?: $a[2] <=> $b[2]);
        return self::csv(['when_utc', 'type', 'entry_id', 'member_id', 'name', 'kind', 'amount_ngn', 'period', 'method', 'reference', 'note', 'voided', 'void_reason'], $rows);
    }

    /** Who owes what today. */
    public static function arrears(): string
    {
        $a = NgvLedger::arrears(NgvLedger::ARREARS_PAGE_MAX);
        $rows = array_map(static fn($r) => [(int) $r['member_id'], (string) $r['name'], (string) $r['email'], (string) $r['status'], (string) $r['cohort'], (int) $r['payable'],
                                            !empty($r['atCap']) ? 'yes' : '', !empty($r['remindOff']) ? 'yes' : ''], (array) ($a['rows'] ?? []));
        return self::csv(['member_id', 'name', 'email', 'status', 'cohort', 'payable_ngn', 'at_cap', 'reminders_off'], $rows);
    }

    /** The register for vanguards between two days: one row per day per person. */
    public static function attendance(string $from, string $to, bool $summary = false): string
    {
        $names = self::names();
        if (class_exists('GateAttendance')) GateAttendance::ensure();
        $st = Database::pdo()->prepare('SELECT member_id, day, status, late_minutes, in_at, out_at, centre, note FROM gate_attendance WHERE day >= ? AND day <= ? ORDER BY day, member_id');
        $st->execute([$from, $to]);
        $rows = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC) ?: [], static fn($r) => isset($names[(int) $r['member_id']])));
        if (!$summary) {
            return self::csv(['day', 'member_id', 'name', 'status', 'late_minutes', 'in_at', 'out_at', 'centre', 'note'],
                array_map(static fn($r) => [(string) $r['day'], (int) $r['member_id'], (string) $names[(int) $r['member_id']]['name'], (string) $r['status'], (int) $r['late_minutes'],
                                            (string) $r['in_at'], (string) $r['out_at'], (string) $r['centre'], (string) $r['note']], $rows));
        }
        $by = [];
        foreach ($rows as $r) {
            $m = (int) $r['member_id'];
            $by[$m] ??= ['present' => 0, 'late' => 0, 'absent' => 0, 'excused' => 0, 'other' => 0];
            $s = (string) $r['status'];
            $by[$m][isset($by[$m][$s]) ? $s : 'other']++;
        }
        ksort($by);
        $out = [];
        foreach ($by as $m => $c) {
            $expected = $c['present'] + $c['late'] + $c['absent'];   // excused days are not counted against anybody
            $out[] = [$m, (string) $names[$m]['name'], (string) $names[$m]['cohort'], $c['present'], $c['late'], $c['absent'], $c['excused'], $c['other'],
                      $expected > 0 ? round(100 * ($c['present'] + $c['late']) / $expected, 1) : ''];
        }
        return self::csv(['member_id', 'name', 'cohort', 'present', 'late', 'absent', 'excused', 'other', 'attended_pct'], $out);
    }
}
