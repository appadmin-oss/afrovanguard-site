<?php
/**
 * tests/enforcement3.test.php — docs/enforcement.md, phase 3: sanctions that bite.
 *
 *   • A Quest suspension was only a label: the gate, the gate pass and the
 *     card were unaffected; only that week's points became nothing.
 *   • The door was told why somebody could not come in (an unpaid fine and
 *     its amount), read out at a desk in front of the queue.
 *   • Correcting a day's mark voided only an absence fine. Lateness and the
 *     card left at home survived any correction, and a late day could not be
 *     excused at all.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e3 = Database::pdo();
Sanctions::ensure(); QuestLadder::ensure(); GateAttendance::ensure(); Conduct::ensure();
Sanctions::$nowForTests = null;
GateAttendance::$todayForTests = null;
AvRules::save(['gate.late_fine' => '1000', 'gate.absent_fine' => '0', 'gate.mark_absent' => '0', 'gate.block_overdue_days' => '0',
               'gate.fine_phone_signin' => '1', 'gate.probation_levels' => 'none', 'gate.late_fine_probation' => '0'], 'test');

$e3User = static function (string $name, string $role = 'member') use ($e3): int {
    $e3->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, strtolower(str_replace(' ', '.', $name)) . '.' . bin2hex(random_bytes(3)) . '@bite.test', 'x', $role, 'active']);
    return (int) $e3->lastInsertId();
};
$e3Enrol = static function (int $id): void {
    NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")
        ->execute([$id, 'P' . $id, 'p' . $id . '@bite.test']);
};
$e3Committee = static function (int $id) use ($e3): array {
    $e3->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$id, 'test', gmdate('Y-m-d H:i:s')]);
    return ['id' => $id, 'email' => 'c' . $id . '@bite.test'];
};
$e3U = static function (int $id) use ($e3): array {
    $st = $e3->prepare('SELECT * FROM lms_users WHERE id = ?'); $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC);
};
$e3Fines = static function (int $id): array {
    $st = NgvDb::pdo()->prepare("SELECT * FROM ngv_charges WHERE member_id = ? AND kind = 'fine' AND voided = 0");
    $st->execute([$id]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};

$sola = $e3User('Sola Bite'); $e3Enrol($sola);
$jide = $e3User('Jide Bite'); $e3Enrol($jide);
$ca = $e3Committee($e3User('Bite Committee A'));
$cb = $e3Committee($e3User('Bite Committee B'));
$cc = $e3Committee($e3User('Bite Committee C'));

/* ── A Quest suspension bites at the gate, the pass and the card ─────── */
ck('enforcement P3: before anything, they may come in', GateAttendance::whyNot($e3U($sola)) === null);
$sid = QuestLadder::suggest($sola, 'suspension', 'Overdue balance from the last week.', 'test:e3sus', 0, QuestMoney::thisWeek());
$acc = QuestLadder::accept($sid, $ca, '');
ck('enforcement P3: a suspension only proposed does not bite', $acc['ok'] && GateAttendance::whyNot($e3U($sola)) === null);
Sanctions::respond($sola, (int) $acc['case'], 'accepted', '');
ck('enforcement P3: (somebody else confirms it)', Sanctions::decide((int) $acc['case'], $cb, 'confirm', 'Confirmed.')['ok']);
$why = (string) GateAttendance::whyNot($e3U($sola));
ck('enforcement P3: confirmed, the member is refused at the gate, and told until when', str_contains($why, 'Suspended from the Quest until'));
ck('enforcement P3: …and gets no gate pass', GatePass::whyNot($e3U($sola)) !== null);
$door = GateAttendance::resolveRef((string) $sola)['person'] ?? [];
ck('enforcement P3: the door is told they may not come in, and nothing of why', ($door['status'] ?? '') === GateAttendance::DOOR_REFUSED
   && !str_contains(json_encode($door), 'Quest') && !str_contains(json_encode($door), 'uspend'));
ck('enforcement P3: somebody else is unaffected', GateAttendance::whyNot($e3U($jide)) === null
   && (GateAttendance::resolveRef((string) $jide)['person']['status'] ?? '') === 'active');
ck('enforcement P3: while the suspension is under appeal it does not bite', Sanctions::appeal($sola, (int) $acc['case'], 'The balance was paid on Friday; here is the receipt.')['ok']
   && GateAttendance::whyNot($e3U($sola)) === null);
