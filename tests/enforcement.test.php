<?php
/**
 * tests/enforcement.test.php — docs/enforcement.md, phase 1: stop the harm.
 *
 * Behaviour, not source text. Each block is a way the rules hurt a real person
 * before this phase:
 *   • A day the gate was down fined every participant.
 *   • An admin who is also a participant could excuse their own absence, and
 *     the fine was then voided as "the system", past the ledger's own check.
 *   • A fine under appeal still kept somebody out at the gate and was still
 *     taken from their NGG pay.
 *   • Staff could fine, handle damage for, or revoke the certificate of their
 *     own account.
 *   • The console enrolled people without the desk's checks.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$enPdo = Database::pdo();
GateAttendance::ensure(); Conduct::ensure();
foreach (['gate_attendance', 'gate_excuses', 'gate_held_days'] as $t) $enPdo->exec('DELETE FROM ' . $t);
foreach (['ngv_charges', 'ngv_payments', 'ngv_participants'] as $t) { try { NgvDb::pdo()->exec('DELETE FROM ' . $t); } catch (Throwable $e) {} }
AvRules::save(['gate.mark_absent' => '1', 'gate.absent_fine' => '1000', 'gate.late_fine' => '0', 'gate.block_overdue_days' => '0',
               'gate.programme_days' => 'mon,tue,wed,thu,fri,sat,sun', 'gate.holidays' => ''], 'test');

$enUser = static function (string $name) use ($enPdo): int {
    $enPdo->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
          ->execute([$name, strtolower(str_replace(' ', '.', $name)) . '.' . bin2hex(random_bytes(3)) . '@enforce.test', 'x', 'member', 'active']);
    return (int) $enPdo->lastInsertId();
};
$enEnrol = static function (int $id): void {
    NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")
        ->execute([$id, 'P' . $id, 'p' . $id . '@enforce.test']);
};
$enFines = static function (int $id): array {
    $st = NgvDb::pdo()->prepare("SELECT * FROM ngv_charges WHERE member_id = ? AND kind = 'fine' AND voided = 0");
    $st->execute([$id]);
    return $st->fetchAll();
};
$enIn = static fn(string $pid, int $mid, string $day): array =>
    ['id' => $pid, 'desk' => 'DESK', 'centre' => 'Egbeda', 'day' => $day, 'at' => $day . 'T07:00:00Z', 'action' => 'in',
     'ref' => (string) $mid, 'name' => 'x', 'kind' => 'member', 'status' => 'present', 'late_minutes' => 0, 'method' => 'scan', 'operator' => 'desk:Front'];

$who = [];
foreach (['Ade', 'Bisi', 'Chika', 'Dayo', 'Efe'] as $n) { $who[$n] = $enUser($n . ' Enforce'); $enEnrol($who[$n]); }
$staff = $enUser('Staff Enforce');

/* ── The outage brake ─────────────────────────────────────────────────── */
GateAttendance::$todayForTests = '2026-11-04';
Database::metaSet('gate_absent_swept_through', '2026-11-01');
/* 2 Nov: nobody came through (the gate was down). 3 Nov: four of five did. */
foreach (['Ade', 'Bisi', 'Chika', 'Dayo'] as $i => $n) GateAttendance::report([$enIn('en-' . $i, $who[$n], '2026-11-03')]);
$s = GateAttendance::sweep('2026-11-04');
ck('enforcement P1: a day nobody came through is held, not marked', in_array('2026-11-02', $s['held'] ?? [], true));
ck('enforcement P1: …so nobody is absent or fined for it', (int) $enPdo->query("SELECT COUNT(*) FROM gate_attendance WHERE day = '2026-11-02'")->fetchColumn() === 0
   && $enFines($who['Ade']) === []);
ck('enforcement P1: a normal day next to it is marked as usual', !in_array('2026-11-03', $s['held'] ?? [], true)
   && count($enFines($who['Efe'])) === 1);
