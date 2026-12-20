<?php
/**
 * lib/AdminAudit.php — one activity trail for admin actions, per area
 * (mentorship, academy, members, …), with reversible UNDO.
 *
 * Writes to the existing lms_audit table (so the Diary/Academy audit entries
 * already written via LmsRepository::audit() show up in the same trail), adding
 * area + an optional undo payload. UNDO dispatches to the owning domain class's
 * static applyUndo($op, $args) — only whitelisted classes can be called.
 */
declare(strict_types=1);

final class AdminAudit
{
    /** Domain classes allowed to receive an undo dispatch. */
    private const UNDOABLE = ['Mentorship', 'AvRules', 'AvKnowledge', 'AvSettings'];

    private static bool $ready = false;

    private static function ensure(): void
    {
        if (self::$ready) return;
        $db = Database::pdo();
        // The table itself is created by LmsRepository; create defensively too — but only when it
        // is missing. On MySQL any CREATE, even IF NOT EXISTS and even one that fails, commits the
        // caller's open transaction, so logging inside a transaction broke its commit (the 2017-2025
        // past-work seed, migration 0040, stopped every later migration on MySQL; P93).
        try {
            if (!Database::tableExists('lms_audit')) $db->exec("CREATE TABLE IF NOT EXISTS lms_audit (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                actor TEXT NOT NULL DEFAULT 'admin', action TEXT NOT NULL,
                target TEXT NOT NULL DEFAULT '', detail TEXT NOT NULL DEFAULT '',
                ip TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )");
        } catch (Throwable $e) { /* MySQL/Postgres: table managed elsewhere */ }
        foreach ([['area', "VARCHAR(24) NOT NULL DEFAULT 'admin'"], ['undo', 'TEXT'], ['undone', 'INTEGER NOT NULL DEFAULT 0'],
                  ['diff', 'TEXT'], ['chain', "VARCHAR(64) NOT NULL DEFAULT ''"]] as [$col, $type]) {
            // `undo` is a RESERVED word in MySQL/MariaDB — quote every identifier so
            // the ADD COLUMN (and the reads/writes below) don't 1064 on those engines.
            try { if (!Database::columnExists('lms_audit', $col)) $db->exec('ALTER TABLE lms_audit ADD COLUMN ' . Database::quoteIdent($col) . ' ' . $type); }
            catch (Throwable $e) { /* exists / driver quirk */ }
        }
        self::$ready = true;
    }

    /**
     * Record an admin action.
     * $undo (optional): ['class'=>'Mentorship','op'=>'pair_status','args'=>[...],'label'=>'Re-open pairing']
     */
    /**
     * Who did it.
     *
     * The actor used to DEFAULT to the literal string 'admin', and of the
     * hundred-odd call sites exactly one passed anything else. So the trail
     * recorded that "admin" suspended a member, changed a role, sent a bulk
     * message or ran an export — and with two or more administrators,
     * nobody could tell who. An audit trail that cannot answer "who" is a
     * log.
     *
     * The audit's own suggestion was to make the parameter required. A
     * correct DEFAULT is better: required means a hundred edits and a
     * hundred chances to pass the wrong thing, and the next caller added
     * after that is one more chance. Resolved here, it is right by
     * construction and cannot be forgotten.
     *
     * av_admin_actor() answers with the signed-in person's email whoever
     * they are, so a member-initiated row names the member rather than
     * "admin" too. A break-glass token has no identity to borrow and says
     * so — "super_admin (token)" is the truth and is more useful than a
     * name it cannot prove. Unattended work still reads 'admin', which is
     * what it has always read.
     */
    private static function actor(?string $given): string
    {
        $given = trim((string) $given);
        if ($given !== '' && $given !== 'admin') return $given;

        return function_exists('av_admin_actor') ? av_admin_actor() : ($given ?: 'admin');
    }

