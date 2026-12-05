<?php
/**
 * lib/ReportPacks.php — the monthly finance pack and the quarterly board pack.
 *
 * Audit 2026-12-05, finding 12 (practice P8: scheduled reporting from computed
 * figures). The leadership brief already works this way (lib/Brief.php): the
 * numbers are counted in code, never inferred. These packs do the same for
 * money and the organisation as a whole, on a calendar:
 *
 *   · finance: the month just ended — money in by source, NGV charges, credits
 *     and what is outstanding, the unapplied-money queue, offline payments.
 *   · board: the quarter just ended, beside the quarter before it — the
 *     finance figures plus people (members, vanguards, applications),
 *     attendance, cases and their outcomes, late queue items, and whether the
 *     activity trail verified.
 *   · A figure that could not be counted is reported as such, never as 0.
 *   · Each pack is stored once per period (table report_packs) with who or
 *     what made it and when; making it again replaces it and says so in the
 *     trail. The cron makes each one on the first run after its period ends
 *     and tells the Super Admins and holders of the Money trust.
 *   · Money is shown in naira. Money in counts each payment once, where it
 *     lands: dues and courses (payments), gifts (the donations ledger, which
 *     includes verified bank transfers) and NGV fees (the NGV ledger). Offline
 *     payments are counted where they were credited, and listed only as a count.
 */
declare(strict_types=1);

final class ReportPacks
{
    public const KINDS = ['finance' => 'Finance pack (monthly)', 'board' => 'Board pack (quarterly)'];

    public static function ensure(): void
    {
        static $done = false;
        if ($done) return;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS report_packs (
          id         INTEGER PRIMARY KEY AUTOINCREMENT,
          kind       VARCHAR(12) NOT NULL DEFAULT '',
          period     VARCHAR(10) NOT NULL DEFAULT '',
          figures    TEXT,
          made_by    VARCHAR(191) NOT NULL DEFAULT '',
          made_at    VARCHAR(19) NOT NULL DEFAULT '',
          versions   INTEGER NOT NULL DEFAULT 1
        );
        CREATE UNIQUE INDEX IF NOT EXISTS idx_report_pack ON report_packs (kind, period)");
        $done = true;
    }

    /* ══ Periods ═════════════════════════════════════════════════════════════ */