$h = GateAttendance::heldDay('2026-11-02');
ck('enforcement P1: the held day records how many were expected and seen', $h && (int) $h['expected'] === 5 && (int) $h['seen'] === 0 && $h['status'] === 'held');
ck('enforcement P1: and it waits on a person', count(GateAttendance::heldDays()) === 1);
ck('enforcement P1: deciding it needs a reason', !GateAttendance::decideHeldDay('2026-11-02', 'close', '', $staff)['ok']);
ck('enforcement P1: closing it marks nobody', GateAttendance::decideHeldDay('2026-11-02', 'close', 'Gate power failed all morning.', $staff)['ok']
   && (int) $enPdo->query("SELECT COUNT(*) FROM gate_attendance WHERE day = '2026-11-02'")->fetchColumn() === 0);
ck('enforcement P1: a closed day is not held, or marked, again', GateAttendance::sweep('2026-11-04')['days'] === 0 && GateAttendance::heldDays() === []
   && !GateAttendance::decideHeldDay('2026-11-02', 'count', 'Changed my mind.', $staff)['ok']);

/* A held day a person says counts is marked then, as the sweep would have. */
Database::metaSet('gate_absent_swept_through', '2026-11-04');
GateAttendance::$todayForTests = '2026-11-06';
GateAttendance::sweep('2026-11-06');
ck('enforcement P1: another empty day is held too', (bool) GateAttendance::heldDay('2026-11-05'));
$c = GateAttendance::decideHeldDay('2026-11-05', 'count', 'The gate worked; nobody came (rain).', $staff);
ck('enforcement P1: counting it marks the absences then', !empty($c['ok']) && (int) $c['marked'] === 5
   && count($enFines($who['Ade'])) === 1);

/* ── Nobody excuses their own day; a void says who did it ─────────────── */
$ownDay = GateAttendance::excuseDay($who['Ade'], '2026-11-05', 'I was ill.', $who['Ade']);
ck('enforcement P1: nobody excuses their own absence', empty($ownDay['ok']) && ($ownDay['code'] ?? '') === 'own_account' && count($enFines($who['Ade'])) === 1);
ck('enforcement P1: somebody else may', !empty(GateAttendance::excuseDay($who['Ade'], '2026-11-05', 'Doctor’s note seen.', $staff)['ok']) && $enFines($who['Ade']) === []);
$v = NgvDb::pdo()->query("SELECT voided_by FROM ngv_charges WHERE member_id = {$who['Ade']} AND period = 'absent:2026-11-05'")->fetchColumn();
ck('enforcement P1: the void records the person who decided, not "the system"', (int) $v === $staff);
GateAttendance::requestExcuse($who['Bisi'], '2026-11-05', 'Family emergency');
$ask = $enPdo->query("SELECT id FROM gate_excuses WHERE member_id = {$who['Bisi']} AND day = '2026-11-05'")->fetchColumn();
ck('enforcement P1: nor decides their own request', ($r = GateAttendance::decideExcuse((int) $ask, true, '', $who['Bisi'])) && empty($r['ok']));
ck('enforcement P1: nor puts themselves on, or takes themselves off, probation',
   empty(GateAttendance::setProbation($who['Bisi'], '', 'x', $who['Bisi'])['ok']) && empty(GateAttendance::liftProbation($who['Bisi'], $who['Bisi'])['ok']));
GateAttendance::$todayForTests = null;

