<?php
/**
 * tests/ngvclock.test.php — the NGV programme clock, leave on agreed terms,
 * academic leave, and the registration fixes (batch N1–N4).
 *
 *   • Twelve months ON the programme: time suspended, paused, withdrawn or
 *     away without word for weeks does not count, and the end moves out.
 *   • Approved leave counts on the terms agreed when it was approved: within a
 *     yearly allowance per kind, all of it (an agreed exception), or none.
 *   • A suspension overturned or rejected costs no time. Leave never forgives
 *     a suspension.
 *   • Completion follows the real end, and the vanguard is told.
 *   • A returning vanguard starts a new year; a second form while invited
 *     files nothing new; the CACENTRE intern details are stored.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once __DIR__ . '/_ngvdesk.php';

$ck = Database::pdo();
$nv = NgvDb::pdo();
GateAttendance::ensure(); Sanctions::ensure(); MemberRoster::ensure();
$ck->exec("DELETE FROM gate_attendance WHERE member_id IN (SELECT id FROM lms_users WHERE email LIKE '%@clk.test')");
$ck->exec("DELETE FROM gate_excuses WHERE member_id IN (SELECT id FROM lms_users WHERE email LIKE '%@clk.test')");
$ck->exec("DELETE FROM av_sanctions WHERE subject_id IN (SELECT id FROM lms_users WHERE email LIKE '%@clk.test')");
$nv->exec("DELETE FROM ngv_bookings WHERE application_id IN (SELECT id FROM ngv_applications WHERE email LIKE '%@clk.test')");
$nv->exec("DELETE FROM ngv_applications WHERE email LIKE '%@clk.test'");

$today = function_exists('av_today_tz') ? av_today_tz() : gmdate('Y-m-d');
$D = static fn(int $n): string => NgvClock::addDays($today, $n);
$mk = static function (string $name, string $email, int $startAgo) use ($ck, $nv, $D): array {
    $id = (int) MemberRoster::create(['name' => $name, 'email' => $email], 'tester')['id'];
    $nv->prepare('DELETE FROM ngv_status_log WHERE member_id = ?')->execute([$id]);
    $nv->prepare('DELETE FROM ngv_participants WHERE member_id = ?')->execute([$id]);
    NgvMember::ensureParticipant($id, ['name' => $name, 'email' => $email]);
    NgvMember::setAdmin($id, ['status' => 'active', 'start_date' => $D(-$startAgo)]);
    $nv->prepare('DELETE FROM ngv_status_log WHERE member_id = ?')->execute([$id]);
    $nv->prepare('INSERT INTO ngv_status_log (member_id, status, since, created_at) VALUES (?, ?, ?, ?)')->execute([$id, 'active', $D(-$startAgo), gmdate('Y-m-d H:i:s')]);
    return NgvMember::participant($id);
};
$log = static fn(int $id, string $st, string $since) => $nv->prepare('INSERT INTO ngv_status_log (member_id, status, since, created_at) VALUES (?, ?, ?, ?)')->execute([$id, $st, $since, gmdate('Y-m-d H:i:s')]);
$leave = static function (int $id, string $from, string $to, string $kind, string $terms, string $status = 'approved') use ($ck): void {
    $key = 'lv' . bin2hex(random_bytes(6));
    for ($d = $from; $d <= $to; $d = NgvClock::addDays($d, 1))
        $ck->prepare('INSERT INTO gate_excuses (member_id, day, reason, status, created_at, leave_key, kind, terms) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute([$id, $d, 'test', $status, gmdate('Y-m-d H:i:s'), $key, $kind, $terms]);
};
$absent = static function (int $id, string $from, int $n, string $status = 'absent', string $note = '') use ($ck): void {
    for ($i = 0, $d = $from; $i < $n; $i++, $d = NgvClock::addDays($d, 1))
        $ck->prepare('INSERT INTO gate_attendance (member_id, day, status, note, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)')->execute([$id, $d, $status, $note, '', '']);
};

/* ── The plain year ─────────────────────────────────────────────────── */
$p = $mk('Ada Clock', 'ada@clk.test', 100);
$r = NgvClock::reading($p);
ck('clock: with no time away, the end is the standard year', $r['end'] === $r['standardEnd'] && $r['awayDays'] === 0 && $r['standardEnd'] === NgvMember::programmeEnd($p));
ck('clock: …and the days served are the days since the start', $r['served'] === 100 && $r['required'] >= 365 && $r['percent'] === (int) floor(100 * 100 / $r['required']));
ck('clock: programmeWindow says the same, and keeps its old keys', ($w = NgvMember::programmeWindow($p))['end'] === $r['end'] && isset($w['daysLeft'], $w['monthsIn'], $w['extended'], $w['elapsed']) && !$w['extended']);

