<?php
/**
 * lib/PanelReview.php — the end-of-course presentation, judged by an
 * independent panel, that gates the certificate (Academy Phase 3).
 *
 * Runbook: docs/academy/panel-presentations.md (owner: Academy Registrar).
 *
 * ── THE RULES, STATED ONCE ──────────────────────────────────────────────────
 *  • A course's presentation is OFF until staff turn it on. Off, the course
 *    behaves exactly as it did before: certificates follow the coursework.
 *    On, a certificate is issued only once the learner's panel result is
 *    AGREED, RELEASED and PASSES. Certificates already issued are untouched.
 *  • A learner is booked only when their coursework is complete
 *    (LmsRepository::courseworkMet — the existing completion and grade rule).
 *  • A panel has at least two panellists, and at least one of them holds no
 *    seat on the course's teaching team (CourseTeam::roleOf is null). An
 *    outside examiner always counts as independent.
 *  • A panellist cannot score a learner until they have declared, for that
 *    learner, "no conflict" — or declared a conflict that an admin then
 *    ACCEPTED with a reason. A declared conflict that is not accepted
 *    excludes them from that learner (and from seeing that learner's scores).
 *  • Panellists score independently: one score per panellist per learner,
 *    per criterion with comments. A submitted score is final for its
 *    panellist. Nobody on the panel sees another's score until they have
 *    submitted their own.
 *  • A result is agreed only when every panellist who is not excluded has
 *    submitted, there are at least two of them, and at least one is
 *    independent. If the scores are further apart than the course's threshold
 *    (default 15 points), a reconciliation note is required.
 *  • An agreed result is locked. Changing it needs a Studio admin and a
 *    written reason; the old and new scores go on the trail.
 *  • Every write goes to panel_events and the Studio-wide trail (lms_audit).
 *
 * Who may act: the Studio's admin screen (admin/api.php, admin+ only) sets
 * things up, decides conflicts, amends and releases. Panellists act from
 * /academy/panels.php with their Academy account, and reach only the
 * sessions they are assigned to.
 *
 * Outside examiners (no Academy account yet) are invited through the one
 * invitation system, lib/CourseInvites.php (single-use, hashed, expiring,
 * accepted at academy/join.php), as the course's "External examiner"
 * (CourseTeam role 'examiner'). That seat counts as independent, marks no
 * graded item unless the lead assigns one, and is put on the panel the
 * moment the invitation is accepted (panel_members.invite_id).
 *
 * The pass mark is the course's one pass mark (Grading::passMark,
 * course_grading.pass_mark): the agreed presentation score must reach it.
 *
 * The tables are canonical SQLite DDL here (ddl()), translated per engine by
 * Database::execSchema, and the same tables are in the "Phase 3" block of
 * db/schema.sql and its MySQL / Postgres siblings; tests/panelreview.test.php
 * holds them in step.
 */
declare(strict_types=1);

final class PanelReview
{
    public const DEFAULT_THRESHOLD = 15;
    public const DEFAULT_DURATION = 20;
    public const REASON_MIN = 5;
    public const MIN_PANEL = 2;
    /** No criterion may be left unmet: the panel's mean on EVERY criterion must reach this
     *  share of its points, whatever the total. A strong talk with no answers to questions,
     *  or a polished one that is wrong, does not pass on its other marks. */
    public const CRITERION_FLOOR = 40;

    public const TABLES = ['panel_settings', 'panel_sessions', 'panel_members', 'panel_bookings', 'panel_declarations',
                           'panel_scores', 'panel_results', 'panel_events'];

    private static bool $ready = false;
    private static ?int $clock = null;

    /* ══ Schema ═══════════════════════════════════════════════════════════ */

