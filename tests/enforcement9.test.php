<?php
/**
 * tests/enforcement9.test.php — audit fixes, batch 2: a safeguarding concern
 * reaches the right person, and only them.
 *
 *   • Somebody named in words ("Bayo Adeleke", "Mr Okafor") was not matched
 *     to anybody, so a lead or deputy named that way could read the concern
 *     about themselves. Now a full name matches its account, and a reader any
 *     part of whose name is in the text is kept out.
 *   • Digits inside other text (a phone number) were taken for member numbers.
 *   • Readers were fixed when the concern was made: a lead who was replaced
 *     kept reading, the new lead saw nothing. Now who reads is worked out from
 *     the roles as they stand.
 *   • A retaliation check went to the lead even when the lead proposed the
 *     sanction, or was the person the reporter had complained about.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e9 = Database::pdo();
Safeguarding::ensure();
$rolesWere = Safeguarding::roles();
$e9User = static function (string $name, string $role = 'member') use ($e9): int {
    $e9->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p9.test', 'x', $role, 'active']);
    return (int) $e9->lastInsertId();
};
$e9Q = static fn(int $uid): array => array_map(static fn($c) => (int) $c['id'], Safeguarding::queueFor($uid));
$e9Told = static function (int $id, string $like) use ($e9): bool {
    $st = $e9->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$id, $like]);
    return (int) $st->fetchColumn() > 0;
};
$super  = $e9User('Root Nine', 'superadmin');
$lead   = $e9User('Ngozi Okafor');
$deputy = $e9User('Bayo Adeleke');
$dir    = $e9User('Hauwa Bello');
$parent = $e9User('Chinedu Parent');
$as = ['id' => $super, 'role' => 'superadmin'];
Safeguarding::setRole('lead', $lead, $as); Safeguarding::setRole('deputy', $deputy, $as); Safeguarding::setRole('director', $dir, $as);

/* ── Named in words ──────────────────────────────────────────────────── */
$a = Safeguarding::report(['category' => 'conduct', 'facts' => 'The deputy told a girl to stay behind alone after the session.', 'named' => 'Bayo Adeleke'], $parent, 'portal');
ck('enforcement P9: a deputy named by full name cannot read the concern', !in_array($a['id'], $e9Q($deputy), true) && Safeguarding::open($a['id'], $deputy) === null);
ck('enforcement P9: …and, naming a post-holder, it goes to the director', in_array($a['id'], $e9Q($dir), true) && !in_array($a['id'], $e9Q($lead), true));
$b = Safeguarding::report(['category' => 'conduct', 'facts' => 'Shouting at the younger ones and pulling one by the ear.', 'named' => 'Mr Okafor, the tall one'], $parent, 'portal');
ck('enforcement P9: a lead named only by surname cannot read it either', !in_array($b['id'], $e9Q($lead), true) && in_array($b['id'], $e9Q($dir), true));
$c = Safeguarding::report(['category' => 'home', 'facts' => 'Her uncle collects her and she does not want to go with him.', 'named' => 'Uncle Musa'], $parent, 'portal');
ck('enforcement P9: a name that is nobody here leaves the concern with the lead and deputy', in_array($c['id'], $e9Q($lead), true) && in_array($c['id'], $e9Q($deputy), true));

$staffNamed = $e9User('Plain Coordinator', 'coordinator');
$g = Safeguarding::report(['category' => 'conduct', 'facts' => 'Asked a participant for money to keep her place on the programme.', 'named' => 'Plain Coordinator'], $parent, 'portal');
ck('enforcement P9: a member of staff named by full name is matched, so it goes to the director', (string) Safeguarding::get($g['id'])['route'] === 'director'
   && !in_array($g['id'], $e9Q($lead), true) && Safeguarding::open($g['id'], $staffNamed) === null);
$e9->prepare("UPDATE safeguarding_concerns SET route = 'superadmin' WHERE id = ?")->execute([$g['id']]);
ck('enforcement P9: an older concern about a post-holder still goes past the lead', !in_array($g['id'], $e9Q($lead), true) && in_array($g['id'], $e9Q($dir), true));

/* ── Digits inside text are not member numbers ──────────────────────── */
$d = Safeguarding::report(['category' => 'home', 'facts' => 'Her mother called to say she has not come home since Friday.', 'named' => 'call her on 0803 ' . $lead . ' 4567'], $parent, 'portal');
ck('enforcement P9: a phone number that contains somebody\'s number does not name them', (string) Safeguarding::get($d['id'])['named_ids'] === '' && in_array($d['id'], $e9Q($lead), true));
$e = Safeguarding::report(['category' => 'conduct', 'facts' => 'Account number below asked a participant for her home address.', 'named' => '#' . $deputy], $parent, 'portal');
ck('enforcement P9: a member number written on its own still names them', !in_array($e['id'], $e9Q($deputy), true));

/* ── Readers follow the roles ─────────────────────────────────────────── */
$newLead = $e9User('Amaka Eze');
Safeguarding::setRole('lead', $newLead, $as);
ck('enforcement P9: a lead who is replaced stops reading the concerns', !in_array($c['id'], $e9Q($lead), true) && Safeguarding::open($c['id'], $lead) === null);
ck('enforcement P9: the new lead reads them', in_array($c['id'], $e9Q($newLead), true));
ck('enforcement P9: …but the deputy still never reads the one that names them', !in_array($a['id'], $e9Q($deputy), true));

/* ── Retaliation checks go to somebody with no part in it ─────────────── */
$quiet = $e9User('Tolu Reporter');
Safeguarding::report(['category' => 'conduct', 'facts' => 'A volunteer keeps photographing the children on his own phone.', 'named' => 'the photographer'], $quiet, 'portal');
$e9->exec("DELETE FROM user_notifications WHERE title LIKE 'Check for retaliation%'");
Sanctions::propose('probation', $quiet, 'Missed four Saturdays in a row without sending word to anybody.', $newLead, ['payload' => ['until' => '']]);
ck('enforcement P9: the lead who proposes a sanction is not asked to check it is not retaliation', !$e9Told($newLead, 'Check for retaliation%'));
ck('enforcement P9: …the director is', $e9Told($dir, 'Check for retaliation%'));
$e9->exec("DELETE FROM user_notifications WHERE title LIKE 'Check for retaliation%'");
$staff = $staffNamed;
$writer = $e9User('Folake Writer');
Safeguarding::report(['category' => 'conduct', 'facts' => 'The lead locked a boy in the store room as punishment.', 'named' => 'Amaka Eze'], $writer, 'portal');
Sanctions::propose('probation', $writer, 'Missed four Saturdays in a row without sending word to anybody.', $staff, ['payload' => ['until' => '']]);
ck('enforcement P9: a lead the reporter complained about is not asked to judge it', !$e9Told($newLead, 'Check for retaliation%') && !$e9Told($deputy, 'Check for retaliation%')
   && $e9Told($dir, 'Check for retaliation%'));

foreach ($rolesWere as $r => $id) Safeguarding::setRole($r, (int) $id, $as);