    /** '2026-11' → ['2026-11-01', '2026-11-30']; '2026-Q4' → ['2026-10-01', '2026-12-31']. */
    public static function range(string $period): ?array
    {
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $m)) {
            $first = $m[1] . '-' . $m[2] . '-01';
            return [$first, gmdate('Y-m-t', (int) strtotime($first . ' UTC'))];
        }
        if (preg_match('/^(\d{4})-Q([1-4])$/', $period, $m)) {
            $sm = 3 * ((int) $m[2] - 1) + 1;
            $first = sprintf('%s-%02d-01', $m[1], $sm);
            $last = gmdate('Y-m-t', (int) strtotime(sprintf('%s-%02d-01 UTC', $m[1], $sm + 2)));
            return [$first, $last];
        }
        return null;
    }

    /** The period just ended, for a kind, as of a day. */
    public static function lastPeriod(string $kind, ?int $now = null): string
    {
        $now = $now ?? time();
        $y = (int) gmdate('Y', $now); $mo = (int) gmdate('n', $now);
        if ($kind === 'board') {
            $q = intdiv($mo - 1, 3);          // the quarter we are in, 0-based
            if ($q === 0) return ($y - 1) . '-Q4';
            return $y . '-Q' . $q;
        }
        return $mo === 1 ? ($y - 1) . '-12' : sprintf('%d-%02d', $y, $mo - 1);
    }

    public static function previous(string $period): string
    {
        if (preg_match('/^(\d{4})-Q([1-4])$/', $period, $m)) return (int) $m[2] === 1 ? ((int) $m[1] - 1) . '-Q4' : $m[1] . '-Q' . ((int) $m[2] - 1);
        [$y, $mo] = array_map('intval', explode('-', $period));
        return $mo === 1 ? ($y - 1) . '-12' : sprintf('%d-%02d', $y, $mo - 1);
    }

    /* ══ Figures ═════════════════════════════════════════════════════════════ */

    /**
     * Every figure for a date range. Each is counted on its own; one that fails
     * is listed in `uncounted` and left out, never shown as zero.
     * @return array{figures: array<string, array{label:string, value:int|float, unit:string, group:string}>, uncounted: list<string>}
     */
    public static function figures(string $from, string $to, bool $board = false): array
    {
        $a = $from . ' 00:00:00'; $b = $to . ' 23:59:59';
        $db = Database::pdo();
        $ngv = class_exists('NgvDb') ? NgvDb::pdo() : null;
        $fig = []; $un = [];
        $one = static function (PDO $pdo, string $sql, array $args = []) { $st = $pdo->prepare($sql); $st->execute($args); return $st->fetchColumn(); };
        $add = static function (string $key, string $group, string $label, string $unit, callable $count) use (&$fig, &$un): void {
            try { $v = $count(); $fig[$key] = ['label' => $label, 'value' => is_float($v) ? round($v, 2) : (int) $v, 'unit' => $unit, 'group' => $group]; }
            catch (Throwable $e) { $un[] = $label; error_log('[report-packs] ' . $key . ': ' . $e->getMessage()); }
        };

        /* Money in. */
        $add('in_dues', 'Money in', 'Dues paid', '₦', static fn() => (int) $one($db, "SELECT COALESCE(SUM(amount_kobo), 0) FROM payments WHERE status = 'paid' AND kind = 'membership' AND paid_at >= ? AND paid_at <= ?", [$a, $b]) / 100);
        $add('in_courses', 'Money in', 'Academy courses and membership paid', '₦', static fn() => (int) $one($db, "SELECT COALESCE(SUM(amount_kobo), 0) FROM payments WHERE status = 'paid' AND kind <> 'membership' AND paid_at >= ? AND paid_at <= ?", [$a, $b]) / 100);
        $add('in_gifts', 'Money in', 'Gifts (online and verified bank transfers)', '₦', static function () use ($one, $db, $a, $b) { Donations::ensure(); return (float) $one($db, "SELECT COALESCE(SUM(amount), 0) FROM donations_ledger WHERE currency = 'NGN' AND given_at >= ? AND given_at <= ?", [$a, $b]); });
        $add('in_gifts_n', 'Money in', 'Number of gifts', '', static function () use ($one, $db, $a, $b) { Donations::ensure(); return (int) $one($db, 'SELECT COUNT(*) FROM donations_ledger WHERE given_at >= ? AND given_at <= ?', [$a, $b]); });
        if ($ngv) {
            $add('in_ngv', 'Money in', 'NGV fees received', '₦', static fn() => (int) $one($ngv, "SELECT COALESCE(SUM(amount), 0) FROM ngv_payments WHERE voided = 0 AND credit_kind = 'payment' AND created_at >= ? AND created_at <= ?", [$a, $b]));
        }
        $fig_total = 0; $have = false;
        foreach (['in_dues', 'in_courses', 'in_gifts', 'in_ngv'] as $k) if (isset($fig[$k])) { $fig_total += $fig[$k]['value']; $have = true; }
        if ($have) $fig['in_total'] = ['label' => 'Money in, all sources counted above', 'value' => round($fig_total, 2), 'unit' => '₦', 'group' => 'Money in'];
        $add('offline_confirmed', 'Money in', 'Offline payments confirmed (already counted where credited)', '', static function () use ($one, $db, $a, $b) { OfflinePayments::ensure(); return (int) $one($db, "SELECT COUNT(*) FROM offline_payments WHERE status = 'verified' AND decided_at >= ? AND decided_at <= ?", [$a, $b]); });

        /* NGV ledger. */
        if ($ngv) {
            $add('ngv_charged', 'NGV ledger', 'NGV charges raised', '₦', static fn() => (int) $one($ngv, 'SELECT COALESCE(SUM(amount), 0) FROM ngv_charges WHERE voided = 0 AND created_at >= ? AND created_at <= ?', [$a, $b]));
            $add('ngv_fines', 'NGV ledger', 'of which fines', '₦', static fn() => (int) $one($ngv, "SELECT COALESCE(SUM(amount), 0) FROM ngv_charges WHERE voided = 0 AND kind = 'fine' AND created_at >= ? AND created_at <= ?", [$a, $b]));
            $add('ngv_waived', 'NGV ledger', 'NGV waived', '₦', static fn() => (int) $one($ngv, "SELECT COALESCE(SUM(amount), 0) FROM ngv_payments WHERE voided = 0 AND credit_kind = 'waiver' AND created_at >= ? AND created_at <= ?", [$a, $b]));
            $add('ngv_written', 'NGV ledger', 'NGV written off', '₦', static fn() => (int) $one($ngv, "SELECT COALESCE(SUM(amount), 0) FROM ngv_payments WHERE voided = 0 AND credit_kind = 'writeoff' AND created_at >= ? AND created_at <= ?", [$a, $b]));
            $add('ngv_voided', 'NGV ledger', 'NGV entries voided in the period', '', static fn() => (int) $one($ngv, "SELECT (SELECT COUNT(*) FROM ngv_charges WHERE voided = 1 AND voided_at >= ? AND voided_at <= ?) + (SELECT COUNT(*) FROM ngv_payments WHERE voided = 1 AND voided_at >= ? AND voided_at <= ?)", [$a, $b, $a, $b]));
            $add('ngv_outstanding', 'NGV ledger', 'NGV outstanding today (all time)', '₦', static fn() => (int) NgvLedger::totals()['outstanding']);
        }

        /* Reconciliation. */
        $add('unapplied_new', 'Reconciliation', 'Charges not applied, found in the period', '', static function () use ($one, $db, $a, $b) { Reconcile::ensure(); return (int) $one($db, 'SELECT COUNT(*) FROM unapplied_money WHERE created_at >= ? AND created_at <= ?', [$a, $b]); });
        $add('unapplied_resolved', 'Reconciliation', 'Resolved in the period, each with a reason', '', static function () use ($one, $db, $a, $b) { Reconcile::ensure(); return (int) $one($db, "SELECT COUNT(*) FROM unapplied_money WHERE status = 'resolved' AND resolved_at >= ? AND resolved_at <= ?", [$a, $b]); });
        $add('unapplied_open', 'Reconciliation', 'Still open today', '', static fn() => Reconcile::openTotals()['count']);
        $add('unapplied_open_ngn', 'Reconciliation', 'Still open today, amount', '₦', static fn() => (float) Reconcile::openTotals()['amount_ngn']);

        if ($board) {
            $add('members_active', 'People', 'Active member accounts today', '', static fn() => (int) $one($db, "SELECT COUNT(*) FROM lms_users WHERE status = 'active'"));
            $add('members_new', 'People', 'New member accounts in the period', '', static fn() => (int) $one($db, 'SELECT COUNT(*) FROM lms_users WHERE created_at >= ? AND created_at <= ?', [$a, $b]));
            if ($ngv) {
                $add('ngv_active', 'People', 'Vanguards active today', '', static fn() => (int) $one($ngv, "SELECT COUNT(*) FROM ngv_participants WHERE status = 'active'"));
                $add('ngv_paused', 'People', 'Vanguards paused today', '', static fn() => (int) $one($ngv, "SELECT COUNT(*) FROM ngv_participants WHERE status = 'paused'"));
                $add('ngv_apps', 'People', 'NGV applications received', '', static fn() => (int) $one($ngv, 'SELECT COUNT(*) FROM ngv_applications WHERE created_at >= ? AND created_at <= ?', [$a, $b]));
                $add('ngv_started', 'People', 'Vanguards who started', '', static fn() => (int) $one($ngv, 'SELECT COUNT(*) FROM ngv_participants WHERE start_date >= ? AND start_date <= ?', [$from, $to]));
            }
            $add('att_rate', 'Attendance', 'Vanguard attendance (present or late, of days expected)', '%', static function () use ($from, $to, $ngv) {
                GateAttendance::ensure();
                $ids = $ngv ? array_map('intval', $ngv->query('SELECT member_id FROM ngv_participants')->fetchAll(PDO::FETCH_COLUMN) ?: []) : [];
                if (!$ids) return 0.0;
                $st = Database::pdo()->prepare('SELECT status, COUNT(*) FROM gate_attendance WHERE day >= ? AND day <= ? AND member_id IN (' . implode(',', $ids) . ') GROUP BY status');
                $st->execute([$from, $to]);
                $c = $st->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
                $exp = (int) ($c['present'] ?? 0) + (int) ($c['late'] ?? 0) + (int) ($c['absent'] ?? 0);
                return $exp > 0 ? round(100 * ((int) ($c['present'] ?? 0) + (int) ($c['late'] ?? 0)) / $exp, 1) : 0.0;
            });
            $add('cases_opened', 'Conduct', 'Cases proposed', '', static function () use ($one, $db, $a, $b) { Sanctions::ensure(); return (int) $one($db, 'SELECT COUNT(*) FROM av_sanctions WHERE created_at >= ? AND created_at <= ?', [$a, $b]); });
            $add('cases_confirmed', 'Conduct', 'Cases decided against the member', '', static function () use ($one, $db, $a, $b) { Sanctions::ensure(); return (int) $one($db, "SELECT COUNT(*) FROM av_sanctions WHERE status = 'confirmed' AND decided_at >= ? AND decided_at <= ?", [$a, $b]); });
            $add('cases_appealed', 'Conduct', 'Appeals lodged', '', static function () use ($one, $db, $a, $b) { Sanctions::ensure(); return (int) $one($db, "SELECT COUNT(*) FROM av_sanctions WHERE appealed_at <> '' AND appealed_at >= ? AND appealed_at <= ?", [$a, $b]); });
            $add('queues_late', 'Operations', 'Queue items late today', '', static fn() => count(QueueOwners::late()));
            $add('audit_ok', 'Operations', 'Activity trail verified intact today (1 = yes, 0 = no)', '', static fn() => AdminAudit::verify()['ok'] ? 1 : 0);
        }
        return ['figures' => $fig, 'uncounted' => $un];
    }

    /* ══ Making and keeping ══════════════════════════════════════════════════ */

    /** Make (or remake) the pack for a period. */
    public static function make(string $kind, string $period, string $by = 'system'): array
    {
        if (!isset(self::KINDS[$kind])) return ['ok' => false, 'error' => 'No such pack.'];
        if ($kind === 'board' && !preg_match('/^\d{4}-Q[1-4]$/', $period)) return ['ok' => false, 'error' => 'A board pack is for a quarter, like 2026-Q4.'];
        if ($kind === 'finance' && !preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) return ['ok' => false, 'error' => 'A finance pack is for a month, like 2026-11.'];
        $r = self::range($period);
        if (!$r || $r[0] > gmdate('Y-m-d')) return ['ok' => false, 'error' => 'That period has not started yet.'];
        $now = self::figures($r[0], $r[1], $kind === 'board');
        $body = ['kind' => $kind, 'period' => $period, 'from' => $r[0], 'to' => $r[1], 'complete' => $r[1] < gmdate('Y-m-d')] + $now;
        if ($kind === 'board') {
            $pp = self::previous($period); $pr = self::range($pp);
            $body['compare'] = ['period' => $pp] + self::figures($pr[0], $pr[1], true);
        }
        self::ensure();
        $pdo = Database::pdo();
        $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $st = $pdo->prepare('SELECT id, versions FROM report_packs WHERE kind = ? AND period = ?');
        $st->execute([$kind, $period]);
        $at = gmdate('Y-m-d H:i:s');
        if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $pdo->prepare('UPDATE report_packs SET figures = ?, made_by = ?, made_at = ?, versions = versions + 1 WHERE id = ?')->execute([$json, mb_substr($by, 0, 191), $at, (int) $row['id']]);
            $id = (int) $row['id']; $remade = true;
        } else {
            $pdo->prepare('INSERT INTO report_packs (kind, period, figures, made_by, made_at) VALUES (?,?,?,?,?)')->execute([$kind, $period, $json, mb_substr($by, 0, 191), $at]);
            $id = (int) $pdo->lastInsertId(); $remade = false;
        }
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('reports', $remade ? 'pack_remade' : 'pack_made', $kind . ':' . $period, self::KINDS[$kind] . ' for ' . $period . ($now['uncounted'] ? ' — not counted: ' . implode(', ', $now['uncounted']) : ''), null, $by); } catch (Throwable $e) {}
        }
        return ['ok' => true, 'id' => $id, 'remade' => $remade, 'pack' => $body];
    }

    public static function get(string $kind, string $period): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM report_packs WHERE kind = ? AND period = ?');
        $st->execute([$kind, $period]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        return ['made_by' => (string) $r['made_by'], 'made_at' => (string) $r['made_at'], 'versions' => (int) $r['versions']] + (json_decode((string) $r['figures'], true) ?: []);
    }

    public static function list(int $limit = 40): array
    {
        self::ensure();
        return array_map(static fn($r) => ['kind' => (string) $r['kind'], 'label' => self::KINDS[(string) $r['kind']] ?? (string) $r['kind'], 'period' => (string) $r['period'],
                                           'made_by' => (string) $r['made_by'], 'made_at' => (string) $r['made_at'], 'versions' => (int) $r['versions']],
            Database::pdo()->query('SELECT kind, period, made_by, made_at, versions FROM report_packs ORDER BY period DESC, kind LIMIT ' . max(1, min(200, $limit)))->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * The cron: make each pack once its period has ended, if it is not made yet,
     * and tell the Super Admins and the Money trust. Returns what was made.
     */
    public static function due(?int $now = null): array
    {
        $made = [];
        foreach (['finance', 'board'] as $kind) {
            $p = self::lastPeriod($kind, $now);
            if (self::get($kind, $p)) continue;
            $r = self::make($kind, $p, 'system');
            if (empty($r['ok'])) continue;
            $made[] = $kind . ':' . $p;
            self::tell($kind, $p, $r['pack']);
        }
        return $made;
    }

    private static function tell(string $kind, string $period, array $pack): void
    {
        if (!class_exists('Notifications')) return;
        $lines = [];
        foreach (['in_total', 'ngv_outstanding', 'unapplied_open', 'att_rate', 'queues_late'] as $k) {
            if (isset($pack['figures'][$k])) $lines[] = $pack['figures'][$k]['label'] . ': ' . self::show($pack['figures'][$k]);
        }
        if (!empty($pack['uncounted'])) $lines[] = 'Not counted: ' . implode(', ', $pack['uncounted']);
        $emails = [];
        try { foreach (AdminRoles::list() as $a) if (!empty($a['valid']) && ((string) $a['role'] === 'superadmin' || in_array('money', array_map('trim', explode(',', (string) $a['caps'])), true))) $emails[] = strtolower((string) $a['email']); } catch (Throwable $e) {}
        $ids = [];
        try { $ids = array_map('intval', Database::pdo()->query("SELECT id FROM lms_users WHERE role = 'superadmin' AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN) ?: []); } catch (Throwable $e) {}
        foreach ($emails as $em) {
            try { $st = Database::pdo()->prepare('SELECT id FROM lms_users WHERE lower(email) = ?'); $st->execute([$em]); if ($u = (int) $st->fetchColumn()) $ids[] = $u; } catch (Throwable $e) {}
        }
        foreach (array_unique($ids) as $uid) {
            try { Notifications::push($uid, 'reminder', self::KINDS[$kind] . ' for ' . $period . ' is ready', implode("\n", $lines), '/admin/#finance', 'pack:' . $kind . ':' . $period); } catch (Throwable $e) {}
        }
    }

    public static function show(array $f): string
    {
        $v = $f['value'];
        if ($f['unit'] === '₦') return '₦' . number_format((float) $v, (float) $v == floor((float) $v) ? 0 : 2);
        if ($f['unit'] === '%') return $v . '%';
        return number_format((float) $v);
    }

    /** The pack as CSV: group, figure, this period, and (board) the period before. */
    public static function csv(array $pack): string
    {
        $head = ['group', 'figure', 'unit', $pack['period'] ?? 'value'];
        $cmp = $pack['compare']['figures'] ?? null;
        if ($cmp !== null) $head[] = (string) $pack['compare']['period'];
        $rows = [];
        foreach ((array) ($pack['figures'] ?? []) as $k => $f) {
            $r = [$f['group'], $f['label'], $f['unit'], $f['value']];
            if ($cmp !== null) $r[] = isset($cmp[$k]) ? $cmp[$k]['value'] : 'not counted';
            $rows[] = $r;
        }
        foreach ((array) ($pack['uncounted'] ?? []) as $u) $rows[] = ['Not counted', $u, '', 'could not be counted'];
        return NgvExports::csv($head, $rows);
    }

    /** A printable page. Every value escaped; nothing executes. */
    public static function html(array $pack): string
    {
        $e = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $cmp = $pack['compare']['figures'] ?? null;
        $h = '<!doctype html><html lang="en"><meta charset="utf-8"><title>' . $e((self::KINDS[$pack['kind']] ?? 'Pack') . ' ' . $pack['period']) . '</title>'
           . '<style>body{font:14px/1.45 system-ui,sans-serif;margin:32px;color:#111}h1{font-size:20px;margin:0 0 4px}table{border-collapse:collapse;width:100%;margin:16px 0}'
           . 'th,td{border-bottom:1px solid #ddd;padding:6px 8px;text-align:left}td.n{text-align:right;font-variant-numeric:tabular-nums}h2{font-size:15px;margin:22px 0 0}.muted{color:#666}@media print{body{margin:12mm}}</style>'
           . '<h1>' . $e(self::KINDS[$pack['kind']] ?? 'Pack') . ' — ' . $e($pack['period']) . '</h1>'
           . '<p class="muted">' . $e($pack['from']) . ' to ' . $e($pack['to']) . (empty($pack['complete']) ? ' (period not finished: figures so far)' : '')
           . ' · made ' . $e($pack['made_at'] ?? '') . ' by ' . $e($pack['made_by'] ?? '') . '. Every figure is counted from the records; none is estimated.</p>';
        $groups = [];
        foreach ((array) ($pack['figures'] ?? []) as $k => $f) $groups[$f['group']][$k] = $f;
        foreach ($groups as $g => $fs) {
            $h .= '<h2>' . $e($g) . '</h2><table><thead><tr><th>Figure</th><th class="n">' . $e($pack['period']) . '</th>' . ($cmp !== null ? '<th class="n">' . $e($pack['compare']['period']) . '</th>' : '') . '</tr></thead><tbody>';
            foreach ($fs as $k => $f) {
                $h .= '<tr><td>' . $e($f['label']) . '</td><td class="n">' . $e(self::show($f)) . '</td>' . ($cmp !== null ? '<td class="n">' . (isset($cmp[$k]) ? $e(self::show($cmp[$k])) : 'not counted') . '</td>' : '') . '</tr>';
            }
            $h .= '</tbody></table>';
        }
        if (!empty($pack['uncounted'])) $h .= '<h2>Not counted</h2><p>These could not be counted when the pack was made, and are left out rather than shown as zero: ' . $e(implode(', ', $pack['uncounted'])) . '.</p>';
        return $h . '</html>';
    }
}
