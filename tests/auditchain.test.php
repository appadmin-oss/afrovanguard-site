<?php
/**
 * tests/auditchain.test.php — the activity trail is tamper-evident, records
 * old → new, can be searched and exported (audit L4).
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$acPrev = getenv('AV_PRIVATE_DIR');
$acDir = sys_get_temp_dir() . '/av-test-auditchain-' . getmypid() . '-' . bin2hex(random_bytes(3));
@mkdir($acDir, 0700, true);
putenv('AV_PRIVATE_DIR=' . $acDir);
$ac = Database::pdo();
AdminAudit::log('audit', 'probe', '', 'make sure the columns exist');
Notifications::ensure();

/* Start from a clean chain: earlier tests delete rows on purpose. */
$ac->exec("UPDATE lms_audit SET chain = ''");
@unlink(av_private_path(AdminAudit::HEAD_FILE));
$sealed = AdminAudit::seal(200000);
$total = (int) $ac->query('SELECT COUNT(*) FROM lms_audit')->fetchColumn();
ck('chain: sealing chains every row, in id order', $sealed === $total && (int) $ac->query("SELECT COUNT(*) FROM lms_audit WHERE chain = ''")->fetchColumn() === 0);
$v = AdminAudit::verify();
ck('chain: an untouched trail verifies', $v['ok'] && $v['checked'] === $total, json_encode($v));
$h = AdminAudit::head();
$maxId = (int) $ac->query('SELECT MAX(id) FROM lms_audit')->fetchColumn();
ck('chain: the signed head names the last row and its chain value', $h && (int) $h['id'] === $maxId
   && $h['chain'] === (string) $ac->query('SELECT chain FROM lms_audit WHERE id = ' . $maxId)->fetchColumn());

