<?php
/**
 * lib/SettingsHistory.php — every saved version of a settings document, with
 * what changed and who changed it, and a way back to any of them.
 *
 * Audit 2026-12-05, finding 14 (P7): the NGV page — which also sets every fee
 * a vanguard is charged — and the NGV fine catalogue kept at most one step of
 * history. A bad save followed by a second save lost the good version for
 * good, and nobody could say who moved a fee, from what, or when.
 *
 *   · record(): after each save, reset or restore, keep the whole document as
 *     it now stands, plus the list of fields that changed (old → new). An
 *     unchanged save keeps nothing. KEEP versions per area; older ones go.
 *   · list() / get(): the versions, newest first, and one with its changes.
 *   · compare(): what would change if a version were brought back.
 *   · Restoring is done by the owner of the document (Ngv::restoreRevision,
 *     NgvFines::restoreRevision) through its own save path, so its own rules
 *     still apply (a big fine raise still waits for a second Super Admin), and
 *     the restore is itself a new version: nothing is ever rewritten.
 */
declare(strict_types=1);

final class SettingsHistory
{
    public const AREAS = ['ngv_page' => 'NextGen Vanguard page and fees', 'ngv_fines' => 'NGV usual fine amounts'];
    public const KEEP = 200;

    public static function ensure(): void
    {
        static $done = false;
        if ($done) return;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS settings_revisions (
          id         INTEGER PRIMARY KEY AUTOINCREMENT,
          area       VARCHAR(32) NOT NULL DEFAULT '',
          action     VARCHAR(16) NOT NULL DEFAULT 'save',
          content    TEXT,
          diff       TEXT,
          changes    INTEGER NOT NULL DEFAULT 0,
          by_email   VARCHAR(191) NOT NULL DEFAULT '',
          note       VARCHAR(300) NOT NULL DEFAULT '',
          created_at VARCHAR(19) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_settings_rev ON settings_revisions (area, id)");
        $done = true;
    }

    /** Who is acting: the signed-in person, or 'system'. */
    public static function actor(): string
    {
        try { if (function_exists('av_admin_actor')) { $a = (string) av_admin_actor(); if ($a !== '') return $a; } } catch (Throwable $e) {}
        return 'system';
    }

    /** A nested document as dot paths → scalar text. Lists keep their index. */
    public static function flatten(array $doc, string $prefix = ''): array
    {
        $out = [];
        foreach ($doc as $k => $v) {
            $p = $prefix === '' ? (string) $k : $prefix . '.' . $k;
            if (is_array($v) && $v !== []) $out += self::flatten($v, $p);
            elseif (is_array($v)) $out[$p] = '[]';
            elseif (is_bool($v)) $out[$p] = $v ? 'true' : 'false';
            elseif ($v === null) $out[$p] = '';
            else $out[$p] = (string) $v;
        }
        return $out;
    }

    /** What changed between two documents: [{path, from, to}], in path order. */
    public static function diff(array $before, array $after): array
    {
        $a = self::flatten($before); $b = self::flatten($after);
        $out = [];
        $keys = array_unique(array_merge(array_keys($a), array_keys($b)));
        sort($keys, SORT_NATURAL);
        foreach ($keys as $k) {
            $x = $a[$k] ?? null; $y = $b[$k] ?? null;
            if ($x === $y) continue;
            $out[] = ['path' => $k, 'from' => $x, 'to' => $y];
        }
        return $out;
    }

    /** Keep a version. Returns its id, or 0 when nothing changed. */
    public static function record(string $area, array $before, array $after, string $action = 'save', string $by = '', string $note = ''): int
    {
        if (!isset(self::AREAS[$area])) return 0;
        $d = self::diff($before, $after);
        if (!$d && $action === 'save') return 0;
        try {
            self::ensure();
            $pdo = Database::pdo();
            /* The first version of an area also keeps the starting point, so the earliest state can be brought back. */
            $st = $pdo->prepare('SELECT COUNT(*) FROM settings_revisions WHERE area = ?');
            $st->execute([$area]);
            $now = gmdate('Y-m-d H:i:s');
            $ins = $pdo->prepare('INSERT INTO settings_revisions (area, action, content, diff, changes, by_email, note, created_at) VALUES (?,?,?,?,?,?,?,?)');
            if ((int) $st->fetchColumn() === 0 && $before !== []) {
                $ins->execute([$area, 'baseline', self::enc($before), '[]', 0, 'system', 'As it stood before history was kept.', $now]);
            }
            $ins->execute([$area, mb_substr($action, 0, 16), self::enc($after), self::enc(array_slice($d, 0, 2000)), count($d), mb_substr($by !== '' ? $by : self::actor(), 0, 191), mb_substr($note, 0, 300), $now]);
            $id = (int) $pdo->lastInsertId();
            /* Keep the newest KEEP. */
            $cut = $pdo->prepare('SELECT id FROM settings_revisions WHERE area = ? ORDER BY id DESC LIMIT 1 OFFSET ' . (self::KEEP - 1));
            $cut->execute([$area]);
            if ($c = (int) $cut->fetchColumn()) $pdo->prepare('DELETE FROM settings_revisions WHERE area = ? AND id < ?')->execute([$area, $c]);
            return $id;
        } catch (Throwable $e) { error_log('[settings-history] record: ' . $e->getMessage()); return 0; }
    }

    private static function enc($v): string { return (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }

    /** Versions of an area, newest first, each with a short summary of what moved. */
    public static function list(string $area, int $limit = 50): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT id, action, diff, changes, by_email, note, created_at FROM settings_revisions WHERE area = ? ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)));
        $st->execute([$area]);
        return array_map(static function ($r) {
            $d = json_decode((string) $r['diff'], true) ?: [];
            return ['id' => (int) $r['id'], 'action' => (string) $r['action'], 'changes' => (int) $r['changes'], 'by' => (string) $r['by_email'], 'note' => (string) $r['note'], 'at' => (string) $r['created_at'],
                    'summary' => array_map(static fn($c) => $c['path'], array_slice($d, 0, 5))];
        }, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** One version: its document and its changes. */
    public static function get(int $id, string $area = ''): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM settings_revisions WHERE id = ?' . ($area !== '' ? ' AND area = ?' : ''));
        $st->execute($area !== '' ? [$id, $area] : [$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        return ['id' => (int) $r['id'], 'area' => (string) $r['area'], 'action' => (string) $r['action'], 'by' => (string) $r['by_email'], 'note' => (string) $r['note'], 'at' => (string) $r['created_at'],
                'content' => json_decode((string) $r['content'], true) ?: [], 'diff' => json_decode((string) $r['diff'], true) ?: []];
    }

    /** What bringing a version back would change, against the current document. */
    public static function compare(int $id, string $area, array $current): ?array
    {
        $r = self::get($id, $area);
        return $r ? self::diff($current, $r['content']) : null;
    }
}
