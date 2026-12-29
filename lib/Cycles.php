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
 * PART OF COI (ADR 0065). A cycle is the Circle of Influence's wider layer: the
 * community for one area of growth. Its small groups are COI circles (lib/Circles:
 * a Lead and up to five Vanguards, meeting weekly). Staff attach circles to a
 * cycle; a circle belongs to at most one. The members of a cycle are those who
 * joined it AND the active members of its circles, so a Vanguard placed in a
 * circle is in its cycle without a second sign-up. The cycle's progress is read
 * from its circles' Influence Sessions: held, and attendance marked by the Lead.
 * A member who joins a cycle is shown its circles with a seat at their level,
 * and asks to join one through the circle's own request (Circles::ask).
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
        Circles::ensure();
        try {
            if (!Database::columnExists('circles', 'cycle_id')) Database::execSchema(Database::pdo(), 'ALTER TABLE circles ADD COLUMN cycle_id INTEGER NOT NULL DEFAULT 0');
        } catch (Throwable $e) { /* already there */ }
    }

    /** The cycle's people: joined directly, or active in one of its open circles (their Leads included). */
    private const PEOPLE_SQL = "SELECT user_id FROM cycle_members WHERE cycle_id = ? AND status = 'joined'
        UNION SELECT cm.user_id FROM circle_members cm JOIN circles ci ON ci.id = cm.circle_id WHERE ci.cycle_id = ? AND ci.status = 'open' AND cm.status = 'active'
        UNION SELECT ci.lead_id FROM circles ci WHERE ci.cycle_id = ? AND ci.status = 'open' AND ci.lead_id > 0";

    /** @return list<int> */
    public static function peopleOf(int $id): array
    {
        self::ensure();
        $st = Database::pdo()->prepare(self::PEOPLE_SQL);
        $st->execute([$id, $id, $id]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /** The open cycle a member is in through their COI circle, or 0. */
    private static function viaCircle(int $uid): int
    {
        $st = Database::pdo()->prepare("SELECT ci.cycle_id FROM circles ci WHERE ci.status = 'open' AND ci.cycle_id > 0
            AND (ci.lead_id = ? OR EXISTS (SELECT 1 FROM circle_members cm WHERE cm.circle_id = ci.id AND cm.user_id = ? AND cm.status = 'active'))
            AND EXISTS (SELECT 1 FROM cycles c WHERE c.id = ci.cycle_id AND c.status <> 'closed') ORDER BY ci.id DESC LIMIT 1");
        $st->execute([$uid, $uid]);
        return (int) ($st->fetchColumn() ?: 0);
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
                'direct' => $cnt['joined'], 'invited' => $cnt['invited'], 'full' => $cnt['joined'] >= self::MAX_MEMBERS];
        $people = self::peopleOf($id);
        $out['members'] = count($people);
        $out['circles'] = self::circlesOf($id);
        if ($withMembers) {
            $names = [];
            if ($people) {
                $m = Database::pdo()->query('SELECT id, name FROM lms_users WHERE id IN (' . implode(',', $people) . ') ORDER BY name');
                $names = array_map(static fn($x) => ['id' => (int) $x['id'], 'name' => (string) $x['name']], $m->fetchAll(PDO::FETCH_ASSOC) ?: []);
            }
            $out['member_list'] = $names;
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
        $via = self::viaCircle($uid);
        if ($via > 0 && !in_array($via, $ids, true)) {
            $c = self::find($via, true);
            if ($c) {
                $c['my_status'] = 'joined'; $c['through_circle'] = true;
                $c['coordinating'] = $c['coordinator_id'] === $uid;
                $c['activities'] = self::activities($via);
                array_unshift($mine, $c); $ids[] = $via;
            }
        }
        $place = Circles::placeOf($uid);
        foreach ($mine as &$c) {
            $c['my_circle'] = 0;
            foreach ($c['circles'] as $ci) if ($place && (int) $place['circle_id'] === $ci['id']) $c['my_circle'] = $ci['id'];
            $c['can_ask'] = $c['my_status'] === 'joined' && !$place ? self::circlesToAsk($uid, $c['circles']) : [];
        }
        unset($c);
        $st = $db->prepare("SELECT c.* FROM cycles c WHERE c.status IN ('forming','active') AND NOT EXISTS (SELECT 1 FROM cycle_members m WHERE m.cycle_id = c.id AND m.user_id = ? AND m.status IN ('joined','invited')) ORDER BY c.name");
        $st->execute([$uid]);
        $open = array_values(array_filter(array_map(static fn($r) => self::shape($r), $st->fetchAll(PDO::FETCH_ASSOC) ?: []), static fn($c) => !$c['full'] && !in_array($c['id'], $ids, true)));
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
            $cat = (string) ($st->fetchColumn() ?: '');
            if ($cat === '' && ($via = self::viaCircle($uid)) > 0) $cat = (string) (self::find($via)['category'] ?? '');
            return $cat;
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
        $people = [];
        foreach ($db->query("SELECT id FROM cycles WHERE status <> 'closed'")->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cid) foreach (self::peopleOf((int) $cid) as $p) $people[$p] = true;
        $circles = (int) $db->query("SELECT COUNT(*) FROM circles WHERE status = 'open'")->fetchColumn();
        $inCycles = (int) $db->query("SELECT COUNT(*) FROM circles ci WHERE ci.status = 'open' AND ci.cycle_id > 0 AND EXISTS (SELECT 1 FROM cycles c WHERE c.id = ci.cycle_id AND c.status <> 'closed')")->fetchColumn();
        $placed = (int) $db->query("SELECT COUNT(DISTINCT cm.user_id) FROM circle_members cm JOIN circles ci ON ci.id = cm.circle_id WHERE ci.status = 'open' AND cm.status = 'active'")->fetchColumn();
        return ['by_status' => $by, 'open' => $by['forming'] + $by['active'], 'members' => count($people),
                'circles' => $circles, 'circles_in_cycles' => $inCycles, 'vanguards_placed' => $placed];
    }

    /* ══ The cycle's COI circles (ADR 0065) ══════════════════════════════ */

    /**
     * The open circles in this cycle, each with its Lead, seats, next session,
     * and over the last 90 days the Influence Sessions held and the share of
     * marked places that were attended. Counts and names only: never a member's
     * commitment or a miss reason.
     */
    public static function circlesOf(int $id): array
    {
        $db = Database::pdo();
        $st = $db->prepare("SELECT c.*, u.name AS lead_name, (SELECT COUNT(*) FROM circle_members m WHERE m.circle_id = c.id AND m.status = 'active') AS taken
                            FROM circles c LEFT JOIN lms_users u ON u.id = c.lead_id WHERE c.cycle_id = ? AND c.status = 'open' ORDER BY c.name");
        $st->execute([$id]);
        $since = gmdate('Y-m-d H:i:s', time() - 90 * 86400);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
            $cid = (int) $c['id'];
            $held = $db->prepare("SELECT COUNT(*) FROM circle_sessions WHERE circle_id = ? AND status = 'held' AND scheduled_at >= ?");
            $held->execute([$cid, $since]);
            $att = ['attended' => 0, 'marked' => 0];
            try {
                $a = $db->prepare("SELECT ms.attendance, COUNT(*) FROM mentor_sessions ms JOIN circle_sessions cs ON cs.id = ms.circle_session_id
                                   WHERE cs.circle_id = ? AND cs.scheduled_at >= ? AND ms.attendance IN ('attended','missed') GROUP BY ms.attendance");
                $a->execute([$cid, $since]);
                foreach ($a->fetchAll(PDO::FETCH_NUM) as [$k, $n]) { $att['marked'] += (int) $n; if ($k === 'attended') $att['attended'] += (int) $n; }
            } catch (Throwable $e) {}
            $next = null;
            try { $n = CircleSessions::next($cid); if ($n) $next = (string) $n['scheduled_at']; } catch (Throwable $e) {}
            $out[] = ['id' => $cid, 'name' => (string) $c['name'], 'lead_id' => (int) $c['lead_id'], 'lead_name' => (string) ($c['lead_name'] ?? ''),
                      'level' => (string) $c['level'], 'level_label' => Circles::levelLabel((string) $c['level']),
                      'meets' => (string) $c['meets'], 'taken' => (int) $c['taken'], 'size' => Circles::size(), 'seats_left' => max(0, Circles::size() - (int) $c['taken']),
                      'held_90' => (int) $held->fetchColumn(), 'attendance' => $att['marked'] ? (int) round(100 * $att['attended'] / $att['marked']) : null,
                      'next_session' => $next];
        }
        return $out;
    }

    /** Of a cycle's circles, those this member could ask to join now: their pool and level, a seat, not their own. */
    private static function circlesToAsk(int $uid, array $circles): array
    {
        if (!$circles) return [];
        $ok = [];
        foreach (Circles::findFor($uid, 200) as $f) if ($f['seats_left'] > 0) $ok[$f['id']] = true;
        return array_values(array_filter($circles, static fn($c) => isset($ok[$c['id']])));
    }

    /** Circles staff may attach: open, in no other open cycle. Name, Lead, level and seats only. */
    public static function attachable(): array
    {
        self::ensure();
        $rows = Database::pdo()->query("SELECT c.id, c.name, c.level, c.cycle_id, u.name AS lead_name,
                (SELECT COUNT(*) FROM circle_members m WHERE m.circle_id = c.id AND m.status = 'active') AS taken
            FROM circles c LEFT JOIN lms_users u ON u.id = c.lead_id WHERE c.status = 'open'
              AND (c.cycle_id = 0 OR NOT EXISTS (SELECT 1 FROM cycles y WHERE y.id = c.cycle_id AND y.status <> 'closed')) ORDER BY c.name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'lead_name' => (string) ($r['lead_name'] ?? ''),
            'level_label' => Circles::levelLabel((string) $r['level']), 'taken' => (int) $r['taken']], $rows);
    }

    /**
     * Put a COI circle in this cycle. Staff only, audited; never the circle's own
     * Lead placing their circle. A circle already in another open cycle is moved
     * only by taking it out of that one first. Its members and Lead are told.
     */
    public static function attachCircle(int $id, int $circleId, string $actor, int $actorUid = 0): array
    {
        $cy = self::find($id);
        if (!$cy) return self::no('not_found', 'No such cycle.');
        if ($cy['status'] === 'closed') return self::no('closed', 'This cycle has closed.');
        $ci = Circles::get($circleId);
        if (!$ci || (string) $ci['status'] !== 'open') return self::no('not_found', 'Choose an open COI circle.');
        if ((int) $ci['lead_id'] === $actorUid && $actorUid > 0 && !AdminRoles::alone($actorUid, 'people', 'Put a circle they lead in a cycle', 'cycle:' . $id)) return self::no('own_record', 'You lead this circle: somebody else places it in a cycle.');
        $cur = (int) ($ci['cycle_id'] ?? 0);
        if ($cur === $id) return ['ok' => true, 'unchanged' => true, 'cycle' => self::find($id, true)];
        if ($cur > 0) { $other = self::find($cur); if ($other && $other['status'] !== 'closed') return self::no('taken', 'That circle is in "' . $other['name'] . '". Take it out of that cycle first.'); }
        Database::pdo()->prepare('UPDATE circles SET cycle_id = ? WHERE id = ?')->execute([$id, $circleId]);
        AdminAudit::log('people', 'cycle_circle_add', 'cycle:' . $id, 'Put the COI circle "' . $ci['name'] . '" in "' . $cy['name'] . '"', null, $actor, AdminAudit::changes(['circle:' . $circleId => $cur], ['circle:' . $circleId => $id]));
        foreach (array_merge([(int) $ci['lead_id']], array_map(static fn($m) => (int) $m['user_id'], Circles::members($circleId))) as $p) {
            if ($p > 0) self::tell($p, 'Your circle is part of a Cycle of Influence', 'Your COI circle "' . $ci['name'] . '" is now part of "' . $cy['name'] . '": ' . $cy['purpose'], 'cycle-circle:' . $id . ':' . $circleId . ':' . $p);
        }
        return ['ok' => true, 'cycle' => self::find($id, true)];
    }

    /** Take a circle out of its cycle. The circle and its members are untouched. */
    public static function detachCircle(int $id, int $circleId, string $actor, int $actorUid = 0): array
    {
        $cy = self::find($id);
        if (!$cy) return self::no('not_found', 'No such cycle.');
        $ci = Circles::get($circleId);
        if (!$ci || (int) ($ci['cycle_id'] ?? 0) !== $id) return self::no('not_found', 'That circle is not in this cycle.');
        if ((int) $ci['lead_id'] === $actorUid && $actorUid > 0 && !AdminRoles::alone($actorUid, 'people', 'Took a circle they lead out of a cycle', 'cycle:' . $id)) return self::no('own_record', 'You lead this circle: somebody else takes it out of a cycle.');
        Database::pdo()->prepare('UPDATE circles SET cycle_id = 0 WHERE id = ?')->execute([$circleId]);
        AdminAudit::log('people', 'cycle_circle_remove', 'cycle:' . $id, 'Took the COI circle "' . $ci['name'] . '" out of "' . $cy['name'] . '"', null, $actor, AdminAudit::changes(['circle:' . $circleId => $id], ['circle:' . $circleId => 0]));
        return ['ok' => true, 'cycle' => self::find($id, true)];
    }

    /** A member in a cycle asks to join one of its circles: the circle's own request, which its Lead answers. */
    public static function askCircle(int $uid, int $id, int $circleId, string $note = ''): array
    {
        $cy = self::find($id);
        if (!$cy || $cy['status'] === 'closed') return self::no('not_found', 'That cycle is not open.');
        if (!in_array($uid, self::peopleOf($id), true)) return self::no('forbidden', 'Join the cycle first.');
        if (!in_array($circleId, array_column($cy['circles'], 'id'), true)) return self::no('not_found', 'That circle is not in this cycle.');
        $r = Circles::ask($uid, $circleId, $note !== '' ? $note : 'Through the cycle "' . $cy['name'] . '".');
        return $r['ok'] ? ['ok' => true] : self::no('refused', (string) ($r['error'] ?? 'That circle cannot take you.'));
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
            if ($co === $actorUid && !AdminRoles::alone($actorUid, 'people', 'Made themselves coordinator of a new cycle', 'cycle:new')) return self::no('own_record', 'Somebody else makes you a cycle’s coordinator.');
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
        if ($uid > 0 && $uid === $actorUid && !AdminRoles::alone($actorUid, 'people', 'Made themselves a cycle’s coordinator', 'cycle:' . $id)) return self::no('own_record', 'Somebody else makes you a cycle’s coordinator.');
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
        $already = self::peopleOf($id);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $uid) {
            if (in_array((int) $uid, $already, true)) continue;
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
        if (($s === '' && !in_array($uid, self::peopleOf($id), true)) || $s === 'declined' || $s === 'left') return ['ok' => true, 'unchanged' => true];
        if ($cy['coordinator_id'] === $uid && $cy['status'] !== 'closed') return self::no('coordinator', 'You coordinate this cycle. Ask the team to name another coordinator first.');
        if ($s === '' && in_array($uid, self::peopleOf($id), true)) return self::no('circle', 'You are in this cycle through your COI circle. Leaving the circle takes you out of the cycle.');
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
            foreach (array_diff(self::peopleOf($id), [max(0, $uid)]) as $mu) self::tell((int) $mu, self::ACTIVITIES[$kind] . ' in ' . $cy['name'], $title . ' (' . $day . ').', 'cycle-act:' . $aid . ':' . $mu);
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
