<?php
/**
 * tests/importundo.test.php — an import run undone as a whole, and a dry run
 * for bulk edits (audit 2026-12-05, finding 16).
 *
 *   • Member import: every applied run keeps what it did to each member. Undo
 *     run N, with a reason: members it added are suspended (never deleted, and
 *     not if they have signed in since); fields it changed go back, unless
 *     somebody changed them again since — that change is kept and named. An
 *     admin's undo waits for a second person. A run is undone once.
 *   • NGV fines import: undo run N voids every fine it charged that still
 *     stands, each through the desk's own void (own account refused, above
 *     ₦5,000 held for a second admin), with the reason on every fine.
 *   • Bulk edit dry run: the same verdicts, nothing written, nothing audited.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$iu = Database::pdo();
if (class_exists('Sanctions')) Sanctions::ensure();
MemberRoster::ensure();
$iuS = substr(bin2hex(random_bytes(3)), 0, 6);
$iuMail = static fn(string $n): string => $n . '.' . $GLOBALS['iuS'] . '@undo.test';
$GLOBALS['iuS'] = $iuS;

/* ── Member import ─────────────────────────────────────────────────────── */
$bola = (int) MemberRoster::create(['name' => 'Bola Ade', 'email' => $iuMail('bola'), 'centre' => 'Egbeda'], 'tester')['id'];
$keepOld = (int) MemberRoster::create(['name' => 'Kemi Old', 'email' => $iuMail('kemi')], 'tester')['id'];
$csv = "name,email,phone,notes\n"
     . "Chidi New," . $iuMail('chidi') . ",08031110001,\n"
     . "Dayo New," . $iuMail('dayo') . ",08031110002,\n"
     . "Bola Ade," . $iuMail('bola') . ",08031110003,From the sheet\n"
     . "Kemi Old," . $iuMail('kemi') . ",08031110004,\n"
     . "Efe New," . $iuMail('efe') . ",08031110005,\n";
$p = MemberRoster::parseCsv($csv);
$dry = MemberRoster::import($p['rows']);
ck('import undo: a dry run opens no run and keeps no changes', empty($dry['run_id']) && $dry['created'] === 3 && $dry['updated'] === 2);
$runsBefore = (int) $iu->query('SELECT COUNT(*) FROM member_import_runs')->fetchColumn();
$done = MemberRoster::import($p['rows'], ['apply' => true, 'expect_digest' => $dry['digest'], 'source' => 'undo-test.csv', 'actor' => 'tester']);
$run = (int) ($done['run_id'] ?? 0);
$chidi = (int) $iu->query("SELECT id FROM lms_users WHERE email = '" . $iuMail('chidi') . "'")->fetchColumn();
$dayo = (int) $iu->query("SELECT id FROM lms_users WHERE email = '" . $iuMail('dayo') . "'")->fetchColumn();
$efe = (int) $iu->query("SELECT id FROM lms_users WHERE email = '" . $iuMail('efe') . "'")->fetchColumn();
ck('import undo: an applied import is one run, with its counts', $run > 0 && (int) $iu->query('SELECT COUNT(*) FROM member_import_runs')->fetchColumn() === $runsBefore + 1
   && (int) $iu->query("SELECT created FROM member_import_runs WHERE id = $run")->fetchColumn() === 3 && (int) $iu->query("SELECT updated FROM member_import_runs WHERE id = $run")->fetchColumn() === 2);
