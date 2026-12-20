<?php
/**
 * The schema ladder (lib/Migrations.php, audit 2026-12-05 finding 17).
 *   · the files on disk are numbered from 0001 with no gap, and each returns ['up' => callable];
 *   · status() spots pending, edited (checksum), gaps, and versions run but gone from disk;
 *   · a fresh database built from the ladder alone, with every ensure() then run on top,
 *     gains no table or column — drift fails naming what the ladder lacks;
 *   · up() records each migration, is a no-op the second time, and refuses an edited ladder;
 *   · the cron tick runs it and health.php reports it.
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/Migrator.php';
require_once AV_ROOT . '/lib/Migrations.php';

/* ── The real ladder ─────────────────────────────────────────────── */
$files = Migrations::files();
ck('mig: the ladder has a baseline', ($files[0]['version'] ?? 0) === 1 && ($files[0]['name'] ?? '') === 'baseline');
$want = 1; $contig = true;
foreach ($files as $f) { if ($f['version'] !== $want) $contig = false; $want++; }
ck('mig: numbers run from 0001 with no gap or repeat', $contig);
$allUp = true;
foreach ($files as $f) { $m = require $f['path']; if (!is_array($m) || !is_callable($m['up'] ?? null)) $allUp = false; }
ck('mig: every migration returns [up => callable]', $allUp);
$stray = array_filter(glob(Migrations::dir() . '/*') ?: [], static fn($p) => !preg_match('/^\d{4}_[a-z0-9_]+(\.php|\.[a-z]+\.sql)$/', basename($p)));
ck('mig: nothing in db/migrations is misnamed (NNNN_name.php or NNNN_name.<db>.sql)', !$stray);
foreach (glob(Migrations::dir() . '/*.sql') ?: [] as $sqlf) {
    ck('mig: ' . basename($sqlf) . ' belongs to a migration', is_file(Migrations::dir() . '/' . preg_replace('/\.[a-z]+\.sql$/', '.php', basename($sqlf))));
}
$base = (string) file_get_contents(Migrations::dir() . '/0001_baseline.main.sql');
ck('mig: the baseline makes lms_users', str_contains($base, 'CREATE TABLE IF NOT EXISTS lms_users'));
ck('mig: the baseline holds no comment inside DDL (a ; in one would split a statement)', !preg_match('/^(?!--).*--/m', $base));

/* ── status() on a scratch ladder ────────────────────────────────── */
$dir = sys_get_temp_dir() . '/av-mig-' . bin2hex(random_bytes(4));
mkdir($dir);
$mk = static function (string $name, string $body) use ($dir): void { file_put_contents("$dir/$name", "<?php\nreturn ['up' => static function (PDO \$main, PDO \$ngv, string \$driver): void {\n$body\n}];\n"); };
$mk('0001_first.php', "\$main->exec('CREATE TABLE IF NOT EXISTS zz_mig_a (id INTEGER PRIMARY KEY)');");
$mk('0002_second.php', "\$main->exec('CREATE TABLE IF NOT EXISTS zz_mig_b (id INTEGER PRIMARY KEY)');");
Migrations::$dirOverride = $dir;
$mem = new PDO('sqlite::memory:'); $mem->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$s = Migrations::status($mem);
ck('mig: a fresh database has both pending', count($s['pending']) === 2 && $s['head'] === 2 && !$s['ok']);
foreach (Migrations::files() as $f) $mem->prepare('INSERT INTO schema_migrations (version, name, checksum, applied_at, ms) VALUES (?,?,?,?,0)')->execute([$f['version'], $f['name'], $f['checksum'], '2026-12-06 00:00:00']);
$s = Migrations::status($mem);
ck('mig: recorded → nothing pending, ok', !$s['pending'] && !$s['edited'] && $s['ok'] && $s['applied'] === 2);
$mk('0002_second.php', "\$main->exec('CREATE TABLE IF NOT EXISTS zz_mig_b (id INTEGER PRIMARY KEY, x TEXT)');");
$s = Migrations::status($mem);
ck('mig: editing a migration that ran is caught by its checksum', count($s['edited']) === 1 && $s['edited'][0]['version'] === 2 && !$s['ok']);
file_put_contents("$dir/0002_second.side.sql", 'CREATE TABLE IF NOT EXISTS zz_x (id INTEGER)');
$c1 = Migrations::checksum("$dir/0002_second.php");
file_put_contents("$dir/0002_second.side.sql", 'CREATE TABLE IF NOT EXISTS zz_y (id INTEGER)');
ck('mig: the checksum covers the .sql beside a migration', $c1 !== Migrations::checksum("$dir/0002_second.php"));
$mk('0004_fourth.php', '');
$s = Migrations::status($mem);
ck('mig: a gap in the numbers is a problem', (bool) array_filter($s['problems'], static fn($p) => str_contains($p, 'expected 0003')));
unlink("$dir/0004_fourth.php"); unlink("$dir/0002_second.php"); unlink("$dir/0002_second.side.sql");
$s = Migrations::status($mem);
ck('mig: a version that ran but is gone from disk is noted', $s['missing'] === [2]);
array_map('unlink', glob("$dir/*") ?: []);