    public static function log(string $area, string $action, string $target = '', string $detail = '', ?array $undo = null, ?string $actor = null, array $diff = []): void
    {
        $actor = self::actor($actor);
        self::ensure();
        $ip = function_exists('av_client_ip') ? av_client_ip() : '';
        $undoJson = ($undo && in_array($undo['class'] ?? '', self::UNDOABLE, true)) ? json_encode($undo, JSON_UNESCAPED_SLASHES) : null;
        $diffJson = $diff ? mb_substr((string) json_encode($diff, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 4000) : null;
        try {
            $U = Database::quoteIdent('undo'); // reserved word in MySQL/MariaDB
            Database::pdo()->prepare("INSERT INTO lms_audit (actor, action, target, detail, ip, area, {$U}, undone, diff) VALUES (?,?,?,?,?,?,?,0,?)")
                ->execute([$actor ?: 'admin', $action, mb_substr($target, 0, 300), mb_substr($detail, 0, 600), $ip, mb_substr($area, 0, 24), $undoJson, $diffJson]);
        } catch (Throwable $e) { error_log('[adminaudit] write skipped: ' . $e->getMessage()); }
        self::seal();
    }

    /* ══ Old → new (audit L4) ════════════════════════════════════════════════
       What a change changed, not just that it happened. A secret's value is
       never written: it reads "(changed)", so the trail is not a key store. */

    /**
     * @param array<string,mixed> $old
     * @param array<string,mixed> $new
     * @param list<string> $secret keys whose values are never recorded
     * @return array<string, array{from:mixed, to:mixed}>
     */
    public static function changes(array $old, array $new, array $secret = []): array
    {
        $out = [];
        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $k) {
            $a = $old[$k] ?? null; $b = $new[$k] ?? null;
            $norm = static fn($v) => is_bool($v) ? ($v ? 1 : 0) : (is_array($v) ? json_encode($v) : (is_scalar($v) ? (string) $v : null));
            if ($norm($a) === $norm($b)) continue;
            $out[(string) $k] = in_array((string) $k, $secret, true)
                ? ['from' => $a === null || $a === '' ? '' : '(set)', 'to' => $b === null || $b === '' ? '' : '(changed)']
                : ['from' => is_string($a) ? mb_substr($a, 0, 200) : $a, 'to' => is_string($b) ? mb_substr($b, 0, 200) : $b];
        }
        return $out;
    }

    /* ══ Tamper evidence (audit L4) ══════════════════════════════════════════
       Every row is chained: chain = sha256(previous row's chain + this row's
       fields), in id order. Change, delete or reorder a row and every chain
       after it stops matching. Rewriting the whole chain from the database is
       caught by the checkpoint: the head (last id and its chain), signed with
       the site secret and kept OUTSIDE the database (av_private_path). A
       database-only attacker can rewrite rows but not the signed head.

       `undone` is left out of the hash: undo flips it on purpose, and records
       its own row when it does. */

    public const GENESIS = 'av-audit-genesis';
    public const HEAD_FILE = 'audit-head.json';

