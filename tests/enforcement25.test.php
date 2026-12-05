<?php
/**
 * tests/enforcement25.test.php — reminders, part 2: deadlines in cases.
 *
 *   • A member had a few days to answer a case, and to appeal one, and
 *     nothing reminded them before the chance closed.
 *   • Inactivity cost a level with no warning while there was time to act.
 *   • The committee was told once when a case arrived (and Super Admins once
 *     when it went stale); nothing reminded them what was still open.
 *
 * Behaviour. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e25 = Database::pdo();
Notifications::ensure(); Sanctions::ensure(); Conduct::ensure(); QuestLadder::ensure(); Prefs::ensure(); GateAttendance::ensure();
$sent25 = [];
$cap25 = static function (array $m) use (&$sent25): bool { $sent25[] = $m; return true; };
Mailer::fakeRoads(['smtp' => $cap25, 'resend' => $cap25, 'relay' => $cap25, 'host' => $cap25]);
$mailWas25 = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_DISABLED=0'); unset($_ENV['AV_MAIL_DISABLED'], $_SERVER['AV_MAIL_DISABLED']);
$u25 = static function (string $name, string $role = 'member') use ($e25): int {
    $e25->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p25.test', 'x', $role, 'active']);
    return (int) $e25->lastInsertId();
};
$b25 = static function (int $id, string $like = '%') use ($e25): int {
    $st = $e25->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?'); $st->execute([$id, $like]); return (int) $st->fetchColumn();
};
$at = static fn(int $secs): string => gmdate('Y-m-d H:i:s', time() + $secs);
$sanction = static function (int $who, array $f) use ($e25, $at): int {
    $row = array_merge(['kind' => 'demotion', 'subject_id' => $who, 'evidence' => 'Missed four sessions in a row.', 'payload' => '{}',
        'status' => 'proposed', 'notice_until' => '', 'answer' => '', 'decided_at' => '', 'appeal_status' => '', 'created_at' => $at(-86400)], $f);
    $e25->prepare('INSERT INTO av_sanctions (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    return (int) $e25->lastInsertId();
};
$conduct = static function (int $who, array $f) use ($e25, $at): int {
    $row = array_merge(['kind' => 'fine', 'mentee_id' => $who, 'mentor_id' => 1, 'mentorship_id' => 1, 'mentor_kind' => 'academy', 'reason' => 'late',
        'title' => 'Late to session', 'amount' => 500, 'occurred_on' => gmdate('Y-m-d'), 'evidence' => 'Arrived forty minutes late.', 'status' => 'proposed',
        'response' => '', 'decided_at' => '', 'created_at' => $at(-86400)], $f);
    $e25->prepare('INSERT INTO conduct_cases (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    return (int) $e25->lastInsertId();
};

/* ── The chance to answer ───────────────────────────────────────────── */
$m1 = $u25('Notice TwentyFive');
$sanction($m1, ['notice_until' => $at(20 * 3600)]);
$far = $u25('Far TwentyFive');
$sanction($far, ['notice_until' => $at(40 * 3600)]);
$done = $u25('Answered TwentyFive');
$sanction($done, ['notice_until' => $at(20 * 3600), 'answer' => 'accepted']);
Nudges::noticeClosing(); Nudges::noticeClosing();
ck('reminders P25: a member is reminded, once, that the chance to answer a sanction closes soon', $b25($m1, 'Your chance to answer closes%') === 1);
ck('reminders P25: …only in the last day, and not once they have answered', $b25($far) === 0 && $b25($done) === 0);
$m2 = $u25('Conduct TwentyFive');
$conduct($m2, ['created_at' => $at(-(Conduct::noticeDays() * 86400 - 20 * 3600))]);
$self = $u25('Self TwentyFive');
$conduct($self, ['created_at' => $at(-(Conduct::noticeDays() - 1) * 86400), 'mentor_kind' => 'self']);
$fresh = $u25('Fresh TwentyFive');
$conduct($fresh, ['created_at' => $at(-3600)]);
foreach (['money', 'learning', 'reading', 'growth', 'events', 'staff'] as $k) Nudges::setPref($m2, $k, false);
Nudges::noticeClosing();
ck('reminders P25: …and for a mentor\'s fine or deduction, near the end of the notice only', $b25($m2, 'Your chance to answer closes%') === 1 && $b25($fresh) === 0);
ck('reminders P25: a self-reported case has nothing to answer', $b25($self) === 0);
ck('reminders P25: deadline reminders are emailed even if the member turned the rest off',
   (function () use ($m2, &$sent25, $e25): bool { $st = $e25->prepare('SELECT email FROM lms_users WHERE id = ?'); $st->execute([$m2]); $em = (string) $st->fetchColumn();
       return count(array_filter($sent25, static fn($x) => str_contains((string) json_encode($x), $em))) === 1; })());

