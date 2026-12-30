<?php
/**
 * lib/CoiDashboard.php — the COI at a glance for staff (ADR 0154).
 *
 * One read of the Circles of Influence for a pool (org or external) over a
 * period (7 to 365 days): how many circles and members, how many are still
 * waiting, sessions held and attendance against the period before, commitments
 * kept, Influence Reports, what members say of their Leads, twelve weeks of
 * trend, every circle in a table, every Lead in another, and what needs a
 * person's attention, most urgent first.
 *
 * Reads only. A few grouped queries per section, never one query per member.
 * What members say of a Lead is shown only from LeadFeedback::MIN_MEMBERS
 * answers, as the Lead sees it; "I do not feel safe" is counted always, never
 * who said it.
 */
declare(strict_types=1);

final class CoiDashboard
{
    public const RANGES = [7, 30, 90, 180, 365];
    public const WEEKS = 12;

    public static function range(int $days): int { return in_array($days, self::RANGES, true) ? $days : 30; }

    public static function overview(string $segment, int $days = 30, ?int $now = null): array
    {
        Circles::ensure();
        if (class_exists('CircleSessions')) CircleSessions::ensure();
        if (class_exists('Commitments')) Commitments::ensure();
        if (class_exists('InfluenceReports')) InfluenceReports::ensure();
        if (class_exists('LeadFeedback')) LeadFeedback::ensure();
        $seg = $segment === 'external' ? 'external' : 'org';
        $days = self::range($days);
        $now = $now ?? time();
        $from = gmdate('Y-m-d H:i:s', $now - $days * 86400);
        $prevFrom = gmdate('Y-m-d H:i:s', $now - 2 * $days * 86400);
        $nowS = gmdate('Y-m-d H:i:s', $now);
        $pdo = Database::pdo();

        /* The open circles of the pool, with what the board already knows (flags, members, last session). */
        $board = Circles::board($seg, $now);
        $ids = array_map(static fn($c) => (int) $c['id'], $board);
        $in = $ids ? implode(',', $ids) : '0';

        $cur = self::sessionStats($pdo, $in, $from, $nowS);
        $prev = self::sessionStats($pdo, $in, $prevFrom, $from);
        $commit = self::commitments($pdo, $in, $from, $nowS);
        $commitPrev = self::commitments($pdo, $in, $prevFrom, $from);

        $placed = 0; $seats = 0; $byLevel = [];
        foreach ($board as $c) {
            $placed += (int) $c['taken']; $seats += (int) $c['size'];
            $lv = (string) $c['level_label'];
            $byLevel[$lv] ??= ['level' => $lv, 'circles' => 0, 'members' => 0, 'seats' => 0];
            $byLevel[$lv]['circles']++; $byLevel[$lv]['members'] += (int) $c['taken']; $byLevel[$lv]['seats'] += (int) $c['size'];
        }
        $leads = count(array_unique(array_map(static fn($c) => (int) $c['lead_id'], $board)));
        $waiting = Circles::unplaced($seg, 100000);
        $waitingN = count($waiting);
        $oldestWait = 0;
        foreach ($waiting as $w) if ($w['since'] !== '') $oldestWait = max($oldestWait, (int) floor(($now - (strtotime($w['since'] . ' 00:00:00 UTC') ?: $now)) / 86400));

        $fb = self::feedback($pdo, $in, $from, $nowS);
        $reports = self::reports($pdo, $in, $from, $nowS);
        $moves = 0;
        try { $moves = (int) $pdo->query("SELECT COUNT(*) FROM circle_move_requests WHERE status = 'open'")->fetchColumn(); } catch (Throwable $e) {}

        /* Per circle, for the table: the period's numbers joined to the board. */
        $circles = [];
        foreach ($board as $c) {
            $cid = (int) $c['id'];
            $s = $cur['by_circle'][$cid] ?? ['held' => 0, 'lapsed' => 0, 'attended' => 0, 'marked' => 0];
            $k = $commit['by_circle'][$cid] ?? ['done' => 0, 'missed' => 0, 'open' => 0];
            $circles[] = [
                'id' => $cid, 'name' => (string) $c['name'], 'lead_id' => (int) $c['lead_id'], 'lead' => (string) $c['lead_name'],
                'level' => (string) $c['level_label'], 'members' => (int) $c['taken'], 'size' => (int) $c['size'],
                'held' => $s['held'], 'lapsed' => $s['lapsed'], 'attendance' => self::pct($s['attended'], $s['marked']),
                'kept' => self::pct($k['done'], $k['done'] + $k['missed']), 'open_commitments' => $k['open'],
                'last_session' => substr((string) $c['last_session'], 0, 10), 'age_days' => (int) $c['age_days'],
                'flags' => array_map(static fn($f) => (string) $f['label'], $c['flags']),
            ];
        }

        /* Per Lead: their circles together, and what members say of them (from MIN_MEMBERS answers only). */
        $leadRows = [];
        foreach ($circles as $c) {
            $l = $c['lead_id'];
            $leadRows[$l] ??= ['lead_id' => $l, 'lead' => $c['lead'], 'circles' => 0, 'members' => 0, 'held' => 0, 'lapsed' => 0, 'attended' => 0, 'marked' => 0];
            $leadRows[$l]['circles']++; $leadRows[$l]['members'] += $c['members'];
            $s = $cur['by_circle'][$c['id']] ?? null;
            if ($s) { $leadRows[$l]['held'] += $s['held']; $leadRows[$l]['lapsed'] += $s['lapsed']; $leadRows[$l]['attended'] += $s['attended']; $leadRows[$l]['marked'] += $s['marked']; }
        }
        foreach ($leadRows as $l => &$r) {
            $f = $fb['by_lead'][$l] ?? ['answers' => 0, 'yes' => 0, 'rated' => 0, 'unsafe' => 0];
            $r['attendance'] = self::pct($r['attended'], $r['marked']);
            $r['feedback'] = $f['answers'];
            $r['rating'] = $f['answers'] >= LeadFeedback::MIN_MEMBERS ? self::pct($f['yes'], $f['rated']) : null;
            $r['unsafe'] = $f['unsafe'];
            unset($r['attended'], $r['marked']);
        }
        unset($r);
        $leadRows = array_values($leadRows);
        usort($leadRows, static fn($a, $b) => [$b['unsafe'], $b['lapsed'], $a['lead']] <=> [$a['unsafe'], $a['lapsed'], $b['lead']]);

        return [
            'ok' => true, 'segment' => $seg, 'days' => $days, 'from' => substr($from, 0, 10), 'to' => substr($nowS, 0, 10),
            'kpis' => [
                'circles'     => ['now' => count($board), 'note' => $leads . ' Lead' . ($leads === 1 ? '' : 's')],
                'members'     => ['now' => $placed, 'note' => $seats ? self::pct($placed, $seats) . '% of seats filled' : 'No seats yet'],
                'coverage'    => ['now' => self::pct($placed, $placed + $waitingN), 'note' => $waitingN . ' waiting for a circle'],
                'sessions'    => ['now' => $cur['held'], 'prev' => $prev['held'], 'note' => $cur['lapsed'] . ' planned but not marked held'],
                'attendance'  => ['now' => self::pct($cur['attended'], $cur['marked']), 'prev' => self::pct($prev['attended'], $prev['marked']), 'note' => $cur['marked'] . ' places marked'],
                'kept'        => ['now' => self::pct($commit['done'], $commit['done'] + $commit['missed']), 'prev' => self::pct($commitPrev['done'], $commitPrev['done'] + $commitPrev['missed']),
                                  'note' => $commit['done'] . ' kept, ' . $commit['missed'] . ' missed, ' . $commit['open'] . ' open'],
                'reports'     => ['now' => $reports['final_in_range'], 'note' => $reports['review'] . ' with the member, ' . $reports['draft'] . ' in draft'],
                'rating'      => ['now' => $fb['answers'] >= LeadFeedback::MIN_MEMBERS ? self::pct($fb['yes'], $fb['rated']) : null, 'note' => $fb['answers'] . ' member answer' . ($fb['answers'] === 1 ? '' : 's')],
            ],
            'weeks' => self::weeks($pdo, $in, $now),
            'levels' => array_values($byLevel),
            'circles' => $circles,
            'leads' => $leadRows,
            'attention' => self::attention($circles, $leadRows, $waitingN, $oldestWait, $moves, $fb['comments_pending'], $commit['overdue']),
            'waiting' => $waitingN, 'moves' => $moves,
            'invites' => self::invites($pdo, $seg, substr($from, 0, 10), substr($nowS, 0, 10)),
        ];
    }