    /** No ';' may appear inside this string except between statements. */
    public static function ddl(): string
    {
        return "CREATE TABLE IF NOT EXISTS panel_settings (
            course_id    INTEGER PRIMARY KEY,
            enabled      INTEGER NOT NULL DEFAULT 0,
            brief        TEXT,
            rubric_json  TEXT,
            threshold    INTEGER NOT NULL DEFAULT 15,
            duration_min INTEGER NOT NULL DEFAULT 20,
            updated_by   VARCHAR(191) NOT NULL DEFAULT '',
            updated_at   VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE TABLE IF NOT EXISTS panel_sessions (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            course_id     INTEGER NOT NULL,
            starts_at     VARCHAR(32) NOT NULL DEFAULT '',
            ends_at       VARCHAR(32) NOT NULL DEFAULT '',
            venue         VARCHAR(300) NOT NULL DEFAULT '',
            link          VARCHAR(500) NOT NULL DEFAULT '',
            capacity      INTEGER NOT NULL DEFAULT 8,
            status        VARCHAR(16) NOT NULL DEFAULT 'scheduled',
            notes         TEXT,
            cancel_reason TEXT,
            created_by    VARCHAR(191) NOT NULL DEFAULT '',
            created_at    VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_panel_sessions_course ON panel_sessions (course_id, starts_at);
        CREATE TABLE IF NOT EXISTS panel_members (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id    INTEGER NOT NULL,
            user_id       INTEGER NOT NULL DEFAULT 0,
            invite_id     INTEGER NOT NULL DEFAULT 0,
            added_by      VARCHAR(191) NOT NULL DEFAULT '',
            added_at      VARCHAR(32) NOT NULL DEFAULT '',
            removed_at    VARCHAR(32) NOT NULL DEFAULT '',
            removed_by    VARCHAR(191) NOT NULL DEFAULT '',
            remove_reason TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_panel_members_session ON panel_members (session_id);
        CREATE INDEX IF NOT EXISTS idx_panel_members_user ON panel_members (user_id);
        CREATE INDEX IF NOT EXISTS idx_panel_members_invite ON panel_members (invite_id);
        CREATE TABLE IF NOT EXISTS panel_bookings (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            session_id    INTEGER NOT NULL,
            course_id     INTEGER NOT NULL,
            user_id       INTEGER NOT NULL,
            status        VARCHAR(16) NOT NULL DEFAULT 'booked',
            booked_by     VARCHAR(191) NOT NULL DEFAULT '',
            booked_at     VARCHAR(32) NOT NULL DEFAULT '',
            cancel_reason TEXT,
            slides_name   VARCHAR(191) NOT NULL DEFAULT '',
            slides_store  VARCHAR(120) NOT NULL DEFAULT '',
            slides_mime   VARCHAR(100) NOT NULL DEFAULT '',
            slides_size   INTEGER NOT NULL DEFAULT 0,
            slides_link   VARCHAR(500) NOT NULL DEFAULT '',
            slides_at     VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_panel_bookings_session ON panel_bookings (session_id, status);
        CREATE INDEX IF NOT EXISTS idx_panel_bookings_learner ON panel_bookings (course_id, user_id);
        CREATE TABLE IF NOT EXISTS panel_declarations (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            member_id       INTEGER NOT NULL,
            session_id      INTEGER NOT NULL,
            learner_id      INTEGER NOT NULL,
            status          VARCHAR(16) NOT NULL DEFAULT 'none',
            detail          TEXT,
            declared_at     VARCHAR(32) NOT NULL DEFAULT '',
            decision        VARCHAR(16) NOT NULL DEFAULT '',
            decision_reason TEXT,
            decided_by      VARCHAR(191) NOT NULL DEFAULT '',
            decided_at      VARCHAR(32) NOT NULL DEFAULT '',
            UNIQUE (member_id, learner_id)
        );
        CREATE INDEX IF NOT EXISTS idx_panel_decl_session ON panel_declarations (session_id, status);
        CREATE TABLE IF NOT EXISTS panel_scores (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id   INTEGER NOT NULL,
            member_id    INTEGER NOT NULL,
            scores_json  TEXT,
            points       REAL NOT NULL DEFAULT 0,
            max_points   REAL NOT NULL DEFAULT 0,
            pct          REAL NOT NULL DEFAULT 0,
            comments     TEXT,
            status       VARCHAR(16) NOT NULL DEFAULT 'draft',
            submitted_at VARCHAR(32) NOT NULL DEFAULT '',
            updated_at   VARCHAR(32) NOT NULL DEFAULT '',
            UNIQUE (booking_id, member_id)
        );
        CREATE TABLE IF NOT EXISTS panel_results (
            id             INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_id     INTEGER NOT NULL,
            course_id      INTEGER NOT NULL,
            user_id        INTEGER NOT NULL,
            agreed_pct     REAL NOT NULL DEFAULT 0,
            passed         INTEGER NOT NULL DEFAULT 0,
            mean_pct       REAL NOT NULL DEFAULT 0,
            spread         REAL NOT NULL DEFAULT 0,
            reconcile_note TEXT,
            feedback       TEXT,
            agreed_by      VARCHAR(191) NOT NULL DEFAULT '',
            agreed_at      VARCHAR(32) NOT NULL DEFAULT '',
            amended_by     VARCHAR(191) NOT NULL DEFAULT '',
            amended_at     VARCHAR(32) NOT NULL DEFAULT '',
            amend_reason   TEXT,
            released_by    VARCHAR(191) NOT NULL DEFAULT '',
            released_at    VARCHAR(32) NOT NULL DEFAULT '',
            UNIQUE (booking_id)
        );
        CREATE INDEX IF NOT EXISTS idx_panel_results_learner ON panel_results (course_id, user_id);
        CREATE TABLE IF NOT EXISTS panel_events (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            course_id  INTEGER NOT NULL DEFAULT 0,
            session_id INTEGER NOT NULL DEFAULT 0,
            booking_id INTEGER NOT NULL DEFAULT 0,
            action     VARCHAR(40) NOT NULL DEFAULT '',
            detail     TEXT,
            actor      VARCHAR(191) NOT NULL DEFAULT '',
            ip         VARCHAR(64) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_panel_events_course ON panel_events (course_id, id)";
    }

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        Database::execSchema(Database::pdo(), self::ddl());
    }

    public static function reset(): void { self::$ready = false; }

    /* ══ Time ═════════════════════════════════════════════════════════════ */

    /** Pin "now" (a Unix time) for tests; null returns to the real clock. */
    public static function setClock(?int $ts): void { self::$clock = $ts; }
    public static function now(): int { return self::$clock ?? time(); }
    public static function stamp(?int $ts = null): string { return gmdate('Y-m-d H:i:s', $ts ?? self::now()); }

    private static function reasonOk(string $r): bool { return mb_strlen(trim($r)) >= self::REASON_MIN; }
    private static function db(): PDO { self::ensure(); return Database::pdo(); }
    private static function one(string $sql, array $args = []): ?array
    {
        $st = self::db()->prepare($sql); $st->execute($args);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    private static function all(string $sql, array $args = []): array
    {
        $st = self::db()->prepare($sql); $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
    private static function fail(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }

    /* ══ The trail ════════════════════════════════════════════════════════ */

    /** Append to panel_events and to the Studio-wide trail (lms_audit). Never throws. */
    public static function event(int $courseId, int $sessionId, int $bookingId, string $action, string $detail, string $actor): void
    {
        $ip = function_exists('av_client_ip') ? (string) av_client_ip() : '';
        try {
            self::db()->prepare('INSERT INTO panel_events (course_id, session_id, booking_id, action, detail, actor, ip, created_at) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$courseId, $sessionId, $bookingId, mb_substr($action, 0, 40), mb_substr($detail, 0, 2000), mb_substr($actor, 0, 191), mb_substr($ip, 0, 64), self::stamp()]);
        } catch (Throwable $e) { error_log('[panel] event: ' . $e->getMessage()); }
        try {
            (new LmsRepository())->audit('panel.' . $action, 'course#' . $courseId . ($sessionId ? ' session#' . $sessionId : '') . ($bookingId ? ' booking#' . $bookingId : ''), $detail, $actor !== '' ? $actor : 'admin');
        } catch (Throwable $e) { error_log('[panel] audit: ' . $e->getMessage()); }
    }

    /** The trail, newest first: one course's, or everything. */
    public static function events(int $courseId = 0, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        return $courseId > 0
            ? self::all('SELECT * FROM panel_events WHERE course_id = ? ORDER BY id DESC LIMIT ' . $limit, [$courseId])
            : self::all('SELECT * FROM panel_events ORDER BY id DESC LIMIT ' . $limit);
    }

    /* ══ Settings: on/off, the brief, the rubric, the pass mark ═════════ */

    /** The rubric a new presentation starts from: four criteria, 100 points. Editable per course. */
    public static function defaultRubricText(): string
    {
        return "Covers the course's scope | 30 | 0: misses most of the outcomes; 15: covers some outcomes; 30: covers every outcome, with examples\n"
             . "Understanding and accuracy | 30 | 0: major errors; 15: mostly accurate; 30: accurate, and explains why\n"
             . "Application | 20 | 0: no application; 10: a general example; 20: applied to a real situation\n"
             . "Communication and answers to questions | 20 | 0: hard to follow; 10: clear in parts; 20: clear, organised, within time";
    }

    /**
     * A brief that covers the course's scope, drawn from what the course
     * promises (courses.outcomes, one per line) and what it teaches (its
     * modules and lessons). Staff edit it before turning the presentation on.
     */
    public static function generateBrief(int $courseId, int $minutes = self::DEFAULT_DURATION): string
    {
        $db = Database::pdo();
        $st = $db->prepare('SELECT title, outcomes FROM courses WHERE id = ?'); $st->execute([$courseId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return '';
        $outcomes = array_values(array_filter(array_map(static fn($l) => trim((string) preg_replace('/^[\-\*•·\s]+/u', '', $l)), preg_split('/\r?\n/', (string) $c['outcomes']) ?: []), static fn($l) => $l !== ''));
        $lines = [];
        $lines[] = 'Your end-of-course presentation: ' . $c['title'];
        $lines[] = '';
        $lines[] = 'In a presentation of about ' . max(5, $minutes) . ' minutes, show an independent panel that you can do what this course set out to teach. The panel will then ask you questions for a few minutes.';
        if ($outcomes) {
            $lines[] = '';
            $lines[] = 'Show each of these learning outcomes:';
            foreach ($outcomes as $o) $lines[] = '- ' . $o;
        }
        $mods = (new LmsRepository())->curriculum($courseId);
        if ($mods) {
            $lines[] = '';
            $lines[] = 'Draw on what the course covered:';
            foreach ($mods as $m) {
                $ls = array_map(static fn($l) => (string) $l['title'], $m['lessons'] ?? []);
                $lines[] = '- ' . $m['title'] . ($ls ? ': ' . implode('; ', array_slice($ls, 0, 8)) . (count($ls) > 8 ? '; and more' : '') : '');
            }
        }
        $lines[] = '';
        $lines[] = 'Use a real example from your own work or community where you can. You may bring slides; upload them on this page before the day so the panel can follow along.';
        return implode("\n", $lines);
    }

    /**
     * A course's settings. A course with no row is OFF (legacy behaviour),
     * with a generated brief and the default rubric ready to edit.
     */
    public static function settings(int $courseId): array
    {
        $r = self::one('SELECT * FROM panel_settings WHERE course_id = ?', [$courseId]);
        $criteria = [];
        if ($r && (string) $r['rubric_json'] !== '') $criteria = json_decode((string) $r['rubric_json'], true) ?: [];
        if (!$criteria) $criteria = Grading::parseRubric(self::defaultRubricText())['criteria'];
        $minutes = $r ? (int) $r['duration_min'] : self::DEFAULT_DURATION;
        return [
            'course_id' => $courseId,
            'saved' => $r !== null,
            'enabled' => self::REQUIRED_ON_EVERY_COURSE || ($r !== null && (int) $r['enabled'] === 1),
            'required' => self::REQUIRED_ON_EVERY_COURSE,
            'brief' => $r && trim((string) $r['brief']) !== '' ? (string) $r['brief'] : self::generateBrief($courseId, $minutes),
            'criteria' => $criteria,
            'rubric_text' => Grading::rubricText($criteria),
            'max_points' => Grading::rubricMax($criteria),
            'pass_mark' => Grading::passMark($courseId),   // the course's one pass mark
            'threshold' => $r ? (int) $r['threshold'] : self::DEFAULT_THRESHOLD,
            'duration_min' => $minutes,
            'updated_by' => $r ? (string) $r['updated_by'] : '',
            'updated_at' => $r ? (string) $r['updated_at'] : '',
        ];
    }

    /** The panel presentation is required on every course that gives a certificate, and
     *  cannot be turned off (ADR 0047). Kept as a constant so the rule is in one place. */
    public const REQUIRED_ON_EVERY_COURSE = true;

    /** Is this course's presentation on? The question the certificate asks. */
    public static function enabled(int $courseId): bool
    {
        if (self::REQUIRED_ON_EVERY_COURSE) return $courseId > 0;
        try {
            $r = self::one('SELECT enabled FROM panel_settings WHERE course_id = ?', [$courseId]);
            return $r !== null && (int) $r['enabled'] === 1;
        } catch (Throwable $e) { error_log('[panel] enabled: ' . $e->getMessage()); return false; }
    }

    /**
     * Save a course's settings. $d: enabled (bool), brief, rubric (editor
     * text, Grading::parseRubric format), threshold, duration_min. The pass
     * mark is the course's (set by its lead, Grading::setPassMark).
     * Turning the presentation off needs a reason: learners part-way through
     * stop needing it, so it is a decision worth recording.
     */
    public static function saveSettings(int $courseId, array $d, string $actor): array
    {
        $db = self::db();
        $c = $db->prepare('SELECT id FROM courses WHERE id = ?'); $c->execute([$courseId]);
        if (!$c->fetchColumn()) return self::fail('course', 'No such course.');
        $cur = self::settings($courseId);
        $rub = Grading::parseRubric((string) ($d['rubric'] ?? $cur['rubric_text']));
        if (!$rub['ok']) return self::fail('rubric', $rub['error']);
        $int = static function ($v, int $min, int $max): ?int { $v = trim((string) $v); return preg_match('/^\d+$/', $v) && (int) $v >= $min && (int) $v <= $max ? (int) $v : null; };
        $thr = $int($d['threshold'] ?? $cur['threshold'], 1, 100);
        if ($thr === null) return self::fail('threshold', 'The threshold is a whole number of points from 1 to 100.');
        $mins = $int($d['duration_min'] ?? $cur['duration_min'], 5, 180);
        if ($mins === null) return self::fail('duration', 'The presentation lasts between 5 and 180 minutes.');
        $brief = trim((string) ($d['brief'] ?? $cur['brief']));
        if ($brief === '') return self::fail('brief', 'Write the brief (or generate it from the course).');
        if (mb_strlen($brief) > 20000) return self::fail('brief', 'The brief is at most 20,000 characters.');
        /* Required everywhere: whatever the form says, it stays on (ADR 0047). */
        $on = self::REQUIRED_ON_EVERY_COURSE || !empty($d['enabled']);
        if ($cur['enabled'] && !$on && !self::reasonOk((string) ($d['reason'] ?? ''))) {
            return self::fail('reason', 'Turning the presentation off changes what learners need for a certificate. Write the reason (at least ' . self::REASON_MIN . ' characters).');
        }
        $vals = [$on ? 1 : 0, $brief, json_encode($rub['criteria'], JSON_UNESCAPED_UNICODE), $thr, $mins, mb_substr($actor, 0, 191), self::stamp()];
        $up = $db->prepare('UPDATE panel_settings SET enabled = ?, brief = ?, rubric_json = ?, threshold = ?, duration_min = ?, updated_by = ?, updated_at = ? WHERE course_id = ?');
        $up->execute(array_merge($vals, [$courseId]));
        if ($up->rowCount() === 0 && !$cur['saved']) {
            $db->prepare('INSERT INTO panel_settings (enabled, brief, rubric_json, threshold, duration_min, updated_by, updated_at, course_id) VALUES (?,?,?,?,?,?,?,?)')
               ->execute(array_merge($vals, [$courseId]));
        }
        $what = [];
        if ($on !== $cur['enabled']) $what[] = $on ? 'turned ON' : 'turned OFF (reason: ' . trim((string) ($d['reason'] ?? '')) . ')';
        if ($thr !== $cur['threshold']) $what[] = 'threshold ' . $cur['threshold'] . ' → ' . $thr;
        if (Grading::rubricText($rub['criteria']) !== $cur['rubric_text']) $what[] = 'rubric changed';
        if ($brief !== $cur['brief']) $what[] = 'brief changed';
        self::event($courseId, 0, 0, 'settings', $what ? implode('; ', $what) : 'saved, no change', $actor);
        /* On, the presentation is required of everyone: certificates held without it are revoked. */
        $swept = $on ? self::revokeUnpresented($courseId, $actor) : ['revoked' => 0];
        return ['ok' => true, 'settings' => self::settings($courseId), 'revoked' => $swept['revoked']];
    }

    /** Every course with its presentation state, for the Studio overview. */
    public static function overview(): array
    {
        self::ensure();
        $rows = Database::pdo()->query(
            "SELECT co.id, co.title, co.slug, co.status, COALESCE(ps.enabled, 0) AS enabled,
                    (SELECT COUNT(*) FROM panel_sessions s WHERE s.course_id = co.id AND s.status = 'scheduled') AS sessions,
                    (SELECT COUNT(*) FROM panel_bookings b WHERE b.course_id = co.id AND b.status = 'booked') AS booked,
                    (SELECT COUNT(*) FROM panel_results r WHERE r.course_id = co.id AND r.released_at = '') AS awaiting_release
               FROM courses co LEFT JOIN panel_settings ps ON ps.course_id = co.id ORDER BY co.title")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) { foreach (['id', 'enabled', 'sessions', 'booked', 'awaiting_release'] as $k) $r[$k] = (int) $r[$k]; if (self::REQUIRED_ON_EVERY_COURSE) $r['enabled'] = 1; }
        unset($r);
        return $rows;
    }

    /* ══ Sessions ═════════════════════════════════════════════════════════ */

    public static function session(int $id): ?array
    {
        return self::one('SELECT s.*, co.title AS course, co.slug AS course_slug FROM panel_sessions s JOIN courses co ON co.id = s.course_id WHERE s.id = ?', [$id]);
    }

    /** A course's sessions, soonest first. */
    public static function sessions(int $courseId): array
    {
        return self::all('SELECT * FROM panel_sessions WHERE course_id = ? ORDER BY starts_at, id', [$courseId]);
    }

    /**
     * Schedule a session or change one. $d: starts (local "Y-m-d H:i" or
     * "Y-m-dTH:i"), ends (optional), venue and/or link, capacity, notes.
     */
    public static function saveSession(int $courseId, array $d, string $actor, int $id = 0): array
    {
        $db = self::db();
        if (!self::enabled($courseId)) return self::fail('off', 'Turn the presentation on for this course first.');
        $cur = null;
        if ($id > 0) {
            $cur = self::session($id);
            if (!$cur || (int) $cur['course_id'] !== $courseId) return self::fail('missing', 'No such session.');
            if ($cur['status'] === 'cancelled') return self::fail('cancelled', 'This session was cancelled.');
        }
        $starts = Grading::fromLocal(str_replace('T', ' ', trim((string) ($d['starts'] ?? ''))));
        if ($starts === null || $starts === '') return self::fail('starts', 'Give the date and start time.');
        $endsRaw = trim((string) ($d['ends'] ?? ''));
        if ($endsRaw !== '') {
            $ends = Grading::fromLocal(str_replace('T', ' ', $endsRaw));
            if ($ends === null || $ends === '') return self::fail('ends', 'Give the end time as a date and time, or leave it empty for two hours.');
        } else {
            $ends = gmdate('Y-m-d H:i:s', (int) strtotime($starts . ' UTC') + 2 * 3600);
        }
        if ($ends <= $starts) return self::fail('ends', 'The session must end after it starts.');
        $venue = mb_substr(trim((string) ($d['venue'] ?? '')), 0, 300);
        $link = trim((string) ($d['link'] ?? ''));
        if ($link !== '' && (!filter_var($link, FILTER_VALIDATE_URL) || !preg_match('~^https://~i', $link) || strlen($link) > 500)) return self::fail('link', 'The online link must be a full address starting with https://.');
        if ($venue === '' && $link === '') return self::fail('where', 'Give a venue, an online link, or both.');
        $cap = (int) ($d['capacity'] ?? 8);
        if ($cap < 1 || $cap > 60) return self::fail('capacity', 'Capacity is between 1 and 60 learners.');
        $notes = mb_substr(trim((string) ($d['notes'] ?? '')), 0, 2000);
        if ($cur) {
            $booked = (int) self::one("SELECT COUNT(*) n FROM panel_bookings WHERE session_id = ? AND status = 'booked'", [$id])['n'];
            if ($cap < $booked) return self::fail('capacity', $booked . ' learners are booked; capacity cannot be lower.');
            $db->prepare('UPDATE panel_sessions SET starts_at = ?, ends_at = ?, venue = ?, link = ?, capacity = ?, notes = ? WHERE id = ?')->execute([$starts, $ends, $venue, $link, $cap, $notes, $id]);
            self::event($courseId, $id, 0, 'session_change', 'from ' . $cur['starts_at'] . ' UTC at ' . trim($cur['venue'] . ' ' . $cur['link']) . ' to ' . $starts . ' UTC at ' . trim($venue . ' ' . $link), $actor);
        } else {
            $db->prepare("INSERT INTO panel_sessions (course_id, starts_at, ends_at, venue, link, capacity, status, notes, created_by, created_at) VALUES (?,?,?,?,?,?,'scheduled',?,?,?)")
               ->execute([$courseId, $starts, $ends, $venue, $link, $cap, $notes, mb_substr($actor, 0, 191), self::stamp()]);
            $id = (int) $db->lastInsertId();
            self::event($courseId, $id, 0, 'session_add', $starts . ' UTC at ' . trim($venue . ' ' . $link), $actor);
        }
        return ['ok' => true, 'id' => $id, 'session' => self::session($id)];
    }

    /** Cancel a session: refused once anybody in it has an agreed result. Bookings are cancelled with it. */
    public static function cancelSession(int $id, string $reason, string $actor): array
    {
        $s = self::session($id);
        if (!$s) return self::fail('missing', 'No such session.');
        if ($s['status'] === 'cancelled') return self::fail('already', 'This session is already cancelled.');
        if (!self::reasonOk($reason)) return self::fail('reason', 'Write the reason for cancelling (at least ' . self::REASON_MIN . ' characters).');
        $agreed = (int) self::one('SELECT COUNT(*) n FROM panel_results r JOIN panel_bookings b ON b.id = r.booking_id WHERE b.session_id = ?', [$id])['n'];
        if ($agreed > 0) return self::fail('agreed', 'Results have been agreed in this session, so it cannot be cancelled.');
        $db = self::db();
        $db->prepare("UPDATE panel_sessions SET status = 'cancelled', cancel_reason = ? WHERE id = ?")->execute([trim($reason), $id]);
        $db->prepare("UPDATE panel_bookings SET status = 'cancelled', cancel_reason = ? WHERE session_id = ? AND status = 'booked'")->execute(['session cancelled: ' . trim($reason), $id]);
        self::event((int) $s['course_id'], $id, 0, 'session_cancel', trim($reason), $actor);
        return ['ok' => true];
    }

    /* ══ The panel ════════════════════════════════════════════════════════ */

    /**
     * Independent of the course's teaching: no seat on its team, or the
     * External examiner seat. Lead, instructor and assistant seats are not.
     */
    public static function isIndependent(array $member, int $courseId): bool
    {
        if ((int) $member['user_id'] <= 0) return false;
        $role = CourseTeam::roleOf($courseId, (int) $member['user_id']);
        return $role === null || $role === 'examiner';
    }

    public static function member(int $id): ?array
    {
        return self::one('SELECT * FROM panel_members WHERE id = ?', [$id]);
    }

    /**
     * The active panel of a session, with names, team seat and whether each is
     * independent. An outside examiner whose invitation is not yet accepted is
     * not on it yet (see invited()).
     */
    public static function panel(int $sessionId): array
    {
        $s = self::session($sessionId);
        if (!$s) return [];
        self::adoptAccepted();
        $rows = self::all("SELECT m.*, u.name, u.email FROM panel_members m JOIN lms_users u ON u.id = m.user_id
                            WHERE m.session_id = ? AND m.removed_at = '' AND m.user_id > 0 ORDER BY m.id", [$sessionId]);
        foreach ($rows as &$r) {
            $r['id'] = (int) $r['id'];
            $r['team_role'] = CourseTeam::roleOf((int) $s['course_id'], (int) $r['user_id']);
            $r['kind'] = $r['team_role'] === 'examiner' ? 'examiner' : 'account';
            $r['independent'] = self::isIndependent($r, (int) $s['course_id']);
        }
        unset($r);
        return $rows;
    }

    /** Outside examiners invited onto this session's panel whose invitation is still pending. */
    public static function invited(int $sessionId): array
    {
        self::adoptAccepted();
        return self::all("SELECT m.id, m.invite_id, i.email, i.expires_at, i.revoked_at FROM panel_members m JOIN course_invites i ON i.id = m.invite_id
                           WHERE m.session_id = ? AND m.removed_at = '' AND m.user_id = 0 AND m.invite_id > 0 ORDER BY m.id", [$sessionId]);
    }

    /**
     * An accepted invitation puts its examiner on the panel: the seat row
     * waiting on invite_id takes the account that accepted it. Run before
     * any panel is read, so nothing in lib/CourseInvites has to know about
     * panels.
     */
    public static function adoptAccepted(): void
    {
        try {
            self::db()->exec("UPDATE panel_members SET user_id = (SELECT i.accepted_user FROM course_invites i WHERE i.id = panel_members.invite_id)
                               WHERE user_id = 0 AND invite_id > 0 AND removed_at = ''
                                 AND EXISTS (SELECT 1 FROM course_invites i WHERE i.id = panel_members.invite_id AND i.accepted_at <> '' AND i.accepted_user > 0)");
        } catch (Throwable $e) { error_log('[panel] adopt accepted invites: ' . $e->getMessage()); }
    }

    /** Whether this accepted invitation was for a panel (academy/join.php sends them to "My panels"). */
    public static function inviteIsForPanel(int $inviteId): bool
    {
        return $inviteId > 0 && self::one("SELECT 1 x FROM panel_members WHERE invite_id = ? AND removed_at = ''", [$inviteId]) !== null;
    }

    /** Whether a session's panel is properly formed: two or more, one or more independent. */
    public static function panelCheck(int $sessionId): array
    {
        $p = self::panel($sessionId);
        $errors = [];
        if (count($p) < self::MIN_PANEL) $errors[] = 'A panel needs at least ' . self::MIN_PANEL . ' panellists (it has ' . count($p) . ').';
        if (!array_filter($p, static fn($m) => $m['independent'])) $errors[] = 'At least one panellist must not teach on this course (no seat on its teaching team), or be an outside examiner.';
        return ['ok' => !$errors, 'errors' => $errors, 'size' => count($p), 'independent' => count(array_filter($p, static fn($m) => $m['independent']))];
    }

    /** Add an Academy account to a session's panel. Staff only (the Studio). */
    public static function addPanellist(int $sessionId, int $userId, string $actor): array
    {
        $s = self::session($sessionId);
        if (!$s) return self::fail('missing', 'No such session.');
        if ($s['status'] === 'cancelled') return self::fail('cancelled', 'This session was cancelled.');
        $u = self::one("SELECT id, name, email, status FROM lms_users WHERE id = ?", [$userId]);
        if (!$u || $u['status'] !== 'active') return self::fail('user', 'No active Academy account for that person.');
        if (self::one("SELECT 1 x FROM panel_bookings WHERE course_id = ? AND user_id = ? AND status = 'booked'", [(int) $s['course_id'], $userId])) {
            return self::fail('learner', 'That person is booked to present on this course, so cannot sit on its panel.');
        }
        self::adoptAccepted();
        if (self::one("SELECT id FROM panel_members WHERE session_id = ? AND user_id = ? AND removed_at = ''", [$sessionId, $userId])) return self::fail('dup', 'That person is already on this panel.');
        $db = self::db();
        $db->prepare('INSERT INTO panel_members (session_id, user_id, invite_id, added_by, added_at) VALUES (?,?,0,?,?)')->execute([$sessionId, $userId, mb_substr($actor, 0, 191), self::stamp()]);
        $mid = (int) $db->lastInsertId();
        $role = CourseTeam::roleOf((int) $s['course_id'], $userId);
        self::event((int) $s['course_id'], $sessionId, 0, 'panel_add', $u['name'] . ' <' . $u['email'] . '>'
            . ($role === null ? ' (independent: no teaching seat)' : ($role === 'examiner' ? ' (independent: external examiner)' : ' (teaches on the course: ' . CourseTeam::label($role) . ')')), $actor);
        return ['ok' => true, 'id' => $mid, 'check' => self::panelCheck($sessionId)];
    }

    /** Take somebody off a panel. Refused once they have submitted a score: the panel that judged stays on record. */
    public static function removePanellist(int $memberId, string $reason, string $actor): array
    {
        $m = self::member($memberId);
        if (!$m || $m['removed_at'] !== '') return self::fail('missing', 'No such panellist.');
        if (!self::reasonOk($reason)) return self::fail('reason', 'Write the reason (at least ' . self::REASON_MIN . ' characters).');
        $scored = self::one("SELECT 1 x FROM panel_scores WHERE member_id = ? AND status = 'submitted'", [$memberId]);
        if ($scored) return self::fail('scored', 'This panellist has submitted scores, so they stay on the panel record. Exclude them for a learner through a conflict instead.');
        $s = self::session((int) $m['session_id']);
        self::db()->prepare('UPDATE panel_members SET removed_at = ?, removed_by = ?, remove_reason = ? WHERE id = ?')->execute([self::stamp(), mb_substr($actor, 0, 191), trim($reason), $memberId]);
        self::db()->prepare("DELETE FROM panel_scores WHERE member_id = ? AND status = 'draft'")->execute([$memberId]);
        self::event((int) ($s['course_id'] ?? 0), (int) $m['session_id'], 0, 'panel_remove', 'member#' . $memberId . ': ' . trim($reason), $actor);
        return ['ok' => true];
    }

    /* ══ Bookings ═════════════════════════════════════════════════════════ */

    public static function booking(int $id): ?array
    {
        return self::one('SELECT b.*, u.name AS learner, u.email AS learner_email FROM panel_bookings b JOIN lms_users u ON u.id = b.user_id WHERE b.id = ?', [$id]);
    }

    /** The bookings in a session (cancelled ones too, last). */
    public static function bookings(int $sessionId): array
    {
        return self::all("SELECT b.*, u.name AS learner, u.email AS learner_email FROM panel_bookings b JOIN lms_users u ON u.id = b.user_id
                           WHERE b.session_id = ? ORDER BY CASE WHEN b.status = 'booked' THEN 0 ELSE 1 END, u.name", [$sessionId]);
    }

    /** The learner's open booking on a course: booked, and not yet released. */
    public static function openBooking(int $userId, int $courseId): ?array
    {
        return self::one("SELECT b.* FROM panel_bookings b LEFT JOIN panel_results r ON r.booking_id = b.id
                           WHERE b.course_id = ? AND b.user_id = ? AND b.status = 'booked' AND (r.id IS NULL OR r.released_at = '')
                           ORDER BY b.id DESC LIMIT 1", [$courseId, $userId]);
    }

    /**
     * Book a learner into a session. Staff only (the Studio). The learner must
     * have completed the course work, hold no valid certificate for the
     * course, have no other open booking, and not sit on the session's panel.
     */
    public static function book(int $sessionId, int $userId, string $actor): array
    {
        $s = self::session($sessionId);
        if (!$s) return self::fail('missing', 'No such session.');
        if ($s['status'] === 'cancelled') return self::fail('cancelled', 'This session was cancelled.');
        $cid = (int) $s['course_id'];
        if (!self::enabled($cid)) return self::fail('off', 'This course\'s presentation is turned off.');
        $u = self::one('SELECT id, name, email FROM lms_users WHERE id = ?', [$userId]);
        if (!$u) return self::fail('user', 'No Academy account for that learner.');
        $lms = new LmsRepository();
        if (!$lms->courseworkMet($userId, $cid)) return self::fail('coursework', 'This learner has not completed the course work yet (every lesson, and a passing grade on the graded items), so cannot present.');
        if ($lms->getCertificate($userId, $cid)) return self::fail('certified', 'This learner already holds a certificate for the course.');
        if ($ob = self::openBooking($userId, $cid)) return self::fail('booked', 'This learner already has a booking on this course (session #' . (int) $ob['session_id'] . '). Cancel it first.');
        if (self::one("SELECT 1 x FROM panel_members WHERE session_id = ? AND user_id = ? AND removed_at = ''", [$sessionId, $userId])) return self::fail('panellist', 'This learner sits on this session\'s panel.');
        $n = (int) self::one("SELECT COUNT(*) n FROM panel_bookings WHERE session_id = ? AND status = 'booked'", [$sessionId])['n'];
        if ($n >= (int) $s['capacity']) return self::fail('full', 'This session is full.');
        $db = self::db();
        $db->prepare("INSERT INTO panel_bookings (session_id, course_id, user_id, status, booked_by, booked_at) VALUES (?,?,?,'booked',?,?)")
           ->execute([$sessionId, $cid, $userId, mb_substr($actor, 0, 191), self::stamp()]);
        $bid = (int) $db->lastInsertId();
        self::event($cid, $sessionId, $bid, 'book', $u['name'] . ' <' . $u['email'] . '>', $actor);
        self::mailLearner($u, 'Your presentation is booked: ' . $s['course'],
            '<p>Your end-of-course presentation for <strong>' . htmlspecialchars((string) $s['course'], ENT_QUOTES, 'UTF-8') . '</strong> is booked for '
            . htmlspecialchars(Grading::toLocal((string) $s['starts_at']), ENT_QUOTES, 'UTF-8') . '.</p><p>The brief, the venue or link, and a place to upload your slides are on '
            . '<a href="' . htmlspecialchars(self::learnerUrl((string) $s['course_slug']), ENT_QUOTES, 'UTF-8') . '">your presentation page</a>.</p>');
        return ['ok' => true, 'id' => $bid];
    }

    /** Cancel a booking, with a reason. Refused once the result is agreed. */
    public static function unbook(int $bookingId, string $reason, string $actor): array
    {
        $b = self::booking($bookingId);
        if (!$b || $b['status'] !== 'booked') return self::fail('missing', 'No such booking.');
        if (!self::reasonOk($reason)) return self::fail('reason', 'Write the reason (at least ' . self::REASON_MIN . ' characters).');
        if (self::result($bookingId)) return self::fail('agreed', 'This learner\'s result is agreed; it cannot be cancelled. An admin may amend the result instead.');
        self::db()->prepare("UPDATE panel_bookings SET status = 'cancelled', cancel_reason = ? WHERE id = ?")->execute([trim($reason), $bookingId]);
        self::event((int) $b['course_id'], (int) $b['session_id'], $bookingId, 'unbook', $b['learner'] . ': ' . trim($reason), $actor);
        return ['ok' => true];
    }

    /** The learner adds slides (one file and/or a link) to their open booking, before the result is agreed. */
    public static function attachSlides(int $bookingId, int $userId, string $link, ?array $file): array
    {
        $b = self::booking($bookingId);
        if (!$b || (int) $b['user_id'] !== $userId || $b['status'] !== 'booked') return self::fail('missing', 'No such booking.');
        if (self::result($bookingId)) return self::fail('agreed', 'Your result has been agreed, so the slides can no longer change.');
        $link = trim($link);
        if ($link !== '' && (!filter_var($link, FILTER_VALIDATE_URL) || !preg_match('~^https://~i', $link) || strlen($link) > 500)) return self::fail('link', 'The link must be a full address starting with https://.');
        $set = ['slides_link = ?' => $link, 'slides_at = ?' => self::stamp()];
        if ($file !== null) {
            $chk = GradingWork::checkFile((string) ($file['name'] ?? ''), (string) ($file['bytes'] ?? ''));
            if (!$chk['ok']) return $chk;
            $store = 'panel-' . bin2hex(random_bytes(12)) . '.' . $chk['ext'];
            if (@file_put_contents(GradingWork::storeDir() . '/' . $store, $chk['bytes']) === false) return self::fail('store', 'The file could not be saved. Try again.');
            if ((string) $b['slides_store'] !== '') @unlink(GradingWork::storeDir() . '/' . basename((string) $b['slides_store']));
            $set += ['slides_name = ?' => $chk['name'], 'slides_store = ?' => $store, 'slides_mime = ?' => $chk['mime'], 'slides_size = ?' => $chk['size']];
        } elseif ($link === '' && (string) $b['slides_store'] === '') {
            return self::fail('empty', 'Attach a file or give a link.');
        }
        self::db()->prepare('UPDATE panel_bookings SET ' . implode(', ', array_keys($set)) . ' WHERE id = ?')->execute(array_merge(array_values($set), [$bookingId]));
        self::event((int) $b['course_id'], (int) $b['session_id'], $bookingId, 'slides', ($file !== null ? 'file ' . ($set['slides_name = ?'] ?? '') : '') . ($link !== '' ? ' link' : ''), (string) $b['learner_email']);
        return ['ok' => true];
    }

    public static function slidesPath(array $booking): ?string
    {
        $store = basename((string) $booking['slides_store']);
        if ($store === '') return null;
        $p = GradingWork::storeDir() . '/' . $store;
        return is_file($p) ? $p : null;
    }

    /* ══ Conflicts of interest ════════════════════════════════════════════ */

    public static function declaration(int $memberId, int $learnerId): ?array
    {
        return self::one('SELECT * FROM panel_declarations WHERE member_id = ? AND learner_id = ?', [$memberId, $learnerId]);
    }

    /**
     * A panellist declares, for one learner, "no conflict" ($conflict false)
     * or a conflict with what it is. A "no conflict" may later become a
     * conflict (before they submit a score for that learner); a conflict is
     * not withdrawn by the panellist — an admin decides it.
     */
    public static function declareInterest(int $memberId, int $learnerId, bool $conflict, string $detail, string $actor): array
    {
        $m = self::member($memberId);
        if (!$m || $m['removed_at'] !== '') return self::fail('missing', 'You are not on this panel.');
        $b = self::one("SELECT id, course_id FROM panel_bookings WHERE session_id = ? AND user_id = ? AND status = 'booked'", [(int) $m['session_id'], $learnerId]);
        if (!$b) return self::fail('learner', 'That learner is not booked in this session.');
        $detail = trim($detail);
        if ($conflict && mb_strlen($detail) < self::REASON_MIN) return self::fail('detail', 'Say what the conflict is (at least ' . self::REASON_MIN . ' characters): for example a relative, a close colleague, or someone you have mentored.');
        if (!$conflict && GradingWork::hasConflict((int) $b['course_id'], (int) $m['user_id'], $learnerId)) {
            return self::fail('marking_conflict', 'You have declared a conflict with this learner when marking this course\'s work. Declare the same conflict here.');
        }
        $cur = self::declaration($memberId, $learnerId);
        if ($cur && $cur['status'] === 'conflict') return self::fail('conflict', 'You have declared a conflict for this learner. An admin decides it; it cannot be withdrawn here.');
        if ($cur && !$conflict) return ['ok' => true, 'unchanged' => true];
        if ($cur && $conflict && self::one("SELECT 1 x FROM panel_scores WHERE booking_id = ? AND member_id = ? AND status = 'submitted'", [(int) $b['id'], $memberId])) {
            return self::fail('scored', 'You have already submitted a score for this learner. Tell the Academy Registrar about the conflict directly.');
        }
        $db = self::db();
        if ($cur) {
            $db->prepare("UPDATE panel_declarations SET status = 'conflict', detail = ?, declared_at = ?, decision = '', decision_reason = NULL, decided_by = '', decided_at = '' WHERE id = ?")
               ->execute([mb_substr($detail, 0, 2000), self::stamp(), (int) $cur['id']]);
        } else {
            $db->prepare('INSERT INTO panel_declarations (member_id, session_id, learner_id, status, detail, declared_at) VALUES (?,?,?,?,?,?)')
               ->execute([$memberId, (int) $m['session_id'], $learnerId, $conflict ? 'conflict' : 'none', $conflict ? mb_substr($detail, 0, 2000) : null, self::stamp()]);
        }
        if ($conflict) $db->prepare("DELETE FROM panel_scores WHERE booking_id = ? AND member_id = ? AND status = 'draft'")->execute([(int) $b['id'], $memberId]);
        self::event((int) $b['course_id'], (int) $m['session_id'], (int) $b['id'], $conflict ? 'conflict_declared' : 'no_conflict', 'member#' . $memberId . ($conflict ? ': ' . $detail : ''), $actor);
        return ['ok' => true];
    }

    /** An admin accepts a declared conflict (the panellist may score) or confirms the exclusion. A reason either way. */
    public static function decideConflict(int $declId, string $decision, string $reason, string $actor): array
    {
        $d = self::one('SELECT * FROM panel_declarations WHERE id = ?', [$declId]);
        if (!$d || $d['status'] !== 'conflict') return self::fail('missing', 'No such declared conflict.');
        if (!in_array($decision, ['accepted', 'excluded'], true)) return self::fail('decision', 'Accept the conflict or exclude the panellist.');
        if (!self::reasonOk($reason)) return self::fail('reason', 'Write the reason for the decision (at least ' . self::REASON_MIN . ' characters).');
        $b = self::one("SELECT id, course_id FROM panel_bookings WHERE session_id = ? AND user_id = ? AND status = 'booked'", [(int) $d['session_id'], (int) $d['learner_id']]);
        if ($b && self::result((int) $b['id'])) return self::fail('agreed', 'This learner\'s result is already agreed.');
        self::db()->prepare('UPDATE panel_declarations SET decision = ?, decision_reason = ?, decided_by = ?, decided_at = ? WHERE id = ?')
            ->execute([$decision, trim($reason), mb_substr($actor, 0, 191), self::stamp(), $declId]);
        self::event((int) ($b['course_id'] ?? 0), (int) $d['session_id'], (int) ($b['id'] ?? 0), 'conflict_' . $decision, 'member#' . $d['member_id'] . ': ' . trim($reason), $actor);
        return ['ok' => true];
    }

    /**
     * Where a panellist stands for one learner:
     *   'undeclared'  no declaration yet: may not score
     *   'clear'       declared no conflict: may score
     *   'accepted'    declared a conflict that an admin accepted: may score
     *   'pending'     declared a conflict, not yet decided: may not score
     *   'excluded'    declared a conflict that was not accepted: excluded for this learner
     */
    public static function standingFor(int $memberId, int $learnerId): string
    {
        $d = self::declaration($memberId, $learnerId);
        if (!$d) return 'undeclared';
        if ($d['status'] === 'none') return 'clear';
        return $d['decision'] === 'accepted' ? 'accepted' : ($d['decision'] === 'excluded' ? 'excluded' : 'pending');
    }

    /* ══ Scoring ══════════════════════════════════════════════════════════ */

    /** May this panellist score this booking now? */
    public static function canScore(int $memberId, int $bookingId): array
    {
        $m = self::member($memberId);
        $b = self::booking($bookingId);
        if (!$m || $m['removed_at'] !== '' || !$b || (int) $b['session_id'] !== (int) $m['session_id']) return self::fail('missing', 'You are not on this learner\'s panel.');
        if ($b['status'] !== 'booked') return self::fail('cancelled', 'This booking was cancelled.');
        if (self::result($bookingId)) return self::fail('agreed', 'This learner\'s result is agreed and locked.');
        $chk = self::panelCheck((int) $m['session_id']);
        if (!$chk['ok']) return self::fail('panel', 'The panel is not fully formed yet: ' . implode(' ', $chk['errors']));
        $st = self::standingFor($memberId, (int) $b['user_id']);
        if ($st === 'undeclared') return self::fail('declare', 'Declare whether you have a conflict of interest with this learner before scoring.');
        if ($st === 'pending') return self::fail('pending', 'You declared a conflict with this learner. An admin must accept it before you can score.');
        if ($st === 'excluded') return self::fail('excluded', 'You are excluded from scoring this learner because of a declared conflict.');
        return ['ok' => true];
    }

    public static function score(int $memberId, int $bookingId): ?array
    {
        $r = self::one('SELECT * FROM panel_scores WHERE booking_id = ? AND member_id = ?', [$bookingId, $memberId]);
        if ($r) $r['scores'] = json_decode((string) $r['scores_json'], true) ?: [];
        return $r;
    }

    /**
     * Save a panellist's score for a learner: every criterion, with comments.
     * $submit true makes it final for that panellist (and opens the others'
     * scores to them). A draft may be incomplete; a submission may not.
     */
    public static function saveScore(int $memberId, int $bookingId, array $scores, string $comments, bool $submit, string $actor): array
    {
        $can = self::canScore($memberId, $bookingId);
        if (!$can['ok']) return $can;
        $cur = self::score($memberId, $bookingId);
        if ($cur && $cur['status'] === 'submitted') return self::fail('submitted', 'You have already submitted your score for this learner.');
        $b = self::booking($bookingId);
        $set = self::settings((int) $b['course_id']);
        $comments = trim($comments);
        if (mb_strlen($comments) > 5000) return self::fail('comments', 'Comments are at most 5,000 characters.');
        $clean = [];
        foreach ($set['criteria'] as $i => $c) {
            $v = $scores[$i] ?? null;
            if ($v === null || $v === '') { $clean[$i] = null; continue; }
            if (!is_numeric($v) || (float) $v < 0 || (float) $v > (float) $c['max']) return self::fail('range', '"' . $c['name'] . '" is scored from 0 to ' . Grading::num((float) $c['max']) . '.');
            $clean[$i] = (float) $v;
        }
        $points = 0.0; $max = (float) $set['max_points'];
        if ($submit) {
            $chk = Grading::scoreRubric($set['criteria'], $clean);
            if (!$chk['ok']) return self::fail('incomplete', $chk['error']);
            if ($comments === '') return self::fail('comments', 'Add comments that explain your scores before submitting.');
            $points = (float) $chk['points'];
        } else {
            $points = (float) array_sum(array_filter($clean, static fn($v) => $v !== null));
        }
        $pct = $max > 0 ? round($points / $max * 100, 1) : 0.0;
        $vals = [json_encode($clean), $points, $max, $pct, $comments, $submit ? 'submitted' : 'draft', $submit ? self::stamp() : '', self::stamp()];
        $db = self::db();
        if ($cur) {
            $up = $db->prepare("UPDATE panel_scores SET scores_json = ?, points = ?, max_points = ?, pct = ?, comments = ?, status = ?, submitted_at = ?, updated_at = ? WHERE id = ? AND status = 'draft'");
            $up->execute(array_merge($vals, [(int) $cur['id']]));
            if ($up->rowCount() !== 1) return self::fail('submitted', 'You have already submitted your score for this learner.');
        } else {
            $db->prepare('INSERT INTO panel_scores (scores_json, points, max_points, pct, comments, status, submitted_at, updated_at, booking_id, member_id) VALUES (?,?,?,?,?,?,?,?,?,?)')
               ->execute(array_merge($vals, [$bookingId, $memberId]));
        }
        if ($submit) self::event((int) $b['course_id'], (int) $b['session_id'], $bookingId, 'score_submit', 'member#' . $memberId . ' scored ' . Grading::num($pct) . '%', $actor);
        return ['ok' => true, 'pct' => $pct, 'submitted' => $submit];
    }

    /**
     * The scores one panellist may see for a learner: their own always; the
     * others' only once their own is submitted, and never for a learner they
     * are excluded from. Drafts are never shown to anybody but their author.
     */
    public static function scoresVisibleTo(int $memberId, int $bookingId): array
    {
        $own = self::score($memberId, $bookingId);
        $b = self::booking($bookingId);
        if (!$b) return ['own' => null, 'others' => [], 'locked' => true];
        $st = self::standingFor($memberId, (int) $b['user_id']);
        $open = $own !== null && $own['status'] === 'submitted' && in_array($st, ['clear', 'accepted'], true);
        return ['own' => $own, 'others' => $open ? array_values(array_filter(self::submittedScores($bookingId), static fn($s) => (int) $s['member_id'] !== $memberId)) : [], 'locked' => !$open];
    }

    /** Every submitted score for a learner, with who gave it. For staff and for agreement. */
    public static function submittedScores(int $bookingId): array
    {
        $rows = self::all("SELECT s.*, m.user_id, u.name FROM panel_scores s
                             JOIN panel_members m ON m.id = s.member_id LEFT JOIN lms_users u ON u.id = m.user_id
                            WHERE s.booking_id = ? AND s.status = 'submitted' ORDER BY s.submitted_at, s.id", [$bookingId]);
        foreach ($rows as &$r) { $r['scores'] = json_decode((string) $r['scores_json'], true) ?: []; $r['name'] = (string) $r['name']; }
        unset($r);
        return $rows;
    }

    /* ══ Agreement ════════════════════════════════════════════════════════ */

    public static function result(int $bookingId): ?array
    {
        return self::one('SELECT * FROM panel_results WHERE booking_id = ?', [$bookingId]);
    }

    /**
     * Where a learner's scoring stands, and whether a result can be agreed:
     * who is eligible (not excluded), who has submitted, the spread, the mean,
     * and why agreement is not yet possible.
     */
    public static function agreementState(int $bookingId): array
    {
        $b = self::booking($bookingId);
        if (!$b) return ['ok' => false, 'blockers' => ['No such booking.']];
        $set = self::settings((int) $b['course_id']);
        $panel = self::panel((int) $b['session_id']);
        $submitted = [];
        foreach (self::submittedScores($bookingId) as $s) $submitted[(int) $s['member_id']] = $s;
        $eligible = []; $blockers = []; $excluded = [];
        foreach ($panel as $m) {
            $st = self::standingFor((int) $m['id'], (int) $b['user_id']);
            if ($st === 'excluded') { $excluded[] = $m['name']; continue; }
            $eligible[] = $m + ['standing' => $st, 'submitted' => isset($submitted[(int) $m['id']])];
            if ($st === 'undeclared') $blockers[] = $m['name'] . ' has not declared whether they have a conflict.';
            elseif ($st === 'pending') $blockers[] = $m['name'] . ' declared a conflict that an admin has not decided.';
            elseif (!isset($submitted[(int) $m['id']])) $blockers[] = $m['name'] . ' has not submitted a score.';
        }
        $scoring = array_values(array_filter($eligible, static fn($m) => $m['submitted']));
        if (count($eligible) < self::MIN_PANEL) $blockers[] = 'At least ' . self::MIN_PANEL . ' panellists must score this learner (' . count($eligible) . ' can, after conflicts). Add a panellist.';
        if (!array_filter($eligible, static fn($m) => $m['independent'])) $blockers[] = 'At least one panellist scoring this learner must be independent of the course\'s teaching team.';
        $sheets = array_map(static fn($m) => $submitted[(int) $m['id']], $scoring);
        $pcts = array_map(static fn($s) => (float) $s['pct'], $sheets);
        $spread = $pcts ? round(max($pcts) - min($pcts), 1) : 0.0;
        $mean = $pcts ? round(array_sum($pcts) / count($pcts), 1) : null;
        $crit = self::criterionStats($set['criteria'], $sheets, (int) $set['threshold']);
        /* The suggested score: the median once three or more score, so one outlier
           cannot drag the result; the mean of two. */
        $median = $pcts ? self::median($pcts) : null;
        $suggested = $pcts ? (count($pcts) >= 3 ? $median : $mean) : null;
        $split = array_values(array_filter($crit, static fn($c) => $c['divergent']));
        return ['ok' => !$blockers, 'blockers' => array_values(array_unique($blockers)), 'eligible' => count($eligible), 'submitted' => count($scoring),
                'excluded' => $excluded, 'spread' => $spread, 'mean' => $mean, 'median' => $median, 'suggested' => $suggested,
                'low' => $pcts ? min($pcts) : null, 'high' => $pcts ? max($pcts) : null,
                'criteria' => $crit, 'weak' => array_values(array_map(static fn($c) => $c['name'], array_filter($crit, static fn($c) => $c['weak']))),
                'split' => array_map(static fn($c) => $c['name'], $split),
                'threshold' => $set['threshold'], 'floor' => self::CRITERION_FLOOR,
                'needs_note' => $spread > $set['threshold'] || $split !== [], 'pass_mark' => $set['pass_mark']];
    }

    /**
     * Per criterion, across the submitted score sheets: the panel's mean as a share of
     * the criterion's points, how far apart the panellists were (also as a share), whether
     * that is over the course's threshold, and whether the mean falls below CRITERION_FLOOR.
     * @return list<array{name:string, max:float, mean:float, pct:float, spread:float, divergent:bool, weak:bool}>
     */
    public static function criterionStats(array $criteria, array $sheets, int $threshold): array
    {
        $out = [];
        foreach ($criteria as $i => $c) {
            $max = (float) $c['max'];
            $vals = [];
            foreach ($sheets as $s) { $v = $s['scores'][$i] ?? null; if ($v !== null && $v !== '') $vals[] = (float) $v; }
            if (!$vals || $max <= 0) { $out[] = ['name' => (string) $c['name'], 'max' => $max, 'mean' => 0.0, 'pct' => 0.0, 'spread' => 0.0, 'divergent' => false, 'weak' => false]; continue; }
            $mean = array_sum($vals) / count($vals);
            $pct = round($mean / $max * 100, 1);
            $spread = round((max($vals) - min($vals)) / $max * 100, 1);
            $out[] = ['name' => (string) $c['name'], 'max' => $max, 'mean' => round($mean, 2), 'pct' => $pct, 'spread' => $spread,
                      'divergent' => count($vals) > 1 && $spread > max($threshold * 2, 25), 'weak' => $pct < self::CRITERION_FLOOR];
        }
        return $out;
    }

    public static function median(array $xs): float
    {
        sort($xs); $n = count($xs);
        return round($n % 2 ? (float) $xs[intdiv($n, 2)] : ((float) $xs[$n / 2 - 1] + (float) $xs[$n / 2]) / 2, 1);
    }

    /** Whether an agreed percentage passes: the pass mark, and no criterion below the floor. */
    public static function passes(float $agreed, array $state): bool
    {
        return $agreed >= (float) $state['pass_mark'] && empty($state['weak']);
    }

    /**
     * Agree a learner's result. $pct null takes the mean of the submitted
     * scores. A spread over the threshold needs a reconciliation note. Once
     * agreed the result is locked (amend() is the only way to change it).
     * $memberId > 0 is a panellist agreeing from the panel page: they must
     * be eligible for this learner and have submitted their own score.
     */
    public static function agree(int $bookingId, $pct, string $note, string $feedback, string $actor, int $memberId = 0): array
    {
        $b = self::booking($bookingId);
        if (!$b || $b['status'] !== 'booked') return self::fail('missing', 'No such booking.');
        if (self::result($bookingId)) return self::fail('locked', 'This result is already agreed and locked. An admin may amend it, with a reason.');
        if ($memberId > 0) {
            $m = self::member($memberId);
            if (!$m || $m['removed_at'] !== '' || (int) $m['session_id'] !== (int) $b['session_id']) return self::fail('missing', 'You are not on this learner\'s panel.');
            if (!in_array(self::standingFor($memberId, (int) $b['user_id']), ['clear', 'accepted'], true)) return self::fail('excluded', 'You cannot agree a result for a learner you may not score.');
            $own = self::score($memberId, $bookingId);
            if (!$own || $own['status'] !== 'submitted') return self::fail('own', 'Submit your own score first.');
        }
        $st = self::agreementState($bookingId);
        if (!$st['ok']) return self::fail('not_ready', 'The result cannot be agreed yet: ' . implode(' ', $st['blockers']));
        $note = trim($note);
        if ($st['needs_note'] && mb_strlen($note) < self::REASON_MIN) {
            return self::fail('note', $st['spread'] > $st['threshold']
                ? 'The panel\'s scores are ' . Grading::num($st['spread']) . ' points apart (more than ' . $st['threshold'] . '). Write a reconciliation note saying how the panel reached its agreed score.'
                : 'The panel split on ' . implode(', ', $st['split']) . '. Write a reconciliation note saying how the panel settled it.');
        }
        if ($pct === null || $pct === '') $agreed = (float) $st['suggested'];
        elseif (!is_numeric($pct) || (float) $pct < 0 || (float) $pct > 100) return self::fail('pct', 'The agreed score is a percentage from 0 to 100.');
        else $agreed = round((float) $pct, 1);
        /* The agreed score comes from the panel's own scores. One outside the range they
           gave needs the reason written down. */
        if (($agreed < (float) $st['low'] - 0.05 || $agreed > (float) $st['high'] + 0.05) && mb_strlen($note) < self::REASON_MIN) {
            return self::fail('outside', 'The panellists scored between ' . Grading::num((float) $st['low']) . '% and ' . Grading::num((float) $st['high']) . '%. To agree ' . Grading::num($agreed) . '%, write a note saying why.');
        }
        $feedback = trim($feedback);
        if ($feedback === '') return self::fail('feedback', 'Write the feedback the learner will read with their result.');
        $passed = self::passes($agreed, $st);
        try {
            self::db()->prepare('INSERT INTO panel_results (booking_id, course_id, user_id, agreed_pct, passed, mean_pct, spread, reconcile_note, feedback, agreed_by, agreed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$bookingId, (int) $b['course_id'], (int) $b['user_id'], $agreed, $passed ? 1 : 0, (float) $st['mean'], (float) $st['spread'],
                           $note !== '' ? mb_substr($note, 0, 4000) : null, mb_substr($feedback, 0, 8000), mb_substr($actor, 0, 191), self::stamp()]);
        } catch (Throwable $e) {
            return self::fail('locked', 'This result is already agreed and locked.');   // a second agreement racing the first: UNIQUE(booking_id)
        }
        self::event((int) $b['course_id'], (int) $b['session_id'], $bookingId, 'agree',
            $b['learner'] . ': ' . Grading::num($agreed) . '% (' . ($passed ? 'pass' : 'not passed') . '), mean ' . Grading::num((float) $st['mean']) . '%, spread ' . Grading::num($st['spread'])
            . ($st['weak'] ? '; below ' . self::CRITERION_FLOOR . '% on ' . implode(', ', $st['weak']) : '') . ($note !== '' ? '; note: ' . $note : ''), $actor);
        return ['ok' => true, 'agreed_pct' => $agreed, 'passed' => $passed, 'weak' => $st['weak']];
    }

    /**
     * Change an agreed result: a Studio admin only (admin/api.php gates it),
     * with a reason; the old and new scores go on the trail. A certificate
     * already issued is not touched — revoking is the register's job.
     */
    public static function amend(int $bookingId, $pct, string $reason, string $feedback, string $actor): array
    {
        $r = self::result($bookingId);
        if (!$r) return self::fail('missing', 'There is no agreed result to amend.');
        if (!self::reasonOk($reason)) return self::fail('reason', 'Write the reason for the change (at least ' . self::REASON_MIN . ' characters).');
        if (!is_numeric($pct) || (float) $pct < 0 || (float) $pct > 100) return self::fail('pct', 'The score is a percentage from 0 to 100.');
        $b = self::booking($bookingId);
        $new = round((float) $pct, 1);
        /* The same rule as agreement: the pass mark and every criterion at its floor. */
        $set = self::settings((int) $b['course_id']);
        $crit = self::criterionStats($set['criteria'], self::submittedScores($bookingId), (int) $set['threshold']);
        $passed = self::passes($new, ['pass_mark' => $set['pass_mark'], 'weak' => array_filter($crit, static fn($c) => $c['weak'])]);
        $feedback = trim($feedback) !== '' ? trim($feedback) : (string) $r['feedback'];
        self::db()->prepare('UPDATE panel_results SET agreed_pct = ?, passed = ?, feedback = ?, amended_by = ?, amended_at = ?, amend_reason = ? WHERE id = ?')
            ->execute([$new, $passed ? 1 : 0, mb_substr($feedback, 0, 8000), mb_substr($actor, 0, 191), self::stamp(), trim($reason), (int) $r['id']]);
        self::event((int) $b['course_id'], (int) $b['session_id'], $bookingId, 'amend',
            $b['learner'] . ': ' . Grading::num((float) $r['agreed_pct']) . '% → ' . Grading::num($new) . '% (' . ($passed ? 'pass' : 'not passed') . '); reason: ' . trim($reason), $actor);
        $cert = null;
        if ($passed && (string) $r['released_at'] !== '') self::restoreAfterPass((int) $b['user_id'], (int) $b['course_id']);
        if ($passed && (string) $r['released_at'] !== '') $cert = (new LmsRepository())->completeIfDone((int) $b['user_id'], (int) $b['course_id'])['cert'];
        return ['ok' => true, 'agreed_pct' => $new, 'passed' => $passed, 'certificate' => $cert];
    }

    /**
     * Release agreed results to their learners: one booking, or every agreed
     * and unreleased result in a session. A passing release then issues the
     * certificate through the one issue path (LmsRepository::completeIfDone).
     */
    public static function release(int $bookingId, int $sessionId, string $actor): array
    {
        $rows = $bookingId > 0
            ? self::all("SELECT r.* FROM panel_results r WHERE r.booking_id = ? AND r.released_at = ''", [$bookingId])
            : self::all("SELECT r.* FROM panel_results r JOIN panel_bookings b ON b.id = r.booking_id WHERE b.session_id = ? AND r.released_at = ''", [$sessionId]);
        if (!$rows) return self::fail('nothing', 'There is no agreed, unreleased result to release.');
        $lms = new LmsRepository(); $certs = 0;
        foreach ($rows as $r) {
            self::db()->prepare("UPDATE panel_results SET released_at = ?, released_by = ? WHERE id = ? AND released_at = ''")->execute([self::stamp(), mb_substr($actor, 0, 191), (int) $r['id']]);
            $b = self::booking((int) $r['booking_id']);
            self::event((int) $r['course_id'], (int) $b['session_id'], (int) $r['booking_id'], 'release', $b['learner'] . ': ' . Grading::num((float) $r['agreed_pct']) . '% ' . ((int) $r['passed'] ? 'pass' : 'not passed'), $actor);
            $s = self::session((int) $b['session_id']);
            self::mailLearner(['name' => $b['learner'], 'email' => $b['learner_email']], 'Your presentation result: ' . ($s['course'] ?? 'Academy'),
                '<p>The panel\'s result for your presentation on <strong>' . htmlspecialchars((string) ($s['course'] ?? ''), ENT_QUOTES, 'UTF-8') . '</strong> is ready, with their feedback.</p>'
                . '<p><a href="' . htmlspecialchars(self::learnerUrl((string) ($s['course_slug'] ?? '')), ENT_QUOTES, 'UTF-8') . '">Read your result</a></p>');
            if ((int) $r['passed']) { self::restoreAfterPass((int) $r['user_id'], (int) $r['course_id']); $done = $lms->completeIfDone((int) $r['user_id'], (int) $r['course_id']); if (!empty($done['cert'])) $certs++; }
        }
        return ['ok' => true, 'released' => count($rows), 'certificates' => $certs];
    }

    /* ══ The certificate gate ═════════════════════════════════════════════ */

    /**
     * Phase 3 hook, asked by LmsRepository::requirementsMet() and
     * ::issueCertificate(): may this learner have the course's certificate as
     * far as the presentation is concerned? Only when an agreed result has been
     * released and passes. (Every course requires it: REQUIRED_ON_EVERY_COURSE.)
     */
    public static function certificateGate(int $userId, int $courseId): bool
    {
        if (!self::enabled($courseId)) return true;
        return self::hasPassed($userId, $courseId);
    }

    /** The reason written on a certificate taken back because the presentation was not done.
     *  Also how a later pass recognises it (restoreAfterPass), so keep it stable. */
    public const NO_PRESENTATION = 'This course requires the panel presentation, and no passing presentation result is on record for this learner.';
    /* v2: the presentation became required on every course (ADR 0047), so every site sweeps again. */
    public const SWEEP_META = 'panel_unpresented_sweep_v2';

    /**
     * Revoke every valid certificate on a course whose presentation is on, held by
     * a learner with no released, passing result. The presentation MUST be done for
     * the certificate; one issued before the presentation was turned on, or by an
     * override, does not stand. $courseId null: every course with it on.
     * Each revocation goes on the certificate's trail (CertRegister::revoke).
     * @return array{ok:bool, revoked:int, serials:list<string>}
     */
    public static function revokeUnpresented(?int $courseId, string $actor): array
    {
        $out = ['ok' => true, 'revoked' => 0, 'serials' => []];
        try {
            self::ensure(); CertRegister::ensure();
            $courses = $courseId !== null ? [$courseId]
                : (self::REQUIRED_ON_EVERY_COURSE
                    ? array_map('intval', array_column(self::all("SELECT DISTINCT course_id FROM certificates WHERE status IS NULL OR status <> 'revoked'"), 'course_id'))
                    : array_map('intval', array_column(self::all('SELECT course_id FROM panel_settings WHERE enabled = 1'), 'course_id')));
            foreach ($courses as $cid) {
                if (!self::enabled($cid)) continue;
                $rows = self::all("SELECT id, user_id, serial FROM certificates WHERE course_id = ? AND (status IS NULL OR status <> 'revoked')", [$cid]); $n = 0;
                foreach ($rows as $c) {
                    if (self::hasPassed((int) $c['user_id'], $cid)) continue;
                    $r = CertRegister::revoke((int) $c['id'], self::NO_PRESENTATION, $actor);
                    if (!empty($r['ok'])) { $n++; $out['revoked']++; $out['serials'][] = (string) $c['serial']; }
                }
                if ($n) self::event($cid, 0, 0, 'sweep', 'certificates without a passing presentation revoked: ' . $n, $actor);
            }
        } catch (Throwable $e) { error_log('[panel] revokeUnpresented: ' . $e->getMessage()); $out['ok'] = false; }
        return $out;
    }

    /** Once per site (per SWEEP_META version): the sweep over every course requiring the presentation. */
    public static function bootSweep(): void
    {
        try {
            if (str_starts_with((string) (Database::metaGet(self::SWEEP_META) ?? ''), 'done')) return;
            Database::metaSet(self::SWEEP_META, 'claimed ' . gmdate('c'));
            $r = self::revokeUnpresented(null, 'system: presentation required');
            Database::metaSet(self::SWEEP_META, ($r['ok'] ? 'done ' : 'failed ') . gmdate('c') . ' · ' . $r['revoked'] . ' revoked');
        } catch (Throwable $e) { error_log('[panel] bootSweep: ' . $e->getMessage()); }
    }

    /** A learner who now passes gets back the certificate taken for want of the presentation
     *  (and only that one: a certificate revoked for any other reason stays with staff). */
    public static function restoreAfterPass(int $userId, int $courseId): void
    {
        try {
            if (!self::hasPassed($userId, $courseId)) return;
            $row = (new LmsRepository())->certificateRow($userId, $courseId);
            if ($row && CertRegister::isRevoked($row) && trim((string) ($row['revoke_reason'] ?? '')) === self::NO_PRESENTATION) {
                CertRegister::reinstate((int) $row['id'], 'The learner has now passed the panel presentation.', 'system: presentation passed');
            }
        } catch (Throwable $e) { error_log('[panel] restoreAfterPass: ' . $e->getMessage()); }
    }

    public static function hasPassed(int $userId, int $courseId): bool
    {
        try {
            return self::one("SELECT 1 x FROM panel_results WHERE user_id = ? AND course_id = ? AND passed = 1 AND released_at <> ''", [$userId, $courseId]) !== null;
        } catch (Throwable $e) { error_log('[panel] hasPassed: ' . $e->getMessage()); return false; }
    }

    /**
     * What the learner sees: the brief and rubric, their open booking (booked,
     * result not yet released) with its session, and released results only.
     */
    public static function learnerView(int $userId, int $courseId): array
    {
        $set = self::settings($courseId);
        $b = self::openBooking($userId, $courseId);
        $released = self::all("SELECT r.*, s.starts_at FROM panel_results r JOIN panel_bookings b ON b.id = r.booking_id JOIN panel_sessions s ON s.id = b.session_id
                                WHERE r.user_id = ? AND r.course_id = ? AND r.released_at <> '' ORDER BY r.id DESC", [$userId, $courseId]);
        $result = $b ? self::result((int) $b['id']) : null;
        return [
            'settings' => $set,
            'booking' => $b,
            'session' => $b ? self::session((int) $b['session_id']) : null,
            'awaiting' => $result !== null && (string) $result['released_at'] === '',
            'results' => $released,
            'passed' => self::hasPassed($userId, $courseId),
            'coursework' => (new LmsRepository())->courseworkMet($userId, $courseId),
        ];
    }

    /** A learner's panel record on a course, for the person drawer (lib/AcademyPeople.php). Null when the presentation is off and they never presented. */
    public static function summaryFor(int $userId, int $courseId): ?array
    {
        try {
            $on = self::enabled($courseId);
            $b = self::one("SELECT b.*, s.starts_at FROM panel_bookings b JOIN panel_sessions s ON s.id = b.session_id WHERE b.course_id = ? AND b.user_id = ? AND b.status = 'booked' ORDER BY b.id DESC LIMIT 1", [$courseId, $userId]);
            if (!$on && !$b) return null;
            $r = $b ? self::result((int) $b['id']) : null;
            $state = !$b ? 'not_booked' : (!$r ? 'booked' : ((string) $r['released_at'] === '' ? 'agreed' : ((int) $r['passed'] ? 'passed' : 'not_passed')));
            return ['enabled' => $on, 'state' => $state, 'session_at' => $b['starts_at'] ?? null,
                    'agreed_pct' => $r ? (float) $r['agreed_pct'] : null, 'passed' => $r ? (bool) $r['passed'] : null,
                    'released_at' => $r && (string) $r['released_at'] !== '' ? (string) $r['released_at'] : null,
                    'amended' => $r && (string) $r['amended_at'] !== ''];
        } catch (Throwable $e) { error_log('[panel] summaryFor: ' . $e->getMessage()); return null; }
    }

    /** Everything the Studio shows for one course: settings, sessions with panel, bookings, declarations, scores and results. */
    public static function courseDetail(int $courseId): array
    {
        $out = [];
        foreach (self::sessions($courseId) as $s) {
            $sid = (int) $s['id'];
            $panel = self::panel($sid);
            $bks = [];
            foreach (self::bookings($sid) as $b) {
                $bid = (int) $b['id'];
                $decl = [];
                foreach ($panel as $m) {
                    $d = self::declaration((int) $m['id'], (int) $b['user_id']);
                    $decl[] = ['member_id' => $m['id'], 'name' => $m['name'], 'standing' => self::standingFor((int) $m['id'], (int) $b['user_id']),
                               'decl_id' => $d ? (int) $d['id'] : 0, 'detail' => $d['detail'] ?? null, 'decision_reason' => $d['decision_reason'] ?? null, 'decided_by' => $d['decided_by'] ?? ''];
                }
                $bks[] = ['id' => $bid, 'user_id' => (int) $b['user_id'], 'learner' => $b['learner'], 'email' => $b['learner_email'], 'status' => $b['status'],
                          'cancel_reason' => $b['cancel_reason'], 'slides' => (string) $b['slides_store'] !== '' || (string) $b['slides_link'] !== '',
                          'declarations' => $decl, 'scores' => $b['status'] === 'booked' ? self::submittedScores($bid) : [],
                          'state' => $b['status'] === 'booked' ? self::agreementState($bid) : null, 'result' => self::result($bid)];
            }
            $out[] = $s + ['panel' => $panel, 'invited' => self::invited($sid), 'check' => self::panelCheck($sid), 'bookings' => $bks];
        }
        return ['settings' => self::settings($courseId), 'sessions' => $out, 'events' => self::events($courseId, 60)];
    }

    /* ══ Panellists: their panels ══════════════════════════════════════════ */

    /** This person's seat on a session's panel, or null. */
    public static function memberFor(int $sessionId, int $userId): ?array
    {
        if ($userId <= 0) return null;
        self::adoptAccepted();
        return self::one("SELECT * FROM panel_members WHERE session_id = ? AND user_id = ? AND removed_at = ''", [$sessionId, $userId]);
    }

    /** The sessions this person sits on, soonest first, cancelled ones left out. */
    public static function myPanels(int $userId): array
    {
        if ($userId <= 0) return [];
        self::adoptAccepted();
        return self::all("SELECT s.*, co.title AS course, co.slug AS course_slug, m.id AS member_id FROM panel_members m
                            JOIN panel_sessions s ON s.id = m.session_id JOIN courses co ON co.id = s.course_id
                           WHERE m.user_id = ? AND m.removed_at = '' AND s.status = 'scheduled' ORDER BY s.starts_at, s.id", [$userId]);
    }

    /* ══ Outside examiners: through lib/CourseInvites ═════════════════════ */

    /**
     * Invite somebody onto a session's panel as the course's External
     * examiner. One invitation system: CourseInvites::addByEmail with the
     * 'examiner' role. An address that already has an account is seated at
     * once and put on the panel; otherwise the panel seat waits on the
     * invitation (panel_members.invite_id) and is filled when it is accepted.
     * A person who already teaches on the course (lead, instructor,
     * assistant) is not turned into an examiner: add them as an ordinary
     * panellist instead.
     */
    public static function inviteExaminer(int $sessionId, string $email, string $actor): array
    {
        $s = self::session($sessionId);
        if (!$s) return self::fail('missing', 'No such session.');
        if ($s['status'] === 'cancelled') return self::fail('cancelled', 'This session was cancelled.');
        $cid = (int) $s['course_id'];
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return self::fail('email', 'Give a valid email address.');
        $u = (new LmsRepository())->findUserByEmail($email);
        if ($u) {
            $role = CourseTeam::roleOf($cid, (int) $u['id']);
            if ($role !== null && $role !== 'examiner') return self::fail('teaches', $email . ' already teaches on this course (' . CourseTeam::label($role) . '), so cannot be its external examiner. Add them as a panellist if you need them; another panellist must then be independent.');
        }
        if (!CourseTeam::hasLead($cid)) return self::fail('needs_lead', 'This course has no lead instructor yet. Give it a lead first (Teaching team), then invite the examiner.');
        $r = CourseInvites::addByEmail($cid, $email, 'examiner', CourseTeam::STUDIO);
        if (empty($r['ok'])) return self::fail((string) ($r['code'] ?? 'invite'), (string) ($r['error'] ?? 'The invitation could not be made.'));
        if (!empty($r['added'])) {
            $add = self::addPanellist($sessionId, (int) $r['user_id'], $actor);
            if (empty($add['ok']) && ($add['code'] ?? '') !== 'dup') return $add;
            self::event($cid, $sessionId, 0, 'examiner_seat', $email . ' seated as external examiner and put on the panel', $actor);
            return ['ok' => true, 'added' => true, 'message' => $email . ' has an account: seated as External examiner and added to the panel.'];
        }
        $inviteId = (int) $r['invite_id'];
        if (!self::one("SELECT 1 x FROM panel_members WHERE session_id = ? AND invite_id = ? AND removed_at = ''", [$sessionId, $inviteId])) {
            self::db()->prepare('INSERT INTO panel_members (session_id, user_id, invite_id, added_by, added_at) VALUES (?,0,?,?,?)')->execute([$sessionId, $inviteId, mb_substr($actor, 0, 191), self::stamp()]);
        }
        self::event($cid, $sessionId, 0, 'examiner_invite', $email . ' invited as external examiner (invitation #' . $inviteId . ')' . (!empty($r['sent']) ? '' : ' · email not delivered'), $actor);
        return ['ok' => true, 'invited' => true, 'sent' => !empty($r['sent']), 'message' => (string) ($r['message'] ?? 'Invitation sent.') . ' They join this panel when they accept.'];
    }

    /* ══ Small helpers ════════════════════════════════════════════════════ */

    public static function learnerUrl(string $courseSlug): string
    {
        return academy_url('presentation.php?course=' . rawurlencode($courseSlug));
    }

    private static function mailLearner(array $u, string $subject, string $html): void
    {
        if (!class_exists('Mailer') || (string) ($u['email'] ?? '') === '') return;
        try {
            $first = htmlspecialchars(explode(' ', trim((string) ($u['name'] ?? '')))[0] ?: 'there', ENT_QUOTES, 'UTF-8');
            Mailer::send((string) $u['email'], $subject, '<p>Hello ' . $first . ',</p>' . $html);
        } catch (Throwable $e) { error_log('[panel] mail: ' . $e->getMessage()); }
    }
}
