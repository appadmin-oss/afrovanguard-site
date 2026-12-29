<?php
/**
 * lib/InfluenceReports.php — COI Phase 5: the Influence Report, written together (ADR 0017).
 *
 * One report per circle member per programme session, over the dates CACENTRE
 * sends (lib/ProgrammeSessions.php), not fixed quarters.
 *
 * Collaborative by design. Three people write it and one thread holds the talk:
 *   facts      counted from records, never typed: Influence Sessions, commitments,
 *              partner check-ins, territories, journal entries the member shared,
 *              Academy certificates. Frozen when the Lead sends it for review.
 *   member     a reflection, and evidence for each of the seven values in their words.
 *   lead       an assessment, evidence for each value, and a recommendation.
 *   partners   each COI partner may add one note of what they witnessed.
 *   thread     member and Lead comment in one place. A member's correction to a
 *              fact goes to the Lead and to staff, and holds the report open
 *              until someone resolves it.
 *
 * No score, index or percentage per value (plan: not until leadership approves a
 * method). Each value shows evidence.
 *
 *   draft  → review (the Lead sends it; 14 days to correct facts) → final
 *   final  comes when the member agrees, or when review ends with no open correction.
 */
declare(strict_types=1);

final class InfluenceReports
{
    public const REVIEW_DAYS = 14;
    /** After a session ends, the cron opens drafts for this many days. */
    public const OPEN_WITHIN_DAYS = 30;
    public const RECOMMENDATIONS = [
        'grow'    => 'Keep growing at this level',
        'ready'   => 'Ready to be considered for the next level',
        'support' => 'Needs extra support next session',
    ];
    public const MAX_TEXT = 4000;
    public const MAX_NOTE = 1200;

