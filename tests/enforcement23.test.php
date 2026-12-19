<?php
/**
 * tests/enforcement23.test.php — Batch J: no one person moves money.
 *
 *   • One admin could waive, write off or void any amount on any account.
 *     Above ₦5,000 (NgvLedger::HOLD_ABOVE) it is now held, and applied only
 *     when a second admin approves: not whoever asked, not the member, not
 *     an anonymous token sign-in. Several small ones by the same person on
 *     the same account in 30 days count together.
 *   • The registration desk's fee waiver and the fines desk go the same way.
 *     A hearing's decision is not held: the hearing was the second person.
 *   • Fee settings, and the NGV page the fees are read from, are a Super
 *     Admin's, under their own name.
 *
 * Behaviour, plus route checks. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e23 = Database::pdo();
Notifications::ensure();
$e23User = static function (string $name) use ($e23): int {
    $e23->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p23.test', 'x', 'member', 'active']);
    return (int) $e23->lastInsertId();
};
$e23Enrol = static function (int $id): void {
    NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")
        ->execute([$id, 'P' . $id, 'p' . $id . '@p23.test']);
};
$payable = static fn(int $id): int => (int) NgvLedger::balance($id)['payable'];
$asker = $e23User('Asker TwentyThree'); $second = $e23User('Second TwentyThree');

/* ── Up to ₦5,000 at once; above it, held ────────────────────────────── */
$m = $e23User('Owing TwentyThree'); $e23Enrol($m);
NgvLedger::charge($m, 'adjustment', 20000, '', 'Replacement kit', $asker);
$small = NgvLedger::staffForgive($m, 'waiver', 'other', 4000, 'Hardship this month, agreed with the track lead.', $asker);
ck('enforcement P23: a waiver of ₦5,000 or less applies at once', !empty($small['ok']) && empty($small['held']) && $payable($m) === 16000);
$split = NgvLedger::staffForgive($m, 'waiver', 'other', 3000, 'And a little more off.', $asker);
ck('enforcement P23: a second small one by the same person counts with the first, and is held',
   !empty($split['held']) && $payable($m) === 16000);
$big = NgvLedger::staffForgive($m, 'writeoff', 'other', 9000, 'Left the programme; we are not carrying it.', $second);
ck('enforcement P23: over ₦5,000 is held, and nothing moves', !empty($big['ok']) && !empty($big['held']) && $payable($m) === 16000);
ck('enforcement P23: asking again does not make a second hold',
   (int) (NgvLedger::staffForgive($m, 'writeoff', 'other', 9000, 'Left the programme; asked twice.', $second)['hold_id'] ?? 0) === (int) $big['hold_id']);
ck('enforcement P23: still nobody waives their own account', (NgvLedger::staffForgive($asker, 'waiver', 'other', 100, 'Own account test.', $asker)['code'] ?? '') === 'own_account');

/* ── The second approver ─────────────────────────────────────────────── */
$hid = (int) $big['hold_id'];
ck('enforcement P23: whoever asked cannot approve it', (NgvLedger::decideHold($hid, true, '', $second)['code'] ?? '') === 'same_person');
ck('enforcement P23: the member cannot approve it', (NgvLedger::decideHold($hid, true, '', $m)['code'] ?? '') === 'own_account'
   && (string) NgvDb::pdo()->query("SELECT decision_note FROM ngv_money_holds WHERE id = $hid")->fetchColumn() === '');
ck('enforcement P23: an anonymous sign-in cannot approve it', (NgvLedger::decideHold($hid, true, '', 0)['code'] ?? '') === 'signed_in');
ck('enforcement P23: declining needs a reason', (NgvLedger::decideHold($hid, false, '', $asker)['code'] ?? '') === 'reason_required');
$ap = NgvLedger::decideHold($hid, true, 'Seen the withdrawal letter.', $asker);
ck('enforcement P23: a second admin approves it, and then it moves', !empty($ap['ok']) && ($ap['status'] ?? '') === 'approved' && $payable($m) === 7000);
$note = (string) NgvDb::pdo()->query("SELECT note FROM ngv_payments WHERE member_id = $m AND credit_kind = 'writeoff' ORDER BY id DESC LIMIT 1")->fetchColumn();
ck('enforcement P23: the entry names who asked and who approved', str_contains($note, 'asked by user#' . $second) && str_contains($note, 'approved by user#' . $asker));
ck('enforcement P23: it cannot be decided twice', empty(NgvLedger::decideHold($hid, true, '', $e23User('Third TwentyThree'))['ok']));
$dc = NgvLedger::decideHold((int) $split['hold_id'], false, 'Already waived enough this month.', $second);
ck('enforcement P23: a declined one moves nothing', !empty($dc['ok']) && $payable($m) === 7000);
$cl = $e23User('Clamp TwentyThree'); $e23Enrol($cl);
NgvLedger::charge($cl, 'adjustment', 3000, '', 'Lost badge', $asker);
$clr = NgvLedger::staffForgive($cl, 'waiver', 'other', 100000, 'Clear it; they have nothing.', $second);
ck('enforcement P23: what counts is what is owed, not what was typed', !empty($clr['ok']) && empty($clr['held']) && $payable($cl) === 0);

