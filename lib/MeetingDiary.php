<?php
/**
 * lib/MeetingDiary.php — a management meeting, posted from its notes, becomes a
 * Diary entry and a record of who came (ADR 0024).
 *
 * After a meeting, an admin or a member of the secretariat opens the notes in
 * Claude and asks for them to be posted. The connector (mcp.php) or the API
 * (integrations/meetings.php) calls this class:
 *
 *   post()        a Diary entry in the poster's diary: the summary is the entry,
 *                 Decisions and Action items are its tabs. It is private to the
 *                 poster and shared with each attendee who has an account.
 *   attend()      who came. Each attendee is matched to a member by email, then
 *                 by an exact, unique name. Only somebody who joined BEFORE the
 *                 meeting started (on_time) is counted as having attended; a late
 *                 arrival is on the record but not counted.
 *   search()      find members by name (and, for the secretariat, by email) to check a match.
 *
 * Then, per member and per quarter (quarter()):
 *   meetings      management meetings (here) and Circle of Influence group
 *                 sessions (mentor_sessions marked by the circle lead);
 *   tasks         tasks given to them and due in the quarter, done by the date
 *                 agreed;
 *   CPI           the Cultural Power Index, built the way Africa GATES scores nominees
 *                 (its CpiService: two weighted halves, rounded once, out of 1000):
 *                   attendance 45%  meetings and COI sessions attended / expected
 *                   delivery   55%  tasks kept by the agreed date / tasks due
 *                 A half with nothing expected drops out and the other carries the whole
 *                 weight. attendance_points + delivery_points = cpi, always.
 *   commitment    CPI / 10, in per cent. 500 is the minimum, and is 50%.
 *   tier          the GATES tiers: Diamond 850+, Platinum 650+, Gold 450+, Silver 250+,
 *                 Bronze 100+, else Unranked (ADR 0032).
 * A member whose commitment is 50% or more gets the quarter's certificate,
 * issued by the cron job once the quarter has ended (issueQuarter()).
 *
 * Who is expected at a management meeting: everyone holding the work role
 * ROSTER_ROLE (Studio → Members → roles), plus anyone recorded at that meeting.
 *
 * Who may post: a Studio admin (or superadmin), an account with the admin role,
 * or a holder of the work role SECRETARIAT_ROLE. Nobody records their own
 * attendance: the poster's own line is kept but not counted until another
 * poster records it.
 */
declare(strict_types=1);

