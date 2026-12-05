<?php
/**
 * tests/enforcement14.test.php — fairness audit, batch A.
 *
 *   • A suspended account cannot sign in, so a suspended member could neither
 *     answer the case that suspended them nor appeal it. Its notice now carries
 *     a link to that one case (case.php) that answers and appeals it.
 *   • The sweep fined, as absent, members the gate had turned away, and
 *     members suspended and told to stay away.
 *   • Every member at level O counted as on probation by default, and paid
 *     the probation late fine without any case. The default is now none.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e14 = Database::pdo();
Sanctions::ensure(); Conduct::ensure(); GateAttendance::ensure(); QuestMoney::ensure();
$e14User = static function (string $name, string $role = 'member') use ($e14): int {
    $e14->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p14.test', 'x', $role, 'active']);
    return (int) $e14->lastInsertId();
};
$e14Enrol = static function (int $id): void {
    NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', '2026-01-05', '2026-01-05', '2026-01-05')")
        ->execute([$id, 'P' . $id, 'p' . $id . '@p14.test']);
};
$e14Email = static function (int $id) use ($e14): string {
    $st = $e14->prepare('SELECT email FROM lms_users WHERE id = ?'); $st->execute([$id]); return (string) $st->fetchColumn();
};
$admin = $e14User('Admin Fourteen', 'superadmin');
$judge = $e14User('Judge Fourteen', 'superadmin');

$sent = [];
$cap = static function (array $m) use (&$sent): bool { $sent[] = $m; return true; };
$mailWas = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_DISABLED=0');
Mailer::fakeRoads(['smtp' => $cap, 'resend' => $cap, 'relay' => $cap, 'host' => $cap]);
$to = static function (string $addr) use (&$sent): array {
    return array_values(array_filter($sent, static fn($m) => str_contains(strtolower(json_encode($m['to'] ?? '')), strtolower($addr))));
};
$link = static function (array $msgs): array {
    return preg_match('/case\.php\?c=(\d+)&(?:amp;)?t=([a-f0-9]{40})/', stripslashes(json_encode($msgs, JSON_UNESCAPED_SLASHES)), $m) ? [(int) $m[1], $m[2]] : [0, ''];
};

/* ── A suspended member can still answer and appeal ──────────────────── */
$sus = $e14User('Barred Fourteen');
$sent = [];
MemberRoster::update($sus, ['status' => 'suspended', 'reason' => 'Threatened another member at the gate on Monday.'], 'desk@p14.test', ['self_id' => $admin]);
$case = array_values(array_filter(Sanctions::forMember($sus), static fn($c) => $c['kind'] === 'account_suspension'))[0] ?? null;
[$cid, $tok] = $link($to($e14Email($sus)));
ck('enforcement P14: a suspended member cannot sign in', empty(LmsAuth::login($e14Email($sus), 'x')['ok']));
ck('enforcement P14: …so the notice of their suspension carries a link to the case', $case && $cid === (int) $case['id'] && $tok !== '');
ck('enforcement P14: …which opens that case', Sanctions::byLink($cid, $tok) !== null);
ck('enforcement P14: …and no other, with a wrong token or none', Sanctions::byLink($cid, str_repeat('a', 40)) === null && Sanctions::byLink($cid, '') === null
   && Sanctions::byLink($cid + 1, $tok) === null);
ck('enforcement P14: only the hash of the token is kept', !str_contains(json_encode(Sanctions::get($cid)), $tok));
$page = render_page(AV_ROOT . '/case.php', ['c' => (string) $cid, 't' => $tok]);
ck('enforcement P14: the page shows the case and a way to answer it', str_contains($page, 'Threatened another member') && str_contains($page, 'Send my side'));
ck('enforcement P14: a wrong link shows nothing of the case', !str_contains(render_page(AV_ROOT . '/case.php', ['c' => (string) $cid, 't' => str_repeat('b', 40)]), 'Threatened'));
ck('enforcement P14: the guardian or support copy never carries the link', count(array_filter($sent, static fn($m) => !str_contains(strtolower(json_encode($m['to'] ?? '')), strtolower($e14Email($sus)))
   && str_contains(stripslashes(json_encode($m)), 'case.php'))) === 0);

/* The member answers through the link (as case.php does) and, once confirmed, appeals. */
ck('enforcement P14: they can give their side', !empty(Sanctions::respond((int) $case['subject_id'], $cid, 'contested', 'I raised my voice; I threatened nobody.')['ok']));
Sanctions::$nowForTests = time() + (Sanctions::noticeDays() + 1) * 86400;
$sent = [];
$e14->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$judge, 'test', gmdate('Y-m-d H:i:s')]);
$d = Sanctions::decide($cid, ['id' => $judge, 'email' => 'judge@p14.test'], 'confirm', 'Two witnesses heard the threat.');
[$cid2, $tok2] = $link($to($e14Email($sus)));
ck('enforcement P14: the confirmation, still suspended, carries a fresh link', !empty($d['ok']) && $cid2 === $cid && $tok2 !== '' && $tok2 !== $tok);
ck('enforcement P14: …which replaces the earlier one', Sanctions::byLink($cid, $tok) === null && Sanctions::byLink($cid, $tok2) !== null);
ck('enforcement P14: the page offers the appeal', str_contains(render_page(AV_ROOT . '/case.php', ['c' => (string) $cid, 't' => $tok2]), 'Appeal'));
ck('enforcement P14: …and they can appeal', !empty(Sanctions::appeal($sus, $cid, 'The witnesses were the other party’s friends; nobody else heard it.')['ok']));
Sanctions::$nowForTests = time() + (Sanctions::noticeDays() + Sanctions::appealDays() + 30) * 86400;
$e14->prepare("UPDATE av_sanctions SET appeal_status = 'upheld' WHERE id = ?")->execute([$cid]);
ck('enforcement P14: once nothing is left to do, the link stops working', Sanctions::byLink($cid, $tok2) === null);
Sanctions::$nowForTests = null;

