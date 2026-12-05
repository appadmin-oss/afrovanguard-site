<?php
/**
 * tests/enforcement13.test.php — audit fixes, batch 6 (the lower findings).
 *
 *   • A lower level set at the member desk took effect at once, with no notice
 *     to the member and no chance to answer. Now it raises a demotion case; a
 *     raise still applies, and the member is told.
 *   • Somebody on the register could count or close a held gate day, and so
 *     decide their own attendance and fine.
 *   • The guardian lookup read only the latest application, so a
 *     re-application without a date of birth, or before the guardian
 *     confirmed again, stopped a child's parent being told.
 *   (The fine-review race — two requests at once — keeps the first; it cannot
 *   be raced from a single-threaded test.)
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e13 = Database::pdo();
Sanctions::ensure(); GateAttendance::ensure();
$e13User = static function (string $name, string $role = 'member') use ($e13): int {
    $e13->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p13.test', 'x', $role, 'active']);
    return (int) $e13->lastInsertId();
};
$e13Told = static function (int $id, string $like) use ($e13): bool {
    $st = $e13->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$id, $like]);
    return (int) $st->fetchColumn() > 0;
};
$admin = $e13User('Admin Thirteen', 'superadmin');

/* ── The desk raises a demotion; it does not apply one ───────────────── */
$lv = $e13User('Level Member');
Levels::set($lv, 'B', 'test');
$r = MemberRoster::update($lv, ['level' => 'O', 'reason' => 'Missed every session in November.'], 'desk@p13.test', ['self_id' => $admin]);
$case = array_values(array_filter(Sanctions::forMember($lv), static fn($c) => $c['kind'] === 'demotion'));
ck('enforcement P13: a lower level at the desk does not move the level', Levels::of($lv) === 'B');
ck('enforcement P13: …it raises a demotion case, which the member is told of and can answer', count($case) === 1 && $case[0]['status'] === 'proposed'
   && ($case[0]['payload']['to'] ?? '') === 'O' && $e13Told($lv, 'Something has been raised about you%'));
MemberRoster::update($lv, ['level' => 'C'], 'desk@p13.test', ['self_id' => $admin]);
ck('enforcement P13: a higher level applies, and the member is told', Levels::of($lv) === 'C' && $e13Told($lv, 'Your level is now C%'));

/* ── Nobody on the register decides a held day ───────────────────────── */
$day = '2026-11-28';
$e13->prepare('DELETE FROM gate_held_days WHERE day = ?')->execute([$day]);
$e13->prepare("INSERT INTO gate_held_days (day, expected, seen, status) VALUES (?, 10, 1, 'held')")->execute([$day]);
$onReg = $e13User('On The Register', 'coordinator');
NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, 'R', 'r@p13.test', 'active', '2026-01-05', '2026-01-05', '2026-01-05')")->execute([$onReg]);
ck('enforcement P13: somebody on the register cannot close a held day', empty(GateAttendance::decideHeldDay($day, 'close', 'The scanner was down all morning.', $onReg)['ok'])
   && (string) $e13->query("SELECT status FROM gate_held_days WHERE day = '$day'")->fetchColumn() === 'held');
ck('enforcement P13: somebody else can', !empty(GateAttendance::decideHeldDay($day, 'close', 'The scanner was down all morning.', $admin)['ok']));

/* ── Every application counts for a guardian ─────────────────────────── */
$kid = $e13User('Re Applicant');
$dob = date('Y-m-d', strtotime('-15 years'));
NgvDb::pdo()->prepare("INSERT INTO ngv_applications (name, email, dob, member_id, status, created_at, guardian_email, guardian_confirmed_at) VALUES (?,?,?,?,?,?,?,?)")
    ->execute(['Re Applicant', 'kid13@p13.test', $dob, $kid, 'enrolled', '2026-01-01', 'mum13@p13.test', '2026-01-02 10:00:00']);
NgvDb::pdo()->prepare("INSERT INTO ngv_applications (name, email, dob, member_id, status, created_at) VALUES (?,?,?,?,?,?)")
    ->execute(['Re Applicant', 'kid13@p13.test', '', $kid, 'submitted', '2026-11-01']);
ck('enforcement P13: a later application without a date of birth or guardian does not stop the parent being told', Guardians::emailsFor($kid) === ['mum13@p13.test']);
