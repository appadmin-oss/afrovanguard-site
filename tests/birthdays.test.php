<?php
/**
 * tests/birthdays.test.php — members' birthdays, and what they are used for.
 *
 *   • The day is enough. A member can give their birthday without their age.
 *   • 29 February is celebrated on the 28th in other years — not never.
 *   • One email per person per day, and not a second to somebody the Team
 *     page's birthday email already reached.
 *   • Birthday points at the gate: once a year, on time or not.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$bdPdo = Database::pdo();
Birthdays::ensure();
GateAttendance::ensure();
$bdUser = static function (string $name) use ($bdPdo): int {
    $bdPdo->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
        ->execute([$name, strtolower(str_replace(' ', '.', $name)) . '.' . bin2hex(random_bytes(3)) . '@example.test', 'x', 'member', 'active']);
    return (int) $bdPdo->lastInsertId();
};

$k = $bdUser('Kemi Birthday');
ck('Birthdays: none until given', Birthdays::of($k) === null);
$r = Birthdays::set($k, '1998-07-14');
ck('Birthdays: a date from the picker keeps day and year', $r['ok'] && Birthdays::of($k) === ['birthday' => '07-14', 'year' => 1998] && Birthdays::label(Birthdays::of($k)) === '14 July 1998');
Birthdays::set($k, '1998-07-14', false);
ck('Birthdays: …or the day alone, for somebody keeping their age to themselves', Birthdays::of($k) === ['birthday' => '07-14', 'year' => 0] && Birthdays::label(Birthdays::of($k)) === '14 July');
ck('Birthdays: MM-DD is taken as the day alone', Birthdays::set($k, '07-14')['ok'] && Birthdays::of($k)['year'] === 0);
ck('Birthdays: an impossible date is refused', !Birthdays::set($k, '2001-02-30')['ok'] && !Birthdays::set($k, '13-01')['ok'] && !Birthdays::set($k, 'tomorrow')['ok']);
ck('Birthdays: an impossible year is refused', !Birthdays::set($k, '1850-07-14')['ok'] && !Birthdays::set($k, gmdate('Y') . '-01-01')['ok']);
ck('Birthdays: and it is the day that is celebrated, any year', Birthdays::isOn($k, '2031-07-14') && !Birthdays::isOn($k, '2031-07-15'));

$l = $bdUser('Leap Day');
ck('Birthdays: 29 February is a real birthday', Birthdays::set($l, '2004-02-29')['ok']);
ck('Birthdays: …celebrated on the 29th in a leap year', Birthdays::isOn($l, '2028-02-29') && !Birthdays::isOn($l, '2028-02-28'));
ck('Birthdays: …and on the 28th in other years, not never', Birthdays::isOn($l, '2027-02-28'));
ck('Birthdays: …so the 28th lists them in a common year', in_array($l, array_map('intval', array_column(Birthdays::on('2027-02-28'), 'id')), true));

ck('Birthdays: removing one removes it', Birthdays::set($l, '')['ok'] && Birthdays::of($l) === null);

/* Email: once per person per day, and not twice for somebody on the Team page. */
Database::metaSet('member_bday_sent', '');
Birthdays::set($k, '07-14');
$t = $bdUser('Team Person'); Birthdays::set($t, '07-14');
$te = (string) $bdPdo->query("SELECT email FROM lms_users WHERE id = {$t}")->fetchColumn();
if (function_exists('av_team_ensure')) {
    av_team_ensure($bdPdo);
    $bdPdo->prepare("INSERT INTO team (name, email, birthday, active) VALUES (?, ?, '07-14', 1)")->execute(['Team Person', $te]);
}
/* The mail road is faked: $bdOk says whether it accepts, $bdMail keeps what was offered (ADR 0113). */
$bdMail = []; $bdOk = true;
$bdRoad = static function (array $m) use (&$bdMail, &$bdOk): bool { $bdMail[] = $m; return $bdOk; };
Mailer::fakeRoads(['smtp' => $bdRoad, 'resend' => $bdRoad, 'relay' => $bdRoad, 'host' => $bdRoad]);
$bdMailWas = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_DISABLED=0'); unset($_ENV['AV_MAIL_DISABLED'], $_SERVER['AV_MAIL_DISABLED']);
$bdTo = static function (string $email) use (&$bdMail): array {
    return array_values(array_filter($bdMail, static fn($m) => strtolower((string) ($m['to'] ?? '')) === strtolower($email)));
};
/* A failed send offers the mail to each of the four fake roads in turn: one try, four offers. */
$bdRoads = 4;

