<?php
/**
 * lib/CircleSessions.php — the weekly Influence Session (COI Phase 2).
 *
 * The plan is docs/circle-of-influence-PLAN.md; the decision is ADR 0014.
 *
 * ONE SESSION FOR THE CIRCLE, ONE ROW PER MEMBER. The Lead schedules a single
 * `circle_sessions` row. For every active member it also makes a
 * `mentor_sessions` row on that member's circle mentorship, linked back by
 * `circle_session_id`. Attendance is marked on those rows, so consistency,
 * Accountability health, MemberEvaluation and promotion keep counting circle
 * sessions with no change (the rule ADR 0013 set: a place in a circle is a
 * mentorship).
 *
 * EVERY VANGUARD LEAVES WITH A COMMITMENT. Commitments are filed with source
 * `circle` and the circle session's id, owned by the member and due before the
 * next session. They are ordinary commitments: the portal lists them, the
 * escalation ladder chases them, and on day 3 overdue it tells the Lead.
 *
 * PARTNERS SEE, THEY DO NOT MARK. A member sees the open circle commitments of
 * their COI partners (title and date only: never a miss reason) and
 * can record "checked in". Only the owner or the Lead closes a commitment.
 * Mid-week, members whose partner has an open commitment and no check-in yet
 * get one nudge (cron, `nudgePartners()`).
 *
 * Rules (AvRules): circles.session_minutes (60), circles.nudge_after_days (3).
 */
declare(strict_types=1);

final class CircleSessions
{
    /** The framework's 60-minute agenda (section 5). Minutes add up to 60. */
    public const AGENDA = [
        ['Thanksgiving, wellbeing and victories', 5],
        ['Accountability reports, one from each member', 15],
        ['Afrovanguardism subject of the week', 15],
        ['Corruption and ethical dilemma case study', 10],
        ['Knowledge and opportunity exchange', 5],
        ['Individual transformation commitments', 7],
        ['Affirmations and closing', 3],
    ];

    public const STATUS = ['scheduled', 'held', 'cancelled'];

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        Circles::ensure();
        Commitments::ensure();
        InfluenceJournal::ensure();
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS circle_sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            circle_id INTEGER NOT NULL DEFAULT 0,
            lead_id INTEGER NOT NULL DEFAULT 0,
            scheduled_at VARCHAR(32) NOT NULL DEFAULT '',
            duration_min INTEGER NOT NULL DEFAULT 60,
            subject_id INTEGER NOT NULL DEFAULT 0,
            subject VARCHAR(200) NOT NULL DEFAULT '',
            dilemma VARCHAR(1000) NOT NULL DEFAULT '',
            meet_url VARCHAR(400) NOT NULL DEFAULT '',
            google_event_id VARCHAR(128) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'scheduled',
            nudged_at VARCHAR(32) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            held_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS circle_subjects (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            title VARCHAR(200) NOT NULL DEFAULT '',
            value_name VARCHAR(60) NOT NULL DEFAULT '',
            prompt VARCHAR(1000) NOT NULL DEFAULT '',
            practice VARCHAR(600) NOT NULL DEFAULT '',
            active INTEGER NOT NULL DEFAULT 1,
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS circle_checkins (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            commitment_id INTEGER NOT NULL DEFAULT 0,
            partner_id INTEGER NOT NULL DEFAULT 0,
            note VARCHAR(400) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        foreach (['CREATE INDEX IF NOT EXISTS ix_csess_circle ON circle_sessions(circle_id, scheduled_at)',
                  'CREATE INDEX IF NOT EXISTS ix_ccheck_commit ON circle_checkins(commitment_id)'] as $ix) { try { Database::execSchema($pdo, $ix); } catch (Throwable $e) {} }
        try {
            if (!Database::columnExists('mentor_sessions', 'circle_session_id')) $pdo->exec('ALTER TABLE mentor_sessions ADD COLUMN circle_session_id INTEGER NOT NULL DEFAULT 0');
        } catch (Throwable $e) { /* already there */ }
        self::seedSubjects();
        self::seedTheme();
    }

    /** The year's theme as a subject, added once; never re-added after staff retire it (ADR 0141). */
    private static function seedTheme(): void
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT 1 FROM circle_subjects WHERE title = ?'); $st->execute([self::THEME[0]]);
        if ($st->fetchColumn()) return;
        $pdo->prepare('INSERT INTO circle_subjects (title, value_name, prompt, practice, created_at) VALUES (?,?,?,?,?)')
            ->execute([self::THEME[0], 'Substance', self::THEME[1], self::THEME[2], self::now()]);
    }