/* up() itself, against the test database, with a scratch ladder */
$sfx = bin2hex(random_bytes(3));
$mk('0001_first.php', "\$main->exec('CREATE TABLE IF NOT EXISTS zz_migup_$sfx (id INTEGER PRIMARY KEY)');");
Migrations::ensureTable();
Database::pdo()->exec('DELETE FROM schema_migrations');
$r = Migrations::up();
ck('mig: up() runs the pending migration and records it', $r['ok'] && $r['ran'] === ['0001_first'] && Database::tableExists("zz_migup_$sfx")
    && (int) Database::pdo()->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 1);
ck('mig: up() leaves the lock released', (string) Database::metaGet('migrations_lock') === '');
$mk('0001_first.php', "\$main->exec('CREATE TABLE IF NOT EXISTS zz_migup2_$sfx (id INTEGER PRIMARY KEY)');");
$r = Migrations::up();
ck('mig: up() refuses an edited ladder and runs nothing', !$r['ok'] && str_contains($r['error'], '0001_first') && !Database::tableExists("zz_migup2_$sfx"));
$mk('0001_first.php', "\$main->exec('CREATE TABLE IF NOT EXISTS zz_migup_$sfx (id INTEGER PRIMARY KEY)');");
$mk('0002_boom.php', "throw new RuntimeException('boom');");
$r = Migrations::up();
ck('mig: a failing migration stops the run, is not recorded, and says why', !$r['ok'] && str_contains($r['error'], '0002_boom failed: boom')
    && (int) Database::pdo()->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === 1 && (string) Database::metaGet('migrations_lock') === '');