$first = Birthdays::emailToday('2031-07-14');
ck('Birthdays: today\'s members are written to — except one the team email already reaches', $first === (function_exists('av_team_ensure') ? 1 : 2));
ck('Birthdays: and nobody twice on the same day', Birthdays::emailToday('2031-07-14') === 0);
ck('Birthdays: the cron sends them', str_contains((string) file_get_contents(AV_ROOT . '/tasks/cron.php'), 'Birthdays::emailToday()'));
$ke = (string) $bdPdo->query("SELECT email FROM lms_users WHERE id = {$k}")->fetchColumn();
$km = $bdTo($ke);
$kHtml = (string) ($km[0]['html'] ?? '');
ck('Birthdays: the email is the birthday card come to life (animated, with still pictures for Outlook)', count($km) === 1
    && str_contains($kHtml, '/birthday-head.gif') && str_contains($kHtml, '/birthday-head.png') && str_contains($kHtml, '/birthday-foot.gif')
    && str_contains((string) ($km[0]['subject'] ?? ''), 'Happy birthday, Kemi'));
ck('Birthdays: it keeps to the brand: the card\'s night, gold and cream, and no colours from outside it', str_contains($kHtml, '#111014') && str_contains($kHtml, '#F3B416') && str_contains($kHtml, '#F5EDDA')
    && !preg_match('/#(FF6B4A|14B8A6|8B5CF6|FFE4EC|FFF1D0)/i', $kHtml));
ck('Birthdays: it speaks as Afrovanguard: their card line, a line of the Creed for the year, and the anthem\'s call', str_contains($kHtml, 'From our Creed, for your new year')
    && str_contains(html_entity_decode($kHtml, ENT_QUOTES, 'UTF-8'), BirthdayMessage::creedLine($k, '2031')) && str_contains($kHtml, 'Africa arise, Kemi. Take your place.')
    && str_contains(html_entity_decode($kHtml, ENT_QUOTES, 'UTF-8'), (string) BirthdayMessage::forMember($k, '2031-07-14')['card']));
$bdCreed = (require AV_ROOT . '/lib/anthem_content.php')['creed'];
ck('Birthdays: the Creed line is the same all year for one person, and always a line of the Creed that reads as a blessing', BirthdayMessage::creedLine($k, '2031') === BirthdayMessage::creedLine($k, '2031')
    && (static function () use ($bdCreed): bool { for ($i = 1; $i < 60; $i++) { $l = BirthdayMessage::creedLine($i, '2031'); if (!in_array($l, array_slice($bdCreed, 0, 6), true)) return false; } return true; })()
    && count(array_unique(array_map(static fn($i) => BirthdayMessage::creedLine($i, '2031'), range(1, 60)))) > 3);
ck('Birthdays: the year on the card is the birthday\'s year', str_contains($kHtml, 'Afrovanguard &middot; 2031'));
$kMsg = (string) (Engage::birthdayMessage($k, '2031-07-14')['text'] ?? '');
ck('Birthdays: it carries the member\'s own birthday message, and a plain-text part', $kMsg !== '' && str_contains(html_entity_decode($kHtml, ENT_QUOTES, 'UTF-8'), mb_substr($kMsg, 0, 40))
    && str_contains((string) ($km[0]['text'] ?? ''), 'Happy birthday'));
ck('Birthdays: the art is in the repository', is_file(AV_ROOT . '/assets/site/email/birthday-head.gif') && is_file(AV_ROOT . '/assets/site/email/birthday-head.png')
    && is_file(AV_ROOT . '/assets/site/email/birthday-foot.gif') && is_file(AV_ROOT . '/assets/site/email/birthday-foot.png'));

