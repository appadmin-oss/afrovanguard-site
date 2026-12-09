<?php
/**
 * lib/Mentorship.php — the Afrovanguard mentor network.
 *
 * Real pairing on the portable DB layer: members opt in as mentors (a profile
 * with focus areas + capacity); anyone signed in can browse them and request
 * mentorship; the mentor accepts/declines; either party can end it; mentors
 * schedule sessions on an active pairing. Requests and acceptances email the
 * other party (Mailer) and emit events (→ webhooks / the bot / integrations).
 *
 * Driver-aware DDL (SQLite output byte-identical; MySQL/Postgres translated),
 * like the rest of the app.
 */
declare(strict_types=1);

final class Mentorship
{
    const STATUSES = ['pending', 'active', 'declined', 'ended'];

    public static function ensure(): void
    {
        static $done = false;
        if ($done) return;
        $db = Database::pdo();
        $ddl = "CREATE TABLE IF NOT EXISTS mentor_profiles (
            user_id INTEGER PRIMARY KEY,
            headline VARCHAR(160) NOT NULL DEFAULT '',
            bio TEXT NOT NULL DEFAULT '',
            focus VARCHAR(255) NOT NULL DEFAULT '',
            capacity INTEGER NOT NULL DEFAULT 3,
            accepting INTEGER NOT NULL DEFAULT 1,
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE TABLE IF NOT EXISTS mentorships (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            mentor_id INTEGER NOT NULL,
            mentee_id INTEGER NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            message TEXT NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_mentorships_mentor ON mentorships(mentor_id, status);
        CREATE INDEX IF NOT EXISTS idx_mentorships_mentee ON mentorships(mentee_id, status);
        CREATE TABLE IF NOT EXISTS mentor_sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            mentorship_id INTEGER NOT NULL,
            title VARCHAR(160) NOT NULL DEFAULT '',
            scheduled_at VARCHAR(32) NOT NULL DEFAULT '',
            notes TEXT NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'scheduled',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_msessions ON mentor_sessions(mentorship_id, scheduled_at);
        CREATE TABLE IF NOT EXISTS mentor_cohorts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name VARCHAR(160) NOT NULL DEFAULT '',
            segment VARCHAR(12) NOT NULL DEFAULT 'org',
            programme VARCHAR(160) NOT NULL DEFAULT '',
            starts VARCHAR(20) NOT NULL DEFAULT '',
            ends VARCHAR(20) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'open',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        );";
        $drv = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        Database::execSchema($db, $ddl);

        // Idempotent column additions (segment keeps ORG and EXTERNAL pools apart;
        // approval gates org mentors; cohort_id/programme make structure admin-defined).
        self::addCol('mentor_profiles', 'segment', "VARCHAR(12) NOT NULL DEFAULT 'org'");
        self::addCol('mentor_profiles', 'approval', "VARCHAR(12) NOT NULL DEFAULT 'approved'");
        self::addCol('mentor_profiles', 'source', "VARCHAR(12) NOT NULL DEFAULT 'applied'");
        self::addCol('mentor_profiles', 'admin_note', "TEXT NOT NULL DEFAULT ''");
        self::addCol('mentorships', 'segment', "VARCHAR(12) NOT NULL DEFAULT 'org'");
        self::addCol('mentorships', 'cohort_id', 'INTEGER NOT NULL DEFAULT 0');
        self::addCol('mentorships', 'programme', "VARCHAR(160) NOT NULL DEFAULT ''");
        self::addCol('mentorships', 'origin', "VARCHAR(12) NOT NULL DEFAULT 'request'"); // request|admin
        // Session tracking: Google Meet link, attendance (drives consistency),
        // an optional transcript link, and duration.
        self::addCol('mentor_sessions', 'meet_url', "VARCHAR(400) NOT NULL DEFAULT ''");
        self::addCol('mentor_sessions', 'attendance', "VARCHAR(16) NOT NULL DEFAULT 'scheduled'"); // scheduled|attended|missed|cancelled
        self::addCol('mentor_sessions', 'attended_at', "VARCHAR(32) NOT NULL DEFAULT ''");
        self::addCol('mentor_sessions', 'transcript_url', "VARCHAR(500) NOT NULL DEFAULT ''");
        self::addCol('mentor_sessions', 'duration_min', 'INTEGER NOT NULL DEFAULT 0');
        // Standardisation: a shared goals statement per pairing, a standard
        // session type, and a recorded outcome / action items per session.
        self::addCol('mentorships', 'goals', "TEXT NOT NULL DEFAULT ''");
        self::addCol('mentor_sessions', 'session_type', "VARCHAR(24) NOT NULL DEFAULT 'checkin'");
        self::addCol('mentor_sessions', 'outcome', "TEXT NOT NULL DEFAULT ''");
        // Google Workspace sync: the Calendar event id we created for this session.
        self::addCol('mentor_sessions', 'google_event_id', "VARCHAR(128) NOT NULL DEFAULT ''");
        // Auto-logged meeting times (real, server-stamped) for full transparency:
        // when the Meet link was first triggered from the portal, and when it ended.
        self::addCol('mentor_sessions', 'started_at', "VARCHAR(32) NOT NULL DEFAULT ''");
        self::addCol('mentor_sessions', 'ended_at', "VARCHAR(32) NOT NULL DEFAULT ''");
        self::addCol('mentor_sessions', 'started_by', 'INTEGER NOT NULL DEFAULT 0');
        /* What Google captures in the session's Meet (Meetings' meet_capture), or why not. */
        self::addCol('mentor_sessions', 'meet_capture', "VARCHAR(12) NOT NULL DEFAULT ''");
        self::addCol('mentor_sessions', 'capture_note', "VARCHAR(500) NOT NULL DEFAULT ''");
        self::addCol('mentor_sessions', 'last_ping', "VARCHAR(32) NOT NULL DEFAULT ''");
        // Where the logged hours came from — '' none yet, 'heartbeat' portal
        // presence (provisional), 'meet'/'reports' confirmed by Google (final).
        self::addCol('mentor_sessions', 'hours_source', "VARCHAR(12) NOT NULL DEFAULT ''");
        self::addCol('mentor_sessions', 'reconciled_at', "VARCHAR(32) NOT NULL DEFAULT ''");
        self::addCol('mentor_sessions', 'reconcile_tries', 'INTEGER NOT NULL DEFAULT 0');
        // The AI notetaker, mirroring the columns workspace meetings carry.
        self::addCol('mentor_sessions', 'bot_state', "VARCHAR(16) NOT NULL DEFAULT ''");
        self::addCol('mentor_sessions', 'bot_provider', "VARCHAR(16) NOT NULL DEFAULT ''");
        self::addCol('mentor_sessions', 'bot_ref', "VARCHAR(128) NOT NULL DEFAULT ''");
        self::ensureMinutes();
        $done = true;
    }

    /** The standard Afrovanguard mentorship session types (structured cadence). */
    const SESSION_TYPES = [
        'kickoff' => 'Kick-off & goal-setting',
        'checkin' => 'Progress check-in',
        'skills'  => 'Skills & coaching',
        'review'  => 'Goal review',
        'wrapup'  => 'Wrap-up & next steps',
    ];
    public static function sessionTypes(): array { return self::SESSION_TYPES; }
    private static function typeKey(string $t): string { return isset(self::SESSION_TYPES[$t]) ? $t : 'checkin'; }
    public static function typeLabel(string $t): string { return self::SESSION_TYPES[$t] ?? self::SESSION_TYPES['checkin']; }

    /** Mentor + mentee email addresses for a mentorship (for calendar invites). */
    private static function pairEmails(int $mentorshipId): array
    {
        try {
            $s = Database::pdo()->prepare(
                'SELECT mu.email AS a, eu.email AS b FROM mentorships m
                 JOIN lms_users mu ON mu.id = m.mentor_id JOIN lms_users eu ON eu.id = m.mentee_id WHERE m.id = ?'
            );
            $s->execute([$mentorshipId]);
            $r = $s->fetch(PDO::FETCH_ASSOC) ?: [];
            return array_values(array_filter([$r['a'] ?? '', $r['b'] ?? '']));
        } catch (Throwable $e) { return []; }
    }

    /** The mentor who owns a session (via its mentorship), or 0. */
    private static function sessionMentor(int $sessionId): int
    {
        try {
            $s = Database::pdo()->prepare('SELECT m.mentor_id FROM mentor_sessions s JOIN mentorships m ON m.id = s.mentorship_id WHERE s.id = ?');
            $s->execute([$sessionId]);
            return (int) ($s->fetchColumn() ?: 0);
        } catch (Throwable $e) { return 0; }
    }

