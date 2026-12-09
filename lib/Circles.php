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
 * accountability partners. Partners are groups of two (or one three, when the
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
        try {
            if (!Database::columnExists('mentorships', 'circle_id')) $pdo->exec('ALTER TABLE mentorships ADD COLUMN circle_id INTEGER NOT NULL DEFAULT 0');
        } catch (Throwable $e) { /* already there */ }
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

    /** Circles a member may ask to join: open, their pool, their level, a seat left, not led by them. */
    public static function findFor(int $uid, int $limit = 60): array
    {
        self::ensure();
        $seg = Mentorship::segmentOf($uid);
        $level = Levels::of($uid);
        $st = Database::pdo()->prepare("SELECT c.*, u.name AS lead_name,
                (SELECT COUNT(*) FROM circle_members m WHERE m.circle_id = c.id AND m.status = 'active') AS taken
            FROM circles c JOIN lms_users u ON u.id = c.lead_id
            WHERE c.status = 'open' AND c.segment = ? AND c.level = ? AND c.lead_id <> ?
            ORDER BY c.created_at DESC LIMIT " . max(1, min(200, $limit)));
        $st->execute([$seg, $level, $uid]);
        $mine = self::placeOf($uid);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
            $c['seats_left'] = max(0, self::size() - (int) $c['taken']);
            $c['my_status'] = ($mine && (int) $mine['circle_id'] === (int) $c['id']) ? (string) $mine['status'] : '';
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
            'level' => (string) $c['level'], 'level_label' => Levels::labelOf((string) $c['level']),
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

    /** The member's accountability partners (the others sharing their pair_no). */
    public static function partnersOf(int $uid): array
    {
        $p = self::placeOf($uid);
        if (!$p || $p['status'] !== 'active' || (int) $p['pair_no'] === 0) return [];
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

    /** Can this person open a circle at $level? Null when yes, else the reason. */
    public static function whyCannotLead(int $leadId, string $level): ?string
    {
        self::ensure();
        $p = Mentorship::profile($leadId);
        if (!$p || (string) ($p['approval'] ?? '') !== 'approved') return 'Only an approved mentor can lead a circle. Publish a mentor profile first; staff approve it.';
        if (self::rank($level) < 0) return 'Choose the level of the Vanguards this circle is for.';
        $gap = self::leadGap();
        if (self::rank(Levels::of($leadId)) - self::rank($level) < $gap) {
            return 'A Circle Lead must be at least ' . $gap . ' level' . ($gap === 1 ? '' : 's') . ' above the members. Your level is ' . Levels::labelOf(Levels::of($leadId)) . '.';
        }
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM circles WHERE lead_id = ? AND status = 'open'"); $st->execute([$leadId]);
        if ((int) $st->fetchColumn() >= self::maxLed()) return 'You already lead ' . self::maxLed() . ' circle' . (self::maxLed() === 1 ? '' : 's') . ', the most one person may lead.';
        return null;
    }

    /* ── the Lead's actions ────────────────────────────────────── */

    public static function open(int $leadId, array $in): array
    {
        self::ensure();
        $name = trim((string) ($in['name'] ?? ''));
        $level = trim((string) ($in['level'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) return ['ok' => false, 'error' => 'Give the circle a name (up to 120 characters).'];
        if ($why = self::whyCannotLead($leadId, $level)) return ['ok' => false, 'error' => $why];
        $db = Database::pdo();
        $db->prepare('INSERT INTO circles (name, lead_id, level, segment, focus, meets, about, status, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
           ->execute([$name, $leadId, $level, Mentorship::segmentOf($leadId), mb_substr(trim((string) ($in['focus'] ?? '')), 0, 255),
                      mb_substr(trim((string) ($in['meets'] ?? '')), 0, 120), mb_substr(trim((string) ($in['about'] ?? '')), 0, 2000), 'open', self::now()]);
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
            self::notify((int) $m['user_id'], 'Your request to join ' . $c['name'], 'The Circle Lead could not take you into "' . $c['name'] . '" this time. Find another circle on the mentorship page.');
            return ['ok' => true, 'status' => 'declined'];
        }
        if (self::seatsTaken((int) $c['id']) >= self::size()) return ['ok' => false, 'error' => 'The circle is full. Remove a member or decline this request.'];
        $now = self::now();
        $db->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status, message, created_at, updated_at, segment, origin, circle_id) VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([$leadId, (int) $m['user_id'], 'active', 'Circle: ' . $c['name'], $now, $now, (string) $c['segment'], 'circle', (int) $c['id']]);
        $msId = (int) $db->lastInsertId();
        $db->prepare("UPDATE circle_members SET status = 'active', mentorship_id = ?, joined_at = ? WHERE id = ?")->execute([$msId, $now, $rowId]);
        self::repair((int) $c['id']);
        self::notify((int) $m['user_id'], 'Welcome to ' . $c['name'], 'You are now in the circle "' . $c['name'] . '". Your Circle Lead and your accountability partner are on the mentorship page.');
        self::emit('circle.joined', ['circle_id' => (int) $c['id'], 'user_id' => (int) $m['user_id']]);
        return ['ok' => true, 'status' => 'active', 'mentorship_id' => $msId];
    }

    public static function remove(int $leadId, int $circleId, int $memberId, string $reason): array
    {
        self::ensure();
        if (!self::ownOpen($leadId, $circleId)) return ['ok' => false, 'error' => 'Only the Lead of an open circle can remove a member.'];
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) return ['ok' => false, 'error' => 'Say why the member is leaving the circle. They will see it.'];
        $r = self::endPlace($circleId, $memberId, 'removed', $reason);
        if ($r['ok']) self::notify($memberId, 'You have left a circle', 'Your Circle Lead has taken you out of the circle. The reason given: ' . $reason . ' You can find another circle on the mentorship page, and you can appeal through the safeguarding desk if this was unfair.');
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

    public static function close(int $leadId, int $circleId, string $reason = ''): array
    {
        self::ensure();
        $c = self::ownOpen($leadId, $circleId);
        if (!$c) return ['ok' => false, 'error' => 'Only the Lead of an open circle can close it.'];
        foreach (self::members($circleId, true) as $m) {
            if ($m['status'] === 'pending') { Database::pdo()->prepare("UPDATE circle_members SET status = 'declined', left_at = ? WHERE id = ?")->execute([self::now(), (int) $m['id']]); continue; }
            self::endPlace($circleId, (int) $m['user_id'], 'left', 'The circle closed.' . ($reason !== '' ? ' ' . $reason : ''), false);
            self::notify((int) $m['user_id'], $c['name'] . ' has closed', 'Your circle "' . $c['name'] . '" has closed. Find another circle on the mentorship page.');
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
        if ((string) $c['level'] !== Levels::of($uid)) return ['ok' => false, 'error' => 'That circle is for ' . Levels::labelOf((string) $c['level']) . '. Find a circle for your level.'];
        if (self::seatsTaken($circleId) >= self::size()) return ['ok' => false, 'error' => 'That circle is full. Try another.'];
        $mine = self::placeOf($uid);
        if ($mine && (int) $mine['circle_id'] === $circleId) return ['ok' => false, 'error' => $mine['status'] === 'active' ? 'You are already in this circle.' : 'You have already asked to join this circle.'];
        if ($mine && self::oneCircle()) return ['ok' => false, 'error' => $mine['status'] === 'active' ? 'You are already in a circle. Leave it before joining another.' : 'You are waiting to hear from another circle. Withdraw that request first.'];
        Database::pdo()->prepare("INSERT INTO circle_members (circle_id, user_id, status, note, created_at) VALUES (?,?,?,?,?)")
            ->execute([$circleId, $uid, 'pending', mb_substr(trim($note), 0, 600), self::now()]);
        self::notify((int) $c['lead_id'], 'A request to join ' . $c['name'], 'A Vanguard has asked to join your circle "' . $c['name'] . '". Accept or decline on the mentorship page.');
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
        if ($r['ok'] && $c) self::notify((int) $c['lead_id'], 'A member left ' . $c['name'], 'A member has left your circle "' . $c['name'] . '". Partners have been re-made for the others.');
        return $r;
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
                ['text' => 'Open your circle', 'url' => $site . '/mentorship/']);
            Mailer::send((string) $u['email'], $subject, $html);
        } catch (Throwable $e) { error_log('[circles] notify: ' . $e->getMessage()); }
    }
}
