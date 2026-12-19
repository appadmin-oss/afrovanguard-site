<?php
/**
 * tests/membersetup.test.php — everyone gives a profile on joining (lib/MemberSetup.php, ADR 0030).
 *
 * Pinned: a new account is incomplete until profession, location and a few lines about
 * them are given; what is typed is checked; the save is their own account's, audited;
 * the profession is kept in step with their People profile; the portal shows only this
 * step until it is done; the endpoint takes the account from the session.
 */
declare(strict_types=1);

require_once AV_ROOT . '/lib/people.php';

$pdo = Database::pdo();
av_team_ensure($pdo);
MemberSetup::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$mail = "setup.$sfx@example.org";
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, created_at) VALUES (?,?,'','active',?)")->execute(["Sade Setup $sfx", $mail, gmdate('Y-m-d H:i:s')]);
$uid = (int) $pdo->lastInsertId();
$other = "setup2.$sfx@example.org";
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, created_at) VALUES (?,?,'','active',?)")->execute(["Other Setup $sfx", $other, gmdate('Y-m-d H:i:s')]);
$uid2 = (int) $pdo->lastInsertId();
$good = ['profession' => 'Health and care', 'location' => 'Ibadan, Oyo', 'about' => 'I run a community pharmacy and teach first aid at weekends.'];

ck('setup: a new account is not complete, and says what is missing', !MemberSetup::complete($uid) && MemberSetup::state($uid)['missing'] === ['profession', 'location', 'about']);
ck('setup: no account is never complete', !MemberSetup::complete(0));
ck('setup: a profession is required', !MemberSetup::save($uid, $mail, ['profession' => ''] + $good)['ok'] && !MemberSetup::complete($uid));
ck('setup: where they are is required', !MemberSetup::save($uid, $mail, ['location' => ' '] + $good)['ok']);
ck('setup: a few lines about them are required (at least 20 characters)', !MemberSetup::save($uid, $mail, ['about' => 'Hi there.'] + $good)['ok']);
ck('setup: a profession over 120 characters is refused', !MemberSetup::save($uid, $mail, ['profession' => str_repeat('p', 121)] + $good)['ok']);
ck('setup: a link or address in the profession is refused', !MemberSetup::save($uid, $mail, ['profession' => 'see www.me.example'] + $good)['ok'] && !MemberSetup::save($uid, $mail, ['location' => 'me@x.example'] + $good)['ok']);
$r = MemberSetup::save($uid, $mail, ['profession' => 'Pharmacist'] + $good);
ck('setup: a profession that is not on the list is refused, with a plain reason', !$r['ok'] && $r['error'] === 'Choose your profession from the list.' && !MemberSetup::complete($uid));
ck('setup: the list is generic, has no "Other", and has no repeats', count(MemberSetup::PROFESSIONS) >= 15 && count(array_unique(MemberSetup::PROFESSIONS)) === count(MemberSetup::PROFESSIONS)
    && !array_filter(MemberSetup::PROFESSIONS, static fn($p) => stripos($p, 'other') !== false));
ck('setup: a phone that is not a number is refused', !MemberSetup::save($uid, $mail, ['phone' => 'call me'] + $good)['ok']);
$r = MemberSetup::save($uid, $mail, $good + ['phone' => '0803 123 4567']);
$st = MemberSetup::state($uid);
ck('setup: with all three it is saved and complete', $r['ok'] && $r['complete'] && MemberSetup::complete($uid) && $st['profession'] === 'Health and care' && $st['location'] === 'Ibadan, Oyo' && $st['phone'] === '08031234567');
ck('setup: it is their own account only', !MemberSetup::complete($uid2));
ck('setup: tags are stripped', MemberSetup::save($uid, $mail, ['profession' => '<b>Health and care</b>'] + $good)['ok'] && MemberSetup::state($uid)['profession'] === 'Health and care');
$a = $pdo->prepare("SELECT action FROM lms_audit WHERE target = ? ORDER BY id");
$a->execute(['user:' . $uid]);
$acts = $a->fetchAll(PDO::FETCH_COLUMN);
ck('setup: completing and changing it are audited', in_array('profile_setup', $acts, true) && in_array('profile_setup_edit', $acts, true));
ck('setup: an empty phone keeps the one they gave', MemberSetup::save($uid, $mail, $good + ['phone' => ''])['ok'] && MemberSetup::state($uid)['phone'] === '08031234567');

/* in step with the People profile */
$pdo->prepare("INSERT INTO team (name, role, email, active) VALUES (?, 'Volunteer', ?, 1)")->execute(["Sade Setup $sfx", $mail]);
$tid = (int) $pdo->query("SELECT id FROM team WHERE email = '$mail'")->fetchColumn();
MemberSetup::save($uid, $mail, ['profession' => 'Science and research'] + $good);
$t = ProfileAdmin::row($pdo, $tid);
ck('sync: their People profile takes the profession when it has none, and an empty location', $t['profession'] === 'Science and research' && $t['location'] === 'Ibadan, Oyo');
$pdo->prepare("UPDATE team SET profession = 'Clinical pharmacist' WHERE id = ?")->execute([$tid]);
MemberSetup::save($uid, $mail, $good);
ck('sync: …but never overwrites the wording on their People profile', ProfileAdmin::row($pdo, $tid)['profession'] === 'Clinical pharmacist' && MemberSetup::state($uid)['profession'] === 'Health and care');
$pdo->prepare("UPDATE team SET location = 'Lagos' WHERE id = ?")->execute([$tid]);
MemberSetup::save($uid, $mail, ['location' => 'Abuja'] + $good);
ck('sync: …but never overwrites a location they set there', ProfileAdmin::row($pdo, $tid)['location'] === 'Lagos');
ProfileAdmin::saveOwn($pdo, $mail, ['profession' => 'Pharmacy owner']);
ck('sync: free text on the People profile does not reach the account', MemberSetup::state($uid)['profession'] === 'Health and care');
ProfileAdmin::saveOwn($pdo, $mail, ['profession' => 'Running my own business']);
ck('sync: a list value on the People profile changes the account\'s too', MemberSetup::state($uid)['profession'] === 'Running my own business');
ck('roster: the member record shows profession and location', (MemberRoster::get($uid)['profession'] ?? '') === 'Running my own business' && (MemberRoster::get($uid)['location'] ?? '') === 'Abuja');
$pdo->prepare("UPDATE member_profiles SET profession = 'Pharmacist' WHERE user_id = ?")->execute([$uid]);
ck('setup: a profile typed before the list still counts as complete', MemberSetup::complete($uid));

/* the portal and the endpoint */
$idx = (string) file_get_contents(AV_ROOT . '/portal/index.php');
$ep = (string) file_get_contents(AV_ROOT . '/portal/profile-setup.php');
ck('portal: until the profile is complete, the setup step is the portal', preg_match("~if \(!\\\$u\).*if \(!MemberSetup::complete\(\(int\) \\\$u\['id'\]\)\) \{ require __DIR__ \. '/setup-step\.php'; exit; \}~s", $idx) === 1);
ck('endpoint: sign-in, CSRF and a rate limit, and the account from the session',
    str_contains($ep, "if (!\$u) json_out") && str_contains($ep, 'av_csrf_require();') && str_contains($ep, "av_rate_ok('member_setup_'") && str_contains($ep, 'MemberOnboarding::submit((int) $u[\'id\'], (string) ($u[\'email\'] ?? \'\')') && !preg_match('~\$_(GET|POST|REQUEST)\[~', $ep));