/* ── A fine under appeal holds its consequences ───────────────────────── */
AvRules::save(['gate.block_overdue_days' => '14'], 'test');
NgvDb::pdo()->exec("UPDATE ngv_charges SET created_at = '" . gmdate('Y-m-d H:i:s', time() - 30 * 86400) . "' WHERE member_id = {$who['Efe']}");
$efeU = $enPdo->query("SELECT * FROM lms_users WHERE id = {$who['Efe']}")->fetch();
ck('enforcement P1: an old unpaid fine keeps somebody out (the rule as set)', GateAttendance::overdueFine($who['Efe']) > 0 && GateAttendance::whyNot($efeU) !== null);
$efeEmail = (string) $efeU['email'];
ck('enforcement P1: …and NGG would take it from their pay', (int) ((array) NggFineSettle::owed([$efeEmail])['owing'])[$efeEmail] > 0);
$enPdo->prepare('INSERT INTO conduct_appeals (case_id, member_id, grounds, status, created_at) VALUES (?,?,?,?,?)')
      ->execute([990001, $who['Efe'], 'I was at the clinic; the note is attached.', 'open', gmdate('Y-m-d H:i:s')]);
ck('enforcement P1: while their appeal is open, the gate lets them in', GateAttendance::overdueFine($who['Efe']) === 0 && GateAttendance::whyNot($efeU) === null);
ck('enforcement P1: …and nothing is taken from their pay', (int) ((array) NggFineSettle::owed([$efeEmail])['owing'])[$efeEmail] === 0);
$enPdo->exec("DELETE FROM conduct_appeals WHERE case_id = 990001");

/* ── Nobody fines, charges damage to, or revokes their own account ────── */
$selfFine = NgvFines::issue($who['Chika'], 'late', 500, '', date('Y-m-d'), false, $who['Chika']);
ck('enforcement P1: nobody fines themselves', empty($selfFine['ok']) && ($selfFine['code'] ?? '') === 'own_account');
$dmg = NgvDamage::report($who['Dayo'], ['item' => 'Projector', 'description' => 'Knocked off the table during setup.', 'occurred_on' => date('Y-m-d')], $staff, false);
if (!empty($dmg['ok'])) {
    $did = (int) ($dmg['id'] ?? $dmg['damageId'] ?? NgvDb::pdo()->query("SELECT MAX(id) FROM ngv_damages")->fetchColumn());
    $own = NgvDamage::advance($did, 'assessing', [], $who['Dayo']);
    ck('enforcement P1: nobody handles the damage charged to them', empty($own['ok']) && ($own['code'] ?? '') === 'own_account');
} else {
    ck('enforcement P1: a damage record can be made to test with', false);
}
NgvMember::addCertification($who['Dayo'], ['title' => 'First Aid', 'issued_on' => date('Y-m-d')]);
$cid = (int) NgvDb::pdo()->query("SELECT MAX(id) FROM ngv_certifications WHERE member_id = {$who['Dayo']}")->fetchColumn();
ck('enforcement P1: nobody revokes their own certificate', empty(NgvMember::revokeCertification($cid, 'Mine to revoke.', $who['Dayo'])['ok']));

/* ── The console no longer enrols ─────────────────────────────────────── */
$mem = (string) file_get_contents(AV_ROOT . '/academy/ngv/members.php');
ck('enforcement P1: the console refuses to enrol, and sends staff to the desk', str_contains($mem, "'code' => 'use_the_desk'")
   && !str_contains($mem, "NgvMember::ensureParticipant((int) \$m['id']"));
ck('enforcement P1: changing or certifying someone needs them already enrolled', str_contains($mem, "'code' => 'not_enrolled'"));

/* Leave the shared database as other tests expect it. */
AvRules::save(['gate.mark_absent' => '0', 'gate.absent_fine' => '0', 'gate.block_overdue_days' => '0'], 'test');
Database::metaSet('gate_absent_swept_through', '');
foreach (['gate_attendance', 'gate_excuses', 'gate_held_days'] as $t) $enPdo->exec('DELETE FROM ' . $t);
foreach (['ngv_charges', 'ngv_payments', 'ngv_participants', 'ngv_damages', 'ngv_certifications'] as $t) { try { NgvDb::pdo()->exec('DELETE FROM ' . $t); } catch (Throwable $e) {} }
