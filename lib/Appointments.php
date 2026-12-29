<?php
/**
 * lib/Appointments.php — who holds which appointment, on what, and who they report to (ADR 0060).
 *
 * The people spine's one record of a person's place in the organisation. Before
 * this a "role" lived in six places (the account's role, work roles on the
 * profile, a volunteer placement's type, a team's lead/secretary, an office on
 * the People page, NGG's roles) and none of them said who a person answers to,
 * since when, or until when. An appointment does:
 *
 *   person × department × project (0 = organisation-wide) × title
 *   × kind × reports to × duties × starts / planned end
 *
 * A person holds as many appointments as they serve in (a photographer on Africa
 * GATES and a documentation officer on STS are two rows under one person).
 *
 * Rules:
 *   · Nobody appoints, changes or ends their own appointment (own record).
 *   · An appointment that carries authority over others (AUTHORITY: a lead or a
 *     coordinator) is kept for a second admin when the Studio role is bound
 *     (admin/api.php asks Approvals first; Approvals::runHeld runs it).
 *   · Nobody reports to themselves, and a reporting line never loops back.
 *   · Ended, never deleted: the history is a person's record of service.
 *   · Every change is audited, with the old and new values.
 *
 * Volunteer placements (lib/VolunteerProjects) are not moved by hand: the daily
 * sync (syncPlacements, from the cron and the Studio) keeps one appointment per
 * active placement, marked source "placement:<id>", and ends it when the
 * placement ends. The placement screens keep working while everything that
 * needs "who does what" reads appointments.
 */
declare(strict_types=1);

final class Appointments
{
    /** The organisation's major functions (framework §8.1 A). Keys are stored. */
    public const DEPARTMENTS = [
        'administration' => 'Administration & governance',
        'finance'        => 'Finance, procurement & logistics',
        'communications' => 'Media & communications',
        'community'      => 'Community engagement & field operations',
        'education'      => 'Education, mentorship & development',
        'technology'     => 'Technology & digital innovation',
        'partnerships'   => 'Partnerships, grants & fundraising',
        'projects'       => 'Project management',
        'research'       => 'Research, strategy & impact',
        'programmes'     => 'Specialised programmes',
    ];

    /** What kind of appointment it is. */
    public const KINDS = [
        'lead'        => 'Lead (department or project)',
        'coordinator' => 'Coordinator',
        'officer'     => 'Officer',
        'mentor'      => 'Mentor',
        'instructor'  => 'Instructor / facilitator',
        'volunteer'   => 'Volunteer',
    ];

    /** Kinds that carry authority over other people: a second admin approves them. */
    public const AUTHORITY = ['lead', 'coordinator'];

    /** A volunteer placement's type → the department and kind of its appointment. */
    public const PLACEMENT_MAP = [
        'coordinator' => ['projects', 'coordinator'],
        'mentor'      => ['education', 'mentor'],
        'facilitator' => ['education', 'instructor'],
        'operations'  => ['administration', 'officer'],
        'events'      => ['finance', 'volunteer'],
        'media'       => ['communications', 'volunteer'],
        'outreach'    => ['community', 'volunteer'],
        'tech'        => ['technology', 'volunteer'],
        'fundraising' => ['partnerships', 'volunteer'],
        'general'     => ['community', 'volunteer'],
    ];

