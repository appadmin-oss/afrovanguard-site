<?php
/**
 * lib/MemberImpact.php — the member's impact portfolio, their value badges and their
 * year report (the 2027 framework's "Impact & Legacy", "Value badges" and "My Year";
 * ADR 0128).
 *
 * IMPACT
 *   · A member records what they did for others: what, when, and who it helped, as a
 *     list of names or, for a group, a number. They name someone near them (their
 *     circle, mentor or mentee, or centre: BirthdayGifts::nearness) to confirm it.
 *   · Only that person confirms or declines it, never the member themselves. A decline
 *     needs a reason the member sees. Each decision is audited. Only confirmed impact
 *     counts anywhere (the twelve steps' Legacy step, the totals, the year report).
 *   · Lives impacted: the people named across confirmed entries, each counted once,
 *     plus the numbers given for groups. Names are kept only as a fingerprint for that
 *     counting, never stored or shown as names. Lifetime, and the last twelve months.
 *
 * VALUE BADGES
 *   Read from the mentors' monthly value observations (MentorPortal, mentor_values): a
 *   value is earned the first time a mentor records it as Demonstrated or Exemplary (2+).
 *   All seven earn the Seven-Star Distinction. Nothing is entered here.
 *
 * THE YEAR REPORT
 *   The member's year in figures, all read from records, issued once a year and
 *   registered with VerifyHub (an AVD- code), so anyone shown it can check the
 *   figures were issued by Afrovanguard. The site issues it, not the member.
 */
declare(strict_types=1);

final class MemberImpact
{
    public const TITLE = [6, 120];
    public const WHAT_MAX = 500;
    public const NAMES_MAX = 100;
    public const GROUP_MAX = 1000;
    public const REASON_MAX = 300;
    public const PENDING_MAX = 5;
    public const STATUSES = ['pending' => 'Waiting to be confirmed', 'verified' => 'Confirmed', 'declined' => 'Not confirmed'];
    /** The seven values (MentorPortal::VALUES) and the badge each earns. */
    public const BADGES = [
        'individuation' => 'Discoverer', 'faith' => 'Pioneer', 'diligence' => 'Finisher', 'accountability' => 'Accountable',
        'responsibility' => 'Custodian', 'culture' => 'Heritage Ambassador', 'communal' => 'Community Builder',
    ];
    public const ALL_SEVEN = 'Seven-Star Distinction';
    public const BADGE_LEVEL = 2;

    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        $db = Database::pdo();
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS member_impact (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL DEFAULT 0,
            title VARCHAR(120) NOT NULL DEFAULT '',
            what VARCHAR(500) NOT NULL DEFAULT '',
            happened_on VARCHAR(10) NOT NULL DEFAULT '',
            named INTEGER NOT NULL DEFAULT 0,
            group_size INTEGER NOT NULL DEFAULT 0,
            verifier_id INTEGER NOT NULL DEFAULT 0,
            status VARCHAR(10) NOT NULL DEFAULT 'pending',
            reason VARCHAR(300) NOT NULL DEFAULT '',
            decided_at VARCHAR(32) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        Database::ensureIndex($db, 'ix_member_impact_user', 'member_impact', 'user_id, status');
        Database::ensureIndex($db, 'ix_member_impact_verifier', 'member_impact', 'verifier_id, status');
        Database::execSchema($db, "CREATE TABLE IF NOT EXISTS member_impact_people (
            impact_id INTEGER NOT NULL DEFAULT 0,
            user_id INTEGER NOT NULL DEFAULT 0,
            fp VARCHAR(64) NOT NULL DEFAULT ''
        )");
        Database::ensureIndex($db, 'ux_member_impact_people', 'member_impact_people', 'impact_id, fp', true);
        Database::ensureIndex($db, 'ix_member_impact_people_user', 'member_impact_people', 'user_id, fp');
    }

    /* ══ Recording ══════════════════════════════════════════════════════ */

