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
$good = av_test_essentials() + ['profession' => 'Health and care', 'location' => 'Ibadan, Oyo', 'about' => 'I run a community pharmacy and teach first aid at weekends.'];

ck('setup: a new account is not complete, and says what is missing', !MemberSetup::complete($uid) && MemberSetup::state($uid)['missing'] === array_merge(['profession', 'location', 'about'], array_keys(MemberSetup::ESSENTIALS)));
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
ck('setup: the phone is required now: an empty one is refused and the one given stays', !MemberSetup::save($uid, $mail, ['phone' => ''] + $good)['ok'] && MemberSetup::state($uid)['phone'] === '08031234567');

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

/* ── The essentials (ADR 0107) ── */
/* No account: these check the input alone, not a birthday already on record. */
$ess = static function (array $over): ?string { return MemberSetup::checkEssentials(av_test_essentials($over), 0); };
ck('essentials: a valid set passes', $ess([]) === null);
ck('essentials: a first name is required', str_contains((string) $ess(['first_name' => ' ']), 'first name'));
ck('essentials: a last name is required, even for a learner', str_contains((string) $ess(['last_name' => '']), 'last name'));
ck('essentials: a name in letters only (no digits or links)', $ess(['first_name' => 'Ada2']) !== null && $ess(['last_name' => 'www.x.com']) !== null && $ess(['last_name' => "O'Neil-Adé"]) === null);
ck('essentials: a name over 60 characters is refused', $ess(['first_name' => str_repeat('a', 61)]) !== null);
ck('essentials: gender is Male or Female only — no third answer', $ess(['gender' => '']) !== null && $ess(['gender' => 'other']) !== null && $ess(['gender' => 'prefer_not']) !== null
    && $ess(['gender' => 'male']) === null && array_keys(MemberSetup::GENDERS) === ['male', 'female']);
ck('essentials: a full date of birth is required', $ess(['dob' => '']) !== null && $ess(['dob' => '06-14']) !== null && $ess(['dob' => '1995-02-30']) !== null);
ck('essentials: a date of birth in the future or making them under 5 is refused', $ess(['dob' => (date('Y') + 1) . '-01-01']) !== null && $ess(['dob' => (date('Y') - 2) . '-01-01']) !== null);
ck('essentials: …or over 110', $ess(['dob' => (date('Y') - 120) . '-01-01']) !== null);
ck('essentials: the phone is required and must be a number', $ess(['phone' => '']) !== null && $ess(['phone' => '12345']) !== null && $ess(['phone' => '+234 803 123 4567']) === null);
ck('essentials: an emergency contact name, relation and phone are required', $ess(['ec_name' => '']) !== null && $ess(['ec_relation' => '']) !== null && $ess(['ec_phone' => '']) !== null);
ck('essentials: the relation comes from the list', $ess(['ec_relation' => 'Boss']) !== null);
ck('essentials: the emergency contact cannot be their own number', str_contains((string) $ess(['ec_phone' => '+2348031234567']), 'own number'));
/* A birthday the office recorded: the same day with a year is fine, another day is the office's to change. */
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, created_at) VALUES (?,?,'','active',?)")->execute(["Old Member $sfx", "old.$sfx@example.org", gmdate('Y-m-d H:i:s')]);
$old = (int) $pdo->lastInsertId();
Birthdays::set($old, '06-14');
ck('essentials: a recorded birthday cannot be moved from here', str_contains((string) MemberSetup::checkEssentials(av_test_essentials(['dob' => '1995-06-15']), $old), 'ask the office'));
/* An account that finished the older profile: only the essentials are missing, and only they are asked. */
$pdo->prepare("INSERT INTO member_profiles (user_id, phone, centre, joined_on, notes, work_roles, about, profession, location, source, updated_at) VALUES (?,'','','','','',?,?,?,'self',?)")
    ->execute([$old, 'An older member who joined before the essentials.', 'Health and care', 'Lagos', gmdate('Y-m-d H:i:s')]);
