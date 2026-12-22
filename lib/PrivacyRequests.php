<?php
/**
 * lib/PrivacyRequests.php — a member's own data: take a copy, ask for a
 * correction, ask to be erased; each a case with a deadline.
 *
 * Audit 2026-12-05, finding 15 (P11): the privacy policy promised access and
 * erasure, and there was no way to do either. Under the Nigeria Data
 * Protection Act a request is answered within a month. This is that route:
 *
 *   · export(): everything this site holds about one person, as one JSON
 *     file — every row, in both databases, linked to them by user id, member
 *     id or email address. Passwords, secrets, tokens and hashes never leave.
 *     A member takes it themselves (portal/privacy.php); each copy is logged.
 *   · open(): a request — correct or erase (or a copy made for somebody else
 *     on their behalf) — with a deadline DUE_DAYS from now. It is an owned
 *     queue (QueueOwners 'privacy'): owner, due date, late list, escalation.
 *   · close(): done or refused, always with a note the member is sent.
 *   · erase(): Super Admin only, and held for a second Super Admin when one
 *     exists. It anonymises rather than deletes:
 *       - every column that names or reaches the person (name, email, phone,
 *         birthday, address, notes, guardian and emergency contacts…) on every
 *         row linked to them is blanked; the account cannot sign in again;
 *       - money and accountability records stay (payments, ledgers, the
 *         activity trail), because the law requires them kept, but no longer
 *         say who the person was;
 *       - notifications and sign-in tokens are deleted.
 *     It is refused while the person is on the Studio team, or while a
 *     conduct case or a safeguarding concern about them is open: those are
 *     held for the case, and the refusal says so.
 */
declare(strict_types=1);
require_once __DIR__ . '/Migrator.php';

final class PrivacyRequests
{
    public const DUE_DAYS = 30;
    public const KINDS = ['access' => 'A copy of my data', 'correct' => 'Correct something', 'erase' => 'Erase my account'];
    public const OUTCOMES = ['done' => 'Done', 'refused' => 'Refused'];
    /** Never exported, never touched by the scan. */
    private const SKIP = ['lms_audit', 'privacy_requests', 'app_meta', 'settings_revisions', 'queue_owners', 'safeguarding_audit', 'sqlite_sequence'];
    /** Columns that never leave, whatever table they are in. */
    private const SECRET = '/(password|secret|token|hash|backup|otp|verify_|mfa|cookie|session_key|api_key)/i';
    /** Columns that name or reach a person: blanked on erase. */
    private const PII = '/^(name|full_name|first_name|last_name|other_names|surname|display_name|email|phone|mobile|whatsapp|birthday|birth_year|dob|date_of_birth|address|home_address|notes|about|focus_note|bio|photo|photo_url|avatar|contact|school|occupation|named_text)$|^(guardian|g|ec|nok|kin|parent|referee|emergency)_/i';
    /** Rows deleted outright on erase. */
    private const DELETE = ['user_notifications', 'admin_last_seen', 'face_enrolments'];   // a face template is deleted, never kept anonymised (ADR 0028)
    /** For tests. */
    public static ?int $now = null;

    private static function t(): int { return self::$now ?? time(); }
    private static function at(int $t): string { return gmdate('Y-m-d H:i:s', $t); }

