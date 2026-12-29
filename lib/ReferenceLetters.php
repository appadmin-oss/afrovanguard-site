<?php
/**
 * lib/ReferenceLetters.php — volunteer reference letters, record first (ADR 0036).
 *
 * The brief: "check a member's record before giving any volunteer a reference".
 * So a letter cannot be issued without the record:
 *
 *   · record() gathers what the organisation knows: the commitment standing (CPI,
 *     ADR 0032), certificates, meetings attended on time, tasks done, projects,
 *     volunteer hours, a break. It returns a check code made from those facts.
 *   · issue() needs that check code, recomputed here. A letter typed without
 *     opening the record, or after the record changed, is refused.
 *   · The standard: last quarter's CPI at 500 or more, or a commitment certificate
 *     in the last four quarters. Below it, staff must give a reason and the letter
 *     waits for a second person (Approvals, op 'reference_letter').
 *   · Never your own record. Every issue and revoke is audited. The letter only
 *     states facts from the record, and it can be checked by its number.
 */
declare(strict_types=1);

final class ReferenceLetters
{
    public const LOOKBACK_QUARTERS = 4;
    public const SERIAL_RE = '/^AVR-[0-9A-F]{10}$/';
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        require_once AV_ROOT . '/lib/Migrations.php';
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0023_reference_letters.main.sql');
    }

    /** Members by name or email, for the Studio picker. */
    public static function find(string $q, int $limit = 10): array
    {
        /* Wildcards are dropped rather than escaped: LIKE's escape character reads differently in SQLite and MySQL. */
        $q = trim(str_replace(['%', '_', '\\'], '', mb_strtolower($q)));
        if (mb_strlen($q) < 2) return [];
        $like = '%' . $q . '%';
        $st = Database::pdo()->prepare('SELECT id, name, email FROM lms_users WHERE LOWER(name) LIKE ? OR LOWER(email) LIKE ? ORDER BY name LIMIT ' . max(1, min(25, $limit)));
        $st->execute([$like, $like]);
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'email' => (string) $r['email']], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * The member's record as staff must see it before any letter. Null when there
     * is no such member.
     */
    public static function record(int $uid, string $today): ?array
    {
        self::ensure();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id, name, email, created_at FROM lms_users WHERE id = ?');
        $st->execute([$uid]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) return null;

        $standing = MeetingDiary::standing($uid, $today);
        $window = self::window($today);
        $recent = array_values(array_filter($standing['certificates'], static fn($c) => in_array($c['quarter'], $window, true)));
        $projects = class_exists('WorkProjects') ? WorkProjects::involvedFor($pdo, $uid) : [];
        $hours = 0.0;
        if (class_exists('Volunteers')) { try { $hours = (float) (Volunteers::hoursFor($uid)['total'] ?? 0); } catch (Throwable $e) { $hours = 0.0; } }
        $break = class_exists('MemberBreak') ? MemberBreak::current($uid, $today) : null;

        $prev = $standing['previous'];
        $meets = $prev['passed'] || $recent !== [];
        $why = $prev['passed']
            ? 'Last quarter (' . str_replace('-', ' ', $prev['quarter']) . ') CPI ' . $prev['cpi'] . ' of 1,000, at or above ' . MeetingDiary::CPI_PASS . '.'
            : ($recent !== []
                ? count($recent) . ' commitment certificate' . (count($recent) === 1 ? '' : 's') . ' in the last ' . self::LOOKBACK_QUARTERS . ' quarters.'
                : 'No quarter at ' . MeetingDiary::CPI_PASS . ' or more in the last ' . self::LOOKBACK_QUARTERS . ' quarters. A letter needs a reason and a second approver.');

        $facts = [
            'user_id' => (int) $u['id'], 'name' => (string) $u['name'], 'email' => strtolower((string) $u['email']),
            'member_since' => substr((string) $u['created_at'], 0, 10),
            'previous' => ['quarter' => $prev['quarter'], 'cpi' => $prev['cpi'], 'tier' => $prev['tier'], 'passed' => $prev['passed'], 'has' => $prev['has']],
            'current' => ['quarter' => $standing['current']['quarter'], 'cpi' => $standing['current']['cpi'], 'has' => $standing['current']['has']],
            'certificates' => array_map(static fn($c) => ['quarter' => $c['quarter'], 'serial' => $c['serial'], 'cpi' => $c['cpi'], 'tier' => $c['tier']], $recent),
            'certificates_total' => count($standing['certificates']),
            'meetings_attended' => PersonRecord::meetingsAttended($pdo, $uid),
            'tasks_done' => PersonRecord::tasksDone($pdo, $uid),
            'projects' => array_slice(array_map(static fn($p) => $p['title'], $projects), 0, 8),
            'projects_total' => count($projects),
            'volunteer_hours' => round($hours, 1),
            'on_break' => $break !== null,
            'letters' => self::countFor($uid),
            'meets' => $meets,
        ];
        return $facts + ['why' => $why, 'check' => self::check($facts, $today)];
    }

    /**
     * Issue a letter. $in: addressed_to, purpose, check, reason. $approved is true only
     * when Approvals runs a held letter: the requester checked the record then, so the
     * check code (which is dated) is not asked for again, but the record is re-read.
     * Returns code 'needs_approval' when the member is below the standard and nobody
     * has approved yet; the caller holds it (Approvals::hold).
     */
    public static function issue(int $uid, array $in, string $actor, string $today, bool $approved = false): array
    {
        self::ensure();
        $rec = self::record($uid, $today);
        if (!$rec) return ['ok' => false, 'code' => 'not_found', 'error' => 'No such member.'];
        if (self::own($rec['email'], $actor) && !AdminRoles::alone($actor, 'members', 'Issued their own reference letter', 'user:' . $uid)) return ['ok' => false, 'code' => 'own_record', 'error' => 'Somebody else writes your own reference.'];
        if (!$approved && !hash_equals($rec['check'], (string) ($in['check'] ?? ''))) {
            return ['ok' => false, 'code' => 'record_not_checked', 'error' => 'Open the member\'s record first. It may have changed since you looked.'];
        }
        $to = self::clean((string) ($in['addressed_to'] ?? ''), 160);
        $purpose = self::clean((string) ($in['purpose'] ?? ''), 300);
        $reason = self::clean((string) ($in['reason'] ?? ''), 480);
        if (mb_strlen($to) < 2) return ['ok' => false, 'code' => 'invalid', 'error' => 'Say who the letter is for.'];
        if (mb_strlen($purpose) < 5) return ['ok' => false, 'code' => 'invalid', 'error' => 'Say what the reference is for.'];
        if (!$rec['meets']) {
            if (mb_strlen($reason) < 15) return ['ok' => false, 'code' => 'reason_needed', 'error' => 'This member is below the standard. Give a reason of at least 15 characters.'];
            if (!$approved) {
                return ['ok' => false, 'code' => 'needs_approval', 'summary' => 'Reference letter for ' . $rec['name'] . ' (below the standard: ' . $rec['why'] . ') to ' . $to . '. Reason: ' . $reason,
                        'args' => ['user_id' => $uid, 'addressed_to' => $to, 'purpose' => $purpose, 'reason' => $reason]];
            }
        }
        $pdo = Database::pdo();
        $serial = '';
        for ($i = 0; $i < 5 && $serial === ''; $i++) {
            $try = 'AVR-' . strtoupper(bin2hex(random_bytes(5)));
            $st = $pdo->prepare('SELECT 1 FROM reference_letters WHERE serial = ?');
            $st->execute([$try]);
            if (!$st->fetchColumn()) $serial = $try;
        }
        $snapshot = $rec; unset($snapshot['check']);
        $pdo->prepare('INSERT INTO reference_letters (user_id, serial, addressed_to, purpose, record, meets, reason, issued_by, issued_at, status) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$uid, $serial, $to, $purpose, (string) json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                       $rec['meets'] ? 1 : 0, $reason, mb_substr($actor, 0, 191), gmdate('Y-m-d H:i:s'), 'valid']);
        $id = (int) $pdo->lastInsertId();
        AdminAudit::log('people', 'reference_letter_issue', 'user:' . $uid, 'Reference letter ' . $serial . ' for ' . $rec['name'] . ' to ' . $to
            . ($rec['meets'] ? '' : ' (below the standard; reason: ' . $reason . ')'), null, $actor);
        if (class_exists('Notifications')) {
            Notifications::push($uid, 'reference', 'A reference letter was issued for you', 'Afrovanguard wrote a reference for you to ' . $to . '. Its number is ' . $serial . '.', VerifyHub::url($serial), 'ref:' . $serial);
        }
        return ['ok' => true, 'id' => $id, 'serial' => $serial];
    }

    /** Revoke a letter. Never your own. Audited with the reason. */
    public static function revoke(int $id, string $reason, string $actor): array
    {
        self::ensure();
        $row = self::get($id);
        if (!$row) return ['ok' => false, 'code' => 'not_found', 'error' => 'No such letter.'];
        if (self::own((string) $row['email'], $actor) && !AdminRoles::alone($actor, 'members', 'Revoked their own reference letter', 'reference:' . $id)) return ['ok' => false, 'code' => 'own_record', 'error' => 'Somebody else revokes your own reference.'];
        if ($row['status'] !== 'valid') return ['ok' => false, 'code' => 'revoked', 'error' => 'That letter is already revoked.'];
        $reason = self::clean($reason, 300);
        if (mb_strlen($reason) < 5) return ['ok' => false, 'code' => 'invalid', 'error' => 'Say why the letter is revoked.'];
        Database::pdo()->prepare("UPDATE reference_letters SET status = 'revoked', revoked_by = ?, revoked_at = ?, revoke_reason = ? WHERE id = ? AND status = 'valid'")
            ->execute([mb_substr($actor, 0, 191), gmdate('Y-m-d H:i:s'), $reason, $id]);
        AdminAudit::log('people', 'reference_letter_revoke', 'user:' . $row['user_id'], 'Revoked reference letter ' . $row['serial'] . ': ' . $reason, null, $actor);
        return ['ok' => true];
    }

    /** One letter with its record and the letter's text, for the Studio. */
    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT r.*, u.name, u.email FROM reference_letters r LEFT JOIN lms_users u ON u.id = r.user_id WHERE r.id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $r['record'] = json_decode((string) $r['record'], true) ?: [];
        $r['id'] = (int) $r['id']; $r['user_id'] = (int) $r['user_id']; $r['meets'] = (int) $r['meets'] === 1;
        $r['text'] = self::text($r);
        return $r;
    }

    /** The newest letters, for the Studio list. */
    public static function recent(int $limit = 100): array
    {
        self::ensure();
        $rows = Database::pdo()->query('SELECT r.id, r.serial, r.user_id, r.addressed_to, r.meets, r.issued_by, r.issued_at, r.status, u.name FROM reference_letters r LEFT JOIN lms_users u ON u.id = r.user_id ORDER BY r.id DESC LIMIT ' . max(1, min(500, $limit)))->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'serial' => (string) $r['serial'], 'name' => (string) $r['name'], 'addressed_to' => (string) $r['addressed_to'],
            'meets' => (int) $r['meets'] === 1, 'issued_by' => (string) $r['issued_by'], 'issued_at' => substr((string) $r['issued_at'], 0, 10), 'status' => (string) $r['status']], $rows);
    }

    /** What the public check shows: the name, the date and whether it stands. Nothing from the record. */
    public static function verify(string $serial): ?array
    {
        self::ensure();
        $serial = strtoupper(trim($serial));
        if (!preg_match(self::SERIAL_RE, $serial)) return null;
        $st = Database::pdo()->prepare('SELECT r.serial, r.addressed_to, r.issued_at, r.status, r.revoked_at, u.name FROM reference_letters r LEFT JOIN lms_users u ON u.id = r.user_id WHERE r.serial = ?');
        $st->execute([$serial]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['serial' => (string) $r['serial'], 'name' => (string) $r['name'], 'addressed_to' => (string) $r['addressed_to'],
                     'issued_on' => substr((string) $r['issued_at'], 0, 10), 'valid' => $r['status'] === 'valid', 'revoked_on' => substr((string) $r['revoked_at'], 0, 10)] : null;
    }

    /** The letter, in plain paragraphs. Only facts from the record at the time it was issued. */
    public static function text(array $row): string
    {
        $rec = (array) ($row['record'] ?? []);
        $name = (string) ($rec['name'] ?? $row['name'] ?? 'This member');
        $since = (string) ($rec['member_since'] ?? '');
        $p = [];
        $p[] = 'To ' . (string) $row['addressed_to'] . ',';
        $p[] = 'Reference for ' . $name;
        $p[] = $name . ' has been a member of Afrovanguard' . ($since !== '' ? ' since ' . date('F Y', strtotime($since)) : '') . '.';
        $certs = (array) ($rec['certificates'] ?? []);
        if ($certs) {
            $last = $certs[0];
            $p[] = 'In the last four quarters they earned ' . count($certs) . ' commitment certificate' . (count($certs) === 1 ? '' : 's')
                 . ', most recently for ' . str_replace('-', ' ', (string) $last['quarter']) . ' with a CPI of ' . (int) $last['cpi'] . ' of 1,000 (' . ucfirst((string) $last['tier']) . ').';
        } elseif (!empty($rec['previous']['has'])) {
            $p[] = 'Their commitment score for ' . str_replace('-', ' ', (string) $rec['previous']['quarter']) . ' was ' . (int) $rec['previous']['cpi'] . ' of 1,000.';
        }
        $did = [];
        if (($n = (int) ($rec['meetings_attended'] ?? 0)) > 0) $did[] = 'attended ' . $n . ' meeting' . ($n === 1 ? '' : 's') . ' on time';
        if (($n = (int) ($rec['tasks_done'] ?? 0)) > 0) $did[] = 'completed ' . $n . ' task' . ($n === 1 ? '' : 's');
        if (($n = (int) ($rec['projects_total'] ?? 0)) > 0) $did[] = 'took part in ' . $n . ' project' . ($n === 1 ? '' : 's') . ((array) ($rec['projects'] ?? []) ? ' (' . implode(', ', array_slice((array) $rec['projects'], 0, 3)) . ')' : '');
        if (($h = (float) ($rec['volunteer_hours'] ?? 0)) > 0) $did[] = 'logged ' . rtrim(rtrim(number_format($h, 1), '0'), '.') . ' volunteer hours';
        if ($did) $p[] = 'They have ' . self::join($did) . '.';
        $p[] = 'This reference is given for: ' . (string) $row['purpose'] . '.';
        $p[] = 'Check this letter at ' . VerifyHub::url((string) $row['serial']);
        $p[] = 'For Afrovanguard, ' . date('j F Y', strtotime((string) $row['issued_at']));
        return implode("\n\n", $p);
    }

    /* ── internals ───────────────────────────────────────────────────────── */

    /** The quarters that count: the last LOOKBACK_QUARTERS that have ended. */
    private static function window(string $today): array
    {
        $out = []; $d = substr($today, 0, 7) . '-01';
        for ($i = 1; $i <= self::LOOKBACK_QUARTERS; $i++) $out[] = MeetingDiary::quarterOf(date('Y-m-d', strtotime($d . ' -' . (3 * $i) . ' months')));
        return $out;
    }

    private static function check(array $facts, string $today): string
    {
        return substr(hash_hmac('sha256', 'reference|' . substr($today, 0, 10) . '|' . json_encode($facts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), av_secret()), 0, 32);
    }

    private static function countFor(int $uid): int
    {
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM reference_letters WHERE user_id = ? AND status = 'valid'");
        $st->execute([$uid]);
        return (int) $st->fetchColumn();
    }

    /** True when any email in the actor string (requester, or "(approved by …)") is the member's. */
    private static function own(string $memberEmail, string $actor): bool
    {
        $memberEmail = strtolower(trim($memberEmail));
        if ($memberEmail === '' || !preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $actor, $m)) return false;
        return in_array($memberEmail, array_map('strtolower', $m[0]), true);
    }

    private static function clean(string $s, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', strip_tags($s))), 0, $max);
    }

    private static function join(array $parts): string
    {
        if (count($parts) < 2) return (string) ($parts[0] ?? '');
        $last = array_pop($parts);
        return implode(', ', $parts) . ' and ' . $last;
    }
}