/* ── The chance to appeal ───────────────────────────────────────────── */
$a1 = $u25('Appeal TwentyFive');
$sanction($a1, ['status' => 'confirmed', 'decided_at' => $at(-(Sanctions::appealDays() - 2) * 86400)]);
$early = $u25('Early TwentyFive');
$sanction($early, ['status' => 'confirmed', 'decided_at' => $at(-3600)]);
$appealed = $u25('Appealed TwentyFive');
$sanction($appealed, ['status' => 'confirmed', 'decided_at' => $at(-(Sanctions::appealDays() - 2) * 86400), 'appeal_status' => 'open']);
Nudges::appealClosing(); Nudges::appealClosing();
ck('reminders P25: the last days to appeal a sanction are flagged, once', $b25($a1, 'Last days to appeal%') === 1);
ck('reminders P25: …not the day it was decided, and not once appealed', $b25($early) === 0 && $b25($appealed) === 0);
$a2 = $u25('Conduct Appeal TwentyFive');
$cid = $conduct($a2, ['status' => 'approved', 'decided_at' => $at(-(Conduct::appealDays() - 2) * 86400)]);
$a3 = $u25('Conduct Appealed TwentyFive');
$cid3 = $conduct($a3, ['status' => 'approved', 'decided_at' => $at(-(Conduct::appealDays() - 2) * 86400)]);
$e25->prepare("INSERT INTO conduct_appeals (case_id, member_id, grounds, status, created_at) VALUES (?, ?, 'It was a bus strike.', 'open', ?)")->execute([$cid3, $a3, $at(0)]);
Nudges::appealClosing();
ck('reminders P25: …and for a mentor\'s fine, unless it is already appealed', $b25($a2, 'Last days to appeal%') === 1 && $b25($a3) === 0);

/* ── Inactivity ─────────────────────────────────────────────────────── */
$q = $u25('Quiet TwentyFive');
Levels::set($q, 'A', 'test');
$e25->prepare("INSERT INTO gate_attendance (member_id, day, status, created_at) VALUES (?, ?, 'present', ?)")
    ->execute([$q, gmdate('Y-m-d', time() - (AvRules::int('quest.inactive_days') - 3) * 86400), $at(0)]);
$busy = $u25('Busy TwentyFive');
Levels::set($busy, 'A', 'test');
$e25->prepare("INSERT INTO gate_attendance (member_id, day, status, created_at) VALUES (?, ?, 'present', ?)")->execute([$busy, gmdate('Y-m-d'), $at(0)]);
$gone = $u25('Gone TwentyFive');
Levels::set($gone, 'A', 'test');
Nudges::inactiveWarning(); Nudges::inactiveWarning();
ck('reminders P25: a member already past the limit is not warned (the committee already has it)', $b25($gone) === 0);
ck('reminders P25: a member a week from losing a level for inactivity is warned, once', $b25($q, 'Your level is at risk%') === 1);
ck('reminders P25: …an active member is not', $b25($busy) === 0);
AvRules::save(['quest.demotion_suggestions' => '0'], 'test');
$q2 = $u25('Quiet Off TwentyFive');
Levels::set($q2, 'A', 'test');
$e25->prepare("INSERT INTO gate_attendance (member_id, day, status, created_at) VALUES (?, ?, 'present', ?)")
    ->execute([$q2, gmdate('Y-m-d', time() - (AvRules::int('quest.inactive_days') - 3) * 86400), $at(0)]);
Nudges::inactiveWarning();
ck('reminders P25: with inactivity demotions switched off, nobody is warned', $b25($q2) === 0);
AvRules::reset('quest.demotion_suggestions');

/* ── The committee ──────────────────────────────────────────────────── */
$c1 = $u25('Committee TwentyFive');
$e25->prepare('INSERT INTO compliance_members (user_id, added_by, created_at) VALUES (?, ?, ?)')->execute([$c1, 'test', $at(0)]);
$d = Nudges::decisions();
$labels = array_column($d, 'label');
ck('reminders P25: the committee list counts open appeals and mentor fines', in_array('Sanction appeals waiting to be heard', $labels, true)
   && in_array('Mentor fines and deductions to decide', $labels, true) && in_array('Conduct appeals waiting to be heard', $labels, true));
$readyLabel = 'Sanctions ready to decide (the member has answered or the notice is over)';
$readyCount = static function () use ($readyLabel): int { foreach (Nudges::decisions() as $x) if ($x['label'] === $readyLabel) return $x['count']; return 0; };
$before = $readyCount();
$sanction($u25('Waiting TwentyFive'), ['notice_until' => $at(3 * 86400)]);
$notReadyAdds = $readyCount() - $before;
$sanction($u25('Over TwentyFive'), ['notice_until' => $at(-3600)]);
ck('reminders P25: …and only sanctions that are ready (answered, or notice over)', $before >= 1 && $notReadyAdds === 0 && $readyCount() === $before + 1);
Nudges::decidersWeekly(); Nudges::decidersWeekly();
ck('reminders P25: each committee member gets the list once a week', $b25($c1, '%waiting on the committee') === 1);
Nudges::$nowForTests = time() + 8 * 86400;
Nudges::decidersWeekly();
Nudges::$nowForTests = null;
ck('reminders P25: …and again the next week if it is still open', $b25($c1, '%waiting on the committee') === 2);
ck('reminders P25: the daily run includes the deadline rules',
   array_slice(array_keys(Nudges::cronTick()), 0, 7) === ['dues', 'offlineExpiring', 'staffDigest', 'noticeClosing', 'appealClosing', 'inactiveWarning', 'decidersWeekly']);

Mailer::fakeRoads(null);
putenv($mailWas25 === false ? 'AV_MAIL_DISABLED' : 'AV_MAIL_DISABLED=' . $mailWas25);
