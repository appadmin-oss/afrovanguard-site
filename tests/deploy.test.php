<?php
/**
 * Shipping safely (audit 2026-12-05, finding 19).
 *   · tools/deploy.sh: releases kept, shared/ linked in, migrations before the switch,
 *     an atomic switch, a failed health check switches straight back, rollback in one
 *     command, and only the newest AV_DEPLOY_KEEP kept;
 *   · lib/CronHeartbeat.php: health says late when the cron stops, and a long gap is
 *     reported to the Super Admins when it comes back;
 *   · CI runs composer audit; an uptime workflow checks health.php from outside.
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/CronHeartbeat.php';

/* ── The heartbeat ───────────────────────────────────────────────── */
Database::metaSet('cron_last_tick', '');
ck('cron: never ticked → "never"', CronHeartbeat::status()['state'] === 'never');
$t0 = 1_800_000_000;
$b = CronHeartbeat::beat($t0);
ck('cron: the first tick reports no gap', $b['alerted'] === false);
ck('cron: just ticked → ok, 0 minutes', CronHeartbeat::status($t0 + 30) === ['state' => 'ok', 'age_min' => 0]);
ck('cron: 20 minutes is still ok', CronHeartbeat::status($t0 + 1200)['state'] === 'ok');
ck('cron: past 20 minutes is late, with its age', CronHeartbeat::status($t0 + 1260) === ['state' => 'late', 'age_min' => 21]);
$b = CronHeartbeat::beat($t0 + 300);
ck('cron: a normal five-minute tick reports nothing', $b === ['gap_min' => 5, 'alerted' => false]);
$b = CronHeartbeat::beat($t0 + 300 + 3600);
ck('cron: exactly an hour is not yet a gap', $b['alerted'] === false);
$auditBefore = (int) Database::pdo()->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'cron_gap'")->fetchColumn();
$b = CronHeartbeat::beat($t0 + 300 + 3600 + 3 * 3600);
ck('cron: back after three hours → reported, with the gap', $b['alerted'] === true && $b['gap_min'] === 180);
ck('cron: …and audited', (int) Database::pdo()->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'cron_gap'")->fetchColumn() === $auditBefore + 1);
ck('cron: the tick after is quiet again', CronHeartbeat::beat($t0 + 300 + 3600 + 3 * 3600 + 300)['alerted'] === false);
$hb = (string) file_get_contents(AV_ROOT . '/lib/CronHeartbeat.php');
ck('cron: the Super Admins are told, saying how long and what to check', str_contains($hb, 'AdminRoles::superadmins()') && str_contains($hb, 'Mailer::send(') && str_contains($hb, 'tools/cpanel-cron-setup.md'));
$cron = (string) file_get_contents(AV_ROOT . '/tasks/cron.php');
ck('cron: every tick beats, early (after migrations, before the jobs)', ($i = strpos($cron, 'CronHeartbeat::beat()')) !== false && $i > strpos($cron, 'Migrations::up()') && $i < strpos($cron, 'Webhooks::runQueue'));
$health = (string) file_get_contents(AV_ROOT . '/health.php');
ck('cron: health.php reports cron and its age', str_contains($health, "\$out['cron'] = \$c['state'];") && str_contains($health, "\$out['cron_age_min']"));
Database::metaSet('cron_last_tick', '');

/* health.php end to end, from the CLI (as the deploy script and an uptime check read it) */
$h = json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(AV_ROOT . '/health.php') . ' 2>/dev/null'), true) ?: [];
ck('health: ok, with schema and cron fields', ($h['ok'] ?? false) === true && isset($h['schema'], $h['cron']) && in_array($h['schema'], ['ok', 'pending', 'needs_attention'], true));

/* ── tools/deploy.sh, against a scratch root ─────────────────────── */
$sh = (string) file_get_contents(AV_ROOT . '/tools/deploy.sh');
ck('deploy: strict bash', str_starts_with($sh, '#!/usr/bin/env bash') && str_contains($sh, 'set -euo pipefail'));
ck('deploy: the switch is atomic (a new link renamed over the old)', str_contains($sh, 'ln -sfn "releases/$rel" "$ROOT/current.next"') && str_contains($sh, 'mv -Tf "$ROOT/current.next" "$ROOT/current"'));
ck('deploy: migrations run before the switch, and a failure switches nothing', strpos($sh, 'tools/migrate.php up') < strpos($sh, 'switch_to "$rel" deploy') && str_contains($sh, 'migrations failed — nothing switched'));
ck('deploy: an edited migration makes the health check fail', str_contains($sh, '"schema":"needs_attention"'));
ck('deploy: secrets and data live in shared/, never in a release', str_contains($sh, 'SHARED=(.env config.php .htaccess') && str_contains($sh, 'db/private') && str_contains($sh, 'uploads'));
ck('deploy: at least two kept, so there is always something to roll back to', str_contains($sh, '"$KEEP" -ge 2'));