$os = MemberSetup::state($old);
ck('existing: a profile done before is no longer complete, and only the essentials are missing', $os['profile_done'] && !$os['complete'] && $os['missing'] === array_keys(MemberSetup::ESSENTIALS));
ck('existing: so the portal asks again at the next sign-in', !MemberSetup::complete($old));
$r = MemberSetup::saveEssentials($old, "old.$sfx@example.org", av_test_essentials(['gender' => '']));
ck('existing: a refusal saves nothing', !$r['ok'] && $r['part'] === 1 && MemberSetup::state($old)['first_name'] === '');
$r = MemberSetup::saveEssentials($old, "old.$sfx@example.org", av_test_essentials(['first_name' => 'Ngozi', 'last_name' => 'Okafor', 'dob' => '1995-06-14']));
$os = MemberSetup::state($old);
$nm = $pdo->prepare('SELECT name FROM lms_users WHERE id = ?'); $nm->execute([$old]);
ck('existing: saving the essentials completes the account', $r['ok'] && $r['complete'] && MemberSetup::complete($old) && $os['gender'] === 'female' && $os['ec_relation'] === 'Sibling' && $os['ec_phone'] === '08057654321');
ck('existing: the account name becomes First Last', $nm->fetchColumn() === 'Ngozi Okafor');
ck('existing: the year is added to the birthday the office recorded', Birthdays::of($old) === ['birthday' => '06-14', 'year' => 1995] && $os['dob'] === '1995-06-14');
ck('existing: once the year is recorded, another year is the office\'s to change', str_contains((string) MemberSetup::checkEssentials(av_test_essentials(['dob' => '1996-06-14']), $old), 'ask the office')
    && MemberSetup::checkEssentials(av_test_essentials(['dob' => '1995-06-14']), $old) === null);
ck('existing: the profile they gave before is untouched', $os['profession'] === 'Health and care' && $os['location'] === 'Lagos');
ck('essentials: the account name is split for the form', MemberSetup::nameParts($uid2, 'Chidi Ade Obi') === ['Chidi', 'Ade Obi']);
$a = $pdo->prepare("SELECT action, detail FROM lms_audit WHERE target = ? AND action LIKE 'profile_essentials%' ORDER BY id DESC");
$a->execute(['user:' . $old]);
$au = $a->fetch(PDO::FETCH_ASSOC) ?: [];
ck('existing: the save is audited by field name, never the values', ($au['action'] ?? '') === 'profile_essentials' && str_contains((string) $au['detail'], 'ec_phone')
    && !str_contains((string) $au['detail'], '0805') && !str_contains((string) $au['detail'], '1995'));
ck('essentials: no date of birth or phone in any profile audit row', !$pdo->query("SELECT COUNT(*) FROM lms_audit WHERE target = 'user:$old' AND (detail LIKE '%1995-06%' OR detail LIKE '%08057%')")->fetchColumn());

/* the portal and the endpoint */
$idx = (string) file_get_contents(AV_ROOT . '/portal/index.php');
$ep = (string) file_get_contents(AV_ROOT . '/portal/profile-setup.php');
ck('portal: until the profile is complete, the setup step is the portal', preg_match("~if \(!\\\$u\).*if \(!MemberSetup::complete\(\(int\) \\\$u\['id'\]\)\) \{ require __DIR__ \. '/setup-step\.php'; exit; \}~s", $idx) === 1);
ck('endpoint: sign-in, CSRF and a rate limit, and the account from the session',
    str_contains($ep, "if (!\$u) json_out") && str_contains($ep, 'av_csrf_require();') && str_contains($ep, "av_rate_ok('member_setup_'") && str_contains($ep, 'MemberOnboarding::submit((int) $u[\'id\'], (string) ($u[\'email\'] ?? \'\')') && !preg_match('~\$_(GET|POST|REQUEST)\[~', $ep));
ck('endpoint: an essentials-only save is taken only from an account whose older profile is done', str_contains($ep, "!empty(\$in['essentials_only']) && MemberSetup::state((int) \$u['id'])['profile_done']"));
