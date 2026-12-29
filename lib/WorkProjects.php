<?php
declare(strict_types=1);

/**
 * lib/WorkProjects.php — projects members run on Afrovanguard (ADR 0028).
 *
 * A project is a piece of work with a start and an end: an outreach, a workshop series,
 * a production. It may sit under one of Afrovanguard's expressions (Street-To-Stardom,
 * Techome… the vol_projects list), or stand on its own. Each has:
 *   people     who was involved: leads, who run it, and members, who took part. A member
 *              tagged here sees the project on their People profile (lib/PersonRecord.php,
 *              under the same rules as the rest of their record: shown only if they show
 *              their activity, never for anyone under 18);
 *   evidence   photos, PDFs and links that show the work was done;
 *   reports    written accounts; a lead publishes them;
 *   faces      people recognised in group photos (lib/FaceMatch.php), only for members
 *              who opted in, and only once a person confirms the match.
 *
 * Who may do what:
 *   - any org member or volunteer starts a project, and becomes its lead;
 *   - leads edit it, tag and untag people, publish reports and remove any evidence;
 *   - people involved add evidence and write reports, and remove their own;
 *   - anyone tagged may take themselves off ("I was not part of this"), but the last
 *     lead cannot leave a project without a lead;
 *   - archived projects are seen by their own people only.
 * Every write is in the audit trail (area 'projects'), and a person tagged is told.
 */