/* ── Paused: the end moves out ──────────────────────────────────────── */
$p = $mk('Bola Pause', 'bola@clk.test', 100);
$log((int) $p['member_id'], 'paused', $D(-60)); $log((int) $p['member_id'], 'active', $D(-50));
$r = NgvClock::reading($p);
ck('clock: ten days paused move the end out by ten', NgvClock::daysFrom($r['standardEnd'], $r['end']) === 10 && ($r['away']['paused'] ?? 0) === 10 && $r['served'] === 90);
ck('clock: the console marks it extended, without calling it an override', ($w = NgvMember::programmeWindow($p))['extended'] && !$w['override']);
ck('clock: the reason reads plainly', NgvClock::reasonText($r['away']) === 'Paused: 10 days');

/* ── Suspended at the desk: both ends logged, time does not count ──── */
$p = $mk('Chi Suspend', 'chi@clk.test', 100);
$cid = (int) $p['member_id'];
MemberRoster::update($cid, ['status' => 'suspended', 'reason' => 'test'], 'tester');
$st = $nv->prepare('SELECT status FROM ngv_status_log WHERE member_id = ? ORDER BY id DESC LIMIT 1'); $st->execute([$cid]);
ck('clock: suspending a vanguard at the member desk logs it on the NGV clock', $st->fetchColumn() === 'suspended');
MemberRoster::update($cid, ['status' => 'active'], 'tester');
$st->execute([$cid]);
ck('clock: …and reactivating resumes their NGV status', $st->fetchColumn() === 'active');
/* As if it had been three weeks ago, for a week. */
$nv->prepare('DELETE FROM ngv_status_log WHERE member_id = ? AND since = ?')->execute([$cid, $today]);
$log($cid, 'suspended', $D(-21)); $log($cid, 'active', $D(-14));
$r = NgvClock::reading(NgvMember::participant($cid));
ck('clock: a week suspended is a week added', ($r['away']['suspended'] ?? 0) === 7 && NgvClock::daysFrom($r['standardEnd'], $r['end']) === 7);
/* The interim case raised by the desk is later rejected: the suspension was never deserved. */
$ck->prepare("UPDATE av_sanctions SET status = 'rejected', created_at = ?, decided_at = ? WHERE subject_id = ? AND kind = 'account_suspension'")
   ->execute([$D(-21) . ' 09:00:00', $D(-14) . ' 09:00:00', $cid]);
$r = NgvClock::reading(NgvMember::participant($cid));
ck('clock: a suspension the committee rejected costs them no time', ($r['away']['suspended'] ?? 0) === 0 && $r['end'] === $r['standardEnd']);
$ck->prepare("UPDATE av_sanctions SET status = 'confirmed', appeal_status = 'overturned', heard_at = ?, decided_at = ? WHERE subject_id = ? AND kind = 'account_suspension'")
   ->execute([$D(-14) . ' 09:00:00', $D(-21) . ' 09:00:00', $cid]);
ck('clock: …nor does one overturned on appeal', (NgvClock::reading(NgvMember::participant($cid))['away']['suspended'] ?? 0) === 0);
$ck->prepare("UPDATE av_sanctions SET status = 'confirmed', appeal_status = '' WHERE subject_id = ? AND kind = 'account_suspension'")->execute([$cid]);
ck('clock: a confirmed one does', (NgvClock::reading(NgvMember::participant($cid))['away']['suspended'] ?? 0) === 7);

/* A suspension that pre-dates the log, on an account still suspended. */
$p = $mk('Dayo Old', 'dayo@clk.test', 100);
$did = (int) $p['member_id'];
$ck->prepare("INSERT INTO av_sanctions (kind, subject_id, evidence, interim, status, created_at, decided_at) VALUES ('account_suspension', ?, 'x', 0, 'confirmed', ?, ?)")
   ->execute([$did, $D(-30) . ' 09:00:00', $D(-30) . ' 10:00:00']);
