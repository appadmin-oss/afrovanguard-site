<?php
/**
 * tests/peoplephone.test.php — a private phone on People profiles (ADR 0143):
 *   · staff add and change it in the People editor; too short is refused, blank clears it;
 *   · a profile linked to a member account writes the member's own phone too (one number per
 *     person, the one WhatsApp uses), and staff see the account's number;
 *   · never in the public People payload, and the number never goes in the activity log;
 *   · staff cannot change their own profile's phone (own-record), as with any People edit.
 * Run via tests/run.php (provides ck() and reset_users()).
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/people.php';

reset_users();
$pdo = Database::pdo();
av_team_ensure($pdo);
MemberRoster::ensure();
$sfx = random_int(10000, 99999);
$mail = 'phone' . $sfx . '@example.org';
$pdo->prepare("INSERT INTO lms_users (id,name,email,password_hash,role,created_at) VALUES (?,?,?,?,?,?)")->execute([1800, 'Phone Member ' . $sfx, $mail, 'x', 'member', gmdate('Y-m-d H:i:s')]);
$actor = 'Studio Staff <staff' . $sfx . '@example.org>';

/* An unlinked profile */
$r = ProfileAdmin::save($pdo, ['name' => 'No Account ' . $sfx, 'tier' => 'volunteer', 'phone' => '0803 555 0' . substr((string) $sfx, 0, 3)], $actor);
$tid = (int) ($r['id'] ?? 0);
$row = fn(int $id) => $pdo->query("SELECT * FROM team WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
$num = MemberRoster::cleanPhone('0803 555 0' . substr((string) $sfx, 0, 3));
ck('add: a phone is kept on the profile, cleaned', !empty($r['ok']) && $row($tid)['phone'] === $num);
ck('read: staff see it', ProfileAdmin::phoneOf($pdo, $row($tid)) === $num);
$short = ProfileAdmin::save($pdo, ['id' => $tid, 'name' => 'No Account ' . $sfx, 'tier' => 'volunteer', 'phone' => '12 34'], $actor);
ck('refused: too short, and nothing changes', empty($short['ok']) && str_contains((string) $short['error'], 'too short') && $row($tid)['phone'] === $num);
$keep = ProfileAdmin::save($pdo, ['id' => $tid, 'name' => 'No Account ' . $sfx, 'tier' => 'volunteer'], $actor);
ck('a save that does not send a phone keeps it', !empty($keep['ok']) && $row($tid)['phone'] === $num);
ProfileAdmin::save($pdo, ['id' => $tid, 'name' => 'No Account ' . $sfx, 'tier' => 'volunteer', 'phone' => ''], $actor);
ck('blank clears it', $row($tid)['phone'] === '');

/* A profile linked to a member account */
$l = ProfileAdmin::save($pdo, ['name' => 'Phone Member ' . $sfx, 'tier' => 'volunteer', 'email' => $mail, 'phone' => '+234 803 111 ' . substr((string) $sfx, 0, 4)], $actor);
$lid = (int) ($l['id'] ?? 0);
$lnum = MemberRoster::cleanPhone('+234 803 111 ' . substr((string) $sfx, 0, 4));
ck('linked: the member\'s own phone is set too', !empty($l['ok']) && MemberRoster::phoneOf(1800) === $lnum);
MemberRoster::setPhone(1800, '0809 999 ' . substr((string) $sfx, 0, 4));
ck('linked: staff see the account\'s number, the one WhatsApp uses', ProfileAdmin::phoneOf($pdo, $row($lid)) === MemberRoster::cleanPhone('0809 999 ' . substr((string) $sfx, 0, 4)));

/* Private */
$pdo->prepare("UPDATE team SET active = 1, listed_consent_at = ? WHERE id = ?")->execute([gmdate('Y-m-d H:i:s'), $lid]);
$pub = json_encode(av_team_members($pdo));
$dict = av_team_member_dict($row($lid));
ck('private: not in the People data for any page', !array_key_exists('phone', $dict) && !str_contains((string) $pub, $lnum) && !str_contains((string) $pub, '"phone"'));
ck('private: not in the public dict either', !array_key_exists('phone', av_team_public_dict($dict)));
$logged = (string) $pdo->query("SELECT GROUP_CONCAT(detail || ' ' || COALESCE(diff,''), ' ') FROM lms_audit WHERE action = 'profile_phone'")->fetchColumn();
ck('audit: each change is logged, never the number', str_contains($logged, 'Added a phone for') && !str_contains($logged, $lnum) && !str_contains($logged, $num));

/* Own record */
$mine = ProfileAdmin::save($pdo, ['id' => $lid, 'name' => 'Phone Member ' . $sfx, 'tier' => 'volunteer', 'email' => $mail, 'phone' => '0701 000 0000'], 'Them <' . $mail . '>');
ck('own record: staff cannot change their own profile\'s phone', empty($mine['ok']) && ($mine['code'] ?? '') === 'own_record' && MemberRoster::phoneOf(1800) !== MemberRoster::cleanPhone('0701 000 0000'));

/* The Studio */
$api = (string) file_get_contents(dirname(__DIR__) . '/admin/api.php');
$ix = (string) file_get_contents(dirname(__DIR__) . '/admin/index.php');
$js = (string) file_get_contents(dirname(__DIR__) . '/admin/app.js');
ck('studio: the editor reads and sends the phone', str_contains($api, "'phone' => ProfileAdmin::phoneOf(") && str_contains($ix, 'id="p_phone"') && str_contains($js, "phone: (\$('#p_phone')"));
ck('studio: the list never carries phones', !str_contains((string) substr($api, (int) strpos($api, "case 'team_list':"), 2500), 'phone'));
