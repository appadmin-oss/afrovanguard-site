<?php
/**
 * tests/backupcopy.test.php — the SQLite backup copy works where VACUUM INTO does not (hosts with
 * SQLite older than 3.27 answer "near INTO: syntax error"): the copy is a whole, readable database.
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$dir = sys_get_temp_dir() . '/avbk-' . bin2hex(random_bytes(3));
@mkdir($dir);
$path = $dir . '/src.sqlite';
$pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
for ($i = 1; $i <= 50; $i++) $pdo->prepare('INSERT INTO t (v) VALUES (?)')->execute(['row ' . $i]);

$read = static function (string $bytes) use ($dir): array {
    $f = $dir . '/copy-' . bin2hex(random_bytes(3)) . '.sqlite';
    file_put_contents($f, $bytes);
    $c = new PDO('sqlite:' . $f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    return [(int) $c->query('SELECT COUNT(*) FROM t')->fetchColumn(), (string) $c->query('PRAGMA integrity_check')->fetchColumn()];
};

[$n, $ok] = $read(Backups::sqliteCopy($pdo));
ck('backup: the usual copy holds every row', $n === 50 && $ok === 'ok');
[$n, $ok] = $read(Backups::sqliteCopy($pdo, false));
ck('backup: without VACUUM INTO (old SQLite) the copy still holds every row', $n === 50 && $ok === 'ok');
$pdo->exec("INSERT INTO t (v) VALUES ('late')");
[$n] = $read(Backups::sqliteCopy($pdo, false));
ck('backup: a write before the copy is in it', $n === 51);
ck('backup: the source is left unlocked for writers', (bool) $pdo->exec("INSERT INTO t (v) VALUES ('after')"));
array_map('unlink', glob($dir . '/*')); @rmdir($dir);

/* The daily check of Meta's template decisions runs once a day from the cron. */
Database::metaSet('engage_meta_checked', '');
$a = EngageTemplates::dailyMetaCheck();
$b = EngageTemplates::dailyMetaCheck();
ck('templates: checked once a day, not on every run', $a['checked'] === true && $b['checked'] === false);
ck('templates: the result says what Meta decided, or why it could not ask', isset($a['error'], $a['love']));
