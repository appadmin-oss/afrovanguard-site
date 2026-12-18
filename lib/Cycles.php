<?php
/**
 * lib/Cycles.php — Cycles of Influence (framework §6, ADR 0063).
 *
 * A cycle is a development community: members working towards the same kind of
 * goal, meeting, learning and holding one another to account, with a
 * coordinator. Each has a purpose, learning objectives, courses and reading,
 * when it meets, its assignments and progress, and the outcome when it closes.
 *
 * Cycles are formed from members' goals (lib/Aspirations) WITHOUT exposing them:
 *
 *   · Staff see how many members have open goals in each area, and how many of
 *     those are not yet in a cycle: counts, never names or words (suggestions).
 *   · Inviting by area tells the matching members themselves that a cycle has
 *     formed; staff learn only how many were told. Joining is the member's
 *     choice, and only then do staff and the coordinator see the member's name.
 *   · A member's goal is never shown to the cycle, the coordinator or staff.
 *
 * Separate from the COI circles (lib/Circles): those are standing local groups;
 * a cycle is formed for a purpose and closes with an outcome.
 *
 * Rules: nobody makes themselves a cycle's coordinator (own record); a cycle
 * closes with a written outcome and is kept; only the coordinator or staff
 * record activities; every staff step is audited.
 */
declare(strict_types=1);

final class Cycles
{
    public const STATUSES = ['forming' => 'Forming', 'active' => 'Meeting', 'closed' => 'Closed'];
    public const ACTIVITIES = ['meeting' => 'Meeting', 'assignment' => 'Assignment', 'reading' => 'Course or reading', 'progress' => 'Progress', 'outcome' => 'Outcome'];
    /** The framework's examples, by the Aspirations area they draw from. */
    public const EXAMPLES = [
        'leadership' => 'Leadership & Influence', 'enterprise' => 'Business & Enterprise', 'technology' => 'Technology & Innovation',
        'creativity' => 'Creative Arts & Culture', 'education' => 'Education & Academic Advancement', 'community' => 'Community Advancement',
        'career' => 'Professional Development', 'personal' => 'Personal Growth & Wellbeing',
    ];
    public const MAX_MEMBERS = 25;
    /** Below this many members with open goals in an area and no cycle, no cycle is suggested. */
    public const SUGGEST_AT = 5;