/* ── Voids ───────────────────────────────────────────────────────────── */
$v = $e23User('Voided TwentyThree'); $e23Enrol($v);
$c = NgvLedger::charge($v, 'adjustment', 6000, '', 'Charged twice by mistake', $asker);
$hv = NgvLedger::staffVoid('charge', (int) $c['entryId'], 'Posted twice; this is the copy.', $asker);
ck('enforcement P23: voiding more than ₦5,000 is held', !empty($hv['held']) && $payable($v) === 6000);
NgvLedger::decideHold((int) $hv['hold_id'], true, 'Checked the duplicate.', $second);
ck('enforcement P23: …and voided once a second admin approves', $payable($v) === 0);
$c2 = NgvLedger::charge($v, 'adjustment', 2000, '', 'Locker key', $asker);
ck('enforcement P23: a small void applies at once', empty(NgvLedger::staffVoid('charge', (int) $c2['entryId'], 'The key was returned.', $second)['held']) && $payable($v) === 0);

/* ── The fines desk; a hearing ───────────────────────────────────────── */
$f = $e23User('Fined TwentyThree'); $e23Enrol($f);
$fine = NgvFines::issue($f, 'late', 8000, 'Broke the projector rules', gmdate('Y-m-d'), false, $asker);
$fw = NgvFines::waiveOne((int) $fine['entryId'], 'Hardship; agreed at the office.', $second, true);
ck('enforcement P23: the fines desk waiving more than ₦5,000 is held', !empty($fw['held']));
$fh = NgvFines::voidOne((int) $fine['entryId'], 'Appeal upheld by the committee.', $second);
ck('enforcement P23: a hearing’s decision is not held', !empty($fh['ok']) && empty($fh['held']));

/* ── The registration desk ───────────────────────────────────────────── */
$feesWere = NgvLedger::settings();
NgvLedger::saveSettings(['enabled' => true, 'accrueFrom' => '2026-01-01'], 'test');
NgvDb::pdo()->exec("DELETE FROM ngv_applications WHERE email LIKE '%@d23.test'");
$e23->exec("DELETE FROM lms_users WHERE email LIKE '%@d23.test'");
$app = NgvMember::submitApplication(['name' => 'Desk Waiver', 'email' => 'waiver.desk@d23.test', 'dob' => (((int) date('Y')) - 22) . '-03-01', 'centre' => 'Test Hall',
    'g_name' => 'Mr Guarantor', 'g_relationship' => 'faith_leader', 'g_phone' => '08031111111', 'understood' => true]);
NgvRegistration::invite($app, 0);
NgvRegistration::tick($app, array_keys(NgvRegistration::checklistFor(NgvMember::application($app))), 0);
NgvRegistration::guarantorSeen($app, ['g_name' => 'Mr Guarantor', 'g_relationship' => 'faith_leader', 'g_phone' => '08031111111'], 'NIN slip', 0);
NgvRegistration::setMouVersion($app, 'NGV-MoU-test');
$memFee = (int) (NgvLedger::amounts()['membership']['amount'] ?? 0);
$dw = NgvRegistration::complete($app, $asker, ['how' => 'waived', 'reason' => 'Orphan; the church vouches for them.']);
ck('enforcement P23: the desk waiving a membership fee over ₦5,000 waits for a second admin',
   $memFee > NgvLedger::HOLD_ABOVE && !empty($dw['ok']) && ($dw['membership'] ?? '') === 'waiver_held'
   && (int) (NgvLedger::balance((int) $dw['member_id'])['due']['membership'] ?? 0) > 0);
NgvLedger::saveSettings($feesWere, 'test');

/* ── Routes ──────────────────────────────────────────────────────────── */
$mem = (string) file_get_contents(AV_ROOT . '/academy/ngv/members.php');
ck('enforcement P23: the member desk waives, writes off and voids through the held path',
   str_contains($mem, 'NgvLedger::staffForgive($mid,') && str_contains($mem, 'NgvLedger::staffVoid($side,')
   && !preg_match('/NgvLedger::(waive|writeOff|void)\(/', $mem));
$fs = substr($mem, (int) strpos($mem, "if (\$act === 'fees_settings')"), 500);
ck('enforcement P23: fee settings are a Super Admin’s, saved under their name',
   str_contains($fs, "if (\$role !== 'superadmin')") && str_contains($fs, 'av_admin_actor()') && !str_contains($fs, "], 'admin');"));
$fines = (string) file_get_contents(AV_ROOT . '/academy/ngv/fines.php');
ck('enforcement P23: the fines desk asks for the held path', str_contains($fines, "(string) (\$in['why'] ?? ''), \$by, true));") && substr_count($fines, ', $by, true));') === 2);
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('enforcement P23: the NGV page, which sets the fees, is a Super Admin’s',
   (bool) preg_match("/\\\$superadminOnly = \\[[^\\]]*'ngv_save', 'ngv_reset', 'ngv_restore'/s", $api));