Database::metaSet('migrations_lock', (string) time());
unlink("$dir/0002_boom.php"); $mk('0002_ok.php', '');
$r = Migrations::up();
ck('mig: a live lock means another run is going — nothing runs', !$r['ok'] && str_contains($r['error'], 'in progress'));
Database::metaSet('migrations_lock', (string) (time() - 700));
$r = Migrations::up();
ck('mig: a stale lock (10 min) is taken over', $r['ok'] && $r['ran'] === ['0002_ok']);
/* A migration renumbered after it ran (a merged branch): its row follows it, the ladder goes on. */
Database::pdo()->exec('DELETE FROM schema_migrations');
array_map('unlink', glob("$dir/*") ?: []);
$mk('0001_first.php', ''); $mk('0002_ours.php', "\$main->exec('CREATE TABLE IF NOT EXISTS zz_migours_$sfx (id INTEGER PRIMARY KEY)');"); $mk('0003_theirs.php', '');
$ins = Database::pdo()->prepare('INSERT INTO schema_migrations (version, name, checksum, applied_at, ms) VALUES (?,?,?,?,0)');
$ins->execute([1, 'first', Migrations::files()[0]['checksum'], '2026-12-18 00:00:00']);
$ins->execute([2, 'theirs', 'old-checksum', '2026-12-18 00:00:00']);
ck('mig: before, the renumbered one reads as edited', count(Migrations::status()['edited']) === 1);
$r = Migrations::up();
ck('mig: up() moves a renumbered migration and runs the one now at its old number', $r['ok'] && $r['ran'] === ['0002_ours'] && Database::tableExists("zz_migours_$sfx"));
$names = Database::pdo()->query('SELECT version, name FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_KEY_PAIR);
ck('mig: …and the ledger now matches the files', $names === [1 => 'first', 2 => 'ours', 3 => 'theirs'] && Migrations::status()['ok']);
ck('mig: reconcile() a second time moves nothing', Migrations::reconcile() === []);
/* Never onto a number that has already run: that row stays, and the ladder still says edited. */
Database::pdo()->exec('DELETE FROM schema_migrations');
$ins->execute([1, 'first', Migrations::files()[0]['checksum'], '2026-12-18 00:00:00']);
$ins->execute([2, 'theirs', 'old-checksum', '2026-12-18 00:00:00']);
$ins->execute([3, 'theirs', Migrations::files()[2]['checksum'], '2026-12-18 00:00:00']);
ck('mig: reconcile() does not move a row onto a number already run', Migrations::reconcile() === []
    && Database::pdo()->query('SELECT name FROM schema_migrations WHERE version = 2')->fetchColumn() === 'theirs');
Database::pdo()->exec('DELETE FROM schema_migrations WHERE version = 3');
Migrations::up();
/* Same name, changed content: still refused, never moved. */
$mk('0002_ours.php', '/* changed */');
$r = Migrations::up();
ck('mig: an edited migration (same name) is still refused', !$r['ok'] && str_contains($r['error'], '0002_ours'));
Database::pdo()->exec('DELETE FROM schema_migrations');
array_map('unlink', glob("$dir/*") ?: []); rmdir($dir);
Migrations::$dirOverride = null;

/* ── addMissingColumns: a table that already exists gets the ladder's columns ── */
$m2 = new PDO('sqlite::memory:'); $m2->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$m2->exec('CREATE TABLE zz_t (id INTEGER PRIMARY KEY)');
$added = Migrations::addMissingColumns($m2, "CREATE TABLE IF NOT EXISTS zz_t (id INTEGER PRIMARY KEY, note VARCHAR(20) NOT NULL DEFAULT '', n INTEGER NOT NULL DEFAULT 3, at TEXT NOT NULL DEFAULT (datetime('now')))");
ck('mig: missing columns are added to an existing table', $added === ['zz_t.note', 'zz_t.n', 'zz_t.at']);
$m2->exec('INSERT INTO zz_t (id) VALUES (1)');
ck('mig: with their defaults', $m2->query('SELECT note || "/" || n FROM zz_t')->fetchColumn() === '/3');
ck('mig: a second pass adds nothing', Migrations::addMissingColumns($m2, "CREATE TABLE IF NOT EXISTS zz_t (id INTEGER PRIMARY KEY, note VARCHAR(20) NOT NULL DEFAULT '')") === []);
ck('mig: a table the database lacks is left to CREATE', Migrations::addMissingColumns($m2, 'CREATE TABLE IF NOT EXISTS zz_none (id INTEGER)') === []);

/* ── ddl(): the dump the baseline came from ──────────────────────── */
$m3 = new PDO('sqlite::memory:'); $m3->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$m3->exec("CREATE TABLE zz_d (id INTEGER PRIMARY KEY, kind TEXT, a INTEGER -- a | b; c\n)");
$m3->exec('CREATE INDEX zz_d_k ON zz_d(kind)');
$m3->exec('CREATE TABLE zz_skip (id INTEGER)');
$dump = Migrations::ddl($m3, ['zz_skip']);
ck('mig: ddl() writes IF NOT EXISTS for tables and indexes', str_contains($dump, 'CREATE TABLE IF NOT EXISTS zz_d') && str_contains($dump, 'CREATE INDEX IF NOT EXISTS zz_d_k'));
ck('mig: ddl() drops comments (one held a ;)', !str_contains($dump, '--') && substr_count($dump, ';') === 2);
ck('mig: ddl() leaves out what it is told to skip', !str_contains($dump, 'zz_skip'));
$m4 = new PDO('sqlite::memory:'); $m4->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
Database::execSchema($m4, $dump);
ck('mig: the dump rebuilds the same shape (columns sorted)', Migrations::shape($m4) === ['zz_d' => ['a', 'id', 'kind']]);
$idx = $m4->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'zz_d_k'")->fetchColumn();
$sqlFile = sys_get_temp_dir() . '/av-mig-' . bin2hex(random_bytes(4)) . '.sql';
file_put_contents($sqlFile, "-- header\n" . $dump);
$m5 = new PDO('sqlite::memory:'); $m5->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$m5->exec('CREATE TABLE zz_d (id INTEGER PRIMARY KEY)');
Migrations::runSql($m5, $sqlFile);
unlink($sqlFile);
ck('mig: runSql adds the columns an existing table lacks, then its indexes', Migrations::shape($m5) === ['zz_d' => ['a', 'id', 'kind']]
    && (int) $m5->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = 'zz_d_k'")->fetchColumn() === 1);

/* ── healthLabel ── */
$st0 = ['pending' => [], 'edited' => [], 'problems' => []];
ck('mig: health ok', Migrations::healthLabel($st0) === 'ok');
ck('mig: health pending', Migrations::healthLabel(['pending' => [1]] + $st0) === 'pending');
ck('mig: health needs_attention when edited', Migrations::healthLabel(['edited' => [1], 'pending' => [1]] + $st0) === 'needs_attention');
ck('mig: health needs_attention on a gap', Migrations::healthLabel(['problems' => ['x']] + $st0) === 'needs_attention');

/* ── extra() names drift ─────────────────────────────────────────── */
ck('mig: extra() names a new table and a new column', Migrations::extra(['a' => ['id']], ['a' => ['id', 'x'], 'b' => ['id']]) === ['a.x', 'b']);
ck('mig: extra() is empty when nothing was added', Migrations::extra(['a' => ['id', 'x']], ['a' => ['id', 'x']]) === []);

/* ── The drift check, in a fresh database (subprocess) ───────────── */
$tmp = sys_get_temp_dir() . '/av-migdrift-' . bin2hex(random_bytes(4));
mkdir($tmp);
$env = array_merge(getenv(), ['AV_DB_DRIVER' => 'sqlite', 'AV_DB_PATH' => "$tmp/main.db", 'AV_DB_DSN' => "sqlite:$tmp/main.db",
    'AV_NGV_DB_DRIVER' => 'sqlite', 'AV_NGV_DB_PATH' => "$tmp/ngv.db", 'AV_NGV_DB_DSN' => "sqlite:$tmp/ngv.db", 'AV_MAIL_DISABLED' => '1']);
$run = static function (array $args) use ($env): array {
    $p = proc_open(array_merge([PHP_BINARY, '-d', 'memory_limit=512M', AV_ROOT . '/tools/migrate.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, AV_ROOT, $env);
    $o = stream_get_contents($pipes[1]); $e = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), $o . $e];
};
[$c, $o] = $run(['status']);
ck('mig: a fresh database reports the baseline pending (exit 1)', $c === 1 && str_contains($o, 'pending  0001_baseline'));
[$c, $o] = $run(['up']);
ck('mig: up applies the ladder', $c === 0 && str_contains($o, 'applied 0001_baseline'));
ck('mig: up logs no schema error', !str_contains($o, 'execSchema'));
[$c, $o] = $run(['up']);
ck('mig: a second up has nothing to do', $c === 0 && str_contains($o, 'Nothing pending'));
[$c, $o] = $run(['status']);
ck('mig: status is ok after up (exit 0)', $c === 0 && str_contains($o, 'pending 0'));
$run(['shape', "--out=$tmp/a.json"]);
[$c] = $run(['shape', '--ensure-all', "--out=$tmp/b.json"]);
$a = json_decode((string) @file_get_contents("$tmp/a.json"), true) ?: [];
$b = json_decode((string) @file_get_contents("$tmp/b.json"), true) ?: [];
ck('mig: the shape runs', $c === 0 && count($a['main'] ?? []) > 200 && count($b['called'] ?? []) > 50);
$failed = array_filter((array) ($b['called'] ?? []), static fn($v) => str_contains((string) $v, '(failed'));
ck('mig: every ensure() ran cleanly' . ($failed ? ' — ' . implode('; ', array_slice($failed, 0, 5)) : ''), !$failed);
$dMain = Migrations::extra($a['main'] ?? [], $b['main'] ?? []);
$dNgv = Migrations::extra($a['ngv'] ?? [], $b['ngv'] ?? []);
ck('mig: no drift — every ensure() table and column is in the ladder (main)' . ($dMain ? ': ' . implode(', ', array_slice($dMain, 0, 12)) . ' — add a migration (php tools/migrate.php new …)' : ''), $dMain === []);
ck('mig: no drift (NGV)' . ($dNgv ? ': ' . implode(', ', array_slice($dNgv, 0, 12)) : ''), $dNgv === []);
ck('mig: the NGV database is built too', count($a['ngv'] ?? []) > 10);
array_map('unlink', glob("$tmp/*") ?: []); @rmdir($tmp);

/* ── Wired in ────────────────────────────────────────────────────── */
$cron = (string) file_get_contents(AV_ROOT . '/tasks/cron.php');
ck('mig: the cron tick runs up() before the other jobs', ($i = strpos($cron, 'Migrations::up()')) !== false && $i < strpos($cron, 'Webhooks::runQueue'));
$health = (string) file_get_contents(AV_ROOT . '/health.php');
ck('mig: health.php reports the schema', str_contains($health, 'Migrations::status') && str_contains($health, 'Migrations::healthLabel'));
ck('mig: migrate.php is CLI-only', str_contains((string) file_get_contents(AV_ROOT . '/tools/migrate.php'), "PHP_SAPI !== 'cli'"));

/* ── P93: the ladder runs on MySQL hosts with no cron ─────────────────── */
/* On a scratch ladder: the real one would seed the 2027 plan into the shared test database. */
$dir2 = sys_get_temp_dir() . '/av-mig-due-' . bin2hex(random_bytes(4));
mkdir($dir2);
file_put_contents("$dir2/0001_noop.php", "<?php\nreturn ['up' => static function (PDO \$main, PDO \$ngv, string \$driver): void {}];\n");
Migrations::$dirOverride = $dir2;
Database::pdo()->exec('DELETE FROM schema_migrations');
ck('mig: upIfDue() does nothing while the runner has turned it off', Migrations::upIfDue(600) === null);
putenv('AV_MIGRATE_ON_READ');
Database::metaSet('migrations_checked', '');
$r1 = Migrations::upIfDue(600);
ck('mig: upIfDue() runs the ladder the first time', is_array($r1) && $r1['ok']);
ck('mig: …and not again within ten minutes', Migrations::upIfDue(600) === null);
Database::metaSet('migrations_checked', (string) (time() - 601));
ck('mig: …but does once the ten minutes are up', is_array(Migrations::upIfDue(600)));
Database::pdo()->exec('DELETE FROM schema_migrations');
Migrations::$dirOverride = null;
array_map('unlink', glob("$dir2/*") ?: []); rmdir($dir2);
putenv('AV_MIGRATE_ON_READ=0');
$apiSrc = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('mig: a staff read runs due migrations, a write never waits on them', str_contains($apiSrc, "if (!\$writing) { require_once AV_ROOT . '/lib/Migrations.php'; Migrations::upIfDue(); }")
    && strpos($apiSrc, 'Migrations::upIfDue();') > strpos($apiSrc, "json_out(['ok' => false, 'error' => 'Unauthorized.'], 401)"));
/* MySQL commits an open transaction on any CREATE, so logging inside one broke 0040_past_work there. */
$aa = (string) file_get_contents(AV_ROOT . '/lib/AdminAudit.php');
ck('mig: the audit log creates its table only when it is missing', str_contains($aa, "if (!Database::tableExists('lms_audit')) \$db->exec(\"CREATE TABLE IF NOT EXISTS lms_audit ("));
$pw = (string) file_get_contents(AV_ROOT . '/lib/PastWork.php');
ck('mig: the past-work seed commits only a transaction still open', substr_count($pw, 'if ($pdo->inTransaction()) $pdo->commit();') === 2 && substr_count($pw, 'if ($pdo->inTransaction()) $pdo->rollBack();') === 2);