$ck->prepare("UPDATE lms_users SET status = 'suspended' WHERE id = ?")->execute([$did]);
$r = NgvClock::reading($p);
ck('clock: a confirmed suspension on an account still suspended runs to today, and they read as suspended', ($r['away']['suspended'] ?? 0) === 30 && $r['now'] === 'suspended');
$ck->prepare("UPDATE lms_users SET status = 'active' WHERE id = ?")->execute([$did]);

/* ── The register: a Quest week; a long disappearance; a missed day ── */
$p = $mk('Efe Quest', 'efe@clk.test', 100);
$eid = (int) $p['member_id'];
$absent($eid, $D(-40), 1, 'excused', 'Suspended from the Quest — not counted');
$r = NgvClock::reading($p);
ck('clock: a Quest suspension is its whole week, Monday to Sunday', ($r['away']['suspended'] ?? 0) === 7);
$p = $mk('Femi Gone', 'femi@clk.test', 100);
$fid = (int) $p['member_id'];
$absent($fid, $D(-80), 3);
$absent($fid, $D(-50), 15);
$r = NgvClock::reading($p);
ck('clock: a few missed days are the register\'s business, not the clock\'s; weeks away without word are time off', ($r['away']['absent'] ?? 0) === 15);
ck('clock: …and the end moves by them', NgvClock::daysFrom($r['standardEnd'], $r['end']) === 15);
/* Approved leave over part of that run, within the allowance, forgives those days. */
$leave($fid, $D(-50), $D(-46), 'medical', 'allowance');
$r = NgvClock::reading(NgvMember::participant($fid));
ck('clock: counted leave forgives days that would have been away without word', ($r['away']['absent'] ?? 0) === 10 && $r['leaveCounted'] === 5);

/* ── Leave on its agreed terms ──────────────────────────────────────── */
$p = $mk('Gbenga Leave', 'gbenga@clk.test', 100);
$gid = (int) $p['member_id'];
$leave($gid, $D(-60), $D(-46), 'personal', 'allowance');   // 15 days
$r = NgvClock::reading($p);
ck('clock: personal leave counts up to the allowance (10 days); the rest is added', $r['leaveCounted'] === 10 && ($r['away']['leave'] ?? 0) === 5 && NgvClock::daysFrom($r['standardEnd'], $r['end']) === 5);
ck('clock: what is left of the allowance this year', NgvClock::allowanceLeft($p)['personal'] === 0 && NgvClock::allowanceLeft($p)['academic'] === 28);
$ck->prepare("UPDATE gate_excuses SET terms = 'all' WHERE member_id = ?")->execute([$gid]);
$r = NgvClock::reading($p);
ck('clock: agreed to count in full: nothing is added', $r['leaveCounted'] === 15 && $r['end'] === $r['standardEnd']);
$ck->prepare("UPDATE gate_excuses SET terms = 'none' WHERE member_id = ?")->execute([$gid]);
$r = NgvClock::reading($p);
ck('clock: place held: all of it is added', $r['leaveCounted'] === 0 && NgvClock::daysFrom($r['standardEnd'], $r['end']) === 15);
$ck->prepare("UPDATE gate_excuses SET status = 'declined' WHERE member_id = ?")->execute([$gid]);
ck('clock: declined leave is not leave', NgvClock::reading($p)['leaveCounted'] === 0);

/* Academic leave: long, planned ahead, a bigger allowance. */
$p = $mk('Hauwa Exams', 'hauwa@clk.test', 100);
$hid = (int) $p['member_id'];
$leave($hid, $D(10), $D(49), 'academic', 'allowance');   // 40 days, all in the future
$r = NgvClock::reading($p);
ck('clock: approved academic leave already moves the projected end — 28 count, 12 added', NgvClock::daysFrom($r['standardEnd'], $r['end']) === 12 && $r['awayDays'] === 0);
ck('clock: and nothing of it is "away" yet, so served is unchanged', $r['served'] === 100);
$r = NgvClock::reading($p, $D(20));
ck('clock: on the leave, they read as on leave', $r['now'] === 'leave' && NgvClock::kindOf((array) $r['leave']) === 'academic');

/* Leave never forgives a suspension. */
$p = $mk('Ike Both', 'ike@clk.test', 100);
$iid = (int) $p['member_id'];
$log($iid, 'suspended', $D(-30)); $log($iid, 'active', $D(-25));
$leave($iid, $D(-30), $D(-21), 'personal', 'all');
$r = NgvClock::reading($p);
ck('clock: leave on suspended days is moot — those days stay suspended; the rest counts', ($r['away']['suspended'] ?? 0) === 5 && $r['leaveCounted'] === 5 && NgvClock::daysFrom($r['standardEnd'], $r['end']) === 5);

