<?php
/**
 * tests/coinotplaced.test.php — "Your circle" for a member not yet in one (ADR 0142 amendment 4).
 * With generational circles the site places members, so the box says how and when, and never
 * sends them to "Find a circle": while the founding list is loading, they wait for it; afterwards,
 * they are placed within a day; a patron is told they stand outside the circles. Without
 * generational circles, members still find a circle themselves.
 */
declare(strict_types=1);

$db = Database::pdo();
reset_users();
$keepMeta = Database::metaGet(CoiRegister::META);
$keepPend = Database::metaGet(CoiRegister::PENDING);
$resetPatrons = function (): void { $r = new ReflectionProperty(Circles::class, 'patronEmails'); $r->setAccessible(true); $r->setValue(null, null); };
$sfx = bin2hex(random_bytes(3));

AvRules::save(['circles.generational' => '1'], 'test');
Database::metaSet(CoiRegister::META, ''); Database::metaSet(CoiRegister::PENDING, '');
$a = Circles::notPlaced(999001);
ck('waiting for the founding list: says so, and the button explains placement', str_contains($a['text'], 'founding list') && $a['label'] === 'How you are placed' && !str_contains($a['text'], 'Find a circle'));

Database::metaSet(CoiRegister::META, gmdate('Y-m-d H:i:s') . '|test');
$b = Circles::notPlaced(999001);
ck('after the list: the site places them within a day', str_contains($b['text'], 'within a day') && $b['label'] === 'How you are placed');

$email = "patron.$sfx@example.org";
av_team_ensure($db);
$pid = 7000 + random_int(100, 999);
$db->prepare("INSERT INTO lms_users (id,name,email,password_hash,role,created_at) VALUES (?,?,?,?,?,?)")->execute([$pid, "Patron $sfx", $email, 'x', 'member', gmdate('Y-m-d H:i:s')]);
$db->prepare("INSERT INTO team (name, email, tier, active) VALUES (?, ?, 'patron', 1)")->execute(["Patron $sfx", $email]);
$resetPatrons();
$c = Circles::notPlaced($pid);
ck('a patron: told they stand outside the circles, not that they will be placed', str_contains($c['text'], 'patron') && !str_contains($c['text'], 'within a day'));

AvRules::save(['circles.generational' => '0'], 'test');
$d = Circles::notPlaced(999001);
ck('without generational circles: members find one themselves', $d['label'] === 'Find a circle' && str_contains($d['text'], 'not in a circle yet'));

$hub = (string) file_get_contents(AV_ROOT . '/coi/_hub.php'); $pv = (string) file_get_contents(AV_ROOT . '/portal/views/mentorship.php');
ck('both "Your circle" boxes use it', str_contains($hub, 'Circles::notPlaced(') && str_contains($pv, 'Circles::notPlaced(') && !str_contains($hub, '>Find a circle</a></p>'));

$db->prepare('DELETE FROM team WHERE email = ?')->execute([$email]); $db->prepare('DELETE FROM lms_users WHERE id = ?')->execute([$pid]); $resetPatrons();
AvRules::save(['circles.generational' => '1'], 'test');
Database::metaSet(CoiRegister::META, (string) ($keepMeta ?? '')); Database::metaSet(CoiRegister::PENDING, (string) ($keepPend ?? ''));
