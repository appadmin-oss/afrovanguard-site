<?php
/**
 * tests/memberbreak.test.php — taking a break, and coming back (lib/MemberBreak.php, ADR 0034).
 *
 * Pinned: a member takes a break from today only, open-ended or until a real date at most six
 * months ahead, once at a time, and ends it; both audited. The daily tick: nothing before 75
 * quiet days; the reminder at 75, once per quiet spell; the break at 90, told and audited; an
 * automatic break ends on their next activity, a self break does not.
 */
declare(strict_types=1);

$pdo = Database::pdo();
Notifications::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
MemberBreak::ensure();
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $who) use ($pdo, $sfx): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, role, created_at) VALUES (?,?,'','active','member',?)")
        ->execute(["$who $sfx", strtolower($who) . ".br.$sfx@example.org", gmdate('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
};
$audits = static function (string $action, int $uid) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?');
    $st->execute([$action, 'user:' . $uid]);
    return (int) $st->fetchColumn();
};
$notes = static function (int $uid, string $kind) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND kind = ?');
    $st->execute([$uid, $kind]);
    return (int) $st->fetchColumn();
};
$today = '2026-12-15';
$mailDir = sys_get_temp_dir() . '/avbreak-' . $sfx; @mkdir($mailDir);
$keepCap = getenv('AV_MAIL_CAPTURE_DIR'); $keepOff = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_CAPTURE_DIR=' . $mailDir); putenv('AV_MAIL_DISABLED=1');
$mails = static function (string $who) use ($mailDir, $sfx): int {
    $n = 0; foreach ((array) glob($mailDir . '/*.html') as $f) if (str_contains((string) file_get_contents($f), strtolower($who) . ".br.$sfx@")) $n++; return $n;
};

/* ── by themselves ──────────────────────────────────────────────────────── */
$a = $mk('Ama');
ck('break: nobody signed in takes none (401)', MemberBreak::status(MemberBreak::take(0, '', '', '', $today)) === 401);
foreach (['2026-12-15' => 'today', '2026-11-01' => 'the past', '2027-12-01' => 'more than six months', '2026-02-30' => 'not a date', '15/01/2027' => 'not the format'] as $bad => $why)
    ck("break: an end date of $why is refused", !MemberBreak::take($a, "a@x", $bad, '', $today)['ok']);
$r = MemberBreak::take($a, 'ama@example.org', '2027-01-31', '<b>Exams</b>', $today);
ck('break: a member takes a break until a date', $r['ok'] && MemberBreak::onBreak($a, '2027-01-31') && !MemberBreak::onBreak($a, '2027-02-01'));
ck('break: …from today, not before', !MemberBreak::onBreak($a, '2026-12-14'));
ck('break: …audited', $audits('break_start', $a) === 1);
ck('break: …the note is plain text', (string) $pdo->query('SELECT note FROM member_breaks WHERE user_id = ' . $a)->fetchColumn() === 'Exams');
ck('break: one break at a time', !MemberBreak::take($a, 'ama@example.org', '', '', $today)['ok']);
ck('break: they end it', MemberBreak::end($a, 'ama@example.org', '2026-12-20')['ok'] && !MemberBreak::onBreak($a, '2026-12-20') && MemberBreak::onBreak($a, '2026-12-19'));
ck('break: …audited', $audits('break_end', $a) === 1);
ck('break: nothing to end when not on one', !MemberBreak::end($a, 'ama@example.org', '2026-12-21')['ok']);
$sp = MemberBreak::spans('2026-12-01', '2026-12-31');
ck('break: the span runs from its start to the day before it ended', ($sp[$a][0] ?? null) === ['2026-12-15', '2026-12-19']);
ck('break: covers() reads the span', MemberBreak::covers($sp, $a, '2026-12-19') && !MemberBreak::covers($sp, $a, '2026-12-20'));

/* ── the daily tick ─────────────────────────────────────────────────────── */
$q74 = $mk('Quiet74'); $q75 = $mk('Quiet75'); $q90 = $mk('Quiet90'); $self = $mk('Selfie');
$ago = static fn(int $d) => date('Y-m-d', strtotime($today . " -$d days"));
MemberBreak::take($self, 'selfie@example.org', '', '', $ago(1));
$r = MemberBreak::tick($today, [$q74 => $ago(74), $q75 => $ago(75), $q90 => $ago(90), $self => $ago(0)]);
ck('break: nothing at 74 quiet days', $notes($q74, 'break_warning') === 0 && !MemberBreak::onBreak($q74, $today));
ck('break: the reminder at 75', $notes($q75, 'break_warning') === 1 && !MemberBreak::onBreak($q75, $today));
ck('break: the break at 90, automatic, and they are told', MemberBreak::onBreak($q90, $today) && MemberBreak::current($q90, $today)['source'] === 'auto' && $notes($q90, 'break_started') === 1);
ck('break: …audited', $audits('break_start', $q90) === 1);
ck('break: the counts', $r['warned'] === 1 && $r['paused'] === 1);
ck('break: activity does not end a break they chose', MemberBreak::onBreak($self, $today));
MemberBreak::tick('2026-12-16', [$q75 => $ago(75)]);   // the next day, the same last activity
ck('break: the reminder goes once per quiet spell, in the portal and by email', $notes($q75, 'break_warning') === 1 && $mails('Quiet75') === 1);
MemberBreak::tick($today, [$q90 => $ago(95)]);
ck('break: still quiet, still on a break, not told twice', MemberBreak::onBreak($q90, $today) && $notes($q90, 'break_started') === 1 && $audits('break_start', $q90) === 1);
$r = MemberBreak::tick('2026-12-16', [$q90 => '2026-12-16']);
ck('break: an automatic break ends on their next activity', $r['returned'] === 1 && !MemberBreak::onBreak($q90, '2026-12-16'));
ck('break: …audited', $audits('break_end', $q90) === 1);
foreach ((array) glob($mailDir . '/*.html') as $f) @unlink($f); @rmdir($mailDir);
$keepCap === false ? putenv('AV_MAIL_CAPTURE_DIR') : putenv('AV_MAIL_CAPTURE_DIR=' . $keepCap);
$keepOff === false ? putenv('AV_MAIL_DISABLED') : putenv('AV_MAIL_DISABLED=' . $keepOff);