/* A staff-set end date is the end. */
NgvMember::setAdmin($iid, ['end_date' => $D(400)]);
$r = NgvClock::reading(NgvMember::participant($iid));
ck('clock: an end date set by staff overrides the clock', $r['end'] === $D(400) && $r['override']);

/* ── What approving would do ────────────────────────────────────────── */
$p = $mk('Jide Preview', 'jide@clk.test', 50);
$pv = NgvClock::preview($p, ['from' => $D(5), 'to' => $D(19), 'kind' => 'personal']);
ck('clock: the person deciding sees each set of terms\' effect', $pv['days'] === 15 && $pv['terms']['allowance']['added'] === 5 && $pv['terms']['allowance']['counted'] === 10
   && $pv['terms']['all']['added'] === 0 && $pv['terms']['none']['added'] === 15 && $pv['before'] === NgvClock::reading($p)['end']);

/* ── Asking for leave, and deciding it ──────────────────────────────── */
$p = $mk('Kunle Ask', 'kunle@clk.test', 50);
$kid = (int) $p['member_id'];
$ra = GateAttendance::requestLeave($kid, $D(30), $D(129), 'Second semester', 'academic');
ck('clock: academic leave needs the school named', empty($ra['ok']) && ($ra['code'] ?? '') === 'institution');
$ra = GateAttendance::requestLeave($kid, $D(30), $D(129), 'Second semester', 'academic', ['institution' => 'UNILAG', 'evidence' => 'Timetable']);
ck('clock: a hundred days of academic leave may be asked for, planned months ahead', !empty($ra['ok']) && $ra['days'] === 100 && $ra['kind'] === 'academic');
ck('clock: …stored with its kind, school and proof', ($row = $ck->query("SELECT kind, institution, evidence FROM gate_excuses WHERE member_id = {$kid} LIMIT 1")->fetch(PDO::FETCH_ASSOC))
   && $row['kind'] === 'academic' && $row['institution'] === 'UNILAG' && $row['evidence'] === 'Timetable');
ck('clock: personal leave of forty days is too long for the form', ($x = GateAttendance::requestLeave($kid, $D(-12), $D(27), 'Travel', 'personal')) && empty($x['ok']) && ($x['code'] ?? '') === 'too_long');
ck('clock: personal leave five months ahead is too far ahead', empty(GateAttendance::requestLeave($kid, $D(150), $D(152), 'Travel', 'personal')['ok']));
ck('clock: an unknown kind is personal', ($x = GateAttendance::requestLeave($kid, $D(2), $D(3), 'Wedding', 'holiday')) && !empty($x['ok']) && $x['kind'] === 'personal');
$first = (int) $ck->query("SELECT id FROM gate_excuses WHERE member_id = {$kid} AND kind = 'academic' ORDER BY day LIMIT 1")->fetchColumn();
$staff = (int) MemberRoster::create(['name' => 'Office Clock', 'email' => 'office@clk.test'], 'tester')['id'];
$x = GateAttendance::decideExcuse($first, true, 'Good luck', $staff, 'all', '');
ck('clock: counting all of it is an exception, and needs what was agreed written down', empty($x['ok']) && ($x['code'] ?? '') === 'terms_note');
$x = GateAttendance::decideExcuse($first, true, 'Good luck', $staff, 'allowance');
ck('clock: approved within the allowance, the whole leave at once, with the new end given', !empty($x['ok']) && $x['days'] === 100
   && $x['programme_end'] === NgvClock::reading(NgvMember::participant($kid))['end']
   && (int) $ck->query("SELECT COUNT(*) FROM gate_excuses WHERE member_id = {$kid} AND kind = 'academic' AND status = 'approved' AND terms = 'allowance'")->fetchColumn() === 100);
ck('clock: 28 of the 100 count; the end moves out by 72', NgvClock::daysFrom(NgvClock::reading(NgvMember::participant($kid))['standardEnd'], NgvClock::reading(NgvMember::participant($kid))['end']) === 72);