    private static bool $ready = false;
    private static ?array $values = null;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        CircleSessions::ensure();
        InfluenceJournal::ensure();
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS influence_reports (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id INTEGER NOT NULL DEFAULT 0,
            lead_id INTEGER NOT NULL DEFAULT 0,
            circle_id INTEGER NOT NULL DEFAULT 0,
            session_id VARCHAR(24) NOT NULL DEFAULT '',
            session_label VARCHAR(120) NOT NULL DEFAULT '',
            period_from VARCHAR(10) NOT NULL DEFAULT '',
            period_to VARCHAR(10) NOT NULL DEFAULT '',
            status VARCHAR(10) NOT NULL DEFAULT 'draft',
            facts_json TEXT,
            member_reflection TEXT,
            member_values_json TEXT,
            lead_assessment TEXT,
            lead_values_json TEXT,
            recommendation VARCHAR(12) NOT NULL DEFAULT '',
            review_ends_at VARCHAR(32) NOT NULL DEFAULT '',
            finalised_at VARCHAR(32) NOT NULL DEFAULT '',
            finalised_how VARCHAR(12) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS influence_report_witness (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            report_id INTEGER NOT NULL DEFAULT 0,
            author_id INTEGER NOT NULL DEFAULT 0,
            body TEXT,
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS influence_report_thread (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            report_id INTEGER NOT NULL DEFAULT 0,
            author_id INTEGER NOT NULL DEFAULT 0,
            author_label VARCHAR(191) NOT NULL DEFAULT '',
            kind VARCHAR(12) NOT NULL DEFAULT 'comment',
            body TEXT,
            resolved_at VARCHAR(32) NOT NULL DEFAULT '',
            resolved_by VARCHAR(191) NOT NULL DEFAULT '',
            resolution VARCHAR(1200) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        foreach (['CREATE UNIQUE INDEX IF NOT EXISTS ux_ireport_member_session ON influence_reports(member_id, session_id)',
                  'CREATE INDEX IF NOT EXISTS ix_ireport_lead ON influence_reports(lead_id, status)',
                  'CREATE UNIQUE INDEX IF NOT EXISTS ux_ireport_witness ON influence_report_witness(report_id, author_id)',
                  'CREATE INDEX IF NOT EXISTS ix_ireport_thread ON influence_report_thread(report_id, id)'] as $ix) {
            try { Database::execSchema($pdo, $ix); } catch (Throwable $e) {}
        }
    }

    private static function now(?int $t = null): string { return gmdate('Y-m-d H:i:s', $t ?? time()); }

    /** The seven values: key => [name, one line]. From lib/philosophy_content.php. */
    public static function values(): array
    {
        if (self::$values !== null) return self::$values;
        $file = defined('AV_ROOT') ? AV_ROOT . '/lib/philosophy_content.php' : __DIR__ . '/philosophy_content.php';
        $c = is_file($file) ? (array) (require $file) : [];
        $out = [];
        foreach ((array) ($c['tenets'] ?? []) as $t) {
            if (!is_array($t) || !isset($t[0])) continue;
            $key = strtolower((string) strtok((string) $t[0], ' '));
            $out[$key] = [(string) $t[0], (string) ($t[1] ?? '')];
        }
        return self::$values = $out;
    }

    /* ── reads ─────────────────────────────────────────────────── */

    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM influence_reports WHERE id = ?'); $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** The partners of the member as they are now, who may add a note. */
    private static function partnerIds(array $r): array
    {
        $place = Circles::placeOf((int) $r['member_id']);
        if (!$place || $place['status'] !== 'active' || (int) $place['circle_id'] !== (int) $r['circle_id']) return [];
        return array_map(fn ($p) => (int) $p['id'], Circles::partnersOf((int) $r['member_id']));
    }

    /** member | lead | partner | null. Staff read through the Studio, never through this. */
    public static function roleOf(array $r, int $uid): ?string
    {
        if ($uid <= 0) return null;
        if ((int) $r['member_id'] === $uid) return 'member';
        if ((int) $r['lead_id'] === $uid) {
            // A Lead whose member has moved on keeps a final report for the record, nothing still open.
            if ($r['status'] === 'final') return 'lead';
            $place = Circles::placeOf((int) $r['member_id']);
            return $place && $place['status'] === 'active' && (int) $place['circle_id'] === (int) $r['circle_id'] ? 'lead' : null;
        }
        if (in_array($uid, self::partnerIds($r), true)) return 'partner';
        return null;
    }

    /**
     * The report as $uid may see it. A partner sees only the member's name, the
     * session and their own note: not the facts, the assessment or the thread.
     */
    public static function view(int $id, int $uid): ?array
    {
        self::ensure();
        $r = self::get($id);
        if (!$r) return null;
        $role = self::roleOf($r, $uid);
        if ($role === null) return null;
        return self::shape($r, $role, $uid);
    }

    /** Full shape for staff (Studio). */
    public static function staffView(int $id): ?array
    {
        $r = self::get($id);
        return $r ? self::shape($r, 'staff', 0) : null;
    }

    private static function names(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $st = Database::pdo()->prepare('SELECT id, name FROM lms_users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $u) $out[(int) $u['id']] = (string) $u['name'];
        return $out;
    }

    private static function shape(array $r, string $role, int $uid): array
    {
        $names = self::names([(int) $r['member_id'], (int) $r['lead_id']]);
        $base = [
            'id' => (int) $r['id'], 'role' => $role, 'status' => (string) $r['status'],
            'member_id' => (int) $r['member_id'], 'member' => $names[(int) $r['member_id']] ?? '',
            'lead_id' => (int) $r['lead_id'], 'lead' => $names[(int) $r['lead_id']] ?? '',
            'session_id' => (string) $r['session_id'], 'session' => (string) $r['session_label'],
            'from' => (string) $r['period_from'], 'to' => (string) $r['period_to'],
        ];
        $wst = Database::pdo()->prepare('SELECT w.*, u.name FROM influence_report_witness w JOIN lms_users u ON u.id = w.author_id WHERE w.report_id = ? ORDER BY w.id');
        $wst->execute([(int) $r['id']]);
        $witness = array_map(fn ($w) => ['author_id' => (int) $w['author_id'], 'name' => (string) $w['name'], 'body' => (string) $w['body'], 'at' => (string) $w['updated_at']], $wst->fetchAll(PDO::FETCH_ASSOC) ?: []);
        if ($role === 'partner') {
            $mine = array_values(array_filter($witness, fn ($w) => $w['author_id'] === $uid));
            return $base + ['my_note' => $mine[0]['body'] ?? '', 'can_note' => $r['status'] !== 'final'];
        }
        $facts = $r['status'] === 'draft' ? self::facts((int) $r['member_id'], (int) $r['circle_id'], (string) $r['period_from'], (string) $r['period_to'])
                                          : (json_decode((string) $r['facts_json'], true) ?: []);
        $open = 0;
        $thread = [];
        $tst = Database::pdo()->prepare('SELECT * FROM influence_report_thread WHERE report_id = ? ORDER BY id');
        $tst->execute([(int) $r['id']]);
        foreach ($tst->fetchAll(PDO::FETCH_ASSOC) ?: [] as $t) {
            if ($t['kind'] === 'correction' && $t['resolved_at'] === '') $open++;
            $thread[] = ['id' => (int) $t['id'], 'author_id' => (int) $t['author_id'], 'author' => (string) $t['author_label'], 'kind' => (string) $t['kind'],
                         'body' => (string) $t['body'], 'at' => (string) $t['created_at'],
                         'resolved' => $t['resolved_at'] !== '', 'resolved_by' => (string) $t['resolved_by'], 'resolution' => (string) $t['resolution']];
        }
        $partners = [];
        foreach (self::partnerIds($r) as $pid) $partners[] = $pid;
        $mv = json_decode((string) $r['member_values_json'], true) ?: [];
        $lv = json_decode((string) $r['lead_values_json'], true) ?: [];
        $values = [];
        foreach (self::values() as $k => [$name, $line]) $values[] = ['key' => $k, 'name' => $name, 'line' => $line, 'member' => (string) ($mv[$k] ?? ''), 'lead' => (string) ($lv[$k] ?? '')];
        return $base + [
            'facts' => $facts, 'values' => $values,
            'reflection' => (string) $r['member_reflection'], 'assessment' => (string) $r['lead_assessment'],
            'recommendation' => (string) $r['recommendation'], 'recommendation_label' => self::RECOMMENDATIONS[$r['recommendation']] ?? '',
            'witness' => $witness, 'partners_expected' => count($partners),
            'thread' => $thread, 'open_corrections' => $open,
            'review_ends_at' => (string) $r['review_ends_at'], 'finalised_at' => (string) $r['finalised_at'], 'finalised_how' => (string) $r['finalised_how'],
            'progress' => [
                'reflection' => trim((string) $r['member_reflection']) !== '',
                'member_values' => count(array_filter($mv, fn ($v) => trim((string) $v) !== '')),
                'assessment' => trim((string) $r['lead_assessment']) !== '' && $r['recommendation'] !== '',
                'lead_values' => count(array_filter($lv, fn ($v) => trim((string) $v) !== '')),
                'witness' => count($witness),
            ],
            'can' => [
                'edit_member' => $role === 'member' && $r['status'] !== 'final',
                'edit_lead' => $role === 'lead' && $r['status'] !== 'final',
                'send' => $role === 'lead' && $r['status'] === 'draft',
                'agree' => $role === 'member' && $r['status'] === 'review' && $open === 0,
                'correct' => $role === 'member' && $r['status'] === 'review',
                'comment' => in_array($role, ['member', 'lead'], true) && $r['status'] !== 'final',
                'resolve' => in_array($role, ['lead', 'staff'], true) && $r['status'] !== 'final',
            ],
        ];
    }

    /**
     * Every fact counted from records for $uid between $from and $to (Lagos dates,
     * inclusive). Private journal entries are not counted, not even as a number.
     */
    public static function facts(int $uid, int $circleId, string $from, string $to): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $a = $from . ' 00:00:00'; $b = $to . ' 23:59:59';
        $st = $pdo->prepare("SELECT s.attendance, COUNT(*) FROM mentor_sessions s JOIN mentorships m ON m.id = s.mentorship_id
            WHERE m.mentee_id = ? AND s.circle_session_id > 0 AND s.scheduled_at BETWEEN ? AND ? GROUP BY s.attendance");
        $st->execute([$uid, $a, $b]);
        $sess = ['attended' => 0, 'missed' => 0, 'unmarked' => 0];
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$k, $n]) {
            $sess[$k === 'attended' ? 'attended' : ($k === 'missed' ? 'missed' : 'unmarked')] += (int) $n;
        }
        $st = $pdo->prepare("SELECT status, COUNT(*) FROM commitments WHERE member_id = ? AND due BETWEEN ? AND ? AND status <> 'cancelled' GROUP BY status");
        $st->execute([$uid, $from, $to . ' 23:59:59']);
        $cm = ['done' => 0, 'missed' => 0, 'open' => 0];
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$k, $n]) if (isset($cm[$k])) $cm[$k] += (int) $n;
        $st = $pdo->prepare('SELECT COUNT(*) FROM circle_checkins k JOIN commitments c ON c.id = k.commitment_id WHERE c.member_id = ? AND k.created_at BETWEEN ? AND ?');
        $st->execute([$uid, $a, $b]); $recv = (int) $st->fetchColumn();
        $st = $pdo->prepare('SELECT COUNT(*) FROM circle_checkins WHERE partner_id = ? AND created_at BETWEEN ? AND ?');
        $st->execute([$uid, $a, $b]); $gave = (int) $st->fetchColumn();
        // Territories: the ones the member picked, with commitments due and shared entries in the period.
        $terr = [];
        foreach (InfluenceJournal::territoriesOf($uid) as $t) $terr[$t] = ['label' => InfluenceJournal::label($t), 'done' => 0, 'missed' => 0, 'open' => 0, 'shared' => 0];
        $st = $pdo->prepare("SELECT territory, status, COUNT(*) FROM commitments WHERE member_id = ? AND territory <> '' AND due BETWEEN ? AND ? GROUP BY territory, status");
        $st->execute([$uid, $from, $to . ' 23:59:59']);
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$t, $s, $n]) if (isset($terr[$t]) && isset($terr[$t][$s])) $terr[$t][$s] += (int) $n;
        $st = $pdo->prepare("SELECT territory, COUNT(*) FROM influence_journal WHERE author_id = ? AND kind IN ('lead','shareable') AND territory <> '' AND created_at BETWEEN ? AND ? GROUP BY territory");
        $st->execute([$uid, $a, $b]);
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$t, $n]) if (isset($terr[$t])) $terr[$t]['shared'] = (int) $n;
        $st = $pdo->prepare("SELECT kind, COUNT(*) FROM influence_journal WHERE author_id = ? AND kind IN ('lead','shareable') AND created_at BETWEEN ? AND ? GROUP BY kind");
        $st->execute([$uid, $a, $b]);
        $jr = ['lead' => 0, 'shareable' => 0];
        foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$k, $n]) $jr[$k] = (int) $n;
        $training = [];
        try {
            $st = $pdo->prepare("SELECT c.issued_at, co.title FROM certificates c LEFT JOIN courses co ON co.id = c.course_id WHERE c.user_id = ? AND c.issued_at BETWEEN ? AND ? ORDER BY c.issued_at");
            $st->execute([$uid, $a, $b]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) $training[] = ['title' => (string) ($c['title'] ?? 'A course'), 'at' => substr((string) $c['issued_at'], 0, 10)];
        } catch (Throwable $e) { /* no Academy tables on this install */ }
        return ['sessions' => $sess, 'commitments' => $cm, 'checkins' => ['received' => $recv, 'given' => $gave],
                'territories' => array_values($terr), 'journal' => ['shared_with_lead' => $jr['lead'] + $jr['shareable'], 'stories' => $jr['shareable']],
                'training' => $training, 'counted_at' => self::now()];
    }

    /** Reports $uid takes part in: theirs, the ones they lead, and the ones they may add a partner note to. */
    public static function forUser(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM influence_reports WHERE member_id = ? OR lead_id = ? ORDER BY period_to DESC, id DESC LIMIT 100');
        $st->execute([$uid, $uid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        // Partner notes: reports of members whose partner the user is now, still open.
        foreach (Circles::partnersOf($uid) as $p) {
            $q = Database::pdo()->prepare("SELECT * FROM influence_reports WHERE member_id = ? AND status <> 'final' ORDER BY id DESC LIMIT 2");
            $q->execute([(int) $p['id']]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $rows[] = $r;
        }
        $names = self::names(array_merge(array_column($rows, 'member_id'), array_column($rows, 'lead_id')));
        $out = [];
        foreach ($rows as $r) {
            $role = self::roleOf($r, $uid);
            if ($role === null) continue;
            $out[(int) $r['id']] = ['id' => (int) $r['id'], 'role' => $role, 'status' => (string) $r['status'], 'session' => (string) $r['session_label'],
                                    'member' => $names[(int) $r['member_id']] ?? '', 'review_ends_at' => (string) $r['review_ends_at']];
        }
        return array_values($out);
    }

    /* ── opening ───────────────────────────────────────────────── */

    /**
     * Open a draft for one member and one programme session. The member must be
     * active in an open circle; the report belongs to that circle's Lead.
     */
    public static function open(int $memberId, array $session): array
    {
        self::ensure();
        $sid = (string) ($session['session_id'] ?? '');
        if ($sid === '' || empty($session['start_date']) || empty($session['end_date'])) return ['ok' => false, 'error' => 'That programme session was not found.'];
        $place = Circles::placeOf($memberId);
        if (!$place || $place['status'] !== 'active') return ['ok' => false, 'error' => 'This member is not in a circle.'];
        $c = Circles::get((int) $place['circle_id']);
        if (!$c || $c['status'] !== 'open') return ['ok' => false, 'error' => 'This member is not in an open circle.'];
        $st = Database::pdo()->prepare('SELECT id FROM influence_reports WHERE member_id = ? AND session_id = ?');
        $st->execute([$memberId, $sid]);
        if ($x = (int) ($st->fetchColumn() ?: 0)) { self::followMember($memberId); return ['ok' => true, 'id' => $x, 'existing' => true]; }
        $now = self::now();
        try {
            Database::pdo()->prepare('INSERT INTO influence_reports (member_id, lead_id, circle_id, session_id, session_label, period_from, period_to, status, member_values_json, lead_values_json, created_at, updated_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$memberId, (int) $c['lead_id'], (int) $c['id'], $sid, (string) ($session['label'] ?? $sid), (string) $session['start_date'], (string) $session['end_date'], 'draft', '{}', '{}', $now, $now]);
        } catch (Throwable $e) {
            error_log('[ireports] open: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not open the report.'];
        }
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId()];
    }

    /**
     * Reports not yet final follow the member to their current circle: its Lead
     * takes them over, and the old Lead loses them. The Lead's part starts again,
     * since it was the old Lead's view; a report in review goes back to draft.
     * Called when staff move a member, and when a report is opened again.
     */
    public static function followMember(int $memberId): int
    {
        self::ensure();
        $place = Circles::placeOf($memberId);
        if (!$place || $place['status'] !== 'active') return 0;
        $c = Circles::get((int) $place['circle_id']);
        if (!$c || $c['status'] !== 'open') return 0;
        $st = Database::pdo()->prepare("SELECT * FROM influence_reports WHERE member_id = ? AND status IN ('draft','review') AND circle_id <> ?");
        $st->execute([$memberId, (int) $c['id']]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            Database::pdo()->prepare("UPDATE influence_reports SET lead_id = ?, circle_id = ?, status = 'draft', lead_assessment = '', lead_values_json = '{}', recommendation = '', review_ends_at = '', updated_at = ? WHERE id = ?")
                ->execute([(int) $c['lead_id'], (int) $c['id'], self::now(), (int) $r['id']]);
            self::post((int) $r['id'], 0, 'note', 'The member moved to another circle. Their new Circle Lead now writes the Lead\'s part.', 'Afrovanguard');
            self::notify((int) $c['lead_id'], 'An Influence Report for a new member', 'A member who has joined your circle has an Influence Report for ' . $r['session_label'] . ' still open. Write your part when you know them.', (int) $r['id']);
            $n++;
        }
        return $n;
    }

    /** The Lead opens drafts for every member of their circle for a session. */
    public static function openForCircle(int $leadId, int $circleId, string $sessionId): array
    {
        self::ensure();
        $c = Circles::get($circleId);
        if (!$c || (int) $c['lead_id'] !== $leadId || $c['status'] !== 'open') return ['ok' => false, 'error' => 'You can only start reports for an open circle you lead.'];
        $s = ProgrammeSessions::find($sessionId);
        if (!$s) return ['ok' => false, 'error' => 'That programme session was not found.'];
        if ($s['state'] === 'upcoming') return ['ok' => false, 'error' => 'That session has not started yet.'];
        $made = 0;
        $st = Database::pdo()->prepare("SELECT user_id FROM circle_members WHERE circle_id = ? AND status = 'active'");
        $st->execute([$circleId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $mid) {
            $r = self::open((int) $mid, $s);
            if (!empty($r['ok']) && empty($r['existing'])) { $made++; self::notify((int) $mid, 'Your Influence Report for ' . $s['label'], 'Your Circle Lead has started your Influence Report for ' . $s['label'] . '. Add your reflection and, for each value, what you did. Your Lead writes their part alongside yours.', (int) $r['id']); }
        }
        return ['ok' => true, 'opened' => $made];
    }

    /* ── writing together ──────────────────────────────────────── */

    private static function clip(string $s, int $max): string { return mb_substr(trim(str_replace("\r\n", "\n", $s)), 0, $max); }

    private static function cleanValues(array $in): array
    {
        $out = [];
        foreach (self::values() as $k => $_) if (isset($in[$k])) $out[$k] = self::clip((string) $in[$k], self::MAX_NOTE);
        return $out;
    }

    /** The member's part: reflection and per-value evidence. Allowed until final. */
    public static function saveMember(int $uid, int $id, array $in): array
    {
        self::ensure();
        $r = self::get($id);
        if (!$r || (int) $r['member_id'] !== $uid) return ['ok' => false, 'error' => 'That report was not found.'];
        if ($r['status'] === 'final') return ['ok' => false, 'error' => 'This report is final.'];
        $vals = array_merge(json_decode((string) $r['member_values_json'], true) ?: [], self::cleanValues((array) ($in['values'] ?? [])));
        $refl = array_key_exists('reflection', $in) ? self::clip((string) $in['reflection'], self::MAX_TEXT) : (string) $r['member_reflection'];
        Database::pdo()->prepare('UPDATE influence_reports SET member_reflection = ?, member_values_json = ?, updated_at = ? WHERE id = ?')
            ->execute([$refl, json_encode($vals, JSON_UNESCAPED_UNICODE), self::now(), $id]);
        return ['ok' => true];
    }

    /** The Lead's part: assessment, per-value evidence, recommendation. Allowed until final; a change in review is noted in the thread. */
    public static function saveLead(int $uid, int $id, array $in): array
    {
        self::ensure();
        $r = self::get($id);
        if (!$r || self::roleOf($r, $uid) !== 'lead') return ['ok' => false, 'error' => 'That report was not found.'];
        if ($r['status'] === 'final') return ['ok' => false, 'error' => 'This report is final.'];
        $rec = array_key_exists('recommendation', $in) ? (string) $in['recommendation'] : (string) $r['recommendation'];
        if ($rec !== '' && !isset(self::RECOMMENDATIONS[$rec])) return ['ok' => false, 'error' => 'Choose one of the recommendations.'];
        $vals = array_merge(json_decode((string) $r['lead_values_json'], true) ?: [], self::cleanValues((array) ($in['values'] ?? [])));
        $as = array_key_exists('assessment', $in) ? self::clip((string) $in['assessment'], self::MAX_TEXT) : (string) $r['lead_assessment'];
        Database::pdo()->prepare('UPDATE influence_reports SET lead_assessment = ?, lead_values_json = ?, recommendation = ?, updated_at = ? WHERE id = ?')
            ->execute([$as, json_encode($vals, JSON_UNESCAPED_UNICODE), $rec, self::now(), $id]);
        if ($r['status'] === 'review' && ($as !== (string) $r['lead_assessment'] || $rec !== (string) $r['recommendation'] || $vals !== (json_decode((string) $r['lead_values_json'], true) ?: []))) {
            // The member must see the change and have the full review period again before it can go final.
            Database::pdo()->prepare('UPDATE influence_reports SET review_ends_at = ? WHERE id = ?')->execute([self::now(time() + self::REVIEW_DAYS * 86400), $id]);
            self::post($id, $uid, 'note', 'The Lead updated their assessment during review. ' . self::REVIEW_DAYS . ' days to review it again.');
            self::notify((int) $r['member_id'], 'Your Influence Report was changed', 'Your Circle Lead changed their part of your Influence Report for ' . $r['session_label'] . ' while you were reviewing it. You have ' . self::REVIEW_DAYS . ' days from now to read it again, correct any fact, or agree.', $id);
        }
        return ['ok' => true];
    }

    /** A partner's note of what they witnessed. One per partner, editable until final. */
    public static function saveWitness(int $uid, int $id, string $body): array
    {
        self::ensure();
        $r = self::get($id);
        if (!$r || self::roleOf($r, $uid) !== 'partner') return ['ok' => false, 'error' => 'Only the member\'s COI partner can add a note.'];
        if ($r['status'] === 'final') return ['ok' => false, 'error' => 'This report is final.'];
        $body = self::clip($body, self::MAX_NOTE);
        if (mb_strlen($body) < 10) return ['ok' => false, 'error' => 'Write a sentence or two about what you saw them do.'];
        $now = self::now();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id FROM influence_report_witness WHERE report_id = ? AND author_id = ?'); $st->execute([$id, $uid]);
        if ($w = (int) ($st->fetchColumn() ?: 0)) $pdo->prepare('UPDATE influence_report_witness SET body = ?, updated_at = ? WHERE id = ?')->execute([$body, $now, $w]);
        else $pdo->prepare('INSERT INTO influence_report_witness (report_id, author_id, body, created_at, updated_at) VALUES (?,?,?,?,?)')->execute([$id, $uid, $body, $now, $now]);
        return ['ok' => true];
    }

    private static function post(int $id, int $authorId, string $kind, string $body, string $label = ''): int
    {
        if ($label === '') { $n = self::names([$authorId]); $label = $n[$authorId] ?? 'Someone'; }
        Database::pdo()->prepare('INSERT INTO influence_report_thread (report_id, author_id, author_label, kind, body, created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$id, $authorId, $label, $kind, $body, self::now()]);
        return (int) Database::pdo()->lastInsertId();
    }

    /** A comment from the member or the Lead. Told to the other. */
    public static function comment(int $uid, int $id, string $body): array
    {
        self::ensure();
        $r = self::get($id);
        $role = $r ? self::roleOf($r, $uid) : null;
        if (!in_array($role, ['member', 'lead'], true)) return ['ok' => false, 'error' => 'Only the member and their Lead talk here.'];
        if ($r['status'] === 'final') return ['ok' => false, 'error' => 'This report is final.'];
        $body = self::clip($body, self::MAX_NOTE);
        if ($body === '') return ['ok' => false, 'error' => 'Write something first.'];
        $tid = self::post($id, $uid, 'comment', $body);
        $other = $role === 'member' ? (int) $r['lead_id'] : (int) $r['member_id'];
        self::notify($other, 'A comment on the Influence Report for ' . $r['session_label'], 'There is a new comment on the Influence Report for ' . $r['session_label'] . '.', $id);
        return ['ok' => true, 'id' => $tid];
    }

    /** The member says a fact is wrong. Goes to the Lead and to staff; holds the report open until resolved. */
    public static function correct(int $uid, int $id, string $body): array
    {
        self::ensure();
        $r = self::get($id);
        if (!$r || (int) $r['member_id'] !== $uid) return ['ok' => false, 'error' => 'That report was not found.'];
        if ($r['status'] !== 'review') return ['ok' => false, 'error' => 'Corrections are for a report in review. While it is a draft, say it in a comment.'];
        $body = self::clip($body, self::MAX_NOTE);
        if (mb_strlen($body) < 10) return ['ok' => false, 'error' => 'Say which fact is wrong and what it should be.'];
        $tid = self::post($id, $uid, 'correction', $body);
        self::notify((int) $r['lead_id'], 'A correction to an Influence Report', 'A member has asked for a fact in their Influence Report for ' . $r['session_label'] . ' to be corrected. The report stays open until it is resolved.', $id);
        self::alertStaff('A correction to an Influence Report', 'A member has asked for a fact in their Influence Report for ' . $r['session_label'] . ' to be corrected. Their Lead has been told. Resolve it in Studio > Mentorship > Circles if the Lead cannot.');
        return ['ok' => true, 'id' => $tid];
    }

    /** The Lead (or staff, with $staff set) resolves a correction with a note. */
    public static function resolve(int $uid, int $threadId, string $note, string $staff = '', int $actorUid = 0): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM influence_report_thread WHERE id = ? AND kind = 'correction'"); $st->execute([$threadId]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) return ['ok' => false, 'error' => 'That correction was not found.'];
        if ($t['resolved_at'] !== '') return ['ok' => false, 'error' => 'That correction is already resolved.'];
        $r = self::get((int) $t['report_id']);
        if (!$r || $r['status'] === 'final') return ['ok' => false, 'error' => 'This report is final.'];
        if ($staff === '' && self::roleOf($r, $uid) !== 'lead') return ['ok' => false, 'error' => 'Only the Lead or staff can resolve a correction.'];
        if ($staff !== '' && $actorUid > 0 && in_array($actorUid, [(int) $r['member_id'], (int) $r['lead_id']], true)
            && !AdminRoles::alone($actorUid, 'people', 'Resolved a correction on an influence report about them or written by them', 'influence_report:' . (int) $r['id'])) return ['ok' => false, 'error' => 'This report is about you or written by you, so somebody else must resolve it.'];
        $note = self::clip($note, self::MAX_NOTE);
        if (mb_strlen($note) < 5) return ['ok' => false, 'error' => 'Say what was done about it.'];
        $by = $staff !== '' ? 'Staff' : (self::names([$uid])[$uid] ?? 'The Lead');
        Database::pdo()->prepare('UPDATE influence_report_thread SET resolved_at = ?, resolved_by = ?, resolution = ? WHERE id = ?')->execute([self::now(), $by, $note, $threadId]);
        // A resolution may change what was counted: count again, unless it was the member's own recollection only.
        Database::pdo()->prepare('UPDATE influence_reports SET facts_json = ?, updated_at = ? WHERE id = ?')
            ->execute([json_encode(self::facts((int) $r['member_id'], (int) $r['circle_id'], (string) $r['period_from'], (string) $r['period_to']), JSON_UNESCAPED_UNICODE), self::now(), (int) $r['id']]);
        self::notify((int) $r['member_id'], 'Your correction was answered', $by . ' answered your correction to the Influence Report for ' . $r['session_label'] . ': ' . $note, (int) $r['id']);
        return ['ok' => true];
    }

    /* ── review and final ──────────────────────────────────────── */

    /** The Lead sends it to the member: facts frozen, 14 days to correct. Needs the Lead's assessment and recommendation. */
    public static function send(int $uid, int $id, ?int $now = null): array
    {
        self::ensure();
        $r = self::get($id);
        if (!$r || self::roleOf($r, $uid) !== 'lead') return ['ok' => false, 'error' => 'That report was not found.'];
        if ($r['status'] !== 'draft') return ['ok' => false, 'error' => 'This report has already been sent.'];
        if (mb_strlen(trim((string) $r['lead_assessment'])) < 20) return ['ok' => false, 'error' => 'Write your assessment first.'];
        if (!isset(self::RECOMMENDATIONS[$r['recommendation']])) return ['ok' => false, 'error' => 'Choose a recommendation first.'];
        $t = $now ?? time();
        $facts = self::facts((int) $r['member_id'], (int) $r['circle_id'], (string) $r['period_from'], (string) $r['period_to']);
        Database::pdo()->prepare("UPDATE influence_reports SET status = 'review', facts_json = ?, review_ends_at = ?, updated_at = ? WHERE id = ? AND status = 'draft'")
            ->execute([json_encode($facts, JSON_UNESCAPED_UNICODE), self::now($t + self::REVIEW_DAYS * 86400), self::now($t), $id]);
        self::post($id, $uid, 'note', 'Sent for review. ' . self::REVIEW_DAYS . ' days to correct any fact.');
        self::notify((int) $r['member_id'], 'Your Influence Report is ready to review', 'Your Circle Lead has finished their part of your Influence Report for ' . $r['session_label'] . '. You have ' . self::REVIEW_DAYS . ' days to read it and correct any fact. When you are happy with it, mark it agreed.', $id);
        return ['ok' => true];
    }

    /** The member agrees: final now, if no correction is open. */
    public static function agree(int $uid, int $id): array
    {
        self::ensure();
        $r = self::get($id);
        if (!$r || (int) $r['member_id'] !== $uid) return ['ok' => false, 'error' => 'That report was not found.'];
        if ($r['status'] !== 'review') return ['ok' => false, 'error' => 'Only a report in review can be agreed.'];
        if (self::openCorrections($id) > 0) return ['ok' => false, 'error' => 'A correction is still open. It has to be resolved first.'];
        self::finalise($r, 'agreed');
        return ['ok' => true];
    }

    private static function openCorrections(int $id): int
    {
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM influence_report_thread WHERE report_id = ? AND kind = 'correction' AND resolved_at = ''");
        $st->execute([$id]);
        return (int) $st->fetchColumn();
    }

    private static function finalise(array $r, string $how): void
    {
        Database::pdo()->prepare("UPDATE influence_reports SET status = 'final', finalised_at = ?, finalised_how = ?, updated_at = ? WHERE id = ? AND status = 'review'")
            ->execute([self::now(), $how, self::now(), (int) $r['id']]);
        self::post((int) $r['id'], 0, 'note', $how === 'agreed' ? 'Agreed by the member. The report is final.' : 'The review period ended. The report is final.', 'Afrovanguard');
        foreach ([(int) $r['member_id'], (int) $r['lead_id']] as $who) {
            self::notify($who, 'Influence Report final: ' . $r['session_label'], 'The Influence Report for ' . $r['session_label'] . ' is now final. It stays in the portal for you to read.', (int) $r['id']);
        }
    }

    /**
     * The cron: open drafts for the session that ended most recently (within
     * OPEN_WITHIN_DAYS), and finalise reviews whose 14 days are up with no
     * open correction. Returns [opened, finalised].
     */
    public static function sweep(?int $now = null): array
    {
        self::ensure();
        $t = $now ?? time();
        $today = ProgrammeSessions::today($t);
        $opened = 0;
        $last = null;
        foreach ((array) (ProgrammeSessions::calendar()['sessions'] ?? []) as $s) {
            if (($s['end_date'] ?? '') < $today && (!$last || $s['end_date'] > $last['end_date'])) $last = $s;
        }
        if ($last && (strtotime($today) - strtotime($last['end_date'])) <= self::OPEN_WITHIN_DAYS * 86400) {
            $sess = ProgrammeSessions::shape($last, $today);
            $st = Database::pdo()->query("SELECT m.user_id FROM circle_members m JOIN circles c ON c.id = m.circle_id WHERE m.status = 'active' AND c.status = 'open'");
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $mid) {
                $r = self::open((int) $mid, $sess);
                if (!empty($r['ok']) && empty($r['existing'])) {
                    $opened++;
                    self::notify((int) $mid, 'Your Influence Report for ' . $sess['label'], $sess['label'] . ' has ended. Your Influence Report is open: add your reflection and, for each value, what you did. Your Lead writes their part alongside yours.', (int) $r['id']);
                }
            }
        }
        $fin = 0;
        $st = Database::pdo()->prepare("SELECT * FROM influence_reports WHERE status = 'review' AND review_ends_at <> '' AND review_ends_at <= ?");
        $st->execute([self::now($t)]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            if (self::openCorrections((int) $r['id']) > 0) continue;
            self::finalise($r, 'expired');
            $fin++;
        }
        return ['opened' => $opened, 'finalised' => $fin];
    }

    /* ── staff ─────────────────────────────────────────────────── */

    /** For the Studio: counts by status, and every report with an open correction. */
    public static function staffSummary(): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $counts = ['draft' => 0, 'review' => 0, 'final' => 0];
        foreach ($pdo->query('SELECT status, COUNT(*) FROM influence_reports GROUP BY status')->fetchAll(PDO::FETCH_NUM) ?: [] as [$s, $n]) $counts[$s] = (int) $n;
        $rows = $pdo->query("SELECT t.id AS thread_id, t.body, t.created_at, r.id, r.session_label, m.name AS member, l.name AS lead
            FROM influence_report_thread t JOIN influence_reports r ON r.id = t.report_id
            LEFT JOIN lms_users m ON m.id = r.member_id LEFT JOIN lms_users l ON l.id = r.lead_id
            WHERE t.kind = 'correction' AND t.resolved_at = '' AND r.status <> 'final' ORDER BY t.id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return ['counts' => $counts, 'corrections' => array_map(fn ($x) => ['thread_id' => (int) $x['thread_id'], 'report_id' => (int) $x['id'], 'session' => (string) $x['session_label'],
            'member' => (string) $x['member'], 'lead' => (string) $x['lead'], 'body' => (string) $x['body'], 'at' => (string) $x['created_at']], $rows)];
    }

    /* ── mail ──────────────────────────────────────────────────── */

    private static function notify(int $userId, string $subject, string $line, int $reportId): void
    {
        if ($userId <= 0 || !class_exists('Mailer')) return;
        try {
            $st = Database::pdo()->prepare('SELECT name, email FROM lms_users WHERE id = ?'); $st->execute([$userId]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if (!$u || empty($u['email'])) return;
            $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
            $html = Mailer::shell('Influence Report', ['Hi ' . htmlspecialchars((string) $u['name'], ENT_QUOTES, 'UTF-8') . ',', htmlspecialchars($line, ENT_QUOTES, 'UTF-8')],
                ['text' => 'Open the report', 'url' => $site . '/coi/report/?id=' . $reportId]);
            Mailer::send((string) $u['email'], $subject, $html);
        } catch (Throwable $e) { error_log('[ireports] notify: ' . $e->getMessage()); }
    }

    private static function alertStaff(string $subject, string $line): void
    {
        if (!class_exists('Mailer') || !class_exists('AdminRoles')) return;
        $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
        try {
            $to = [];
            foreach (AdminRoles::list() as $a) {
                $e = trim((string) ($a['email'] ?? ''));
                if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && in_array((string) ($a['role'] ?? ''), ['superadmin', 'admin'], true)) $to[] = $e;
            }
            if (!$to) return;
            $html = Mailer::shell('Influence Report', [htmlspecialchars($line, ENT_QUOTES, 'UTF-8')], ['url' => $site . '/admin/#mentorship', 'text' => 'Open the Studio'], $subject);
            foreach (array_slice(array_unique($to), 0, 10) as $addr) { try { @Mailer::send($addr, $subject, $html); } catch (Throwable $e) {} }
        } catch (Throwable $e) { error_log('[ireports] staff alert: ' . $e->getMessage()); }
    }
}
