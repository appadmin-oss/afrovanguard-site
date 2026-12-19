<?php
/**
 * tests/milestones.test.php — celebrations (batch N5).
 *
 *   • Programme milestones count days ON the programme (NgvClock), so time
 *     paused does not bring them sooner.
 *   • Each is told once. A backlog found later is recorded quietly — nobody
 *     gets "Day one!" in month nine.
 *   • Years with Afrovanguard are celebrated for every member.
 *   • Birthdays stay private: the cohort wall shows one only when the member
 *     chose to share it, and only their first name.
 *   • The portal's "My year" view, the Today ribbon and the staff card draw.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once __DIR__ . '/_ngvdesk.php';

$ck = Database::pdo();
$nv = NgvDb::pdo();
Milestones::ensure(); MemberRoster::ensure(); Birthdays::ensure(); Notifications::ensure();
$ck->exec("DELETE FROM member_milestones WHERE user_id IN (SELECT id FROM lms_users WHERE email LIKE '%@ms.test')");
$ck->exec("DELETE FROM user_notifications WHERE user_id IN (SELECT id FROM lms_users WHERE email LIKE '%@ms.test')");

$today = function_exists('av_today_tz') ? av_today_tz() : gmdate('Y-m-d');
$D = static fn(int $n): string => NgvClock::addDays($today, $n);
$mk = static function (string $name, string $email, int $startAgo) use ($ck, $nv, $D): int {
    $id = (int) MemberRoster::create(['name' => $name, 'email' => $email], 'tester')['id'];
    $ck->prepare('DELETE FROM member_milestones WHERE user_id = ?')->execute([$id]);
    $ck->prepare('UPDATE lms_users SET created_at = ? WHERE id = ?')->execute([$D(-$startAgo - 5) . ' 09:00:00', $id]);
    $nv->prepare('DELETE FROM ngv_status_log WHERE member_id = ?')->execute([$id]);
    $nv->prepare('DELETE FROM ngv_participants WHERE member_id = ?')->execute([$id]);
    NgvMember::ensureParticipant($id, ['name' => $name, 'email' => $email]);
    NgvMember::setAdmin($id, ['status' => 'active', 'start_date' => $D(-$startAgo)]);
    $nv->prepare('DELETE FROM ngv_status_log WHERE member_id = ?')->execute([$id]);
    $nv->prepare('INSERT INTO ngv_status_log (member_id, status, since, created_at) VALUES (?, ?, ?, ?)')->execute([$id, 'active', $D(-$startAgo), gmdate('Y-m-d H:i:s')]);
    return $id;
};
$notes = static function (int $uid, string $key) use ($ck): int {
    $st = $ck->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$uid, '%' . Milestones::label($key)[0] . '%']);
    return (int) $st->fetchColumn();
};

/* ── Thirty days today: told, once ──────────────────────────────────── */
$b = $mk('Bisi Thirty Ade', 'bisi@ms.test', 30);
$told = Milestones::catchUp($b);
ck('milestones: thirty programme days reached today is announced', in_array('ngv_days30', $told, true) && $notes($b, 'ngv_days30') === 1);
ck('milestones: …the week-one and day-one from weeks ago are recorded, quietly', isset(Milestones::reached($b)['ngv_week1'], Milestones::reached($b)['ngv_day1']) && !in_array('ngv_week1', $told, true) && $notes($b, 'ngv_week1') === 0);
ck('milestones: a second pass tells nobody anything again', Milestones::catchUp($b) === [] && $notes($b, 'ngv_days30') === 1);
ck('milestones: today() puts the thirty days on their portal', in_array('ngv_days30', array_column(Milestones::today($b), 'key'), true) && !in_array('ngv_week1', array_column(Milestones::today($b), 'key'), true));

/* ── Ahead: the next milestone and the day expected ─────────────────── */
$p = NgvMember::participant($b);
$ah = Milestones::ahead($p);
ck('milestones: the next one ahead is a hundred days, seventy days from now', $ah[0]['key'] === 'ngv_days100' && $ah[0]['expected'] === $D(70));
ck('milestones: …and completion is expected on the clock\'s end', end($ah)['key'] === 'ngv_done' && end($ah)['expected'] === NgvClock::reading($p)['end']);