    private static bool $ready = false;
    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        require_once AV_ROOT . '/lib/Migrations.php';
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0034_alignment_and_cycles.main.sql');
    }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }
    private static function today(): string { return class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d'); }
    private static function flat(string $s, int $max): string { return mb_substr(trim((string) preg_replace('/[ \t]+/u', ' ', str_replace("\r", '', $s))), 0, $max); }
    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }

    private static function user(int $id): ?array
    {
        if ($id <= 0) return null;
        $st = Database::pdo()->prepare("SELECT id, name, status FROM lms_users WHERE id = ?");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /* ══ Reading ═════════════════════════════════════════════════════════ */

    private static function shape(array $r, bool $withMembers = false): array
    {
        $id = (int) $r['id'];
        $co = self::user((int) $r['coordinator_id']);
        $n = Database::pdo()->prepare("SELECT status, COUNT(*) FROM cycle_members WHERE cycle_id = ? GROUP BY status");
        $n->execute([$id]);
        $cnt = ['invited' => 0, 'joined' => 0, 'declined' => 0, 'left' => 0];
        foreach ($n->fetchAll(PDO::FETCH_NUM) as [$s, $c]) $cnt[(string) $s] = (int) $c;
        $out = ['id' => $id, 'name' => (string) $r['name'], 'category' => (string) $r['category'],
                'category_label' => Aspirations::CATEGORIES[(string) $r['category']] ?? '', 'purpose' => (string) $r['purpose'],
                'objectives' => (string) $r['objectives'], 'resources' => (string) $r['resources'], 'meets' => (string) $r['meets'],
                'coordinator_id' => (int) $r['coordinator_id'], 'coordinator_name' => (string) ($co['name'] ?? ''),
                'status' => (string) $r['status'], 'status_label' => self::STATUSES[(string) $r['status']] ?? '',
                'outcome' => (string) $r['outcome'], 'closed_on' => (string) $r['closed_on'], 'created_at' => (string) $r['created_at'],
                'members' => $cnt['joined'], 'invited' => $cnt['invited'], 'full' => $cnt['joined'] >= self::MAX_MEMBERS];
        if ($withMembers) {
            $m = Database::pdo()->prepare("SELECT u.id, u.name FROM cycle_members m JOIN lms_users u ON u.id = m.user_id WHERE m.cycle_id = ? AND m.status = 'joined' ORDER BY u.name");
            $m->execute([$id]);
            $out['member_list'] = array_map(static fn($x) => ['id' => (int) $x['id'], 'name' => (string) $x['name']], $m->fetchAll(PDO::FETCH_ASSOC) ?: []);
        }
        return $out;
    }

    public static function find(int $id, bool $withMembers = false): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM cycles WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::shape($r, $withMembers) : null;
    }

    /** Every cycle, for the Studio, newest first; closed ones last. */
    public static function all(string $status = ''): array
    {
        self::ensure();
        $sql = 'SELECT * FROM cycles' . ($status !== '' && isset(self::STATUSES[$status]) ? ' WHERE status = ' . Database::pdo()->quote($status) : '')
             . " ORDER BY CASE status WHEN 'closed' THEN 1 ELSE 0 END, id DESC";
        return array_map(static fn($r) => self::shape($r, true), Database::pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * For forming cycles: by area, how many members have open goals, how many of
     * them are in no cycle yet, and the cycles there are. Counts only.
     */
    public static function suggestions(): array
    {
        self::ensure(); Aspirations::ensure();
        $db = Database::pdo();
        $year = Aspirations::planningYear();
        $out = [];
        foreach (Aspirations::CATEGORIES as $key => $label) {
            $st = $db->prepare("SELECT COUNT(DISTINCT a.user_id) FROM aspirations a JOIN lms_users u ON u.id = a.user_id AND u.status = 'active' WHERE a.category = ? AND a.status = 'open' AND a.year IN (?, ?)");
            $st->execute([$key, $year, $year - 1]);
            $with = (int) $st->fetchColumn();
            $st = $db->prepare("SELECT COUNT(DISTINCT a.user_id) FROM aspirations a JOIN lms_users u ON u.id = a.user_id AND u.status = 'active'
                                WHERE a.category = ? AND a.status = 'open' AND a.year IN (?, ?)
                                  AND NOT EXISTS (SELECT 1 FROM cycle_members m JOIN cycles c ON c.id = m.cycle_id WHERE m.user_id = a.user_id AND m.status = 'joined' AND c.status <> 'closed' AND c.category = a.category)");
            $st->execute([$key, $year, $year - 1]);
            $free = (int) $st->fetchColumn();
            $cy = $db->prepare("SELECT COUNT(*) FROM cycles WHERE category = ? AND status <> 'closed'");
            $cy->execute([$key]);
            $out[] = ['category' => $key, 'label' => $label, 'example' => self::EXAMPLES[$key] ?? $label, 'with_goals' => $with, 'not_in_cycle' => $free,
                      'cycles' => (int) $cy->fetchColumn(), 'suggest' => $free >= self::SUGGEST_AT];
        }
        return $out;
    }

    /** The cycles a member belongs to or is invited to, and the ones open to join. Their own view. */
    public static function forMember(int $uid): array
    {
        self::ensure();
        $db = Database::pdo();
        $st = $db->prepare("SELECT c.*, m.status AS my_status FROM cycles c JOIN cycle_members m ON m.cycle_id = c.id WHERE m.user_id = ? AND m.status IN ('joined','invited') AND c.status <> 'closed' ORDER BY m.status, c.name");
        $st->execute([$uid]);
        $mine = []; $ids = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $c = self::shape($r, (string) $r['my_status'] === 'joined');
            $c['my_status'] = (string) $r['my_status'];
            $c['coordinating'] = $c['coordinator_id'] === $uid;
            if ($c['my_status'] === 'joined') $c['activities'] = self::activities($c['id']);
            $mine[] = $c; $ids[] = $c['id'];
        }
        $st = $db->prepare("SELECT c.* FROM cycles c WHERE c.status IN ('forming','active') AND NOT EXISTS (SELECT 1 FROM cycle_members m WHERE m.cycle_id = c.id AND m.user_id = ? AND m.status IN ('joined','invited')) ORDER BY c.name");
        $st->execute([$uid]);
        $open = array_values(array_filter(array_map(static fn($r) => self::shape($r), $st->fetchAll(PDO::FETCH_ASSOC) ?: []), static fn($c) => !$c['full']));
        $st = $db->prepare("SELECT c.* FROM cycles c JOIN cycle_members m ON m.cycle_id = c.id WHERE m.user_id = ? AND m.status = 'joined' AND c.status = 'closed' ORDER BY c.closed_on DESC");
        $st->execute([$uid]);
        $past = array_map(static fn($r) => self::shape($r), $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        return ['mine' => $mine, 'open' => $open, 'past' => $past];
    }

    /** The area of the member's newest open cycle: Daily Alignment's focus when they chose none. */
    public static function focusOf(int $uid): string
    {
        try {
            self::ensure();
            $st = Database::pdo()->prepare("SELECT c.category FROM cycles c JOIN cycle_members m ON m.cycle_id = c.id WHERE m.user_id = ? AND m.status = 'joined' AND c.status <> 'closed' ORDER BY m.joined_at DESC, c.id DESC LIMIT 1");
            $st->execute([$uid]);
            return (string) ($st->fetchColumn() ?: '');
        } catch (Throwable $e) { return ''; }
    }

    public static function activities(int $id): array
    {
        $st = Database::pdo()->prepare('SELECT a.*, u.name AS by_name FROM cycle_activities a LEFT JOIN lms_users u ON u.id = a.by_uid WHERE a.cycle_id = ? ORDER BY a.on_day DESC, a.id DESC LIMIT 60');
        $st->execute([$id]);
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'kind_label' => self::ACTIVITIES[(string) $r['kind']] ?? '',
            'title' => (string) $r['title'], 'body' => (string) $r['body'], 'on_day' => (string) $r['on_day'], 'by' => (string) ($r['by_name'] ?? '')], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Counts for the institutional dashboard. */
    public static function summary(): array
    {
        self::ensure();
        $db = Database::pdo();
        $by = array_fill_keys(array_keys(self::STATUSES), 0);
        foreach ($db->query('SELECT status, COUNT(*) FROM cycles GROUP BY status')->fetchAll(PDO::FETCH_NUM) as [$s, $c]) $by[(string) $s] = (int) $c;
        $members = (int) $db->query("SELECT COUNT(DISTINCT m.user_id) FROM cycle_members m JOIN cycles c ON c.id = m.cycle_id WHERE m.status = 'joined' AND c.status <> 'closed'")->fetchColumn();
        return ['by_status' => $by, 'open' => $by['forming'] + $by['active'], 'members' => $members];
    }

    /* ══ Staff: forming, running and closing a cycle ═════════════════════ */

    private static function clean(array $in): array
    {
        $name = self::flat((string) ($in['name'] ?? ''), 121);
        $cat = (string) ($in['category'] ?? '');
        $purpose = self::flat((string) ($in['purpose'] ?? ''), 601);
        $obj = self::flat((string) ($in['objectives'] ?? ''), 1501);
        $res = self::flat((string) ($in['resources'] ?? ''), 1501);
        $meets = self::flat((string) ($in['meets'] ?? ''), 161);
        if (!isset(Aspirations::CATEGORIES[$cat])) return ['error' => 'Choose the area of growth this cycle is for.'];
        if ($name === '') $name = self::EXAMPLES[$cat] ?? Aspirations::CATEGORIES[$cat];
        if (mb_strlen($name) < 3 || mb_strlen($name) > 120) return ['error' => 'Give the cycle a name of 3 to 120 characters.'];
        if (mb_strlen($purpose) < 10) return ['error' => 'Say what the cycle is for, in a sentence.'];
        if (mb_strlen($purpose) > 600) return ['error' => 'Keep the purpose under 600 characters.'];
        if (mb_strlen($obj) > 1500 || mb_strlen($res) > 1500) return ['error' => 'Keep the objectives and the resources under 1,500 characters each.'];
        if (mb_strlen($meets) > 160) return ['error' => 'Keep when it meets under 160 characters.'];
        return ['name' => $name, 'category' => $cat, 'purpose' => $purpose, 'objectives' => $obj, 'resources' => $res, 'meets' => $meets];
    }

    public static function create(array $in, string $actor, int $actorUid = 0): array
    {
        self::ensure();
        $c = self::clean($in);
        if (isset($c['error'])) return self::no('invalid', $c['error']);
        $co = (int) ($in['coordinator_id'] ?? 0);
        if ($co > 0) {
            if ($co === $actorUid) return self::no('own_record', 'Somebody else makes you a cycle’s coordinator.');
            $u = self::user($co);
            if (!$u || (string) $u['status'] !== 'active') return self::no('not_found', 'Choose the coordinator from the list of members.');
        }
        $db = Database::pdo(); $now = self::now();
        $db->prepare("INSERT INTO cycles (name, category, purpose, objectives, resources, meets, coordinator_id, status, created_by, created_at, updated_at) VALUES (?,?,?,?,?,?,?,'forming',?,?,?)")
           ->execute([$c['name'], $c['category'], $c['purpose'], $c['objectives'], $c['resources'], $c['meets'], $co, mb_substr($actor, 0, 160), $now, $now]);
        $id = (int) $db->lastInsertId();
        if ($co > 0) self::joinRow($id, $co, 'joined');
        AdminAudit::log('people', 'cycle_create', 'cycle:' . $id, 'Formed the cycle "' . $c['name'] . '"', null, $actor, AdminAudit::changes([], $c + ['coordinator_id' => $co]));
        if ($co > 0) self::tell($co, 'You coordinate a Cycle of Influence', 'You are the coordinator of "' . $c['name'] . '". See it under My cycles.', 'cycle-co:' . $id . ':' . $co);
        return ['ok' => true, 'id' => $id, 'cycle' => self::find($id, true)];
    }

    public static function update(int $id, array $patch, string $actor): array
    {
        $cy = self::find($id);
        if (!$cy) return self::no('not_found', 'No such cycle.');
        if ($cy['status'] === 'closed') return self::no('closed', 'This cycle has closed. Form a new one instead.');
        $next = array_intersect_key($cy, array_flip(['name', 'category', 'purpose', 'objectives', 'resources', 'meets']));
        foreach (array_keys($next) as $k) if (array_key_exists($k, $patch)) $next[$k] = (string) $patch[$k];
        $c = self::clean($next);
        if (isset($c['error'])) return self::no('invalid', $c['error']);
        $status = (string) ($patch['status'] ?? $cy['status']);
        if (!in_array($status, ['forming', 'active'], true)) return self::no('invalid', 'A cycle is forming or meeting; close it with an outcome.');
        Database::pdo()->prepare('UPDATE cycles SET name = ?, category = ?, purpose = ?, objectives = ?, resources = ?, meets = ?, status = ?, updated_at = ? WHERE id = ?')
            ->execute([$c['name'], $c['category'], $c['purpose'], $c['objectives'], $c['resources'], $c['meets'], $status, self::now(), $id]);
        AdminAudit::log('people', 'cycle_update', 'cycle:' . $id, 'Changed the cycle "' . $c['name'] . '"', null, $actor,
            AdminAudit::changes(array_intersect_key($cy, $c) + ['status' => $cy['status']], $c + ['status' => $status]));
        return ['ok' => true, 'cycle' => self::find($id, true)];
    }

    /** Name the coordinator: a member, never oneself. They join the cycle if they had not. */
    public static function setCoordinator(int $id, int $uid, string $actor, int $actorUid = 0): array
    {
        $cy = self::find($id);
        if (!$cy) return self::no('not_found', 'No such cycle.');
        if ($cy['status'] === 'closed') return self::no('closed', 'This cycle has closed.');
        if ($uid > 0 && $uid === $actorUid) return self::no('own_record', 'Somebody else makes you a cycle’s coordinator.');
        if ($uid > 0) { $u = self::user($uid); if (!$u || (string) $u['status'] !== 'active') return self::no('not_found', 'Choose the coordinator from the list of members.'); }
        Database::pdo()->prepare('UPDATE cycles SET coordinator_id = ?, updated_at = ? WHERE id = ?')->execute([$uid, self::now(), $id]);
        if ($uid > 0) { self::joinRow($id, $uid, 'joined'); self::tell($uid, 'You coordinate a Cycle of Influence', 'You are the coordinator of "' . $cy['name'] . '". See it under My cycles.', 'cycle-co:' . $id . ':' . $uid); }
        AdminAudit::log('people', 'cycle_coordinator', 'cycle:' . $id, 'Coordinator of "' . $cy['name'] . '"', null, $actor, AdminAudit::changes(['coordinator_id' => $cy['coordinator_id']], ['coordinator_id' => $uid]));
        return ['ok' => true, 'cycle' => self::find($id, true)];
    }

    /**
     * Tell the members whose open goals are in this cycle's area that it has
     * formed. Staff learn how many were told, never who. Members already in it,
     * already asked, or who declined, are not asked again.
     */
    public static function inviteByGoals(int $id, string $actor): array
    {
        $cy = self::find($id);
        if (!$cy) return self::no('not_found', 'No such cycle.');
        if ($cy['status'] === 'closed') return self::no('closed', 'This cycle has closed.');
        $year = Aspirations::planningYear();
        $st = Database::pdo()->prepare("SELECT DISTINCT a.user_id FROM aspirations a JOIN lms_users u ON u.id = a.user_id AND u.status = 'active'
                                        WHERE a.category = ? AND a.status = 'open' AND a.year IN (?, ?)
                                          AND NOT EXISTS (SELECT 1 FROM cycle_members m WHERE m.cycle_id = ? AND m.user_id = a.user_id)");
        $st->execute([$cy['category'], $year, $year - 1, $id]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $uid) {
            if ($cy['members'] + $n >= self::MAX_MEMBERS * 2) break;   /* never ask far more than can join */
            self::joinRow($id, (int) $uid, 'invited');
            self::tell((int) $uid, 'A Cycle of Influence for you', '"' . $cy['name'] . '" has formed for members growing in ' . mb_strtolower($cy['category_label']) . ': ' . $cy['purpose'] . ' Join it if you would like, under My cycles.', 'cycle-inv:' . $id . ':' . $uid);
            $n++;
        }
        AdminAudit::log('people', 'cycle_invite', 'cycle:' . $id, 'Invited ' . $n . ' members whose goals are in ' . $cy['category_label'], null, $actor);
        return ['ok' => true, 'invited' => $n];
    }

    /** Close with what it achieved. Kept, with its members and activities. */
    public static function close(int $id, string $outcome, string $actor): array
    {
        $cy = self::find($id);
        if (!$cy) return self::no('not_found', 'No such cycle.');
        if ($cy['status'] === 'closed') return ['ok' => true, 'unchanged' => true, 'cycle' => $cy];
        $outcome = self::flat($outcome, 1501);
        if (mb_strlen($outcome) < 10) return self::no('invalid', 'Write what the cycle achieved, in a sentence or more: it is kept as its record.');
        if (mb_strlen($outcome) > 1500) return self::no('invalid', 'Keep the outcome under 1,500 characters.');
        $db = Database::pdo();
        $db->prepare("UPDATE cycles SET status = 'closed', outcome = ?, closed_on = ?, updated_at = ? WHERE id = ?")->execute([$outcome, self::today(), self::now(), $id]);
        $db->prepare("UPDATE cycle_members SET status = 'declined' WHERE cycle_id = ? AND status = 'invited'")->execute([$id]);
        AdminAudit::log('people', 'cycle_close', 'cycle:' . $id, 'Closed the cycle "' . $cy['name'] . '": ' . $outcome, null, $actor);
        return ['ok' => true, 'cycle' => self::find($id, true)];
    }

    /* ══ Members ═════════════════════════════════════════════════════════ */

    private static function joinRow(int $id, int $uid, string $status): void
    {
        $db = Database::pdo(); $now = self::now();
        $up = $db->prepare('UPDATE cycle_members SET status = ?, ' . ($status === 'joined' ? 'joined_at = ?' : 'invited_at = ?') . ' WHERE cycle_id = ? AND user_id = ?');
        $up->execute([$status, $now, $id, $uid]);
        if ($up->rowCount() === 0) {
            $db->prepare('INSERT INTO cycle_members (cycle_id, user_id, status, invited_at, joined_at) VALUES (?,?,?,?,?)')
               ->execute([$id, $uid, $status, $status === 'invited' ? $now : '', $status === 'joined' ? $now : '']);
        }
    }

    private static function status(int $id, int $uid): string
    {
        $st = Database::pdo()->prepare('SELECT status FROM cycle_members WHERE cycle_id = ? AND user_id = ?');
        $st->execute([$id, $uid]);
        return (string) ($st->fetchColumn() ?: '');
    }

    /** A member joins: open to any member while the cycle forms or meets and has room. */
    public static function join(int $uid, int $id): array
    {
        $cy = self::find($id);
        if (!$cy || $cy['status'] === 'closed') return self::no('not_found', 'That cycle is not open.');
        if (self::status($id, $uid) === 'joined') return ['ok' => true, 'unchanged' => true];
        if ($cy['full']) return self::no('full', 'This cycle is full (' . self::MAX_MEMBERS . ' members). Ask for another to be formed.');
        self::joinRow($id, $uid, 'joined');
        if ($cy['coordinator_id'] > 0 && $cy['coordinator_id'] !== $uid) {
            $u = self::user($uid);
            self::tell($cy['coordinator_id'], 'Someone joined your cycle', ($u['name'] ?? 'A member') . ' joined "' . $cy['name'] . '".', 'cycle-join:' . $id . ':' . $uid);
        }
        return ['ok' => true, 'cycle' => self::find($id)];
    }

    /** Not for me: an invitation declined, or leaving a cycle. The coordinator does not leave their own cycle. */
    public static function leave(int $uid, int $id): array
    {
        $cy = self::find($id);
        if (!$cy) return self::no('not_found', 'No such cycle.');
        $s = self::status($id, $uid);
        if ($s === '' || $s === 'declined' || $s === 'left') return ['ok' => true, 'unchanged' => true];
        if ($cy['coordinator_id'] === $uid && $cy['status'] !== 'closed') return self::no('coordinator', 'You coordinate this cycle. Ask the team to name another coordinator first.');
        Database::pdo()->prepare('UPDATE cycle_members SET status = ?, left_at = ? WHERE cycle_id = ? AND user_id = ?')
            ->execute([$s === 'invited' ? 'declined' : 'left', self::now(), $id, $uid]);
        return ['ok' => true];
    }

    /** A meeting, an assignment, reading, a progress note or an outcome. Only the coordinator, or staff ($uid 0 with an actor). */
    public static function addActivity(int $id, array $in, int $uid, string $actor = ''): array
    {
        $cy = self::find($id);
        if (!$cy) return self::no('not_found', 'No such cycle.');
        if ($cy['status'] === 'closed') return self::no('closed', 'This cycle has closed.');
        if ($uid > 0 && $cy['coordinator_id'] !== $uid) return self::no('forbidden', 'Only the cycle’s coordinator records its activities.');
        if ($uid <= 0 && $actor === '') return self::no('forbidden', 'Only the cycle’s coordinator records its activities.');
        $kind = (string) ($in['kind'] ?? '');
        if (!isset(self::ACTIVITIES[$kind])) return self::no('invalid', 'Choose what kind of activity it is.');
        $title = self::flat((string) ($in['title'] ?? ''), 161);
        $body = self::flat((string) ($in['body'] ?? ''), 1501);
        $day = trim((string) ($in['on_day'] ?? '')) ?: self::today();
        if (mb_strlen($title) < 3 || mb_strlen($title) > 160) return self::no('invalid', 'Give it a title of 3 to 160 characters.');
        if (mb_strlen($body) > 1500) return self::no('invalid', 'Keep the notes under 1,500 characters.');
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if (!$d || $d->format('Y-m-d') !== $day) return self::no('invalid', 'The day is not a date.');
        $db = Database::pdo();
        $db->prepare('INSERT INTO cycle_activities (cycle_id, kind, title, body, on_day, by_uid, created_at) VALUES (?,?,?,?,?,?,?)')
           ->execute([$id, $kind, $title, $body, $day, max(0, $uid), self::now()]);
        $aid = (int) $db->lastInsertId();
        if ($cy['status'] === 'forming' && $kind === 'meeting') $db->prepare("UPDATE cycles SET status = 'active', updated_at = ? WHERE id = ?")->execute([self::now(), $id]);
        if ($actor !== '') AdminAudit::log('people', 'cycle_activity', 'cycle:' . $id, self::ACTIVITIES[$kind] . ': ' . $title, null, $actor);
        if (in_array($kind, ['meeting', 'assignment'], true)) {
            $m = $db->prepare("SELECT user_id FROM cycle_members WHERE cycle_id = ? AND status = 'joined' AND user_id <> ?");
            $m->execute([$id, max(0, $uid)]);
            foreach ($m->fetchAll(PDO::FETCH_COLUMN) ?: [] as $mu) self::tell((int) $mu, self::ACTIVITIES[$kind] . ' in ' . $cy['name'], $title . ' (' . $day . ').', 'cycle-act:' . $aid . ':' . $mu);
        }
        return ['ok' => true, 'id' => $aid];
    }

    private static function tell(int $uid, string $title, string $body, string $key): void
    {
        if (!class_exists('Notifications')) return;
        try { Notifications::push($uid, 'cycle', $title, $body, '/portal/#cycles', $key); }
        catch (Throwable $e) { error_log('[cycles] notify: ' . $e->getMessage()); }
    }
}