final class MeetingDiary
{
    public const SECRETARIAT_ROLE = 'Secretariat';
    public const ROSTER_ROLE = 'Management meeting';
    /** Commitment at or above this, in per cent, earns the quarter's certificate. CPI 500. */
    public const PASS_PCT = 50;
    public const MAX_ATTENDEES = 200;
    public const MAX_ITEMS = 50;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        Database::execSchema(Database::pdo(), "
        CREATE TABLE IF NOT EXISTS meeting_diaries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            entry_id INTEGER NOT NULL DEFAULT 0,
            poster_id INTEGER NOT NULL DEFAULT 0,
            title VARCHAR(160) NOT NULL DEFAULT '',
            held_on VARCHAR(10) NOT NULL DEFAULT '',
            starts_at VARCHAR(5) NOT NULL DEFAULT '',
            summary TEXT NOT NULL DEFAULT '',
            decisions TEXT NOT NULL DEFAULT '',
            actions TEXT NOT NULL DEFAULT '',
            source VARCHAR(200) NOT NULL DEFAULT '',
            via VARCHAR(16) NOT NULL DEFAULT '',
            client VARCHAR(120) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_meeting_diaries_held ON meeting_diaries(held_on);
        CREATE TABLE IF NOT EXISTS meeting_diary_attendance (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            diary_id INTEGER NOT NULL DEFAULT 0,
            member_id INTEGER NOT NULL DEFAULT 0,
            name VARCHAR(160) NOT NULL DEFAULT '',
            email VARCHAR(191) NOT NULL DEFAULT '',
            matched_by VARCHAR(8) NOT NULL DEFAULT '',
            on_time INTEGER NOT NULL DEFAULT 1,
            counted INTEGER NOT NULL DEFAULT 0,
            recorded_by INTEGER NOT NULL DEFAULT 0,
            recorded_at VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_mda_diary ON meeting_diary_attendance(diary_id);
        CREATE INDEX IF NOT EXISTS idx_mda_member ON meeting_diary_attendance(member_id);
        CREATE TABLE IF NOT EXISTS commitment_certificates (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL DEFAULT 0,
            quarter VARCHAR(7) NOT NULL DEFAULT '',
            serial VARCHAR(40) NOT NULL DEFAULT '',
            commitment_pct INTEGER NOT NULL DEFAULT 0,
            cpi INTEGER NOT NULL DEFAULT 0,
            detail TEXT NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'valid',
            issued_at VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE UNIQUE INDEX IF NOT EXISTS uq_commit_cert ON commitment_certificates(user_id, quarter);
        CREATE UNIQUE INDEX IF NOT EXISTS uq_commit_cert_serial ON commitment_certificates(serial);
        ");
    }

    /* ── Who may post ─────────────────────────────────────────────────────── */

    /**
     * Anyone with a confirmed @afrovanguard.org.ng address, and any verified member, may post a meeting they held (ADR 0167): they file it,
     * record who came and add follow-ups to it. Only the secretariat and admins (canPost) read every
     * meeting, work on meetings others posted, and make attendance count toward commitment.
     */
    public static function canWrite(?array $u): bool
    {
        if (self::canPost($u)) return true;
        if (!$u || (int) ($u['id'] ?? 0) <= 0 || (string) ($u['status'] ?? 'active') !== 'active') return false;
        if ((int) ($u['email_verified'] ?? 0) !== 1 || !class_exists('LmsAuth')) return false;
        /* Anyone with a confirmed organisation address (@afrovanguard.org.ng) qualifies, unless an admin declined them (ADR 0167). */
        if (LmsAuth::isOrgEmail((string) ($u['email'] ?? ''))) return !(class_exists('MemberVerification') && MemberVerification::isDeclined((int) $u['id']));
        return LmsAuth::isOrgMember($u);
    }

    /** May $u work on diary $d: the secretariat on any, a member on the ones they posted. */
    public static function canWorkOn(?array $u, ?array $d): bool
    {
        if (!$d) return false;
        return self::canPost($u) || (self::canWrite($u) && (int) $d['poster_id'] === (int) ($u['id'] ?? 0));
    }

    /** An admin (Studio or account role) or a member of the secretariat. */
    public static function canPost(?array $u): bool
    {
        if (!$u || (int) ($u['id'] ?? 0) <= 0 || (string) ($u['status'] ?? 'active') !== 'active') return false;
        if (class_exists('LmsAuth') && LmsAuth::atLeast($u, 'admin')) return true;
        if (class_exists('AdminRoles')) {
            $r = AdminRoles::roleForEmail((string) ($u['email'] ?? ''));
            if ((AdminRoles::RANK[$r] ?? -1) >= AdminRoles::RANK['admin']) return true;
        }
        return class_exists('MemberRoles') && in_array((int) $u['id'], MemberRoles::holders(self::SECRETARIAT_ROLE), true);
    }

    private static function refuse(): array
    {
        return ['ok' => false, 'error' => 'Only Afrovanguard members can post meeting diaries: sign in with your @afrovanguard.org.ng address, or ask an admin to verify your membership.', 'status' => 403];
    }

    /* ── Posting a meeting ────────────────────────────────────────────────── */

    /**
     * $in: title, date (Y-m-d), start_time (HH:MM, optional), summary,
     *      decisions[] (strings), action_items[] ({task, owner, due}), source.
     * $via: 'api' or 'mcp'; $client: the connected app's name, for the record.
     */
    public static function post(array $u, array $in, string $via = 'api', string $client = ''): array
    {
        if (!self::canWrite($u)) return self::refuse();
        self::ensure();
        $title = trim(mb_substr(trim((string) ($in['title'] ?? '')), 0, 160));
        $date = trim((string) ($in['date'] ?? ''));
        $start = trim((string) ($in['start_time'] ?? ''));
        $summary = trim((string) ($in['summary'] ?? ''));
        if ($title === '') return ['ok' => false, 'error' => 'Give the meeting a title.', 'status' => 422];
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $d) || !checkdate((int) $d[2], (int) $d[3], (int) $d[1])) return ['ok' => false, 'error' => 'The date must be a real date written YYYY-MM-DD.', 'status' => 422];
        if ($date > gmdate('Y-m-d', time() + 86400)) return ['ok' => false, 'error' => 'That date is in the future. Post a meeting after it has been held.', 'status' => 422];
        if ($start !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start)) return ['ok' => false, 'error' => 'The start time must be HH:MM, 24-hour.', 'status' => 422];
        if ($summary === '') return ['ok' => false, 'error' => 'Write a summary of the meeting.', 'status' => 422];
        if (mb_strlen($summary) > 20000) return ['ok' => false, 'error' => 'The summary is too long. Keep it under 20,000 characters.', 'status' => 422];