    /**
     * $in: title, what, happened_on (Y-m-d), names (list or one per line) or group_size,
     * verifier (a member id near them).
     */
    public static function record(int $uid, array $in, ?string $today = null): array
    {
        self::ensure();
        if ($uid <= 0) return self::no('Please sign in.');
        $today = $today ?? self::today();
        $title = self::flat((string) ($in['title'] ?? ''), self::TITLE[1] + 1);
        $what = self::flat((string) ($in['what'] ?? ''), self::WHAT_MAX + 1);
        if (mb_strlen($title) < self::TITLE[0]) return self::no('Say what you did in at least ' . self::TITLE[0] . ' characters.');
        if (mb_strlen($title) > self::TITLE[1]) return self::no('Keep it to ' . self::TITLE[1] . ' characters.');
        if (mb_strlen($what) > self::WHAT_MAX) return self::no('Keep the details to ' . self::WHAT_MAX . ' characters.');
        if (preg_match('~https?://|www\.|@|\d[\d\s-]{8,}\d~i', $title . ' ' . $what)) return self::no('Leave links, emails and phone numbers out.');
        $on = (string) ($in['happened_on'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $on) || !checkdate((int) substr($on, 5, 2), (int) substr($on, 8, 2), (int) substr($on, 0, 4))) return self::no('Give the date it happened.');
        if ($on > $today) return self::no('It cannot have happened in the future.');
        if ($on < (string) ((int) substr($today, 0, 4) - 5) . substr($today, 4)) return self::no('Record impact from the last five years.');
        $names = is_array($in['names'] ?? null) ? $in['names'] : preg_split('/[\r\n,;]+/u', (string) ($in['names'] ?? ''));
        $fps = [];
        foreach ($names as $n) {
            $k = self::norm((string) $n);
            if ($k !== '') $fps[hash('sha256', $uid . '|' . $k)] = true;
        }
        if (count($fps) > self::NAMES_MAX) return self::no('Name up to ' . self::NAMES_MAX . ' people, or give a number for a group.');
        $group = (int) ($in['group_size'] ?? 0);
        if ($group < 0 || $group > self::GROUP_MAX) return self::no('Give a group of up to ' . number_format(self::GROUP_MAX) . ' people.');
        if (!$fps && $group === 0) return self::no('Say who it helped: their names, or how many people in a group.');
        if ($fps && $group > 0) return self::no('Give names or a number, not both.');
        $verifier = (int) ($in['verifier'] ?? 0);
        if ($verifier === $uid) return self::no('Someone else confirms your impact.', 'own');
        if (!self::mayVerify($uid, $verifier)) return self::no('Choose someone near you to confirm it: your circle, mentor or centre.');
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM member_impact WHERE user_id = ? AND status = 'pending'");
        $st->execute([$uid]);
        if ((int) $st->fetchColumn() >= self::PENDING_MAX) return self::no('You have ' . self::PENDING_MAX . ' waiting to be confirmed. Ask for those first.', 'limit');
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO member_impact (user_id, title, what, happened_on, named, group_size, verifier_id, status, created_at) VALUES (?,?,?,?,?,?,?,'pending',?)")
            ->execute([$uid, $title, $what, $on, count($fps), $group, $verifier, self::now()]);
        $id = (int) $pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO member_impact_people (impact_id, user_id, fp) VALUES (?,?,?)');
        foreach (array_keys($fps) as $fp) $ins->execute([$id, $uid, $fp]);
        self::bell($verifier, 'impact:ask:' . $id, self::nameOf($uid) . ' asks you to confirm their impact', $title);
        return ['ok' => true, 'id' => $id];
    }