    /* ── rules ─────────────────────────────────────────────────── */

    private static function rule(string $k, int $d): int
    {
        if (!class_exists('AvRules')) return $d;
        try { $v = AvRules::get($k); } catch (Throwable $e) { return $d; }
        return $v === null ? $d : (int) $v;
    }
    /** The 2027 theme: a subject every circle can take (ADR 0141). */
    public const THEME = ['Substance: the 2027 theme',
        'What have you built this month that would still stand if nobody saw it or praised it?',
        'Before the next session, finish one thing of real substance and show the circle the result, not the plan.'];

    public static function minutes(): int { return max(15, min(240, self::rule('circles.session_minutes', 60))); }
    public static function nudgeAfterDays(): int { return max(1, min(6, self::rule('circles.nudge_after_days', 3))); }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }

    /* ── the subject library ───────────────────────────────────── */

    /**
     * Seed the library once from the seven values on the philosophy page
     * (lib/philosophy_content.php): the tenet as the subject, its one-line
     * meaning as the prompt, and the page's "put it into practice"
     * line. Staff can add or retire subjects later; a seeded row is never
     * re-added after it is retired.
     */
    private static function seedSubjects(): void
    {
        $pdo = Database::pdo();
        if ((int) $pdo->query('SELECT COUNT(*) FROM circle_subjects')->fetchColumn() > 0) return;
        $file = defined('AV_ROOT') ? AV_ROOT . '/lib/philosophy_content.php' : __DIR__ . '/philosophy_content.php';
        $c = is_file($file) ? (array) (require $file) : [];
        $values = (array) ($c['tenets'] ?? []);
        $practice = [];
        foreach ((array) ($c['practices'] ?? []) as $p) if (is_array($p) && isset($p[0], $p[1])) $practice[strtolower((string) $p[0])] = (string) $p[1];
        $ins = $pdo->prepare('INSERT INTO circle_subjects (title, value_name, prompt, practice, created_at) VALUES (?,?,?,?,?)');
        foreach ($values as $v) {
            if (!is_array($v) || !isset($v[0])) continue;
            $title = (string) $v[0];
            // "Accountability Fuels Leadership" → "Accountability"; two-word values ("Communal Spirit") are matched on the practice list.
            $name = '';
            foreach (array_keys($practice) as $k) if (str_starts_with(strtolower($title), $k)) { $name = $k; break; }
            $ins->execute([mb_substr($title, 0, 200), ucwords($name), mb_substr((string) ($v[1] ?? ''), 0, 1000), mb_substr($practice[$name] ?? '', 0, 600), self::now()]);
        }
    }

    public static function subjects(): array
    {
        self::ensure();
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'value' => (string) $r['value_name'], 'prompt' => (string) $r['prompt'], 'practice' => (string) $r['practice']],
            Database::pdo()->query('SELECT * FROM circle_subjects WHERE active = 1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    private static function subject(int $id): ?array
    {
        if ($id <= 0) return null;
        $st = Database::pdo()->prepare('SELECT * FROM circle_subjects WHERE id = ? AND active = 1'); $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /* ── reads ─────────────────────────────────────────────────── */

    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM circle_sessions WHERE id = ?'); $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** The open circle this person leads with id $circleId, or null. */
    private static function ledCircle(int $leadId, int $circleId): ?array
    {
        $c = Circles::get($circleId);
        return ($c && (int) $c['lead_id'] === $leadId && $c['status'] === 'open') ? $c : null;
    }

    /** Member rows of a circle session: who, their mentor_sessions row, attendance and commitment. */
    private static function roll(int $csId): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT s.id AS ms_id, s.attendance, m.mentee_id AS uid, u.name FROM mentor_sessions s
            JOIN mentorships m ON m.id = s.mentorship_id JOIN lms_users u ON u.id = m.mentee_id
            WHERE s.circle_session_id = ? ORDER BY u.name');
        $st->execute([$csId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $c = $pdo->prepare("SELECT id, title, due, status, territory FROM commitments WHERE source_kind = 'circle' AND source_id = ? AND member_id = ? AND status <> 'cancelled' ORDER BY id DESC LIMIT 1");
            $c->execute([$csId, (int) $r['uid']]);
            $cm = $c->fetch(PDO::FETCH_ASSOC) ?: null;
            $out[] = ['id' => (int) $r['uid'], 'name' => (string) $r['name'], 'session_row' => (int) $r['ms_id'], 'attendance' => (string) $r['attendance'],
                      'commitment' => $cm ? ['id' => (int) $cm['id'], 'title' => (string) $cm['title'], 'due' => substr((string) $cm['due'], 0, 10), 'status' => (string) $cm['status'], 'territory' => (string) ($cm['territory'] ?? '')] : null];
        }
        return $out;
    }

    private static function shape(array $s, bool $withRoll): array
    {
        $out = [
            'id' => (int) $s['id'], 'circle_id' => (int) $s['circle_id'], 'scheduled_at' => (string) $s['scheduled_at'],
            'duration_min' => (int) $s['duration_min'], 'subject' => (string) $s['subject'], 'dilemma' => (string) $s['dilemma'],
            'meet_url' => (string) $s['meet_url'], 'status' => (string) $s['status'],
            'past' => $s['scheduled_at'] !== '' && strtotime($s['scheduled_at'] . ' UTC') <= time(),
        ];
        $sub = self::subject((int) $s['subject_id']);
        $out['prompt'] = $sub ? (string) $sub['prompt'] : '';
        $out['practice'] = $sub ? (string) $sub['practice'] : '';
        if ($withRoll) $out['members'] = self::roll((int) $s['id']);
        return $out;
    }

    /** The circle's sessions, newest first: what the Lead's card shows. */
    public static function forCircle(int $circleId, int $limit = 6): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM circle_sessions WHERE circle_id = ? AND status <> 'cancelled' ORDER BY scheduled_at DESC, id DESC LIMIT " . max(1, min(50, $limit)));
        $st->execute([$circleId]);
        return array_map(static fn($s) => self::shape($s, true), $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** The next session still to come, or null. */
    public static function next(int $circleId): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM circle_sessions WHERE circle_id = ? AND status = 'scheduled' AND scheduled_at > ? ORDER BY scheduled_at LIMIT 1");
        $st->execute([$circleId, self::now()]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
        return $s ? self::shape($s, false) : null;
    }

    /**
     * A member's view: the next session, their own open circle commitment, and
     * their partners' open circle commitments with whether they checked in.
     */
    public static function memberView(int $uid): array
    {
        self::ensure();
        $place = Circles::placeOf($uid);
        if (!$place || $place['status'] !== 'active') return ['next' => null, 'mine' => [], 'partners' => []];
        $cid = (int) $place['circle_id'];
        $partners = [];
        foreach (Circles::partnersOf($uid) as $p) {
            $partners[] = ['id' => (int) $p['id'], 'name' => (string) $p['name'], 'commitments' => self::openCircleCommitments((int) $p['id'], $cid, $uid)];
        }
        return ['next' => self::next($cid), 'mine' => self::openCircleCommitments($uid, $cid, 0), 'partners' => $partners];
    }

    /** Open circle commitments for $uid in circle $cid. Title, date and check-ins only: never a miss reason. */
    private static function openCircleCommitments(int $uid, int $cid, int $viewer): array
    {
        $st = Database::pdo()->prepare("SELECT c.id, c.title, c.due, c.territory FROM commitments c JOIN circle_sessions s ON s.id = c.source_id
            WHERE c.source_kind = 'circle' AND c.member_id = ? AND s.circle_id = ? AND c.status = 'open' ORDER BY c.due, c.id");
        $st->execute([$uid, $cid]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
            $k = Database::pdo()->prepare('SELECT k.created_at, u.name FROM circle_checkins k JOIN lms_users u ON u.id = k.partner_id WHERE k.commitment_id = ? ORDER BY k.id DESC LIMIT 1');
            $k->execute([(int) $c['id']]);
            $last = $k->fetch(PDO::FETCH_ASSOC) ?: null;
            $mineK = false;
            if ($viewer > 0) { $q = Database::pdo()->prepare('SELECT 1 FROM circle_checkins WHERE commitment_id = ? AND partner_id = ?'); $q->execute([(int) $c['id'], $viewer]); $mineK = (bool) $q->fetchColumn(); }
            $out[] = ['id' => (int) $c['id'], 'title' => (string) $c['title'], 'due' => substr((string) $c['due'], 0, 10), 'territory' => (string) ($c['territory'] ?? ''),
                      'last_checkin' => $last ? ['by' => (string) $last['name'], 'at' => (string) $last['created_at']] : null, 'i_checked_in' => $mineK];
        }
        return $out;
    }

    /* ── the Lead's actions ────────────────────────────────────── */

    /**
     * Schedule the circle's next session. One row for the circle, one
     * mentor_sessions row per active member, one Calendar invite to all.
     */
    public static function schedule(int $leadId, int $circleId, array $in): array
    {
        self::ensure();
        $c = self::ledCircle($leadId, $circleId);
        if (!$c) return ['ok' => false, 'error' => 'You can only schedule sessions for an open circle you lead.'];
        // `when` is a wall-clock time in `tz` (the Lead's browser sends its own
        // zone; Nigeria is Africa/Lagos). Stored in UTC like every session.
        $whenIn = trim((string) ($in['when'] ?? ''));
        $tzName = (string) ($in['tz'] ?? 'UTC');
        $ts = false;
        if ($whenIn !== '') {
            try {
                $tz = new DateTimeZone(in_array($tzName, DateTimeZone::listIdentifiers(), true) ? $tzName : 'UTC');
                $ts = (new DateTimeImmutable($whenIn, $tz))->getTimestamp();
            } catch (Throwable $e) { $ts = false; }
        }
        if (!$ts) return ['ok' => false, 'error' => 'Choose a date and time for the session.'];
        if ($ts < time() - 3600) return ['ok' => false, 'error' => 'That time has passed. Choose a time still to come.'];
        $members = Circles::members($circleId);
        $rows = array_filter($members, static fn($m) => (int) $m['mentorship_id'] > 0);
        if (!$rows) return ['ok' => false, 'error' => 'Your circle has no members yet. Accept a request first.'];
        $sub = self::subject((int) ($in['subject_id'] ?? 0));
        $subject = $sub ? (string) $sub['title'] : mb_substr(trim((string) ($in['subject'] ?? '')), 0, 200);
        $dilemma = mb_substr(trim((string) ($in['dilemma'] ?? '')), 0, 1000);
        $dur = max(15, min(240, (int) ($in['duration_min'] ?? 0) ?: self::minutes()));
        $meet = trim((string) ($in['meet_url'] ?? ''));
        $meet = preg_match('~^https://~i', $meet) ? mb_substr($meet, 0, 400) : '';
        $when = gmdate('Y-m-d H:i:s', $ts);

        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO circle_sessions (circle_id, lead_id, scheduled_at, duration_min, subject_id, subject, dilemma, meet_url, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$circleId, $leadId, $when, $dur, $sub ? (int) $sub['id'] : 0, $subject, $dilemma, $meet, self::now()]);
        $csId = (int) $pdo->lastInsertId();
        $title = mb_substr('Influence Session: ' . $c['name'], 0, 160);
        $notes = $subject !== '' ? 'Subject of the week: ' . $subject : '';
        $ins = $pdo->prepare("INSERT INTO mentor_sessions (mentorship_id, title, scheduled_at, notes, meet_url, duration_min, session_type, circle_session_id, created_at) VALUES (?,?,?,?,?,?,'checkin',?,?)");
        foreach ($rows as $m) $ins->execute([(int) $m['mentorship_id'], $title, $when, $notes, $meet, $dur, $csId, self::now()]);

        // One Calendar invite for the whole circle, best effort. A failure
        // leaves the session standing; the Lead can paste a link instead.
        if ($meet === '' && class_exists('GoogleWorkspace') && GoogleWorkspace::calendarWriteEnabled()) {
            try {
                $emails = array_values(array_filter(array_merge([self::emailOf($leadId)], array_map(static fn($m) => (string) $m['email'], $members))));
                $ev = GoogleWorkspace::createMeetEvent($title, gmdate('c', $ts), $dur, $emails, self::agendaText($subject, $dilemma));
                if ($ev && (!empty($ev['meet_url']) || !empty($ev['id']))) {
                    $url = (string) ($ev['meet_url'] ?? '');
                    $pdo->prepare('UPDATE circle_sessions SET meet_url = ?, google_event_id = ? WHERE id = ?')->execute([$url, (string) $ev['id'], $csId]);
                    $pdo->prepare('UPDATE mentor_sessions SET meet_url = ? WHERE circle_session_id = ?')->execute([$url, $csId]);
                }
            } catch (Throwable $e) { error_log('[circles] calendar: ' . $e->getMessage()); }
        }
        foreach ($rows as $m) self::notify((int) $m['user_id'], 'Influence Session: ' . self::local($when),
            'Your circle "' . $c['name'] . '" meets on ' . self::local($when, 'l j F \a\t g:ia') . ' for ' . $dur . ' minutes.' . ($subject !== '' ? ' Subject of the week: ' . $subject . '.' : '') . ' Bring one victory and your report on last week\'s commitment.');
        if (class_exists('Events')) { try { Events::emit('circles.session_scheduled', ['circle_id' => $circleId, 'circle_session_id' => $csId]); } catch (Throwable $e) {} }
        return ['ok' => true, 'id' => $csId];
    }

    /** A UTC time as people in Nigeria read it: "Sat 12 Dec, 4:00pm WAT". */
    public static function local(string $utc, string $fmt = 'D j M, g:ia'): string
    {
        if ($utc === '') return '';
        // " WAT" only when the format shows a time: a bare date needs no zone.
        $zone = preg_match('/[gGhHi]/', $fmt) ? ' WAT' : '';
        try { return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Lagos'))->format($fmt) . $zone; }
        catch (Throwable $e) { return $utc . ' UTC'; }
    }

    /** The agenda as plain text, for the Calendar invite. */
    public static function agendaText(string $subject = '', string $dilemma = ''): string
    {
        $lines = ['Influence Session agenda (60 minutes):'];
        foreach (self::AGENDA as [$item, $min]) $lines[] = '- ' . $item . ' (' . $min . ' min)';
        if ($subject !== '') $lines[] = "\nSubject of the week: " . $subject;
        if ($dilemma !== '') $lines[] = 'Case study: ' . $dilemma;
        $lines[] = "\nEvery Vanguard leaves with one commitment, due before the next session.";
        return implode("\n", $lines);
    }

    /** Cancel a session still to come. Every member row is cancelled with it. */
    public static function cancel(int $leadId, int $csId): array
    {
        self::ensure();
        $s = self::get($csId);
        if (!$s || (int) $s['lead_id'] !== $leadId) return ['ok' => false, 'error' => 'Not your session.'];
        if ($s['status'] !== 'scheduled') return ['ok' => false, 'error' => 'Only a session still to come can be cancelled.'];
        $pdo = Database::pdo();
        $pdo->prepare("UPDATE circle_sessions SET status = 'cancelled' WHERE id = ?")->execute([$csId]);
        $pdo->prepare("UPDATE mentor_sessions SET status = 'cancelled', attendance = 'cancelled' WHERE circle_session_id = ?")->execute([$csId]);
        if ((string) $s['google_event_id'] !== '' && class_exists('GoogleWorkspace') && GoogleWorkspace::calendarWriteEnabled()) {
            try { GoogleWorkspace::deleteCalendarEvent((string) $s['google_event_id']); } catch (Throwable $e) {}
        }
        foreach (self::roll($csId) as $m) self::notify($m['id'], 'Influence Session cancelled', 'Your Circle Lead has cancelled the session on ' . self::local((string) $s['scheduled_at']) . '.');
        return ['ok' => true];
    }

    /**
     * Mark who came. $marks is [member_id => 'attended'|'missed']. Uses
     * Mentorship::markAttendance on each member's row, so the same rules and
     * the same consistency numbers apply as for a one-to-one session.
     */
    public static function markAttendance(int $leadId, int $csId, array $marks): array
    {
        self::ensure();
        $s = self::get($csId);
        if (!$s || (int) $s['lead_id'] !== $leadId) return ['ok' => false, 'error' => 'Not your session.'];
        if ($s['status'] === 'cancelled') return ['ok' => false, 'error' => 'This session was cancelled.'];
        if (strtotime($s['scheduled_at'] . ' UTC') > time() + 900) return ['ok' => false, 'error' => 'Mark attendance once the session has started.'];
        $done = 0;
        foreach (self::roll($csId) as $m) {
            $v = (string) ($marks[$m['id']] ?? $marks[(string) $m['id']] ?? '');
            if (!in_array($v, ['attended', 'missed'], true)) continue;
            $r = Mentorship::markAttendance($leadId, $m['session_row'], $v, (int) $s['duration_min']);
            if (!empty($r['ok'])) $done++;
        }
        if ($done === 0) return ['ok' => false, 'error' => 'Mark each member as there or not there.'];
        $any = (int) Database::pdo()->query("SELECT COUNT(*) FROM mentor_sessions WHERE circle_session_id = " . (int) $csId . " AND attendance = 'attended'")->fetchColumn();
        if ($any > 0 && $s['status'] !== 'held') Database::pdo()->prepare("UPDATE circle_sessions SET status = 'held', held_at = ? WHERE id = ?")->execute([self::now(), $csId]);
        return ['ok' => true, 'marked' => $done];
    }

    /**
     * Record a member's commitment from a session. The member may write their
     * own; the Lead may write it for them. One open commitment per member per
     * session: writing again replaces the wording, not the record.
     * Due: the day before the circle's next scheduled session, else in 7 days.
     */
    public static function commit(int $actorId, int $csId, int $memberId, string $title, ?string $territory = null): array
    {
        self::ensure();
        $s = self::get($csId);
        if (!$s || $s['status'] === 'cancelled') return ['ok' => false, 'error' => 'That session is not open for commitments.'];
        $title = mb_substr(trim(preg_replace('/\s+/', ' ', $title) ?? ''), 0, 300);
        if (mb_strlen($title) < 8) return ['ok' => false, 'error' => 'Write the commitment as one clear action, for example "Visit two shops on my street to ask about the drainage levy".'];
        $onRoll = false;
        foreach (self::roll($csId) as $m) if ($m['id'] === $memberId) { $onRoll = true; break; }
        if (!$onRoll) return ['ok' => false, 'error' => 'That person was not in this session.'];
        $isLead = (int) $s['lead_id'] === $actorId;
        if (!$isLead && $actorId !== $memberId) return ['ok' => false, 'error' => 'Only the member or their Circle Lead can write this commitment.'];
        // Check the territory before anything is saved, so a refusal never leaves half a commitment behind.
        if ($territory !== null && $territory !== '' && ($why = InfluenceJournal::territoryError($memberId, $territory)) !== null) return ['ok' => false, 'error' => $why];

        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id FROM commitments WHERE source_kind = 'circle' AND source_id = ? AND member_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
        $st->execute([$csId, $memberId]);
        $existing = (int) ($st->fetchColumn() ?: 0);
        $now = self::now();
        if ($existing > 0) {
            $pdo->prepare('UPDATE commitments SET title = ?, updated_at = ? WHERE id = ?')->execute([$title, $now, $existing]);
            if ($territory !== null) { $t = InfluenceJournal::tagCommitment($actorId, $existing, $territory); if (empty($t['ok'])) return $t + ['id' => $existing]; }
            return ['ok' => true, 'id' => $existing, 'updated' => true];
        }
        $due = self::dueFor((int) $s['circle_id'], (string) $s['scheduled_at']);
        try {
            $pdo->prepare("INSERT INTO commitments (source_kind, source_id, dedupe_key, title, member_id, owner_hint, due, status, confirmed_by, confirmed_at, created_at, updated_at)
                VALUES ('circle',?,?,?,?,'',?,'open',?,?,?,?)")
                ->execute([$csId, Commitments::dedupeKey('circle', $csId, $memberId . ' ' . $title . ' ' . $now), $title, $memberId, $due, $actorId, $now, $now, $now]);
        } catch (Throwable $e) {
            error_log('[circles] commit: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save the commitment. Try again.'];
        }
        $id = (int) $pdo->lastInsertId();
        if ($territory !== null && $territory !== '') { $t = InfluenceJournal::tagCommitment($actorId, $id, $territory); if (empty($t['ok'])) return $t + ['id' => $id]; }
        if ($isLead && $actorId !== $memberId) self::notify($memberId, 'Your commitment for this week', 'Your Circle Lead recorded your commitment from the session: "' . $title . '". It is due by ' . $due . '. You can see it, and mark it kept, in your portal.');
        return ['ok' => true, 'id' => $id, 'due' => $due];
    }

    private static function dueFor(int $circleId, string $sessionAt): string
    {
        $st = Database::pdo()->prepare("SELECT scheduled_at FROM circle_sessions WHERE circle_id = ? AND status = 'scheduled' AND scheduled_at > ? ORDER BY scheduled_at LIMIT 1");
        $st->execute([$circleId, $sessionAt]);
        $next = (string) ($st->fetchColumn() ?: '');
        $base = strtotime(($sessionAt !== '' ? $sessionAt : self::now()) . ' UTC') ?: time();
        $ts = $next !== '' ? (strtotime($next . ' UTC') - 86400) : ($base + 7 * 86400);
        return gmdate('Y-m-d', max($ts, $base + 86400));
    }

    /** Members who came and have no commitment yet: what the Lead still owes the session. */
    public static function missingCommitments(int $csId): array
    {
        return array_values(array_filter(self::roll($csId), static fn($m) => $m['attendance'] === 'attended' && $m['commitment'] === null));
    }

    /* ── partners ──────────────────────────────────────────────── */

    /**
     * A partner records that they checked in on a commitment. They cannot mark
     * it done or missed: only the owner or the Lead can, through Commitments.
     */
    public static function checkIn(int $uid, int $commitmentId, string $note = ''): array
    {
        self::ensure();
        $c = Commitments::get($commitmentId);
        if (!$c || $c['source_kind'] !== 'circle' || $c['status'] !== 'open') return ['ok' => false, 'error' => 'That commitment is not open.'];
        $owner = (int) $c['member_id'];
        if ($owner === $uid) return ['ok' => false, 'error' => 'A check-in comes from your partner, not from you.'];
        $s = self::get((int) $c['source_id']);
        if (!$s) return ['ok' => false, 'error' => 'That commitment is not open.'];
        $isPartner = false;
        foreach (Circles::partnersOf($uid) as $p) if ((int) $p['id'] === $owner) { $isPartner = true; break; }
        $place = Circles::placeOf($uid);
        if (!$isPartner || !$place || (int) $place['circle_id'] !== (int) $s['circle_id']) return ['ok' => false, 'error' => 'You can check in only on your own COI partner.'];
        $pdo = Database::pdo();
        $q = $pdo->prepare('SELECT created_at FROM circle_checkins WHERE commitment_id = ? AND partner_id = ? ORDER BY id DESC LIMIT 1');
        $q->execute([$commitmentId, $uid]);
        $last = (string) ($q->fetchColumn() ?: '');
        if ($last !== '' && strtotime($last . ' UTC') > time() - 12 * 3600) return ['ok' => false, 'error' => 'You checked in on this today already.'];
        $pdo->prepare('INSERT INTO circle_checkins (commitment_id, partner_id, note, created_at) VALUES (?,?,?,?)')
            ->execute([$commitmentId, $uid, mb_substr(trim($note), 0, 400), self::now()]);
        return ['ok' => true];
    }

    /**
     * Mid-week nudge, once per session: N days after a held session, tell each
     * member whose partner has an open circle commitment with no check-in yet.
     * Returns the number of nudges sent.
     */
    public static function nudgePartners(?int $now = null): int
    {
        self::ensure();
        $now = $now ?? time();
        $cut = gmdate('Y-m-d H:i:s', $now - self::nudgeAfterDays() * 86400);
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM circle_sessions WHERE status = 'held' AND nudged_at = '' AND scheduled_at <= ? AND scheduled_at > ?");
        $st->execute([$cut, gmdate('Y-m-d H:i:s', $now - 14 * 86400)]);
        $sent = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $s) {
            $pdo->prepare('UPDATE circle_sessions SET nudged_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', $now), (int) $s['id']]);
            foreach (self::roll((int) $s['id']) as $m) {
                foreach (Circles::partnersOf($m['id']) as $p) {
                    $q = $pdo->prepare("SELECT c.id, c.title FROM commitments c WHERE c.source_kind = 'circle' AND c.source_id = ? AND c.member_id = ? AND c.status = 'open'
                        AND NOT EXISTS (SELECT 1 FROM circle_checkins k WHERE k.commitment_id = c.id)");
                    $q->execute([(int) $s['id'], (int) $p['id']]);
                    $open = $q->fetch(PDO::FETCH_ASSOC);
                    if (!$open) continue;
                    self::notify($m['id'], 'Check in on ' . $p['name'], 'Halfway to the next session: ' . $p['name'] . ' committed to "' . $open['title'] . '". Ask how it is going, then press "I checked in" on the mentorship page.');
                    $sent++;
                }
            }
        }
        return $sent;
    }

    /* ── helpers ───────────────────────────────────────────────── */

    private static function emailOf(int $uid): string
    {
        $st = Database::pdo()->prepare('SELECT email FROM lms_users WHERE id = ?'); $st->execute([$uid]);
        return (string) ($st->fetchColumn() ?: '');
    }

    private static function notify(int $userId, string $subject, string $line): void
    {
        if (!class_exists('Mailer')) return;
        try {
            $st = Database::pdo()->prepare('SELECT name, email FROM lms_users WHERE id = ?'); $st->execute([$userId]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if (!$u || empty($u['email'])) return;
            $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
            $html = Mailer::shell('Circle of Influence', ['Hi ' . htmlspecialchars((string) $u['name'], ENT_QUOTES, 'UTF-8') . ',', htmlspecialchars($line, ENT_QUOTES, 'UTF-8')],
                ['text' => 'Open your circle', 'url' => $site . '/coi/']);
            Mailer::send((string) $u['email'], $subject, $html);
        } catch (Throwable $e) { error_log('[circles] notify: ' . $e->getMessage()); }
    }
}