$ch = $iu->query("SELECT member_id, action, before_json, after_json FROM member_import_changes WHERE run_id = $run ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$bolaCh = array_values(array_filter($ch, static fn($r) => (int) $r['member_id'] === $bola))[0] ?? [];
ck('import undo: …and keeps each change: three added, two changed with old → new', count($ch) === 5
   && count(array_filter($ch, static fn($r) => $r['action'] === 'create')) === 3
   && json_decode((string) $bolaCh['before_json'], true) === ['phone' => '', 'notes' => ''] && json_decode((string) $bolaCh['after_json'], true) === ['phone' => '08031110003', 'notes' => 'From the sheet']);
ck('import undo: the runs list names it, undoable', (function () use ($run): bool { foreach (MemberRoster::importRuns() as $r) if ($r['id'] === $run) return $r['undoable'] === 5 && $r['source'] === 'undo-test.csv' && $r['undone_at'] === ''; return false; })());

/* Since the import: Dayo has signed in; Kemi's phone was changed again at the desk. */
$iu->prepare('UPDATE lms_users SET last_login = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $dayo]);
MemberRoster::update($keepOld, ['phone' => '08039998888'], 'desk');
$iu->prepare("UPDATE lms_users SET status = 'suspended' WHERE id = ?")->execute([$efe]);

ck('import undo: a reason is required', (MemberRoster::undoImport($run, 'oops', 'tester')['code'] ?? '') === 'reason_required');
ck('import undo: no such run, nothing done', (MemberRoster::undoImport(999999, 'Wrong file entirely', 'tester')['error'] ?? '') === 'No such import.');

/* An admin's undo waits for a second person. */
$held = MemberRoster::undoImport($run, 'Wrong file — the 2025 list', 'admin.' . $iuS . '@afrovanguard.org.ng', ['studio_role' => 'admin', 'self_id' => 0]);
$ap = $iu->query("SELECT op, args, summary FROM av_approvals WHERE op = 'roster_import_undo' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ck('import undo: an admin\'s undo is held for a second admin, and nothing changes yet', !empty($held['held']) && $ap && json_decode((string) $ap['args'], true)['run_id'] === $run
   && str_contains((string) $ap['summary'], 'undo-test.csv') && MemberRoster::get($chidi)['status'] === 'active');

/* Approved: it runs. */
$u = Approvals::runHeld('roster_import_undo', json_decode((string) $ap['args'], true), 'admin.' . $iuS . '@afrovanguard.org.ng (approved by other@afrovanguard.org.ng)', ['studio_role' => 'admin', 'self_id' => 0]);
$byId = []; foreach ($u['rows'] ?? [] as $r) $byId[$r['id']] = $r;
ck('import undo: once approved, a member it added is suspended (not deleted)', $u['ok'] && MemberRoster::get($chidi)['status'] === 'suspended' && ($byId[$chidi]['outcome'] ?? '') === 'suspended');
ck('import undo: …not a member who has signed in since — kept, for a person to decide', MemberRoster::get($dayo)['status'] === 'active' && ($byId[$dayo]['outcome'] ?? '') === 'kept' && str_contains($byId[$dayo]['detail'], 'signed in'));
$bolaNow = MemberRoster::get($bola);
ck('import undo: fields it filled go back to what they were', $bolaNow['phone'] === '' && $bolaNow['notes'] === '' && $bolaNow['centre'] === 'Egbeda' && ($byId[$bola]['outcome'] ?? '') === 'restored');
ck('import undo: a field changed again since is kept, and named', MemberRoster::get($keepOld)['phone'] === '08039998888' && ($byId[$keepOld]['outcome'] ?? '') === 'kept' && str_contains($byId[$keepOld]['detail'], 'phone'));
ck('import undo: a member it added who is already suspended is left as they are', ($byId[$efe]['outcome'] ?? '') === 'kept' && ($byId[$efe]['detail'] ?? '') === 'already suspended');
ck('import undo: the counts add up', $u['suspended'] === 1 && $u['restored'] === 1 && $u['kept'] === 3 && $u['refused'] === 0);
ck('import undo: reverting is not a sanction — no case is opened for the suspension', (int) $iu->query("SELECT COUNT(*) FROM av_sanctions WHERE subject_id = $chidi")->fetchColumn() === 0);
ck('import undo: the run is marked undone, with who and why, and audited', (string) $iu->query("SELECT undo_reason FROM member_import_runs WHERE id = $run")->fetchColumn() === 'Wrong file — the 2025 list'
   && (int) $iu->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'member.import_undo' AND detail LIKE '%import #$run undone%'")->fetchColumn() === 1);
ck('import undo: a run is undone once', (MemberRoster::undoImport($run, 'Again, to be sure', 'tester')['code'] ?? '') === 'already_undone');

/* ── Bulk edit dry run ─────────────────────────────────────────────────── */
$auditBefore = (int) $iu->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'member.bulk'")->fetchColumn();
$d = MemberRoster::bulk([$bola, $keepOld, $chidi], 'status', ['status' => 'suspended'], 'tester', [], true);
ck('bulk dry run: says what would happen, row by row', $d['ok'] && !empty($d['dry_run']) && $d['applied'] === 2 && $d['unchanged'] === 1);
ck('bulk dry run: …and writes nothing, and audits nothing', MemberRoster::get($bola)['status'] === 'active' && MemberRoster::get($keepOld)['status'] === 'active'
   && (int) $iu->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'member.bulk'")->fetchColumn() === $auditBefore);
$d = MemberRoster::bulk([$bola], 'centre', ['centre' => 'Egbeda'], 'tester', [], true);
ck('bulk dry run: a centre they already have is "unchanged"', $d['applied'] === 0 && $d['unchanged'] === 1);
$d = MemberRoster::bulk([$bola, $keepOld], 'work_role_add', ['role' => 'Media'], 'tester', [], true);
ck('bulk dry run: a work role they lack would be added — but is not', $d['applied'] === 2 && !str_contains((string) (MemberRoster::get($bola)['work_roles'] ?? ''), 'Media'));
$d = MemberRoster::bulk([$bola], 'membership_grant', ['months' => 3, 'method' => 'waiver'], 'tester', [], true);
ck('bulk dry run: months of dues would be given — and are not', $d['applied'] === 1 && !Membership::live($bola));
$d = MemberRoster::bulk([$bola], 'membership_cancel', ['note' => 'Testing'], 'tester', [], true);
ck('bulk dry run: ending dues nobody holds is "unchanged"', $d['unchanged'] === 1 && $d['applied'] === 0);
$d = MemberRoster::bulk([$bola], 'status', ['status' => 'suspended'], 'tester', ['studio_role' => 'admin', 'self_id' => $bola], true);
ck('bulk dry run: the same refusals as the real run (your own record)', $d['refused'] === 1 && ($d['results'][0]['code'] ?? '') === 'own_account');
$real = MemberRoster::bulk([$bola, $keepOld], 'status', ['status' => 'suspended'], 'tester', ['not_a_sanction' => true]);
ck('bulk dry run: the real run then does what the dry run said', $real['applied'] === 2 && MemberRoster::get($bola)['status'] === 'suspended');

/* The Studio sends a dry run past the approvals seam (it writes nothing), and the screen previews before it confirms. */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('bulk dry run: the API passes dry_run through and does not hold it for approval', str_contains($api, "!empty(\$args['dry_run'])") && str_contains($api, "!(\$action === 'roster_bulk' && !empty(\$body['dry_run']))"));
ck('bulk dry run: the bulk bar previews (through the one runner) before it asks to confirm', str_contains($js, "dry_run: !!dry") && str_contains($js, 'memRunAction(a, ids, value, true)') && strpos($js, 'memRunAction(a, ids, value, true)') < strpos($js, "would change'"));
ck('import undo: the Studio lists runs and undoes them, Admin-only like applying', str_contains($api, "case 'roster_import_undo':") && str_contains($api, "case 'roster_import_runs':") && str_contains($js, 'data-mi-undo'));

/* ── NGV fines import ──────────────────────────────────────────────────── */
$ng = NgvDb::pdo();
$tolu = (int) MemberRoster::create(['name' => 'Tolu Fined', 'email' => $iuMail('tolu'), 'phone' => '08037770001'], 'tester')['id'];
$femi = (int) MemberRoster::create(['name' => 'Femi Fined', 'email' => $iuMail('femi'), 'phone' => '08037770002'], 'tester')['id'];
NgvFines::forget();
$day = date('Y-m-d');
$fr = static fn(string $phone, string $amt, string $reason, string $note): array => array_merge(array_fill_keys(NgvFines::COLUMNS, ''), ['phone' => $phone, 'amount' => $amt, 'reason' => $reason, 'note' => $note, 'date' => $day]);
$rows = [$fr('08037770001', '1000', 'late', 'a ' . $iuS), $fr('08037770001', '1500', 'no uniform', 'b ' . $iuS), $fr('08037770002', '6000', 'late', 'c ' . $iuS)];
$fd = NgvFines::import($rows);
$fdone = NgvFines::import($rows, ['apply' => true, 'expect_digest' => $fd['digest'], 'by' => 1, 'source' => 'fines-undo.csv']);
$imp = (int) $ng->query("SELECT id FROM ngv_fine_imports WHERE source = 'fines-undo.csv' ORDER BY id DESC LIMIT 1")->fetchColumn();
ck('fines undo: the import charged three fines', $fdone['counts']['fined'] === 3 && $imp > 0);
$runRow = array_values(array_filter(NgvFines::importRuns(), static fn($r) => $r['id'] === $imp))[0] ?? null;
ck('fines undo: the runs list shows what still stands from it', $runRow && $runRow['standing'] === 3 && $runRow['standing_total'] === 8500 && $runRow['undone'] === null && $runRow['run'] === 'fimp-' . substr($fd['digest'], 0, 12));
ck('fines undo: a reason is required', (NgvFines::undoImport($imp, 'short', 1)['code'] ?? '') === 'reason_required');
ck('fines undo: no such import, nothing done', (NgvFines::undoImport(999999, 'A perfectly good reason', 1)['error'] ?? '') === 'No such import.');

/* Tolu undoes it: their own two fines are refused; Femi's ₦6,000 waits for a second admin. */
$own = NgvFines::undoImport($imp, 'Sheet was for last term ' . $iuS, $tolu);
ck('fines undo: nobody voids a fine on their own account, even in a whole-run undo', $own['ok'] && $own['refused'] === 2 && $own['held'] === 1 && $own['voided'] === 0);
ck('fines undo: above ₦5,000 a second admin approves, as for one fine', (int) $ng->query("SELECT COUNT(*) FROM ngv_money_holds WHERE status = 'pending' AND member_id = $femi AND action = 'void'")->fetchColumn() === 1);

/* Somebody else undoes the rest. */
$u2 = NgvFines::undoImport($imp, 'Sheet was for last term ' . $iuS, 1);
$tFines = $ng->query("SELECT voided, void_reason FROM ngv_charges WHERE member_id = $tolu AND kind = 'fine'")->fetchAll(PDO::FETCH_ASSOC);
ck('fines undo: another admin\'s undo voids what still stands, with the reason on every fine', $u2['ok'] && $u2['voided'] === 2
   && count($tFines) === 2 && array_sum(array_column($tFines, 'voided')) === 2 && str_contains((string) $tFines[0]['void_reason'], 'Import #' . $imp . ' undone: Sheet was for last term'));
ck('fines undo: Tolu owes nothing from it now', NgvFines::forMember($tolu)['owing'] === 0);
ck('fines undo: each undo is kept, and audited', (int) $ng->query("SELECT COUNT(*) FROM ngv_fine_import_undos WHERE import_id = $imp")->fetchColumn() === 2
   && (int) $iu->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'ngv_fines_import_undo' AND target = 'ngv:fines-import#$imp'")->fetchColumn() === 2);
$runRow = array_values(array_filter(NgvFines::importRuns(), static fn($r) => $r['id'] === $imp))[0] ?? null;
ck('fines undo: the runs list shows what is left (the held one) and the last undo', $runRow['standing'] === 1 && $runRow['standing_total'] === 6000 && str_contains((string) $runRow['undone']['reason'], 'last term'));
$ng->exec("UPDATE ngv_charges SET voided = 1 WHERE member_id = $femi AND kind = 'fine'");
ck('fines undo: with every fine void, there is nothing left to undo', (NgvFines::undoImport($imp, 'Sheet was for last term', 1)['code'] ?? '') === 'nothing_left');
$fpage = (string) file_get_contents(AV_ROOT . '/academy/ngv/fines.php');
ck('fines undo: the fines desk offers "Undo whole import", on the money trust', str_contains($fpage, 'data-undo-import') && str_contains($fpage, "\$act === 'import_undo'")
   && NgvAccess::capFor('fines', 'import_undo') === 'ngv_money');

/* Tidy. */
$ng->exec("DELETE FROM ngv_money_holds WHERE member_id = $femi");
foreach ([$bola, $keepOld, $chidi, $dayo, $efe, $tolu, $femi] as $x) { $iu->exec("DELETE FROM member_profiles WHERE user_id = $x"); $iu->exec("DELETE FROM lms_users WHERE id = $x"); }
