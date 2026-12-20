<?php
/**
 * lib/Migrations.php — the versioned schema ladder (audit 2026-12-05, finding 17).
 *
 * Every change to the database's shape is a numbered file in db/migrations/:
 *
 *   db/migrations/0001_baseline.php
 *   db/migrations/0002_<what-it-does>.php
 *
 * Each returns ['up' => function (PDO $main, PDO $ngv, string $driver): void].
 * Write the DDL as the rest of the code does (SQLite dialect) and run it
 * through Database::execSchema(), which translates it for MySQL and Postgres,
 * so the ladder keeps today's three drivers.
 *
 * Rules (tests/migrations.test.php holds them):
 *   · Numbers run from 0001 with no gap or repeat; the name says what it does.
 *   · A migration that has run is never edited: its checksum is recorded, and
 *     an edited one stops the ladder (status() names it). Fix forward with a
 *     new number.
 *   · Runtime code may still call its ensure() — that is the safety net for
 *     older deployments — but anything an ensure() creates must also be in the
 *     ladder. The drift test builds a fresh database from the ladder, then runs
 *     every ensure(), and fails naming any table or column the ladder lacks.
 *
 * Applied: at deploy (php tools/migrate.php up), and by the cron tick, which
 * runs whatever is pending. health.php reports pending or edited migrations.
 */
declare(strict_types=1);

final class Migrations
{
    public const DIR_REL = '/db/migrations';
    /** ensure-style methods that do work other than schema, and are never called by ensureAll(). */
    private const NOT_SCHEMA = ['ensureFresh', 'ensureFor', 'ensureParticipant', 'ensureRef', 'ensureIndex', 'ensureMetaOn'];

    /** Tests point this at a scratch ladder; nothing else sets it. */
    public static ?string $dirOverride = null;

    public static function dir(): string { return self::$dirOverride ?? AV_ROOT . self::DIR_REL; }

    /** The ladder on disk, in order: [version, name, path, checksum]. */
    public static function files(): array
    {
        $out = [];
        foreach (glob(self::dir() . '/*.php') ?: [] as $p) {
            if (!preg_match('/^(\d{4})_([a-z0-9_]+)\.php$/', basename($p), $m)) continue;
            $out[] = ['version' => (int) $m[1], 'name' => $m[2], 'path' => $p, 'checksum' => self::checksum($p)];
        }
        usort($out, static fn($a, $b) => $a['version'] <=> $b['version']);
        return $out;
    }

    /** A migration's checksum covers its .php and any .sql beside it with the same number. */
    public static function checksum(string $path): string
    {
        $h = hash_init('sha256');
        hash_update($h, (string) file_get_contents($path));
        $base = substr(basename($path), 0, 4);
        foreach (glob(dirname($path) . '/' . $base . '_*.sql') ?: [] as $sql) { hash_update($h, basename($sql)); hash_update($h, (string) file_get_contents($sql)); }
        return hash_final($h);
    }

    public static function ensureTable(?PDO $pdo = null): void
    {
        Database::execSchema($pdo ?? Database::pdo(), "CREATE TABLE IF NOT EXISTS schema_migrations (
          version    INTEGER PRIMARY KEY,
          name       VARCHAR(120) NOT NULL DEFAULT '',
          checksum   VARCHAR(64) NOT NULL DEFAULT '',
          applied_at VARCHAR(19) NOT NULL DEFAULT '',
          ms         INTEGER NOT NULL DEFAULT 0
        )");
    }