/* A failed send is not a sent one: tried again on the next run, three times a day at most. */
$f = $bdUser('Fail Once'); Birthdays::set($f, '07-14');
$fe = (string) $bdPdo->query("SELECT email FROM lms_users WHERE id = {$f}")->fetchColumn();
$bdOk = false;
ck('Birthdays: a failed email counts as nothing sent', Birthdays::emailToday('2031-07-14') === 0 && count($bdTo($fe)) >= 1);
$bdOk = true;
ck('Birthdays: …and is tried again on the next run, and goes', Birthdays::emailToday('2031-07-14') === 1 && Birthdays::emailToday('2031-07-14') === 0);
$g = $bdUser('Fail Always'); Birthdays::set($g, '07-14');
$ge = (string) $bdPdo->query("SELECT email FROM lms_users WHERE id = {$g}")->fetchColumn();
$bdOk = false;
for ($i = 0; $i < 5; $i++) Birthdays::emailToday('2031-07-14');
$gTries = count($bdTo($ge));
ck('Birthdays: a failing address is tried three times a day, not on every tick', $gTries === Birthdays::EMAIL_TRIES * $bdRoads);
$bdOk = true;
ck('Birthdays: …and not again that day once the tries are spent', Birthdays::emailToday('2031-07-14') === 0 && count($bdTo($ge)) === $gTries);

/* The Team page's email: Lagos's day, the same letter, the same retry. */
if (function_exists('av_birthday_emails_run')) {
    Database::metaSet('bday_sent', '');
    $tm = 'teamonly.' . bin2hex(random_bytes(3)) . '@example.test';
    $bdPdo->prepare("INSERT INTO team (name, role, email, birthday, active) VALUES (?, ?, ?, '07-14', 1)")->execute(['Tolu Teamonly', 'Chapter Lead', $tm]);
    $bdOk = false;
    $r1 = av_birthday_emails_run($bdPdo, '2031-07-14');
    $bdOk = true;
    $r2 = av_birthday_emails_run($bdPdo, '2031-07-14');
    $tmm = $bdTo($tm);
    ck('Team birthdays: a failure is tried again, then the letter goes once', $r1 === 0 && $r2 >= 1 && count($tmm) === $bdRoads + 1 && av_birthday_emails_run($bdPdo, '2031-07-14') === 0 && count($bdTo($tm)) === $bdRoads + 1);
    ck('Team birthdays: the same birthday card, with a line about their work', str_contains((string) (end($tmm)['html'] ?? ''), '/birthday-head.gif') && str_contains((string) (end($tmm)['html'] ?? ''), 'Chapter Lead'));
    ck('Team birthdays: the day is Lagos\'s, not the server\'s clock', str_contains((string) file_get_contents(AV_ROOT . '/lib/people.php'), "\$today ?? (function_exists('av_today_tz') ? av_today_tz()"));
    $bdPdo->prepare('DELETE FROM team WHERE email = ?')->execute([$tm]);
    $tx = 'teamfail.' . bin2hex(random_bytes(3)) . '@example.test';
    $bdPdo->prepare("INSERT INTO team (name, email, birthday, active) VALUES (?, ?, '07-14', 1)")->execute(['Tunde Teamfail', $tx]);
    $bdOk = false;
    for ($i = 0; $i < 5; $i++) av_birthday_emails_run($bdPdo, '2031-07-14');
    ck('Team birthdays: a failing address is tried three times a day, not on every tick', count($bdTo($tx)) === 3 * $bdRoads);
    $bdOk = true;
    $bdPdo->prepare('DELETE FROM team WHERE email = ?')->execute([$tx]);
}
Mailer::fakeRoads(null);
if ($bdMailWas === false) putenv('AV_MAIL_DISABLED'); else putenv('AV_MAIL_DISABLED=' . $bdMailWas);

/* At the gate. */
AvRules::save(['gate.points_birthday' => '50', 'gate.points_on_time' => '5', 'gate.programme_days' => 'mon,tue,wed,thu,fri'], 'test');
$in = static fn(string $id, int $mid, string $day, string $status = 'present') => ['id' => $id, 'day' => $day, 'at' => $day . 'T07:00:00Z', 'action' => 'in',
    'ref' => (string) $mid, 'status' => $status, 'late_minutes' => $status === 'late' ? 5 : 0, 'centre' => 'Egbeda', 'method' => 'scan'];