/* An active member's notice sends them to the portal, with no link. */
$act = $e14User('Active Fourteen');
$sent = [];
Sanctions::propose('demotion', $act, 'Missed every session in November without a word.', $admin, ['payload' => ['from' => 'B', 'to' => 'O']]);
ck('enforcement P14: a member who can sign in gets no link', $link($to($e14Email($act)))[1] === '' && count($to($e14Email($act))) === 1);

/* ── The gate turned them away: not fined as absent ──────────────────── */
AvRules::save(['gate.absent_fine' => '2000', 'gate.block_overdue_days' => '14', 'gate.programme_days' => 'mon,tue,wed,thu,fri'], 'test');
$day = '2026-11-23';   // a Monday
$markDay = new ReflectionMethod('GateAttendance', 'markDay'); $markDay->setAccessible(true);
$fineAbsent = new ReflectionMethod('GateAttendance', 'fineAbsent'); $fineAbsent->setAccessible(true);
$absentFines = static function (int $id) use ($day): int {
    return count(array_filter(NgvLedger::charges($id), static fn($c) => (string) $c['kind'] === 'fine' && str_contains((string) ($c['period'] ?? ''), 'absent:' . $day)));
};

$owes = $e14User('Owes Fourteen'); $e14Enrol($owes);
$fid = NgvLedger::postCharge($owes, 'fine', 5000, 'old:' . $owes, ['reason' => 'late', 'note' => 'Late', 'source' => 'accrual']);
NgvDb::pdo()->prepare('UPDATE ngv_charges SET created_at = ? WHERE id = ?')->execute(['2026-09-01 10:00:00', $fid]);
GateAttendance::$todayForTests = $day;
$r = GateAttendance::resolveRef((string) $owes);
ck('enforcement P14: the gate turns back a member with an overdue fine', $r['ok'] && $r['person']['status'] === GateAttendance::DOOR_REFUSED);
ck('enforcement P14: …and writes down that it did', GateAttendance::refusedOn($owes, $day));
$stay = $e14User('Stayed Home Fourteen'); $e14Enrol($stay);
$markDay->invoke(null, $day, [$owes, $stay]);
ck('enforcement P14: a member turned back is not fined for the absence', $absentFines($owes) === 0);
ck('enforcement P14: …the day says why', str_contains((string) $e14->query("SELECT note FROM gate_attendance WHERE member_id = $owes AND day = '$day'")->fetchColumn(), 'Not admitted'));
ck('enforcement P14: a member who simply stayed away still is', $absentFines($stay) === 1);
$fineAbsent->invoke(null, $owes, $day);
ck('enforcement P14: …nor later, when an excuse for that day is declined', $absentFines($owes) === 0);
ck('enforcement P14: a name search is not a refusal', (function () use ($e14User, $e14Enrol, $day) {
    $q = $e14User('Searched Zebedee Fourteen'); $e14Enrol($q);
    GateAttendance::search('Zebedee');
    return !GateAttendance::refusedOn($q, $day);
})());

/* Suspended: told to stay away, so the day is not an absence at all. */
$susp = $e14User('Away Fourteen'); $e14Enrol($susp);
$e14->prepare("UPDATE lms_users SET status = 'suspended' WHERE id = ?")->execute([$susp]);
$quest = $e14User('Quest Benched Fourteen'); $e14Enrol($quest);
$e14->prepare("INSERT INTO quest_suggestions (member_id, kind, source, reason, status, month, created_at) VALUES (?, 'suspension', 'test:p14', 'Test', 'accepted', ?, ?)")->execute([$quest, QuestMoney::weekOf($day), gmdate('Y-m-d H:i:s')]);
$markDay->invoke(null, $day, [$susp, $quest]);
$st = static fn(int $id): string => (string) $e14->query("SELECT status FROM gate_attendance WHERE member_id = $id AND day = '$day'")->fetchColumn();
ck('enforcement P14: a suspended account is not marked absent or fined', $st($susp) === 'excused' && $absentFines($susp) === 0);
ck('enforcement P14: nor is a member suspended from the Quest that week', $st($quest) === 'excused' && $absentFines($quest) === 0);
GateAttendance::$todayForTests = null;

/* ── Nobody is on probation for being new ────────────────────────────── */
AvRules::save(['gate.probation_levels' => ''], 'test');
$new = $e14User('New Fourteen'); $e14Enrol($new);
ck('enforcement P14: the default is that no level is on probation', GateAttendance::probationLevels() === []);
ck('enforcement P14: a member at level O is not on probation without a case', Levels::of($new) === 'O' && GateAttendance::probationWhy($new) === null);
AvRules::save(['gate.probation_levels' => 'O'], 'test');
ck('enforcement P14: an administrator can still choose a level', GateAttendance::probationWhy($new) !== null);
AvRules::save(['gate.probation_levels' => 'none', 'gate.absent_fine' => '0', 'gate.block_overdue_days' => '0'], 'test');

Mailer::fakeRoads(null);
if ($mailWas === false) putenv('AV_MAIL_DISABLED'); else { putenv('AV_MAIL_DISABLED=' . $mailWas); $_ENV['AV_MAIL_DISABLED'] = $mailWas; }