/* ── Completion follows the real end ────────────────────────────────── */
$p = $mk('Lola Done', 'lola@clk.test', 380);
$q = $mk('Musa Later', 'musa@clk.test', 380);
$log((int) $q['member_id'], 'paused', $D(-200)); $log((int) $q['member_id'], 'active', $D(-170));
$cdone = NgvMember::completeElapsed();
ck('clock: somebody whose twelve months on the programme are up is completed', in_array((int) $p['member_id'], $cdone['members'], true)
   && NgvMember::participant((int) $p['member_id'])['status'] === 'completed');
ck('clock: somebody with a month paused is not — their year runs on', !in_array((int) $q['member_id'], $cdone['members'], true)
   && NgvMember::participant((int) $q['member_id'])['status'] === 'active' && NgvMember::programmeWindow(NgvMember::participant((int) $q['member_id']))['daysLeft'] === 15);
$r = NgvClock::reading(NgvMember::participant((int) $p['member_id']));
ck('clock: we know when it was completed, and it reads complete', $r['completedOn'] === NgvMember::programmeEnd($p) && $r['percent'] === 100 && $r['now'] === 'completed');
$st = $ck->prepare("SELECT title FROM user_notifications WHERE user_id = ? ORDER BY id DESC LIMIT 1");
try { $st->execute([(int) $p['member_id']]); $t = (string) $st->fetchColumn(); } catch (Throwable $e) { $t = ''; }
ck('clock: …and they are told', $t === 'You have completed NextGen Vanguard');

/* ── Registration ───────────────────────────────────────────────────── */
$yrs = static fn(int $n) => ((int) date('Y') - $n) . '-01-15';
$base = ['name' => 'Ngozi Again', 'email' => 'ngozi@clk.test', 'dob' => $yrs(20), 'centre' => 'Test Hall', 'understood' => true, 'consent' => true,
         'g_name' => 'Mr Boss', 'g_relationship' => 'employer', 'g_phone' => '08030000000', 'g_email' => 'boss@clk.test',
         'ec_name' => 'Mama Ngozi', 'ec_phone' => '08039999999', 'ec_relation' => 'Mother', 'institution' => 'YabaTech', 'course' => 'Computer Science',
         'study_level' => 'HND', 'consent_version' => NgvRegistration::CONSENT_VERSION];
$a1 = NgvMember::submitApplication($base);
$app = NgvMember::application($a1);
ck('reg: the emergency contact, studies and notice version are stored, as on the CACENTRE intern form',
   !NgvMember::$repeat && $app['ec_name'] === 'Mama Ngozi' && $app['ec_phone'] === '08039999999' && $app['institution'] === 'YabaTech'
   && $app['course'] === 'Computer Science' && $app['study_level'] === 'HND' && $app['consent_version'] === NgvRegistration::CONSENT_VERSION);
NgvRegistration::invite($a1, 0);
$a2 = NgvMember::submitApplication(['message' => 'Did it go through?'] + $base);
ck('reg: a second form while invited files nothing new: it is the same application, with the same reference', $a2 === $a1 && NgvMember::$repeat
   && (int) $nv->query("SELECT COUNT(*) FROM ngv_applications WHERE email = 'ngozi@clk.test'")->fetchColumn() === 1);

/* A vanguard who finished comes back: a new year from today. */
$reg = ngv_test_register($a1);
ck('reg: (registered)', !empty($reg['ok']));
$nid = (int) $reg['member_id'];
NgvMember::setAdmin($nid, ['start_date' => $D(-500), 'end_date' => $D(-100)]);
$nv->prepare("UPDATE ngv_participants SET status = 'completed' WHERE member_id = ?")->execute([$nid]);
$nv->prepare("UPDATE ngv_applications SET status = 'enrolled' WHERE id = ?")->execute([$a1]);
$a3 = NgvMember::submitApplication($base);
ck('reg: once enrolled, a new form is a new application', $a3 !== $a1 && !NgvMember::$repeat);
NgvRegistration::invite($a3, 0);
$reg = ngv_test_register($a3);
$np = NgvMember::participant($nid);
ck('reg: a returning vanguard starts a new programme year today — the old dates do not stand', !empty($reg['ok']) && $np['status'] === 'active'
   && substr((string) $np['start_date'], 0, 10) === $today && trim((string) $np['end_date']) === '');
ck('reg: …so the completion sweep leaves them alone', !in_array($nid, NgvMember::completeElapsed()['members'], true));