        $decisions = [];
        foreach ((array) ($in['decisions'] ?? []) as $x) {
            $x = trim(mb_substr(trim((string) (is_array($x) ? ($x['text'] ?? $x['decision'] ?? '') : $x)), 0, 1000));
            if ($x !== '') $decisions[] = $x;
        }
        $actions = [];
        foreach ((array) ($in['action_items'] ?? []) as $x) {
            $x = is_array($x) ? $x : ['task' => (string) $x];
            $task = trim(mb_substr(trim((string) ($x['task'] ?? '')), 0, 500));
            if ($task === '') continue;
            $due = trim((string) ($x['due'] ?? ''));
            $actions[] = ['task' => $task, 'owner' => trim(mb_substr(trim((string) ($x['owner'] ?? '')), 0, 160)),
                          'due' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $due) ? $due : ''];
        }
        if (count($decisions) > self::MAX_ITEMS || count($actions) > self::MAX_ITEMS) return ['ok' => false, 'error' => 'At most ' . self::MAX_ITEMS . ' decisions and ' . self::MAX_ITEMS . ' action items.', 'status' => 422];
        /* Its folder (type), agenda, next meeting and links (lib/MeetingFolders.php, ADR 0139), checked before anything is saved. */
        [$extras, $extrasErr] = MeetingFolders::extras($in);
        if ($extras === null) return ['ok' => false, 'error' => $extrasErr, 'status' => 422];

        $j = new DiaryJournal();
        $made = $j->create((int) $u['id'], 'private', $title, DiaryJournal::bodyToHtml($summary), $date);
        if (empty($made['ok'])) return ['ok' => false, 'error' => (string) ($made['error'] ?? 'The Diary entry was not saved.'), 'status' => 422];
        $entryId = (int) $made['id'];
        $tabs = new DiaryTabs();
        if ($decisions) $tabs->add((int) $u['id'], $entryId, 'Decisions', self::listHtml($decisions));
        if ($actions) $tabs->add((int) $u['id'], $entryId, 'Action items', self::listHtml(array_map(static fn($a) =>
            $a['task'] . ($a['owner'] !== '' ? ' — ' . $a['owner'] : '') . ($a['due'] !== '' ? ' (by ' . $a['due'] . ')' : ''), $actions)));

        $source = trim(mb_substr(trim((string) ($in['source'] ?? '')), 0, 200));
        Database::pdo()->prepare('INSERT INTO meeting_diaries (entry_id, poster_id, title, held_on, starts_at, summary, decisions, actions, source, via, client, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$entryId, (int) $u['id'], $title, $date, $start, $summary, json_encode($decisions, JSON_UNESCAPED_UNICODE),
                       json_encode($actions, JSON_UNESCAPED_UNICODE), $source, in_array($via, ['api', 'mcp'], true) ? $via : 'api', mb_substr($client, 0, 120), gmdate('Y-m-d H:i:s')]);
        $id = (int) Database::pdo()->lastInsertId();
        MeetingFolders::saveExtras($id, $extras);
        if ($extras['agenda']) $tabs->add((int) $u['id'], $entryId, 'Agenda', self::listHtml($extras['agenda']));
        $tasks = MeetingFolders::actionsToTasks($u, $id, $actions);
        AdminAudit::log('meetings', 'diary_post', 'meeting_diary:' . $id, $title . ' (' . $date . '), ' . count($decisions) . ' decisions, ' . count($actions) . ' actions, via ' . $via . ($client !== '' ? ' / ' . $client : ''), null, (string) $u['email']);
        return ['ok' => true, 'id' => $id, 'entry_id' => $entryId, 'url' => '/diary/me/?entry=' . $entryId,
                'folder' => MeetingFolders::folderName($extras['kind'], $date), 'minutes_pdf' => '/portal/minutes.php?id=' . $id . '&pdf=1',
                'decisions' => count($decisions), 'action_items' => count($actions),
                'tasks_made' => count(array_filter($tasks, static fn($t) => $t['task_id'] > 0)),
                'actions_not_made_tasks' => array_values(array_filter($tasks, static fn($t) => $t['task_id'] <= 0))];
    }

    private static function listHtml(array $items): string
    {
        return '<ul>' . implode('', array_map(static fn($s) => '<li>' . htmlspecialchars($s, ENT_QUOTES, 'UTF-8') . '</li>', $items)) . '</ul>';
    }

    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM meeting_diaries WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /* ── Attendance ───────────────────────────────────────────────────────── */

    /**
     * Record who came. $attendees: [{email, name, on_time}] (on_time defaults to true).
     * Recording again replaces the lines this meeting had for the same members.
     * Returns the matched (with member id and name) and the unmatched (with why).
     */
    public static function attend(array $u, int $diaryId, array $attendees): array
    {
        if (!self::canWrite($u)) return self::refuse();
        $d = self::get($diaryId);
        if (!$d) return ['ok' => false, 'error' => 'No meeting diary has that id. Create the diary first and use the id it returns.', 'status' => 404];
        if (!self::canWorkOn($u, $d)) return ['ok' => false, 'error' => 'You can record attendance only for meetings you posted. Ask the secretariat for others.', 'status' => 403];
        /* A member's record is kept and counts toward commitment once the secretariat records it too (ADR 0167). */
        $staff = self::canPost($u);
        if (!$attendees) return ['ok' => false, 'error' => 'List at least one attendee.', 'status' => 422];
        if (count($attendees) > self::MAX_ATTENDEES) return ['ok' => false, 'error' => 'At most ' . self::MAX_ATTENDEES . ' attendees at a time.', 'status' => 422];

        $pdo = Database::pdo();
        $me = (int) $u['id'];
        $matched = []; $unmatched = []; $seen = [];
        $j = new DiaryJournal();
        foreach ($attendees as $a) {
            $a = is_array($a) ? $a : ['name' => (string) $a];
            $email = strtolower(trim((string) ($a['email'] ?? '')));
            $name = trim(mb_substr(trim((string) ($a['name'] ?? '')), 0, 160));
            $onTime = !array_key_exists('on_time', $a) || filter_var($a['on_time'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false;
            if ($email === '' && $name === '') continue;
            [$member, $by, $why] = self::match($email, $name);
            /* Recording a person again replaces their earlier unmatched line. */
            $pdo->prepare("DELETE FROM meeting_diary_attendance WHERE diary_id = ? AND member_id = 0 AND ((email <> '' AND email = ?) OR (name <> '' AND LOWER(name) = ?))")
                ->execute([$diaryId, $email, mb_strtolower($name)]);
            if (!$member) {
                $unmatched[] = ['name' => $name, 'email' => $email, 'reason' => $why];
                $pdo->prepare('INSERT INTO meeting_diary_attendance (diary_id, member_id, name, email, matched_by, on_time, counted, recorded_by, recorded_at) VALUES (?,0,?,?,?,?,0,?,?)')
                    ->execute([$diaryId, $name, $email, '', $onTime ? 1 : 0, $me, gmdate('Y-m-d H:i:s')]);
                continue;
            }
            $mid = (int) $member['id'];
            if (isset($seen[$mid])) continue;
            $seen[$mid] = true;
            /* Nobody records their own attendance (HANDBOOK invariant 1): kept, not counted. */
            /* The only Super Admin has nobody else to record them, so theirs counts at once, recorded as alone (ADR 0153). */
            $self = $mid === $me && !AdminRoles::alone($me, 'meetings', 'Recorded their own attendance', 'meeting_diary:' . $diaryId);
            $pdo->prepare('DELETE FROM meeting_diary_attendance WHERE diary_id = ? AND member_id = ?')->execute([$diaryId, $mid]);
            $pdo->prepare('INSERT INTO meeting_diary_attendance (diary_id, member_id, name, email, matched_by, on_time, counted, recorded_by, recorded_at) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$diaryId, $mid, (string) $member['name'], strtolower((string) $member['email']), $by, $onTime ? 1 : 0, ($onTime && !$self && $staff) ? 1 : 0, $me, gmdate('Y-m-d H:i:s')]);
            if ($mid !== (int) $d['poster_id']) $j->shareWith((int) $d['poster_id'], (int) $d['entry_id'], (string) $member['email']);
            $matched[] = ['member_id' => $mid, 'name' => (string) $member['name'], 'matched_by' => $by, 'on_time' => $onTime,
                          'counted' => $onTime && !$self && $staff] + ($self ? ['note' => 'You cannot record your own attendance. It is kept, and counts once another admin or secretariat member records it.']
                            : (!$staff ? ['note' => 'Kept. It counts toward commitment once the secretariat records it too.'] : []));
        }
        self::attendanceTab($d);
        AdminAudit::log('meetings', 'diary_attendance', 'meeting_diary:' . $diaryId,
            count($matched) . ' matched (' . count(array_filter($matched, fn($m) => $m['counted'])) . ' counted), ' . count($unmatched) . ' unmatched', null, (string) $u['email']);
        return ['ok' => true, 'diary_id' => $diaryId, 'matched' => $matched, 'unmatched' => $unmatched];
    }

    /**
     * Email first; then an exact name, if exactly one member has it.
     * Only accounts that can be trusted with a meeting are matched (ADR 0149 amendment 2):
     * active, email verified, and a member of the organisation (LmsAuth::isOrgMember: staff
     * verified them, or their role is member or above). Anyone can sign up as a learner with
     * any name, or with an email that is not theirs; such an account is never matched, so it
     * never gets a meeting's contents, attendance credit or a task, and never makes a real
     * member's name look shared. @return array{0:?array,1:string,2:string} member row, how, why not
     */
    public static function match(string $email, string $name): array
    {
        $pdo = Database::pdo();
        $trusted = static fn(array $r): bool => (int) ($r['email_verified'] ?? 0) === 1 && LmsAuth::isOrgMember($r);
        if ($email !== '') {
            $st = $pdo->prepare("SELECT id, name, email, role, email_verified FROM lms_users WHERE LOWER(email) = ? AND status = 'active'");
            $st->execute([$email]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if ($r && $trusted($r)) return [$r, 'email', ''];
            if ($r) return [null, '', 'That email belongs to an account that is not a verified member, so it is not matched.'];
        }
        if ($name !== '') {
            $st = $pdo->prepare("SELECT id, name, email, role, email_verified FROM lms_users WHERE LOWER(TRIM(name)) = ? AND status = 'active' LIMIT 50");
            $st->execute([mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)))]);
            $rows = array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), $trusted));
            if (count($rows) === 1) return [$rows[0], 'name', ''];
            if (count($rows) > 1) return [null, '', 'More than one member is called "' . $name . '". Give their email.'];
        }
        return [null, '', $email !== '' ? 'No member has that email or name.' : 'No member has that name. Give their email.'];
    }

    /** The entry's Attendance tab, rewritten from the record. */
    private static function attendanceTab(array $d): void
    {
        $st = Database::pdo()->prepare('SELECT name, member_id, on_time, counted FROM meeting_diary_attendance WHERE diary_id = ? ORDER BY name');
        $st->execute([(int) $d['id']]);
        $lines = array_map(static fn($r) => $r['name'] . ((int) $r['member_id'] === 0 ? ' (not matched to a member)' : '') . ((int) $r['on_time'] ? '' : ' (joined late)'), $st->fetchAll(PDO::FETCH_ASSOC));
        $tabs = new DiaryTabs();
        $html = $lines ? self::listHtml($lines) : '<p>Nobody recorded.</p>';
        foreach ($tabs->all((int) $d['entry_id']) as $t) {
            if (($t['title'] ?? '') === 'Attendance' && empty($t['is_first'])) { $tabs->save((int) $d['poster_id'], (int) $d['entry_id'], (int) $t['id'], null, $html); return; }
        }
        $tabs->add((int) $d['poster_id'], (int) $d['entry_id'], 'Attendance', $html);
    }

    /* ── Finding members ──────────────────────────────────────────────────── */

    /** Active members whose name or email contains $q. For posters only: it returns emails. */
    public static function search(array $u, string $q, int $limit = 10): array
    {
        if (!self::canWrite($u)) return self::refuse();
        $emails = self::canPost($u);   /* members find people by name; only the secretariat sees their emails */
        $q = trim($q);
        if (mb_strlen($q) < 2) return ['ok' => false, 'error' => 'Search with at least two letters.', 'status' => 422];
        /* Wildcards typed by the caller are dropped rather than escaped: ESCAPE differs between SQLite and MySQL. */
        $like = '%' . str_replace(['%', '_', '\\'], '', mb_strtolower($q)) . '%';
        $st = Database::pdo()->prepare("SELECT id, name, email FROM lms_users WHERE status = 'active' AND (LOWER(name) LIKE ?" . ($emails ? ' OR LOWER(email) LIKE ?' : '') . ") ORDER BY name LIMIT " . max(1, min(25, $limit)));
        $st->execute($emails ? [$like, $like] : [$like]);
        return ['ok' => true, 'members' => array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name']] + ($emails ? ['email' => strtolower((string) $r['email'])] : []), $st->fetchAll(PDO::FETCH_ASSOC))];
    }

    /* ── The Studio's list ────────────────────────────────────────────────── */

    public static function recent(int $limit = 100): array
    {
        self::ensure();
        $rows = Database::pdo()->query('SELECT d.*, u.name AS poster_name, u.email AS poster_email,
                (SELECT COUNT(*) FROM meeting_diary_attendance a WHERE a.diary_id = d.id AND a.member_id > 0) AS matched,
                (SELECT COUNT(*) FROM meeting_diary_attendance a WHERE a.diary_id = d.id AND a.counted = 1) AS counted,
                (SELECT COUNT(*) FROM meeting_diary_attendance a WHERE a.diary_id = d.id AND a.member_id = 0) AS unmatched
             FROM meeting_diaries d LEFT JOIN lms_users u ON u.id = d.poster_id
             ORDER BY d.held_on DESC, d.id DESC LIMIT ' . max(1, min(500, $limit)))->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn($r) => [
            'id' => (int) $r['id'], 'title' => (string) $r['title'], 'held_on' => (string) $r['held_on'], 'starts_at' => (string) $r['starts_at'],
            'poster' => (string) ($r['poster_name'] ?? ''), 'poster_email' => (string) ($r['poster_email'] ?? ''), 'via' => (string) $r['via'], 'client' => (string) $r['client'],
            'decisions' => count((array) json_decode((string) $r['decisions'], true)), 'actions' => count((array) json_decode((string) $r['actions'], true)),
            'matched' => (int) $r['matched'], 'counted' => (int) $r['counted'], 'unmatched' => (int) $r['unmatched'], 'source' => (string) $r['source'],
            'created_at' => (string) $r['created_at']], $rows);
    }

    /* ── Quarters: attendance, commitment, CPI ────────────────────────────── */

    /** "2026-Q4" → [first day, last day]. */
    public static function quarterRange(string $q): ?array
    {
        if (!preg_match('/^(\d{4})-Q([1-4])$/', $q, $m)) return null;
        $first = sprintf('%04d-%02d-01', (int) $m[1], ((int) $m[2] - 1) * 3 + 1);
        return [$first, date('Y-m-t', strtotime($first . ' +2 months'))];
    }

    public static function quarterOf(string $ymd): string
    {
        return substr($ymd, 0, 4) . '-Q' . (intdiv((int) substr($ymd, 5, 2) - 1, 3) + 1);
    }

    /** The two halves of the CPI, as Africa GATES weighs community and judges (45/55). */
    public const CPI_WEIGHTS = ['attendance' => 0.45, 'delivery' => 0.55];
    /** The GATES tiers, lower bound inclusive. */
    public const CPI_TIERS = ['diamond' => 850, 'platinum' => 650, 'gold' => 450, 'silver' => 250, 'bronze' => 100, 'unranked' => 0];
    /** A CPI at or above this earns the quarter's certificate: 50%. */
    public const CPI_PASS = 500;

    /** CPI from a commitment percentage: 0 to 1000, where 500 is 50%. */
    public static function cpi(?float $pct): int
    {
        return $pct === null ? 0 : (int) max(0, min(1000, round($pct * 10)));
    }

    /**
     * The CPI from its two shares (each 0..1, or null when nothing was expected), rounded
     * once on the total; the delivery half absorbs the rounding so the halves add up.
     * @return array{cpi:int, attendance_points:int, delivery_points:int, weights:array{attendance:float, delivery:float}}|null
     */
    public static function cpiSplit(?float $attendance, ?float $delivery): ?array
    {
        $w = ['attendance' => $attendance === null ? 0.0 : self::CPI_WEIGHTS['attendance'], 'delivery' => $delivery === null ? 0.0 : self::CPI_WEIGHTS['delivery']];
        $sum = $w['attendance'] + $w['delivery'];
        if ($sum <= 0) return null;
        $w = ['attendance' => $w['attendance'] / $sum, 'delivery' => $w['delivery'] / $sum];
        $a = max(0.0, min(1.0, (float) $attendance)); $d = max(0.0, min(1.0, (float) $delivery));
        $cpi = (int) round(($w['attendance'] * $a + $w['delivery'] * $d) * 1000);
        $ap = (int) round($w['attendance'] * $a * 1000);
        return ['cpi' => $cpi, 'attendance_points' => $ap, 'delivery_points' => $cpi - $ap, 'weights' => $w];
    }

    public static function tier(int $cpi): string
    {
        foreach (self::CPI_TIERS as $name => $min) if ($cpi >= $min) return $name;
        return 'unranked';
    }

    /**
     * Every member with anything expected of them in the quarter:
     * [uid => {meetings:{expected,attended}, coi:{expected,attended}, tasks:{due,kept},
     *          attendance_pct, commitment_pct, cpi, passed}]
     */
    public static function quarter(string $q): array
    {
        $range = self::quarterRange($q);
        if (!$range) return [];
        self::ensure();
        [$from, $to] = $range;
        $pdo = Database::pdo();
        $by = [];
        $add = static function (int $uid, string $part, string $k, int $n = 1) use (&$by): void {
            if ($uid <= 0) return;
            $by[$uid] ??= ['meetings' => ['expected' => 0, 'attended' => 0], 'coi' => ['expected' => 0, 'attended' => 0], 'tasks' => ['due' => 0, 'kept' => 0]];
            $by[$uid][$part][$k] += $n;
        };

        /* Management meetings: the roster is expected at every one; anyone recorded is expected at theirs. */
        MeetingFolders::ensure();
        $st = $pdo->prepare('SELECT id, held_on, kind FROM meeting_diaries WHERE held_on BETWEEN ? AND ?');
        $st->execute([$from, $to]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $held = array_column($rows, 'held_on', 'id');
        /* The roster is expected at management meetings only; at any other type, only those recorded there (ADR 0139). */
        $mgmt = array_column($rows, 'kind', 'id');
        $ids = array_map('intval', array_keys($held));
        /* On a break (lib/MemberBreak.php, ADR 0034): the roster does not expect them at a meeting held in it. */
        $breaks = class_exists('MemberBreak') ? MemberBreak::spans($from, $to) : [];
        $roster = class_exists('MemberRoles') ? array_map('intval', MemberRoles::holders(self::ROSTER_ROLE)) : [];
        if ($ids) {
            $att = [];
            foreach ($pdo->query('SELECT diary_id, member_id, counted FROM meeting_diary_attendance WHERE member_id > 0 AND diary_id IN (' . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_ASSOC) as $r)
                $att[(int) $r['diary_id']][(int) $r['member_id']] = (int) $r['counted'];
            foreach ($ids as $id) {
                $onRoster = ($mgmt[$id] ?? 'management') !== 'management' ? [] : array_values(array_filter($roster, static fn($r) => !MemberBreak::covers($breaks, (int) $r, (string) $held[$id])));
                $exp = array_unique(array_merge($onRoster, array_keys($att[$id] ?? [])));
                foreach ($exp as $uid) {
                    $add($uid, 'meetings', 'expected');
                    if (!empty($att[$id][$uid])) $add($uid, 'meetings', 'attended');
                }
            }
        }

        /* Circle of Influence group sessions, as the circle lead marked them. */
        if (Database::tableExists('mentor_sessions') && Database::columnExists('mentor_sessions', 'circle_session_id') && Database::columnExists('mentor_sessions', 'attendance')) {
            try {
                $st = $pdo->prepare("SELECT ms.mentee_id AS uid, s.attendance FROM mentor_sessions s JOIN mentorships ms ON ms.id = s.mentorship_id
                                     WHERE s.circle_session_id > 0 AND s.attendance IN ('attended','missed') AND SUBSTR(s.scheduled_at, 1, 10) BETWEEN ? AND ?");
                $st->execute([$from, $to]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $add((int) $r['uid'], 'coi', 'expected');
                    if ($r['attendance'] === 'attended') $add((int) $r['uid'], 'coi', 'attended');
                }
            } catch (Throwable $e) { /* circles not set up here */ }
        }

        /* Tasks given to them, due in the quarter (the date agreed), kept if done by that date. */
        if (Database::tableExists('collab_tasks')) {
            try {
                $cols = ['assignee_id', 'done', 'due', 'done_at'];
                foreach (['agreed_due', 'first_due'] as $c) if (Database::columnExists('collab_tasks', $c)) $cols[] = $c;
                foreach ($pdo->query('SELECT ' . implode(', ', $cols) . ' FROM collab_tasks WHERE assignee_id > 0')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $due = class_exists('TaskLedger') ? TaskLedger::agreedDue($r) : (string) $r['due'];
                    $due = substr($due, 0, 10);
                    if ($due === '' || $due < $from || $due > $to) continue;
                    $add((int) $r['assignee_id'], 'tasks', 'due');
                    if ((int) $r['done'] === 1 && ($r['done_at'] === '' || substr((string) $r['done_at'], 0, 10) <= $due)) $add((int) $r['assignee_id'], 'tasks', 'kept');
                }
            } catch (Throwable $e) { /* tasks not set up here */ }
        }

        foreach ($by as &$b) {
            $mExp = $b['meetings']['expected'] + $b['coi']['expected'];
            $mAtt = $b['meetings']['attended'] + $b['coi']['attended'];
            $exp = $mExp + $b['tasks']['due'];
            $b['attendance_pct'] = $mExp ? round($mAtt / $mExp * 100, 1) : null;
            $b['delivery_pct'] = $b['tasks']['due'] ? round($b['tasks']['kept'] / $b['tasks']['due'] * 100, 1) : null;
            $split = $exp ? self::cpiSplit($mExp ? $mAtt / $mExp : null, $b['tasks']['due'] ? $b['tasks']['kept'] / $b['tasks']['due'] : null) : null;
            $b['cpi'] = $split['cpi'] ?? 0;
            $b['attendance_points'] = $split['attendance_points'] ?? 0;
            $b['delivery_points'] = $split['delivery_points'] ?? 0;
            $b['commitment_pct'] = $split ? round($b['cpi'] / 10, 1) : null;
            $b['tier'] = self::tier($b['cpi']);
            $b['passed'] = $split !== null && $b['cpi'] >= self::CPI_PASS;
        }
        unset($b);
        ksort($by);
        return $by;
    }

    /* ── Quarterly certificates ───────────────────────────────────────────── */

    /** The quarter before the one $today is in. */
    public static function previousQuarter(string $today): string
    {
        return self::quarterOf(date('Y-m-d', strtotime(substr($today, 0, 7) . '-01 -3 months')));
    }

    /**
     * Issue the quarter's certificates to everyone whose commitment is 50% or more.
     * Only for a quarter that has ended. Once per member and quarter. Returns how many were new.
     */
    public static function issueQuarter(string $q, string $today): int
    {
        $range = self::quarterRange($q);
        if (!$range || $range[1] >= $today) return 0;
        self::ensure();
        $pdo = Database::pdo();
        $n = 0;
        foreach (self::quarter($q) as $uid => $b) {
            if (!$b['passed']) continue;
            if (self::issueOne($pdo, (int) $uid, $q, $b) !== null) $n++;
        }
        if ($n) AdminAudit::log('meetings', 'commitment_certificates', 'quarter:' . $q, $n . ' certificates issued', null, 'system (cron)');
        return $n;
    }

    /** Issue one member's certificate for a quarter, unless they have it. Returns the serial, or null. */
    private static function issueOne(PDO $pdo, int $uid, string $q, array $b): ?string
    {
        $have = $pdo->prepare('SELECT 1 FROM commitment_certificates WHERE user_id = ? AND quarter = ?');
        $have->execute([$uid, $q]);
        if ($have->fetchColumn()) return null;
        $serial = 'AVC-' . strtoupper(bin2hex(random_bytes(5))) . '-' . str_replace('-', '', $q);
        $pdo->prepare('INSERT INTO commitment_certificates (user_id, quarter, serial, commitment_pct, cpi, detail, status, issued_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$uid, $q, $serial, (int) round($b['commitment_pct']), $b['cpi'], json_encode($b), 'valid', gmdate('Y-m-d H:i:s')]);
        if (class_exists('Notifications')) {
            try { Notifications::push($uid, 'certificate', 'Your ' . $q . ' commitment certificate', 'Commitment ' . round($b['commitment_pct']) . '%, CPI ' . $b['cpi'] . '.', '/certificates/commitment.php?serial=' . rawurlencode($serial), 'commit_cert_' . $q); }
            catch (Throwable $e) { /* a missed notice is not worth a failed issue */ }
        }
        return $serial;
    }

    /**
     * A member's own standing: this quarter so far, the last one, and their certificates.
     * @return array{current:array, previous:array, certificates:list<array>, may_issue:bool}
     */
    public static function standing(int $uid, string $today): array
    {
        self::ensure();
        $cur = self::quarterOf($today); $prev = self::previousQuarter($today);
        $one = static function (string $q) use ($uid): array {
            $b = self::quarter($q)[$uid] ?? null;
            return ['quarter' => $q, 'has' => $b !== null && $b['commitment_pct'] !== null, 'cpi' => (int) ($b['cpi'] ?? 0), 'commitment_pct' => $b['commitment_pct'] ?? null,
                'tier' => self::tier((int) ($b['cpi'] ?? 0)), 'passed' => (bool) ($b['passed'] ?? false),
                'attendance_points' => (int) ($b['attendance_points'] ?? 0), 'delivery_points' => (int) ($b['delivery_points'] ?? 0),
                'meetings' => ($b['meetings']['attended'] ?? 0) + ($b['coi']['attended'] ?? 0), 'meetings_expected' => ($b['meetings']['expected'] ?? 0) + ($b['coi']['expected'] ?? 0),
                'tasks' => (int) ($b['tasks']['kept'] ?? 0), 'tasks_due' => (int) ($b['tasks']['due'] ?? 0)];
        };
        $certs = self::certificatesFor($uid);
        $previous = $one($prev);
        $mayIssue = $previous['passed'] && !in_array($prev, array_column($certs, 'quarter'), true);
        return ['current' => $one($cur), 'previous' => $previous, 'certificates' => $certs, 'may_issue' => $mayIssue, 'pass' => self::CPI_PASS];
    }

    /** @return list<array{quarter:string, serial:string, cpi:int, commitment_pct:int, tier:string, issued_at:string}> newest first, valid only */
    public static function certificatesFor(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT quarter, serial, cpi, commitment_pct, issued_at FROM commitment_certificates WHERE user_id = ? AND status = 'valid' ORDER BY quarter DESC");
        $st->execute([$uid]);
        return array_map(static fn($r) => ['quarter' => (string) $r['quarter'], 'serial' => (string) $r['serial'], 'cpi' => (int) $r['cpi'], 'commitment_pct' => (int) $r['commitment_pct'],
            'tier' => self::tier((int) $r['cpi']), 'issued_at' => substr((string) $r['issued_at'], 0, 10)], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * A member who qualified issues their own certificate for the quarter that has just
     * ended, without waiting for the cron. Their own account only; the record decides.
     */
    public static function issueOwn(int $uid, string $email, string $today): array
    {
        self::ensure();
        if ($uid <= 0) return ['ok' => false, 'code' => 'auth', 'error' => 'Please sign in.'];
        $q = self::previousQuarter($today);
        $b = self::quarter($q)[$uid] ?? null;
        if (!$b || !$b['passed']) return ['ok' => false, 'code' => 'not_qualified', 'error' => 'Your ' . str_replace('-', ' ', $q) . ' CPI is below ' . self::CPI_PASS . ', so there is no certificate for it.'];
        $serial = self::issueOne(Database::pdo(), $uid, $q, $b);
        if ($serial === null) return ['ok' => false, 'code' => 'exists', 'error' => 'You already have your ' . str_replace('-', ' ', $q) . ' certificate.'];
        AdminAudit::log('meetings', 'commitment_certificate_self', 'user:' . $uid, 'Issued their own ' . $q . ' certificate (CPI ' . $b['cpi'] . ')', null, strtolower(trim($email)));
        return ['ok' => true, 'serial' => $serial, 'quarter' => $q];
    }

    public static function certificate(string $serial): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT c.*, u.name FROM commitment_certificates c LEFT JOIN lms_users u ON u.id = c.user_id WHERE c.serial = ?');
        $st->execute([$serial]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