/* ── Paused time does not bring a milestone sooner ──────────────────── */
$c = $mk('Chidi Paused', 'chidi@ms.test', 35);
$nv->prepare('INSERT INTO ngv_status_log (member_id, status, since, created_at) VALUES (?, ?, ?, ?)')->execute([$c, 'paused', $D(-20), gmdate('Y-m-d H:i:s')]);
$nv->prepare('INSERT INTO ngv_status_log (member_id, status, since, created_at) VALUES (?, ?, ?, ?)')->execute([$c, 'active', $D(-10), gmdate('Y-m-d H:i:s')]);
ck('milestones: thirty-five days since the start, ten of them paused, is not yet thirty days on the programme', !isset(Milestones::due($c)['ngv_days30']) && isset(Milestones::due($c)['ngv_week1']));
ck('milestones: …and the thirty days are expected five days from now', (Milestones::ahead(NgvMember::participant($c))[0] ?? [])['expected'] === $D(5));

/* ── A backlog found late is quiet ──────────────────────────────────── */
$l = $mk('Lami Late', 'lami@ms.test', 120);
$told = Milestones::catchUp($l);
ck('milestones: a vanguard first seen at day 120 gets the record, not four announcements', $told === [] && isset(Milestones::reached($l)['ngv_days100'], Milestones::reached($l)['ngv_days30']));
ck('milestones: …and the record keeps the day each was reached', Milestones::reached($l)['ngv_days100'] === $D(-20) && Milestones::reached($l)['ngv_day1'] === $D(-120));

/* ── Years with Afrovanguard ────────────────────────────────────────── */
$y = (int) MemberRoster::create(['name' => 'Yemi Year', 'email' => 'yemi@ms.test'], 'tester')['id'];
$ck->prepare('DELETE FROM member_milestones WHERE user_id = ?')->execute([$y]);
$ck->prepare('UPDATE lms_users SET created_at = ? WHERE id = ?')->execute([gmdate('Y-m-d', (int) strtotime($today . ' 00:00:00 UTC -1 year')) . ' 08:00:00', $y]);
$nv->prepare('DELETE FROM ngv_participants WHERE member_id = ?')->execute([$y]);
$z = (int) MemberRoster::create(['name' => 'Zara Sweep', 'email' => 'zara@ms.test'], 'tester')['id'];
$ck->prepare('DELETE FROM member_milestones WHERE user_id = ?')->execute([$z]);
$ck->prepare('UPDATE lms_users SET created_at = ? WHERE id = ?')->execute([gmdate('Y-m-d', (int) strtotime($D(-2) . ' 00:00:00 UTC -1 year')) . ' 08:00:00', $z]);
$nv->prepare('DELETE FROM ngv_participants WHERE member_id = ?')->execute([$z]);
$told = Milestones::catchUp($y);
ck('milestones: a member a year in today is celebrated, vanguard or not', $told === ['member_y1'] && Milestones::label('member_y1')[0] === '1 year with Afrovanguard');
$sw = Milestones::sweep();
ck('milestones: the daily sweep finds them and tells nobody twice', $sw['people'] >= 1 && $notes($y, 'member_y1') === 1);
ck('milestones: …and finds a member whose year fell two days ago, whom nobody had looked at', isset(Milestones::reached($z)['member_y1']) && $notes($z, 'member_y1') === 1);
/* A vanguard at day 105, a year a member today: the hundred days fell five
   days ago (inside the wall's week, but too old to announce). */
$q = $mk('Quinn Quiet', 'quinn@ms.test', 105);
$ck->prepare('UPDATE lms_users SET created_at = ? WHERE id = ?')->execute([gmdate('Y-m-d', (int) strtotime($today . ' 00:00:00 UTC -1 year')) . ' 08:00:00', $q]);
Milestones::catchUp($q);
ck('milestones: the label for later years reads plainly', Milestones::label('member_y3')[0] === '3 years with Afrovanguard' && Milestones::label('alumni_y2')[0] !== '');

