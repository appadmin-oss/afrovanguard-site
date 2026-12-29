<?php
/**
 * lib/Circles.php — Circles of Influence: one Circle Lead and up to five Vanguards.
 *
 * The plan is docs/circle-of-influence-PLAN.md; the decision is ADR 0013.
 *
 * A PLACE IN A CIRCLE IS A MENTORSHIP. When a Vanguard joins, an active `mentorships`
 * row is kept between the Lead and the Vanguard, with `circle_id` set. Levels,
 * Promotion, Accountability, consistency and MemberEvaluation already read that
 * table, so a circle is counted everywhere without a second system to drift.
 * Leaving, removal and closing end the row.
 *
 * What only a circle has: a name, a seat limit, the level it is for, and
 * COI partners. Partners are groups of two (or one three, when the
 * number is odd) that share a `pair_no`; they are re-made in joining order when
 * somebody joins or leaves, and the Lead can set them by hand.
 *
 * Rules (AvRules, Studio > Rules): circles.size, circles.lead_level_gap,
 * circles.max_led, circles.one_circle_per_member.
 */
declare(strict_types=1);

final class Circles
{
    public const STATUS = ['open', 'closed'];
    /** circle_members.status */
    public const MEMBER_STATUS = ['pending', 'active', 'declined', 'left', 'removed'];

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        Mentorship::ensure();
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS circles (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name VARCHAR(120) NOT NULL DEFAULT '',
            lead_id INTEGER NOT NULL DEFAULT 0,
            level VARCHAR(8) NOT NULL DEFAULT '',
            segment VARCHAR(12) NOT NULL DEFAULT 'org',
            focus VARCHAR(255) NOT NULL DEFAULT '',
            meets VARCHAR(120) NOT NULL DEFAULT '',
            about TEXT,
            status VARCHAR(12) NOT NULL DEFAULT 'open',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            closed_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS circle_members (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            circle_id INTEGER NOT NULL DEFAULT 0,
            user_id INTEGER NOT NULL DEFAULT 0,
            status VARCHAR(12) NOT NULL DEFAULT 'pending',
            note VARCHAR(600) NOT NULL DEFAULT '',
            mentorship_id INTEGER NOT NULL DEFAULT 0,
            pair_no INTEGER NOT NULL DEFAULT 0,
            pair_set_by_lead INTEGER NOT NULL DEFAULT 0,
            reason VARCHAR(400) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            joined_at VARCHAR(32) NOT NULL DEFAULT '',
            left_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        foreach (['CREATE INDEX IF NOT EXISTS ix_circles_lead ON circles(lead_id, status)',
                  'CREATE INDEX IF NOT EXISTS ix_circle_members_circle ON circle_members(circle_id, status)',
                  'CREATE INDEX IF NOT EXISTS ix_circle_members_user ON circle_members(user_id, status)'] as $ix) { try { Database::execSchema($pdo, $ix); } catch (Throwable $e) {} }
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS circle_move_requests (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL DEFAULT 0,
            circle_id INTEGER NOT NULL DEFAULT 0,
            reason VARCHAR(600) NOT NULL DEFAULT '',
            status VARCHAR(12) NOT NULL DEFAULT 'open',
            note VARCHAR(400) NOT NULL DEFAULT '',
            closed_by VARCHAR(191) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT '',
            closed_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        try { Database::execSchema($pdo, 'CREATE INDEX IF NOT EXISTS ix_circle_moves ON circle_move_requests(status, user_id)'); } catch (Throwable $e) {}
        try {
            if (!Database::columnExists('mentorships', 'circle_id')) $pdo->exec('ALTER TABLE mentorships ADD COLUMN circle_id INTEGER NOT NULL DEFAULT 0');
        } catch (Throwable $e) { /* already there */ }
        /* The generational model (ADR 0141): when the Lead took the circle, and when they were last warned about missed sessions. */
        foreach (['lead_since' => "VARCHAR(32) NOT NULL DEFAULT ''", 'lead_warned_at' => "VARCHAR(32) NOT NULL DEFAULT ''"] as $col => $def) {
            try { if (!Database::columnExists('circles', $col)) $pdo->exec('ALTER TABLE circles ADD COLUMN ' . $col . ' ' . $def); } catch (Throwable $e) { /* already there */ }
        }
    }

    /* ── rules ─────────────────────────────────────────────────── */

    private static function rule(string $k, int $d): int
    {
        if (!class_exists('AvRules')) return $d;
        $v = AvRules::get($k);
        return $v === null ? $d : (int) $v;
    }
    public static function size(): int { return max(2, min(12, self::rule('circles.size', 5))); }
    public static function leadGap(): int { return max(0, min(6, self::rule('circles.lead_level_gap', 1))); }
    public static function maxLed(): int { return max(1, min(10, self::rule('circles.max_led', 1))); }
    public static function oneCircle(): bool { return self::rule('circles.one_circle_per_member', 1) === 1; }
    /** How many levels under its own a circle opened for one level also takes (ADR 0132). */
    /** The generational model (ADR 0141): the site forms circles and every member leads the next generation. 0 turns it off. */
    public static function generational(): bool { return self::rule('circles.generational', 1) === 1; }
    /** Half-months in a row with no session held before a Lead hands over (ADR 0141). 0 turns hand-over off. */
    public static function missedLimit(): int { return max(0, min(6, self::rule('circles.lead_missed_limit', 3))); }
    public static function reachBelow(): int { return max(0, min(6, self::rule('circles.reach_below', 2))); }

    /**
     * Whether a circle for $circleLevel takes a member at $memberLevel (ADR 0132): a
     * circle for every level ('') takes anyone in its pool; a circle for one level
     * takes that level and up to reachBelow() levels under it, never above.
     */
    public static function fits(string $circleLevel, string $memberLevel): bool
    {
        if ($circleLevel === '') return true;
        $c = self::rank($circleLevel); $m = self::rank($memberLevel);
        return $c >= 0 && $m >= 0 && $m <= $c && $c - $m <= self::reachBelow();
    }

    /** "Every level" for a circle open to all, else the level's name. */
    public static function levelLabel(string $level): string
    {
        return $level === '' ? 'Every level' : Levels::labelOf($level);
    }

    /** Who may join a circle, in words: "any Vanguard in your pool", or a level and the levels under it. */
    public static function whoMayJoin(string $level): string
    {
        if ($level === '') return 'Any Vanguard in your pool';
        $n = self::reachBelow();
        return 'Vanguards at ' . Levels::labelOf($level) . ($n > 0 ? ' or up to ' . $n . ' level' . ($n === 1 ? '' : 's') . ' below' : '') . ' in your pool';
    }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }

    /** Position of a level on the ladder, or -1. */
    private static function rank(string $level): int
    {
        $i = array_search($level, Levels::order(), true);
        return $i === false ? -1 : (int) $i;
    }

    /* ── reads ─────────────────────────────────────────────────── */

    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM circles WHERE id = ?'); $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function seatsTaken(int $circleId): int
    {
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM circle_members WHERE circle_id = ? AND status = 'active'");
        $st->execute([$circleId]);
        return (int) $st->fetchColumn();
    }

    /** The member's current place (pending or active), as a member, or null. */
    public static function placeOf(int $uid): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM circle_members WHERE user_id = ? AND status IN ('pending','active') ORDER BY (status = 'active') DESC, id DESC LIMIT 1");
        $st->execute([$uid]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Circles a member may ask to join: open, their pool, one that fits their level (fits()), not led by them. */
    public static function findFor(int $uid, int $limit = 60): array
    {
        self::ensure();
        $seg = Mentorship::segmentOf($uid);
        $level = Levels::of($uid);
        $st = Database::pdo()->prepare("SELECT c.*, u.name AS lead_name,
                (SELECT COUNT(*) FROM circle_members m WHERE m.circle_id = c.id AND m.status = 'active') AS taken
            FROM circles c JOIN lms_users u ON u.id = c.lead_id
            WHERE c.status = 'open' AND c.segment = ? AND c.lead_id <> ?
            ORDER BY c.created_at DESC");
        $st->execute([$seg, $uid]);
        $mine = self::placeOf($uid);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
            if (!self::fits((string) $c['level'], $level)) continue;
            if (count($out) >= max(1, min(200, $limit))) break;
            $c['seats_left'] = max(0, self::size() - (int) $c['taken']);
            $c['my_status'] = ($mine && (int) $mine['circle_id'] === (int) $c['id']) ? (string) $mine['status'] : '';
            $out[] = self::shape($c);
        }
        return $out;
    }

    /**
     * Open circles in the member's pool that do not fit their level, with a seat left (P47).
     * Read-only for the member: they cannot join these. The page shows them so a
     * newcomer with no circle at their level still sees the circles that run.
     */
    public static function othersFor(int $uid, int $limit = 12): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT c.*, u.name AS lead_name,
                (SELECT COUNT(*) FROM circle_members m WHERE m.circle_id = c.id AND m.status = 'active') AS taken
            FROM circles c JOIN lms_users u ON u.id = c.lead_id
            WHERE c.status = 'open' AND c.segment = ? AND c.lead_id <> ?
            ORDER BY c.created_at DESC");
        $st->execute([Mentorship::segmentOf($uid), $uid]);
        $level = Levels::of($uid);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
            if (self::fits((string) $c['level'], $level)) continue;
            if (count($out) >= max(1, min(60, $limit))) break;
            $c['seats_left'] = max(0, self::size() - (int) $c['taken']);
            $out[] = self::shape($c);
        }
        return $out;
    }

    private static function shape(array $c): array
    {
        $lead = (string) ($c['lead_name'] ?? '');
        return [
            'id' => (int) $c['id'], 'name' => (string) $c['name'], 'lead_id' => (int) $c['lead_id'], 'lead_name' => $lead,
            'initial' => mb_strtoupper(mb_substr($lead !== '' ? $lead : (string) $c['name'], 0, 1)),
            'level' => (string) $c['level'], 'level_label' => self::levelLabel((string) $c['level']),
            'who_may_join' => self::whoMayJoin((string) $c['level']),
            'focus' => array_values(array_filter(array_map('trim', explode(',', (string) $c['focus'])))),
            'meets' => (string) $c['meets'], 'about' => (string) ($c['about'] ?? ''), 'status' => (string) $c['status'],
            'size' => self::size(), 'taken' => (int) ($c['taken'] ?? 0), 'seats_left' => (int) ($c['seats_left'] ?? 0),
            'my_status' => (string) ($c['my_status'] ?? ''),
        ];
    }