    /**
     * The WhatsApp/email circle invitation, measured (ADR 0162): members invited in the period,
     * how many tapped it, and how many asked to join a circle on or after their first invitation.
     * Counts only, never who.
     */
    public static function invites(PDO $pdo, string $seg, string $from, string $to): array
    {
        $out = ['invited' => 0, 'sent' => 0, 'tapped' => 0, 'asked' => 0, 'joined' => 0];
        try {
            Engage::ensure(); EngageLevels::ensure();
            $q = $pdo->prepare('SELECT user_id, MIN(day) AS first, COUNT(*) AS n FROM coi_invites WHERE day >= ? AND day <= ? GROUP BY user_id');
            $q->execute([$from, $to]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) { return $out; }
        $tap = $pdo->prepare("SELECT 1 FROM engage_signals WHERE user_id = ? AND kind = 'click' AND ref LIKE 'coi:%' AND substr(ref, instr(ref, ':') + 1, 10) >= ? AND substr(ref, instr(ref, ':') + 1, 10) <= ? LIMIT 1");
        $ask = $pdo->prepare("SELECT status FROM circle_members WHERE user_id = ? AND created_at >= ? ORDER BY id DESC LIMIT 1");
        foreach ($rows as $r) {
            $uid = (int) $r['user_id'];
            if (Mentorship::segmentOf($uid) !== $seg) continue;
            $out['invited']++; $out['sent'] += (int) $r['n'];
            $tap->execute([$uid, (string) $r['first'], $to]); if ($tap->fetchColumn()) $out['tapped']++;
            $ask->execute([$uid, (string) $r['first']]); $st = $ask->fetchColumn();
            if ($st !== false) { $out['asked']++; if ($st === 'active') $out['joined']++; }
        }
        return $out;
    }

    /** One row per circle, for the CSV: the table as staff see it. */
    public static function csvRows(array $o): array
    {
        $rows = [['Circle', 'Lead', 'Level', 'Members', 'Seats', 'Sessions held', 'Planned, not marked held', 'Attendance %', 'Commitments kept %', 'Open commitments', 'Last session', 'Flags']];
        foreach ($o['circles'] as $c) $rows[] = [$c['name'], $c['lead'], $c['level'], $c['members'], $c['size'], $c['held'], $c['lapsed'],
            $c['attendance'] ?? '', $c['kept'] ?? '', $c['open_commitments'], $c['last_session'], implode('; ', $c['flags'])];
        return $rows;
    }

    /* ── pieces ───────────────────────────────────────────────── */

    public static function pct(int $n, int $d): ?int { return $d > 0 ? (int) round(100 * $n / $d) : null; }

    /** Sessions held and planned-but-not-held in [from, to), and attendance marks, per circle and in all. */
    private static function sessionStats(PDO $pdo, string $in, string $from, string $to): array
    {
        $out = ['held' => 0, 'lapsed' => 0, 'attended' => 0, 'marked' => 0, 'by_circle' => []];
        $blank = ['held' => 0, 'lapsed' => 0, 'attended' => 0, 'marked' => 0];
        try {
            $st = $pdo->prepare("SELECT circle_id, SUM(CASE WHEN status = 'held' THEN 1 ELSE 0 END) h, SUM(CASE WHEN status = 'scheduled' THEN 1 ELSE 0 END) l
                FROM circle_sessions WHERE circle_id IN ($in) AND scheduled_at >= ? AND scheduled_at < ? GROUP BY circle_id");
            $st->execute([$from, $to]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $c = (int) $r['circle_id']; $out['by_circle'][$c] = ['held' => (int) $r['h'], 'lapsed' => (int) $r['l']] + $blank;
                $out['held'] += (int) $r['h']; $out['lapsed'] += (int) $r['l'];
            }
            $st = $pdo->prepare("SELECT cs.circle_id, SUM(CASE WHEN s.attendance = 'attended' THEN 1 ELSE 0 END) a, COUNT(*) n
                FROM mentor_sessions s JOIN circle_sessions cs ON cs.id = s.circle_session_id
                WHERE cs.circle_id IN ($in) AND cs.scheduled_at >= ? AND cs.scheduled_at < ? AND s.attendance IN ('attended','missed') GROUP BY cs.circle_id");
            $st->execute([$from, $to]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $c = (int) $r['circle_id']; $out['by_circle'][$c] ??= $blank;
                $out['by_circle'][$c]['attended'] = (int) $r['a']; $out['by_circle'][$c]['marked'] = (int) $r['n'];
                $out['attended'] += (int) $r['a']; $out['marked'] += (int) $r['n'];
            }
        } catch (Throwable $e) { /* no sessions table yet: zeros */ }
        return $out;
    }

    /** Commitments made in circle sessions of [from, to): kept, missed, open, overdue. */
    private static function commitments(PDO $pdo, string $in, string $from, string $to): array
    {
        $out = ['done' => 0, 'missed' => 0, 'open' => 0, 'overdue' => 0, 'by_circle' => []];
        try {
            $st = $pdo->prepare("SELECT cs.circle_id, c.status, c.due FROM commitments c JOIN circle_sessions cs ON cs.id = c.source_id
                WHERE c.source_kind = 'circle' AND cs.circle_id IN ($in) AND c.created_at >= ? AND c.created_at < ? AND c.status IN ('open','done','missed')");
            $st->execute([$from, $to]);
            $today = substr($to, 0, 10);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $c = (int) $r['circle_id']; $s = (string) $r['status'];
                $out['by_circle'][$c] ??= ['done' => 0, 'missed' => 0, 'open' => 0];
                $out['by_circle'][$c][$s]++; $out[$s]++;
                if ($s === 'open' && (string) $r['due'] !== '' && substr((string) $r['due'], 0, 10) < $today) $out['overdue']++;
            }
        } catch (Throwable $e) {}
        return $out;
    }

    /** What members said of their Leads in the period: answers, the share of "yes", and "not yet" on feeling safe. */
    private static function feedback(PDO $pdo, string $in, string $from, string $to): array
    {
        $out = ['answers' => 0, 'yes' => 0, 'rated' => 0, 'unsafe' => 0, 'comments_pending' => 0, 'by_lead' => []];
        try {
            $st = $pdo->prepare("SELECT lead_id, answers_json FROM lead_feedback WHERE circle_id IN ($in) AND created_at >= ? AND created_at < ?");
            $st->execute([$from, $to]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $l = (int) $r['lead_id']; $a = json_decode((string) $r['answers_json'], true) ?: [];
                $out['by_lead'][$l] ??= ['answers' => 0, 'yes' => 0, 'rated' => 0, 'unsafe' => 0];
                $out['answers']++; $out['by_lead'][$l]['answers']++;
                foreach (array_keys(LeadFeedback::STATEMENTS) as $k) {
                    if (!isset(LeadFeedback::ANSWERS[$a[$k] ?? ''])) continue;
                    $out['rated']++; $out['by_lead'][$l]['rated']++;
                    if ($a[$k] === 'yes') { $out['yes']++; $out['by_lead'][$l]['yes']++; }
                }
                if (($a['safe'] ?? '') === 'not_yet') { $out['unsafe']++; $out['by_lead'][$l]['unsafe']++; }
            }
            $out['comments_pending'] = (int) $pdo->query("SELECT COUNT(*) FROM lead_feedback WHERE comment_status = 'pending' AND circle_id IN ($in)")->fetchColumn();
        } catch (Throwable $e) {}
        return $out;
    }

    private static function reports(PDO $pdo, string $in, string $from, string $to): array
    {
        $out = ['draft' => 0, 'review' => 0, 'final_in_range' => 0];
        try {
            foreach ($pdo->query("SELECT status, COUNT(*) n FROM influence_reports WHERE circle_id IN ($in) AND status IN ('draft','review') GROUP BY status") as $r) $out[(string) $r['status']] = (int) $r['n'];
            $st = $pdo->prepare("SELECT COUNT(*) FROM influence_reports WHERE circle_id IN ($in) AND status = 'final' AND finalised_at >= ? AND finalised_at < ?");
            $st->execute([$from, $to]); $out['final_in_range'] = (int) $st->fetchColumn();
        } catch (Throwable $e) {}
        return $out;
    }

    /** The last twelve weeks, Monday to Sunday (UTC), oldest first: sessions held and attendance. */
    private static function weeks(PDO $pdo, string $in, int $now): array
    {
        $monday = (int) (strtotime(gmdate('Y-m-d', $now) . ' 00:00:00 UTC') - ((int) gmdate('N', $now) - 1) * 86400);
        $out = [];
        for ($i = self::WEEKS - 1; $i >= 0; $i--) {
            $a = $monday - $i * 7 * 86400; $b = $a + 7 * 86400;
            $s = self::sessionStats($pdo, $in, gmdate('Y-m-d H:i:s', $a), gmdate('Y-m-d H:i:s', min($b, $now + 1)));
            $out[] = ['week' => gmdate('Y-m-d', $a), 'held' => $s['held'], 'attendance' => self::pct($s['attended'], $s['marked']), 'marked' => $s['marked']];
        }
        return $out;
    }

    /** What needs a person, most urgent first: safety, then lapsed sessions and flagged circles, then queues. */
    private static function attention(array $circles, array $leads, int $waiting, int $oldestWait, int $moves, int $comments, int $overdue): array
    {
        $out = [];
        foreach ($leads as $l) if ($l['unsafe'] > 0)
            $out[] = ['level' => 'critical', 'text' => $l['unsafe'] . ' member answer' . ($l['unsafe'] === 1 ? '' : 's') . ' in ' . $l['lead'] . '’s circles said they do not yet feel safe.', 'tab' => 'circles'];
        foreach ($circles as $c) {
            if ($c['lapsed'] > 0) $out[] = ['level' => 'serious', 'text' => $c['name'] . ': ' . $c['lapsed'] . ' session' . ($c['lapsed'] === 1 ? '' : 's') . ' planned but not marked held.', 'tab' => 'circles'];
            foreach ($c['flags'] as $f) $out[] = ['level' => 'warning', 'text' => $c['name'] . ': ' . $f . '.', 'tab' => 'circles'];
        }
        if ($waiting > 0) $out[] = ['level' => $oldestWait > 30 ? 'serious' : 'warning', 'text' => $waiting . ' member' . ($waiting === 1 ? '' : 's') . ' waiting for a circle' . ($oldestWait > 0 ? ', the longest for ' . $oldestWait . ' day' . ($oldestWait === 1 ? '' : 's') : '') . '.', 'tab' => 'circles'];
        if ($moves > 0) $out[] = ['level' => 'warning', 'text' => $moves . ' request' . ($moves === 1 ? '' : 's') . ' to move circle, waiting for staff.', 'tab' => 'circles'];
        if ($comments > 0) $out[] = ['level' => 'warning', 'text' => $comments . ' comment' . ($comments === 1 ? '' : 's') . ' on Leads waiting for moderation.', 'tab' => 'circles'];
        if ($overdue > 0) $out[] = ['level' => 'warning', 'text' => $overdue . ' commitment' . ($overdue === 1 ? '' : 's') . ' past their date and still open.', 'tab' => 'circles'];
        $rank = ['critical' => 0, 'serious' => 1, 'warning' => 2];
        usort($out, static fn($a, $b) => $rank[$a['level']] <=> $rank[$b['level']]);
        return $out;
    }
}