/* ── The wall: milestones by first name; birthdays only when shared ── */
Birthdays::set($b, substr($today, 5, 5));
Prefs::set($b, Milestones::PREF_BIRTHDAY, '');
$wall = Milestones::wall(7);
$mine = array_values(array_filter($wall, static fn($w) => $w['uid'] === $b));
ck('wall: the cohort sees Bisi\'s thirty days, by first name only', in_array(Milestones::label('ngv_days30')[0], array_column($mine, 'label'), true));
ck('wall: …and never her surname', !array_filter($wall, static fn($w) => str_contains($w['who'], ' ')) && ($mine[0]['who'] ?? '') === 'Bisi');
ck('wall: a birthday not shared stays off the wall', !in_array('Birthday today', array_column($mine, 'label'), true));
ck('wall: quiet backlog is not paraded', !array_filter($wall, static fn($w) => $w['uid'] === $l) && Milestones::reached($q)['ngv_days100'] === $D(-5) && !array_filter($wall, static fn($w) => $w['uid'] === $q && $w['label'] === Milestones::label('ngv_days100')[0]));
ck('wall: a vanguard\'s years as a member are theirs, not the cohort\'s', isset(Milestones::reached($q)['member_y1']) && !array_filter($wall, static fn($w) => $w['uid'] === $q));
ck('wall: a member\'s years are theirs, not the cohort\'s', !array_filter($wall, static fn($w) => $w['uid'] === $y));
Prefs::set($b, Milestones::PREF_BIRTHDAY, '1');
$mine = array_values(array_filter(Milestones::wall(7), static fn($w) => $w['uid'] === $b));
ck('wall: once she chooses to share it, her birthday shows today', in_array('Birthday today', array_column($mine, 'label'), true));
ck('milestones: her own portal wishes her happy birthday either way', (Milestones::today($b)[0]['key'] ?? '') === 'birthday');

/* ── Staff see the week ahead ───────────────────────────────────────── */
$up = Milestones::upcomingForStaff(7);
ck('staff: the week ahead lists Chidi\'s thirty days and Bisi\'s birthday', (bool) array_filter($up, static fn($x) => $x['uid'] === $c && $x['on'] === $D(5)) && (bool) array_filter($up, static fn($x) => $x['uid'] === $b && $x['what'] === 'Birthday'));

/* ── Settings: the share switch is the member's own ─────────────────── */
$pf = (string) file_get_contents(AV_ROOT . '/portal/prefs.php');
ck('prefs: the share switch needs a POST and a write check, and sets only that preference', str_contains($pf, "case 'set_celebrate'") && preg_match("/set_celebrate'.{0,400}POST required.{0,200}av_require_write\(\\\$uid, 'prefs'.{0,200}Milestones::PREF_BIRTHDAY/s", $pf) === 1);
$cr = (string) file_get_contents(AV_ROOT . '/tasks/cron.php');
ck('cron: the sweep runs once a day', str_contains($cr, 'Milestones::sweep') && str_contains($cr, "metaGet('milestones_swept')"));

/* ── It draws ───────────────────────────────────────────────────────── */
$rClean = static fn(string $h): bool => $h !== '' && !str_contains($h, 'Fatal error') && !str_contains($h, 'Warning:') && !str_contains($h, 'Notice:');
$u = ['id' => $b, 'name' => 'Bisi Thirty Ade']; $collabCsrf = 'csrf-x'; $isNgv = true;
ob_start(); include AV_ROOT . '/portal/views/ngvyear.php'; $h = (string) ob_get_clean();
ck('view: My year shows the celebration, the clock, the milestones and the share switch', $rClean($h) && str_contains($h, 'Happy birthday, Bisi!') && str_contains($h, 'data-clock') && str_contains($h, 'around ') && str_contains($h, 'id="nyShare"') && str_contains($h, ' checked'));
ck('view: …the leave card offers to ask for leave', str_contains($h, 'data-goto="attendance"'));
$tv = (string) file_get_contents(AV_ROOT . '/portal/views/today.php');
ck('view: Today carries the celebration ribbon to My year', str_contains($tv, 'Milestones::today(') && str_contains($tv, "'ngv-year'"));
if (!defined('ADMIN_TOKEN')) define('ADMIN_TOKEN', 'suite-admin-token-0123456789abcdef0123456789');
$_COOKIE[AV_ADMIN_COOKIE] = av_admin_cookie_value(time() + 600, 'ms', 'superadmin', 't', av_secret());
$h = render_page(AV_ROOT . '/academy/ngv/attendance.php');
ck('page: the register shows staff the celebrations this week', !str_contains($h, 'render_page: threw') && str_contains($h, 'Celebrations this week') && str_contains($h, 'Chidi Paused'));
unset($_COOKIE[AV_ADMIN_COOKIE]);