    /** The session's mentorship parties + row, if $uid is one of them; else null. */
    private static function participantSession(int $uid, int $sessionId): ?array
    {
        try {
            $st = Database::pdo()->prepare(
                'SELECT s.*, m.mentor_id, m.mentee_id, mu.name AS mentor_name, eu.name AS mentee_name
                 FROM mentor_sessions s
                 JOIN mentorships m ON m.id = s.mentorship_id
                 JOIN lms_users mu ON mu.id = m.mentor_id
                 JOIN lms_users eu ON eu.id = m.mentee_id
                 WHERE s.id = ?'
            );
            $st->execute([$sessionId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) return null;
            if ((int) $r['mentor_id'] !== $uid && (int) $r['mentee_id'] !== $uid) return null;
            return $r;
        } catch (Throwable $e) { return null; }
    }

    /**
     * Trigger the Meet link from the portal. On the FIRST trigger this stamps the
     * real start time (server clock, UTC), records who started it, and marks the
     * session attended — so logged hours reflect the actual meeting, not an
     * estimate. Idempotent: later joins just refresh the live heartbeat.
     * Returns ['ok','url','started_at','ended_at'] or ['ok'=>false].
     */
    public static function startMeeting(int $uid, int $sessionId): array
    {
        self::ensure();
        $r = self::participantSession($uid, $sessionId);
        if (!$r) return ['ok' => false, 'error' => 'Not your session.'];
        $url = (string) ($r['meet_url'] ?? '');
        $db = Database::pdo();
        // No link yet? Generate a stable, unguessable room both parties share, so
        // a meeting always works even when Google Meet/Calendar isn't configured.
        if ($url === '') {
            $url = self::autoRoomUrl($sessionId);
            $db->prepare('UPDATE mentor_sessions SET meet_url = ? WHERE id = ?')->execute([$url, $sessionId]);
            $r['meet_url'] = $url;
        }
        $now = gmdate('Y-m-d H:i:s');
        if ((string) ($r['ended_at'] ?? '') !== '') {
            return ['ok' => true, 'url' => $url, 'started_at' => (string) $r['started_at'], 'ended_at' => (string) $r['ended_at'], 'note' => 'This meeting has already been logged.'];
        }
        if ((string) ($r['started_at'] ?? '') === '') {
            $db->prepare("UPDATE mentor_sessions SET started_at = ?, started_by = ?, last_ping = ?, attendance = 'attended', attended_at = ? WHERE id = ?")
               ->execute([$now, $uid, $now, $now, $sessionId]);
            $r['started_at'] = $now;
        } else {
            $db->prepare('UPDATE mentor_sessions SET last_ping = ? WHERE id = ?')->execute([$now, $sessionId]);
        }
        return ['ok' => true, 'url' => $url, 'started_at' => (string) $r['started_at'], 'ended_at' => ''];
    }

    /** Keep a started meeting "live" (called periodically while the portal card is open). */
    public static function pingMeeting(int $uid, int $sessionId): array
    {
        self::ensure();
        $r = self::participantSession($uid, $sessionId);
        if (!$r || (string) ($r['started_at'] ?? '') === '' || (string) ($r['ended_at'] ?? '') !== '') return ['ok' => false];
        Database::pdo()->prepare('UPDATE mentor_sessions SET last_ping = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $sessionId]);
        return ['ok' => true];
    }

    /**
     * End the meeting and log the real duration (ended - started, clamped 1..600
     * min). Either participant may end it. Returns ['ok','duration_min','started_at','ended_at'].
     */
    public static function endMeeting(int $uid, int $sessionId, ?string $endAt = null): array
    {
        self::ensure();
        $r = self::participantSession($uid, $sessionId);
        if (!$r) return ['ok' => false, 'error' => 'Not your session.'];
        $started = (string) ($r['started_at'] ?? '');
        if ($started === '') return ['ok' => false, 'error' => 'This meeting hasn’t started yet.'];
        if ((string) ($r['ended_at'] ?? '') !== '') {
            return ['ok' => true, 'already' => true, 'duration_min' => (int) $r['duration_min'], 'started_at' => $started, 'ended_at' => (string) $r['ended_at']];
        }
        $end = $endAt ?: gmdate('Y-m-d H:i:s');
        $secs = max(0, (strtotime($end . ' UTC') ?: time()) - (strtotime($started . ' UTC') ?: time()));
        $dur = self::clampDuration((int) round($secs / 60));
        // Provisional: from portal presence. Google reconciliation may refine it.
        Database::pdo()->prepare("UPDATE mentor_sessions SET ended_at = ?, duration_min = ?, attendance = 'attended', hours_source = CASE WHEN hours_source IN ('meet','reports') THEN hours_source ELSE 'heartbeat' END WHERE id = ?")
            ->execute([$end, $dur, $sessionId]);
        return ['ok' => true, 'duration_min' => $dur, 'started_at' => $started, 'ended_at' => $end];
    }

    /**
     * How long (seconds) a live meeting may go without a heartbeat before the
     * server auto-closes it at the last heartbeat. Participants never press
     * "end" — the portal beats every 60s while the tab is open and fires one
     * last beat on leave, so this window just needs to outlast a missed beat.
     */
    private const MEET_STALE_SECS = 300;

    /**
     * Transparent meeting log for a session (visible to both parties): real start
     * / end times, who started it, live state, and the logged duration. Also
     * auto-closes a meeting left "live" with no heartbeat (stamps the end at the
     * last heartbeat) so hours are captured automatically, without anyone having
     * to press "end".
     */
    public static function meetingState(int $uid, int $sessionId): array
    {
        self::ensure();
        $r = self::participantSession($uid, $sessionId);
        if (!$r) return ['ok' => false, 'error' => 'Not your session.'];
        $started = (string) ($r['started_at'] ?? '');
        $ended   = (string) ($r['ended_at'] ?? '');
        $ping    = (string) ($r['last_ping'] ?? '');
        // Auto-close a stale live meeting at its last heartbeat.
        if ($started !== '' && $ended === '' && $ping !== '') {
            $age = time() - (strtotime($ping . ' UTC') ?: time());
            if ($age > self::MEET_STALE_SECS) { self::endMeeting($uid, $sessionId, $ping); $r = self::participantSession($uid, $sessionId); $ended = (string) $r['ended_at']; }
        }
        $live = $started !== '' && $ended === '';
        return [
            'ok'          => true,
            'session_id'  => $sessionId,
            'started_at'  => $started,
            'ended_at'    => $ended,
            'live'        => $live,
            'duration_min'=> (int) $r['duration_min'],
            'source'      => (string) ($r['hours_source'] ?? ''),
            'started_by'  => (int) ($r['started_by'] ?? 0),
            'starter'     => ((int) ($r['started_by'] ?? 0) === (int) $r['mentor_id']) ? (string) $r['mentor_name'] : (((int) ($r['started_by'] ?? 0) === (int) $r['mentee_id']) ? (string) $r['mentee_name'] : ''),
            'mentor'      => (string) $r['mentor_name'],
            'mentee'      => (string) $r['mentee_name'],
        ];
    }

    /**
     * Sweep any of this user's live meetings whose heartbeat has gone stale and
     * close them at the last heartbeat — so logged hours are always finalized
     * automatically before we read/report them. Cheap; safe to call on reads.
     * Returns the number of meetings it closed.
     */
    public static function finalizeStale(int $uid): int
    {
        self::ensure();
        try {
            $cut = gmdate('Y-m-d H:i:s', time() - self::MEET_STALE_SECS);
            $st = Database::pdo()->prepare(
                "SELECT s.id FROM mentor_sessions s
                 JOIN mentorships m ON m.id = s.mentorship_id
                 WHERE (m.mentor_id = ? OR m.mentee_id = ?)
                   AND s.started_at <> '' AND s.ended_at = ''
                   AND s.last_ping <> '' AND s.last_ping < ?"
            );
            $st->execute([$uid, $uid, $cut]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
            foreach ($ids as $sid) {
                $r = self::participantSession($uid, (int) $sid);
                if ($r) self::endMeeting($uid, (int) $sid, (string) ($r['last_ping'] ?? ''));
            }
            return count($ids);
        } catch (Throwable $e) { error_log('[mentorship] finalizeStale: ' . $e->getMessage()); return 0; }
    }

    /* ── Authoritative reconciliation against Google Meet ──────────────
     * The heartbeat gives an instant, provisional log. Google is the source of
     * truth for how long the call actually ran, so we reconcile each ended (or
     * clearly-past) session against the Meet REST API / Admin Reports audit log
     * and overwrite the logged minutes with Google's number. Bounded + cached so
     * portal reads stay fast and we don't hammer the API. */

    /** Pull the join code out of a Meet URL (meet.google.com/abc-defg-hij). */
    private static function meetCode(string $url): string
    {
        if ($url === '') return '';
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: $url);
        if (preg_match('~([a-z]{3,4}-[a-z]{3,4}-[a-z]{3,4})~i', $path, $m)) return strtolower($m[1]);
        $seg = trim($path, '/');
        return preg_match('~^[a-z]{3,}$~i', $seg) ? strtolower($seg) : '';
    }

    /** How many reconcile attempts before we stop trying a session (Reports lags). */
    private const RECONCILE_MAX_TRIES = 8;
    /** Don't re-hit Google for the same session more often than this. */
    private const RECONCILE_COOLDOWN = 90;

    /**
     * Reconcile one session's logged hours with Google's record. Overwrites the
     * duration (and start/end when Meet gives them) and marks the source 'meet'
     * or 'reports' once confirmed. Records every attempt (for cooldown/cap).
     * Returns the source string on success, '' otherwise.
     */
    public static function reconcile(int $sessionId): string
    {
        self::ensure();
        if (!class_exists('GoogleWorkspace') || !GoogleWorkspace::meetEnabled()) return '';
        try {
            $db = Database::pdo();
            $st = $db->prepare(
                'SELECT s.*, mu.email AS mentor_email
                 FROM mentor_sessions s
                 JOIN mentorships m ON m.id = s.mentorship_id
                 JOIN lms_users mu ON mu.id = m.mentor_id
                 WHERE s.id = ?'
            );
            $st->execute([$sessionId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) return '';
            if (in_array((string) ($r['hours_source'] ?? ''), ['meet', 'reports'], true)) return (string) $r['hours_source'];
            $code = self::meetCode((string) ($r['meet_url'] ?? ''));
            $anchor = strtotime(((string) ($r['started_at'] ?? '') ?: (string) ($r['scheduled_at'] ?? '')) . ' UTC') ?: 0;
            $mentorEmail = (string) ($r['mentor_email'] ?? '');
            $hit = $code !== '' ? GoogleWorkspace::authoritativeMeetMinutes($code, $mentorEmail, $anchor) : null;
            $now = self::now();
            if ($hit && (int) $hit['minutes'] > 0) {
                $dur = self::clampDuration((int) $hit['minutes']);
                $startCol = !empty($hit['start']) ? gmdate('Y-m-d H:i:s', (int) $hit['start']) : (string) ($r['started_at'] ?? '');
                $endCol   = !empty($hit['end'])   ? gmdate('Y-m-d H:i:s', (int) $hit['end'])   : ((string) ($r['ended_at'] ?? '') ?: $now);
                $db->prepare("UPDATE mentor_sessions SET duration_min = ?, attendance = 'attended', started_at = CASE WHEN started_at = '' THEN ? ELSE started_at END, ended_at = ?, hours_source = ?, reconciled_at = ?, reconcile_tries = reconcile_tries + 1 WHERE id = ?")
                   ->execute([$dur, $startCol, $endCol, (string) $hit['source'], $now, $sessionId]);
                return (string) $hit['source'];
            }
            $db->prepare('UPDATE mentor_sessions SET reconciled_at = ?, reconcile_tries = reconcile_tries + 1 WHERE id = ?')->execute([$now, $sessionId]);
            return '';
        } catch (Throwable $e) { error_log('[mentorship] reconcile: ' . $e->getMessage()); return ''; }
    }

    /**
     * Sweep a user's not-yet-confirmed past sessions and reconcile a few against
     * Google. Bounded ($max) and cooldown-gated so portal reads stay fast; a no-op
     * when Meet isn't configured. Returns the number confirmed this pass.
     */
    public static function reconcilePending(int $uid, int $max = 4): int
    {
        self::ensure();
        if (!class_exists('GoogleWorkspace') || !GoogleWorkspace::meetEnabled()) return 0;
        try {
            $cool = gmdate('Y-m-d H:i:s', time() - self::RECONCILE_COOLDOWN);
            $now  = gmdate('Y-m-d H:i:s');
            $st = Database::pdo()->prepare(
                "SELECT s.id FROM mentor_sessions s
                 JOIN mentorships m ON m.id = s.mentorship_id
                 WHERE (m.mentor_id = ? OR m.mentee_id = ?)
                   AND s.meet_url <> '' AND s.attendance <> 'cancelled'
                   AND s.hours_source NOT IN ('meet','reports')
                   AND s.reconcile_tries < ?
                   AND (s.reconciled_at = '' OR s.reconciled_at < ?)
                   AND (s.ended_at <> '' OR (s.scheduled_at <> '' AND s.scheduled_at < ?))
                 ORDER BY s.scheduled_at DESC LIMIT ?"
            );
            $st->execute([$uid, $uid, self::RECONCILE_MAX_TRIES, $cool, $now, max(1, min(10, $max))]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $n = 0;
            foreach ($ids as $sid) { if (self::reconcile((int) $sid) !== '') $n++; }
            return $n;
        } catch (Throwable $e) { error_log('[mentorship] reconcilePending: ' . $e->getMessage()); return 0; }
    }

    /**
     * File a mentorship session's commitments as tracked commitments (G-1).
     *
     * Swallowed like the meetings equivalent: the minutes are already saved, and a
     * commitments failure must not cost a mentor pair their record of the session.
     */
    private static function fileSessionCommitments(int $sessionId, array $commitments): void
    {
        if (!$commitments || !class_exists('Commitments')) return;
        try { Commitments::fileMany(Commitments::SRC_SESSION, $sessionId, $commitments); }
        catch (Throwable $e) { error_log('[mentorship] file commitments: ' . $e->getMessage()); }
    }

    /** Idempotent ADD COLUMN (skips if the column already exists). */
    private static function addCol(string $table, string $col, string $type): void
    {
        try {
            if (!Database::columnExists($table, $col)) {
                Database::pdo()->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $col . ' ' . $type);
            }
        } catch (Throwable $e) { /* already exists / driver quirk — safe to ignore */ }
    }

    /** Which pool a user belongs to — ORG (afrovanguard.org.ng) vs EXTERNAL.
     *  The two are never mixed in listings or matching. */
    public static function segmentOf(int $uid): string
    {
        try {
            $s = Database::pdo()->prepare('SELECT email FROM lms_users WHERE id = ?'); $s->execute([$uid]);
            $email = (string) $s->fetchColumn();
            return ($email !== '' && class_exists('LmsAuth') && LmsAuth::isOrgEmail($email)) ? 'org' : 'external';
        } catch (Throwable $e) { return 'external'; }
    }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }

    /* ── mentor profiles ─────────────────────────────────────────── */

    public static function isMentor(int $uid): bool
    {
        self::ensure();
        $s = Database::pdo()->prepare('SELECT 1 FROM mentor_profiles WHERE user_id = ?'); $s->execute([$uid]);
        return (bool) $s->fetchColumn();
    }

    public static function profile(int $uid): ?array
    {
        self::ensure();
        $s = Database::pdo()->prepare('SELECT * FROM mentor_profiles WHERE user_id = ?'); $s->execute([$uid]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** Opt in / update a mentor profile (members only — enforced by the API). */
    public static function becomeMentor(int $uid, array $in): array
    {
        self::ensure();
        $headline = mb_substr(trim((string) ($in['headline'] ?? '')), 0, 160);
        if ($headline === '') return ['ok' => false, 'error' => 'Add a short headline (what you mentor on).'];
        $bio      = mb_substr(trim((string) ($in['bio'] ?? '')), 0, 4000);
        $focus    = mb_substr(trim((string) ($in['focus'] ?? '')), 0, 255);
        $capacity = max(1, min(50, (int) ($in['capacity'] ?? 3)));
        $accepting = !empty($in['accepting']) ? 1 : 0;
        $db = Database::pdo();
        $now = self::now();
        if (self::isMentor($uid)) {
            $db->prepare('UPDATE mentor_profiles SET headline=?, bio=?, focus=?, capacity=?, accepting=?, updated_at=? WHERE user_id=?')
               ->execute([$headline, $bio, $focus, $capacity, $accepting, $now, $uid]);
        } else {
            // ORG members are vetted (admin approval); EXTERNAL users self-serve.
            $segment  = self::segmentOf($uid);
            $approval = $segment === 'org' ? 'pending' : 'approved';
            $db->prepare('INSERT INTO mentor_profiles (user_id, headline, bio, focus, capacity, accepting, segment, approval, source, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
               ->execute([$uid, $headline, $bio, $focus, $capacity, $accepting, $segment, $approval, 'applied', $now, $now]);
            if (class_exists('Events')) { try { Events::emit('mentor.joined', ['user_id' => $uid, 'headline' => $headline, 'segment' => $segment, 'approval' => $approval]); } catch (Throwable $e) {} }
            /* modules/EMAILS.md: mentor_application_received. Only for an
               application that is actually waiting on somebody — an external
               mentor is approved on the spot and gets mentor_approved below
               instead, so this would tell them to wait for a decision that
               has already been made. */
            if ($approval === 'pending') self::applicationEmail($uid, $now);
            else self::approvedEmail($uid);
        }
        return ['ok' => true, 'profile' => self::profile($uid)];
    }

    /**
     * How many mentees are PAIRED with this mentor — the capacity check.
     *
     * Deliberately not called "active": it counts rows with status='active',
     * which says nothing about whether the pair ever meets. The report's sense of
     * an active mentee — one actually being mentored — is activeMenteeCount().
     */
    private static function pairedMenteeCount(int $mentorId): int
    {
        $s = Database::pdo()->prepare("SELECT COUNT(*) FROM mentorships WHERE mentor_id = ? AND status = 'active'");
        $s->execute([$mentorId]);
        return (int) $s->fetchColumn();
    }

    /** Accepting mentors with capacity left (excludes the viewer). */
    public static function availableMentors(int $viewerId = 0, int $limit = 50): array
    {
        self::ensure();
        // Only APPROVED mentors, and only within the viewer's own pool (org/external
        // are never mixed). Signed-out browsing defaults to the external pool.
        $seg = $viewerId ? self::segmentOf($viewerId) : 'external';
        $st = Database::pdo()->prepare(
            "SELECT p.*, u.name AS name, u.email AS email,
                    (SELECT COUNT(*) FROM mentorships m WHERE m.mentor_id = p.user_id AND m.status='active') AS mentees
             FROM mentor_profiles p JOIN lms_users u ON u.id = p.user_id
             WHERE p.accepting = 1 AND p.approval = 'approved' AND p.segment = ? ORDER BY p.updated_at DESC LIMIT " . max(1, min(100, $limit))
        );
        $st->execute([$seg]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $r) {
            if ((int) $r['user_id'] === $viewerId) continue;
            $r['full'] = (int) $r['mentees'] >= (int) $r['capacity'];
            $out[] = self::shapeMentor($r, $viewerId);
        }
        return $out;
    }

    private static function shapeMentor(array $r, int $viewerId): array
    {
        $rel = $viewerId ? self::relation($viewerId, (int) $r['user_id']) : null;
        return [
            'user_id'  => (int) $r['user_id'],
            'name'     => (string) $r['name'],
            'initial'  => mb_strtoupper(mb_substr((string) $r['name'], 0, 1)),
            'headline' => (string) $r['headline'],
            'bio'      => (string) $r['bio'],
            'focus'    => array_values(array_filter(array_map('trim', explode(',', (string) $r['focus'])))),
            'mentees'  => (int) ($r['mentees'] ?? 0),
            'capacity' => (int) $r['capacity'],
            'full'     => !empty($r['full']),
            'my_status' => $rel['status'] ?? null,   // pending|active|… with this viewer, if any
        ];
    }

    /* ── requests & pairing ──────────────────────────────────────── */

    /** Existing pending/active mentorship between a mentee and mentor, if any. */
    private static function relation(int $menteeId, int $mentorId): ?array
    {
        $s = Database::pdo()->prepare("SELECT * FROM mentorships WHERE mentee_id=? AND mentor_id=? AND status IN ('pending','active') ORDER BY id DESC LIMIT 1");
        $s->execute([$menteeId, $mentorId]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function request(int $menteeId, int $mentorId, string $message): array
    {
        self::ensure();
        if ($menteeId <= 0 || $mentorId <= 0 || $menteeId === $mentorId) return ['ok' => false, 'error' => 'Invalid request.'];
        $p = self::profile($mentorId);
        if (!$p || (int) $p['accepting'] !== 1) return ['ok' => false, 'error' => 'This mentor isn’t accepting requests right now.'];
        if (self::pairedMenteeCount($mentorId) >= (int) $p['capacity']) return ['ok' => false, 'error' => 'This mentor is at capacity. Try another mentor.'];
        if (self::relation($menteeId, $mentorId)) return ['ok' => false, 'error' => 'You already have a request or active mentorship with this mentor.'];
        $db = Database::pdo(); $now = self::now();
        $db->prepare('INSERT INTO mentorships (mentor_id, mentee_id, status, message, created_at, updated_at) VALUES (?,?,?,?,?,?)')
           ->execute([$mentorId, $menteeId, 'pending', mb_substr(trim($message), 0, 2000), $now, $now]);
        $id = (int) $db->lastInsertId();
        self::notify($mentorId, 'New mentorship request', 'A member has requested you as their mentor on Afrovanguard.', '/mentorship/');
        if (class_exists('Events')) { try { Events::emit('mentorship.requested', ['id' => $id, 'mentor_id' => $mentorId, 'mentee_id' => $menteeId]); } catch (Throwable $e) {} }
        return ['ok' => true, 'id' => $id];
    }

    /** Mentor accepts/declines a pending request they own. */
    public static function respond(int $mentorId, int $mentorshipId, bool $accept): array
    {
        self::ensure();
        $db = Database::pdo();
        $s = $db->prepare("SELECT * FROM mentorships WHERE id=? AND mentor_id=? AND status='pending'");
        $s->execute([$mentorshipId, $mentorId]);
        $m = $s->fetch(PDO::FETCH_ASSOC);
        if (!$m) return ['ok' => false, 'error' => 'Request not found.'];
        if ($accept) {
            $p = self::profile($mentorId);
            if ($p && self::pairedMenteeCount($mentorId) >= (int) $p['capacity']) return ['ok' => false, 'error' => 'You’re at capacity — end a mentorship or raise your capacity first.'];
        }
        $status = $accept ? 'active' : 'declined';
        $db->prepare('UPDATE mentorships SET status=?, updated_at=? WHERE id=?')->execute([$status, self::now(), $mentorshipId]);
        self::notify((int) $m['mentee_id'], 'Mentorship ' . ($accept ? 'accepted' : 'declined'),
            $accept ? 'Your mentor accepted — say hello and book your first session.' : 'Your mentorship request wasn’t taken up this time. Browse other mentors anytime.', '/mentorship/');
        if (class_exists('Events')) { try { Events::emit('mentorship.' . ($accept ? 'accepted' : 'declined'), ['id' => $mentorshipId, 'mentor_id' => $mentorId, 'mentee_id' => (int) $m['mentee_id']]); } catch (Throwable $e) {} }
        return ['ok' => true, 'status' => $status];
    }

    /** Either party ends an active mentorship. */
    public static function end(int $uid, int $mentorshipId): array
    {
        self::ensure();
        $db = Database::pdo();
        $s = $db->prepare("SELECT * FROM mentorships WHERE id=? AND (mentor_id=? OR mentee_id=?) AND status='active'");
        $s->execute([$mentorshipId, $uid, $uid]);
        if (!$s->fetch()) return ['ok' => false, 'error' => 'Mentorship not found.'];
        $db->prepare('UPDATE mentorships SET status=?, updated_at=? WHERE id=?')->execute(['ended', self::now(), $mentorshipId]);
        return ['ok' => true];
    }

    /* ── reads ───────────────────────────────────────────────────── */

    private static function pairRows(string $where, array $args): array
    {
        $sql = "SELECT m.*, mu.name AS mentor_name, mu.email AS mentor_email, eu.name AS mentee_name, eu.email AS mentee_email
                FROM mentorships m
                JOIN lms_users mu ON mu.id = m.mentor_id
                JOIN lms_users eu ON eu.id = m.mentee_id
                WHERE $where ORDER BY m.updated_at DESC";
        $st = Database::pdo()->prepare($sql); $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** As a mentee: my mentors (active + pending). */
    public static function myMentors(int $menteeId): array
    {
        self::ensure();
        return array_map(fn($r) => self::shapePair($r, 'mentor'), self::pairRows("m.mentee_id = ? AND m.status IN ('pending','active')", [$menteeId]));
    }

    /** As a mentor: my mentees + incoming requests. */
    public static function myMentees(int $mentorId): array
    {
        self::ensure();
        return array_map(fn($r) => self::shapePair($r, 'mentee'), self::pairRows("m.mentor_id = ? AND m.status IN ('pending','active')", [$mentorId]));
    }

    private static function shapePair(array $r, string $otherIs): array
    {
        $name = $otherIs === 'mentor' ? (string) $r['mentor_name'] : (string) $r['mentee_name'];
        return [
            'id'       => (int) $r['id'],
            'status'   => (string) $r['status'],
            'message'  => (string) $r['message'],
            'name'     => $name,
            'initial'  => mb_strtoupper(mb_substr($name, 0, 1)),
            'since'    => (string) $r['updated_at'],
            'goals'    => (string) ($r['goals'] ?? ''),
            'origin'   => (string) ($r['origin'] ?? ''),
            'circle_id' => (int) ($r['circle_id'] ?? 0),
            'sessions' => self::sessions((int) $r['id']),
            'consistency' => self::consistency((int) $r['id']),
        ];
    }

    /** Either party sets/edits the pairing's shared goals (professional anchor). */
    public static function setGoals(int $uid, int $mentorshipId, string $goals): array
    {
        self::ensure();
        $db = Database::pdo();
        $s = $db->prepare('SELECT id FROM mentorships WHERE id = ? AND (mentor_id = ? OR mentee_id = ?)');
        $s->execute([$mentorshipId, $uid, $uid]);
        if (!$s->fetchColumn()) return ['ok' => false, 'error' => 'Not your mentorship.'];
        $db->prepare('UPDATE mentorships SET goals = ?, updated_at = ? WHERE id = ?')
            ->execute([mb_substr(trim($goals), 0, 1000), self::now(), $mentorshipId]);
        return ['ok' => true];
    }

    /** Mentor records the outcome / action items after a session. */
    public static function recordOutcome(int $mentorId, int $sessionId, string $outcome): array
    {
        self::ensure();
        if (self::sessionMentor($sessionId) !== $mentorId) return ['ok' => false, 'error' => 'Not your session.'];
        Database::pdo()->prepare('UPDATE mentor_sessions SET outcome = ? WHERE id = ?')
            ->execute([mb_substr(trim($outcome), 0, 2000), $sessionId]);
        return ['ok' => true];
    }

    /* ── sessions ────────────────────────────────────────────────── */

    /** Sanitise a Google Meet / video link (https only, bounded). '' clears it. */
    private static function cleanUrl(string $url, int $max = 500): string
    {
        $url = trim($url);
        if ($url === '') return '';
        if (!preg_match('~^https://~i', $url)) return '';
        return mb_substr($url, 0, $max);
    }

    public static function addSession(int $mentorId, int $mentorshipId, string $title, string $when, string $notes, string $meetUrl = '', int $durationMin = 60, string $type = 'checkin'): array
    {
        self::ensure();
        $db = Database::pdo();
        $s = $db->prepare("SELECT id FROM mentorships WHERE id=? AND mentor_id=? AND status='active'");
        $s->execute([$mentorshipId, $mentorId]);
        if (!$s->fetchColumn()) return ['ok' => false, 'error' => 'No active mentorship to schedule on.'];
        $type  = self::typeKey($type);
        $title = mb_substr(trim($title), 0, 160) ?: self::typeLabel($type);
        $whenN = trim($when) !== '' ? gmdate('Y-m-d H:i:s', strtotime($when) ?: time()) : '';
        $dur   = self::clampDuration($durationMin ?: 60);
        $meet = self::cleanUrl($meetUrl, 400);
        $db->prepare('INSERT INTO mentor_sessions (mentorship_id, title, scheduled_at, notes, meet_url, duration_min, session_type, created_at) VALUES (?,?,?,?,?,?,?,?)')
           ->execute([$mentorshipId, $title, $whenN, mb_substr(trim($notes), 0, 2000), $meet, $dur, $type, self::now()]);
        $sid = (int) $db->lastInsertId();
        // FULL Google Workspace sync: create a real Calendar event with a Meet
        // link and invite both parties. Best-effort — if it fails or isn't
        // configured, the session still stands (mentor can add a link manually).
        if ($whenN !== '' && $meet === '' && class_exists('GoogleWorkspace') && GoogleWorkspace::calendarWriteEnabled()) {
            try {
                $emails = self::pairEmails($mentorshipId);
                $ev = GoogleWorkspace::createMeetEvent(
                    'Afrovanguard mentorship · ' . $title,
                    gmdate('c', strtotime($whenN . ' UTC') ?: time()),
                    $dur, $emails,
                    trim($notes) !== '' ? "Agenda: " . $notes : 'Afrovanguard mentorship session.'
                );
                if ($ev && (!empty($ev['meet_url']) || !empty($ev['id']))) {
                    $db->prepare('UPDATE mentor_sessions SET meet_url = ?, google_event_id = ? WHERE id = ?')
                        ->execute([self::cleanUrl((string) $ev['meet_url'], 400), (string) $ev['id'], $sid]);
                    self::captureSession($sid, (string) $ev['meet_url']);
                }
            } catch (Throwable $e) { error_log('[mentorship] calendar sync: ' . $e->getMessage()); }
        }
        if (class_exists('Events')) { try { Events::emit('mentorship.session_scheduled', ['mentorship_id' => $mentorshipId, 'at' => $whenN]); } catch (Throwable $e) {} }
        return ['ok' => true, 'id' => $sid];
    }

    /**
     * Switch on Google's own transcript (and recording and notes, where the
     * edition has them) for a session's Meet, as scheduled meetings do
     * (Meetings::configureCapture). Best-effort: the reason it could not is
     * kept, and the session stands either way.
     */
    private static function captureSession(int $sid, string $meetUrl): void
    {
        if (!class_exists('GoogleWorkspace') || !GoogleWorkspace::meetEnabled()) return;
        $code = GoogleWorkspace::meetCodeFromUrl($meetUrl);
        if ($code === '') return;
        try {
            $r = GoogleWorkspace::configureMeetSpace($code);
            Database::pdo()->prepare('UPDATE mentor_sessions SET meet_capture = ?, capture_note = ? WHERE id = ?')
                ->execute([$r ? (string) $r['mode'] : '', $r ? '' : mb_substr(GoogleWorkspace::explain(), 0, 500), $sid]);
        } catch (Throwable $e) { error_log('[mentorship] capture: ' . $e->getMessage()); }
    }

    /**
     * Change a session still to come — its title, time, length, agenda or
     * type. Its mentor only. The Calendar invite is moved with it (both
     * parties are told by Google), and a session that never had a Meet link
     * is given one now.
     */
    public static function editSession(int $mentorId, int $sessionId, array $in): array
    {
        self::ensure();
        $db = Database::pdo();
        $st = $db->prepare('SELECT s.*, m.id AS pairing FROM mentor_sessions s JOIN mentorships m ON m.id = s.mentorship_id WHERE s.id = ? AND m.mentor_id = ?');
        $st->execute([$sessionId, $mentorId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['ok' => false, 'error' => 'Not your session.'];
        if ((string) $r['attendance'] !== 'scheduled') return ['ok' => false, 'error' => 'This session has been logged; it cannot be moved.'];

        $set = [];
        if (array_key_exists('title', $in) && ($t = mb_substr(trim((string) $in['title']), 0, 160)) !== '' && $t !== (string) $r['title']) $set['title'] = $t;
        if (array_key_exists('type', $in) && ($k = self::typeKey((string) $in['type'])) !== (string) $r['session_type']) $set['session_type'] = $k;
        if (array_key_exists('notes', $in) && ($n = mb_substr(trim((string) $in['notes']), 0, 2000)) !== (string) $r['notes']) $set['notes'] = $n;
        if (array_key_exists('duration_min', $in) && ($d = self::clampDuration((int) $in['duration_min'] ?: 60)) !== (int) $r['duration_min']) $set['duration_min'] = $d;
        if (array_key_exists('when', $in) && trim((string) $in['when']) !== '') {
            $ts = strtotime(trim((string) $in['when']));
            if (!$ts) return ['ok' => false, 'error' => 'Pick a date and time.'];
            if ($ts < time() - 300) return ['ok' => false, 'error' => 'That time has passed. Pick one still to come.'];
            if (($w = gmdate('Y-m-d H:i:s', $ts)) !== (string) $r['scheduled_at']) $set['scheduled_at'] = $w;
        }
        if (!$set) return ['ok' => true, 'changed' => false];
        $db->prepare('UPDATE mentor_sessions SET ' . implode(', ', array_map(static fn($k) => "$k = ?", array_keys($set))) . ' WHERE id = ?')
           ->execute([...array_values($set), $sessionId]);

        $warning = '';
        $when = (string) ($set['scheduled_at'] ?? $r['scheduled_at']);
        $dur = (int) ($set['duration_min'] ?? $r['duration_min']) ?: 60;
        $title = (string) ($set['title'] ?? $r['title']);
        $notes = (string) ($set['notes'] ?? $r['notes']);
        if (class_exists('GoogleWorkspace') && GoogleWorkspace::calendarWriteEnabled() && $when !== '') {
            $start = strtotime($when . ' UTC') ?: time();
            if ((string) $r['google_event_id'] !== '') {
                $tz = (string) (class_exists('Config') ? Config::get('AV_WS_TZ', 'Africa/Lagos') : 'Africa/Lagos');
                $patch = ['summary' => 'Afrovanguard mentorship · ' . $title,
                          'description' => $notes !== '' ? 'Agenda: ' . $notes : 'Afrovanguard mentorship session.',
                          'start' => ['dateTime' => gmdate('c', $start), 'timeZone' => $tz],
                          'end' => ['dateTime' => gmdate('c', $start + $dur * 60), 'timeZone' => $tz]];
                if (!GoogleWorkspace::updateCalendarEvent((string) $r['google_event_id'], $patch)) {
                    $warning = 'Saved here, but Google Calendar was not updated, so tell your mentee. ' . GoogleWorkspace::explain();
                }
            } elseif ((string) $r['meet_url'] === '') {
                try {
                    $ev = GoogleWorkspace::createMeetEvent('Afrovanguard mentorship · ' . $title, gmdate('c', $start), $dur,
                        self::pairEmails((int) $r['mentorship_id']), $notes !== '' ? 'Agenda: ' . $notes : 'Afrovanguard mentorship session.');
                    if ($ev && (!empty($ev['meet_url']) || !empty($ev['id']))) {
                        $db->prepare('UPDATE mentor_sessions SET meet_url = ?, google_event_id = ? WHERE id = ?')
                           ->execute([self::cleanUrl((string) $ev['meet_url'], 400), (string) $ev['id'], $sessionId]);
                        self::captureSession($sessionId, (string) $ev['meet_url']);
                    }
                } catch (Throwable $e) { error_log('[mentorship] edit calendar: ' . $e->getMessage()); }
            }
        }
        /* A session given a Meet before capture was set up gets it now. */
        if ((string) $r['meet_url'] !== '' && (string) ($r['meet_capture'] ?? '') === '') self::captureSession($sessionId, (string) $r['meet_url']);
        if (class_exists('Events')) { try { Events::emit('mentorship.session_changed', ['session_id' => $sessionId, 'at' => $when]); } catch (Throwable $e) {} }
        return ['ok' => true, 'changed' => true, 'warning' => $warning];
    }

    /**
     * From the cron: the transcript Google wrote for a session that has
     * ended, read as the Meet organiser, kept as the session's minutes — so a
     * session on Google Meet needs no notetaker and no pasting. A handful a
     * tick; a transcript not written yet is tried again next time.
     */
    public static function pullGoogleTranscripts(int $limit = 4, ?int $now = null): int
    {
        self::ensure();
        self::ensureMinutes();
        if (!class_exists('GoogleWorkspace') || !GoogleWorkspace::meetEnabled()) return 0;
        $now = $now ?? time();
        $st = Database::pdo()->prepare("SELECT s.id, s.meet_url, s.scheduled_at, s.duration_min FROM mentor_sessions s
             WHERE s.meet_url LIKE '%meet.google.com/%' AND s.attendance <> 'cancelled' AND s.scheduled_at <> ''
               AND s.scheduled_at BETWEEN ? AND ?
               AND NOT EXISTS (SELECT 1 FROM mentor_session_minutes m WHERE m.session_id = s.id)
             ORDER BY s.scheduled_at DESC LIMIT 20");
        $st->execute([gmdate('Y-m-d H:i:s', $now - 3 * 86400), gmdate('Y-m-d H:i:s', $now - 20 * 60)]);
        $got = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($limit-- <= 0) break;
            $start = strtotime((string) $r['scheduled_at'] . ' UTC') ?: 0;
            if ($start + max(15, (int) $r['duration_min']) * 60 + 15 * 60 > $now) continue;   /* not over yet */
            $code = GoogleWorkspace::meetCodeFromUrl((string) $r['meet_url']);
            if ($code === '') continue;
            try {
                $conf = GoogleWorkspace::meetConference($code, GoogleWorkspace::organiser(), $start - 3600);
                if (!$conf) continue;
                $t = GoogleWorkspace::conferenceTranscript($conf['name'], GoogleWorkspace::organiser());
                if (($t['state'] ?? '') === 'ready' && trim((string) $t['text']) !== '' && !empty(self::storeTranscript((int) $r['id'], (string) $t['text'], 'google')['ok'])) $got++;
            } catch (Throwable $e) { error_log('[mentorship] google transcript: ' . $e->getMessage()); }
        }
        return $got;
    }

    /** A stable, unguessable video-room URL for a session — same for both
     *  parties, no Google/API needed. Host is overridable via AV_MEET_ROOM_BASE
     *  (default Jitsi, which needs no account/config). */
    public static function autoRoomUrl(int $sessionId): string
    {
        $secret = function_exists('av_secret') ? (string) av_secret() : (defined('APP_KEY') ? (string) APP_KEY : 'av');
        $room = 'AfrovanguardMentorship-' . substr(hash('sha256', 'mtg|' . $sessionId . '|' . $secret), 0, 20);
        $base = rtrim((string) (getenv('AV_MEET_ROOM_BASE') ?: 'https://meet.jit.si'), '/');
        return $base . '/' . $room . '#config.prejoinPageEnabled=false';
    }

    /** Keep a session length sane: 5 min .. 10 hours. */
    private static function clampDuration(int $min): int { return max(5, min(600, $min)); }
    /** Minutes → hours as a tidy number (e.g. 90 → 1.5, 120 → 2). */
    private static function fmtHours(int $minutes): float { return round($minutes / 60, 1); }

    /** Mentor sets/updates a session's Meet link. */
    public static function setMeetLink(int $mentorId, int $sessionId, string $url): array
    {
        self::ensure();
        if (self::sessionMentor($sessionId) !== $mentorId) return ['ok' => false, 'error' => 'Not your session.'];
        Database::pdo()->prepare('UPDATE mentor_sessions SET meet_url = ? WHERE id = ?')->execute([self::cleanUrl($url, 400), $sessionId]);
        return ['ok' => true];
    }

    /** Mentor marks attendance — this is what drives the consistency score and
     *  the logged hours. When a session is marked "attended" we record its
     *  length (the passed minutes, else the planned duration, else 60) so the
     *  member's mentorship-hours count is real. */
    public static function markAttendance(int $mentorId, int $sessionId, string $status, int $durationMin = 0): array
    {
        self::ensure();
        if (!in_array($status, ['scheduled', 'attended', 'missed', 'cancelled'], true)) return ['ok' => false, 'error' => 'Invalid status.'];
        if (self::sessionMentor($sessionId) !== $mentorId) return ['ok' => false, 'error' => 'Not your session.'];
        $db = Database::pdo();
        if ($status === 'attended') {
            $cur = (int) ($db->query('SELECT duration_min FROM mentor_sessions WHERE id = ' . (int) $sessionId)->fetchColumn() ?: 0);
            $dur = self::clampDuration($durationMin > 0 ? $durationMin : ($cur > 0 ? $cur : 60));
            $db->prepare('UPDATE mentor_sessions SET attendance = ?, status = ?, attended_at = ?, duration_min = ? WHERE id = ?')
                ->execute([$status, $status, self::now(), $dur, $sessionId]);
        } else {
            $db->prepare('UPDATE mentor_sessions SET attendance = ?, status = ?, attended_at = ? WHERE id = ?')
                ->execute([$status, $status, '', $sessionId]);
        }
        // Keep Google Calendar in sync: a cancelled session cancels its event.
        if ($status === 'cancelled' && class_exists('GoogleWorkspace') && GoogleWorkspace::calendarWriteEnabled()) {
            try {
                $eid = (string) ($db->query('SELECT google_event_id FROM mentor_sessions WHERE id = ' . (int) $sessionId)->fetchColumn() ?: '');
                if ($eid !== '') GoogleWorkspace::deleteCalendarEvent($eid);
            } catch (Throwable $e) { /* best-effort */ }
        }
        return ['ok' => true, 'attendance' => $status];
    }

    /* ════════════════════════════════════════════════════════════════
       Session transcripts, AI minutes, and the notetaker
       ────────────────────────────────────────────────────────────────
       A mentorship session was, until now, the only kind of Afrovanguard
       meeting with no record of what was said. It could carry a LINK to a
       transcript, which meant the text lived somewhere else and nothing could
       read it — so the AI minutes that workspace meetings had were simply
       absent from the relationship the whole system exists to support.

       These sessions are also the most sensitive conversations the
       organisation holds. The minutes prompt is deliberately minutes and not
       an assessment, and the schema has no field for judging anyone.
       ════════════════════════════════════════════════════════════════ */

    /** Idempotently provision session-minutes storage. Called from ensure(). */
    private static function ensureMinutes(): void
    {
        static $done = false; if ($done) return; $done = true;
        try {
            Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS mentor_session_minutes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                session_id INTEGER NOT NULL,
                source VARCHAR(16) NOT NULL DEFAULT 'paste',
                raw_text TEXT NOT NULL DEFAULT '',
                summary TEXT NOT NULL DEFAULT '',
                progress TEXT NOT NULL DEFAULT '',
                obstacles TEXT NOT NULL DEFAULT '',
                commitments TEXT NOT NULL DEFAULT '',
                next_focus TEXT NOT NULL DEFAULT '',
                structured INTEGER NOT NULL DEFAULT 0,
                created_at VARCHAR(32) NOT NULL DEFAULT ''
            );
            CREATE INDEX IF NOT EXISTS idx_msm ON mentor_session_minutes(session_id);");
        } catch (Throwable $e) { error_log('[mentorship] ensureMinutes: ' . $e->getMessage()); }
    }

    /**
     * Store a session transcript and turn it into minutes.
     *
     * Either party may do this — a mentee is as entitled to record what was
     * agreed as the mentor is.
     */
    public static function saveSessionTranscript(int $uid, int $sessionId, string $text, string $source = 'paste'): array
    {
        self::ensure();
        self::ensureMinutes();
        if (!self::participantSession($uid, $sessionId)) return ['ok' => false, 'error' => 'Not your session.'];
        $text = trim($text);
        if ($text === '') return ['ok' => false, 'error' => 'Paste the transcript first.'];
        $r = self::storeTranscript($sessionId, $text, $source);
        if (!empty($r['ok'])) $r['minutes'] = self::sessionMinutes($uid, $sessionId);
        return $r;
    }

    /** Keep a session's transcript and turn it into minutes. The caller has checked who may. */
    private static function storeTranscript(int $sessionId, string $text, string $source): array
    {
        try {
            $db = Database::pdo();
            $db->prepare('DELETE FROM mentor_session_minutes WHERE session_id = ?')->execute([$sessionId]);
            $db->prepare('INSERT INTO mentor_session_minutes (session_id, source, raw_text, structured, created_at) VALUES (?,?,?,0,?)')
               ->execute([$sessionId, mb_substr($source, 0, 16), $text, self::now()]);

            $st = self::structureSession($text);
            if (!empty($st['ok'])) {
                $db->prepare('UPDATE mentor_session_minutes SET summary=?, progress=?, obstacles=?, commitments=?, next_focus=?, structured=1 WHERE session_id=?')
                   ->execute([
                       $st['summary'],
                       json_encode($st['progress'], JSON_UNESCAPED_UNICODE),
                       json_encode($st['obstacles'], JSON_UNESCAPED_UNICODE),
                       json_encode($st['commitments'], JSON_UNESCAPED_UNICODE),
                       $st['next_focus'],
                       $sessionId,
                   ]);
                // G-1: a commitment made in a mentorship session is tracked like one
                // made in a meeting. Same rule, same confirm-before-assign gate.
                self::fileSessionCommitments($sessionId, (array) $st['commitments']);
            }
            if (class_exists('Events')) { try { Events::emit('mentorship.session_minutes', ['session_id' => $sessionId]); } catch (Throwable $e) {} }
            return [
                'ok' => true,
                'structured' => !empty($st['ok']),
                'note' => !empty($st['ok']) ? '' : (string) ($st['error'] ?? ''),
            ];
        } catch (Throwable $e) {
            error_log('[mentorship] saveSessionTranscript: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save that transcript.'];
        }
    }

    /**
     * Transcript → structured minutes, using the editable session.minutes prompt.
     * Best-effort: without AI the raw transcript still stands on its own.
     */
    public static function structureSession(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') return ['ok' => false, 'error' => 'Empty transcript.'];

        $sys = class_exists('AvPrompts')
            ? AvPrompts::render('session.minutes', [])
            : 'Summarise this mentorship session as STRICT JSON with summary, progress, obstacles, commitments and next_focus.';
        $chars  = class_exists('AvRules') ? AvRules::int('meetings.transcript_char_limit') : 20000;
        $maxTok = class_exists('AvRules') ? AvRules::int('ai.max_tokens') : 2048;
        // No max(1000, …) floor here. The rule's own min bound is 1000, so the
        // clamp was dead — and while the rule was undefined it was worse than
        // dead: it turned a missing key into a silent 1000-character truncation.
        // A bad value now fails loudly instead, because the alternative is
        // minutes confidently written from an empty transcript.
        if ($chars <= 0) return ['ok' => false, 'error' => 'meetings.transcript_char_limit is misconfigured (' . $chars . ').'];
        $prompt = "Transcript:\n\n" . mb_substr($raw, 0, $chars);

        // Reason: a session's commitments and their owners come out of this, and
        // getting an owner wrong files somebody else's promise against a name.
        $res = class_exists('AvAgent')
            ? AvAgent::complete($sys, $prompt, ['max_tokens' => $maxTok, 'temperature' => 0.1,
                                                'actor' => 'mentorship.structure'])
            : ['ok' => false, 'error' => 'Router unavailable.'];
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => (string) ($res['error'] ?? 'No AI provider is configured.')];
        }

        $j = self::extractJson((string) $res['text']);
        if (!is_array($j)) return ['ok' => false, 'error' => 'Could not parse the AI minutes.'];

        $commits = [];
        foreach ((array) ($j['commitments'] ?? []) as $c) {
            if (!is_array($c)) continue;
            $task = trim((string) ($c['task'] ?? ''));
            if ($task === '') continue;
            $owner = (string) ($c['owner'] ?? '');
            $days  = $c['due_days'] ?? null;
            $commits[] = [
                'task'     => $task,
                'owner'    => in_array($owner, ['mentor', 'mentee'], true) ? $owner : '',
                'due_days' => is_numeric($days) ? max(0, min(400, (int) $days)) : null,
            ];
        }
        return [
            'ok'          => true,
            'summary'     => (string) ($j['summary'] ?? ''),
            'progress'    => array_values(array_filter(array_map('strval', (array) ($j['progress'] ?? '')))),
            'obstacles'   => array_values(array_filter(array_map('strval', (array) ($j['obstacles'] ?? '')))),
            'commitments' => $commits,
            'next_focus'  => (string) ($j['next_focus'] ?? ''),
        ];
    }

    /** The stored minutes for a session, or null. Participants only. */
    public static function sessionMinutes(int $uid, int $sessionId): ?array
    {
        self::ensure();
        self::ensureMinutes();
        if (!self::participantSession($uid, $sessionId)) return null;
        try {
            $st = Database::pdo()->prepare('SELECT * FROM mentor_session_minutes WHERE session_id = ? ORDER BY id DESC LIMIT 1');
            $st->execute([$sessionId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r) return null;
            return [
                'session_id'  => $sessionId,
                'source'      => (string) $r['source'],
                'structured'  => (int) $r['structured'] === 1,
                'summary'     => (string) $r['summary'],
                'progress'    => json_decode((string) ($r['progress'] ?: '[]'), true) ?: [],
                'obstacles'   => json_decode((string) ($r['obstacles'] ?: '[]'), true) ?: [],
                'commitments' => json_decode((string) ($r['commitments'] ?: '[]'), true) ?: [],
                'next_focus'  => (string) $r['next_focus'],
                'raw_text'    => (string) $r['raw_text'],
                'created_at'  => (string) $r['created_at'],
            ];
        } catch (Throwable $e) { error_log('[mentorship] sessionMinutes: ' . $e->getMessage()); return null; }
    }

    /** Tolerant JSON extraction — models wrap strict JSON in fences anyway. */
    private static function extractJson(string $s): ?array
    {
        $s = trim($s);
        $s = preg_replace('/^```(?:json)?|```$/m', '', $s) ?? $s;
        $a = strpos($s, '{');
        $b = strrpos($s, '}');
        if ($a === false || $b === false || $b <= $a) return null;
        $j = json_decode(substr($s, $a, $b - $a + 1), true);
        return is_array($j) ? $j : null;
    }

    /* ── the notetaker in a mentorship session ────────────────────── */

    /**
     * Send the AI notetaker into a session's Meet. Either party may do it, and
     * either may remove it — a mentee who wants a conversation off the record
     * should not have to ask their mentor's permission.
     */
    public static function inviteSessionBot(int $uid, int $sessionId): array
    {
        self::ensure();
        $s = self::participantSession($uid, $sessionId);
        if (!$s) return ['ok' => false, 'error' => 'Not your session.'];
        if (!class_exists('Meetings') || !Meetings::botOnDemandAllowed()) {
            return ['ok' => false, 'error' => 'The AI notetaker is not available for this organisation.'];
        }
        $url = (string) ($s['meet_url'] ?? '');
        if ($url === '') return ['ok' => false, 'error' => 'This session has no Google Meet link for the notetaker to join.'];
        if (in_array((string) ($s['bot_state'] ?? ''), ['requested', 'joining', 'in_call'], true)) {
            return ['ok' => true, 'already' => true];
        }
        return self::requestSessionBot((int) $s['id'], $url, gmdate('c', time() + 10));
    }

    /** Dispatch a bot for a session and record its state. */
    private static function requestSessionBot(int $sessionId, string $meetUrl, string $joinAtIso): array
    {
        // With no notetaker configured this records 'unconfigured' and makes no
        // network call; the session itself carries on regardless.
        $state = 'unconfigured'; $ref = ''; $provider = Meetings::botProvider();
        if ($provider === 'attendee' && class_exists('AttendeeBot') && AttendeeBot::configured()) {
            $res = AttendeeBot::createBot($meetUrl, '', $joinAtIso, [
                'metadata' => ['av_session_id' => (string) $sessionId, 'av_source' => 'mentorship'],
                'dedup'    => 'av-session-' . $sessionId,
            ]);
            if (!empty($res['ok'])) { $state = 'requested'; $ref = (string) $res['bot_id']; }
            elseif (!empty($res['duplicate'])) {
                // A live bot already holds this key. Leave the stored reference to it
                // in place rather than replacing it with an error and an empty ref.
                error_log('[mentorship] attendee: bot already live for session ' . $sessionId . ', leaving it alone');
                return ['ok' => true, 'bot_state' => 'requested'];
            }
            else { $state = 'error'; error_log('[mentorship] attendee: ' . (string) ($res['error'] ?? '')); }
        } elseif ($provider === 'google') {
            $state = 'native';
        }
        try {
            Database::pdo()->prepare('UPDATE mentor_sessions SET bot_state = ?, bot_provider = ?, bot_ref = ? WHERE id = ?')
                ->execute([$state, $provider, $ref, $sessionId]);
        } catch (Throwable $e) { error_log('[mentorship] requestSessionBot: ' . $e->getMessage()); }

        if ($state === 'error' || $state === 'unconfigured') {
            return ['ok' => false, 'error' => 'The notetaker could not join. You can still paste the transcript afterwards.'];
        }
        return ['ok' => true, 'bot_state' => $state];
    }

    /** Take the notetaker out of a session. */
    public static function removeSessionBot(int $uid, int $sessionId): array
    {
        self::ensure();
        $s = self::participantSession($uid, $sessionId);
        if (!$s) return ['ok' => false, 'error' => 'Not your session.'];
        $ref  = (string) ($s['bot_ref'] ?? '');
        $prov = (string) ($s['bot_provider'] ?? '');
        if ($ref !== '') {
            $r = null;
            if ($prov === 'attendee' && class_exists('AttendeeBot')) $r = AttendeeBot::removeBot($ref);
            if ($r !== null && empty($r['ok'])) return ['ok' => false, 'error' => 'Could not remove the notetaker — try again in a moment.'];
        }
        try {
            Database::pdo()->prepare("UPDATE mentor_sessions SET bot_state = 'removed' WHERE id = ?")->execute([$sessionId]);
        } catch (Throwable $e) { error_log('[mentorship] removeSessionBot: ' . $e->getMessage()); }
        return ['ok' => true];
    }

    /**
     * Collect transcripts from session notetakers that have finished — the
     * same polling Meetings::pollBotTranscripts() does for workspace meetings,
     * so a session's minutes arrive without any inbound callback. Only bots in
     * flight from the last day are asked. Returns how many were ingested.
     */
    public static function pollSessionBotTranscripts(int $limit = 20): int
    {
        self::ensure();
        if (!class_exists('Meetings') || !Meetings::botAllowed() || !class_exists('AttendeeBot')) return 0;
        $n = 0;
        try {
            $db = Database::pdo();
            $st = $db->prepare(
                "SELECT id, bot_ref FROM mentor_sessions
                  WHERE bot_ref <> '' AND bot_provider = 'attendee'
                    AND bot_state IN ('requested','joining','in_call')
                    AND scheduled_at >= ?
                  ORDER BY scheduled_at ASC"
            );
            $st->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
            foreach (array_slice($st->fetchAll(PDO::FETCH_ASSOC) ?: [], 0, max(1, $limit)) as $r) {
                $sid = (int) $r['id'];
                $ref = (string) $r['bot_ref'];
                $state = AttendeeBot::botStatus($ref);
                if ($state === '') continue;   // unreachable or unknown: try next tick
                if ($state !== 'done') {
                    $db->prepare('UPDATE mentor_sessions SET bot_state = ? WHERE id = ?')->execute([$state, $sid]);
                    continue;
                }
                $text = AttendeeBot::fetchTranscript($ref);
                if ($text === '') continue;     // ended but still transcribing
                if (!empty(self::ingestSessionBotTranscript($sid, $text)['ok'])) $n++;
            }
        } catch (Throwable $e) { error_log('[mentorship] pollSessionBotTranscripts: ' . $e->getMessage()); }
        return $n;
    }

    /**
     * Store a notetaker's transcript for a session and structure it.
     *
     * The sweep has no signed-in user, so the ownership check that
     * saveSessionTranscript() performs cannot apply. The bot reference is the
     * credential here: it was issued by us for this session.
     */
    private static function ingestSessionBotTranscript(int $sid, string $text): array
    {
        self::ensureMinutes();
        $text = trim($text);
        if ($sid <= 0 || $text === '') return ['ok' => false, 'error' => 'Nothing to ingest.'];
        try {
            $db = Database::pdo();
            $db->prepare('DELETE FROM mentor_session_minutes WHERE session_id = ?')->execute([$sid]);
            $db->prepare('INSERT INTO mentor_session_minutes (session_id, source, raw_text, structured, created_at) VALUES (?,?,?,0,?)')
               ->execute([$sid, 'bot', $text, self::now()]);

            $s = self::structureSession($text);
            if (!empty($s['ok'])) {
                $db->prepare('UPDATE mentor_session_minutes SET summary=?, progress=?, obstacles=?, commitments=?, next_focus=?, structured=1 WHERE session_id=?')
                   ->execute([$s['summary'], json_encode($s['progress'], JSON_UNESCAPED_UNICODE),
                              json_encode($s['obstacles'], JSON_UNESCAPED_UNICODE), json_encode($s['commitments'], JSON_UNESCAPED_UNICODE),
                              $s['next_focus'], $sid]);
                self::fileSessionCommitments($sid, (array) $s['commitments']);   // G-1
            }
            $db->prepare("UPDATE mentor_sessions SET bot_state = 'done' WHERE id = ?")->execute([$sid]);
            return ['ok' => true, 'session_id' => $sid, 'structured' => !empty($s['ok'])];
        } catch (Throwable $e) {
            error_log('[mentorship] ingestSessionBotTranscript: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not ingest that transcript.'];
        }
    }

    /**
     * Dispatch notetakers for sessions about to start, and retry failures —
     * the same job Meetings::dispatchDueBots() does for workspace meetings.
     */
    public static function dispatchDueSessionBots(int $withinMin = 0): int
    {
        self::ensure();
        if (!class_exists('Meetings') || !Meetings::botAllowed()) return 0;
        $lead = class_exists('AvRules') ? AvRules::int('meetings.bot_join_lead_min') : 2;
        $withinMin = $withinMin > 0 ? $withinMin : max(5, $lead + 3);

        $now   = time();
        $until = gmdate('Y-m-d H:i:s', $now + $withinMin * 60);
        $from  = gmdate('Y-m-d H:i:s', $now - 30 * 60);
        $n = 0;
        try {
            $st = Database::pdo()->prepare(
                "SELECT id, meet_url, scheduled_at FROM mentor_sessions
                  WHERE bot_state = 'pending' AND meet_url <> '' AND attendance <> 'cancelled'
                    AND scheduled_at >= ? AND scheduled_at <= ?
                  ORDER BY scheduled_at ASC"
            );
            $st->execute([$from, $until]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $ts = strtotime((string) $r['scheduled_at'] . ' UTC') ?: time();
                self::requestSessionBot((int) $r['id'], (string) $r['meet_url'], gmdate('c', max(time() + 10, $ts - $lead * 60)));
                $n++;
            }
        } catch (Throwable $e) { error_log('[mentorship] dispatchDueSessionBots: ' . $e->getMessage()); }
        return $n;
    }

    /** Attach (or clear) a transcript link for a session. */
    public static function attachTranscript(int $mentorId, int $sessionId, string $url): array
    {
        self::ensure();
        if (self::sessionMentor($sessionId) !== $mentorId) return ['ok' => false, 'error' => 'Not your session.'];
        Database::pdo()->prepare('UPDATE mentor_sessions SET transcript_url = ? WHERE id = ?')->execute([self::cleanUrl($url, 500), $sessionId]);
        return ['ok' => true];
    }

    public static function sessions(int $mentorshipId): array
    {
        self::ensure();
        // `has_minutes` is a correlated EXISTS rather than a second query per
        // session — the UI needs to know whether to offer "read the minutes" for
        // every row it renders.
        $st = Database::pdo()->prepare(
            'SELECT s.id, s.title, s.scheduled_at, s.notes, s.status, s.meet_url, s.attendance, s.attended_at,
                    s.transcript_url, s.duration_min, s.session_type, s.outcome, s.bot_state, s.meet_capture, s.capture_note,
                    (SELECT COUNT(*) FROM mentor_session_minutes m WHERE m.session_id = s.id) AS minute_rows
               FROM mentor_sessions s WHERE s.mentorship_id = ? ORDER BY s.scheduled_at ASC, s.id ASC'
        );
        $st->execute([$mentorshipId]);
        return array_map(fn($r) => [
            'id'         => (int) $r['id'],
            'title'      => (string) $r['title'],
            'when'       => (string) $r['scheduled_at'],
            'notes'      => (string) $r['notes'],
            'status'     => (string) $r['status'],
            'meet_url'   => (string) ($r['meet_url'] ?? ''),
            'attendance' => (string) ($r['attendance'] ?? 'scheduled'),
            'transcript_url' => (string) ($r['transcript_url'] ?? ''),
            'duration_min'   => (int) ($r['duration_min'] ?? 0),
            'type'       => (string) ($r['session_type'] ?? 'checkin'),
            'outcome'    => (string) ($r['outcome'] ?? ''),
            'past'       => ($r['scheduled_at'] ?? '') !== '' && strtotime((string) $r['scheduled_at']) < time(),
            'bot_state'  => (string) ($r['bot_state'] ?? ''),
            'has_minutes'=> (int) ($r['minute_rows'] ?? 0) > 0,
            'capture'    => (string) ($r['meet_capture'] ?? ''),
            'capture_note' => (string) ($r['capture_note'] ?? ''),
            /* For the edit form: the time as this server reads a typed one (addSession, editSession). */
            'when_local' => ($r['scheduled_at'] ?? '') !== '' ? date('Y-m-d\\TH:i', strtotime((string) $r['scheduled_at'] . ' UTC') ?: time()) : '',
        ], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Consistency for one pairing: of the sessions that have already happened,
     * how many were attended, plus the current attended-streak and next session.
     */
    public static function consistency(int $mentorshipId): array
    {
        self::ensure();
        $rows = self::sessions($mentorshipId);
        $held = 0; $attended = 0; $streak = 0; $next = null; $minutes = 0;
        // Past sessions oldest→newest already (sessions() sorts asc).
        foreach ($rows as $s) {
            $isPast = !empty($s['past']) && $s['attendance'] !== 'cancelled';
            if ($isPast) {
                $held++;
                if ($s['attendance'] === 'attended') {
                    $attended++; $streak++;
                    // Older attended sessions predate duration capture → assume 60m.
                    $minutes += ((int) $s['duration_min']) > 0 ? (int) $s['duration_min'] : 60;
                }
                elseif ($s['attendance'] === 'missed') { $streak = 0; }
            } elseif (!$s['past'] && $s['attendance'] !== 'cancelled' && $next === null) {
                $next = $s;
            }
        }
        return [
            'held'     => $held,
            'attended' => $attended,
            'rate'     => $held > 0 ? (int) round(100 * $attended / $held) : null,
            'streak'   => $streak,
            'total'    => count($rows),
            'minutes'  => $minutes,
            'hours'    => self::fmtHours($minutes),
            'next'     => $next,
        ];
    }

    /**
     * A member's upcoming mentorship sessions across all active pairings — for
     * the portal schedule/calendar. Includes the counterpart name and Meet link.
     */
    public static function upcomingSessions(int $userId, int $limit = 6): array
    {
        self::ensure();
        self::finalizeStale($userId);
        self::reconcilePending($userId);
        try {
            $sql = "SELECT s.id, s.title, s.scheduled_at, s.meet_url, s.started_at, s.ended_at, s.duration_min, s.hours_source, m.mentor_id, m.mentee_id,
                           mu.name AS mentor_name, eu.name AS mentee_name
                    FROM mentor_sessions s
                    JOIN mentorships m ON m.id = s.mentorship_id
                    JOIN lms_users mu ON mu.id = m.mentor_id
                    JOIN lms_users eu ON eu.id = m.mentee_id
                    WHERE (m.mentee_id = ? OR m.mentor_id = ?) AND m.status = 'active'
                      AND s.attendance <> 'cancelled' AND s.scheduled_at <> ''
                      AND (s.scheduled_at >= ? OR (s.started_at <> '' AND s.ended_at = ''))
                    ORDER BY (s.started_at <> '' AND s.ended_at = '') DESC, s.scheduled_at ASC LIMIT " . (int) $limit;
            $st = Database::pdo()->prepare($sql);
            // Include sessions from the last few hours so one happening right now
            // (scheduled time just passed) stays visible with its live controls.
            $st->execute([$userId, $userId, gmdate('Y-m-d H:i:s', time() - 4 * 3600)]);
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $isMentor = (int) $r['mentor_id'] === $userId;
                $out[] = [
                    'id'       => (int) $r['id'],
                    'title'    => (string) $r['title'],
                    'when'     => (string) $r['scheduled_at'],
                    'iso'      => gmdate('c', strtotime((string) $r['scheduled_at'] . ' UTC') ?: time()),
                    'meet_url' => (string) ($r['meet_url'] ?? ''),
                    'with'     => (string) ($isMentor ? $r['mentee_name'] : $r['mentor_name']),
                    'role'     => $isMentor ? 'mentoring' : 'with your mentor',
                    'started_at'   => (string) ($r['started_at'] ?? ''),
                    'ended_at'     => (string) ($r['ended_at'] ?? ''),
                    'duration_min' => (int) ($r['duration_min'] ?? 0),
                    'source'       => (string) ($r['hours_source'] ?? ''),
                    'live'         => (string) ($r['started_at'] ?? '') !== '' && (string) ($r['ended_at'] ?? '') === '',
                ];
            }
            return $out;
        } catch (Throwable $e) { error_log('[mentorship] upcoming: ' . $e->getMessage()); return []; }
    }

    /** A member's overall consistency across all their active/ended pairings. */
    /**
     * @param bool $reconcile Whether to finalise stale sessions and reconcile
     *   pending hours against Google first. That is a WRITE, plus up to a few
     *   outbound API calls, so read-only callers (promotion assessments, reports,
     *   anything that runs per-member in a loop) pass false and read what has
     *   already been reconciled by the member's own portal visit or the cron.
     */
    public static function memberConsistency(int $userId, bool $reconcile = true): array
    {
        self::ensure();
        if ($reconcile) {
            self::finalizeStale($userId);
            self::reconcilePending($userId);
        }
        try {
            $st = Database::pdo()->prepare(
                "SELECT COUNT(*) held,
                        SUM(CASE WHEN s.attendance='attended' THEN 1 ELSE 0 END) attended,
                        SUM(CASE WHEN s.attendance='attended' THEN (CASE WHEN s.duration_min > 0 THEN s.duration_min ELSE 60 END) ELSE 0 END) minutes
                 FROM mentor_sessions s JOIN mentorships m ON m.id = s.mentorship_id
                 WHERE (m.mentee_id = ? OR m.mentor_id = ?)
                   AND s.attendance <> 'cancelled'
                   AND s.scheduled_at <> '' AND s.scheduled_at < ?"
            );
            $st->execute([$userId, $userId, gmdate('Y-m-d H:i:s')]);
            $r = $st->fetch(PDO::FETCH_ASSOC) ?: ['held' => 0, 'attended' => 0, 'minutes' => 0];
            $held = (int) $r['held']; $att = (int) $r['attended']; $mins = (int) ($r['minutes'] ?? 0);
            return ['held' => $held, 'attended' => $att, 'rate' => $held > 0 ? (int) round(100 * $att / $held) : null,
                    'minutes' => $mins, 'hours' => self::fmtHours($mins)];
        } catch (Throwable $e) { return ['held' => 0, 'attended' => 0, 'rate' => null, 'minutes' => 0, 'hours' => 0.0]; }
    }

    /* ════════════════════════════════════════════════════════════════
       MULTIPLICATION — the signals the leadership ladder is built on.

       The distinction these methods encode is the whole point of the model:
       a name on a list is not a mentee. "Active" means the pairing has actually
       met inside a window leadership defines (AvRules
       mentorship.active_mentee_requires_days), and "multiplying" means that
       mentee is themselves actively mentoring someone.
       ════════════════════════════════════════════════════════════════ */

    /** The window, in days, inside which a pairing must have met to count as active. */
    private static function activeWindow(?int $withinDays = null): int
    {
        if ($withinDays !== null && $withinDays > 0) return $withinDays;
        return class_exists('AvRules') ? max(1, AvRules::int('mentorship.active_mentee_requires_days')) : 30;
    }

    /**
     * Mentees this mentor is genuinely working with: an active pairing WITH an
     * attended session inside the window. Sessions that were merely scheduled do
     * not count — otherwise a mentor could earn advancement by filling a calendar.
     */
    public static function activeMenteeIds(int $mentorId, ?int $withinDays = null): array
    {
        if ($mentorId <= 0) return [];
        self::ensure();
        $cut = gmdate('Y-m-d H:i:s', time() - self::activeWindow($withinDays) * 86400);
        try {
            $st = Database::pdo()->prepare(
                "SELECT DISTINCT m.mentee_id
                   FROM mentorships m
                   JOIN mentor_sessions s ON s.mentorship_id = m.id
                  WHERE m.mentor_id = ? AND m.status = 'active'
                    AND s.attendance = 'attended' AND s.scheduled_at >= ?"
            );
            $st->execute([$mentorId, $cut]);
            return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        } catch (Throwable $e) { error_log('[mentorship] activeMenteeIds: ' . $e->getMessage()); return []; }
    }

    public static function activeMenteeCount(int $mentorId, ?int $withinDays = null): int
    {
        return count(self::activeMenteeIds($mentorId, $withinDays));
    }

    /**
     * Of this mentor's active mentees, how many are themselves actively mentoring
     * at least one person. This is the second generation — the report's B-level
     * test (1 → 2 → 4).
     */
    public static function multiplyingMenteeCount(int $mentorId, ?int $withinDays = null): int
    {
        $n = 0;
        foreach (self::activeMenteeIds($mentorId, $withinDays) as $mid) {
            if (self::activeMenteeCount($mid, $withinDays) > 0) $n++;
        }
        return $n;
    }

    /**
     * The whole active-mentorship graph as mentor_id => [mentee_id, …].
     *
     * One query for the entire network. Walking the tree with a query per member
     * is fine for a demo and quietly quadratic in production — these walks run on
     * page renders and in per-member loops, so the graph is fetched once and
     * traversed in memory.
     *
     * Deliberately NOT memoised across the request: attendance and pairings change
     * inside a request (markAttendance, finalizeStale, the reconcile path), and a
     * cached graph would answer from before the write. Collapsing N queries to one
     * is the win worth having; staleness is not a price worth paying for it.
     */
    private static function activeGraph(int $withinDays): array
    {
        self::ensure();
        $cut = gmdate('Y-m-d H:i:s', time() - $withinDays * 86400);
        $graph = [];
        try {
            $st = Database::pdo()->prepare(
                "SELECT DISTINCT m.mentor_id, m.mentee_id
                   FROM mentorships m
                   JOIN mentor_sessions s ON s.mentorship_id = m.id
                  WHERE m.status = 'active'
                    AND s.attendance = 'attended' AND s.scheduled_at >= ?"
            );
            $st->execute([$cut]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $graph[(int) $r['mentor_id']][] = (int) $r['mentee_id'];
            }
        } catch (Throwable $e) { error_log('[mentorship] activeGraph: ' . $e->getMessage()); }
        return $graph;
    }

    /**
     * How many generations deep this member's multiplication network runs.
     * 0 = no active mentees, 1 = has active mentees, 2 = those mentees mentor, …
     *
     * Walks breadth-first with a visited set, so a cycle in the data (A mentors B
     * mentors A — possible, since pairings are created by hand) terminates instead
     * of recursing forever. $maxDepth is a second, independent backstop.
     *
     * Depth is shortest-path, so a "diamond" does not inflate it: if you mentor
     * both B and C and B also mentors C, the network below you is still one
     * generation deep, because C is already reached directly.
     */
    public static function multiplicationDepth(int $mentorId, ?int $withinDays = null, int $maxDepth = 12): int
    {
        if ($mentorId <= 0) return 0;
        return self::multiplicationSummary($mentorId, $withinDays, $maxDepth)['depth'];
    }

    /**
     * Everyone below this member in the active network, and how deep it goes —
     * one graph fetch and one traversal.
     *
     * @return array{active:int, multiplying:int, descendants:int, depth:int}
     */
    public static function multiplicationSummary(int $mentorId, ?int $withinDays = null, int $maxDepth = 12): array
    {
        $empty = ['active' => 0, 'multiplying' => 0, 'descendants' => 0, 'depth' => 0];
        if ($mentorId <= 0) return $empty;

        $win   = self::activeWindow($withinDays);
        $graph = self::activeGraph($win);
        $direct = $graph[$mentorId] ?? [];
        if (!$direct) return $empty;

        // A direct mentee who mentors anyone is the second generation (§4B).
        $multiplying = 0;
        foreach ($direct as $d) { if (!empty($graph[$d])) $multiplying++; }

        $seen = [$mentorId => true];
        foreach ($direct as $d) $seen[$d] = true;
        $frontier = $direct;
        $depth = 1;

        while ($frontier && $depth < $maxDepth) {
            $next = [];
            foreach ($frontier as $uid) {
                foreach ($graph[$uid] ?? [] as $mid) {
                    if (isset($seen[$mid])) continue;
                    $seen[$mid] = true;
                    $next[] = $mid;
                }
            }
            if (!$next) break;
            $depth++;
            $frontier = $next;
        }

        return [
            'active'      => count($direct),
            'multiplying' => $multiplying,
            'descendants' => max(0, count($seen) - 1),   // exclude the member themselves
            'depth'       => $depth,
        ];
    }

    /* ════════════════════════════════════════════════════════════════
       ADMIN — staff management of mentors, mentees, pairings & cohorts.
       Org and External pools are kept strictly separate throughout.
       ════════════════════════════════════════════════════════════════ */

    /** At-a-glance counts, split by segment, for the admin dashboard. */
    public static function adminStats(): array
    {
        self::ensure();
        $db = Database::pdo();
        $c = function (string $sql) use ($db): int { try { return (int) $db->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; } };
        $seg = function (string $s): array { return ['org' => 0, 'external' => 0] + []; };
        $bySeg = function (string $sql) use ($db): array {
            $out = ['org' => 0, 'external' => 0];
            try { foreach ($db->query($sql) as $r) { $out[$r['segment'] === 'org' ? 'org' : 'external'] = (int) $r['n']; } } catch (Throwable $e) {}
            return $out;
        };
        return [
            'mentors_pending'  => $bySeg("SELECT segment, COUNT(*) n FROM mentor_profiles WHERE approval='pending' GROUP BY segment"),
            'mentors_approved' => $bySeg("SELECT segment, COUNT(*) n FROM mentor_profiles WHERE approval='approved' GROUP BY segment"),
            'pairs_active'     => $bySeg("SELECT segment, COUNT(*) n FROM mentorships WHERE status='active' GROUP BY segment"),
            'pairs_pending'    => $bySeg("SELECT segment, COUNT(*) n FROM mentorships WHERE status='pending' GROUP BY segment"),
            'sessions'         => $c("SELECT COUNT(*) FROM mentor_sessions"),
            'inactive'         => count(self::inactivePairs()),
        ];
    }

    /** List mentor profiles for admin (filter by segment / approval / search). */
    public static function adminMentors(string $segment = '', string $approval = '', string $q = '', int $limit = 200): array
    {
        self::ensure();
        $where = ['1=1']; $args = [];
        if ($segment === 'org' || $segment === 'external') { $where[] = 'p.segment = ?'; $args[] = $segment; }
        if (in_array($approval, ['pending', 'approved', 'declined'], true)) { $where[] = 'p.approval = ?'; $args[] = $approval; }
        if ($q !== '') { $where[] = '(u.name LIKE ? OR u.email LIKE ? OR p.headline LIKE ?)'; $like = '%' . $q . '%'; array_push($args, $like, $like, $like); }
        $sql = "SELECT p.*, u.name, u.email,
                       (SELECT COUNT(*) FROM mentorships m WHERE m.mentor_id=p.user_id AND m.status='active') AS active_mentees
                FROM mentor_profiles p JOIN lms_users u ON u.id=p.user_id
                WHERE " . implode(' AND ', $where) . " ORDER BY (p.approval='pending') DESC, p.updated_at DESC LIMIT " . max(1, min(500, $limit));
        $st = Database::pdo()->prepare($sql); $st->execute($args);
        return array_map(function ($r) {
            return [
                'user_id' => (int) $r['user_id'], 'name' => (string) $r['name'], 'email' => (string) $r['email'],
                'segment' => (string) $r['segment'], 'approval' => (string) $r['approval'], 'source' => (string) ($r['source'] ?? 'applied'),
                'headline' => (string) $r['headline'], 'focus' => (string) $r['focus'],
                'capacity' => (int) $r['capacity'], 'accepting' => (int) $r['accepting'], 'active_mentees' => (int) $r['active_mentees'],
            ];
        }, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /* ── undo primitives (used by the audit layer to reverse actions) ── */
    public static function setMentorApproval(int $uid, string $status): bool
    {
        if (!in_array($status, ['pending', 'approved', 'declined'], true)) return false;
        $accepting = $status === 'approved' ? null : 0; // declining/parking stops new requests
        $db = Database::pdo();
        /* Read the old value first: this is an undo primitive as well as the
           admin action, so it is called with the status a profile already
           has. Mailing on the TRANSITION means an undo-redo does not tell a
           mentor twice that they have been approved. */
        $was = '';
        try {
            $q = $db->prepare('SELECT approval FROM mentor_profiles WHERE user_id = ?');
            $q->execute([$uid]); $was = (string) $q->fetchColumn();
        } catch (Throwable $e) { /* fall through; worst case is no email */ }
        if ($accepting === null) $db->prepare('UPDATE mentor_profiles SET approval=?, updated_at=? WHERE user_id=?')->execute([$status, self::now(), $uid]);
        else $db->prepare('UPDATE mentor_profiles SET approval=?, accepting=?, updated_at=? WHERE user_id=?')->execute([$status, $accepting, self::now(), $uid]);
        if ($status === 'approved' && $was !== 'approved') self::approvedEmail($uid);
        return true;
    }
    public static function setPairStatus(int $id, string $status): bool
    {
        if (!in_array($status, self::STATUSES, true)) return false;
        Database::pdo()->prepare('UPDATE mentorships SET status=?, updated_at=? WHERE id=?')->execute([$status, self::now(), $id]);
        return true;
    }
    public static function setPairMentor(int $id, int $mentorId): bool
    {
        Database::pdo()->prepare('UPDATE mentorships SET mentor_id=?, updated_at=? WHERE id=?')->execute([$mentorId, self::now(), $id]);
        return true;
    }
    public static function deletePair(int $id): bool
    {
        Database::pdo()->prepare('DELETE FROM mentorships WHERE id=?')->execute([$id]);
        return true;
    }
    /** Dispatcher the audit layer calls to reverse a mentorship action. */
    public static function applyUndo(string $op, array $a): bool
    {
        self::ensure();
        switch ($op) {
            case 'mentor_approval': return self::setMentorApproval((int) ($a['uid'] ?? 0), (string) ($a['to'] ?? 'pending'));
            case 'pair_status':     return self::setPairStatus((int) ($a['id'] ?? 0), (string) ($a['to'] ?? 'ended'));
            case 'pair_mentor':     return self::setPairMentor((int) ($a['id'] ?? 0), (int) ($a['to'] ?? 0));
            case 'pair_delete':     return self::deletePair((int) ($a['id'] ?? 0));
        }
        return false;
    }

    /** Mentor profile approval state (for building undo payloads). */
    public static function approvalOf(int $uid): string
    {
        $s = Database::pdo()->prepare('SELECT approval FROM mentor_profiles WHERE user_id=?'); $s->execute([$uid]);
        return (string) ($s->fetchColumn() ?: '');
    }
    public static function pairRow(int $id): ?array
    {
        $s = Database::pdo()->prepare('SELECT * FROM mentorships WHERE id=?'); $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Admin adds a mentor directly by email (invite-only path for org staff). */
    public static function adminAddMentor(string $email, array $in): array
    {
        self::ensure();
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Enter a valid email.'];
        $s = Database::pdo()->prepare('SELECT id FROM lms_users WHERE email=?'); $s->execute([$email]);
        $uid = (int) $s->fetchColumn();
        if (!$uid) return ['ok' => false, 'error' => 'No member account with that email yet — they must sign in once first.'];
        $segment = self::segmentOf($uid);
        $now = self::now();
        $headline = mb_substr(trim((string) ($in['headline'] ?? 'Afrovanguard mentor')), 0, 160);
        $focus = mb_substr(trim((string) ($in['focus'] ?? '')), 0, 255);
        $capacity = max(1, min(50, (int) ($in['capacity'] ?? 3)));
        $db = Database::pdo();
        if (self::isMentor($uid)) {
            $db->prepare("UPDATE mentor_profiles SET approval='approved', accepting=1, source='admin', headline=?, focus=?, capacity=?, updated_at=? WHERE user_id=?")
               ->execute([$headline, $focus, $capacity, $now, $uid]);
        } else {
            $db->prepare("INSERT INTO mentor_profiles (user_id, headline, bio, focus, capacity, accepting, segment, approval, source, created_at, updated_at) VALUES (?,?,?,?,?,?,?, 'approved','admin',?,?)")
               ->execute([$uid, $headline, '', $focus, $capacity, 1, $segment, $now, $now]);
        }
        return ['ok' => true, 'user_id' => $uid, 'segment' => $segment];
    }

    /** All pairings for admin (filter by segment / status / cohort / search). */
    public static function adminPairings(string $segment = '', string $status = '', int $cohortId = -1, string $q = '', int $limit = 300): array
    {
        self::ensure();
        $where = ['1=1']; $args = [];
        if ($segment === 'org' || $segment === 'external') { $where[] = 'm.segment = ?'; $args[] = $segment; }
        if (in_array($status, self::STATUSES, true)) { $where[] = 'm.status = ?'; $args[] = $status; }
        if ($cohortId >= 0) { $where[] = 'm.cohort_id = ?'; $args[] = $cohortId; }
        if ($q !== '') { $where[] = '(mu.name LIKE ? OR mu.email LIKE ? OR eu.name LIKE ? OR eu.email LIKE ?)'; $like = '%' . $q . '%'; array_push($args, $like, $like, $like, $like); }
        $sql = "SELECT m.*, mu.name AS mentor_name, mu.email AS mentor_email, eu.name AS mentee_name, eu.email AS mentee_email,
                       (SELECT COUNT(*) FROM mentor_sessions s WHERE s.mentorship_id=m.id) AS session_count,
                       (SELECT MAX(scheduled_at) FROM mentor_sessions s WHERE s.mentorship_id=m.id) AS last_session
                FROM mentorships m JOIN lms_users mu ON mu.id=m.mentor_id JOIN lms_users eu ON eu.id=m.mentee_id
                WHERE " . implode(' AND ', $where) . " ORDER BY m.updated_at DESC LIMIT " . max(1, min(1000, $limit));
        $st = Database::pdo()->prepare($sql); $st->execute($args);
        return array_map(function ($r) {
            return [
                'id' => (int) $r['id'], 'status' => (string) $r['status'], 'segment' => (string) $r['segment'],
                'origin' => (string) ($r['origin'] ?? 'request'), 'cohort_id' => (int) $r['cohort_id'], 'programme' => (string) $r['programme'],
                'mentor' => ['id' => (int) $r['mentor_id'], 'name' => (string) $r['mentor_name'], 'email' => (string) $r['mentor_email']],
                'mentee' => ['id' => (int) $r['mentee_id'], 'name' => (string) $r['mentee_name'], 'email' => (string) $r['mentee_email']],
                'message' => (string) $r['message'], 'sessions' => (int) $r['session_count'], 'last_session' => (string) ($r['last_session'] ?? ''),
                'since' => (string) $r['updated_at'],
            ];
        }, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Admin manually pairs a mentee with a mentor (same segment only). */
    public static function adminAssign(int $mentorId, int $menteeId, int $cohortId = 0, string $programme = ''): array
    {
        self::ensure();
        if ($mentorId <= 0 || $menteeId <= 0 || $mentorId === $menteeId) return ['ok' => false, 'error' => 'Pick a different mentor and mentee.'];
        $p = self::profile($mentorId);
        if (!$p) return ['ok' => false, 'error' => 'That mentor has no profile.'];
        if (($p['approval'] ?? '') !== 'approved') return ['ok' => false, 'error' => 'Approve the mentor before assigning mentees.'];
        if (self::segmentOf($mentorId) !== self::segmentOf($menteeId)) return ['ok' => false, 'error' => 'Org and external members can’t be paired together.'];
        if (self::relation($menteeId, $mentorId)) return ['ok' => false, 'error' => 'These two already have a pending/active mentorship.'];
        if (self::pairedMenteeCount($mentorId) >= (int) $p['capacity']) return ['ok' => false, 'error' => 'That mentor is at capacity.'];
        $seg = self::segmentOf($mentorId); $now = self::now();
        $db = Database::pdo();
        $db->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status, message, segment, cohort_id, programme, origin, created_at, updated_at) VALUES (?,?, 'active','', ?,?,?, 'admin', ?,?)")
           ->execute([$mentorId, $menteeId, $seg, max(0, $cohortId), mb_substr($programme, 0, 160), $now, $now]);
        $id = (int) $db->lastInsertId();
        /* modules/EMAILS.md: mentee_matched — the designed email for this
           exact moment, to the MENTEE. The mentor's copy of the news has no
           designed template yet, so it stays on notify() below. §5: never
           any message content, phone number or handle in it. */
        self::matchedEmail($menteeId, $mentorId, $p);
        self::notify($mentorId, 'A mentee has been assigned to you', 'You’ve been paired with a new mentee on Afrovanguard.', '/mentorship/');
        if (class_exists('Events')) { try { Events::emit('mentorship.assigned', ['id' => $id, 'mentor_id' => $mentorId, 'mentee_id' => $menteeId]); } catch (Throwable $e) {} }
        return ['ok' => true, 'id' => $id];
    }

    /** Move an active/pending pairing to a different mentor (same segment). */
    public static function adminReassign(int $mentorshipId, int $newMentorId): array
    {
        self::ensure();
        $m = self::pairRow($mentorshipId);
        if (!$m) return ['ok' => false, 'error' => 'Pairing not found.'];
        if (self::segmentOf($newMentorId) !== (string) $m['segment']) return ['ok' => false, 'error' => 'New mentor must be in the same pool.'];
        $p = self::profile($newMentorId);
        if (!$p || ($p['approval'] ?? '') !== 'approved') return ['ok' => false, 'error' => 'New mentor isn’t approved.'];
        $prev = (int) $m['mentor_id'];
        self::setPairMentor($mentorshipId, $newMentorId);
        return ['ok' => true, 'prev_mentor' => $prev];
    }

    /**
     * Active pairings with no session in the last $days days.
     *
     * $days = 0 (the default) means "use the rule" — mentorship.inactive_days, so
     * leadership's own threshold governs. Pass an explicit number to override it
     * for a one-off report.
     */
    public static function inactivePairs(int $days = 0): array
    {
        self::ensure();
        if ($days <= 0) {
            $days = class_exists('AvRules') ? max(1, AvRules::int('mentorship.inactive_days')) : 21;
        }
        $cut = gmdate('Y-m-d H:i:s', time() - $days * 86400);
        $sql = "SELECT m.*, mu.name AS mentor_name, eu.name AS mentee_name,
                       (SELECT MAX(scheduled_at) FROM mentor_sessions s WHERE s.mentorship_id=m.id) AS last_session
                FROM mentorships m JOIN lms_users mu ON mu.id=m.mentor_id JOIN lms_users eu ON eu.id=m.mentee_id
                WHERE m.status='active' AND COALESCE((SELECT MAX(scheduled_at) FROM mentor_sessions s WHERE s.mentorship_id=m.id), m.updated_at) < ?
                ORDER BY m.updated_at ASC";
        $st = Database::pdo()->prepare($sql); $st->execute([$cut]);
        return array_map(fn($r) => [
            'id' => (int) $r['id'], 'segment' => (string) $r['segment'], 'mentor' => (string) $r['mentor_name'], 'mentee' => (string) $r['mentee_name'],
            'last_session' => (string) ($r['last_session'] ?? ''), 'since' => (string) $r['updated_at'],
        ], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /* ── cohorts (admin-defined structure: ongoing / rounds / programme) ── */
    public static function listCohorts(string $segment = ''): array
    {
        self::ensure();
        $sql = "SELECT c.*, (SELECT COUNT(*) FROM mentorships m WHERE m.cohort_id=c.id) AS pairs FROM mentor_cohorts c";
        $args = [];
        if ($segment === 'org' || $segment === 'external') { $sql .= ' WHERE c.segment = ?'; $args[] = $segment; }
        $sql .= ' ORDER BY c.created_at DESC';
        $st = Database::pdo()->prepare($sql); $st->execute($args);
        return array_map(fn($r) => [
            'id' => (int) $r['id'], 'name' => (string) $r['name'], 'segment' => (string) $r['segment'], 'programme' => (string) $r['programme'],
            'starts' => (string) $r['starts'], 'ends' => (string) $r['ends'], 'status' => (string) $r['status'], 'pairs' => (int) $r['pairs'],
        ], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }
    public static function createCohort(array $in): array
    {
        self::ensure();
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 160);
        if ($name === '') return ['ok' => false, 'error' => 'Name the cohort.'];
        $segment = (($in['segment'] ?? '') === 'external') ? 'external' : 'org';
        Database::pdo()->prepare('INSERT INTO mentor_cohorts (name, segment, programme, starts, ends, status, created_at) VALUES (?,?,?,?,?,?,?)')
           ->execute([$name, $segment, mb_substr((string) ($in['programme'] ?? ''), 0, 160), (string) ($in['starts'] ?? ''), (string) ($in['ends'] ?? ''), 'open', self::now()]);
        return ['ok' => true, 'id' => (int) Database::pdo()->lastInsertId()];
    }
    public static function setCohortStatus(int $id, string $status): array
    {
        self::ensure();
        if (!in_array($status, ['open', 'closed', 'archived'], true)) return ['ok' => false, 'error' => 'Bad status.'];
        Database::pdo()->prepare('UPDATE mentor_cohorts SET status=? WHERE id=?')->execute([$status, $id]);
        return ['ok' => true];
    }

    /** Find member accounts for admin assignment, scoped to a segment. */
    public static function findUsers(string $q, string $segment = '', int $limit = 20): array
    {
        self::ensure();
        $q = trim($q); if ($q === '') return [];
        $st = Database::pdo()->prepare("SELECT id, name, email FROM lms_users WHERE (name LIKE ? OR email LIKE ?) ORDER BY name LIMIT 60");
        $like = '%' . $q . '%'; $st->execute([$like, $like]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $seg = (class_exists('LmsAuth') && LmsAuth::isOrgEmail((string) $r['email'])) ? 'org' : 'external';
            if (($segment === 'org' || $segment === 'external') && $seg !== $segment) continue;
            $out[] = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'email' => (string) $r['email'], 'segment' => $seg];
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /** Flat rows for CSV export of pairings. */
    public static function exportPairings(string $segment = ''): array
    {
        $rows = [['Segment', 'Status', 'Origin', 'Mentor', 'Mentor email', 'Mentee', 'Mentee email', 'Programme', 'Sessions', 'Last session', 'Since']];
        foreach (self::adminPairings($segment, '', -1, '', 1000) as $p) {
            $rows[] = [$p['segment'], $p['status'], $p['origin'], $p['mentor']['name'], $p['mentor']['email'], $p['mentee']['name'], $p['mentee']['email'], $p['programme'], $p['sessions'], $p['last_session'], $p['since']];
        }
        return $rows;
    }

    /* ── email (best-effort) ─────────────────────────────────────── */
    /** "We have your mentor application" — only while a decision is pending. */
    private static function applicationEmail(int $uid, string $at): void
    {
        self::templateTo($uid, 'mentor_application_received', static fn(array $u, string $site): array => [
            'first_name'     => explode(' ', trim((string) $u['name']))[0] ?: 'there',
            'submitted_on'   => date('j M Y', strtotime($at) ?: time()),
            'application_ref'=> 'AVM-' . date('y', strtotime($at) ?: time()) . '-' . str_pad((string) $uid, 4, '0', STR_PAD_LEFT),
            'status_url'     => $site . '/mentorship/',
        ]);
    }

    /** "You're approved to mentor" — sent once, on the transition. */
    private static function approvedEmail(int $uid): void
    {
        self::templateTo($uid, 'mentor_approved', static fn(array $u, string $site): array => [
            'first_name'   => explode(' ', trim((string) $u['name']))[0] ?: 'there',
            'training_url' => $site . '/mentorship/mentor/?v=academy',
            'portal_url'   => $site . '/mentorship/mentor/',
        ]);
    }

    /**
     * Look one user up and send them a designed template. Best-effort: a
     * missing account, a missing address or a mail failure never fails the
     * action that triggered it.
     */
    private static function templateTo(int $uid, string $template, callable $vars): void
    {
        if (!class_exists('Mailer') || !method_exists('Mailer', 'sendTemplate')) return;
        try {
            $s = Database::pdo()->prepare('SELECT name, email FROM lms_users WHERE id = ?');
            $s->execute([$uid]);
            $u = $s->fetch(PDO::FETCH_ASSOC);
            if (!$u || empty($u['email'])) return;
            $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
            Mailer::sendTemplate((string) $u['email'], $template, $vars($u, $site));
        } catch (Throwable $e) { error_log('[mentorship] ' . $template . ': ' . $e->getMessage()); }
    }

    /** The mentee's "meet your mentor" email. Best-effort, like notify(). */
    private static function matchedEmail(int $menteeId, int $mentorId, array $profile): void
    {
        if (!class_exists('Mailer') || !method_exists('Mailer', 'sendTemplate')) return;
        try {
            $s = Database::pdo()->prepare('SELECT id, name, email FROM lms_users WHERE id IN (?, ?)');
            $s->execute([$menteeId, $mentorId]);
            $by = [];
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $by[(int) $r['id']] = $r;
            $mentee = $by[$menteeId] ?? null; $mentor = $by[$mentorId] ?? null;
            if (!$mentee || empty($mentee['email'])) return;
            $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
            Mailer::sendTemplate((string) $mentee['email'], 'mentee_matched', [
                'first_name'        => explode(' ', trim((string) $mentee['name']))[0] ?: 'there',
                'mentor_name'       => (string) ($mentor['name'] ?? 'your mentor'),
                'mentor_role'       => (string) ($profile['headline'] ?? ''),
                'focus'             => (string) ($profile['focus'] ?? ''),
                'first_session'     => 'To be agreed — book it in your portal',
                'portal_url'        => $site . '/mentorship/',
                'safeguarding_email'=> defined('SAFEGUARDING_EMAIL') && SAFEGUARDING_EMAIL !== ''
                    ? (string) SAFEGUARDING_EMAIL : 'safeguarding@afrovanguard.org.ng',
            ]);
        } catch (Throwable $e) { error_log('[mentorship] matched email: ' . $e->getMessage()); }
    }

    private static function notify(int $userId, string $subject, string $line, string $path): void
    {
        if (!class_exists('Mailer')) return;
        try {
            $s = Database::pdo()->prepare('SELECT name, email FROM lms_users WHERE id = ?'); $s->execute([$userId]);
            $u = $s->fetch(PDO::FETCH_ASSOC);
            if (!$u || empty($u['email'])) return;
            $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://afrovanguard.org.ng';
            $html = Mailer::shell('Mentorship', ['Hi ' . htmlspecialchars((string) $u['name'], ENT_QUOTES) . ',', $line],
                ['url' => $site . $path, 'text' => 'Open mentorship'], $subject);
            Mailer::send((string) $u['email'], $subject . ' — Afrovanguard', $html);
        } catch (Throwable $e) { error_log('[mentorship] notify: ' . $e->getMessage()); }
    }
}