    private static function canon(array $r): string
    {
        return (string) json_encode([(int) $r['id'], (string) $r['actor'], (string) $r['action'], (string) $r['target'], (string) $r['detail'],
            (string) ($r['ip'] ?? ''), (string) ($r['area'] ?? ''), (string) ($r['undo'] ?? ''), (string) ($r['diff'] ?? ''), (string) $r['created_at']],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function link(string $prev, array $row): string { return hash('sha256', $prev . "\n" . self::canon($row)); }

    private static function secret(): string { return function_exists('av_secret') ? av_secret() : 'av-audit'; }
    private static function headPath(): string { return av_private_path(self::HEAD_FILE); }

    /** Chain every row not yet chained, in id order, then move the signed head. Returns how many. */
    public static function seal(int $max = 5000): int
    {
        self::ensure();
        $pdo = Database::pdo();
        try {
            $last = $pdo->query("SELECT id, chain FROM lms_audit WHERE chain <> '' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            $prev = $last ? (string) $last['chain'] : self::GENESIS;
            $st = $pdo->prepare("SELECT * FROM lms_audit WHERE chain = '' AND id > ? ORDER BY id LIMIT " . max(1, min(20000, $max)));
            $st->execute([$last ? (int) $last['id'] : 0]);
            $up = $pdo->prepare("UPDATE lms_audit SET chain = ? WHERE id = ? AND chain = ''");
            $n = 0; $headId = $last ? (int) $last['id'] : 0;
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $prev = self::link($prev, $r);
                $up->execute([$prev, (int) $r['id']]);
                $headId = (int) $r['id']; $n++;
            }
            if ($n > 0) self::writeHead($headId, $prev);
            return $n;
        } catch (Throwable $e) { error_log('[adminaudit] seal: ' . $e->getMessage()); return 0; }
    }

    private static function writeHead(int $id, string $chain): void
    {
        $body = ['id' => $id, 'chain' => $chain, 'at' => gmdate('Y-m-d H:i:s')];
        $body['mac'] = hash_hmac('sha256', 'av-audit-head|' . $id . '|' . $chain, self::secret());
        $path = self::headPath();
        @file_put_contents($path . '.tmp', json_encode($body));
        @rename($path . '.tmp', $path);
        @chmod($path, 0600);
    }

    /** The signed head, or null (none yet, or its signature is wrong — see verify()). */
    public static function head(): ?array
    {
        $raw = @file_get_contents(self::headPath());
        if ($raw === false || $raw === '') return null;
        $h = json_decode($raw, true);
        return is_array($h) && isset($h['id'], $h['chain'], $h['mac']) ? $h : ['id' => 0, 'chain' => '', 'mac' => '', 'bad' => true];
    }

    /**
     * Walk the chain. ok=false names the first row that no longer matches and why.
     * @return array{ok:bool, checked:int, broken_at:?int, reason:string, unsealed:int}
     */
    public static function verify(): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $prev = self::GENESIS; $checked = 0; $lastId = 0; $lastChain = '';
        $after = 0;
        do {
            $st = $pdo->prepare("SELECT * FROM lms_audit WHERE chain <> '' AND id > ? ORDER BY id LIMIT 5000");
            $st->execute([$after]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $r) {
                $want = self::link($prev, $r);
                if (!hash_equals($want, (string) $r['chain'])) {
                    return ['ok' => false, 'checked' => $checked, 'broken_at' => (int) $r['id'], 'reason' => 'Row #' . (int) $r['id'] . ' does not match the chain: it, or a row before it, was changed or deleted.', 'unsealed' => 0];
                }
                $prev = $want; $checked++; $lastId = (int) $r['id']; $lastChain = $want; $after = $lastId;
            }
        } while (count($rows) === 5000);
        $h = self::head();
        if ($h !== null) {
            if (!empty($h['bad']) || !hash_equals(hash_hmac('sha256', 'av-audit-head|' . (int) $h['id'] . '|' . (string) $h['chain'], self::secret()), (string) $h['mac'])) {
                return ['ok' => false, 'checked' => $checked, 'broken_at' => null, 'reason' => 'The signed checkpoint does not verify: it was altered.', 'unsealed' => 0];
            }
            if ((int) $h['id'] > $lastId) {
                return ['ok' => false, 'checked' => $checked, 'broken_at' => (int) $h['id'], 'reason' => 'Rows up to #' . (int) $h['id'] . ' were chained, but the trail now ends at #' . $lastId . ': the latest rows were deleted.', 'unsealed' => 0];
            }
            $st = $pdo->prepare('SELECT chain FROM lms_audit WHERE id = ?');
            $st->execute([(int) $h['id']]);
            if (!hash_equals((string) $h['chain'], (string) $st->fetchColumn())) {
                return ['ok' => false, 'checked' => $checked, 'broken_at' => (int) $h['id'], 'reason' => 'The chain was rewritten: row #' . (int) $h['id'] . ' no longer carries the value the signed checkpoint recorded.', 'unsealed' => 0];
            }
        } elseif ($checked > 0) {
            return ['ok' => false, 'checked' => $checked, 'broken_at' => null, 'reason' => 'The signed checkpoint is missing.', 'unsealed' => 0];
        }
        $uns = (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE chain = ''")->fetchColumn();
        return ['ok' => true, 'checked' => $checked, 'broken_at' => null, 'reason' => '', 'unsealed' => $uns];
    }

    /**
     * The daily check: chain what is new, verify, and tell every Super Admin
     * the day it fails. Returns the verify() result.
     */
    public static function dailyCheck(): array
    {
        self::seal(20000);
        $v = self::verify();
        if (!$v['ok'] && class_exists('Notifications')) {
            try {
                foreach ((class_exists('StaffContacts') ? StaffContacts::superadminIds() : []) ?: [] as $uid) {
                    Notifications::push((int) $uid, 'reminder', 'The activity log failed its integrity check', $v['reason'] . "\nOpen Studio → Activity and check it before relying on the trail.", '/admin/#activity', 'audit-broken:' . gmdate('Y-m-d'));
                }
            } catch (Throwable $e) { error_log('[adminaudit] notify: ' . $e->getMessage()); }
            error_log('[adminaudit] INTEGRITY: ' . $v['reason']);
        }
        try { Database::pdo()->prepare("INSERT INTO lms_audit (actor, action, target, detail, area, undone) VALUES ('system', ?, '', ?, 'audit', 0)")
                ->execute([$v['ok'] ? 'chain_verified' : 'chain_broken', $v['ok'] ? $v['checked'] . ' rows verified' : $v['reason']]); } catch (Throwable $e) {}
        self::seal();
        return $v;
    }

    /* ══ Search and export (audit L4) ════════════════════════════════════════ */

    /** @return array{0:string, 1:list<mixed>} WHERE clause and its arguments */
    private static function where(array $f): array
    {
        $w = []; $a = [];
        foreach (['actor', 'target', 'action'] as $k) {
            $v = trim((string) ($f[$k] ?? ''));
            if ($v !== '') { $w[] = 'lower(' . $k . ') LIKE ?'; $a[] = '%' . mb_strtolower($v) . '%'; }
        }
        $area = trim((string) ($f['area'] ?? ''));
        if ($area !== '' && $area !== 'all') { $w[] = 'area = ?'; $a[] = $area; }
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') { $w[] = '(lower(detail) LIKE ? OR lower(target) LIKE ?)'; $a[] = '%' . mb_strtolower($q) . '%'; $a[] = '%' . mb_strtolower($q) . '%'; }
        $from = (string) ($f['from'] ?? ''); $to = (string) ($f['to'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $w[] = 'created_at >= ?'; $a[] = $from . ' 00:00:00'; }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) { $w[] = 'created_at <= ?'; $a[] = $to . ' 23:59:59'; }
        return [$w ? ' WHERE ' . implode(' AND ', $w) : '', $a];
    }

    /** Filtered, newest first: actor, target, action, area, words, from/to day. */
    public static function search(array $f, int $limit = 100, int $offset = 0): array
    {
        self::ensure();
        [$w, $a] = self::where($f);
        $pdo = Database::pdo();
        $c = $pdo->prepare('SELECT COUNT(*) FROM lms_audit' . $w); $c->execute($a);
        $st = $pdo->prepare('SELECT id, actor, action, target, detail, area, diff, ' . Database::quoteIdent('undo') . ', undone, created_at FROM lms_audit' . $w . ' ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)) . ' OFFSET ' . max(0, $offset));
        $st->execute($a);
        $rows = array_map(static fn($r) => ['id' => (int) $r['id'], 'actor' => (string) $r['actor'], 'action' => (string) $r['action'], 'target' => (string) $r['target'],
            'detail' => (string) $r['detail'], 'area' => (string) ($r['area'] ?? ''), 'diff' => $r['diff'] ? (json_decode((string) $r['diff'], true) ?: []) : [],
            'undone' => (int) ($r['undone'] ?? 0), 'created_at' => (string) $r['created_at'],
            'can_undo' => (bool) ($r['undo'] && empty($r['undone'])), 'undo_label' => (string) ((json_decode((string) ($r['undo'] ?? ''), true) ?: [])['label'] ?? 'Undo')], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
        return ['total' => (int) $c->fetchColumn(), 'rows' => $rows];
    }

    /** A spreadsheet cell that cannot run as a formula. */
    private static function cell(string $v): string
    {
        if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) $v = "'" . $v;
        return '"' . str_replace('"', '""', $v) . '"';
    }

    /** The filtered trail as CSV, oldest first, with each row's chain value so a copy can be checked later. */
    public static function csv(array $f, int $max = 50000): string
    {
        self::ensure();
        [$w, $a] = self::where($f);
        $st = Database::pdo()->prepare('SELECT id, created_at, actor, area, action, target, detail, diff, undone, chain FROM lms_audit' . $w . ' ORDER BY id LIMIT ' . max(1, min(200000, $max)));
        $st->execute($a);
        $out = "id,when_utc,actor,area,action,target,detail,old_to_new,undone,chain\r\n";
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $d = $r['diff'] ? (json_decode((string) $r['diff'], true) ?: []) : [];
            $diff = implode('; ', array_map(static fn($k, $v) => $k . ': ' . json_encode($v['from'] ?? null, JSON_UNESCAPED_UNICODE) . ' → ' . json_encode($v['to'] ?? null, JSON_UNESCAPED_UNICODE), array_keys($d), $d));
            $out .= implode(',', array_map([self::class, 'cell'], [(string) $r['id'], (string) $r['created_at'], (string) $r['actor'], (string) ($r['area'] ?? ''), (string) $r['action'],
                (string) $r['target'], (string) $r['detail'], $diff, (string) ($r['undone'] ?? 0), (string) ($r['chain'] ?? '')])) . "\r\n";
        }
        return $out;
    }

    /** Recent entries, newest first; optional area filter. */
    public static function recent(string $area = '', int $limit = 80): array
    {
        self::ensure();
        $limit = max(1, min(300, $limit));
        $sql = 'SELECT id, actor, action, target, detail, area, ' . Database::quoteIdent('undo') . ', undone, created_at FROM lms_audit';
        $args = [];
        if ($area !== '' && $area !== 'all') { $sql .= ' WHERE area = ?'; $args[] = $area; }
        $sql .= ' ORDER BY id DESC LIMIT ' . $limit;
        $st = Database::pdo()->prepare($sql); $st->execute($args);
        return array_map(function ($r) {
            $undo = $r['undo'] ? json_decode((string) $r['undo'], true) : null;
            return [
                'id' => (int) $r['id'], 'actor' => (string) $r['actor'], 'action' => (string) $r['action'],
                'target' => (string) $r['target'], 'detail' => (string) $r['detail'], 'area' => (string) ($r['area'] ?? 'admin'),
                'created_at' => (string) $r['created_at'], 'undone' => (int) ($r['undone'] ?? 0),
                'can_undo' => (bool) ($undo && empty($r['undone'])), 'undo_label' => is_array($undo) ? (string) ($undo['label'] ?? 'Undo') : '',
            ];
        }, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Distinct areas present in the trail (for the filter chips). */
    public static function areas(): array
    {
        self::ensure();
        try { return array_values(array_filter(array_map(fn($r) => (string) $r['area'], Database::pdo()->query('SELECT DISTINCT area FROM lms_audit')->fetchAll(PDO::FETCH_ASSOC) ?: []))); }
        catch (Throwable $e) { return []; }
    }

    /**
     * Reverse a previously-logged action. Returns ['ok'=>bool,'error'?].
     *
     * Same actor resolution as log(). Undoing somebody else's action is
     * the single row most worth attributing — "who put that back" — and
     * it was the one defaulting hardest to "admin".
     */
    public static function undo(int $id, ?string $actor = null): array
    {
        $actor = self::actor($actor);
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM lms_audit WHERE id = ?'); $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['ok' => false, 'error' => 'Entry not found.'];
        if (!empty($row['undone'])) return ['ok' => false, 'error' => 'Already undone.'];
        $undo = $row['undo'] ? json_decode((string) $row['undo'], true) : null;
        if (!is_array($undo)) return ['ok' => false, 'error' => 'This action can’t be undone.'];
        $class = (string) ($undo['class'] ?? '');
        if (!in_array($class, self::UNDOABLE, true) || !class_exists($class) || !method_exists($class, 'applyUndo')) {
            return ['ok' => false, 'error' => 'This action can’t be undone.'];
        }
        $ok = false;
        try { $ok = (bool) $class::applyUndo((string) ($undo['op'] ?? ''), (array) ($undo['args'] ?? [])); }
        catch (Throwable $e) { error_log('[adminaudit] undo: ' . $e->getMessage()); return ['ok' => false, 'error' => 'Undo failed.']; }
        if (!$ok) return ['ok' => false, 'error' => 'Undo failed.'];
        Database::pdo()->prepare('UPDATE lms_audit SET undone = 1 WHERE id = ?')->execute([$id]);
        self::log((string) ($row['area'] ?? 'admin'), 'undo', (string) $row['action'], 'Reverted: ' . (string) $row['detail'], null, $actor);
        return ['ok' => true];
    }
}
