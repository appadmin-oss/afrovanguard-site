<?php
/**
 * lib/MemberPicks.php — what a member chooses when they join, for staff to confirm (ADR 0086).
 *
 * Three things, each kept apart from the member's profile (lib/MemberSetup.php):
 *
 *   ROLE      one role from the roles directory (lib/RoleDirectory.php) they would like to
 *             serve in. Only roles that carry no authority over others are offered: a lead or
 *             a coordinator is appointed by staff, not asked for. Staff confirm or decline. A
 *             confirmed pick becomes an appointment (lib/Appointments.php); a member has at
 *             most one pick waiting or confirmed, and picks again only after a decline.
 *   PROJECT   the project they volunteer for (lib/VolunteerProjects.php) during a programme
 *             session (lib/ProgrammeSessions.php: the session on now, else the next one). The
 *             pick holds for the whole session: the member cannot change it until the session
 *             ends, unless staff decline it. A confirmed pick places them on the project.
 *   IDEA      a project they propose, a title and a short summary. Staff mark it taken up or
 *             not. A member may have at most IDEA_OPEN ideas waiting.
 *
 * Members act on their own account only (the id comes from the session). Staff never decide
 * a pick that is their own. Every change is audited.
 */
declare(strict_types=1);

final class MemberPicks
{
    public const ROLE_STATUSES = ['pending' => 'Waiting for staff', 'confirmed' => 'Confirmed', 'declined' => 'Declined'];
    public const IDEA_STATUSES = ['new' => 'Waiting for staff', 'taken' => 'Taken up', 'declined' => 'Not taken up'];
    public const IDEA_TITLE = [6, 120];
    public const IDEA_SUMMARY = [30, 1000];
    public const IDEA_OPEN = 3;
    public const IDEA_KINDS = ['project' => 'A project', 'improvement' => 'An improvement to how Afrovanguard works'];
    public const REASON_MAX = 300;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        require_once AV_ROOT . '/lib/Migrations.php';
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0047_member_picks.main.sql');
        /* An idea is a project, or an improvement to how Afrovanguard works (ADR 0127). */
        if (!Database::columnExists('member_project_ideas', 'kind')) {
            try { Database::pdo()->exec("ALTER TABLE member_project_ideas ADD COLUMN kind VARCHAR(12) NOT NULL DEFAULT 'project'"); } catch (Throwable $e) { /* raced */ }
        }
    }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }
    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
    private static function flat(string $s, int $max): string { return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $s)), 0, $max); }

    /* ══ What a member may pick ═════════════════════════════════════════════ */

    /** The roles a member may ask for: the directory's roles that carry no authority, by section. */
    public static function roleChoices(): array
    {
        return array_values(array_filter(RoleDirectory::all(), static fn(array $r): bool => !$r['authority']));
    }

    /** The projects a member may volunteer for: active, and not NGG's (NGG places its own). */
    public static function projectChoices(): array
    {
        return array_values(array_filter(VolunteerProjects::projects(true), static fn(array $p): bool => (string) ($p['source'] ?? '') !== 'ngg'));
    }

    /**
     * The session a project pick belongs to: the one on now, else the next. With no
     * sessions known (CACENTRE unreachable), the calendar year stands in, so a pick still
     * holds for a fixed span.
     * @return array{key:string, label:string, end:string}
     */
    public static function session(?int $now = null): array
    {
        $n = class_exists('ProgrammeSessions') ? ProgrammeSessions::now($now) : ['current' => null, 'next' => null, 'today' => gmdate('Y-m-d', $now ?? time())];
        $s = $n['current'] ?? $n['next'] ?? null;
        if (is_array($s) && (string) ($s['session_id'] ?? '') !== '') {
            return ['key' => (string) $s['session_id'], 'label' => ProgrammeSessions::label($s), 'end' => (string) ($s['end_date'] ?? '')];
        }
        $y = substr((string) ($n['today'] ?? gmdate('Y-m-d', $now ?? time())), 0, 4);
        return ['key' => 'year-' . $y, 'label' => $y, 'end' => $y . '-12-31'];
    }

    /* ══ The member's side ══════════════════════════════════════════════════ */

    /** Everything a member has picked, shaped for their page. */
    public static function forMember(int $uid, ?int $now = null): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM member_role_picks WHERE user_id = ? AND status IN ('pending','confirmed') ORDER BY id DESC LIMIT 1");
        $st->execute([$uid]);
        $role = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        $ses = self::session($now);
        $st = $pdo->prepare("SELECT * FROM member_project_picks WHERE user_id = ? AND session_key = ? AND status IN ('pending','confirmed') ORDER BY id DESC LIMIT 1");
        $st->execute([$uid, $ses['key']]);
        $proj = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        $st = $pdo->prepare('SELECT id, kind, title, summary, status, reason, created_at FROM member_project_ideas WHERE user_id = ? ORDER BY id DESC');
        $st->execute([$uid]);
        return [
            'role' => $role ? self::shapeRole($role) : null,
            'project' => $proj ? self::shapeProject($proj) : null,
            'session' => $ses,
            'ideas' => array_map(static fn(array $r): array => $r + ['status_label' => self::IDEA_STATUSES[$r['status']] ?? ''], $st->fetchAll(PDO::FETCH_ASSOC) ?: []),
        ];
    }

    /** Ask for a role. One waiting or confirmed pick at a time. */
    public static function pickRole(int $uid, string $roleKey): array
    {
        self::ensure();
        if ($uid <= 0) return self::no('invalid', 'Please sign in.');
        $r = RoleDirectory::get($roleKey);
        if (!$r || $r['authority']) return self::no('invalid', 'Choose a role from the list.');
        $cur = self::forMember($uid)['role'];
        if ($cur && $cur['status'] === 'confirmed') return self::no('locked', 'Your role is confirmed. Ask the office to change it.');
        $pdo = Database::pdo();
        if ($cur) {
            if ($cur['role_key'] === $roleKey) return ['ok' => true, 'role' => $cur];
            $pdo->prepare("UPDATE member_role_picks SET role_key = ? WHERE id = ? AND status = 'pending'")->execute([$roleKey, (int) $cur['id']]);
            $id = (int) $cur['id'];
        } else {
            $pdo->prepare("INSERT INTO member_role_picks (user_id, role_key, status, created_at) VALUES (?,?,'pending',?)")->execute([$uid, $roleKey, self::now()]);
            $id = (int) $pdo->lastInsertId();
        }
        AdminAudit::log('people', 'role_pick', 'member:' . $uid, 'Asked to serve as ' . $r['title'], null, 'member:' . $uid);
        return ['ok' => true, 'role' => self::shapeRole(self::row('member_role_picks', $id))];
    }

    /** Pick the project to volunteer for this session. It holds until the session ends. */
    public static function pickProject(int $uid, int $projectId, ?int $now = null): array
    {
        self::ensure();
        if ($uid <= 0) return self::no('invalid', 'Please sign in.');
        $p = null;
        foreach (self::projectChoices() as $c) if ((int) $c['id'] === $projectId) $p = $c;
        if (!$p) return self::no('invalid', 'Choose a project from the list.');
        $ses = self::session($now);
        $cur = self::forMember($uid, $now)['project'];
        if ($cur) {
            if ((int) $cur['project_id'] === $projectId) return ['ok' => true, 'project' => $cur];
            return self::no('locked', 'You volunteer for ' . $cur['project_name'] . ' until ' . $ses['label'] . ' ends. You can choose again for the next session.');
        }
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO member_project_picks (user_id, project_id, session_key, session_label, session_end, status, created_at) VALUES (?,?,?,?,?,'pending',?)")
            ->execute([$uid, $projectId, $ses['key'], mb_substr($ses['label'], 0, 120), $ses['end'], self::now()]);
        $id = (int) $pdo->lastInsertId();
        AdminAudit::log('people', 'project_pick', 'member:' . $uid, 'Chose to volunteer for ' . $p['name'] . ' in ' . $ses['label'], null, 'member:' . $uid);
        return ['ok' => true, 'project' => self::shapeProject(self::row('member_project_picks', $id))];
    }

    /** What is wrong with an idea as typed, or null. */
    public static function checkIdea(array $in): ?string
    {
        $t = self::flat((string) ($in['title'] ?? ''), self::IDEA_TITLE[1] + 1);
        $s = trim((string) ($in['summary'] ?? ''));
        if (!isset(self::IDEA_KINDS[(string) ($in['kind'] ?? 'project')])) return 'Say whether it is a project or an improvement.';
        if (mb_strlen($t) < self::IDEA_TITLE[0]) return 'Give your idea a name of at least ' . self::IDEA_TITLE[0] . ' characters.';
        if (mb_strlen($t) > self::IDEA_TITLE[1]) return 'Keep the name under ' . self::IDEA_TITLE[1] . ' characters.';
        if (mb_strlen($s) < self::IDEA_SUMMARY[0]) return 'Say in at least ' . self::IDEA_SUMMARY[0] . ' characters what it would change, and for whom.';
        if (mb_strlen($s) > self::IDEA_SUMMARY[1]) return 'Keep the summary under ' . number_format(self::IDEA_SUMMARY[1]) . ' characters.';
        return null;
    }

    /** Propose a project idea. */
    public static function proposeIdea(int $uid, array $in): array
    {
        self::ensure();
        if ($uid <= 0) return self::no('invalid', 'Please sign in.');
        if (($err = self::checkIdea($in)) !== null) return self::no('invalid', $err);
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT COUNT(*) FROM member_project_ideas WHERE user_id = ? AND status = 'new'");
        $st->execute([$uid]);
        if ((int) $st->fetchColumn() >= self::IDEA_OPEN) return self::no('limit', 'You have ' . self::IDEA_OPEN . ' ideas waiting. Staff will look at them first.');
        $t = self::flat((string) $in['title'], self::IDEA_TITLE[1]);
        $kind = (string) ($in['kind'] ?? 'project');
        $pdo->prepare("INSERT INTO member_project_ideas (user_id, title, summary, status, created_at, kind) VALUES (?,?,?,'new',?,?)")
            ->execute([$uid, $t, mb_substr(trim((string) $in['summary']), 0, self::IDEA_SUMMARY[1]), self::now(), $kind]);
        $id = (int) $pdo->lastInsertId();
        AdminAudit::log('people', 'idea_propose', 'member:' . $uid, ($kind === 'improvement' ? 'Proposed an improvement: ' : 'Proposed a project: ') . $t, null, 'member:' . $uid);
        return ['ok' => true, 'id' => $id];
    }

    /**
     * The joining step (portal/setup-step.php) sends the role and project with the profile.
     * A member who has neither yet must choose both; the idea is optional. Checked in
     * full before anything is saved, so a refusal saves nothing.
     * @return string|null what is wrong, or null
     */
    public static function checkSetup(int $uid, array $in, ?int $now = null): ?string
    {
        $mine = self::forMember($uid, $now);
        $role = trim((string) ($in['role'] ?? ''));
        $proj = (int) ($in['project'] ?? 0);
        if (!$mine['role'] && $role === '') return 'Choose the role you would like to serve in.';
        if ($role !== '' && (!($r = RoleDirectory::get($role)) || $r['authority'])) return 'Choose a role from the list.';
        $choices = array_map(static fn(array $c): int => (int) $c['id'], self::projectChoices());
        if (!$mine['project'] && $proj <= 0 && $choices !== []) return 'Choose the project you will volunteer for this session.';
        if ($proj > 0 && !in_array($proj, $choices, true)) return 'Choose a project from the list.';
        $title = trim((string) ($in['idea_title'] ?? ''));
        $sum = trim((string) ($in['idea_summary'] ?? ''));
        if ($title !== '' || $sum !== '') return self::checkIdea(['title' => $title, 'summary' => $sum]);
        return null;
    }

    /** Save what checkSetup passed. Returns the first refusal, if any (a locked project, the idea limit). */
    public static function applySetup(int $uid, array $in, ?int $now = null): ?string
    {
        $role = trim((string) ($in['role'] ?? ''));
        $proj = (int) ($in['project'] ?? 0);
        $mine = self::forMember($uid, $now);
        if ($role !== '' && !($mine['role'] && $mine['role']['status'] === 'confirmed')) {
            $r = self::pickRole($uid, $role);
            if (!$r['ok']) return $r['error'];
        }
        if ($proj > 0) {
            $r = self::pickProject($uid, $proj, $now);
            if (!$r['ok']) return $r['error'];
        }
        if (trim((string) ($in['idea_title'] ?? '')) !== '') {
            $r = self::proposeIdea($uid, ['title' => $in['idea_title'], 'summary' => $in['idea_summary'] ?? '']);
            if (!$r['ok']) return $r['error'];
        }
        return null;
    }

    /* ══ The staff side ═════════════════════════════════════════════════════ */

    /** What is waiting for staff, oldest first, with who asked. */
    public static function queue(): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $who = static function (int $uid): array {
            $u = Database::pdo()->prepare('SELECT name, email FROM lms_users WHERE id = ?');
            try { $u->execute([$uid]); $r = $u->fetch(PDO::FETCH_ASSOC) ?: []; } catch (Throwable $e) { $r = []; }
            return ['name' => (string) ($r['name'] ?? 'Member #' . $uid), 'email' => (string) ($r['email'] ?? '')];
        };
        $roles = array_map(fn(array $r) => self::shapeRole($r) + ['member' => $who((int) $r['user_id'])],
            $pdo->query("SELECT * FROM member_role_picks WHERE status = 'pending' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: []);
        $projects = array_map(fn(array $r) => self::shapeProject($r) + ['member' => $who((int) $r['user_id'])],
            $pdo->query("SELECT * FROM member_project_picks WHERE status = 'pending' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: []);
        $ideas = array_map(fn(array $r) => $r + ['member' => $who((int) $r['user_id'])],
            $pdo->query("SELECT * FROM member_project_ideas WHERE status = 'new' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: []);
        return ['roles' => $roles, 'projects' => $projects, 'ideas' => $ideas, 'types' => VolunteerProjects::TYPES];
    }

    /**
     * Confirm or decline a pick or an idea. $kind is role, project or idea; $yes confirms
     * (an idea: taken up). Declining needs a reason the member is shown. Staff never decide
     * their own: $actorUid is the signed-in staff member's account.
     */
    public static function decide(string $kind, int $id, bool $yes, string $reason, string $actor, int $actorUid, string $type = 'general'): array
    {
        self::ensure();
        $table = ['role' => 'member_role_picks', 'project' => 'member_project_picks', 'idea' => 'member_project_ideas'][$kind] ?? '';
        if ($table === '') return self::no('invalid', 'Choose a role, a project or an idea.');
        $r = self::row($table, $id);
        $open = $kind === 'idea' ? 'new' : 'pending';
        if (!$r) return self::no('not_found', 'That request is no longer there.');
        if ((string) $r['status'] !== $open) return self::no('decided', 'Someone has already decided this.');
        if ($actorUid > 0 && (int) $r['user_id'] === $actorUid && !AdminRoles::alone($actorUid, 'members', 'Decided their own ' . $kind . ' request', $kind . ':' . $id)) return self::no('own_record', 'This is your own request. Another member of staff decides it.');
        $reason = self::flat($reason, self::REASON_MAX);
        if (!$yes && mb_strlen($reason) < 5) return self::no('invalid', 'Say why, so the member knows what to do next.');
        $status = $yes ? ($kind === 'idea' ? 'taken' : 'confirmed') : 'declined';
        $detail = '';
        $extra = [];
        if ($yes && $kind === 'role') {
            $a = Appointments::appoint(['user_id' => (int) $r['user_id'], 'role_key' => (string) $r['role_key']], $actor, $actorUid, 'studio');
            if (!$a['ok'] && ($a['code'] ?? '') !== 'duplicate') return $a;
            $extra = ['appointment_id' => (int) ($a['id'] ?? 0)];
            $detail = 'Confirmed the role ' . (RoleDirectory::get((string) $r['role_key'])['title'] ?? $r['role_key']);
        } elseif ($yes && $kind === 'project') {
            if (!isset(VolunteerProjects::TYPES[$type])) return self::no('invalid', 'Choose what they volunteer as.');
            $p = VolunteerProjects::assign([(int) $r['user_id']], (int) $r['project_id'], $type, $actorUid, 'Chosen for ' . $r['session_label']);
            if (!$p['ok']) return $p;
            $detail = 'Confirmed volunteering on ' . (VolunteerProjects::byId((int) $r['project_id'])['name'] ?? 'a project') . ' for ' . $r['session_label'];
        } else {
            $detail = ($yes ? 'Took up' : 'Declined') . ' ' . ($kind === 'idea' ? 'the idea ' . $r['title'] : 'the ' . $kind . ' request');
        }
        $set = ['status' => $status, 'decided_by' => mb_substr($actor, 0, 191), 'decided_at' => self::now(), 'reason' => $reason] + $extra;
        $cols = implode(', ', array_map(static fn(string $c): string => "$c = ?", array_keys($set)));
        Database::pdo()->prepare("UPDATE $table SET $cols WHERE id = ? AND status = ?")->execute([...array_values($set), $id, $open]);
        AdminAudit::log('people', $kind . '_' . $status, 'member:' . (int) $r['user_id'], $detail . ($reason !== '' ? ': ' . $reason : ''), null, $actor,
            AdminAudit::changes(['status' => $open], ['status' => $status]));
        if (class_exists('Notifications')) {
            try {
                $what = ['role' => 'Your role request', 'project' => 'Your project for this session', 'idea' => ($r['kind'] ?? 'project') === 'improvement' ? 'Your idea for improving Afrovanguard' : 'Your project idea'][$kind];
                Notifications::push((int) $r['user_id'], 'member_pick', $what . ($yes ? ' was accepted' : ' was not accepted'), $reason !== '' ? $reason : $detail, '/portal/#membership', 'pick:' . $kind . ':' . $id);
            } catch (Throwable $e) { error_log('[member_picks] notify: ' . $e->getMessage()); }
        }
        return ['ok' => true, 'status' => $status];
    }

    /* ══ Shapes ═════════════════════════════════════════════════════════════ */

    private static function row(string $table, int $id): ?array
    {
        $st = Database::pdo()->prepare("SELECT * FROM $table WHERE id = ?");
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function shapeRole(array $r): array
    {
        $role = RoleDirectory::get((string) $r['role_key']);
        return ['id' => (int) $r['id'], 'role_key' => (string) $r['role_key'], 'title' => (string) ($role['title'] ?? $r['role_key']),
                'duties' => (string) ($role['duties'] ?? ''), 'status' => (string) $r['status'],
                'status_label' => self::ROLE_STATUSES[$r['status']] ?? '', 'reason' => (string) $r['reason'], 'created_at' => (string) $r['created_at']];
    }

    private static function shapeProject(array $r): array
    {
        $p = VolunteerProjects::byId((int) $r['project_id']);
        return ['id' => (int) $r['id'], 'project_id' => (int) $r['project_id'], 'project_name' => (string) ($p['name'] ?? 'A project'),
                'session_key' => (string) $r['session_key'], 'session_label' => (string) $r['session_label'], 'session_end' => (string) $r['session_end'],
                'status' => (string) $r['status'], 'status_label' => self::ROLE_STATUSES[$r['status']] ?? '', 'reason' => (string) $r['reason'],
                'created_at' => (string) $r['created_at']];
    }
}