$m = $bdUser('Gate Birthday'); Birthdays::set($m, '2000-10-22');   // a Thursday in 2026
GateAttendance::report([$in('bd-1', $m, '2026-10-22', 'late')]);
$p = GateAttendance::points($m);
ck('Birthdays: coming in on your birthday earns the birthday points, late or not', $p['total'] === 50 && $p['recent'][0]['note'] === 'Happy birthday');
GateAttendance::report([$in('bd-2', $m, '2026-10-22')]);
ck('Birthdays: once that day, however often the gate reports', GateAttendance::points($m)['total'] === 50);
$w = $bdUser('Weekend Birthday'); Birthdays::set($w, '10-24');   // a Saturday in 2026
GateAttendance::report([$in('bd-3', $w, '2026-10-24')]);
ck('Birthdays: a birthday on a Saturday still counts, though the day itself earns nothing', GateAttendance::points($w)['total'] === 50);
$n = $bdUser('No Birthday Given');
GateAttendance::report([$in('bd-4', $n, '2026-10-22')]);
ck('Birthdays: somebody who gave none gets the day\'s points only', GateAttendance::points($n)['total'] === 5);
ck('Birthdays: the gate is never told a birthday', !str_contains((string) json_encode(GateAttendance::resolveRef((string) $m)), '10-22'));

/* Recorded by the office, never by the member. */
$prefs = (string) file_get_contents(AV_ROOT . '/portal/prefs.php');
$portal = av_portal_source();
ck('Birthdays: a member has no way to set their own — not in their preferences API', !str_contains($prefs, 'birthday'));
ck('Birthdays: …nor on their Account card, which only shows what the office recorded', !str_contains($portal, 'set_birthday') && !str_contains($portal, 'id="bdForm"') && str_contains($portal, 'Birthdays::label($bday)'));
ck('Birthdays: the Studio records them, on the member\'s record, audited', preg_match("~case 'mem_save':.*?MemberRoster::update\\(~s", (string) file_get_contents(AV_ROOT . '/admin/api.php')) === 1
   && str_contains((string) file_get_contents(AV_ROOT . '/admin/app.js'), "birthday: \$('#md_bday').value.trim()")
   && str_contains((string) file_get_contents(AV_ROOT . '/lib/MemberRoster.php'), "self::lms()->audit('member.update'"));
ck('Birthdays: and the NGV console, on enrolment and on the attendance page', str_contains((string) file_get_contents(AV_ROOT . '/academy/ngv/members.php'), "Birthdays::set(\$mid, (string) \$in['birthday'])")
   && str_contains((string) file_get_contents(AV_ROOT . '/academy/ngv/attendance.php'), "Birthdays::set(\$mid, (string) (\$in['birthday'] ?? ''))"));
$rows = (new LmsRepository(Database::pdo()))->membersForAdmin('Kemi');
ck('Birthdays: the Studio member list carries the recorded birthday', $rows && $rows[0]['birthday'] === '07-14');

/* A member gives the day and month once, when they join; after that it is the office's (ADR 0089). */
$m = $bdUser('Mo Claims');
ck('claim: nothing given is fine and saves nothing', Birthdays::claim($m, 0, 0)['ok'] && Birthdays::of($m) === null);
ck('claim: one half alone is refused', !Birthdays::claim($m, 7, 0)['ok'] && !Birthdays::claim($m, 0, 14)['ok']);
ck('claim: an impossible day is refused', !Birthdays::claim($m, 2, 30)['ok'] && !Birthdays::claim($m, 13, 1)['ok']);
ck('claim: 29 February is allowed', Birthdays::checkClaim($m, 2, 29) === null);
ck('claim: day and month are saved, never a year', Birthdays::claim($m, 7, 14)['ok'] && Birthdays::of($m) === ['birthday' => '07-14', 'year' => 0]);
ck('claim: the same date again is fine', Birthdays::claim($m, 7, 14)['ok']);
$moved = Birthdays::claim($m, 7, 15);
ck('claim: a different date is the office\'s to change (birthday points stay once a year)', !$moved['ok'] && str_contains($moved['error'], 'Ask the office') && Birthdays::of($m)['birthday'] === '07-14');
$o = $bdUser('Office Recorded'); Birthdays::set($o, '1990-03-02');
ck('claim: the same day as the office record keeps the office\'s year', Birthdays::claim($o, 3, 2)['ok'] && Birthdays::of($o)['year'] === 1990);
ck('claim: an office record is never overwritten', !Birthdays::claim($o, 3, 3)['ok'] && Birthdays::of($o) === ['birthday' => '03-02', 'year' => 1990]);