final class WorkProjects
{
    public const STATUSES = ['active' => 'Under way', 'completed' => 'Completed', 'archived' => 'Archived'];
    public const ROLES = ['lead' => 'Lead', 'member' => 'Took part'];
    /** At most this many people, and events, when staff add a project; the team adds the rest. */
    public const TEAM_MAX = 30;
    public const EVIDENCE_AT_ADD = 20;
    public const TYPES = ['solo' => 'Solo', 'collaborative' => 'Collaborative', 'general' => 'General'];
    public const TYPE_HELP = ['solo' => 'One member did it on their own.', 'collaborative' => 'A team, or partners from outside, worked on it together.',
                              'general' => 'Afrovanguard\'s own work, run by the organisation.'];
    public const EVENTS_AT_ADD = 20;
    public const KINDS = ['photo' => 'Photo', 'document' => 'Document', 'link' => 'Link'];
    public const PHOTO_MAX = 8 * 1024 * 1024;
    public const DOC_MAX = 10 * 1024 * 1024;
    public const EVIDENCE_MAX = 200;
    public const PHOTO_MIME = ['image/jpeg', 'image/png', 'image/webp'];

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        /* The tables are the migration's (0017), run again: it is idempotent, and the
           file is frozen once it has run, so the two can never drift apart. */
        require_once AV_ROOT . '/lib/Migrations.php';   // not in the bootstrap: tools/migrate.php's
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0017_work_projects_and_faces.main.sql');
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0018_face_enrolments_added_by.main.sql');
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0021_project_events_partners.main.sql');   // lib/ProjectActivity.php
        /* The project's type (migration 0030). */
        if (!Database::columnExists('work_projects', 'kind')) Database::execSchema(Database::pdo(), "ALTER TABLE work_projects ADD COLUMN kind VARCHAR(16) NOT NULL DEFAULT ''");
    }

    /**
     * The project's type: Solo (one member, alone), Collaborative (a team and/or partners
     * worked on it) or General (Afrovanguard's own work). Set when it is added; an older
     * project without one is Collaborative when more than one person or any partner is on
     * it, otherwise Solo.
     */
    public static function typeOf(PDO $pdo, array $p): string
    {
        $k = (string) ($p['kind'] ?? '');
        if (isset(self::TYPES[$k])) return $k;
        $pid = (int) ($p['id'] ?? 0);
        $n = $pdo->prepare('SELECT (SELECT COUNT(*) FROM work_project_people WHERE project_id = ?) + (SELECT COUNT(*) FROM work_project_partners WHERE project_id = ?)');
        $n->execute([$pid, $pid]);
        return (int) $n->fetchColumn() > 1 ? 'collaborative' : 'solo';
    }

    /**
     * Who may use projects: an org member, a volunteer, a vanguard in the
     * NextGen Vanguard programme, or a member of the Studio team. A vanguard's
     * account is often a learner record the office has not confirmed as a
     * member, and the programme's own work is exactly what projects record
     * (ADR 0058). Somebody declined as a member is refused even as a vanguard.
     */
    public static function allowed(array $u): bool
    {
        if (LmsAuth::isOrgMember($u) || (class_exists('Volunteers') && Volunteers::canOpenDashboard($u)) || self::staff($u)) return true;
        $id = (int) ($u['id'] ?? 0);
        if ($id <= 0 || (class_exists('MemberVerification') && MemberVerification::isDeclined($id))) return false;
        return class_exists('NgvMember') && NgvMember::isVanguard($id);
    }

    /**
     * On the Studio team (admin_users, an organisation address). A Studio
     * admin's own account is often not a member record, and that left them
     * unable to start a project anywhere: the Studio refuses one they would
     * lead (start it from your portal), and the portal refused them. Staff do
     * the organisation's work, so they run projects like members. Publishing
     * is unchanged: nobody decides a project they are on (PublicProjects).
     */
    public static function staff(array $u): bool
    {
        return class_exists('AdminRoles') && AdminRoles::roleForEmail((string) ($u['email'] ?? '')) !== '';
    }

    /* ══ Reading ══════════════════════════════════════════════════════════ */

    public static function get(PDO $pdo, int $id): ?array
    {
        self::ensure();
        $st = $pdo->prepare('SELECT * FROM work_projects WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** 'lead', 'member' or '' for somebody not involved. */
    public static function role(PDO $pdo, int $pid, int $uid): string
    {
        if ($uid <= 0) return '';
        self::ensure();
        $st = $pdo->prepare('SELECT role FROM work_project_people WHERE project_id = ? AND user_id = ?');
        $st->execute([$pid, $uid]);
        return (string) ($st->fetchColumn() ?: '');
    }

    /** The Afrovanguard expressions one may sit under: id => name. */
    public static function parents(): array
    {
        if (!class_exists('VolunteerProjects')) return [];
        $out = [];
        foreach (VolunteerProjects::projects(true) as $p) $out[(int) $p['id']] = (string) $p['name'];
        return $out;
    }

    /** Projects for the portal list: the member's own first, then the rest under way or done. */
    public static function listFor(PDO $pdo, int $uid): array
    {
        self::ensure();
        $st = $pdo->prepare("SELECT p.*, COALESCE(pp.role, '') AS my_role,
                (SELECT COUNT(*) FROM work_project_people x WHERE x.project_id = p.id) AS people,
                (SELECT COUNT(*) FROM work_project_evidence e WHERE e.project_id = p.id) AS evidence
            FROM work_projects p LEFT JOIN work_project_people pp ON pp.project_id = p.id AND pp.user_id = ?
            WHERE p.status <> 'archived' OR pp.user_id IS NOT NULL
            ORDER BY CASE WHEN pp.user_id IS NULL THEN 1 ELSE 0 END, p.updated_at DESC LIMIT 300");
        $st->execute([$uid]);
        $parents = self::parents();
        return array_map(static fn($r) => [
            'id' => (int) $r['id'], 'title' => (string) $r['title'], 'status' => (string) $r['status'],
            'status_label' => self::STATUSES[$r['status']] ?? '', 'parent' => $parents[(int) $r['parent_id']] ?? '',
            'starts_on' => (string) $r['starts_on'], 'ends_on' => (string) $r['ends_on'], 'my_role' => (string) $r['my_role'],
            'people' => (int) $r['people'], 'evidence' => (int) $r['evidence'],
            'type' => $t = self::typeOf($pdo, $r), 'type_label' => self::TYPES[$t],
        ], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * One project as the member sees it: the people, the evidence with the faces tagged in
     * each photo, and the reports. A face's suggested match is shown only to those who may
     * confirm it (who added the photo, and leads) and to the person suggested.
     */
    public static function detail(PDO $pdo, int $pid, int $uid): ?array
    {
        $p = self::get($pdo, $pid);
        if (!$p) return null;
        $me = self::role($pdo, $pid, $uid);
        if ($p['status'] === 'archived' && $me === '') return null;
        $lead = $me === 'lead';
        $st = $pdo->prepare('SELECT pp.user_id, pp.role, pp.source, u.name FROM work_project_people pp JOIN lms_users u ON u.id = pp.user_id
                             WHERE pp.project_id = ? ORDER BY CASE pp.role WHEN \'lead\' THEN 0 ELSE 1 END, u.name');
        $st->execute([$pid]);
        $people = array_map(static fn($r) => ['id' => (int) $r['user_id'], 'name' => (string) $r['name'], 'role' => (string) $r['role'],
            'role_label' => self::ROLES[$r['role']] ?? '', 'source' => (string) $r['source']], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        $names = array_column($people, 'name', 'id');
        $ev = $pdo->prepare('SELECT * FROM work_project_evidence WHERE project_id = ? ORDER BY id DESC');
        $ev->execute([$pid]);
        $evidence = [];
        foreach ($ev->fetchAll(PDO::FETCH_ASSOC) ?: [] as $e) {
            $mayDecide = $lead || (int) $e['uploaded_by'] === $uid;
            $faces = [];
            if ($e['kind'] === 'photo' && class_exists('FaceMatch')) {
                foreach (FaceMatch::faces($pdo, (int) $e['id']) as $f) {
                    $mine = (int) $f['person_id'] === $uid && $uid > 0;
                    $show = $f['status'] === 'confirmed' || ($f['status'] === 'suggested' && ($mayDecide || $mine));
                    $faces[] = ['id' => (int) $f['id'], 'box' => json_decode((string) $f['box'], true) ?: null, 'status' => $show ? (string) $f['status'] : 'unknown',
                        'person' => $show ? (int) $f['person_id'] : 0, 'name' => $show ? (string) ($names[(int) $f['person_id']] ?? FaceMatch::nameOf($pdo, (int) $f['person_id'])) : '',
                        'mine' => $show && $mine];
                }
            }
            $evidence[] = ['id' => (int) $e['id'], 'kind' => (string) $e['kind'], 'url' => (string) $e['url'], 'caption' => (string) $e['caption'],
                'by' => (string) ($names[(int) $e['uploaded_by']] ?? FaceMatch::nameOf($pdo, (int) $e['uploaded_by'])), 'analysed' => $e['analysed_at'] !== '',
                'may_remove' => $mayDecide, 'may_decide' => $mayDecide, 'faces' => $faces];
        }
        $rp = $pdo->prepare('SELECT * FROM work_project_reports WHERE project_id = ? ORDER BY COALESCE(NULLIF(period_on, \'\'), created_at) DESC, id DESC');
        $rp->execute([$pid]);
        $reports = [];
        foreach ($rp->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $mine = (int) $r['author_id'] === $uid;
            if ($r['status'] !== 'published' && !$mine && !$lead) continue;   // drafts: their author and the leads
            $reports[] = ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'body' => (string) $r['body'], 'period_on' => (string) $r['period_on'],
                'status' => (string) $r['status'], 'by' => (string) ($names[(int) $r['author_id']] ?? FaceMatch::nameOf($pdo, (int) $r['author_id'])),
                'may_edit' => $lead || ($mine && $r['status'] === 'draft'), 'may_publish' => $lead && $r['status'] !== 'published'];
        }
        $parents = self::parents();
        return [
            'id' => (int) $p['id'], 'title' => (string) $p['title'], 'summary' => (string) $p['summary'],
            'parent_id' => (int) $p['parent_id'], 'parent' => $parents[(int) $p['parent_id']] ?? '',
            'status' => (string) $p['status'], 'status_label' => self::STATUSES[$p['status']] ?? '',
            'type' => $t = self::typeOf($pdo, $p), 'type_label' => self::TYPES[$t], 'types' => self::TYPES,
            'starts_on' => (string) $p['starts_on'], 'ends_on' => (string) $p['ends_on'], 'location' => (string) $p['location'],
            'my_role' => $me, 'may_edit' => $lead, 'may_add' => $me !== '', 'people' => $people, 'evidence' => $evidence, 'reports' => $reports,
            'events' => ProjectActivity::events($pdo, $pid, $uid), 'partners' => ProjectActivity::partners($pdo, $pid, $uid),
            'timeline' => ProjectActivity::timeline($pdo, $pid), 'documentation' => ProjectActivity::documentation($pdo, $pid),
            'event_kinds' => ProjectActivity::EVENT_KINDS, 'partner_kinds' => ProjectActivity::PARTNER_KINDS,
        ];
    }

    /**
     * Projects somebody took part in, for their People profile: not archived, newest first.
     * @return list<array{title:string, parent:string, role:string, year:string, status:string}>
     */
    public static function involvedFor(PDO $pdo, int $uid, bool $publishedOnly = false): array
    {
        if ($uid <= 0 || !Database::tableExists('work_project_people')) return [];
        /* Anything a visitor can read (a profile, the impact page, the profile assistant) passes
           $publishedOnly: a project nobody has approved never shows on the live site (P50). */
        if ($publishedOnly) {
            if (!Database::tableExists('work_project_public')) return [];
            $pub = " AND EXISTS (SELECT 1 FROM work_project_public x WHERE x.project_id = p.id AND x.state = 'published')";
        } else $pub = '';
        $st = $pdo->prepare("SELECT p.id, p.title, p.parent_id, p.status, p.starts_on, p.created_at, pp.role,
                                    (SELECT COUNT(*) FROM work_project_people o WHERE o.project_id = p.id) AS people FROM work_project_people pp
                             JOIN work_projects p ON p.id = pp.project_id WHERE pp.user_id = ? AND p.status <> 'archived'$pub
                             ORDER BY COALESCE(NULLIF(p.starts_on, ''), p.created_at) DESC LIMIT 50");
        $st->execute([$uid]);
        $parents = self::parents();
        return array_map(static fn($r) => ['title' => (string) $r['title'], 'parent' => $parents[(int) $r['parent_id']] ?? '',
            'role' => self::ROLES[$r['role']] ?? '', 'year' => substr((string) ($r['starts_on'] ?: $r['created_at']), 0, 4),
            'date' => substr((string) ($r['starts_on'] ?: $r['created_at']), 0, 10),
            'status' => (string) $r['status'], 'how' => self::how((string) $r['role'], (int) $r['people']),
            'url' => $publishedOnly && class_exists('PublicProjects') ? PublicProjects::url((int) $r['id'], (string) $r['title']) : ''], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * How somebody took part (ADR 0029): did it alone (the only person on it), led it
     * (a lead, with others), or collaborated (took part with others).
     */
    public static function how(string $role, int $people): string
    {
        if ($people <= 1) return 'solo';
        return $role === 'lead' ? 'led' : 'collab';
    }

    /* ══ Writing ══════════════════════════════════════════════════════════ */

    /** What is wrong with a project as typed, or null. */
    public static function check(array $in): ?string
    {
        $t = self::clean((string) ($in['title'] ?? ''));
        if (mb_strlen($t) < 4 || mb_strlen($t) > 120) return 'Give the project a title of 4 to 120 characters.';
        if (mb_strlen(trim((string) ($in['summary'] ?? ''))) > 2000) return 'Keep the summary under 2,000 characters.';
        if (mb_strlen(self::clean((string) ($in['location'] ?? ''))) > 120) return 'Keep the place under 120 characters.';
        $parent = (int) ($in['parent_id'] ?? 0);
        if ($parent !== 0 && !isset(self::parents()[$parent])) return 'Choose one of Afrovanguard\'s expressions, or none.';
        foreach (['starts_on', 'ends_on'] as $k) {
            $d = (string) ($in[$k] ?? '');
            if ($d !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4)))) return 'Dates are YYYY-MM-DD.';
        }
        if (($in['starts_on'] ?? '') !== '' && ($in['ends_on'] ?? '') !== '' && $in['ends_on'] < $in['starts_on']) return 'The project cannot end before it starts.';
        if (isset($in['status']) && !isset(self::STATUSES[(string) $in['status']])) return 'Choose a status: under way, completed or archived.';
        if (isset($in['kind']) && (string) $in['kind'] !== '' && !isset(self::TYPES[(string) $in['kind']])) return 'Choose the type: Solo, Collaborative or General.';
        return null;
    }

    /** @return array{ok:bool, id?:int, code?:string, error?:string} */
    public static function create(PDO $pdo, int $uid, array $in): array
    {
        self::ensure();
        if ($uid <= 0) return self::no('auth', 'Please sign in.');
        if (($e = self::check($in)) !== null) return self::no('invalid', $e);
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO work_projects (title, summary, parent_id, status, starts_on, ends_on, location, kind, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([self::clean((string) $in['title']), self::text((string) ($in['summary'] ?? '')), (int) ($in['parent_id'] ?? 0), 'active',
                       (string) ($in['starts_on'] ?? ''), (string) ($in['ends_on'] ?? ''), self::clean((string) ($in['location'] ?? '')), (string) ($in['kind'] ?? ''), $uid, $now, $now]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO work_project_people (project_id, user_id, role, source, tagged_by, created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$id, $uid, 'lead', 'manual', $uid, $now]);
        self::audit('project_create', $id, 'Started the project "' . self::clean((string) $in['title']) . '"', $uid);
        return ['ok' => true, 'id' => $id];
    }

    /**
     * Staff add a project from the Studio and name its lead (a member or volunteer who
     * could have started it themselves). The lead is told and runs it from their portal;
     * publishing it still goes through PublicProjects. Own record: a member of staff who
     * would lead it starts it from their own portal, so that it is not theirs alone to
     * add and later decide.
     * @return array{ok:bool, id?:int, code?:string, error?:string}
     */
    public static function createFor(PDO $pdo, int $staffUid, int $leadUid, array $in): array
    {
        self::ensure();
        ProjectActivity::ensure();
        /* $staffUid 0 is the Studio's admin-token sign-in: allowed, and the audit trail names it (self::$actor). */
        $alone = AdminRoles::solo($staffUid); // the only Super Admin adds their own work from the Studio too (ADR 0068, 0153)
        if ($leadUid === $staffUid && !AdminRoles::alone($staffUid, 'projects', 'Added a project they lead', 'user:' . $staffUid)) return self::no('own_record', 'You would lead this one, so start it from your own portal (Work, then Projects).');
        $st = $pdo->prepare("SELECT * FROM lms_users WHERE id = ? AND status = 'active'");
        $st->execute([$leadUid]);
        $lead = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$lead) return self::no('invalid', 'Choose the lead: an active member or volunteer.');
        if (!self::allowed($lead)) return self::no('invalid', $lead['name'] . ' is not a member or volunteer yet, so they cannot lead a project.');
        if (($e = self::check($in)) !== null) return self::no('invalid', $e);
        /* Under way or completed: staff often record work that has already happened. Never archived. */
        $status = (string) ($in['status'] ?? 'active');
        if (!in_array($status, ['active', 'completed'], true)) return self::no('invalid', 'Choose whether the project is under way or completed.');
        if ($status === 'completed' && (string) ($in['ends_on'] ?? '') === '') return self::no('invalid', 'A completed project needs the date it ended.');
        if ($status === 'completed' && (string) $in['ends_on'] > gmdate('Y-m-d')) return self::no('invalid', 'A completed project cannot end in the future.');
        $type = (string) ($in['kind'] ?? '');
        if (!isset(self::TYPES[$type])) return self::no('invalid', 'Choose the type: Solo, Collaborative or General.');

        /* The rest of the record, all checked before anything is written: one bad row, nothing saved. */
        $team = [];
        foreach (array_slice(array_values(array_unique(array_map('intval', is_array($in['team'] ?? null) ? $in['team'] : []))), 0, self::TEAM_MAX + 1) as $tid) {
            if ($tid === $leadUid || $tid <= 0) continue;
            if ($tid === $staffUid && !($alone && AdminRoles::alone($staffUid, 'projects', 'Put themselves on a project they added', 'user:' . $staffUid))) return self::no('own_record', 'You cannot put yourself on a project you add. Ask the lead to tag you.');
            $st->execute([$tid]);
            $u = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$u || !self::allowed($u)) return self::no('invalid', 'Everyone on the team must be an active member or volunteer.');
            $team[$tid] = $u;
        }
        if (count($team) > self::TEAM_MAX) return self::no('invalid', 'Add at most ' . self::TEAM_MAX . ' people here; the lead can tag more.');
        $partners = []; $seen = [];
        foreach (array_values(is_array($in['partners'] ?? null) ? $in['partners'] : []) as $n => $row) {
            if (!is_array($row)) return self::no('invalid', 'Partner ' . ($n + 1) . ' is not filled in properly.');
            [$v, $err] = ProjectActivity::partnerInput($row);
            if ($err !== null) return self::no('invalid', 'Partner ' . ($n + 1) . ': ' . $err);
            if (isset($seen[mb_strtolower($v['name'])])) return self::no('invalid', $v['name'] . ' is listed twice.');
            $seen[mb_strtolower($v['name'])] = true;
            $partners[] = $v;
        }
        if (count($partners) > ProjectActivity::PARTNERS_MAX) return self::no('invalid', 'List at most ' . ProjectActivity::PARTNERS_MAX . ' partners.');
        $events = [];
        foreach (array_values(is_array($in['events'] ?? null) ? $in['events'] : []) as $n => $row) {
            if (!is_array($row)) return self::no('invalid', 'Event ' . ($n + 1) . ' is not filled in properly.');
            [$v, $err] = ProjectActivity::eventInput($row);
            if ($err !== null) return self::no('invalid', 'Event ' . ($n + 1) . ': ' . $err);
            if ($v['on_date'] > gmdate('Y-m-d')) return self::no('invalid', 'Event ' . ($n + 1) . ': record events that have happened; plan future ones in the portal.');
            $events[] = $v;
        }
        if (count($events) > self::EVENTS_AT_ADD) return self::no('invalid', 'Add at most ' . self::EVENTS_AT_ADD . ' events here; the team can add more.');
        /* The type says who did it, so it decides who may be on it. */
        if ($type === 'solo' && ($team || $partners)) return self::no('invalid', 'A solo project is one member\'s work on their own: take the team and partners off, or choose Collaborative.');
        if ($type === 'collaborative' && !$team && !$partners) return self::no('invalid', 'A collaborative project needs someone else on the team or a partner. Add one, or choose Solo.');
        $evidence = [];
        foreach (array_values(is_array($in['evidence'] ?? null) ? $in['evidence'] : []) as $n => $row) {
            if (!is_array($row)) return self::no('invalid', 'Evidence ' . ($n + 1) . ' is not filled in properly.');
            $ek = (string) ($row['kind'] ?? '');
            [$cap, $eurl, $err] = self::evidenceInput($ek, is_array($row['file'] ?? null) ? $row['file'] : null, (string) ($row['url'] ?? ''), (string) ($row['caption'] ?? ''));
            if ($err !== null) return self::no('invalid', 'Evidence ' . ($n + 1) . ': ' . $err);
            $evidence[] = ['kind' => $ek, 'caption' => $cap, 'url' => $eurl, 'file' => $row['file'] ?? null];
        }
        if (count($evidence) > self::EVIDENCE_AT_ADD) return self::no('invalid', 'Add at most ' . self::EVIDENCE_AT_ADD . ' pieces of evidence here; the team can add more.');
        /* Files are stored only once everything has passed; if one cannot be, nothing is saved. */
        foreach ($evidence as $n => $ev) {
            if ($ev['kind'] === 'link') continue;
            try { $evidence[$n]['url'] = self::storeEvidenceFile($ev['kind'], $ev['file']); }
            catch (Throwable $t) { error_log('[workprojects] createFor upload: ' . $t->getMessage()); return self::no('upload', 'Evidence ' . ($n + 1) . ' could not be stored. Nothing was added; try again.'); }
        }

        $now = gmdate('Y-m-d H:i:s');
        $title = self::clean((string) $in['title']);
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO work_projects (title, summary, parent_id, status, starts_on, ends_on, location, kind, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$title, self::text((string) ($in['summary'] ?? '')), (int) ($in['parent_id'] ?? 0), $status,
                           (string) ($in['starts_on'] ?? ''), (string) ($in['ends_on'] ?? ''), self::clean((string) ($in['location'] ?? '')), $type, $staffUid, $now, $now]);
            $id = (int) $pdo->lastInsertId();
            $person = $pdo->prepare('INSERT INTO work_project_people (project_id, user_id, role, source, tagged_by, created_at) VALUES (?,?,?,?,?,?)');
            $person->execute([$id, $leadUid, 'lead', 'manual', $staffUid, $now]);
            foreach ($team as $tid => $u) $person->execute([$id, $tid, 'member', 'manual', $staffUid, $now]);
            $ins = $pdo->prepare('INSERT INTO work_project_partners (project_id, name, kind, contribution, url, added_by, created_at) VALUES (?,?,?,?,?,?,?)');
            foreach ($partners as $v) $ins->execute([$id, ...array_values($v), $staffUid, $now]);
            $ins = $pdo->prepare('INSERT INTO work_project_events (project_id, title, kind, on_date, place, summary, attendance, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?)');
            foreach ($events as $v) $ins->execute([$id, ...array_values($v), $staffUid, $now]);
            /* Evidence is private until the lead asks to publish and chooses what the public sees (PublicProjects). */
            $ins = $pdo->prepare('INSERT INTO work_project_evidence (project_id, kind, url, caption, uploaded_by, created_at) VALUES (?,?,?,?,?,?)');
            foreach ($evidence as $ev) $ins->execute([$id, $ev['kind'], $ev['url'], $ev['caption'], $staffUid, $now]);
            $pdo->commit();
        } catch (Throwable $t) {
            $pdo->rollBack();
            error_log('[workprojects] createFor: ' . $t->getMessage());
            return self::no('failed', 'The project could not be saved. Nothing was added; try again.');
        }
        self::audit('project_create_staff', $id, 'Added the ' . strtolower(self::TYPES[$type]) . ' project "' . $title . '" from the Studio (' . self::STATUSES[$status] . '), led by ' . $lead['name']
            . ', with ' . count($team) . ' more on the team, ' . count($partners) . ' partner(s), ' . count($events) . ' event(s) and ' . count($evidence) . ' piece(s) of evidence', $staffUid);
        foreach ($evidence as $ev) self::audit('evidence_add', $id, 'Added a ' . strtolower(self::KINDS[$ev['kind']]) . ' to "' . $title . '"', $staffUid);
        foreach ($team as $u) self::audit('project_tag', $id, 'Tagged ' . $u['name'] . ' (' . self::ROLES['member'] . ') on "' . $title . '"', $staffUid);
        foreach ($partners as $v) self::audit('project_partner_add', $id, 'Listed ' . $v['name'] . ' as working with "' . $title . '"', $staffUid);
        foreach ($events as $v) self::audit('project_event_add', $id, 'Added the event "' . $v['title'] . '" (' . $v['on_date'] . ') to "' . $title . '"', $staffUid);
        if (class_exists('Notifications')) {
            try {
                Notifications::push($leadUid, 'project_tag', 'You lead a new project: ' . $title,
                    'Staff added it from the Studio and named you its lead. Check what they recorded, add photos, documents and reports, and ask to publish it when it is ready.',
                    '/portal/#projects', 'project_lead_' . $id);
                foreach ($team as $tid => $u) Notifications::push($tid, 'project_tag', 'You were tagged in a project: ' . $title,
                    'It now shows on your People profile, if you show your activity. Not right? Open the project and choose "I was not part of this".',
                    '/portal/#projects', 'project_tag_' . $id . '_' . $tid);
            } catch (Throwable $e) {}
        }
        if (class_exists('Events')) Events::emit('people.updated', ['at' => gmdate('c')]);
        return ['ok' => true, 'id' => $id];
    }

    /** Who could lead a project, by name: active members and volunteers only. */
    public static function findLeads(PDO $pdo, string $q): array
    {
        $out = [];
        foreach (self::findMembers($pdo, $q) as $m) {
            $st = $pdo->prepare('SELECT * FROM lms_users WHERE id = ?');
            $st->execute([$m['id']]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if ($u && self::allowed($u)) $out[] = $m;
        }
        return $out;
    }

    /** A lead edits the project. */
    public static function update(PDO $pdo, int $pid, int $uid, array $in): array
    {
        $p = self::get($pdo, $pid);
        if (!$p) return self::no('not_found', 'That project no longer exists.');
        if (self::role($pdo, $pid, $uid) !== 'lead') return self::no('not_lead', 'Only a lead of this project can change it.');
        $in += ['title' => $p['title'], 'status' => $p['status']];
        if (($e = self::check($in)) !== null) return self::no('invalid', $e);
        $new = ['title' => self::clean((string) $in['title']), 'summary' => self::text((string) ($in['summary'] ?? $p['summary'])),
                'parent_id' => (int) ($in['parent_id'] ?? $p['parent_id']), 'status' => (string) $in['status'],
                'starts_on' => (string) ($in['starts_on'] ?? $p['starts_on']), 'ends_on' => (string) ($in['ends_on'] ?? $p['ends_on']),
                'location' => self::clean((string) ($in['location'] ?? $p['location'])), 'kind' => (string) ($in['kind'] ?? $p['kind'] ?? '')];
        $pdo->prepare('UPDATE work_projects SET title = ?, summary = ?, parent_id = ?, status = ?, starts_on = ?, ends_on = ?, location = ?, kind = ?, updated_at = ? WHERE id = ?')
            ->execute([...array_values($new), gmdate('Y-m-d H:i:s'), $pid]);
        self::audit('project_edit', $pid, 'Edited the project "' . $new['title'] . '"', $uid, AdminAudit::changes(array_intersect_key($p, $new), $new));
        if ($new['status'] !== $p['status'] && class_exists('Events')) Events::emit('people.updated', ['at' => gmdate('c')]);
        return ['ok' => true];
    }

    /**
     * A lead tags somebody as involved ($role 'member' or 'lead'). They are told, and the
     * project shows on their profile. $source 'photo' when a confirmed face match did it.
     */
    public static function tag(PDO $pdo, int $pid, int $actor, int $target, string $role = 'member', string $source = 'manual'): array
    {
        $p = self::get($pdo, $pid);
        if (!$p) return self::no('not_found', 'That project no longer exists.');
        if (self::role($pdo, $pid, $actor) !== 'lead' && $source !== 'photo') return self::no('not_lead', 'Only a lead of this project can tag people.');
        if (!isset(self::ROLES[$role])) return self::no('invalid', 'Tag somebody as a lead or as taking part.');
        $u = self::member($pdo, $target);
        if (!$u) return self::no('invalid', 'That person is not an active member.');
        $had = self::role($pdo, $pid, $target);
        if ($had === $role || ($had === 'lead' && $source === 'photo')) return ['ok' => true, 'unchanged' => true];
        if ($had === 'lead' && $role === 'member' && self::leadCount($pdo, $pid) <= 1) return self::no('last_lead', 'A project needs a lead. Make somebody else a lead first.');
        if ($had !== '') $pdo->prepare('UPDATE work_project_people SET role = ? WHERE project_id = ? AND user_id = ?')->execute([$role, $pid, $target]);
        else $pdo->prepare('INSERT INTO work_project_people (project_id, user_id, role, source, tagged_by, created_at) VALUES (?,?,?,?,?,?)')
                ->execute([$pid, $target, $role, $source === 'photo' ? 'photo' : 'manual', $actor, gmdate('Y-m-d H:i:s')]);
        self::touch($pdo, $pid);
        self::audit('project_tag', $pid, ($had === '' ? 'Tagged ' : 'Changed the role of ') . $u['name'] . ' (' . self::ROLES[$role] . ') on "' . $p['title'] . '"', $actor);
        if ($had === '' && $target !== $actor && class_exists('Notifications')) {
            try {
                Notifications::push($target, 'project_tag', 'You were tagged in a project: ' . $p['title'],
                    'It now shows on your People profile, if you show your activity. Not right? Open the project and choose "I was not part of this".',
                    '/portal/#projects', 'project_tag_' . $pid . '_' . $target);
            } catch (Throwable $e) {}
        }
        if (class_exists('Events')) Events::emit('people.updated', ['at' => gmdate('c')]);
        return ['ok' => true];
    }

    /**
     * Take somebody off a project. A lead may take anyone off; anyone may take
     * themselves off. The last lead stays. Their confirmed tags in its photos go too.
     */
    public static function untag(PDO $pdo, int $pid, int $actor, int $target): array
    {
        $p = self::get($pdo, $pid);
        if (!$p) return self::no('not_found', 'That project no longer exists.');
        $had = self::role($pdo, $pid, $target);
        if ($had === '') return ['ok' => true, 'unchanged' => true];
        if ($actor !== $target && self::role($pdo, $pid, $actor) !== 'lead') return self::no('not_lead', 'Only a lead can take somebody else off a project.');
        if ($had === 'lead' && self::leadCount($pdo, $pid) <= 1) return self::no('last_lead', 'A project needs a lead. Make somebody else a lead first.');
        $pdo->prepare('DELETE FROM work_project_people WHERE project_id = ? AND user_id = ?')->execute([$pid, $target]);
        $pdo->prepare("UPDATE work_photo_faces SET status = 'unknown', person_id = 0 WHERE person_id = ? AND evidence_id IN (SELECT id FROM work_project_evidence WHERE project_id = ?)")
            ->execute([$target, $pid]);
        self::touch($pdo, $pid);
        self::audit('project_untag', $pid, ($actor === $target ? 'Took themselves off "' : 'Took ' . FaceMatch::nameOf($pdo, $target) . ' off "') . $p['title'] . '"', $actor);
        if (class_exists('Events')) Events::emit('people.updated', ['at' => gmdate('c')]);
        return ['ok' => true];
    }

    /**
     * Add evidence: a photo or PDF ($file is one $_FILES entry) or a link. People
     * involved only. The type is read from the bytes, never from the name.
     */
    public static function addEvidence(PDO $pdo, int $pid, int $uid, string $kind, ?array $file, string $url, string $caption): array
    {
        $p = self::get($pdo, $pid);
        if (!$p) return self::no('not_found', 'That project no longer exists.');
        if (self::role($pdo, $pid, $uid) === '') return self::no('not_involved', 'Only people involved in this project can add to it.');
        if ($p['status'] === 'archived') return self::no('archived', 'This project is archived.');
        [$caption, $url, $err] = self::evidenceInput($kind, $file, $url, $caption);
        if ($err !== null) return self::no('invalid', $err);
        $n = $pdo->prepare('SELECT COUNT(*) FROM work_project_evidence WHERE project_id = ?');
        $n->execute([$pid]);
        if ((int) $n->fetchColumn() >= self::EVIDENCE_MAX) return self::no('full', 'This project has ' . self::EVIDENCE_MAX . ' pieces of evidence, the most it holds.');
        if ($kind !== 'link') {
            try { $url = self::storeEvidenceFile($kind, $file); }
            catch (Throwable $e) { error_log('[projects] upload: ' . $e->getMessage()); return self::no('upload', 'The file could not be stored. Try again.'); }
        }
        $pdo->prepare('INSERT INTO work_project_evidence (project_id, kind, url, caption, uploaded_by, created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$pid, $kind, $url, $caption, $uid, gmdate('Y-m-d H:i:s')]);
        $eid = (int) $pdo->lastInsertId();
        self::touch($pdo, $pid);
        self::audit('evidence_add', $pid, 'Added a ' . strtolower(self::KINDS[$kind]) . ' to "' . $p['title'] . '"', $uid);
        /* A published record shows what is added to it, by default (ADR 0080). */
        if (class_exists('PublicProjects')) PublicProjects::showByDefault($pdo, $pid, $uid);
        return ['ok' => true, 'id' => $eid, 'url' => $url];
    }

    /**
     * A piece of evidence as given, checked but not stored: [caption, url (a link's), error or null].
     * One set of rules for the portal and the Studio's "Add a project".
     */
    public static function evidenceInput(string $kind, ?array $file, string $url, string $caption): array
    {
        $caption = self::clean($caption);
        if (!isset(self::KINDS[$kind])) return [$caption, '', 'Add a photo, a document or a link.'];
        if (mb_strlen($caption) > 300) return [$caption, '', 'Keep the caption under 300 characters.'];
        if ($kind === 'link') {
            $url = trim($url);
            if (strlen($url) > 500 || !preg_match('~^https://~i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) return [$caption, '', 'A link must be a full https:// address.'];
            return [$caption, $url, null];
        }
        if (!$file || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_file((string) ($file['tmp_name'] ?? ''))) return [$caption, '', 'Choose a file to upload.'];
        $tmp = (string) $file['tmp_name'];
        $mime = Storage::mime($tmp);
        $size = (int) filesize($tmp);
        if ($kind === 'photo' && (!in_array($mime, self::PHOTO_MIME, true) || $size > self::PHOTO_MAX)) return [$caption, '', 'A photo must be a JPEG, PNG or WebP of up to 8 MB.'];
        if ($kind === 'document' && ($mime !== 'application/pdf' || $size > self::DOC_MAX)) return [$caption, '', 'A document must be a PDF of up to 10 MB.'];
        return [$caption, '', null];
    }

    /** Store a checked photo or document; its URL. Throws when storage fails. */
    private static function storeEvidenceFile(string $kind, array $file): string
    {
        $put = Storage::put((string) $file['tmp_name'], (string) ($file['name'] ?? 'evidence'), $kind === 'photo' ? 'image' : 'document', 'projects');
        return (string) $put['url'];
    }

    /** Who added it, or a lead, removes evidence; its face tags go with it. */
    public static function removeEvidence(PDO $pdo, int $eid, int $uid): array
    {
        $e = self::evidence($pdo, $eid);
        if (!$e) return self::no('not_found', 'That evidence no longer exists.');
        if ((int) $e['uploaded_by'] !== $uid && self::role($pdo, (int) $e['project_id'], $uid) !== 'lead') return self::no('not_lead', 'Only whoever added it, or a lead, can remove it.');
        $pdo->prepare('DELETE FROM work_photo_faces WHERE evidence_id = ?')->execute([$eid]);
        $pdo->prepare('DELETE FROM work_project_evidence WHERE id = ?')->execute([$eid]);
        self::touch($pdo, (int) $e['project_id']);
        self::audit('evidence_remove', (int) $e['project_id'], 'Removed a ' . $e['kind'] . ' (' . $e['url'] . ')', $uid);
        return ['ok' => true];
    }

    public static function evidence(PDO $pdo, int $eid): ?array
    {
        self::ensure();
        $st = $pdo->prepare('SELECT * FROM work_project_evidence WHERE id = ?');
        $st->execute([$eid]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Write or edit a report. People involved write drafts; the author edits their own
     * draft, a lead any report. A published report changes only by a lead.
     */
    public static function saveReport(PDO $pdo, int $pid, int $uid, array $in): array
    {
        $p = self::get($pdo, $pid);
        if (!$p) return self::no('not_found', 'That project no longer exists.');
        $me = self::role($pdo, $pid, $uid);
        if ($me === '') return self::no('not_involved', 'Only people involved in this project can write its reports.');
        $title = self::clean((string) ($in['title'] ?? ''));
        $body = self::text((string) ($in['body'] ?? ''));
        $period = (string) ($in['period_on'] ?? '');
        if (mb_strlen($title) < 3 || mb_strlen($title) > 120) return self::no('invalid', 'Give the report a title of 3 to 120 characters.');
        if (mb_strlen($body) < 20 || mb_strlen($body) > 10000) return self::no('invalid', 'Write between 20 and 10,000 characters.');
        if ($period !== '' && self::check(['title' => 'xxxx', 'starts_on' => $period]) !== null) return self::no('invalid', 'The date is YYYY-MM-DD.');
        $now = gmdate('Y-m-d H:i:s');
        $rid = (int) ($in['id'] ?? 0);
        if ($rid > 0) {
            $r = self::report($pdo, $rid);
            if (!$r || (int) $r['project_id'] !== $pid) return self::no('not_found', 'That report no longer exists.');
            $mayEdit = $me === 'lead' || ((int) $r['author_id'] === $uid && $r['status'] === 'draft');
            if (!$mayEdit) return self::no('not_lead', 'Only its author, while it is a draft, or a lead can change a report.');
            $pdo->prepare('UPDATE work_project_reports SET title = ?, body = ?, period_on = ?, updated_at = ? WHERE id = ?')->execute([$title, $body, $period, $now, $rid]);
            self::audit('report_edit', $pid, 'Edited the report "' . $title . '"', $uid);
            return ['ok' => true, 'id' => $rid];
        }
        $pdo->prepare('INSERT INTO work_project_reports (project_id, title, body, period_on, status, author_id, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$pid, $title, $body, $period, 'draft', $uid, $now, $now]);
        $rid = (int) $pdo->lastInsertId();
        self::touch($pdo, $pid);
        self::audit('report_add', $pid, 'Wrote the report "' . $title . '" (draft)', $uid);
        return ['ok' => true, 'id' => $rid];
    }

    /** A lead publishes a report: then everybody who can see the project reads it. */
    public static function publishReport(PDO $pdo, int $rid, int $uid): array
    {
        $r = self::report($pdo, $rid);
        if (!$r) return self::no('not_found', 'That report no longer exists.');
        if (self::role($pdo, (int) $r['project_id'], $uid) !== 'lead') return self::no('not_lead', 'Only a lead publishes a report.');
        if ($r['status'] === 'published') return ['ok' => true, 'unchanged' => true];
        $pdo->prepare("UPDATE work_project_reports SET status = 'published', published_by = ?, updated_at = ? WHERE id = ?")->execute([$uid, gmdate('Y-m-d H:i:s'), $rid]);
        self::audit('report_publish', (int) $r['project_id'], 'Published the report "' . $r['title'] . '"', $uid);
        return ['ok' => true];
    }

    /** Its author removes a draft; a lead removes any report. */
    public static function removeReport(PDO $pdo, int $rid, int $uid): array
    {
        $r = self::report($pdo, $rid);
        if (!$r) return self::no('not_found', 'That report no longer exists.');
        $lead = self::role($pdo, (int) $r['project_id'], $uid) === 'lead';
        if (!$lead && !((int) $r['author_id'] === $uid && $r['status'] === 'draft')) return self::no('not_lead', 'Only its author, while it is a draft, or a lead can remove a report.');
        $pdo->prepare('DELETE FROM work_project_reports WHERE id = ?')->execute([$rid]);
        self::audit('report_remove', (int) $r['project_id'], 'Removed the report "' . $r['title'] . '"', $uid);
        return ['ok' => true];
    }

    public static function report(PDO $pdo, int $rid): ?array
    {
        self::ensure();
        $st = $pdo->prepare('SELECT * FROM work_project_reports WHERE id = ?');
        $st->execute([$rid]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Active members by name, for tagging: id and name only. */
    public static function findMembers(PDO $pdo, string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) return [];
        $st = $pdo->prepare("SELECT id, name FROM lms_users WHERE status = 'active' AND LOWER(name) LIKE ? ORDER BY name LIMIT 12");
        $st->execute(['%' . strtolower(str_replace(['%', '_'], '', $q)) . '%']);
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name']], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** HTTP status for a refusal. */
    public static function status(array $r): int
    {
        return match ((string) ($r['code'] ?? '')) {
            'auth' => 401, 'not_lead', 'not_involved', 'not_yours' => 403, 'not_found' => 404,
            'last_lead', 'archived', 'full', 'minor', 'no_consent' => 409, 'upload' => 502, default => 422 };
    }

    /* ══ Inside ═══════════════════════════════════════════════════════════ */

    public static function member(PDO $pdo, int $uid): ?array
    {
        if ($uid <= 0) return null;
        $st = $pdo->prepare("SELECT id, name, email FROM lms_users WHERE id = ? AND status = 'active'");
        $st->execute([$uid]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function leadCount(PDO $pdo, int $pid): int
    {
        $st = $pdo->prepare("SELECT COUNT(*) FROM work_project_people WHERE project_id = ? AND role = 'lead'");
        $st->execute([$pid]);
        return (int) $st->fetchColumn();
    }

    private static function touch(PDO $pdo, int $pid): void
    {
        $pdo->prepare('UPDATE work_projects SET updated_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $pid]);
    }

    /** One line: tags stripped, spaces collapsed. */
    public static function clean(string $s): string { return trim((string) preg_replace('/\s+/u', ' ', strip_tags($s))); }

    /** Paragraphs: tags stripped, line breaks kept, no more than one blank line. */
    public static function text(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", strip_tags($s));
        return trim((string) preg_replace(['/[ \t]+/', '/\n{3,}/'], [' ', "\n\n"], $s));
    }

    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }

    /** Who is acting when there is no account behind it (the Studio's admin token): set by admin/api.php. */
    public static string $actor = '';

    public static function audit(string $action, int $pid, string $detail, int $uid, array $diff = []): void
    {
        if (!class_exists('AdminAudit')) return;
        $who = $uid > 0 ? self::member(Database::pdo(), $uid) : null;
        $name = (string) ($who['email'] ?? ($uid > 0 ? 'user#' . $uid : (self::$actor !== '' ? self::$actor : 'admin (token)')));
        try { AdminAudit::log('projects', $action, 'project:' . $pid, $detail, null, $name, $diff); } catch (Throwable $e) {}
    }
}