    public static function ensure(): void
    {
        static $done = false;
        if ($done) return;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS privacy_requests (
          id          INTEGER PRIMARY KEY AUTOINCREMENT,
          user_id     INTEGER NOT NULL DEFAULT 0,
          email       VARCHAR(191) NOT NULL DEFAULT '',
          kind        VARCHAR(10) NOT NULL DEFAULT '',
          detail      VARCHAR(2000) NOT NULL DEFAULT '',
          status      VARCHAR(10) NOT NULL DEFAULT 'open',
          due_at      VARCHAR(19) NOT NULL DEFAULT '',
          outcome     VARCHAR(10) NOT NULL DEFAULT '',
          note        VARCHAR(2000) NOT NULL DEFAULT '',
          closed_by   VARCHAR(191) NOT NULL DEFAULT '',
          closed_at   VARCHAR(19) NOT NULL DEFAULT '',
          opened_by   VARCHAR(191) NOT NULL DEFAULT '',
          created_at  VARCHAR(19) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_privacy_status ON privacy_requests (status, due_at);
        CREATE INDEX IF NOT EXISTS idx_privacy_user ON privacy_requests (user_id)");
        $done = true;
    }

    private static function user(int $uid): ?array
    {
        $st = Database::pdo()->prepare('SELECT id, name, email, role, status FROM lms_users WHERE id = ?');
        $st->execute([$uid]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /* ══ Finding a person's rows ═════════════════════════════════════════════ */

    /**
     * Every table that can be linked to one person, with how: [pdo, db, table, column, value, columns].
     * @return list<array{0:PDO,1:string,2:string,3:string,4:int|string,5:list<string>}>
     */
    private static function links(int $uid, string $email): array
    {
        $out = [];
        $dbs = ['main' => Database::pdo()];
        if (class_exists('NgvDb')) { try { $n = NgvDb::pdo(); if ($n !== $dbs['main']) $dbs['ngv'] = $n; } catch (Throwable $e) {} }
        foreach ($dbs as $name => $pdo) {
            foreach (Migrator::allTables($pdo) as $t) {
                if (in_array($t, self::SKIP, true) || !preg_match('/^[a-z0-9_]+$/', $t)) continue;
                $cols = Migrator::columns($pdo, $t);
                if ($t === 'lms_users') { $out[] = [$pdo, $name, $t, 'id', $uid, $cols]; continue; }
                foreach (['user_id', 'member_id', 'subject_id'] as $c) {
                    if (in_array($c, $cols, true)) { $out[] = [$pdo, $name, $t, $c, $uid, $cols]; continue 2; }
                }
                if ($email !== '' && in_array('email', $cols, true)) $out[] = [$pdo, $name, $t, 'email', $email, $cols];
            }
        }
        return $out;
    }

    private static function where(string $col): string { return $col === 'email' ? 'lower(email) = ?' : $col . ' = ?'; }

    /* ══ A copy ══════════════════════════════════════════════════════════════ */

    /** Everything held about one person, secrets left out. */
    public static function export(int $uid): array
    {
        $u = self::user($uid);
        if (!$u) return ['ok' => false, 'error' => 'No such member.'];
        $email = strtolower((string) $u['email']);
        $tables = [];
        foreach (self::links($uid, $email) as [$pdo, $db, $t, $col, $val, $cols]) {
            try {
                $keep = array_values(array_filter($cols, static fn($c) => !preg_match(self::SECRET, $c)));
                if (!$keep) continue;
                $st = $pdo->prepare('SELECT ' . implode(', ', array_map(static fn($c) => Migrator::q($pdo, $c), $keep)) . ' FROM ' . $t . ' WHERE ' . self::where($col) . ' LIMIT 5000');
                $st->execute([$val]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
                if ($rows) $tables[($db === 'ngv' ? 'ngv.' : '') . $t] = $rows;
            } catch (Throwable $e) { error_log('[privacy] export ' . $t . ': ' . $e->getMessage()); }
        }
        ksort($tables);
        return ['ok' => true, 'export' => [
            'about' => 'Everything Afrovanguard holds about you, as of ' . self::at(self::t()) . ' UTC. Passwords and security secrets are never included. Ask in the portal if anything is wrong.',
            'member' => ['id' => (int) $u['id'], 'name' => (string) $u['name'], 'email' => (string) $u['email']],
            'tables' => $tables,
        ]];
    }

    /** A copy taken by the member: logged as an access request answered at once. */
    public static function selfExport(int $uid): array
    {
        $r = self::export($uid);
        if (empty($r['ok'])) return $r;
        self::ensure();
        $u = self::user($uid);
        $now = self::at(self::t());
        Database::pdo()->prepare("INSERT INTO privacy_requests (user_id, email, kind, detail, status, due_at, outcome, note, closed_by, closed_at, opened_by, created_at) VALUES (?, ?, 'access', 'Downloaded by the member.', 'closed', ?, 'done', 'A copy was downloaded straight away.', 'self', ?, 'self', ?)")
            ->execute([$uid, strtolower((string) $u['email']), $now, $now, $now]);
        if (class_exists('AdminAudit')) { try { AdminAudit::log('privacy', 'privacy_export', 'user#' . $uid, 'The member downloaded a copy of their data (' . count($r['export']['tables']) . ' kinds of record).', null, (string) $u['email']); } catch (Throwable $e) {} }
        return $r;
    }

    /* ══ Requests ════════════════════════════════════════════════════════════ */

    /** A member's request (or one opened for them by staff). */
    public static function open(int $uid, string $kind, string $detail, string $by = 'self'): array
    {
        self::ensure();
        if (!isset(self::KINDS[$kind])) return ['ok' => false, 'error' => 'Choose what you are asking for.'];
        $u = self::user($uid);
        if (!$u) return ['ok' => false, 'error' => 'No such member.'];
        $detail = trim($detail);
        if ($kind === 'correct' && mb_strlen($detail) < 10) return ['ok' => false, 'error' => 'Say what is wrong and what it should be.'];
        $st = Database::pdo()->prepare("SELECT id FROM privacy_requests WHERE user_id = ? AND kind = ? AND status = 'open'");
        $st->execute([$uid, $kind]);
        if ($id = (int) $st->fetchColumn()) return ['ok' => true, 'id' => $id, 'existing' => true];
        $now = self::t();
        Database::pdo()->prepare('INSERT INTO privacy_requests (user_id, email, kind, detail, status, due_at, opened_by, created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$uid, strtolower((string) $u['email']), $kind, mb_substr($detail, 0, 2000), 'open', self::at($now + self::DUE_DAYS * 86400), mb_substr($by, 0, 191), self::at($now)]);
        $id = (int) Database::pdo()->lastInsertId();
        if (class_exists('AdminAudit')) { try { AdminAudit::log('privacy', 'privacy_request', 'privacy#' . $id, self::KINDS[$kind] . ' — user#' . $uid . ', due ' . gmdate('Y-m-d', $now + self::DUE_DAYS * 86400), null, $by === 'self' ? (string) $u['email'] : $by); } catch (Throwable $e) {} }
        if (class_exists('Notifications')) { try { Notifications::push($uid, 'reminder', 'We have your request: ' . mb_strtolower(self::KINDS[$kind]), 'We answer by ' . gmdate('j M Y', $now + self::DUE_DAYS * 86400) . '. You will be told here when it is done.', '/portal/#privacyCard', 'privacy-open:' . $id); } catch (Throwable $e) {} }
        return ['ok' => true, 'id' => $id];
    }

    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM privacy_requests WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::shape($r) : null;
    }

    private static function shape(array $r): array
    {
        $due = strtotime((string) $r['due_at'] . ' UTC') ?: 0;
        return ['id' => (int) $r['id'], 'user_id' => (int) $r['user_id'], 'email' => (string) $r['email'], 'kind' => (string) $r['kind'], 'kind_label' => self::KINDS[(string) $r['kind']] ?? (string) $r['kind'],
                'detail' => (string) $r['detail'], 'status' => (string) $r['status'], 'due_at' => (string) $r['due_at'],
                'days_left' => (string) $r['status'] === 'open' ? (int) floor(($due - self::t()) / 86400) : null,
                'outcome' => (string) $r['outcome'], 'note' => (string) $r['note'], 'closed_by' => (string) $r['closed_by'], 'closed_at' => (string) $r['closed_at'],
                'opened_by' => (string) $r['opened_by'], 'created_at' => (string) $r['created_at']];
    }

    /** @param string $status open | closed | all */
    public static function list(string $status = 'open', int $limit = 200): array
    {
        self::ensure();
        $sql = 'SELECT * FROM privacy_requests' . ($status === 'all' ? '' : ' WHERE status = ?') . ' ORDER BY ' . ($status === 'open' ? 'due_at, id' : 'id DESC') . ' LIMIT ' . max(1, min(1000, $limit));
        $st = Database::pdo()->prepare($sql);
        $st->execute($status === 'all' ? [] : [$status === 'closed' ? 'closed' : 'open']);
        return array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public static function forUser(int $uid): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM privacy_requests WHERE user_id = ? ORDER BY id DESC LIMIT 50');
        $st->execute([$uid]);
        return array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Close a request: done or refused, with the note the member is sent. An erase is closed by erase(). */
    public static function close(int $id, string $outcome, string $note, string $by): array
    {
        $r = self::get($id);
        if (!$r || $r['status'] !== 'open') return ['ok' => false, 'error' => 'That request is not open.'];
        if (!isset(self::OUTCOMES[$outcome])) return ['ok' => false, 'error' => 'Choose done or refused.'];
        if ($r['kind'] === 'erase' && $outcome === 'done') return ['ok' => false, 'error' => 'An erasure is done by erasing, not by marking it done.'];
        $note = trim($note);
        if (mb_strlen($note) < 10) return ['ok' => false, 'error' => 'Write what was done, or why not, in a sentence: the member is sent this.'];
        self::finish($r, $outcome, $note, $by);
        return ['ok' => true];
    }

    private static function finish(array $r, string $outcome, string $note, string $by): void
    {
        Database::pdo()->prepare("UPDATE privacy_requests SET status = 'closed', outcome = ?, note = ?, closed_by = ?, closed_at = ? WHERE id = ?")
            ->execute([$outcome, mb_substr($note, 0, 2000), mb_substr($by, 0, 191), self::at(self::t()), $r['id']]);
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('privacy', 'privacy_' . $outcome, 'privacy#' . $r['id'], $r['kind_label'] . ' — ' . $note, null, $by, ['status' => ['from' => 'open', 'to' => $outcome]]); } catch (Throwable $e) {}
        }
        if ($r['kind'] !== 'erase' && class_exists('Notifications')) {
            try { Notifications::push($r['user_id'], 'reminder', 'Your request: ' . mb_strtolower($r['kind_label']) . ' — ' . mb_strtolower(self::OUTCOMES[$outcome]), $note, '/portal/#privacyCard', 'privacy-close:' . $r['id']); } catch (Throwable $e) {}
        }
    }

    /* ══ Erasure ═════════════════════════════════════════════════════════════ */

    /** Why this person cannot be erased now, or '' when they can. */
    public static function blocker(int $uid): string
    {
        $u = self::user($uid);
        if (!$u) return 'No such member.';
        if ((string) $u['status'] === 'erased') return 'Already erased.';
        if (class_exists('AdminRoles') && AdminRoles::roleForEmail((string) $u['email']) !== '') return 'They are on the Studio team. Remove their access first.';
        if (in_array((string) $u['role'], ['superadmin', 'admin'], true)) return 'Their account holds a Studio role. Change it first.';
        try {
            if (class_exists('Sanctions')) {
                Sanctions::ensure();
                $st = Database::pdo()->prepare("SELECT COUNT(*) FROM av_sanctions WHERE subject_id = ? AND status IN ('proposed', 'appealed')");
                $st->execute([$uid]);
                if ((int) $st->fetchColumn() > 0) return 'A conduct case about them is open. Their records are held until it is decided.';
            }
        } catch (Throwable $e) {}
        try {
            if (class_exists('Safeguarding')) {
                Safeguarding::ensure();
                $st = Database::pdo()->prepare("SELECT reporter_id, named_ids FROM safeguarding_concerns WHERE status <> 'closed' AND (reporter_id = ? OR named_ids LIKE ?)");
                $st->execute([$uid, '%' . $uid . '%']);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
                    $list = array_map('intval', preg_split('/[^0-9]+/', (string) $c['named_ids'], -1, PREG_SPLIT_NO_EMPTY) ?: []);
                    if ((int) $c['reporter_id'] === $uid || in_array($uid, $list, true)) return 'A safeguarding concern involving them is open. Their records are held until it is closed.';
                }
            }
        } catch (Throwable $e) {}
        return '';
    }

    /**
     * Erase the person a request is about. Super Admin; held for a second
     * Super Admin when one exists ($approved is the second person's run).
     */
    public static function erase(int $id, string $by, bool $approved = false): array
    {
        $r = self::get($id);
        if (!$r || $r['status'] !== 'open' || $r['kind'] !== 'erase') return ['ok' => false, 'error' => 'That is not an open erasure request.'];
        if (class_exists('AdminRoles') && AdminRoles::roleForEmail(preg_replace('/ \(approved by .*\)$/', '', $by)) !== 'superadmin' && !$approved) return ['ok' => false, 'code' => 'superadmin', 'error' => 'A Super Admin erases an account.'];
        if ($why = self::blocker($r['user_id'])) return ['ok' => false, 'code' => 'blocked', 'error' => $why];
        if (!$approved && class_exists('Approvals') && !Approvals::running() && array_diff(AdminRoles::superadmins(), [strtolower($by)])) {
            return Approvals::hold('privacy_erase', ['request_id' => $id], 'Erase member #' . $r['user_id'] . ' (' . $r['email'] . ') — privacy request #' . $id, $by, 'superadmin', 0, 'superadmin');
        }
        $uid = $r['user_id'];
        $email = $r['email'];
        $touched = [];
        /* The pictures on their People profile hang off the team row, not the account: deleted
           first, while the row still carries their email (ADR 0029). */
        if (class_exists('ProfileGallery') && Database::tableExists('team') && $email !== '') {
            try {
                $tq = Database::pdo()->prepare('SELECT id FROM team WHERE LOWER(email) = ?');
                $tq->execute([strtolower($email)]);
                foreach ($tq->fetchAll(PDO::FETCH_COLUMN) ?: [] as $tid) if (($n = ProfileGallery::clearTeam(Database::pdo(), (int) $tid)) > 0) $touched['team_pictures'] = 'deleted ' . $n;
            } catch (Throwable $e) { error_log('[privacy] team pictures: ' . $e->getMessage()); }
        }
        foreach (self::links($uid, $email) as [$pdo, $db, $t, $col, $val, $cols]) {
            try {
                if (in_array($t, self::DELETE, true) || preg_match('/(^|_)(sessions?|tokens?|remember)$/', $t)) {
                    $st = $pdo->prepare('DELETE FROM ' . $t . ' WHERE ' . self::where($col));
                    $st->execute([$val]);
                    if ($st->rowCount()) $touched[($db === 'ngv' ? 'ngv.' : '') . $t] = 'deleted ' . $st->rowCount();
                    continue;
                }
                $pii = array_values(array_filter($cols, static fn($c) => preg_match(self::PII, $c) && ($c !== $col || $col === 'email')));
                if ($t === 'lms_users') $pii = array_values(array_unique(array_merge($pii, array_filter($cols, static fn($c) => preg_match(self::SECRET, $c) || $c === 'email'))));
                if (!$pii) continue;
                $set = []; $args = [];
                foreach ($pii as $c) {
                    $q = Migrator::q($pdo, $c);
                    if ($c === 'email') { $set[] = $q . ' = ?'; $args[] = 'erased-' . $uid . '-' . bin2hex(random_bytes(3)) . '@erased.invalid'; }
                    elseif (in_array($c, ['name', 'full_name', 'display_name'], true)) { $set[] = $q . ' = ?'; $args[] = 'Erased member'; }
                    elseif ($c === 'password_hash') { $set[] = $q . ' = ?'; $args[] = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT); }
                    else { $set[] = $q . ' = ' . (self::numeric($pdo, $t, $c) ? '0' : "''"); }
                }
                $args[] = $val;
                $st = $pdo->prepare('UPDATE ' . $t . ' SET ' . implode(', ', $set) . ' WHERE ' . self::where($col));
                $st->execute($args);
                if ($st->rowCount()) $touched[($db === 'ngv' ? 'ngv.' : '') . $t] = 'anonymised ' . $st->rowCount();
            } catch (Throwable $e) { error_log('[privacy] erase ' . $t . ': ' . $e->getMessage()); $touched[$t] = 'failed'; }
        }
        Database::pdo()->prepare("UPDATE lms_users SET status = 'erased' WHERE id = ?")->execute([$uid]);
        /* The request keeps no address either: the case says what was done, not to whom. */
        Database::pdo()->prepare("UPDATE privacy_requests SET email = '', detail = '' WHERE user_id = ?")->execute([$uid]);
        ksort($touched);
        $note = 'Erased: ' . count($touched) . ' kinds of record anonymised or deleted. Money and accountability records were kept without the person\'s identity, as the law requires.';
        self::finish($r + ['kind' => 'erase'], 'done', $note, $by);
        if (class_exists('AdminAudit')) { try { AdminAudit::log('privacy', 'privacy_erased', 'user#' . $uid, $note . ' ' . implode('; ', array_map(static fn($k, $v) => $k . ': ' . $v, array_keys($touched), $touched)), null, $by); } catch (Throwable $e) {} }
        return ['ok' => true, 'touched' => $touched];
    }

    private static function numeric(PDO $pdo, string $t, string $c): bool
    {
        try {
            if (Migrator::driver($pdo) === 'sqlite') {
                foreach ($pdo->query('PRAGMA table_info(' . $t . ')') as $r) if ((string) $r['name'] === $c) return (bool) preg_match('/INT|REAL|NUM|DEC|FLOAT|DOUBLE/i', (string) $r['type']);
                return false;
            }
            $st = $pdo->prepare('SELECT data_type FROM information_schema.columns WHERE table_name = ? AND column_name = ?' . (Migrator::driver($pdo) === 'mysql' ? ' AND table_schema = DATABASE()' : ''));
            $st->execute([$t, $c]);
            return (bool) preg_match('/int|real|numeric|decimal|float|double/i', (string) $st->fetchColumn());
        } catch (Throwable $e) { return false; }
    }
}