    /** What has run: version → row. */
    public static function applied(?PDO $pdo = null): array
    {
        $pdo = $pdo ?? Database::pdo();
        self::ensureTable($pdo);
        $out = [];
        foreach ($pdo->query('SELECT version, name, checksum, applied_at, ms FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(int) $r['version']] = $r;
        return $out;
    }

    /** The ladder against the database: what is pending, what was edited after it ran, and any number problems. */
    public static function status(?PDO $pdo = null): array
    {
        $files = self::files();
        $done = self::applied($pdo);
        $pending = []; $edited = []; $problems = [];
        $want = 1;
        foreach ($files as $f) {
            if ($f['version'] !== $want) $problems[] = sprintf('expected %04d, found %04d_%s', $want, $f['version'], $f['name']);
            $want = $f['version'] + 1;
            if (!isset($done[$f['version']])) $pending[] = $f;
            elseif (!hash_equals((string) $done[$f['version']]['checksum'], $f['checksum'])) $edited[] = $f;
        }
        $onDisk = array_column($files, 'version');
        $missing = array_values(array_diff(array_keys($done), $onDisk));
        return ['head' => $files ? end($files)['version'] : 0, 'applied' => count($done), 'pending' => $pending, 'edited' => $edited,
                'missing' => $missing, 'problems' => $problems, 'ok' => !$pending && !$edited && !$problems];
    }

    /** One word for health.php: ok, pending (the cron tick will run it), or needs_attention (a person must). */
    public static function healthLabel(array $status): string
    {
        return $status['edited'] || $status['problems'] ? 'needs_attention' : ($status['pending'] ? 'pending' : 'ok');
    }

    /**
     * Run what is pending, in order. Stops at the first failure, or before
     * anything if a migration that has run was edited. One run at a time
     * (a lock in app_meta, released when done, stale after ten minutes).
     */
    /**
     * A migration that ran under one number and now sits under another (a branch merged after
     * it was deployed: 0039_expression_hero became 0046_expression_hero, ADR 0089 merge note).
     * Its ledger row moves to the new number, so the migration now at the old number is
     * pending, not "edited", and the ladder does not stop. Matched by name, only when the old
     * number now holds a different name and the new number has not run. ['from' => 'to', …].
     */
    public static function reconcile(?PDO $pdo = null): array
    {
        $pdo = $pdo ?? Database::pdo();
        $files = self::files();
        $done = self::applied($pdo);
        self::acceptReissued($pdo, $files, $done);
        $byName = []; $nameAt = [];
        foreach ($files as $f) { $byName[$f['name']] = $f; $nameAt[$f['version']] = $f['name']; }
        $moved = [];
        foreach ($done as $v => $row) {
            $name = (string) $row['name'];
            if (($nameAt[$v] ?? null) === $name || !isset($byName[$name])) continue;
            $f = $byName[$name];
            if ($f['version'] === $v || isset($done[$f['version']])) continue;
            $pdo->prepare('UPDATE schema_migrations SET version = ?, checksum = ? WHERE version = ? AND name = ?')->execute([$f['version'], $f['checksum'], $v, $name]);
            $done[$f['version']] = $row; unset($done[$v]);
            $moved[sprintf('%04d_%s', $v, $name)] = sprintf('%04d_%s', $f['version'], $name);
        }
        if ($moved && class_exists('AdminAudit')) {
            try { AdminAudit::log('system', 'migrations_renumbered', 'schema', 'Moved in the ledger: ' . implode(', ', array_map(static fn($a, $b) => "$a → $b", array_keys($moved), $moved)), null, 'system'); } catch (Throwable $e) {}
        }
        return $moved;
    }

    /**
     * Migrations reissued on purpose after they had run somewhere: number => [name, the old
     * checksum]. Only that exact old body is accepted; any other edit is still refused.
     *   0052_remove_zodiac deleted members' saved zodiac signs. The owner wanted them kept
     *   (2026-12-20), so it now deletes nothing (ADR 0062, amended again).
     */
    public const REISSUED = [
        52 => ['remove_zodiac', '1cf00a3c9d4d7279ba939068d9dace090377e6f525e2a692181546c6058b1d59'],
    ];

    /** A server that ran the old body of a reissued migration takes the new checksum, audited, instead of stopping. */
    private static function acceptReissued(PDO $pdo, array $files, array &$done): void
    {
        foreach ($files as $f) {
            [$name, $old] = self::REISSUED[$f['version']] ?? ['', ''];
            if ($name === '' || $f['name'] !== $name || !isset($done[$f['version']])) continue;
            $row = $done[$f['version']];
            if ((string) $row['name'] !== $name || !hash_equals($old, (string) $row['checksum']) || hash_equals($old, $f['checksum'])) continue;
            $pdo->prepare('UPDATE schema_migrations SET checksum = ? WHERE version = ? AND name = ?')->execute([$f['checksum'], $f['version'], $name]);
            $done[$f['version']]['checksum'] = $f['checksum'];
            if (class_exists('AdminAudit')) {
                try { AdminAudit::log('system', 'migration_reissued', 'schema', sprintf('%04d_%s takes its reissued body', $f['version'], $name), null, 'system'); } catch (Throwable $e) {}
            }
        }
    }

    /**
     * Run the ladder from a staff request, at most once every $every seconds (ADR 0090,
     * P93): a host whose deploy forgets `tools/migrate.php up` and whose cron is not set
     * still gets its migrations the first time someone opens the Studio. The run is the
     * same as up(): its lock keeps two requests from running it at once, and a failure is
     * logged and kept for /health.php, never shown to the visitor.
     */
    public static function upIfDue(int $every = 600): ?array
    {
        /* The test runner turns this off: its database is shared across test
           files, and a Studio read in one file must not seed the 2027 plan or
           the past work into another's fixtures. */
        if (getenv('AV_MIGRATE_ON_READ') === '0') return null;
        $last = (int) (Database::metaGet('migrations_checked') ?? 0);
        if ($last > 0 && time() - $last < $every) return null;
        Database::metaSet('migrations_checked', (string) time());
        try {
            $r = self::up();
            if (!$r['ok']) error_log('[migrations] ' . $r['error']);
            return $r;
        } catch (Throwable $e) {
            error_log('[migrations] ' . $e->getMessage());
            return ['ok' => false, 'ran' => [], 'error' => $e->getMessage()];
        }
    }

    public static function up(?callable $log = null): array
    {
        $log = $log ?? static function (string $s): void {};
        $main = Database::pdo();
        $ngv = class_exists('NgvDb') ? NgvDb::pdo() : $main;
        self::ensureTable($main);
        foreach (self::reconcile($main) as $from => $to) $log("renumbered $from -> $to");
        $st = self::status($main);
        if ($st['edited']) return ['ok' => false, 'ran' => [], 'error' => 'A migration that has already run was changed: ' . implode(', ', array_map(static fn($f) => sprintf('%04d_%s', $f['version'], $f['name']), $st['edited'])) . '. Put it back and fix forward with a new number.'];
        if ($st['problems']) return ['ok' => false, 'ran' => [], 'error' => 'The ladder has a gap or repeat: ' . implode('; ', $st['problems'])];
        if (!$st['pending']) return ['ok' => true, 'ran' => []];
        $lock = (string) (Database::metaGet('migrations_lock') ?? '');
        if ($lock !== '' && time() - (int) $lock < 600) return ['ok' => false, 'ran' => [], 'error' => 'Another migration run is in progress.'];
        Database::metaSet('migrations_lock', (string) time());
        $ran = [];
        try {
            $driver = (string) $main->getAttribute(PDO::ATTR_DRIVER_NAME);
            foreach ($st['pending'] as $f) {
                $m = require $f['path'];
                if (!is_array($m) || !is_callable($m['up'] ?? null)) return ['ok' => false, 'ran' => $ran, 'error' => sprintf('%04d_%s does not return [\'up\' => callable].', $f['version'], $f['name'])];
                $t = microtime(true);
                try { ($m['up'])($main, $ngv, $driver); }
                catch (Throwable $e) { return ['ok' => false, 'ran' => $ran, 'error' => sprintf('%04d_%s failed: %s', $f['version'], $f['name'], $e->getMessage())]; }
                $ms = (int) round((microtime(true) - $t) * 1000);
                $main->prepare('INSERT INTO schema_migrations (version, name, checksum, applied_at, ms) VALUES (?,?,?,?,?)')
                     ->execute([$f['version'], $f['name'], $f['checksum'], gmdate('Y-m-d H:i:s'), $ms]);
                $ran[] = sprintf('%04d_%s', $f['version'], $f['name']);
                $log(sprintf('applied %04d_%s (%d ms)', $f['version'], $f['name'], $ms));
            }
        } finally {
            Database::metaSet('migrations_lock', '');
        }
        if ($ran && class_exists('AdminAudit')) { try { AdminAudit::log('system', 'migrations_up', 'schema', 'Applied ' . implode(', ', $ran), null, 'system'); } catch (Throwable $e) {} }
        return ['ok' => true, 'ran' => $ran];
    }

    /** Run a .sql file beside a migration through execSchema (so it is translated per driver). */
    public static function runSql(PDO $pdo, string $file): void
    {
        $sql = (string) file_get_contents($file);
        if ($sql === '') throw new RuntimeException('Empty or missing ' . basename($file));
        /* Tables first, then the columns an existing table lacks, then indexes — an
           index can name a column that only the second step adds. */
        $stmts = array_filter(array_map('trim', explode(';', (string) preg_replace('/^\s*--[^\n]*$/m', '', $sql))));
        $tables = array_filter($stmts, static fn($st) => (bool) preg_match('/^CREATE\s+TABLE/i', $st));
        Database::execSchema($pdo, implode(";\n", $tables));
        self::addMissingColumns($pdo, implode(";\n", $tables));
        $rest = array_diff_key($stmts, $tables);
        if ($rest) Database::execSchema($pdo, implode(";\n", $rest));
    }

    /**
     * CREATE TABLE IF NOT EXISTS skips a table that is already there, so a table the
     * site's core schema made at connect would miss the columns added to it later.
     * Read the intended columns from the (SQLite) DDL and add any the table lacks.
     * @return list<string> table.column added
     */
    public static function addMissingColumns(PDO $pdo, string $sql): array
    {
        $mem = new PDO('sqlite::memory:');
        $mem->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $st) {
            if (!preg_match('/^CREATE\s+TABLE/i', $st)) continue;
            try { $mem->exec($st); } catch (Throwable $e) { /* not ours to judge here */ }
        }
        $drv = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $added = [];
        foreach ($mem->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $have = self::columnsOf($pdo, (string) $t, $drv);
            if (!$have) continue;
            foreach ($mem->query('PRAGMA table_info(' . $t . ')')->fetchAll(PDO::FETCH_ASSOC) as $c) {
                if (isset($have[strtolower((string) $c['name'])])) continue;
                $def = $c['dflt_value'];
                $decl = trim((string) $c['type']) ?: 'TEXT';
                /* A constant default carries NOT NULL with it; an expression default (datetime('now'))
                   can't be added by ALTER in SQLite, so that column comes in nullable. */
                if ($def !== null && !str_contains((string) $def, '(')) $decl .= ((int) $c['notnull'] ? ' NOT NULL' : '') . ' DEFAULT ' . $def;
                Database::execSchema($pdo, 'ALTER TABLE ' . $t . ' ADD COLUMN ' . $c['name'] . ' ' . $decl);
                $added[] = $t . '.' . $c['name'];
            }
        }
        return $added;
    }

    /** @return array<string,true> lower-cased column names; empty when the table is missing */
    public static function columnsOf(PDO $pdo, string $table, ?string $drv = null): array
    {
        $drv ??= (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $have = [];
        try {
            if ($drv === 'sqlite') {
                foreach ($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC) as $r) $have[strtolower((string) $r['name'])] = true;
                return $have;
            }
            $st = $pdo->prepare('SELECT column_name FROM information_schema.columns WHERE table_name = ?' . ($drv === 'mysql' ? ' AND table_schema = DATABASE()' : ''));
            $st->execute([$table]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) $have[strtolower((string) $c)] = true;
        } catch (Throwable $e) {}
        return $have;
    }

    /* ══ The drift check's tools ═════════════════════════════════════════ */

    /** Every class in lib/, loaded. */
    public static function loadAll(): array
    {
        foreach (glob(AV_ROOT . '/lib/*.php') ?: [] as $p) {
            $cls = basename($p, '.php');
            if (class_exists($cls, false) || !preg_match('/^[A-Z][A-Za-z0-9]+$/', $cls)) continue;
            $src = (string) file_get_contents($p);
            if (!preg_match('/^\s*(final\s+|abstract\s+)?class\s+' . preg_quote($cls, '/') . '\b/m', $src)) continue;
            try { require_once $p; } catch (Throwable $e) {}
        }
        return array_values(array_filter(get_declared_classes(), static fn($c) => is_file(AV_ROOT . '/lib/' . $c . '.php')));
    }

    /** Call every schema ensure*() the code has, as runtime would over time. Returns what was called. */
    public static function ensureAll(): array
    {
        $called = [];
        $classes = self::loadAll();
        sort($classes);
        foreach ($classes as $c) {
            /* The core's own schema steps run when Database::pdo() first connects; some are driver-specific. */
            if (in_array($c, ['Database', 'Migrations', 'Migrator'], true)) continue;
            foreach ((new ReflectionClass($c))->getMethods(ReflectionMethod::IS_STATIC) as $m) {
                if ($m->class !== $c || !preg_match('/^ensure[A-Z]?[A-Za-z]*$/', $m->name) || in_array($m->name, self::NOT_SCHEMA, true)) continue;
                if ($m->getNumberOfRequiredParameters() > 0) continue;
                if (getenv('AV_MIG_TRACE')) fwrite(STDERR, $c . '::' . $m->name . "\n");
                try { $m->setAccessible(true); $m->invoke(null); $called[] = $c . '::' . $m->name; }
                catch (Throwable $e) { $called[] = $c . '::' . $m->name . ' (failed: ' . $e->getMessage() . ')'; }
            }
        }
        return $called;
    }

    /** A database's shape: table → sorted column names (SQLite). */
    public static function shape(PDO $pdo): array
    {
        $out = [];
        foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $cols = array_map(static fn($r) => (string) $r['name'], $pdo->query('PRAGMA table_info(' . Migrator::q($pdo, (string) $t) . ')')->fetchAll(PDO::FETCH_ASSOC));
            sort($cols);
            $out[(string) $t] = $cols;
        }
        return $out;
    }