ck('enforcement P3: overturned, it is gone', Sanctions::hear((int) $acc['case'], $cc, 'overturned', 'The receipt is genuine.')['ok']
   && GateAttendance::whyNot($e3U($sola)) === null && !QuestLadder::suspendedIn($sola, QuestMoney::thisWeek()));

/* ── The door is never told about money ───────────────────────────────── */
AvRules::save(['gate.block_overdue_days' => '1'], 'test');
NgvDb::pdo()->prepare("INSERT INTO ngv_charges (member_id, kind, amount, currency, period, reason, note, source, created_by, created_at) VALUES (?, 'fine', 4000, 'NGN', 'old:e3', 'conduct', 'Old fine', 'staff', 0, '2026-01-10 10:00:00')")->execute([$jide]);
$jWhy = (string) GateAttendance::whyNot($e3U($jide));
$jDoor = GateAttendance::resolveRef((string) $jide)['person'] ?? [];
ck('enforcement P3: an overdue fine still keeps them out, and the member is told the amount', str_contains($jWhy, '₦4,000'));
ck('enforcement P3: …but the door hears only that they may not come in', ($jDoor['status'] ?? '') === GateAttendance::DOOR_REFUSED && !str_contains(json_encode($jDoor), '4,000'));
AvRules::save(['gate.block_overdue_days' => '0'], 'test');
NgvDb::pdo()->exec("DELETE FROM ngv_charges WHERE period = 'old:e3'");

/* ── Correcting a mark takes every fine it caused with it ─────────────── */
$in = static fn(string $pid, int $mid, string $day, int $late, string $method): array =>
    ['id' => $pid, 'desk' => 'DESK', 'centre' => 'Egbeda', 'day' => $day, 'at' => $day . 'T07:' . sprintf('%02d', $late) . ':00Z', 'action' => 'in',
     'ref' => (string) $mid, 'name' => 'x', 'kind' => 'member', 'status' => 'late', 'late_minutes' => $late, 'method' => $method, 'operator' => 'desk:Front'];
MemberCards::issue($sola, 'test', 'test');
MemberCards::issue($jide, 'test', 'test');
GateAttendance::report([$in('e3-1', $sola, '2026-11-10', 25, 'pass')]);
ck('enforcement P3: (late on the phone pass: a lateness fine and a no-card fine)', count($e3Fines($sola)) === 2);
ck('enforcement P3: nobody corrects their own mark', !GateAttendance::correctDay($sola, '2026-11-10', 'present', 'I was on time.', $sola)['ok']);
ck('enforcement P3: a correction needs a reason', !GateAttendance::correctDay($sola, '2026-11-10', 'present', '', $ca['id'])['ok']);
ck('enforcement P3: there must be a mark to correct', !GateAttendance::correctDay($sola, '2026-11-11', 'present', 'Scanner fault.', $ca['id'])['ok']);
$fix = GateAttendance::correctDay($sola, '2026-11-10', 'present', 'The scanner clock was 25 minutes fast that morning.', $ca['id']);
$row = $e3->query("SELECT * FROM gate_attendance WHERE member_id = $sola AND day = '2026-11-10'")->fetch(PDO::FETCH_ASSOC);
ck('enforcement P3: corrected to present, the lateness and no-card fines are both voided', $fix['ok'] && $fix['voided'] === 2 && $e3Fines($sola) === []);
ck('enforcement P3: …and the register says present, on time, and why', $row['status'] === 'present' && (int) $row['late_minutes'] === 0 && str_contains((string) $row['note'], 'scanner clock'));
ck('enforcement P3: correcting it again changes nothing', !empty(GateAttendance::correctDay($sola, '2026-11-10', 'present', 'Again, to be sure.', $ca['id'])['already']));

GateAttendance::report([$in('e3-2', $jide, '2026-11-10', 15, 'pass')]);
ck('enforcement P3: (Jide late on the phone pass too)', count($e3Fines($jide)) === 2);
$ex = GateAttendance::excuseDay($jide, '2026-11-10', 'Bus broke down; the driver confirmed it.', $ca['id']);
$jrow = $e3->query("SELECT * FROM gate_attendance WHERE member_id = $jide AND day = '2026-11-10'")->fetch(PDO::FETCH_ASSOC);
ck('enforcement P3: a late day can be excused, and both of its fines go', $ex['ok'] && $jrow['status'] === 'excused' && $e3Fines($jide) === []);

AvRules::save(['gate.late_fine' => '0', 'gate.probation_levels' => 'none'], 'test');