    /** Active and pending members, joining order, with names and pair numbers. */
    public static function members(int $circleId, bool $withPending = false): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT m.*, u.name, u.email FROM circle_members m JOIN lms_users u ON u.id = m.user_id
            WHERE m.circle_id = ? AND m.status IN (" . ($withPending ? "'active','pending'" : "'active'") . ") ORDER BY m.status = 'pending', m.joined_at, m.id");
        $st->execute([$circleId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** The member's COI partners (the others sharing their pair_no). */
    public static function partnersOf(int $uid): array
    {
        $p = self::placeOf($uid);
        if (!$p || $p['status'] !== 'active') return [];
        /* "Paired as soon as the circle has two members" must hold however the members
           came in (a staff placement, an import): an unpaired place in a circle of two
           or more is paired now. */
        if ((int) $p['pair_no'] === 0 && self::seatsTaken((int) $p['circle_id']) >= 2) {
            self::repair((int) $p['circle_id']);
            $p = self::placeOf($uid);
            if (!$p) return [];
        }
        if ((int) $p['pair_no'] === 0) return [];
        $st = Database::pdo()->prepare("SELECT u.id, u.name FROM circle_members m JOIN lms_users u ON u.id = m.user_id
            WHERE m.circle_id = ? AND m.status = 'active' AND m.pair_no = ? AND m.user_id <> ? ORDER BY m.joined_at, m.id");
        $st->execute([(int) $p['circle_id'], (int) $p['pair_no'], $uid]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** The member's view: their circle, Lead, members and partners — or null. */
    public static function mine(int $uid): ?array
    {
        $p = self::placeOf($uid);
        if (!$p) return null;
        $c = self::get((int) $p['circle_id']);
        if (!$c) return null;
        $st = Database::pdo()->prepare('SELECT name FROM lms_users WHERE id = ?'); $st->execute([(int) $c['lead_id']]);
        $c['lead_name'] = (string) $st->fetchColumn();
        $c['taken'] = self::seatsTaken((int) $c['id']);
        $out = self::shape($c);
        $out['my_status'] = (string) $p['status'];
        $out['members'] = $p['status'] === 'active' ? array_map(static fn($m) => ['id' => (int) $m['user_id'], 'name' => (string) $m['name']], self::members((int) $c['id'])) : [];
        $out['partners'] = array_map(static fn($m) => ['id' => (int) $m['id'], 'name' => (string) $m['name']], self::partnersOf($uid));
        return $out;
    }

    /**
     * Every COI request waiting on this person, and the ones they are waiting
     * on, for the portal's Circle of Influence page and Today's "Needs you".
     * They were only on /coi/ and the mentor portal, so a Lead or mentor who
     * lives in the portal never saw anybody asking.
     *
     *   to_answer.circle   join requests to the circles they lead (Accept / Decline)
     *   to_answer.mentor   members asking them to be their mentor: [id, name, message], answered
 *                      in the portal (coi/api.php respond), so a member with no mentor
 *                      portal is never sent to a page that cannot answer them
     *   asked.circle       the circle they asked to join, still waiting on its Lead
     *   asked.mentor       mentors they asked, still waiting
     */
    public static function waiting(int $uid): array
    {
        $out = ['to_answer' => ['circle' => [], 'mentor' => []], 'asked' => ['circle' => null, 'mentor' => []], 'total' => 0];
        if ($uid <= 0) return $out;
        try {
            foreach (self::led($uid) as $c) {
                foreach ($c['requests'] as $rq) $out['to_answer']['circle'][] = ['row_id' => (int) $rq['row_id'], 'name' => (string) $rq['name'], 'note' => (string) $rq['note'], 'circle_id' => (int) $c['id'], 'circle' => (string) $c['name']];
            }
            $mine = self::mine($uid);
            if ($mine && (string) ($mine['my_status'] ?? '') === 'pending') $out['asked']['circle'] = ['id' => (int) $mine['id'], 'name' => (string) $mine['name'], 'lead' => (string) ($mine['lead_name'] ?? '')];
        } catch (Throwable $e) { error_log('[circles] waiting: ' . $e->getMessage()); }
        if (class_exists('Mentorship')) {
            try {
                foreach (Mentorship::myMentees($uid) as $m) if ($m['status'] === 'pending') $out['to_answer']['mentor'][] = ['id' => (int) $m['id'], 'name' => (string) $m['name'], 'message' => (string) $m['message']];
                foreach (Mentorship::myMentors($uid) as $m) if ($m['status'] === 'pending') $out['asked']['mentor'][] = ['id' => (int) $m['id'], 'name' => (string) $m['name']];
            } catch (Throwable $e) { error_log('[circles] waiting mentors: ' . $e->getMessage()); }
        }
        $out['total'] = count($out['to_answer']['circle']) + count($out['to_answer']['mentor']);
        return $out;
    }

    /** The circles this person leads (open first), with members and requests. */
    public static function led(int $leadId): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM circles WHERE lead_id = ? AND status = 'open' ORDER BY id");
        $st->execute([$leadId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
            $c['taken'] = self::seatsTaken((int) $c['id']);
            $c['seats_left'] = max(0, self::size() - $c['taken']);
            $row = self::shape($c);
            $row['members'] = []; $row['requests'] = [];
            foreach (self::members((int) $c['id'], true) as $m) {
                $item = ['row_id' => (int) $m['id'], 'id' => (int) $m['user_id'], 'name' => (string) $m['name'], 'note' => (string) $m['note'], 'pair_no' => (int) $m['pair_no']];
                if ($m['status'] === 'active') $row['members'][] = $item; else $row['requests'][] = $item;
            }
            $out[] = $row;
        }
        return $out;
    }

    /** Can this person open a circle for $level ('' = every level)? Null when yes, else the reason. */
    public static function whyCannotLead(int $leadId, string $level, bool $bySystem = false): ?string
    {
        self::ensure();
        $p = Mentorship::profile($leadId);
        /* In the generational model the site makes every member the Lead of the next generation: no mentor profile needed. */
        $grown = $bySystem && self::generational() && $level === '';
        if (!$grown && (!$p || (string) ($p['approval'] ?? '') !== 'approved')) return 'Only an approved mentor can lead a circle. Publish a mentor profile first; staff approve it.';
        if ($level !== '' && self::rank($level) < 0) return 'Choose the level of the Vanguards this circle is for, or every level.';
        $gap = self::leadGap();
        if ($level !== '' && self::rank(Levels::of($leadId)) - self::rank($level) < $gap) {
            return 'A Circle Lead must be at least ' . $gap . ' level' . ($gap === 1 ? '' : 's') . ' above the members. Your level is ' . Levels::labelOf(Levels::of($leadId)) . '.';
        }
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM circles WHERE lead_id = ? AND status = 'open'"); $st->execute([$leadId]);
        if ((int) $st->fetchColumn() >= self::maxLed()) return 'You already lead ' . self::maxLed() . ' circle' . (self::maxLed() === 1 ? '' : 's') . ', the most one person may lead.';
        return null;
    }

    /* ── the Lead's actions ────────────────────────────────────── */

    /**
     * A member's own request to open a circle (the COI page). In the generational
     * model circles are formed by the site, so members cannot open one (ADR 0141).
     */
    public static function memberOpen(int $leadId, array $in): array
    {
        if (self::generational()) return ['ok' => false, 'error' => 'Circles are formed by the site now. Everyone is placed in a circle, and every member goes on to lead the next generation.'];
        return self::open($leadId, $in);
    }

    /** A member asking to join (the COI page). In the generational model the site places everyone, oldest account first (ADR 0141). */
    public static function memberAsk(int $uid, int $circleId, string $note): array
    {
        if (self::generational()) return ['ok' => false, 'error' => 'You do not need to ask: the site places everyone in a circle within a day, oldest account first.'];
        return self::ask($uid, $circleId, $note);
    }

    public static function open(int $leadId, array $in, bool $bySystem = false): array
    {
        self::ensure();
        $name = trim((string) ($in['name'] ?? ''));
        $level = trim((string) ($in['level'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) return ['ok' => false, 'error' => 'Give the circle a name (up to 120 characters).'];
        if ($why = self::whyCannotLead($leadId, $level, $bySystem)) return ['ok' => false, 'error' => $why];
        $db = Database::pdo();
        $db->prepare('INSERT INTO circles (name, lead_id, level, segment, focus, meets, about, status, created_at, lead_since) VALUES (?,?,?,?,?,?,?,?,?,?)')
           ->execute([$name, $leadId, $level, Mentorship::segmentOf($leadId), mb_substr(trim((string) ($in['focus'] ?? '')), 0, 255),
                      mb_substr(trim((string) ($in['meets'] ?? '')), 0, 120), mb_substr(trim((string) ($in['about'] ?? '')), 0, 2000), 'open', self::now(), self::now()]);
        $id = (int) $db->lastInsertId();
        self::emit('circle.opened', ['circle_id' => $id, 'lead_id' => $leadId]);
        return ['ok' => true, 'id' => $id];
    }

    /** The Lead's circle row by id, or null when it is not theirs or not open. */
    private static function ownOpen(int $leadId, int $circleId): ?array
    {
        $c = self::get($circleId);
        return ($c && (int) $c['lead_id'] === $leadId && $c['status'] === 'open') ? $c : null;
    }

    public static function respond(int $leadId, int $rowId, bool $accept): array
    {
        self::ensure();
        $db = Database::pdo();
        $st = $db->prepare("SELECT * FROM circle_members WHERE id = ? AND status = 'pending'"); $st->execute([$rowId]);
        $m = $st->fetch(PDO::FETCH_ASSOC);
        if (!$m) return ['ok' => false, 'error' => 'That request is no longer waiting.'];
        $c = self::ownOpen($leadId, (int) $m['circle_id']);
        if (!$c) return ['ok' => false, 'error' => 'Only the Lead of an open circle can answer its requests.'];
        if (!$accept) {
            $db->prepare("UPDATE circle_members SET status = 'declined', left_at = ? WHERE id = ?")->execute([self::now(), $rowId]);
            self::notify((int) $m['user_id'], 'Your request to join ' . $c['name'], 'The Circle Lead could not take you into "' . $c['name'] . '" this time. Find another circle on the COI page.');
            return ['ok' => true, 'status' => 'declined'];
        }
        if (self::seatsTaken((int) $c['id']) >= self::size()) return ['ok' => false, 'error' => 'The circle is full. Remove a member or decline this request.'];
        // What was true when they asked may not be now: a promotion, a new pool, a place elsewhere.
        if ($why = self::whyCannotPlace((int) $m['user_id'], $c)) return ['ok' => false, 'error' => 'This request can no longer be accepted: ' . $why . ' Decline it instead.'];
        if (self::oneCircle()) {
            $q = Database::pdo()->prepare("SELECT 1 FROM circle_members WHERE user_id = ? AND status = 'active' AND circle_id <> ?");
            $q->execute([(int) $m['user_id'], (int) $c['id']]);
            if ($q->fetchColumn()) return ['ok' => false, 'error' => 'This member is now in another circle. Decline the request.'];
        }
        $msId = self::activate($c, $rowId, (int) $m['user_id']);
        self::notify((int) $m['user_id'], 'Welcome to ' . $c['name'], 'You are now in the circle "' . $c['name'] . '". Your Circle Lead and your COI partner are on the COI page.' . ' ' . CoiCharter::emailLine());
        return ['ok' => true, 'status' => 'active', 'mentorship_id' => $msId];
    }

    /** Make a waiting row an active place: the mentorship with the Lead, then partners. */
    private static function activate(array $c, int $rowId, int $uid): int
    {
        $db = Database::pdo();
        $now = self::now();
        $db->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status, message, created_at, updated_at, segment, origin, circle_id) VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([(int) $c['lead_id'], $uid, 'active', 'Circle: ' . $c['name'], $now, $now, (string) $c['segment'], 'circle', (int) $c['id']]);
        $msId = (int) $db->lastInsertId();
        $db->prepare("UPDATE circle_members SET status = 'active', mentorship_id = ?, joined_at = ? WHERE id = ?")->execute([$msId, $now, $rowId]);
        self::repair((int) $c['id']);
        self::emit('circle.joined', ['circle_id' => (int) $c['id'], 'user_id' => $uid]);
        return $msId;
    }

    public static function remove(int $leadId, int $circleId, int $memberId, string $reason): array
    {
        self::ensure();
        if (!self::ownOpen($leadId, $circleId)) return ['ok' => false, 'error' => 'Only the Lead of an open circle can remove a member.'];
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) return ['ok' => false, 'error' => 'Say why the member is leaving the circle. They will see it.'];
        $r = self::endPlace($circleId, $memberId, 'removed', $reason);
        if ($r['ok']) self::closeMovesFor($memberId, 'Closed: the member was removed from the circle.');
        if ($r['ok']) self::notify($memberId, 'You have left a circle', 'Your Circle Lead has taken you out of the circle. The reason given: ' . $reason . ' You can find another circle on the COI page, and you can appeal through the safeguarding desk if this was unfair.');
        return $r;
    }

    /** Set partners by hand: [user_id => pair_no]. Each group must be 2 or 3 people, from this circle. */
    public static function setPairs(int $leadId, int $circleId, array $pairs): array
    {
        self::ensure();
        if (!self::ownOpen($leadId, $circleId)) return ['ok' => false, 'error' => 'Only the Lead of an open circle can set its partners.'];
        $ids = array_map(static fn($m) => (int) $m['user_id'], self::members($circleId));
        $clean = [];
        foreach ($pairs as $uid => $no) { $uid = (int) $uid; $no = (int) $no; if (!in_array($uid, $ids, true) || $no < 1) return ['ok' => false, 'error' => 'Every partner must be a member of this circle.']; $clean[$uid] = $no; }
        if (count($clean) !== count($ids)) return ['ok' => false, 'error' => 'Give every member a partner group.'];
        foreach (array_count_values($clean) as $n) if ($n < 2 || $n > 3) return ['ok' => false, 'error' => 'Each partner group needs two or three people.'];
        $up = Database::pdo()->prepare("UPDATE circle_members SET pair_no = ?, pair_set_by_lead = 1 WHERE circle_id = ? AND user_id = ? AND status = 'active'");
        foreach ($clean as $uid => $no) $up->execute([$no, $circleId, $uid]);
        return ['ok' => true];
    }

    /**
     * Annul every open circle (the COI register's first load, ADR 0142 amendment 3). Members' places
     * and their mentorships end, requests are declined, sessions still to come are cancelled, and the
     * circle is closed. Its history (sessions held, attendance) stays. Nobody is notified here: the
     * register tells whoever is left without a place once it has placed people again.
     * @return array{closed:int, people:list<int>}
     */
    public static function annulAll(string $reason): array
    {
        self::ensure();
        $db = Database::pdo(); $now = self::now();
        $people = []; $closed = 0;
        foreach ($db->query("SELECT * FROM circles WHERE status = 'open' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
            $cid = (int) $c['id'];
            $people[] = (int) $c['lead_id'];
            foreach (self::members($cid, true) as $m) {
                if ($m['status'] === 'pending') { $db->prepare("UPDATE circle_members SET status = 'declined', left_at = ? WHERE id = ?")->execute([$now, (int) $m['id']]); continue; }
                self::endPlace($cid, (int) $m['user_id'], 'left', $reason, false);
                self::closeMovesFor((int) $m['user_id'], 'Closed: the circle was annulled.');
                $people[] = (int) $m['user_id'];
            }
            try { $db->prepare("UPDATE circle_sessions SET status = 'cancelled' WHERE circle_id = ? AND status = 'scheduled' AND scheduled_at > ?")->execute([$cid, $now]); } catch (Throwable $e) {}
            $db->prepare("UPDATE circles SET status = 'closed', closed_at = ? WHERE id = ?")->execute([$now, $cid]);
            self::emit('circle.closed', ['circle_id' => $cid]);
            $closed++;
        }
        if ($closed) self::audit('circles_annul', 'all', 'The site annulled ' . $closed . ' circle' . ($closed === 1 ? '' : 's') . ' before loading the COI register.');
        return ['closed' => $closed, 'people' => array_values(array_unique(array_filter($people)))];
    }

    /** A message to one member (email and portal), as other circle notices. */
    public static function tell(int $uid, string $subject, string $body): void { self::notify($uid, $subject, $body); }

    public static function close(int $leadId, int $circleId, string $reason = ''): array
    {
        self::ensure();
        $c = self::ownOpen($leadId, $circleId);
        if (!$c) return ['ok' => false, 'error' => 'Only the Lead of an open circle can close it.'];
        foreach (self::members($circleId, true) as $m) {
            if ($m['status'] === 'pending') { Database::pdo()->prepare("UPDATE circle_members SET status = 'declined', left_at = ? WHERE id = ?")->execute([self::now(), (int) $m['id']]); continue; }
            self::endPlace($circleId, (int) $m['user_id'], 'left', 'The circle closed.' . ($reason !== '' ? ' ' . $reason : ''), false);
            self::closeMovesFor((int) $m['user_id'], 'Closed: the circle closed.');
            self::notify((int) $m['user_id'], $c['name'] . ' has closed', 'Your circle "' . $c['name'] . '" has closed. Find another circle on the COI page.');
        }
        Database::pdo()->prepare("UPDATE circles SET status = 'closed', closed_at = ? WHERE id = ?")->execute([self::now(), $circleId]);
        self::emit('circle.closed', ['circle_id' => $circleId]);
        return ['ok' => true];
    }

    /* ── the member's actions ──────────────────────────────────── */

    public static function ask(int $uid, int $circleId, string $note): array
    {
        self::ensure();
        $c = self::get($circleId);
        if (!$c || $c['status'] !== 'open') return ['ok' => false, 'error' => 'That circle is not open.'];
        if ((int) $c['lead_id'] === $uid) return ['ok' => false, 'error' => 'You lead this circle.'];
        if ((string) $c['segment'] !== Mentorship::segmentOf($uid)) return ['ok' => false, 'error' => 'That circle is not open to your account.'];
        if (!self::fits((string) $c['level'], Levels::of($uid))) return ['ok' => false, 'error' => 'That circle is for ' . Levels::labelOf((string) $c['level']) . '. Find a circle open to you.'];
        if (self::seatsTaken($circleId) >= self::size()) return ['ok' => false, 'error' => 'That circle is full. Try another.'];
        $mine = self::placeOf($uid);
        if ($mine && (int) $mine['circle_id'] === $circleId) return ['ok' => false, 'error' => $mine['status'] === 'active' ? 'You are already in this circle.' : 'You have already asked to join this circle.'];
        if ($mine && self::oneCircle()) return ['ok' => false, 'error' => $mine['status'] === 'active' ? 'You are already in a circle. Leave it before joining another.' : 'You are waiting to hear from another circle. Withdraw that request first.'];
        Database::pdo()->prepare("INSERT INTO circle_members (circle_id, user_id, status, note, created_at) VALUES (?,?,?,?,?)")
            ->execute([$circleId, $uid, 'pending', mb_substr(trim($note), 0, 600), self::now()]);
        self::notify((int) $c['lead_id'], 'A request to join ' . $c['name'], 'A Vanguard has asked to join your circle "' . $c['name'] . '". Accept or decline on the COI page.');
        return ['ok' => true];
    }

    /** Leave the circle, or withdraw a request that is still waiting. */
    public static function leave(int $uid, string $reason = ''): array
    {
        self::ensure();
        $mine = self::placeOf($uid);
        if (!$mine) return ['ok' => false, 'error' => 'You are not in a circle.'];
        if ($mine['status'] === 'pending') {
            Database::pdo()->prepare("UPDATE circle_members SET status = 'left', left_at = ? WHERE id = ?")->execute([self::now(), (int) $mine['id']]);
            return ['ok' => true, 'withdrawn' => true];
        }
        $c = self::get((int) $mine['circle_id']);
        $r = self::endPlace((int) $mine['circle_id'], $uid, 'left', mb_substr(trim($reason), 0, 400));
        if ($r['ok']) self::closeMovesFor($uid, 'Closed: the member left the circle.');
        if ($r['ok'] && $c) self::notify((int) $c['lead_id'], 'A member left ' . $c['name'], 'A member has left your circle "' . $c['name'] . '". Partners have been re-made for the others.');
        return $r;
    }

    /**
     * Ask staff for another circle. The reason goes to staff only, never to
     * the Lead: a member who is unhappy with their Lead must be able to say
     * so without the Lead reading it. One open request at a time.
     */
    public static function requestMove(int $uid, string $reason): array
    {
        self::ensure();
        $mine = self::placeOf($uid);
        if (!$mine || $mine['status'] !== 'active') return ['ok' => false, 'error' => 'You are not in a circle.'];
        if (self::openMoveRequest($uid)) return ['ok' => false, 'error' => 'You have already asked to move. Staff will be in touch.'];
        Database::pdo()->prepare("INSERT INTO circle_move_requests (user_id, circle_id, reason, status, created_at) VALUES (?,?,?,'open',?)")
            ->execute([$uid, (int) $mine['circle_id'], mb_substr(trim($reason), 0, 600), self::now()]);
        self::emit('circle.move_requested', ['user_id' => $uid]);
        return ['ok' => true];
    }

    /** A request to move ends with the place it was about. Nobody is emailed: there is nothing left to answer. */
    private static function closeMovesFor(int $uid, string $note): void
    {
        Database::pdo()->prepare("UPDATE circle_move_requests SET status = 'closed', note = ?, closed_by = 'system', closed_at = ? WHERE user_id = ? AND status = 'open'")
            ->execute([mb_substr($note, 0, 400), self::now(), $uid]);
    }

    public static function openMoveRequest(int $uid): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM circle_move_requests WHERE user_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
        $st->execute([$uid]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /* ── staff (Studio > Mentorship > Circles) ─────────────────── */

    /** Why $uid cannot take a seat in circle $c, or null when they can. */
    private static function whyCannotPlace(int $uid, ?array $c): ?string
    {
        if (!$c || $c['status'] !== 'open') return 'That circle is not open.';
        if ((int) $c['lead_id'] === $uid) return 'That person leads this circle.';
        $u = Database::pdo()->prepare("SELECT id FROM lms_users WHERE id = ? AND status = 'active'"); $u->execute([$uid]);
        if (!$u->fetchColumn()) return 'No active account with that id.';
        if ((string) $c['segment'] !== Mentorship::segmentOf($uid)) return 'That circle is in the other pool (org or external).';
        if (!self::fits((string) $c['level'], Levels::of($uid))) return 'That circle is for ' . Levels::labelOf((string) $c['level']) . '; this person is ' . Levels::labelOf(Levels::of($uid)) . '.';
        if (self::seatsTaken((int) $c['id']) >= self::size()) return 'That circle is full.';
        return null;
    }

    /**
     * Staff place a member with no circle into one with a seat. A request the
     * member had waiting elsewhere is withdrawn. The member and the Lead are told.
     */
    public static function staffPlace(int $uid, int $circleId, string $by, int $actorUid = 0): array
    {
        self::ensure();
        if ($actorUid > 0 && $actorUid === $uid && !AdminRoles::alone($actorUid, 'circles', 'Placed themselves in a circle', 'circle:' . $circleId)) return ['ok' => false, 'error' => 'This is about you, so somebody else must place you.'];
        $c = self::get($circleId);
        if ($why = self::whyCannotPlace($uid, $c)) return ['ok' => false, 'error' => $why];
        $mine = self::placeOf($uid);
        if ($mine && $mine['status'] === 'active') return ['ok' => false, 'error' => 'That person is already in a circle. Use Move instead.'];
        $db = Database::pdo();
        $now = self::now();
        $db->prepare("UPDATE circle_members SET status = 'left', left_at = ? WHERE user_id = ? AND status = 'pending'")->execute([$now, $uid]);
        $db->prepare("INSERT INTO circle_members (circle_id, user_id, status, note, created_at) VALUES (?,?,'pending',?,?)")
            ->execute([$circleId, $uid, mb_substr('Placed by staff (' . $by . ')', 0, 600), $now]);
        $msId = self::activate($c, (int) $db->lastInsertId(), $uid);
        self::notify($uid, 'Welcome to ' . $c['name'], 'You have been placed in the circle "' . $c['name'] . '". Your Circle Lead and your COI partner are on the COI page.' . ' ' . CoiCharter::emailLine());
        self::notify((int) $c['lead_id'], 'A new member in ' . $c['name'], 'A new member has been placed in your circle "' . $c['name'] . '". Partners have been re-made; see the COI page.');
        return ['ok' => true, 'mentorship_id' => $msId];
    }

    /**
     * Staff move a member from their circle to another, with a reason for the
     * record. The target is checked before the old place ends, so a refused
     * move leaves the member where they were. The old Lead is told the member
     * moved, not why. An open move request from the member is closed.
     */
    public static function staffMove(int $uid, int $toCircleId, string $reason, string $by, int $actorUid = 0): array
    {
        self::ensure();
        if ($actorUid > 0 && $actorUid === $uid && !AdminRoles::alone($actorUid, 'circles', 'Moved themselves to another circle', 'circle:' . $toCircleId)) return ['ok' => false, 'error' => 'This is about you, so somebody else must move you.'];
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) return ['ok' => false, 'error' => 'Say why the member is moving. It is kept for the record.'];
        $mine = self::placeOf($uid);
        if (!$mine || $mine['status'] !== 'active') return ['ok' => false, 'error' => 'That person is not in a circle. Use Place instead.'];
        if ((int) $mine['circle_id'] === $toCircleId) return ['ok' => false, 'error' => 'They are already in that circle.'];
        $to = self::get($toCircleId);
        if ($why = self::whyCannotPlace($uid, $to)) return ['ok' => false, 'error' => $why];
        $from = self::get((int) $mine['circle_id']);
        $r = self::endPlace((int) $mine['circle_id'], $uid, 'left', mb_substr('Moved by staff: ' . $reason, 0, 400));
        if (!$r['ok']) return $r;
        if ($from) self::notify((int) $from['lead_id'], 'A member moved from ' . $from['name'], 'Staff have moved a member from your circle "' . $from['name'] . '" to another circle. Partners have been re-made for the others.');
        $p = self::staffPlace($uid, $toCircleId, $by);
        if (!$p['ok']) return $p;
        // Reports not yet final follow the member: the old Lead loses them (ADR 0017).
        if (class_exists('InfluenceReports')) { try { InfluenceReports::followMember($uid); } catch (Throwable $e) { error_log('[circles] reports: ' . $e->getMessage()); } }
        $db = Database::pdo();
        $db->prepare("UPDATE circle_move_requests SET status = 'moved', note = ?, closed_by = ?, closed_at = ? WHERE user_id = ? AND status = 'open'")
            ->execute([mb_substr($reason, 0, 400), mb_substr($by, 0, 191), self::now(), $uid]);
        return ['ok' => true, 'mentorship_id' => $p['mentorship_id']];
    }

    /** Close a move request without moving. The member is told the note. */
    public static function closeMoveRequest(int $id, string $note, string $by, int $actorUid = 0): array
    {
        self::ensure();
        $note = trim($note);
        if (mb_strlen($note) < 5) return ['ok' => false, 'error' => 'Write a short note for the member. They are sent it.'];
        $db = Database::pdo();
        $st = $db->prepare("SELECT * FROM circle_move_requests WHERE id = ? AND status = 'open'"); $st->execute([$id]);
        $rq = $st->fetch(PDO::FETCH_ASSOC);
        if (!$rq) return ['ok' => false, 'error' => 'That request is not open.'];
        if ($actorUid > 0 && $actorUid === (int) $rq['user_id'] && !AdminRoles::alone($actorUid, 'circles', 'Answered their own move request', 'circle_move:' . $id)) return ['ok' => false, 'error' => 'This is your own request, so somebody else must answer it.'];
        $db->prepare("UPDATE circle_move_requests SET status = 'closed', note = ?, closed_by = ?, closed_at = ? WHERE id = ?")
            ->execute([mb_substr($note, 0, 400), mb_substr($by, 0, 191), self::now(), $id]);
        self::notify((int) $rq['user_id'], 'Your request to move circle', 'Staff have looked at your request to move to another circle. Their note: ' . $note);
        return ['ok' => true];
    }

    /** Open move requests, oldest first, with the member's name and circle. Staff only. */
    public static function moveRequests(): array
    {
        self::ensure();
        $rows = Database::pdo()->query("SELECT r.*, u.name, u.email, c.name AS circle_name, c.level FROM circle_move_requests r
            JOIN lms_users u ON u.id = r.user_id LEFT JOIN circles c ON c.id = r.circle_id WHERE r.status = 'open' ORDER BY r.created_at, r.id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'user_id' => (int) $r['user_id'], 'name' => (string) $r['name'], 'email' => (string) $r['email'],
            'circle_id' => (int) $r['circle_id'], 'circle' => (string) ($r['circle_name'] ?? ''), 'level' => (string) ($r['level'] ?? ''),
            'reason' => (string) $r['reason'], 'created_at' => (string) $r['created_at']], $rows);
    }

    /**
     * Every open circle in a pool for the Studio board: Lead, level, seats,
     * attendance at Influence Sessions over the last 8 weeks, the last session
     * held, and the plan's three flags.
     */
    public static function board(string $segment, ?int $now = null): array
    {
        self::ensure();
        $now = $now ?? time();
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT c.*, u.name AS lead_name FROM circles c JOIN lms_users u ON u.id = c.lead_id WHERE c.status = 'open' AND c.segment = ? ORDER BY c.level, c.name");
        $st->execute([$segment === 'external' ? 'external' : 'org']);
        $ladder = Levels::order();
        $top = (string) end($ladder);
        $hasSessions = class_exists('CircleSessions');
        if ($hasSessions) CircleSessions::ensure();
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
            $cid = (int) $c['id'];
            $c['taken'] = self::seatsTaken($cid);
            $c['seats_left'] = max(0, self::size() - $c['taken']);
            $row = self::shape($c);
            $row['members'] = array_map(static fn($m) => ['id' => (int) $m['user_id'], 'name' => (string) $m['name']], self::members($cid));
            $age = (int) floor(($now - (strtotime($c['created_at'] . ' UTC') ?: $now)) / 86400);
            $row['age_days'] = $age;
            $last = ''; $rate = null; $held = 0;
            if ($hasSessions) {
                $q = $pdo->prepare("SELECT MAX(scheduled_at) FROM circle_sessions WHERE circle_id = ? AND status = 'held'"); $q->execute([$cid]);
                $last = (string) ($q->fetchColumn() ?: '');
                $q = $pdo->prepare("SELECT s.attendance FROM mentor_sessions s JOIN circle_sessions cs ON cs.id = s.circle_session_id
                    WHERE cs.circle_id = ? AND cs.scheduled_at >= ? AND s.attendance IN ('attended','missed')");
                $q->execute([$cid, gmdate('Y-m-d H:i:s', $now - 56 * 86400)]);
                $marks = $q->fetchAll(PDO::FETCH_COLUMN) ?: [];
                if ($marks) $rate = (int) round(100 * count(array_filter($marks, static fn($a) => $a === 'attended')) / count($marks));
                $q = $pdo->prepare("SELECT COUNT(*) FROM circle_sessions WHERE circle_id = ? AND status = 'held'"); $q->execute([$cid]);
                $held = (int) $q->fetchColumn();
            }
            $row['last_session'] = $last;
            $row['sessions_held'] = $held;
            $row['attendance'] = $rate;
            $flags = [];
            if ((string) Levels::of((int) $c['lead_id']) !== $top && !self::heldFromAbove((int) $c['lead_id'])) $flags[] = ['key' => 'lead_unheld', 'label' => 'The Lead sits in no circle led by another Lead'];
            $quiet = $last === '' ? $age : (int) floor(($now - (strtotime($last . ' UTC') ?: $now)) / 86400);
            if ($age >= 21 && $quiet >= 21) $flags[] = ['key' => 'no_session', 'label' => $last === '' ? 'No session held yet, 21 days or more after opening' : 'No session held in ' . $quiet . ' days'];
            if ($age >= 30 && $c['taken'] < 3) $flags[] = ['key' => 'small', 'label' => 'Fewer than 3 members a month after opening'];
            $row['flags'] = $flags;
            $out[] = $row;
        }
        usort($out, static fn($a, $b) => count($b['flags']) <=> count($a['flags']));
        return $out;
    }

    /** The top of the ladder: nobody is above them, so nobody can lead a circle they sit in. */
    public static function isTop(int $uid): bool
    {
        $ladder = Levels::order();
        return self::leadGap() > 0 && (string) Levels::of($uid) === (string) end($ladder);
    }

    /**
     * Where a person stands in COI, the one answer every page uses:
     *   member   an active place in a circle (they may lead one too);
     *   lead     they lead an open circle and sit in none: that circle is theirs;
     *   pending  they asked to join and wait;
     *   none     neither.
     * needs_above: a Lead below the top with no circle of their own, for whom a circle
     * led from a level above is the next step (the Rule of Continuity). Never the top.
     * @return array{state:string, in_circle:bool, place:?array, led:list<array>, top:bool, needs_above:bool}
     */
    public static function standing(int $uid): array
    {
        $place = $uid > 0 ? self::placeOf($uid) : null;
        $led = $uid > 0 ? self::led($uid) : [];
        $top = $uid > 0 && self::isTop($uid);
        $member = $place && $place['status'] === 'active';
        $pending = $place && $place['status'] === 'pending';
        $state = $member ? 'member' : ($led ? 'lead' : ($pending ? 'pending' : 'none'));
        return ['state' => $state, 'in_circle' => $member || (bool) $led, 'place' => $place, 'led' => $led, 'top' => $top,
                'needs_above' => !$member && !$pending && (bool) $led && !$top];
    }

    /** Is $uid an active member of an open circle somebody else leads (the line above them, ADR 0132)? */
    public static function heldFromAbove(int $uid): bool
    {
        $p = self::placeOf($uid);
        if (!$p || $p['status'] !== 'active') return false;
        $c = self::get((int) $p['circle_id']);
        return $c && $c['status'] === 'open' && (int) $c['lead_id'] !== $uid;
    }

    /**
     * A promoted member's place in a circle for their old level ends: it is
     * below them now. Staff give them a place in a circle led from above (the
     * board flags a Lead without one). Returns true when a place was ended.
     */
    public static function endOutgrownPlace(int $uid, string $reason): bool
    {
        self::ensure();
        $p = self::placeOf($uid);
        if (!$p || $p['status'] !== 'active') return false;
        $c = self::get((int) $p['circle_id']);
        if (!$c || (string) $c['level'] === '' || self::rank((string) $c['level']) >= self::rank(Levels::of($uid))) return false;
        $r = self::endPlace((int) $c['id'], $uid, 'left', $reason);
        if (!$r['ok']) return false;
        self::closeMovesFor($uid, 'Closed: the member was promoted out of the circle.');
        self::notify((int) $c['lead_id'], 'A member moved on from ' . $c['name'], 'A member of your circle "' . $c['name'] . '" was promoted and has moved on to lead their own circle. Partners have been re-made for the others.');
        return true;
    }

    /**
     * Form circles for everyone waiting, as one lineage (ADR 0130; level-less, ADR 0132).
     * A COI is six lives, a Lead and up to size() members, and a circle's generation
     * is counted from the circle its Lead sits in as a member (CircleNetwork). So:
     *   · everyone waiting, highest level first then earliest account, first fills
     *     open circles with a seat that take them (fits());
     *   · the rest go into new circles for every level, each led by an approved
     *     mentor in the same pool leading fewer than maxLed(), highest level first,
     *     earliest account first, so the senior people sit near the top of the line;
     *   · a Lead below the top also needs a seat in a circle somebody else leads, so
     *     every existing Lead with none joins the people waiting;
     *   · nobody ever sits under someone they lead, directly or further down (that
     *     would make the line a loop);
     *   · nothing is invented: with no Lead free, people wait, with the reason.
     *
     * Returns ['circles' => [[circle_id (0 = new), name, level, level_label,
     * lead_id, lead_name, generation, members => [[id, name]]]], 'waiting' =>
     * [[id, name, level_label, why]]].
     */
    public static function formPlan(string $segment, int $actorUid = 0): array
    {
        self::ensure();
        $segment = $segment === 'external' ? 'external' : 'org';
        $pdo = Database::pdo();
        $size = self::size(); $maxLed = self::maxLed();
        $person = static fn(int $id, string $name): array => ['id' => $id, 'name' => $name, 'level' => Levels::of($id), 'level_label' => Levels::labelOf(Levels::of($id)), 'rank' => self::rank(Levels::of($id))];
        $pool = [];
        foreach (self::unplaced($segment, 5000) as $u) $pool[$u['id']] = $person($u['id'], $u['name']);

        $openCircles = $pdo->query("SELECT c.id, c.name, c.level, c.segment, c.lead_id, u.name AS lead_name FROM circles c JOIN lms_users u ON u.id = c.lead_id WHERE c.status = 'open' ORDER BY c.id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $led = []; $memberOf = []; $leadOf = [];
        foreach ($openCircles as $c) {
            $lid = (int) $c['lead_id'];
            $led[$lid] = ($led[$lid] ?? 0) + 1;
            $leadOf['c' . (int) $c['id']] = $lid;
            /* An existing Lead with no seat in a circle somebody else leads is waiting too: the line breaks at them. */
            if ($c['segment'] === $segment && !isset($pool[$lid]) && !self::isTop($lid) && !self::isPatron($lid) && !self::heldFromAbove($lid) && !self::placeOf($lid)) $pool[$lid] = $person($lid, (string) $c['lead_name']);
        }
        foreach ($pdo->query("SELECT m.user_id, m.circle_id FROM circle_members m JOIN circles c ON c.id = m.circle_id WHERE m.status = 'active' AND c.status = 'open'")->fetchAll(PDO::FETCH_NUM) ?: [] as [$u, $c]) $memberOf[(int) $u] = 'c' . (int) $c;

        $waiting = [];
        if ($actorUid > 0 && isset($pool[$actorUid]) && !AdminRoles::solo($actorUid)) {
            $waiting[] = ['id' => $actorUid, 'name' => $pool[$actorUid]['name'], 'level_label' => $pool[$actorUid]['level_label'], 'why' => 'This is you, so somebody else must place you.'];
            unset($pool[$actorUid]);
        }
        /* Highest level first; within a level, the order unplaced() gave (earliest account). */
        $order = array_flip(array_keys($pool));
        $people = array_values($pool);
        $gm = self::generational();
        /* Generational (ADR 0141): your generation is when you joined, so the oldest account is placed first, whatever the level. */
        if ($gm) usort($people, static fn($a, $b) => $order[$a['id']] <=> $order[$b['id']]);
        else usort($people, static fn($a, $b) => [$b['rank'], $order[$a['id']]] <=> [$a['rank'], $order[$b['id']]]);

        /* May $uid sit in circle $key? Never under themselves or anyone they lead, however far down. */
        $canSit = static function (int $uid, string $key) use (&$memberOf, &$leadOf): bool {
            $x = $leadOf[$key] ?? 0;
            for ($n = 0; $n < 100; $n++) {
                if ($x === $uid) return false;
                $k = $memberOf[$x] ?? null;
                if ($k === null) return true;
                $x = $leadOf[$k] ?? 0;
            }
            return false;
        };

        $groups = [];
        foreach ($openCircles as $c) {
            if ($c['segment'] !== $segment) continue;
            $free = $size - self::seatsTaken((int) $c['id']);
            if ($free > 0) $groups[] = ['key' => 'c' . (int) $c['id'], 'circle_id' => (int) $c['id'], 'name' => (string) $c['name'], 'level' => (string) $c['level'],
                'level_label' => self::levelLabel((string) $c['level']), 'lead_id' => (int) $c['lead_id'], 'lead_name' => (string) $c['lead_name'], 'free' => $free, 'members' => []];
        }
        $left = []; $seated = [];
        foreach ($people as $u) {
            $put = false;
            foreach ($groups as &$g) {
                if ($g['free'] > 0 && self::fits($g['level'], $u['level']) && $canSit($u['id'], $g['key'])) { $g['members'][] = $u; $g['free']--; $memberOf[$u['id']] = $g['key']; $seated[] = $u + ['key' => $g['key']]; $put = true; break; }
            }
            unset($g);
            if (!$put) $left[] = $u;
        }

        $cands = [];
        $st = $pdo->prepare("SELECT p.user_id, u.name FROM mentor_profiles p JOIN lms_users u ON u.id = p.user_id
            WHERE p.approval = 'approved' AND u.status = 'active' ORDER BY u.created_at, u.id");
        $st->execute();
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $i => $m) {
            $id = (int) $m['user_id'];
            if ($id === $actorUid || Mentorship::segmentOf($id) !== $segment || ($led[$id] ?? 0) >= $maxLed) continue;   // staff never make themselves a Lead
            if ($gm && self::isPatron($id)) continue;   // patrons stand outside the circles (ADR 0142)
            $cands[] = $person($id, (string) $m['name']) + ['at' => $i];
        }
        usort($cands, static fn($a, $b) => [$b['rank'], $a['at']] <=> [$a['rank'], $b['at']]);
        /*
         * Generational (ADR 0141): the line grows downward. Everyone already in a circle
         * leads the next generation, oldest generation first, then by when they joined;
         * the members of each circle formed here join the end of the line. An approved
         * mentor starts a new first generation only when nobody in the line can lead.
         */
        $line = [];
        if ($gm) {
            $genOf = static function (string $key) use (&$memberOf, &$leadOf): int {
                for ($n = 1; $n < 50; $n++) { $p = $memberOf[$leadOf[$key] ?? 0] ?? null; if ($p === null || $p === $key) return $n; $key = $p; }
                return $n;
            };
            $rows = $pdo->prepare("SELECT m.user_id, m.circle_id, m.joined_at, u.name FROM circle_members m JOIN circles c ON c.id = m.circle_id JOIN lms_users u ON u.id = m.user_id
                WHERE m.status = 'active' AND c.status = 'open' AND c.segment = ? AND u.status = 'active' ORDER BY m.joined_at, m.id");
            $rows->execute([$segment]);
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) ?: [] as $i => $r) {
                $id = (int) $r['user_id'];
                if ($id === $actorUid) continue;
                $line[] = $person($id, (string) $r['name']) + ['g' => $genOf('c' . (int) $r['circle_id']), 'at' => $i];
            }
            /* Those just seated in a circle with room are members now too, after everyone already there. */
            $k = count($line) + 100000;
            foreach ($seated as $x) if ($x['id'] !== $actorUid) $line[] = $person($x['id'], $x['name']) + ['g' => $genOf($x['key']), 'at' => $k++];
            usort($line, static fn($a, $b) => [$a['g'], $a['at']] <=> [$b['g'], $b['at']]);
        }
        $n = 0; $tried = [];
        while ($left && ($line || $cands)) {
            $pick = $line ? array_shift($line) : array_shift($cands);
            if (isset($tried[$pick['id']]) || ($led[$pick['id']] ?? 0) >= $maxLed) continue;
            $tried[$pick['id']] = true;
            $key = 'n' . $n++;
            $leadOf[$key] = $pick['id'];
            $take = []; $rest = [];
            foreach ($left as $u) {
                if (count($take) < $size && $canSit($u['id'], $key)) { $take[] = $u; $memberOf[$u['id']] = $key; } else $rest[] = $u;
            }
            if (!$take) { unset($leadOf[$key]); continue; }
            $left = $rest;
            $led[$pick['id']] = ($led[$pick['id']] ?? 0) + 1;
            if ($gm) foreach ($take as $u) $line[] = $u;
            $first = trim(explode(' ', $pick['name'])[0] ?? '') ?: $pick['name'];
            $groups[] = ['key' => $key, 'circle_id' => 0, 'name' => $first . "'s Circle", 'level' => '', 'level_label' => self::levelLabel(''),
                'lead_id' => $pick['id'], 'lead_name' => $pick['name'], 'free' => 0, 'members' => $take];
        }
        $leading = array_flip(array_values($leadOf));
        foreach ($left as $u) $waiting[] = ['id' => $u['id'], 'name' => $u['name'], 'level_label' => $u['level_label'],
            'why' => isset($leading[$u['id']]) ? 'They lead a circle, and every free mentor sits under them in the line, so staff place them by hand.' : ($gm ? 'Nobody in the line is free to lead another circle yet.' : 'No approved mentor is free to lead another circle.')];

        /* Generations as the network will count them once this is applied. */
        $gen = static function (string $key) use ($memberOf, $leadOf): int {
            for ($n = 1; $n < 50; $n++) { $p = $memberOf[$leadOf[$key] ?? 0] ?? null; if ($p === null || $p === $key) return $n; $key = $p; }
            return $n;
        };
        $out = [];
        foreach ($groups as $g) {
            if (!$g['members']) continue;
            $g['generation'] = $gen($g['key']);
            unset($g['free'], $g['key']);
            $g['members'] = array_map(static fn($u) => ['id' => $u['id'], 'name' => $u['name']], $g['members']);
            $out[] = $g;
        }
        usort($out, static fn($a, $b) => [$a['generation'], $a['name']] <=> [$b['generation'], $b['name']]);
        return ['circles' => $out, 'waiting' => $waiting];
    }

    /**
     * Carry out formPlan: open each new circle in its Lead's name and place its
     * members (each told, and the Lead told), through open() and staffPlace(),
     * so every rule there still holds. A step refused is reported, not forced.
     */
    public static function formApply(string $segment, string $by, int $actorUid): array
    {
        $plan = self::formPlan($segment, $actorUid);
        $opened = 0; $placed = 0; $refused = [];
        foreach ($plan['circles'] as $c) {
            $cid = $c['circle_id'];
            if ($cid === 0) {
                $o = self::open($c['lead_id'], ['name' => $c['name'], 'level' => $c['level'], 'about' => 'Formed by ' . $by . '.'], true);
                if (empty($o['ok'])) { $refused[] = $c['name'] . ': ' . ($o['error'] ?? 'could not open'); continue; }
                $cid = (int) $o['id']; $opened++;
                self::notify($c['lead_id'], 'You lead ' . $c['name'], 'You now lead the circle "' . $c['name'] . '", the next generation of your line. Meet at least twice a month, record each session on the COI page, and help each member raise a circle of their own. Your members and their partners are on the COI page.');
            }
            foreach ($c['members'] as $m) {
                $r = self::staffPlace($m['id'], $cid, $by, $actorUid);
                if (!empty($r['ok'])) $placed++; else $refused[] = $m['name'] . ': ' . ($r['error'] ?? 'could not place');
            }
        }
        return ['ok' => true, 'opened' => $opened, 'placed' => $placed, 'refused' => $refused, 'waiting' => $plan['waiting']];
    }

    /**
     * Members with no circle, oldest account first: verified members (or
     * elevated roles) in the pool, not in or waiting for a circle, not leading
     * one. Each row lists the open circles with a seat that would take them (fits()).
     */
    /**
     * Patrons stand outside the circles (ADR 0142): an active People-page row with the
     * Patron tier whose email is this account. The site never places them or makes them
     * a Lead; staff may still place one by hand.
     */
    private static ?array $patronEmails = null;

    public static function isPatron(int $uid): bool
    {
        $emails = &self::$patronEmails;
        if ($emails === null) {
            $emails = [];
            try {
                foreach (Database::pdo()->query("SELECT LOWER(TRIM(email)) FROM team WHERE active = 1 AND tier = 'patron' AND email IS NOT NULL AND email <> ''")->fetchAll(PDO::FETCH_COLUMN) ?: [] as $e) $emails[(string) $e] = true;
            } catch (Throwable $e) { $emails = []; }
        }
        if (!$emails) return false;
        $st = Database::pdo()->prepare('SELECT LOWER(TRIM(email)) FROM lms_users WHERE id = ?'); $st->execute([$uid]);
        return isset($emails[(string) $st->fetchColumn()]);
    }

    /** Forget the cached patron list (tests, and after the People page changes in the same request). */
    public static function patronsChanged(): void
    {
        self::$patronEmails = null;
    }

    public static function unplaced(string $segment, int $limit = 200): array
    {
        self::ensure();
        $segment = $segment === 'external' ? 'external' : 'org';
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT u.* FROM lms_users u WHERE u.status = 'active'
            AND NOT EXISTS (SELECT 1 FROM circle_members m WHERE m.user_id = u.id AND m.status IN (" . (self::generational() ? "'active'" : "'pending','active'") . "))
            AND NOT EXISTS (SELECT 1 FROM circles c WHERE c.lead_id = u.id AND c.status = 'open')
            ORDER BY u.created_at, u.id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $seats = [];
        foreach ($pdo->query("SELECT c.id, c.level, c.segment, (SELECT COUNT(*) FROM circle_members m WHERE m.circle_id = c.id AND m.status = 'active') AS taken FROM circles c WHERE c.status = 'open'")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
            if ((int) $c['taken'] < self::size() && $c['segment'] === $segment) $seats[] = [(int) $c['id'], (string) $c['level']];
        }
        $out = [];
        foreach ($rows as $u) {
            if (!class_exists('LmsAuth') || !LmsAuth::isOrgMember($u)) continue;
            if ((LmsAuth::isOrgEmail((string) $u['email']) ? 'org' : 'external') !== $segment) continue;
            $lv = Levels::of((int) $u['id']);
            if (self::isTop((int) $u['id'])) continue;   /* nobody is above them: they lead, they are never waiting */
            if (self::isPatron((int) $u['id'])) continue; /* patrons stand outside the circles (ADR 0142) */
            $out[] = ['id' => (int) $u['id'], 'name' => (string) $u['name'], 'email' => (string) $u['email'], 'level' => $lv, 'level_label' => Levels::labelOf($lv),
                      'since' => substr((string) $u['created_at'], 0, 10),
                      'circles_with_seats' => array_values(array_map(static fn($x) => $x[0], array_filter($seats, static fn($x) => self::fits($x[1], $lv))))];
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /** Rename an open circle (the COI register gives the founding circles their COI names, ADR 0142). */
    public static function rename(int $circleId, string $name): bool
    {
        self::ensure();
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) return false;
        return Database::pdo()->prepare("UPDATE circles SET name = ? WHERE id = ? AND status = 'open'")->execute([$name, $circleId]);
    }

    /** End one member's place to make room (the COI register, ADR 0142); they are told why, and the daily run places them again. */
    public static function release(int $circleId, int $uid, string $reason): bool
    {
        self::ensure();
        $r = self::endPlace($circleId, $uid, 'left', $reason);
        if (empty($r['ok'])) return false;
        self::closeMovesFor($uid, 'Closed: the member was placed by the COI register.');
        self::notify($uid, 'Your circle has changed', $reason);
        return true;
    }

    /* ── the generational model, run by the site (ADR 0141) ──────── */

    /**
     * Once a UTC day, from cron: place everyone waiting (formApply as "the site"),
     * then check every Lead's sessions (checkLeads). Off when generational() is off.
     */
    /**
     * Run the daily circle job if it is due, without waiting for the host's scheduled task
     * (ADR 0142 amendment 5). The founding list loads and members are placed even where
     * tasks/cron.php does not run. It runs at most once every CATCHUP_SECONDS, claimed
     * atomically, so two page views never run it at once. Returns daily()'s result, or null
     * when it was not due or another request has it.
     */
    public const CATCHUP_SECONDS = 900;
    public static function catchUp(?int $now = null): ?array
    {
        if (!self::generational()) return null;
        $now = $now ?? time();
        $due = (class_exists('CoiRegister') && CoiRegister::waiting())
            || (string) (Database::metaGet('circles_daily_run') ?? '') !== gmdate('Y-m-d', $now);
        if (!$due) return null;
        $last = (string) (Database::metaGet('circles_catchup_at') ?? '');
        if ($last !== '' && (int) $last > $now - self::CATCHUP_SECONDS) return null;
        if ($last === '') { Database::metaSet('circles_catchup_at', '0'); $last = '0'; }
        if (!self::claimCatchUp($last, $now)) return null; // another request claimed it
        return self::daily($now);
    }

    /** Take the next catch-up run, only if nobody took it since $last was read (compare and set). */
    public static function claimCatchUp(string $last, int $now): bool
    {
        $st = Database::pdo()->prepare('UPDATE app_meta SET value = ? WHERE `key` = ? AND value = ?');
        $st->execute([(string) $now, 'circles_catchup_at', $last]);
        return $st->rowCount() === 1;
    }

    /** catchUp() after the page has been sent, so the member who opened it never waits for it. */
    public static function catchUpLater(): void
    {
        static $once = false;
        if ($once) return; $once = true;
        register_shutdown_function(static function (): void {
            try {
                ignore_user_abort(true);
                if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
                @set_time_limit(120);
                self::catchUp();
            } catch (Throwable $e) { error_log('[circles] catch-up: ' . $e->getMessage()); }
        });
    }

    public static function daily(?int $now = null): array
    {
        if (!self::generational()) return ['ran' => false, 'why' => 'off'];
        $now = $now ?? time();
        $day = gmdate('Y-m-d', $now);
        /* The founding circles come from the COI register (ADR 0142). The site loads it itself on the first
           run after upload, whatever the day (amendment 2); if it cannot, nothing is formed or handed over. */
        $reg = null;
        if (class_exists('CoiRegister') && CoiRegister::waiting()) {
            $reg = CoiRegister::autoLoad();
            if (CoiRegister::waiting()) return ['ran' => false, 'why' => 'register', 'opened' => 0, 'placed' => 0, 'register' => $reg, 'register_waiting' => true];
        }
        /* Founding names still wait for staff: keep their seats free (up to CoiRegister::HOLD_DAYS). */
        if (class_exists('CoiRegister') && CoiRegister::holding($now)) return ['ran' => false, 'why' => 'register', 'opened' => 0, 'placed' => 0, 'register' => $reg, 'register_holding' => true];
        if ((string) (Database::metaGet('circles_daily_run') ?? '') === $day) return ['ran' => false, 'why' => 'done today'];
        Database::metaSet('circles_daily_run', $day);
        $out = ['ran' => true, 'opened' => 0, 'placed' => 0, 'waiting' => 0, 'refused' => 0] + ($reg ? ['register' => $reg] : []);
        /* Half-months count only from the day the model first ran: nobody is handed over for sessions missed before the rule existed. */
        if ((string) (Database::metaGet('circles_generational_since') ?? '') === '') Database::metaSet('circles_generational_since', gmdate('Y-m-d H:i:s', $now));
        foreach (['org', 'external'] as $seg) {
            $r = self::formApply($seg, 'the site', 0);
            $out['opened'] += $r['opened']; $out['placed'] += $r['placed']; $out['waiting'] += count($r['waiting']); $out['refused'] += count($r['refused']);
            if ($r['opened'] || $r['placed']) self::audit('circles_auto_form', $seg, 'The site formed circles: ' . $r['opened'] . ' opened, ' . $r['placed'] . ' placed, ' . count($r['waiting']) . ' still waiting');
        }
        $out['leads'] = self::checkLeads($now);
        return $out;
    }

    /** The half-month a time falls in: [start, end) as UTC timestamps (1st–15th, 16th–end). */
    private static function half(int $t): array
    {
        $y = (int) gmdate('Y', $t); $m = (int) gmdate('n', $t); $d = (int) gmdate('j', $t);
        $a = gmmktime(0, 0, 0, $m, $d <= 15 ? 1 : 16, $y);
        $b = $d <= 15 ? gmmktime(0, 0, 0, $m, 16, $y) : gmmktime(0, 0, 0, $m + 1, 1, $y);
        return [$a, $b];
    }

    /**
     * How many half-months in a row, most recent first, ended with no session
     * held in this circle. Only half-months that began after the Lead took the
     * circle and after its first member joined count; the half-month now
     * running never counts. Circles meet at least twice a month (ADR 0141).
     * @return array{missed:int, counted:int, next_end:int}
     */
    public static function leadStreak(int $circleId, ?int $now = null): array
    {
        self::ensure();
        $now = $now ?? time();
        $c = self::get($circleId);
        $cur = self::half($now);
        if (!$c || $c['status'] !== 'open') return ['missed' => 0, 'counted' => 0, 'next_end' => $cur[1]];
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT MIN(joined_at) FROM circle_members WHERE circle_id = ? AND status = 'active'"); $st->execute([$circleId]);
        $firstJoin = (string) ($st->fetchColumn() ?: '');
        if ($firstJoin === '') return ['missed' => 0, 'counted' => 0, 'next_end' => $cur[1]];
        $start = (string) (Database::metaGet('circles_generational_since') ?? '');
        if ($start === '') return ['missed' => 0, 'counted' => 0, 'next_end' => $cur[1]];   // the model has not run yet
        $since = max(strtotime(((string) ($c['lead_since'] ?? '') ?: (string) $c['created_at']) . ' UTC') ?: 0, strtotime($firstJoin . ' UTC') ?: 0, strtotime($start . ' UTC') ?: 0);
        $held = $pdo->prepare("SELECT 1 FROM circle_sessions WHERE circle_id = ? AND status = 'held' AND scheduled_at >= ? AND scheduled_at < ? LIMIT 1");
        $missed = 0; $counted = 0; $end = $cur[0];
        for ($i = 0; $i < 12; $i++) {
            [$a, $b] = self::half($end - 1);
            if ($a < $since) break;
            $counted++;
            $held->execute([$circleId, gmdate('Y-m-d H:i:s', $a), gmdate('Y-m-d H:i:s', $b)]);
            if ($held->fetchColumn()) break;
            $missed++;
            $end = $a;
        }
        return ['missed' => $missed, 'counted' => $counted, 'next_end' => $cur[1]];
    }

    /**
     * The member who came most often to this circle's sessions; ties go to whoever
     * joined first (your generation is when you joined). Null when the circle has no member.
     */
    public static function mostConsistent(int $circleId, int $except = 0): ?int
    {
        self::ensure();
        $hasCs = Database::tableExists('circle_sessions') && Database::columnExists('mentor_sessions', 'circle_session_id');
        $count = $hasCs ? "(SELECT COUNT(*) FROM mentor_sessions s JOIN circle_sessions cs ON cs.id = s.circle_session_id WHERE cs.circle_id = m.circle_id AND s.mentorship_id = m.mentorship_id AND s.attendance = 'attended')" : '0';
        $st = Database::pdo()->prepare("SELECT m.user_id, $count AS n FROM circle_members m JOIN lms_users u ON u.id = m.user_id
            WHERE m.circle_id = ? AND m.status = 'active' AND m.user_id <> ? AND u.status = 'active' ORDER BY n DESC, m.joined_at, m.id LIMIT 1");
        $st->execute([$circleId, $except]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /**
     * Each open circle's Lead: one half-month short of the limit, a warning (once
     * per half-month); at the limit, the circle passes to its most consistent
     * member (handOver). Returns counts.
     */
    public static function checkLeads(?int $now = null): array
    {
        self::ensure();
        $now = $now ?? time();
        $limit = self::missedLimit();
        $out = ['warned' => 0, 'handed_over' => 0];
        if ($limit <= 0) return $out;
        $cur = self::half($now);
        foreach (Database::pdo()->query("SELECT id FROM circles WHERE status = 'open' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) ?: [] as $cid) {
            $cid = (int) $cid;
            $s = self::leadStreak($cid, $now);
            $c = self::get($cid);
            if (!$c) continue;
            if ($s['missed'] >= $limit) {
                $to = self::mostConsistent($cid, (int) $c['lead_id']);
                if ($to === null) continue;
                $r = self::handOver($cid, $to, 'No session was held in ' . $s['missed'] . ' half-months in a row.', 'the site', 0);
                if (!empty($r['ok'])) $out['handed_over']++;
                continue;
            }
            if ($limit > 1 && $s['missed'] === $limit - 1 && (strtotime(((string) ($c['lead_warned_at'] ?? '')) . ' UTC') ?: 0) < $cur[0]) {
                Database::pdo()->prepare('UPDATE circles SET lead_warned_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', $now), $cid]);
                self::notify((int) $c['lead_id'], 'Hold a session for ' . $c['name'], 'No session of "' . $c['name'] . '" has been held for ' . $s['missed'] . ' half-month' . ($s['missed'] === 1 ? '' : 's') . '. Circles meet at least twice a month. If no session is held and marked on the COI page by ' . gmdate('j F', $s['next_end'] - 1) . ', the circle passes to its most consistent member.');
                $out['warned']++;
            }
        }
        return $out;
    }

    /**
     * The circle passes to one of its members: they become its Lead, their seat
     * ends, every member's mentorship moves to them, and sessions still to come
     * are theirs to run. The old Lead keeps any seat they hold in a circle above;
     * if they hold none, the next daily run places them. Staff may hand over by
     * hand (never to or from themselves), with a reason.
     */
    public static function handOver(int $circleId, int $newLeadId, string $reason, string $by, int $actorUid = 0): array
    {
        self::ensure();
        $c = self::get($circleId);
        if (!$c || $c['status'] !== 'open') return ['ok' => false, 'error' => 'That circle is not open.'];
        $old = (int) $c['lead_id'];
        if ($actorUid > 0 && ($actorUid === $newLeadId || $actorUid === $old) && !AdminRoles::alone($actorUid, 'circles', 'Handed over a circle to or from themselves', 'circle:' . $circleId)) return ['ok' => false, 'error' => 'This is about you, so somebody else must decide it.'];
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) return ['ok' => false, 'error' => 'Say why the circle is passing to a new Lead. The circle will see it.'];
        $st = Database::pdo()->prepare("SELECT 1 FROM circle_members WHERE circle_id = ? AND user_id = ? AND status = 'active'"); $st->execute([$circleId, $newLeadId]);
        if (!$st->fetchColumn()) return ['ok' => false, 'error' => 'The new Lead must be a member of this circle.'];
        $r = self::endPlace($circleId, $newLeadId, 'promoted', 'Became the Circle Lead. ' . $reason);
        if (empty($r['ok'])) return $r;
        $db = Database::pdo(); $now = self::now();
        $db->prepare("UPDATE circles SET lead_id = ?, lead_since = ?, lead_warned_at = '' WHERE id = ?")->execute([$newLeadId, $now, $circleId]);
        $db->prepare("UPDATE mentorships SET mentor_id = ?, updated_at = ? WHERE circle_id = ? AND status = 'active'")->execute([$newLeadId, $now, $circleId]);
        if (Database::tableExists('circle_sessions')) $db->prepare("UPDATE circle_sessions SET lead_id = ? WHERE circle_id = ? AND status = 'scheduled'")->execute([$newLeadId, $circleId]);
        self::closeMovesFor($newLeadId, 'Closed: the member now leads the circle.');
        $name = (string) $c['name'];
        self::notify($newLeadId, 'You now lead ' . $name, 'You are now the Circle Lead of "' . $name . '", as its most consistent member. ' . $reason . ' Meet at least twice a month and record each session on the COI page.');
        self::notify($old, $name . ' has a new Lead', 'The circle "' . $name . '" has passed to a new Lead. ' . $reason . ' You stay a member of the circle you sit in. Staff can review this if it was wrong.');
        foreach (self::members($circleId) as $m) self::notify((int) $m['user_id'], $name . ' has a new Lead', 'Your circle "' . $name . '" has a new Circle Lead. ' . $reason);
        self::emit('circle.lead_changed', ['circle_id' => $circleId, 'from' => $old, 'to' => $newLeadId, 'by' => $by]);
        if ($actorUid === 0) self::audit('circles_hand_over', (string) $circleId, 'Circle #' . $circleId . ' passed from member #' . $old . ' to member #' . $newLeadId . ': ' . mb_substr($reason, 0, 200));
        return ['ok' => true, 'from' => $old, 'to' => $newLeadId];
    }

    /** A change the site made on its own, in the Studio's activity log. */
    private static function audit(string $action, string $target, string $detail): void
    {
        if (!class_exists('AdminAudit')) return;
        try { AdminAudit::log('mentorship', $action, $target, $detail, null, 'the site'); } catch (Throwable $e) { error_log('[circles] audit: ' . $e->getMessage()); }
    }

    /* ── shared ────────────────────────────────────────────────── */

    /** End an active place: the circle row, and the mentorship that counts it. */
    private static function endPlace(int $circleId, int $uid, string $status, string $reason, bool $repair = true): array
    {
        $db = Database::pdo();
        $st = $db->prepare("SELECT * FROM circle_members WHERE circle_id = ? AND user_id = ? AND status = 'active'"); $st->execute([$circleId, $uid]);
        $m = $st->fetch(PDO::FETCH_ASSOC);
        if (!$m) return ['ok' => false, 'error' => 'That person is not in this circle.'];
        $now = self::now();
        $db->prepare('UPDATE circle_members SET status = ?, reason = ?, left_at = ?, pair_no = 0 WHERE id = ?')->execute([$status, mb_substr($reason, 0, 400), $now, (int) $m['id']]);
        if ((int) $m['mentorship_id'] > 0) $db->prepare("UPDATE mentorships SET status = 'ended', updated_at = ? WHERE id = ? AND status = 'active'")->execute([$now, (int) $m['mentorship_id']]);
        if ($repair) self::repair($circleId);
        self::emit('circle.left', ['circle_id' => $circleId, 'user_id' => $uid, 'how' => $status]);
        return ['ok' => true];
    }

    /**
     * Re-make partners in joining order: 1–2, 3–4, …; an odd last member joins the last
     * pair as a three. One member alone has no partner (pair 0). Groups the Lead set by
     * hand are kept while at least two of their people remain; a lone leftover joins a
     * kept pair, or else takes the latest joiner of a kept three as a new partner.
     */
    public static function repair(int $circleId): void
    {
        $ms = self::members($circleId);
        $byNo = [];
        foreach ($ms as $m) if ((int) $m['pair_set_by_lead'] === 1 && (int) $m['pair_no'] > 0) $byNo[(int) $m['pair_no']][] = $m;
        $keep = []; $used = [];
        foreach ($byNo as $no => $group) if (count($group) >= 2) { foreach ($group as $m) $keep[(int) $m['user_id']] = $no; $used[] = $no; }
        $rest = array_values(array_filter($ms, static fn($m) => !isset($keep[(int) $m['user_id']])));
        $pairs = intdiv(count($rest), 2);
        $next = $used ? max($used) : 0;
        $up = Database::pdo()->prepare('UPDATE circle_members SET pair_no = ?, pair_set_by_lead = ? WHERE id = ?');
        foreach ($rest as $i => $m) {
            if ($pairs === 0) {
                // One left over: join a kept pair (making a three) if there is one.
                $no = 0;
                foreach (array_reverse($used) as $u) if (count($byNo[$u]) === 2) { $no = $u; break; }
                if ($no > 0) { $up->execute([$no, 1, (int) $m['id']]); continue; }
                // Only threes are kept: take the latest joiner of the last three, so no one is
                // left alone while the circle has two or more members.
                foreach (array_reverse($used) as $u) if (count($byNo[$u]) === 3) {
                    $moved = $byNo[$u][2];
                    $up->execute([$next + 1, 0, (int) $moved['id']]);
                    $up->execute([$next + 1, 0, (int) $m['id']]);
                    continue 2;
                }
                $up->execute([0, 0, (int) $m['id']]);
                continue;
            }
            $up->execute([$next + min(intdiv($i, 2) + 1, $pairs), 0, (int) $m['id']]);
        }
    }

    private static function emit(string $event, array $data): void
    {
        if (class_exists('Events')) { try { Events::emit($event, $data); } catch (Throwable $e) {} }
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

    /** What a member with no circle is told: honest while the founding circles are still being set up. */
    /**
     * What a member who is not in a circle reads in "Your circle". With generational circles the site places
     * them, so the box says how and when, not "Find a circle"; a patron is told they stand outside the circles.
     * @return array{text:string,label:string}
     */
    public static function notPlaced(int $uid): array
    {
        if (!self::generational()) return ['text' => 'You are not in a circle yet. A circle is a Lead and up to ' . self::size() . ' members, meeting every week.', 'label' => 'Find a circle'];
        if (self::isPatron($uid)) return ['text' => 'As a patron, you stand outside the circles: the site does not place you in one.', 'label' => 'How circles work'];
        return ['text' => self::waitLine(), 'label' => 'How you are placed'];
    }

    public static function waitLine(): string
    {
        if (class_exists('CoiRegister') && CoiRegister::holding()) return 'Your circle is being set up from the founding list. You get an email when you are placed.';
        return 'The site places you in a circle within a day, oldest account first. You get an email when you are placed.';
    }
}