    /** What $after has that $before lacks: ["table", "table.column", …]. */
    public static function extra(array $before, array $after): array
    {
        $out = [];
        foreach ($after as $t => $cols) {
            if (!isset($before[$t])) { $out[] = $t; continue; }
            foreach (array_diff($cols, $before[$t]) as $c) $out[] = $t . '.' . $c;
        }
        return $out;
    }

    /** The SQLite DDL that rebuilds a database's tables and indexes, each made idempotent. */
    public static function ddl(PDO $pdo, array $skip = []): string
    {
        $out = [];
        foreach ($pdo->query("SELECT type, name, tbl_name, sql FROM sqlite_master WHERE sql IS NOT NULL AND name NOT LIKE 'sqlite_%' ORDER BY CASE type WHEN 'table' THEN 0 ELSE 1 END, tbl_name, name")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (in_array((string) $r['tbl_name'], $skip, true) || !in_array($r['type'], ['table', 'index'], true)) continue;
            $sql = trim((string) preg_replace('/[ \t]*--[^\n]*/', '', (string) $r['sql']));   // comments can hold ';'
            $sql = preg_replace('/^CREATE\s+TABLE\s+(?!IF NOT EXISTS)/i', 'CREATE TABLE IF NOT EXISTS ', $sql);
            $sql = preg_replace('/^CREATE\s+(UNIQUE\s+)?INDEX\s+(?!IF NOT EXISTS)/i', 'CREATE $1INDEX IF NOT EXISTS ', $sql);
            if (str_contains($sql, ';')) throw new RuntimeException("Can't dump {$r['name']}: its DDL holds ';', which execSchema would split");
            $out[] = $sql . ';';
        }
        return implode("\n\n", $out) . "\n";
    }
}