    public const TITLE_MAX = 120;
    public const DUTIES_MAX = 1000;
    public const REASON_MAX = 300;
    public const DELIVERABLES_MAX = 1000;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        require_once AV_ROOT . '/lib/Migrations.php';
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0032_people_spine.main.sql');
        /* 0033: the role it names, what it should deliver, when it is reviewed (framework §8.3) */
        foreach (['role_key' => "VARCHAR(40) NOT NULL DEFAULT ''", 'deliverables' => "VARCHAR(1000) NOT NULL DEFAULT ''", 'review_on' => "VARCHAR(10) NOT NULL DEFAULT ''"] as $c => $decl) {
            if (!Database::columnExists('appointments', $c)) Database::execSchema(Database::pdo(), "ALTER TABLE appointments ADD COLUMN $c $decl");
        }
    }

    public static function carriesAuthority(string $kind): bool { return in_array($kind, self::AUTHORITY, true); }

    /** The kind an appointment request will have once its role fills the gaps: what decides whether it is held for a second admin. */
    public static function kindOf(array $in): string
    {
        $k = trim((string) ($in['kind'] ?? ''));
        return $k !== '' ? $k : (string) (RoleDirectory::get(trim((string) ($in['role_key'] ?? '')))['kind'] ?? 'volunteer');
    }

    /* ══ Reading ═════════════════════════════════════════════════════════ */

    public static function find(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM appointments WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::shape($r) : null;
    }

    /** A person's appointments, current first; ended ones too when asked. */
    public static function forUser(int $uid, bool $withEnded = false): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM appointments WHERE user_id = ?' . ($withEnded ? '' : " AND status = 'active'")
            . " ORDER BY CASE status WHEN 'active' THEN 0 ELSE 1 END, starts_on DESC, id DESC");
        $st->execute([$uid]);
        return array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** The people who report to $uid now. */
    public static function reportsOf(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM appointments WHERE reports_to = ? AND status = 'active' ORDER BY department, title");
        $st->execute([$uid]);
        return array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Who holds an appointment in a department and/or on a project now (for routing tasks and notices). */
    public static function holders(string $department = '', int $projectId = -1, array $kinds = []): array
    {
        self::ensure();
        $w = ["status = 'active'"]; $a = [];
        if ($department !== '') { $w[] = 'department = ?'; $a[] = $department; }
        if ($projectId >= 0) { $w[] = 'project_id = ?'; $a[] = $projectId; }
        if ($kinds) { $w[] = 'kind IN (' . implode(',', array_fill(0, count($kinds), '?')) . ')'; array_push($a, ...array_values($kinds)); }
        $st = Database::pdo()->prepare('SELECT DISTINCT user_id FROM appointments WHERE ' . implode(' AND ', $w));
        $st->execute($a);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /** The Studio list: filters department, project_id, status (active|ended|all), q (name or title). */
    public static function list(array $f = [], int $limit = 400): array
    {
        self::ensure();
        $w = []; $a = [];
        $status = (string) ($f['status'] ?? 'active');
        if ($status === 'active' || $status === 'ended') { $w[] = 'a.status = ?'; $a[] = $status; }
        if (isset(self::DEPARTMENTS[(string) ($f['department'] ?? '')])) { $w[] = 'a.department = ?'; $a[] = (string) $f['department']; }
        if ((string) ($f['project_id'] ?? '') !== '' && (int) $f['project_id'] >= 0) { $w[] = 'a.project_id = ?'; $a[] = (int) $f['project_id']; }
        if (!empty($f['no_supervisor'])) $w[] = 'a.reports_to = 0';
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') { $w[] = '(u.name LIKE ? OR a.title LIKE ? OR u.email LIKE ?)'; $like = '%' . $q . '%'; array_push($a, $like, $like, $like); }
        $st = Database::pdo()->prepare('SELECT a.* FROM appointments a LEFT JOIN lms_users u ON u.id = a.user_id'
            . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY a.department, a.project_id, u.name LIMIT ' . max(1, min(2000, $limit)));
        $st->execute($a);
        return array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Numbers for the Studio: active appointments per department, and how many have nobody to report to. */
    public static function counts(): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $by = array_fill_keys(array_keys(self::DEPARTMENTS), 0);
        foreach ($pdo->query("SELECT department, COUNT(*) AS n FROM appointments WHERE status = 'active' GROUP BY department")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            if (isset($by[$r['department']])) $by[$r['department']] = (int) $r['n'];
        }
        return [
            'by_department' => $by,
            'active' => array_sum($by),
            'people' => (int) $pdo->query("SELECT COUNT(DISTINCT user_id) FROM appointments WHERE status = 'active'")->fetchColumn(),
            'no_supervisor' => (int) $pdo->query("SELECT COUNT(*) FROM appointments WHERE status = 'active' AND reports_to = 0")->fetchColumn(),
        ];
    }

    /* ══ Writing ═════════════════════════════════════════════════════════ */

    /**
     * Appoint somebody. $in: user_id, department, project_id, title, kind, reports_to,
     * duties, starts_on, ends_on. $actorUid is the Studio user's own member id (0 if none).
     */
    public static function appoint(array $in, string $actor, int $actorUid = 0, string $source = 'studio'): array
    {
        self::ensure();
        $c = self::clean($in);
        if (isset($c['error'])) return self::no('invalid', $c['error']);
        if ($actorUid > 0 && $c['user_id'] === $actorUid && !AdminRoles::alone($actorUid, 'people', 'Appointed themselves: ' . (string) ($c['title'] ?? ''), 'user:' . $actorUid)) return self::no('own_record', 'Somebody else appoints you.');
        $who = self::user($c['user_id']);
        if (!$who) return self::no('not_found', 'Choose a member from the list.');
        if (($err = self::checkBoss($c['user_id'], $c['reports_to'])) !== null) return self::no('invalid', $err);
        $pdo = Database::pdo();
        $dup = $pdo->prepare("SELECT id FROM appointments WHERE user_id = ? AND department = ? AND project_id = ? AND LOWER(title) = LOWER(?) AND status = 'active'");
        $dup->execute([$c['user_id'], $c['department'], $c['project_id'], $c['title']]);
        if ($dup->fetchColumn()) return self::no('duplicate', $who['name'] . ' already holds this appointment.');
        $now = self::now();
        $pdo->prepare('INSERT INTO appointments (user_id, department, project_id, title, kind, reports_to, duties, starts_on, ends_on, status, source, appointed_by, created_at, updated_at, role_key, deliverables, review_on)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$c['user_id'], $c['department'], $c['project_id'], $c['title'], $c['kind'], $c['reports_to'], $c['duties'],
                       $c['starts_on'], $c['ends_on'], 'active', mb_substr($source, 0, 40), mb_substr($actor, 0, 191), $now, $now,
                       $c['role_key'], $c['deliverables'], $c['review_on']]);
        $id = (int) $pdo->lastInsertId();
        $a = self::find($id);
        AdminAudit::log('people', 'appoint', 'appointment:' . $id, 'Appointed ' . $who['name'] . ' as ' . self::describe($a), null, $actor,
            AdminAudit::changes([], array_intersect_key($a, array_flip(['role_key', 'department', 'project_id', 'title', 'kind', 'reports_to', 'starts_on', 'ends_on', 'deliverables', 'review_on']))));
        if ($source === 'studio' && class_exists('Notifications')) {
            try { Notifications::push($c['user_id'], 'appointment', 'You have a new appointment', 'You are now ' . self::describe($a) . '. See it under Membership.', '/portal/#membership', 'appt:' . $id); }
            catch (Throwable $e) { error_log('[appointments] notify: ' . $e->getMessage()); }
        }
        return ['ok' => true, 'id' => $id, 'appointment' => $a];
    }

    /** Change who they report to, the duties, the title or the planned end. */
    public static function change(int $id, array $patch, string $actor, int $actorUid = 0): array
    {
        $a = self::find($id);
        if (!$a) return self::no('not_found', 'No such appointment.');
        if ($a['status'] !== 'active') return self::no('ended', 'This appointment has ended. Make a new one instead.');
        if ($actorUid > 0 && $a['user_id'] === $actorUid && !AdminRoles::alone($actorUid, 'people', 'Changed their own appointment', 'appointment:' . $id)) return self::no('own_record', 'Somebody else changes your own appointment.');
        $next = ['title' => $a['title'], 'reports_to' => $a['reports_to'], 'duties' => $a['duties'], 'ends_on' => $a['ends_on'],
                 'deliverables' => $a['deliverables'], 'review_on' => $a['review_on']];
        foreach (array_keys($next) as $k) if (array_key_exists($k, $patch)) $next[$k] = $patch[$k];
        $c = self::clean(['user_id' => $a['user_id'], 'department' => $a['department'], 'project_id' => $a['project_id'], 'kind' => $a['kind'],
                          'starts_on' => $a['starts_on'], 'role_key' => $a['role_key']] + $next);
        if (isset($c['error'])) return self::no('invalid', $c['error']);
        if (($err = self::checkBoss($a['user_id'], $c['reports_to'])) !== null) return self::no('invalid', $err);
        $old = array_intersect_key($a, $next);
        $new = array_intersect_key($c, $next);
        if ($old == $new) return ['ok' => true, 'unchanged' => true, 'appointment' => $a];
        Database::pdo()->prepare('UPDATE appointments SET title = ?, reports_to = ?, duties = ?, ends_on = ?, deliverables = ?, review_on = ?, updated_at = ? WHERE id = ?')
            ->execute([$c['title'], $c['reports_to'], $c['duties'], $c['ends_on'], $c['deliverables'], $c['review_on'], self::now(), $id]);
        AdminAudit::log('people', 'appointment_change', 'appointment:' . $id, 'Changed ' . $a['name'] . '’s appointment (' . $a['title'] . ')', null, $actor, AdminAudit::changes($old, $new));
        return ['ok' => true, 'appointment' => self::find($id)];
    }

    /** End an appointment, with a reason. It stays in the person's history. */
    public static function end(int $id, string $reason, string $actor, int $actorUid = 0, string $day = ''): array
    {
        $a = self::find($id);
        if (!$a) return self::no('not_found', 'No such appointment.');
        if ($a['status'] !== 'active') return ['ok' => true, 'unchanged' => true, 'appointment' => $a];
        if ($actorUid > 0 && $a['user_id'] === $actorUid && !AdminRoles::alone($actorUid, 'people', 'Ended their own appointment', 'appointment:' . $id)) return self::no('own_record', 'Somebody else ends your own appointment.');
        $reason = self::flat($reason, self::REASON_MAX + 1);
        if (mb_strlen($reason) < 5) return self::no('invalid', 'Say why it ends (a few words), for the record.');
        if (mb_strlen($reason) > self::REASON_MAX) return self::no('invalid', 'Keep the reason under ' . self::REASON_MAX . ' characters.');
        $day = self::date($day) ?? self::today();
        Database::pdo()->prepare("UPDATE appointments SET status = 'ended', ended_on = ?, end_reason = ?, updated_at = ? WHERE id = ?")
            ->execute([$day, $reason, self::now(), $id]);
        AdminAudit::log('people', 'appointment_end', 'appointment:' . $id, 'Ended ' . $a['name'] . '’s appointment as ' . self::describe($a) . ': ' . $reason, null, $actor,
            AdminAudit::changes(['status' => 'active'], ['status' => 'ended']));
        return ['ok' => true, 'appointment' => self::find($id)];
    }

    /**
     * Keep one appointment per active volunteer placement, and end the ones whose
     * placement has ended. Dry run unless $apply. Idempotent: the source key is the placement.
     */
    public static function syncPlacements(bool $apply, string $actor = 'system:placements'): array
    {
        self::ensure();
        $pdo = Database::pdo();
        if (!Database::tableExists('vol_assignments') || !Database::tableExists('vol_projects')) return ['ok' => true, 'add' => [], 'end' => [], 'applied' => $apply];
        $have = [];
        /* Newest last, so a placement's latest appointment is the one kept. */
        foreach ($pdo->query("SELECT id, source, status, updated_at FROM appointments WHERE source LIKE 'placement:%' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $have[(string) $r['source']] = $r;
        $add = []; $end = [];
        $rows = $pdo->query("SELECT a.id, a.user_id, a.project_id, a.type, a.since, a.status, p.name AS project FROM vol_assignments a JOIN vol_projects p ON p.id = a.project_id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $r) {
            $key = 'placement:' . (int) $r['id'];
            $h = $have[$key] ?? null;
            if ($r['status'] === 'active' && (!$h || $h['status'] !== 'active')) {
                /* The placement row is reused when somebody is placed on the same project again
                   (one row per person and project). Its role comes back only if the placement
                   started again after the role ended; a role ended by hand while the placement
                   ran on stays ended. */
                if ($h && (string) $r['since'] <= (string) $h['updated_at']) continue;   // both UTC 'Y-m-d H:i:s'
                [$dept, $kind] = self::PLACEMENT_MAP[(string) $r['type']] ?? self::PLACEMENT_MAP['general'];
                $label = class_exists('VolunteerProjects') ? VolunteerProjects::typeLabel((string) $r['type']) : ucfirst((string) $r['type']);
                $add[] = ['user_id' => (int) $r['user_id'], 'department' => $dept, 'project_id' => (int) $r['project_id'], 'kind' => $kind,
                          'title' => mb_substr($label . ', ' . $r['project'], 0, self::TITLE_MAX), 'starts_on' => self::date(substr((string) $r['since'], 0, 10)) ?? self::today(),
                          'source' => $key];
            } elseif ($r['status'] !== 'active' && $h && $h['status'] === 'active') {
                $end[] = ['id' => (int) $h['id'], 'source' => $key];
            }
        }
        if ($apply) {
            foreach ($add as $x) {
                $src = $x['source']; unset($x['source']);
                $r = self::appoint($x, $actor, 0, $src);
                if (!$r['ok']) error_log('[appointments] sync ' . $src . ': ' . $r['error']);
            }
            foreach ($end as $x) self::end($x['id'], 'The volunteer placement ended.', $actor);
        }
        return ['ok' => true, 'add' => $add, 'end' => $end, 'applied' => $apply];
    }

    /* ══ Helpers ═════════════════════════════════════════════════════════ */

    /** One line: "Media Documentation Officer, Media & communications, on STS". */
    /**
     * Appointments whose review date has come (framework §8.3: performance review
     * arrangements). Whoever they report to is told once per review date, or,
     * with nobody above them, the person. Returns how many were told.
     */
    public static function remindReviews(string $today): int
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM appointments WHERE status = 'active' AND review_on <> '' AND review_on <= ?");
        $st->execute([$today]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $a = self::shape($r);
            $to = $a['reports_to'] > 0 ? $a['reports_to'] : $a['user_id'];
            $body = $to === $a['user_id']
                ? 'Your appointment as ' . self::describe($a) . ' is due its review (' . $a['review_on'] . '). Ask whoever appointed you to set a time.'
                : $a['name'] . '’s appointment as ' . self::describe($a) . ' is due its review (' . $a['review_on'] . '): what was delivered against what was expected.';
            if (class_exists('Notifications') && Notifications::push($to, 'appointment', 'Appointment review due', $body, '/portal/#membership', 'appt-review:' . $a['id'] . ':' . $a['review_on']) > 0) $n++;
        }
        return $n;
    }

    public static function describe(?array $a): string
    {
        if (!$a) return '';
        return $a['title'] . ' (' . $a['department_label'] . ($a['project_id'] > 0 ? ', ' . $a['project_name'] : '') . ')';
    }

    /** Null when $boss may be $uid's supervisor; else why not. */
    private static function checkBoss(int $uid, int $boss): ?string
    {
        if ($boss === 0) return null;
        if ($boss === $uid) return 'Nobody reports to themselves.';
        if (!self::user($boss)) return 'Choose the supervisor from the list.';
        /* Walk up from the supervisor: if the line reaches this person, it loops. */
        $seen = [$boss => true]; $at = $boss;
        $st = Database::pdo()->prepare("SELECT DISTINCT reports_to FROM appointments WHERE user_id = ? AND status = 'active' AND reports_to > 0");
        for ($i = 0; $i < 50; $i++) {
            $st->execute([$at]);
            $ups = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
            if (!$ups) return null;
            if (in_array($uid, $ups, true)) return 'That reporting line would loop: the supervisor already reports, through others, to this person.';
            $next = null;
            foreach ($ups as $u) if (!isset($seen[$u])) { $seen[$u] = true; $next = $u; }
            if ($next === null) return null;
            $at = $next;
        }
        return null;
    }

    /** The clean appointment, or ['error' => …]. */
    private static function clean(array $in): array
    {
        $uid = (int) ($in['user_id'] ?? 0);
        /* A role from the directory fills what the form left empty: its department, kind, title and duties. */
        $roleKey = trim((string) ($in['role_key'] ?? ''));
        if ($roleKey !== '' && !RoleDirectory::has($roleKey)) return ['error' => 'Choose a role from the directory, or leave it empty.'];
        $role = $roleKey !== '' ? RoleDirectory::get($roleKey) : null;
        $pick = static fn(string $k, string $fallback) => trim((string) ($in[$k] ?? '')) !== '' ? (string) $in[$k] : $fallback;
        $dept = $pick('department', $role['department'] ?? '');
        $kind = $pick('kind', $role['kind'] ?? 'volunteer');
        $pid = (int) ($in['project_id'] ?? 0);
        $title = self::flat($pick('title', $role['title'] ?? ''), self::TITLE_MAX + 1);
        $duties = self::flat($pick('duties', $role['duties'] ?? ''), self::DUTIES_MAX + 1);
        $deliverables = self::flat((string) ($in['deliverables'] ?? ''), self::DELIVERABLES_MAX + 1);
        $reviewRaw = trim((string) ($in['review_on'] ?? ''));
        $review = $reviewRaw === '' ? '' : self::date($reviewRaw);
        $start = trim((string) ($in['starts_on'] ?? '')) === '' ? self::today() : self::date((string) $in['starts_on']);
        $endRaw = trim((string) ($in['ends_on'] ?? ''));
        $end = $endRaw === '' ? '' : self::date($endRaw);
        if ($uid <= 0) return ['error' => 'Choose who is being appointed.'];
        if (!isset(self::DEPARTMENTS[$dept])) return ['error' => 'Choose a department from the list.'];
        if (!isset(self::KINDS[$kind])) return ['error' => 'Choose a kind of appointment from the list.'];
        if ($pid < 0 || ($pid > 0 && !self::projectName($pid))) return ['error' => 'Choose a project from the list, or organisation-wide.'];
        if (mb_strlen($title) < 3) return ['error' => 'Give the appointment a title, e.g. "Media Documentation Officer".'];
        if (mb_strlen($title) > self::TITLE_MAX) return ['error' => 'Keep the title under ' . self::TITLE_MAX . ' characters.'];
        if (mb_strlen($duties) > self::DUTIES_MAX) return ['error' => 'Keep the duties under ' . number_format(self::DUTIES_MAX) . ' characters.'];
        if ($start === null) return ['error' => 'The start date is not a date.'];
        if ($end === null) return ['error' => 'The planned end is not a date.'];
        if ($end !== '' && $end < $start) return ['error' => 'The planned end is before the start.'];
        if (mb_strlen($deliverables) > self::DELIVERABLES_MAX) return ['error' => 'Keep the deliverables under ' . number_format(self::DELIVERABLES_MAX) . ' characters.'];
        if ($review === null) return ['error' => 'The review date is not a date.'];
        if ($review !== '' && $review < $start) return ['error' => 'The review date is before the start.'];
        return ['user_id' => $uid, 'department' => $dept, 'project_id' => $pid, 'title' => $title, 'kind' => $kind,
                'reports_to' => max(0, (int) ($in['reports_to'] ?? 0)), 'duties' => $duties, 'starts_on' => $start, 'ends_on' => $end,
                'role_key' => $roleKey, 'deliverables' => $deliverables, 'review_on' => $review];
    }

    private static function shape(array $r): array
    {
        $uid = (int) $r['user_id']; $boss = (int) $r['reports_to']; $pid = (int) $r['project_id'];
        $u = self::user($uid); $b = $boss ? self::user($boss) : null;
        $today = self::today();
        return [
            'id' => (int) $r['id'], 'user_id' => $uid, 'name' => (string) ($u['name'] ?? 'Unknown member'), 'email' => (string) ($u['email'] ?? ''),
            'department' => (string) $r['department'], 'department_label' => self::DEPARTMENTS[(string) $r['department']] ?? (string) $r['department'],
            'project_id' => $pid, 'project_name' => $pid > 0 ? (self::projectName($pid) ?? 'A project') : 'Organisation-wide',
            'title' => (string) $r['title'], 'kind' => (string) $r['kind'], 'kind_label' => self::KINDS[(string) $r['kind']] ?? (string) $r['kind'],
            'authority' => self::carriesAuthority((string) $r['kind']),
            'reports_to' => $boss, 'reports_to_name' => $b ? (string) $b['name'] : '',
            'duties' => (string) $r['duties'], 'starts_on' => (string) $r['starts_on'], 'ends_on' => (string) $r['ends_on'],
            'status' => (string) $r['status'], 'ended_on' => (string) $r['ended_on'], 'end_reason' => (string) $r['end_reason'],
            'past_end' => (string) $r['status'] === 'active' && (string) $r['ends_on'] !== '' && (string) $r['ends_on'] < $today,
            'source' => (string) $r['source'], 'appointed_by' => (string) $r['appointed_by'], 'created_at' => (string) $r['created_at'],
            'role_key' => (string) ($r['role_key'] ?? ''), 'role_title' => (string) (RoleDirectory::get((string) ($r['role_key'] ?? ''))['title'] ?? ''),
            'deliverables' => (string) ($r['deliverables'] ?? ''), 'review_on' => (string) ($r['review_on'] ?? ''),
            'review_due' => (string) $r['status'] === 'active' && (string) ($r['review_on'] ?? '') !== '' && (string) $r['review_on'] <= $today,
        ];
    }

    /** @var array<int, array|null> */
    private static array $users = [];
    private static function user(int $id): ?array
    {
        if ($id <= 0) return null;
        if (!array_key_exists($id, self::$users)) {
            $st = Database::pdo()->prepare('SELECT id, name, email, status FROM lms_users WHERE id = ?');
            $st->execute([$id]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            self::$users[$id] = $r ? ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'email' => (string) $r['email'], 'status' => (string) $r['status']] : null;
        }
        return self::$users[$id];
    }

    private static function projectName(int $id): ?string
    {
        if (!Database::tableExists('vol_projects')) return null;
        $st = Database::pdo()->prepare('SELECT name FROM vol_projects WHERE id = ?');
        $st->execute([$id]);
        $n = $st->fetchColumn();
        return $n === false ? null : (string) $n;
    }

    private static function date(string $s): ?string
    {
        $s = trim($s);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return null;
        [$y, $m, $d] = array_map('intval', explode('-', $s));
        return checkdate($m, $d, $y) ? $s : null;
    }

    private static function today(): string { return class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d'); }
    private static function now(): string { return gmdate('Y-m-d H:i:s'); }
    private static function flat(string $s, int $max): string { return mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($s))), 0, $max); }
    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