/* New rows are chained as they are written, from both writers. */
$acSfx = bin2hex(random_bytes(3));
AdminAudit::log('audit', 'chain_test_a', 'target-' . $acSfx, 'first');
(new LmsRepository())->audit('chain_test_b', 'target-' . $acSfx, 'second', 'tester@afrovanguard.org.ng');
$fresh = $ac->query("SELECT id, chain FROM lms_audit WHERE action IN ('chain_test_a','chain_test_b') AND target = 'target-$acSfx' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
ck('chain: rows from AdminAudit::log and LmsRepository::audit are chained at once', count($fresh) === 2 && $fresh[0]['chain'] !== '' && $fresh[1]['chain'] !== '');
ck('chain: still intact after new rows', AdminAudit::verify()['ok']);

/* Undo flips `undone` on purpose: that is not tampering. */
$ac->prepare('UPDATE lms_audit SET undone = 1 WHERE id = ?')->execute([(int) $fresh[0]['id']]);
ck('chain: marking a row undone does not break the chain', AdminAudit::verify()['ok']);

/* Changing a row is caught, and the first broken row named. */
$mid = (int) $fresh[0]['id'];
$ac->prepare("UPDATE lms_audit SET detail = 'quietly rewritten' WHERE id = ?")->execute([$mid]);
$v = AdminAudit::verify();
ck('chain: an edited row is caught, and named', !$v['ok'] && $v['broken_at'] === $mid, json_encode($v));
$ac->prepare("UPDATE lms_audit SET detail = 'first' WHERE id = ?")->execute([$mid]);
ck('chain: put back exactly, it verifies again', AdminAudit::verify()['ok']);
$ac->prepare("UPDATE lms_audit SET actor = 'someone.else@afrovanguard.org.ng' WHERE id = ?")->execute([$mid]);
ck('chain: changing who did it is caught', !AdminAudit::verify()['ok']);
$ac->prepare("UPDATE lms_audit SET actor = 'tester@afrovanguard.org.ng' WHERE id = ?")->execute([$mid]);

/* Restore properly for the remaining checks: reseal from scratch. */
$reseal = static function () use ($ac): void { $ac->exec("UPDATE lms_audit SET chain = ''"); @unlink(av_private_path(AdminAudit::HEAD_FILE)); AdminAudit::seal(200000); };
$reseal();
$mid = (int) $ac->query("SELECT id FROM lms_audit WHERE action = 'chain_test_a' AND target = 'target-$acSfx'")->fetchColumn();
$next = (int) $ac->query('SELECT MIN(id) FROM lms_audit WHERE id > ' . $mid)->fetchColumn();
$ac->prepare('DELETE FROM lms_audit WHERE id = ?')->execute([$mid]);
$v = AdminAudit::verify();
ck('chain: a deleted row in the middle is caught (the next row no longer links)', $next > 0 && !$v['ok'] && $v['broken_at'] === $next, json_encode($v));

$reseal();
AdminAudit::log('audit', 'chain_tail', '', 'the last row');
$tail = (int) $ac->query('SELECT MAX(id) FROM lms_audit')->fetchColumn();
$ac->prepare('DELETE FROM lms_audit WHERE id = ?')->execute([$tail]);
$v = AdminAudit::verify();
ck('chain: deleting the newest rows is caught by the signed head', !$v['ok'] && str_contains($v['reason'], 'deleted'), json_encode($v));

$reseal();
/* Rewriting the whole chain from the database is caught: the head lives outside it. */
$ac->prepare("UPDATE lms_audit SET detail = 'rewritten' WHERE id = (SELECT MIN(id) FROM lms_audit)")->execute();
$keepHead = (string) file_get_contents(av_private_path(AdminAudit::HEAD_FILE));
$ac->exec("UPDATE lms_audit SET chain = ''");
$prev = AdminAudit::GENESIS;
foreach ($ac->query('SELECT * FROM lms_audit ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $prev = AdminAudit::link($prev, $r);
    $ac->prepare('UPDATE lms_audit SET chain = ? WHERE id = ?')->execute([$prev, (int) $r['id']]);
}
$v = AdminAudit::verify();
ck('chain: a whole chain rewritten in the database fails against the signed head', !$v['ok'] && str_contains($v['reason'], 'rewritten'), json_encode($v));
$h = json_decode($keepHead, true);
$h['chain'] = $prev;
file_put_contents(av_private_path(AdminAudit::HEAD_FILE), json_encode($h));
$v = AdminAudit::verify();
ck('chain: …and a head edited to match, without the site secret, fails its signature', !$v['ok'] && str_contains($v['reason'], 'checkpoint'), json_encode($v));
@unlink(av_private_path(AdminAudit::HEAD_FILE));
$v = AdminAudit::verify();
ck('chain: a missing head is reported, not passed', !$v['ok'] && str_contains($v['reason'], 'missing'));

/* The daily check tells every Super Admin when it fails, once a day. */
$reseal();
$ac->prepare("INSERT INTO lms_users (name, email, password_hash, role, status) VALUES ('Chain Boss', ?, 'x', 'superadmin', 'active')")->execute(['chain.boss.' . $acSfx . '@example.test']);
$boss = (int) $ac->lastInsertId();
$ok = AdminAudit::dailyCheck();
$bells = static fn() => (int) $ac->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $boss AND title LIKE '%integrity check%'")->fetchColumn();
ck('daily: an intact trail is verified, recorded in the trail, and nobody is alarmed', $ok['ok'] && $bells() === 0
   && (int) $ac->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'chain_verified'")->fetchColumn() >= 1);
ck('daily: the record of the check is itself chained', AdminAudit::verify()['ok']);
$ac->exec("UPDATE lms_audit SET target = 'x' WHERE id = (SELECT MIN(id) FROM lms_audit)");
$bad = AdminAudit::dailyCheck(); AdminAudit::dailyCheck();
ck('daily: a broken trail goes to every Super Admin, once that day', !$bad['ok'] && $bells() === 1);
ck('daily: the cron runs it once a day', str_contains((string) file_get_contents(AV_ROOT . '/tasks/cron.php'), 'AdminAudit::dailyCheck()'));
$reseal();

/* Old → new. */
$d = AdminAudit::changes(['role' => 'editor', 'caps' => 'money', 'same' => 1], ['role' => 'admin', 'caps' => 'money', 'same' => '1']);
ck('changes: only what changed is recorded, from and to', $d === ['role' => ['from' => 'editor', 'to' => 'admin']], json_encode($d));
$d = AdminAudit::changes(['key' => 'sk-OLD-123'], ['key' => 'sk-NEW-456'], ['key']);
ck('changes: a secret is never recorded, only that it changed', $d === ['key' => ['from' => '(set)', 'to' => '(changed)']] && !str_contains(json_encode($d), 'sk-'));
AdminAudit::log('admins', 'chain_diff', 'diff-' . $acSfx, 'role change', null, 'boss@afrovanguard.org.ng', ['role' => ['from' => 'editor', 'to' => 'admin']]);
$row = AdminAudit::search(['target' => 'diff-' . $acSfx])['rows'][0] ?? [];
ck('changes: old → new is stored with the row and returned by search', ($row['diff']['role']['to'] ?? '') === 'admin' && ($row['diff']['role']['from'] ?? '') === 'editor');
ck('changes: …and is covered by the chain', AdminAudit::verify()['ok']);
$ac->prepare("UPDATE lms_audit SET diff = ? WHERE target = ?")->execute([json_encode(['role' => ['from' => 'editor', 'to' => 'superadmin']]), 'diff-' . $acSfx]);
ck('changes: editing the recorded old → new is caught', !AdminAudit::verify()['ok']);
$reseal();
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('changes: role grants, trusts and AI setup saves record old → new (setup values masked)',
   str_contains($api, "AdminAudit::changes(['role' => \$wasRole]") && str_contains($api, "AdminAudit::changes(['trusts' => implode(', ', \$wasCaps)]")
   && str_contains($api, 'AdminAudit::changes(array_fill_keys(array_keys($vals), \'\'), $vals, array_keys($vals))'));

/* Search. */
AdminAudit::log('members', 'chain_search', 'member#77', 'Suspended for a week', null, 'ada.' . $acSfx . '@afrovanguard.org.ng');
AdminAudit::log('ngv', 'chain_search', 'member#78', 'Fine waived', null, 'bola.' . $acSfx . '@afrovanguard.org.ng');
$s1 = AdminAudit::search(['actor' => 'ADA.' . $acSfx]);
ck('search: by who did it (any case, part of the address)', $s1['total'] === 1 && $s1['rows'][0]['target'] === 'member#77');
$s2 = AdminAudit::search(['action' => 'chain_search', 'area' => 'ngv']);
ck('search: by action and area', $s2['total'] === 1 && $s2['rows'][0]['detail'] === 'Fine waived');
$s3 = AdminAudit::search(['q' => 'suspended for', 'action' => 'chain_search']);
ck('search: by words in the detail', $s3['total'] === 1);
ck('search: by date — nothing from tomorrow, both from today',
   AdminAudit::search(['action' => 'chain_search', 'from' => gmdate('Y-m-d', time() + 86400)])['total'] === 0
   && AdminAudit::search(['action' => 'chain_search', 'from' => gmdate('Y-m-d'), 'to' => gmdate('Y-m-d')])['total'] === 2);
ck('search: a malformed date is ignored, not injected', AdminAudit::search(['action' => 'chain_search', 'from' => "2020-01-01' OR 1=1 --"])['total'] === 2);
$s4 = AdminAudit::search(['action' => 'chain_search'], 1, 1);
ck('search: paged, newest first, with the full total', $s4['total'] === 2 && count($s4['rows']) === 1 && $s4['rows'][0]['target'] === 'member#77');

/* Export. */
AdminAudit::log('members', 'chain_export', 'member#79', '=HYPERLINK("http://evil")', null, 'x.' . $acSfx . '@afrovanguard.org.ng');
$csv = AdminAudit::csv(['action' => 'chain_export']);
$lines = array_values(array_filter(explode("\r\n", $csv)));
ck('export: a header and one row per entry, with its chain value', count($lines) === 2 && str_starts_with($lines[0], 'id,when_utc,actor,area,action,target,detail,old_to_new,undone,chain')
   && preg_match('/"[0-9a-f]{64}"$/', $lines[1]) === 1);
ck('export: a cell that would run as a spreadsheet formula is defused', str_contains($lines[1], '"\'=HYPERLINK(""http://evil"")"'));
ck('export: no IP addresses leave in it', !str_contains($lines[0], 'ip'));
ck('export: a Super Admin or an auditor only, and the export is itself logged',
   str_contains($api, "if (\$role !== 'superadmin' && \$role !== 'auditor') json_out(['ok' => false, 'error' => 'A Super Admin or an auditor exports the trail.'], 403);")
   && str_contains($api, "AdminAudit::log('audit', 'audit_exported'"));
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('studio: Activity searches, checks integrity, shows old → new and exports',
   str_contains($js, "api('audit_search'") && str_contains($js, "api('audit_verify')") && str_contains($js, 'actDiff(en.diff)') && str_contains($js, "'?action=audit_export'"));

/* Clean up: leave a valid chain and head for whoever runs next. */
$ac->exec("DELETE FROM lms_audit WHERE action LIKE 'chain_%'");
$ac->prepare('DELETE FROM lms_users WHERE id = ?')->execute([$boss]);
$reseal();
foreach (glob($acDir . '/*') ?: [] as $f) @unlink($f);
@rmdir($acDir);
if ($acPrev === false) putenv('AV_PRIVATE_DIR'); else putenv('AV_PRIVATE_DIR=' . $acPrev);