/* ── The pages ──────────────────────────────────────────────────────── */
$src = file_get_contents(dirname(__DIR__) . '/academy/ngv/register.php');
ck('reg: the form asks for an emergency contact that is not their own number', str_contains($src, 'name="ec_phone"') && str_contains($src, 'not your own number'));
ck('reg: …and is stepped, with a progress bar, when scripts run', str_contains($src, 'data-step="Emergency"') && str_contains($src, 'wiz-bar'));
ck('reg: an address is rate-limited, not only an IP', str_contains($src, "'ngv_apply_e_'"));
$gp = file_get_contents(dirname(__DIR__) . '/gate-pass.php');
ck('leave: the member chooses the kind of leave and names their school', str_contains($gp, 'name="kind"') && str_contains($gp, 'name="institution"'));
$at = file_get_contents(dirname(__DIR__) . '/academy/ngv/attendance.php');
ck('leave: staff choose the terms seeing their effect on the end', str_contains($at, 'NgvClock::preview') && str_contains($at, 'data-terms'));
$body = file_get_contents(dirname(__DIR__) . '/academy/ngv/_dashboard-body.php');
ck('dashboard: the vanguard sees their programme clock', str_contains($body, '_programme-clock.php'));

/* ── They render ────────────────────────────────────────────────────── */
if (!defined('ADMIN_TOKEN')) define('ADMIN_TOKEN', 'suite-admin-token-0123456789abcdef0123456789');
$rClean = static fn(string $h): bool => $h !== '' && !str_contains($h, 'render_page: threw') && !str_contains($h, 'Fatal error') && !str_contains($h, 'Warning:');
$_COOKIE[AV_ADMIN_COOKIE] = av_admin_cookie_value(time() + 600, 'clk', 'superadmin', 't', av_secret());
$GLOBALS['clkPend'] = GateAttendance::requestLeave($gid, $D(60), $D(75), 'Mid-term exams', 'academic', ['institution' => 'UNILAG']);
$h = render_page(dirname(__DIR__) . '/academy/ngv/members.php', ['m' => (string) $kid]);
ck('page: the console shows the programme clock for a vanguard', $rClean($h) && str_contains($h, 'data-clock') && str_contains($h, 'programme days served'));
$h = render_page(dirname(__DIR__) . '/academy/ngv/attendance.php');
ck('page: the register shows a waiting academic leave with its school and each set of terms\' end', $rClean($h) && str_contains($h, 'UNILAG') && str_contains($h, 'data-terms=') && str_contains($h, 'Place held'));
unset($_COOKIE[AV_ADMIN_COOKIE]);
$tok = bin2hex(random_bytes(20));
$ck->prepare('INSERT INTO lms_sessions (token_hash, user_id, ip, ua, expires_at) VALUES (?,?,?,?,?)')->execute([hash('sha256', $tok), $kid, '', '', gmdate('Y-m-d H:i:s', time() + 3600)]);
$_COOKIE[LmsAuth::COOKIE] = $tok;
$rf = new ReflectionClass('LmsAuth');
foreach (['cache' => null, 'checked' => false] as $k => $v) { $pp = $rf->getProperty($k); $pp->setAccessible(true); $pp->setValue(null, $v); }
$clk = NgvMember::programmeWindow(NgvMember::participant($kid)); $clkFor = 'self'; $clkAllowance = NgvClock::allowanceLeft(NgvMember::participant($kid));
ob_start(); include dirname(__DIR__) . '/academy/ngv/_programme-clock.php'; $h = (string) ob_get_clean();
ck('page: the vanguard\'s dashboard shows their clock, the expected end and the allowance left', $rClean($h) && str_contains($h, 'data-clock') && str_contains($h, 'Expected end') && str_contains($h, 'Ask for leave'));
$h = render_page(dirname(__DIR__) . '/gate-pass.php');
ck('page: the gate pass offers academic leave', $rClean($h) && str_contains($h, 'value="academic"'));
unset($_COOKIE[LmsAuth::COOKIE]);
foreach (['cache' => null, 'checked' => false] as $k => $v) { $pp = $rf->getProperty($k); $pp->setAccessible(true); $pp->setValue(null, $v); }
$_COOKIE[NgvEmailProof::COOKIE] = NgvEmailProof::sign('form@clk.test', time() + 600);   // the address is proved first (batch N7)
$h = render_page(dirname(__DIR__) . '/academy/ngv/register.php');
unset($_COOKIE[NgvEmailProof::COOKIE]);
ck('page: the form renders with the emergency contact step', $rClean($h) && str_contains($h, 'name="ec_name"'));