$branch = trim((string) shell_exec('git -C ' . escapeshellarg(AV_ROOT) . ' rev-parse --abbrev-ref HEAD 2>/dev/null'));
$canGit = $branch !== '' && $branch !== 'HEAD' && trim((string) shell_exec('git -C ' . escapeshellarg(AV_ROOT) . ' ls-remote --heads ' . escapeshellarg('file://' . AV_ROOT) . ' ' . escapeshellarg($branch) . ' 2>/dev/null')) !== '';
if (!$canGit) {
    echo "  (deploy run skipped: no named branch to clone from here)\n";
} else {
    $tmp = sys_get_temp_dir() . '/av-deploy-' . bin2hex(random_bytes(4));
    mkdir("$tmp/root/shared", 0777, true);
    file_put_contents("$tmp/root/shared/donations.json", '{"kept":true}');
    $env = array_merge(getenv(), ['AV_DB_DRIVER' => 'sqlite', 'AV_DB_PATH' => "$tmp/main.db", 'AV_DB_DSN' => "sqlite:$tmp/main.db",
        'AV_NGV_DB_DRIVER' => 'sqlite', 'AV_NGV_DB_PATH' => "$tmp/ngv.db", 'AV_NGV_DB_DSN' => "sqlite:$tmp/ngv.db", 'AV_MAIL_DISABLED' => '1',
        'AV_DEPLOY_ROOT' => "$tmp/root", 'AV_DEPLOY_REPO' => 'file://' . AV_ROOT, 'AV_DEPLOY_KEEP' => '2', 'AV_DEPLOY_PHP' => PHP_BINARY]);
    unset($env['AV_HEALTH_URL']);
    $run = static function (array $args, array $extra = []) use ($env): array {
        $p = proc_open(array_merge(['bash', AV_ROOT . '/tools/deploy.sh'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, AV_ROOT, array_merge($env, $extra));
        $o = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        return [proc_close($p), $o];
    };
    $live = static fn() => is_link("$tmp/root/current") ? basename((string) readlink("$tmp/root/current")) : '';
    $rels = static fn() => array_values(array_filter(scandir("$tmp/root/releases") ?: [], static fn($d) => $d[0] !== '.'));

    [$c, $o] = $run(['rollback']);
    ck('deploy: rollback with nothing live says so', $c !== 0 && str_contains($o, 'nothing is live yet'));
    [$c, $o] = $run(['deploy', $branch]);
    $r1 = $live();
    ck('deploy: a first deploy goes live and is healthy', $c === 0 && $r1 !== '' && str_contains($o, 'Healthy.'));
    ck('deploy: it ran the migrations', str_contains($o, 'applied 0001_baseline'));
    ck('deploy: the release has no .git, and shared/ is linked in', !is_dir("$tmp/root/releases/$r1/.git") && is_link("$tmp/root/releases/$r1/donations.json")
        && file_get_contents("$tmp/root/current/donations.json") === '{"kept":true}');
    ck('deploy: a shared path that does not exist is not linked (no dangling links)', !is_link("$tmp/root/releases/$r1/Images") && !is_link("$tmp/root/releases/$r1/.env"));
    ck('deploy: a tracked folder with nothing in shared/ stays as shipped', is_file("$tmp/root/releases/$r1/uploads/.htaccess") && !is_link("$tmp/root/releases/$r1/uploads"));
    [$c, $o] = $run(['rollback']);
    ck('deploy: rollback with no older release refuses', $c !== 0 && str_contains($o, 'no release older'));
    [$c, $o] = $run(['deploy', $branch]);
    $r2 = $live();
    ck('deploy: a second deploy is a new release, the first kept', $c === 0 && $r2 !== $r1 && in_array($r1, $rels(), true) && str_contains($o, 'Nothing pending'));
    [$c, $o] = $run(['rollback']);
    ck('deploy: rollback switches back to the one before, in one command', $c === 0 && $live() === $r1 && str_contains($o, "$r2 → $r1"));
    [$c, $o] = $run(['rollback', $r2]);
    ck('deploy: rollback to a named release (forward again)', $c === 0 && $live() === $r2);
    [$c, $o] = $run(['list']);
    ck('deploy: list marks the live one', $c === 0 && str_contains($o, "* $r2 (live)") && str_contains($o, "  $r1"));
    [$c, $o] = $run(['deploy', $branch]);
    $r3 = $live();
    ck('deploy: only the newest two are kept', $c === 0 && $rels() === [$r2, $r3] && str_contains($o, "pruned $r1"));
    [$c, $o] = $run(['deploy', $branch], ['AV_HEALTH_URL' => 'http://127.0.0.1:9/health.php']);
    ck('deploy: a failed health check after the switch switches straight back', $c !== 0 && $live() === $r3 && str_contains($o, "switched back to $r3"));
    /* A site that answers, but unhealthy, is as bad as one that does not answer. */
    @mkdir("$tmp/sick");
    file_put_contents("$tmp/sick/health.php", '<?php echo json_encode(["ok" => false, "error" => "db_unreachable"]);');
    $port = 20000 + random_int(0, 9999);
    $srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$tmp/sick"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $sp);
    for ($i = 0; $i < 40 && !@fsockopen('127.0.0.1', $port); $i++) usleep(50000);
    [$c, $o] = $run(['deploy', $branch], ['AV_HEALTH_URL' => "http://127.0.0.1:$port/health.php"]);
    ck('deploy: a health reply without "ok":true also switches back', $c !== 0 && $live() === $r3 && str_contains($o, "switched back to $r3"));
    file_put_contents("$tmp/sick/health.php", '<?php echo json_encode(["ok" => true, "schema" => "needs_attention"]);');
    [$c, $o] = $run(['deploy', $branch], ['AV_HEALTH_URL' => "http://127.0.0.1:$port/health.php"]);
    ck('deploy: a schema that needs a person switches back too', $c !== 0 && $live() === $r3);
    proc_terminate($srv); proc_close($srv);
    [$c, $o] = $run(['deploy', 'no-such-branch-' . bin2hex(random_bytes(3))]);
    ck('deploy: a ref that is not there switches nothing', $c !== 0 && $live() === $r3 && str_contains($o, 'could not check out'));
    ck('deploy: nothing half-built is left behind', !glob("$tmp/root/releases/.building-*"));
    ck('deploy: every switch is logged', substr_count((string) @file_get_contents("$tmp/root/releases.log"), "\n") >= 6);
    [$c, $o] = $run(['deploy'], ['AV_DEPLOY_KEEP' => '1']);
    ck('deploy: keeping fewer than two is refused', $c !== 0 && str_contains($o, 'at least 2'));
    /* Removed in PHP, not with a shell command: a host's malware scanner
       flags that shape in any PHP file (the zip was refused for it). */
    $rmTree = static function (string $dir) use (&$rmTree): void {
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') continue;
            $p = "$dir/$f";
            if (is_dir($p) && !is_link($p)) $rmTree($p); else @unlink($p);
        }
        @rmdir($dir);
    };
    $rmTree($tmp);
}

/* ── CI and the outside check ────────────────────────────────────── */
$ci = (string) file_get_contents(AV_ROOT . '/.github/workflows/ci.yml');
ck('ci: composer audit runs on the locked dependencies', str_contains($ci, 'composer audit --locked'));
$up = (string) @file_get_contents(AV_ROOT . '/.github/workflows/uptime.yml');
ck('uptime: a scheduled check of health.php from outside', str_contains($up, 'schedule:') && str_contains($up, 'cron:') && str_contains($up, 'health.php'));
ck('uptime: it fails on db down, a stopped cron or a schema needing a person', str_contains($up, '"ok":true') && str_contains($up, '"cron":"late"') && str_contains($up, '"schema":"needs_attention"'));
ck('uptime: with no site address set it skips, rather than failing every run', str_contains($up, 'AV_SITE_URL') && str_contains($up, 'skipped'));

/* The flat PHPMailer bundle (lib/vendor/phpmailer, used when vendor/ is missing) is the
   same version as the Composer one, so the audit's verdict covers both. */
$verOf = static fn(string $f) => preg_match("/const VERSION = '([^']+)'/", (string) @file_get_contents($f), $m) ? $m[1] : '';
$vb = $verOf(AV_ROOT . '/lib/vendor/phpmailer/PHPMailer.php');
$vc = $verOf(AV_ROOT . '/vendor/phpmailer/phpmailer/src/PHPMailer.php');
ck("deps: the PHPMailer bundle matches Composer's ($vb / $vc)", $vb !== '' && $vb === $vc);
ck('deps: PHPMailer is past the December 2026 advisories (7.4.0+)', version_compare($vc, '7.4.0', '>='));