    /** The member withdraws one still waiting. */
    public static function withdraw(int $uid, int $id): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("DELETE FROM member_impact WHERE id = ? AND user_id = ? AND status = 'pending'");
        $st->execute([$id, $uid]);
        if ($st->rowCount() !== 1) return self::no('Only an entry still waiting can be withdrawn.', 'not_found');
        Database::pdo()->prepare('DELETE FROM member_impact_people WHERE impact_id = ?')->execute([$id]);
        return ['ok' => true];
    }

    /** Who may confirm $uid's impact: the people near them (circle, mentor or mentee, centre), closest first. */
    public static function verifiers(int $uid, int $max = 40): array
    {
        if ($uid <= 0) return [];
        $db = Database::pdo();
        $ids = [];
        /* The same people as BirthdayGifts::nearness: circle, circle lead, mentor or mentee (3), centre (1). */
        $q = static function (string $sql, array $args, int $near) use ($db, &$ids): void {
            try { $st = $db->prepare($sql); $st->execute($args); foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $i) $ids[(int) $i] = max($ids[(int) $i] ?? 0, $near); } catch (Throwable $e) {}
        };
        $q("SELECT b.user_id FROM circle_members a JOIN circle_members b ON b.circle_id = a.circle_id AND b.status = 'active' WHERE a.user_id = ? AND a.status = 'active'", [$uid], 3);
        $q("SELECT c.lead_id FROM circles c JOIN circle_members m ON m.circle_id = c.id AND m.status = 'active' WHERE m.user_id = ?", [$uid], 3);
        $q("SELECT m.user_id FROM circles c JOIN circle_members m ON m.circle_id = c.id AND m.status = 'active' WHERE c.lead_id = ?", [$uid], 3);
        $q("SELECT CASE WHEN mentor_id = ? THEN mentee_id ELSE mentor_id END FROM mentorships WHERE status = 'active' AND (mentor_id = ? OR mentee_id = ?)", [$uid, $uid, $uid], 3);
        $q("SELECT b.user_id FROM member_profiles a JOIN member_profiles b ON b.centre = a.centre WHERE a.user_id = ? AND a.centre <> ''", [$uid], 1);
        unset($ids[$uid], $ids[0]);
        if (!$ids) return [];
        $in = implode(',', array_map('intval', array_keys($ids)));
        $rows = $db->query("SELECT id, name FROM lms_users WHERE id IN ($in) AND status = 'active'")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'near' => $ids[(int) $r['id']]], $rows);
        usort($out, static fn($a, $b) => [$b['near'], $a['name']] <=> [$a['near'], $b['name']]);
        return array_slice($out, 0, $max);
    }

    /** Whether $verifier is an active member near $uid (BirthdayGifts::nearness), never $uid. */
    public static function mayVerify(int $uid, int $verifier): bool
    {
        if ($verifier <= 0 || $verifier === $uid || !class_exists('BirthdayGifts') || BirthdayGifts::nearness($uid, $verifier) <= 0) return false;
        $st = Database::pdo()->prepare("SELECT 1 FROM lms_users WHERE id = ? AND status = 'active'");
        $st->execute([$verifier]);
        return (bool) $st->fetchColumn();
    }

    /* ══ Confirming ═════════════════════════════════════════════════════ */

    /** What $uid has been asked to confirm. */
    public static function toConfirm(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT i.*, u.name FROM member_impact i JOIN lms_users u ON u.id = i.user_id WHERE i.verifier_id = ? AND i.status = 'pending' ORDER BY i.id");
        $st->execute([$uid]);
        return array_map(static fn($r) => self::shape($r) + ['from' => (string) $r['name']], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Only the person asked confirms or declines; never one's own; a decline needs a reason. Audited. */
    public static function decide(int $verifier, int $id, bool $yes, string $reason = ''): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM member_impact WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return self::no('That entry is no longer there.', 'not_found');
        if ((int) $r['user_id'] === $verifier) return self::no('Someone else confirms your impact.', 'own');
        if ((int) $r['verifier_id'] !== $verifier) return self::no('Only the person asked can confirm this.', 'not_yours');
        if ($r['status'] !== 'pending') return self::no('This has already been decided.', 'decided');
        $reason = self::flat($reason, self::REASON_MAX);
        if (!$yes && mb_strlen($reason) < 5) return self::no('Say why, so they know what to change.');
        $status = $yes ? 'verified' : 'declined';
        $up = Database::pdo()->prepare("UPDATE member_impact SET status = ?, reason = ?, decided_at = ? WHERE id = ? AND status = 'pending'");
        $up->execute([$status, $reason, self::now(), $id]);
        if ($up->rowCount() !== 1) return self::no('This has already been decided.', 'decided');
        AdminAudit::log('people', 'impact_' . $status, 'member:' . (int) $r['user_id'], ($yes ? 'Confirmed' : 'Declined') . ' the impact "' . $r['title'] . '"' . ($reason !== '' ? ': ' . $reason : ''),
            null, 'member:' . $verifier, AdminAudit::changes(['status' => 'pending'], ['status' => $status]));
        self::bell((int) $r['user_id'], 'impact:decided:' . $id, self::nameOf($verifier) . ($yes ? ' confirmed your impact' : ' did not confirm your impact'), $yes ? (string) $r['title'] : $reason);
        return ['ok' => true, 'status' => $status];
    }

    /* ══ Reading ════════════════════════════════════════════════════════ */

    public static function forMember(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT i.*, v.name AS verifier_name FROM member_impact i LEFT JOIN lms_users v ON v.id = i.verifier_id WHERE i.user_id = ? ORDER BY i.happened_on DESC, i.id DESC');
        $st->execute([$uid]);
        return array_map(static fn($r) => self::shape($r) + ['verifier' => self::first((string) ($r['verifier_name'] ?? ''))], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Confirmed entries, for the twelve steps' Legacy step (MemberJourney). */
    public static function verifiedCount(int $uid): int
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM member_impact WHERE user_id = ? AND status = 'verified'");
        $st->execute([$uid]);
        return (int) $st->fetchColumn();
    }

    /**
     * Confirmed impact, lifetime and the last twelve months: entries, and lives (each
     * named person once, plus group numbers).
     * @return array{lifetime: array{entries:int, lives:int}, year: array{entries:int, lives:int}}
     */
    public static function totals(int $uid, ?string $today = null): array
    {
        self::ensure();
        $today = $today ?? self::today();
        $from = date('Y-m-d', strtotime($today . ' -1 year +1 day'));
        return ['lifetime' => self::window($uid, '0000-00-00', $today), 'year' => self::window($uid, $from, $today)];
    }

    /** @return array{entries:int, lives:int} */
    public static function window(int $uid, string $from, string $to): array
    {
        $db = Database::pdo();
        $st = $db->prepare("SELECT COUNT(*), COALESCE(SUM(group_size), 0) FROM member_impact WHERE user_id = ? AND status = 'verified' AND happened_on >= ? AND happened_on <= ?");
        $st->execute([$uid, $from, $to]);
        [$n, $groups] = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
        $st = $db->prepare("SELECT COUNT(DISTINCT p.fp) FROM member_impact_people p JOIN member_impact i ON i.id = p.impact_id
            WHERE i.user_id = ? AND i.status = 'verified' AND i.happened_on >= ? AND i.happened_on <= ?");
        $st->execute([$uid, $from, $to]);
        return ['entries' => (int) $n, 'lives' => (int) $st->fetchColumn() + (int) $groups];
    }

    /* ══ Value badges ═══════════════════════════════════════════════════ */

    /**
     * The badges earned from mentors' observations: [{value, label, badge, since}], in
     * the values' order, and whether all seven earn the Seven-Star Distinction.
     * @return array{badges: list<array{value:string,label:string,badge:string,since:string}>, seven: bool}
     */
    public static function badges(int $uid): array
    {
        $since = [];
        try {
            if (class_exists('MentorPortal')) MentorPortal::ensure();
            $st = Database::pdo()->prepare('SELECT v.value_key, MIN(v.observed_at) FROM mentor_values v JOIN mentorships m ON m.id = v.mentorship_id
                WHERE m.mentee_id = ? AND v.level >= ? GROUP BY v.value_key');
            $st->execute([$uid, self::BADGE_LEVEL]);
            foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$k, $at]) $since[(string) $k] = substr((string) $at, 0, 10);
        } catch (Throwable $e) { /* no mentoring yet */ }
        $out = [];
        foreach (self::BADGES as $k => $badge) {
            if (isset($since[$k])) $out[] = ['value' => $k, 'label' => MentorPortal::VALUES[$k] ?? $k, 'badge' => $badge, 'since' => $since[$k]];
        }
        return ['badges' => $out, 'seven' => count($out) === count(self::BADGES)];
    }

    /* ══ The year report ════════════════════════════════════════════════ */

    /** The figures for $year, all from records. */
    public static function yearFigures(int $uid, int $year): array
    {
        $imp = self::window($uid, $year . '-01-01', $year . '-12-31');
        $steps = class_exists('MemberJourney') ? MemberJourney::summary($uid) : ['done' => 0, 'total' => 12];
        $b = self::badges($uid);
        $badgesYear = count(array_filter($b['badges'], static fn($x) => (int) substr($x['since'], 0, 4) === $year));
        $letter = [];
        try { if (class_exists('YearLetter')) $letter = YearLetter::stats(YearLetter::facts($uid, $year), 6); } catch (Throwable $e) {}
        return ['year' => $year, 'steps_done' => (int) $steps['done'], 'steps_total' => (int) $steps['total'], 'impact_entries' => $imp['entries'],
                'lives' => $imp['lives'], 'badges' => count($b['badges']), 'badges_year' => $badgesYear, 'seven' => $b['seven'], 'letter' => $letter];
    }

    /**
     * Issue (once per member per year) and return the report's VerifyHub code. The site
     * issues it, not the member: the actor names no person, so VerifyHub's own-record
     * rule does not apply, and its figures are read from records, never typed.
     */
    public static function yearReport(int $uid, int $year): array
    {
        if ($uid <= 0) return self::no('Please sign in.');
        $now = (int) substr(self::today(), 0, 4);
        if ($year < 2024 || $year > $now) return self::no('Choose this year or an earlier one.');
        $st = Database::pdo()->prepare('SELECT name, email FROM lms_users WHERE id = ?');
        $st->execute([$uid]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) return self::no('No such member.', 'not_found');
        $f = self::yearFigures($uid, $year);
        $key = 'year_report:' . $year;
        $serial = class_exists('Prefs') ? (string) Prefs::get($uid, $key, '') : '';
        $title = 'My Year ' . $year . ': ' . $f['steps_done'] . ' of ' . $f['steps_total'] . ' steps, ' . $f['lives'] . ' ' . ($f['lives'] === 1 ? 'life' : 'lives') . ' impacted (confirmed), '
               . $f['badges'] . ' value badge' . ($f['badges'] === 1 ? '' : 's');
        $d = $serial !== '' ? VerifyHub::registered($serial) : null;
        if ($d && $d['status'] === 'valid' && $d['title'] === $title) return ['ok' => true, 'serial' => $serial, 'url' => VerifyHub::url($serial), 'figures' => $f, 'title' => $title];
        if ($d && $d['status'] === 'valid') VerifyHub::withdraw($serial, 'Replaced by an up-to-date report.', 'system:year-report');
        $r = VerifyHub::register(['issuer' => 'afrovanguard', 'kind' => 'attestation', 'title' => $title, 'holder' => (string) $u['name'], 'holder_email' => (string) $u['email'],
            'issued_on' => min(self::today(), $year . '-12-31'), 'reference' => 'Year report', 'signed_by' => 'Afrovanguard (from its records)'], 'system:year-report');
        if (!$r['ok']) return $r;
        if (class_exists('Prefs')) Prefs::set($uid, $key, (string) $r['serial']);
        return ['ok' => true, 'serial' => (string) $r['serial'], 'url' => (string) $r['url'], 'figures' => $f, 'title' => $title];
    }

    /* ══ Helpers ════════════════════════════════════════════════════════ */

    /** A name as it is counted: lower case, single spaces, letters only. */
    public static function norm(string $n): string
    {
        $n = mb_strtolower(trim((string) preg_replace('/[^\p{L}\s\'-]+/u', ' ', $n)));
        return trim((string) preg_replace('/\s+/u', ' ', $n));
    }

    private static function shape(array $r): array
    {
        return ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'what' => (string) $r['what'], 'happened_on' => (string) $r['happened_on'],
                'people' => (int) $r['named'] + (int) $r['group_size'], 'group' => (int) $r['group_size'] > 0, 'status' => (string) $r['status'],
                'status_label' => self::STATUSES[$r['status']] ?? '', 'reason' => (string) $r['reason']];
    }

    private static function today(): string { return class_exists('Engage') ? Engage::hqToday() : gmdate('Y-m-d'); }
    private static function now(): string { return gmdate('Y-m-d H:i:s'); }
    private static function flat(string $s, int $max): string { return mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($s))), 0, $max); }
    private static function first(string $name): string { return trim((string) strtok(trim($name), ' ')) ?: ''; }

    private static function nameOf(int $uid): string
    {
        try { $st = Database::pdo()->prepare('SELECT name FROM lms_users WHERE id = ?'); $st->execute([$uid]); return self::first((string) $st->fetchColumn()) ?: 'A member'; }
        catch (Throwable $e) { return 'A member'; }
    }

    private static function bell(int $uid, string $key, string $title, string $body = ''): void
    {
        if (!class_exists('Notifications')) return;
        try { Notifications::push($uid, 'impact', $title, $body, '/portal/#growth', $key); } catch (Throwable $e) {}
    }

    private static function no(string $error, string $code = 'invalid'): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
