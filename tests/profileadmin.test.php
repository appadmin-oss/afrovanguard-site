<?php
/**
 * tests/profileadmin.test.php — the Studio's management of People profiles, with guards
 * (lib/ProfileAdmin.php, ADR 0027).
 *
 * Pinned: what is typed is checked (name, lengths, photo, email, links); nobody adds,
 * edits, hides or removes their own profile here, nor approves its removal; the form
 * never hides a profile; hiding needs a reason the member is told, and takes the profile
 * off the public page; an admin's removal waits for a second person; every write is in
 * the audit trail; admin/api.php sends all of it through this class, for management only.
 */
declare(strict_types=1);

require_once AV_ROOT . '/lib/people.php';

$pdo = Database::pdo();
av_team_ensure($pdo);
Notifications::ensure();
Approvals::ensure();
AdminRoles::superadmins();   // makes admin_users, which the sole-Super-Admin case below empties and restores
(new ReflectionMethod("AdminAudit", "ensure"))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$boss = "boss.$sfx@afrovanguard.org.ng";        // the Studio admin acting
$other = "other.$sfx@afrovanguard.org.ng";      // a second admin
$memMail = "member.$sfx@example.org";
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, created_at) VALUES (?,?,'','active',?)")->execute(["Member $sfx", $memMail, gmdate('Y-m-d H:i:s')]);
$memUid = (int) $pdo->lastInsertId();
$row = static fn(int $id) => ProfileAdmin::row($pdo, $id);
$audits = static function (string $action, int $id) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?');
    $st->execute([$action, 'team:' . $id]);
    return (int) $st->fetchColumn();
};

/* ── adding, and what is checked ──────────────────────────────────────── */
$add = ProfileAdmin::save($pdo, ['name' => "Ada Profile $sfx", 'role' => 'Volunteer', 'email' => $memMail, 'bio' => 'Ada leads outreach.',
    'socials' => ['li' => 'linkedin.com/in/ada' . $sfx]], $boss);
$id = (int) ($add['id'] ?? 0);
ck('profileadmin: an admin adds a profile', $add['ok'] && $id > 0 && $row($id)['name'] === "Ada Profile $sfx");
ck('profileadmin: …a pasted link without https is taken, as the portal takes it', (json_decode((string) $row($id)['socials'], true)['li'] ?? '') === 'https://linkedin.com/in/ada' . $sfx);
ck('profileadmin: …and it is in the audit trail', $audits('profile_add', $id) === 1);

$bad = static fn(array $in, int $i = 0) => ProfileAdmin::save($pdo, $in + ['id' => $i], $boss);
$r = $bad(['name' => '  ']);
ck('profileadmin: a profile needs a name', !$r['ok'] && $r['code'] === 'invalid' && ProfileAdmin::status($r) === 422);
ck('profileadmin: a bio over the limit is refused', !$bad(['name' => 'X', 'bio' => str_repeat('a', ProfileAdmin::LIMITS['bio'] + 1)])['ok']);
ck('profileadmin: …one at the limit is not', $bad(['name' => "Limit $sfx", 'bio' => str_repeat('a', ProfileAdmin::LIMITS['bio'])])['ok']);
ck('profileadmin: a name over the limit is refused', !$bad(['name' => str_repeat('n', ProfileAdmin::LIMITS['name'] + 1)])['ok']);
foreach (['javascript:alert(1)', 'data:image/png;base64,AAAA', 'http://example.org/a.jpg', '//evil.example/a.jpg', '/uploads/../config.php'] as $p) {
    ck("profileadmin: the photo '$p' is refused", !$bad(['name' => 'X', 'photo' => $p])['ok']);
}
ck('profileadmin: a Studio upload is a photo', ProfileAdmin::photoOk('/uploads/2026/12/ada.jpg'));
ck('profileadmin: an https photo is a photo', ProfileAdmin::photoOk('https://res.cloudinary.com/x/ada.jpg'));
ck('profileadmin: a contact email that is not one is refused', !$bad(['name' => 'X', 'email' => 'not-an-email'])['ok']);
$dup = $bad(['name' => 'Second Ada', 'email' => strtoupper($memMail)]);
ck('profileadmin: one person, one profile: a second profile with the same email is refused', !$dup['ok'] && str_contains($dup['error'], 'already'));
ck('profileadmin: …but the profile keeps its own email when edited', $bad(['name' => "Ada Profile $sfx", 'role' => 'Volunteer', 'email' => $memMail], $id)['ok']);
$link = $bad(['name' => 'X', 'socials' => ['li' => 'https://evil.example/in/ada']]);
ck('profileadmin: a LinkedIn link that is not on LinkedIn is refused', !$link['ok'] && str_contains($link['error'], 'LinkedIn'));
ck('profileadmin: a javascript: link is refused', !$bad(['name' => 'X', 'socials' => ['web' => 'javascript:alert(1)']])['ok']);
ck('profileadmin: a bad public email is refused', !$bad(['name' => 'X', 'socials' => ['email' => 'nope']])['ok']);
$gone = $bad(['name' => 'X'], 99999999);
ck('profileadmin: editing a profile that is gone is a 404, not a new row', !$gone['ok'] && ProfileAdmin::status($gone) === 404);

/* ── editing: logged old → new, and the form never hides ─────────────── */
$ed = ProfileAdmin::save($pdo, ['id' => $id, 'name' => "Ada Profile $sfx", 'role' => 'Media Lead', 'email' => $memMail, 'active' => 0, 'birthday' => '06-22'], $boss);
ck('profileadmin: an edit saves', $ed['ok'] && $row($id)['role'] === 'Media Lead');
ck('profileadmin: …an edit that says active = 0 does not hide the profile (hiding needs a reason)', (int) $row($id)['active'] === 1);
$d = $pdo->query("SELECT diff FROM lms_audit WHERE action = 'profile_edit' AND target = 'team:$id' ORDER BY id DESC LIMIT 1")->fetchColumn();
$d = json_decode((string) $d, true) ?: [];
ck('profileadmin: …the trail says what changed, old → new', ($d['role']['from'] ?? '') === 'Volunteer' && ($d['role']['to'] ?? '') === 'Media Lead');
ck('profileadmin: …and does not write the birthday itself', isset($d['birthday']) && !str_contains((string) json_encode($d['birthday']), '06-22'));

/* ── nobody manages their own profile here ────────────────────────────── */
$own = ProfileAdmin::save($pdo, ['id' => $id, 'name' => 'Me', 'email' => $memMail], $memMail);
ck('profileadmin: editing your own profile here is refused (403)', !$own['ok'] && $own['code'] === 'own_record' && ProfileAdmin::status($own) === 403 && $row($id)['name'] === "Ada Profile $sfx");
$self = ProfileAdmin::save($pdo, ['name' => 'Myself', 'email' => $boss], $boss);
ck('profileadmin: adding a profile with your own email is refused', !$self['ok'] && $self['code'] === 'own_record');
ck('profileadmin: the check is not fooled by capitals', ProfileAdmin::own(['email' => $memMail], [], strtoupper($memMail)));
ck('profileadmin: somebody else is not "own"', !ProfileAdmin::own(['email' => $memMail], [], $boss));
ck('profileadmin: a held run checks the approver too', ProfileAdmin::own(['email' => $memMail], [], "$boss (approved by $memMail)"));
$ownHide = ProfileAdmin::setShown($pdo, $id, false, 'Taking a break', $memMail);
ck('profileadmin: hiding your own profile here is refused', !$ownHide['ok'] && $ownHide['code'] === 'own_record' && (int) $row($id)['active'] === 1);

/* ── hiding and showing ───────────────────────────────────────────────── */
$pdo->prepare('UPDATE team SET listed_consent_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $id]);
ck('profileadmin: (the profile is public to begin with)', (av_team_public_one($pdo, $id)['status'] ?? '') === 'ok');
$nr = ProfileAdmin::setShown($pdo, $id, false, '  ', $boss);
ck('profileadmin: hiding needs a reason', !$nr['ok'] && $nr['code'] === 'invalid' && (int) $row($id)['active'] === 1);
ck('profileadmin: …a reason over the limit is refused', !ProfileAdmin::setShown($pdo, $id, false, str_repeat('r', ProfileAdmin::REASON_MAX + 1), $boss)['ok']);
$h = ProfileAdmin::setShown($pdo, $id, false, 'Asked to <b>step back</b> for now', $boss);
ck('profileadmin: hidden with a reason', $h['ok'] && (int) $row($id)['active'] === 0);
ck('profileadmin: …it is off the public page', (av_team_public_one($pdo, $id)['status'] ?? '') !== 'ok');
$note = $pdo->query("SELECT title, body FROM user_notifications WHERE user_id = $memUid AND kind = 'people_visibility' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
ck('profileadmin: …the member is told, with the reason (tags stripped)', str_contains((string) ($note['body'] ?? ''), 'Asked to step back for now') && !str_contains((string) $note['body'], '<b>'));
ck('profileadmin: …and it is in the audit trail with the reason', $audits('profile_hide', $id) === 1);
ck('profileadmin: hiding a hidden profile changes nothing', (ProfileAdmin::setShown($pdo, $id, false, 'Again and again', $boss)['unchanged'] ?? false) === true && $audits('profile_hide', $id) === 1);
$s = ProfileAdmin::setShown($pdo, $id, true, '', $boss);
ck('profileadmin: shown again, no reason needed', $s['ok'] && (int) $row($id)['active'] === 1 && (av_team_public_one($pdo, $id)['status'] ?? '') === 'ok');
ck('profileadmin: …logged, and the member is told', $audits('profile_show', $id) === 1
    && (int) $pdo->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $memUid AND kind = 'people_visibility'")->fetchColumn() === 2);
ck('profileadmin: hiding a profile that is gone is a 404', ProfileAdmin::status(ProfileAdmin::setShown($pdo, 99999999, false, 'Some reason', $boss)) === 404);

/* ── removing for good ────────────────────────────────────────────────── */
$ownDel = ProfileAdmin::delete($pdo, $id, $memMail, 'superadmin', 0);
ck('profileadmin: removing your own profile is refused', !$ownDel['ok'] && $ownDel['code'] === 'own_record' && $row($id) !== null);
$held = ProfileAdmin::delete($pdo, $id, $boss, 'admin', 0);
ck('profileadmin: an admin\'s removal waits for a second person', ($held['code'] ?? '') === 'approval_pending' && !empty($held['held']) && $row($id) !== null);
$run = static fn(string $op, array $args, string $actor, array $ctx): array => Approvals::runHeld($op, $args, $actor, $ctx);
$byMember = Approvals::decide((int) $held['approval_id'], 'approve', '', $memMail, $run);
ck('profileadmin: the member cannot approve the removal of their own profile', $row($id) !== null
    && (($byMember['result']['code'] ?? '') === 'own_record' || !$byMember['ok']));
$held2 = ProfileAdmin::delete($pdo, $id, $boss, 'admin', 0);
$ok = Approvals::decide((int) $held2['approval_id'], 'approve', '', $other, $run);
ck('profileadmin: approved by a second admin, it is removed', $ok['ok'] && ($ok['status'] ?? '') === 'approved' && $row($id) === null);
ck('profileadmin: …and the trail keeps who it was', $audits('profile_delete', $id) === 1
    && str_contains((string) $pdo->query("SELECT diff FROM lms_audit WHERE action = 'profile_delete' AND target = 'team:$id'")->fetchColumn(), "Ada Profile $sfx"));
ck('profileadmin: removing a profile that is gone is a 404', ProfileAdmin::status(ProfileAdmin::delete($pdo, $id, $boss, 'superadmin', 0)) === 404);

/* A Super Admin with no other Super Admin to ask acts alone (as elsewhere, Batch L2). */
$saved = $pdo->query('SELECT * FROM admin_users')->fetchAll(PDO::FETCH_ASSOC);
$pdo->exec('DELETE FROM admin_users');
$id2 = (int) ProfileAdmin::save($pdo, ['name' => "Solo $sfx"], $boss)['id'];
$solo = ProfileAdmin::delete($pdo, $id2, $boss, 'superadmin', 0);
foreach ($saved as $r) { $pdo->prepare('INSERT INTO admin_users (' . implode(',', array_keys($r)) . ') VALUES (' . implode(',', array_fill(0, count($r), '?')) . ')')->execute(array_values($r)); }
ck('profileadmin: a sole Super Admin removes at once', $solo['ok'] && empty($solo['held']) && $row($id2) === null);

/* ── admin/api.php sends it all through here, for management only ────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
preg_match('/\$managementOnly = \[(.*?)\];/s', $api, $mo);
preg_match('/\$writing = in_array\(\$action, \[(.*?)\]/s', $api, $wr);
foreach (['team_save', 'team_delete', 'team_visibility'] as $a) {
    ck("profileadmin: $a is for management only", str_contains($mo[1] ?? '', "'$a'"));
    ck("profileadmin: $a checks the CSRF token", str_contains($wr[1] ?? '', "'$a'"));
}
ck('profileadmin: the API saves, hides and removes through ProfileAdmin, never straight to the table',
    str_contains($api, 'ProfileAdmin::save(') && str_contains($api, 'ProfileAdmin::setShown(') && str_contains($api, 'ProfileAdmin::delete(')
    && !str_contains($api, 'av_team_save(') && !str_contains($api, 'av_team_delete('));
ck('profileadmin: a held removal runs through ProfileAdmin, as approved', str_contains((string) file_get_contents(AV_ROOT . '/lib/Approvals.php'), "ProfileAdmin::delete(Database::pdo(), (int) (\$args['id'] ?? 0), \$actor, '', 0, true)"));
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('profileadmin: the Studio form sends no "active" flag; the Visibility card hides with a reason', !str_contains($js, "\$('#p_active')") && str_contains($js, "post('team_visibility'"));

/* ══ From the member's own portal ══════════════════════════════════════ */
$pMail = "portal.$sfx@example.org";
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, created_at) VALUES (?,?,'','active',?)")->execute(["Portal $sfx", $pMail, gmdate('Y-m-d H:i:s')]);
$pUid = (int) $pdo->lastInsertId();
$pid = (int) ProfileAdmin::save($pdo, ['name' => "Portal Person $sfx", 'role' => 'Outreach Lead', 'email' => $pMail], $boss)['id'];
$nbr = (int) ProfileAdmin::save($pdo, ['name' => "Neighbour $sfx", 'role' => 'Helper', 'tagline' => 'Untouched'], $boss)['id'];
av_team_opt_in($pdo, $pMail);

$r = ProfileAdmin::saveOwn($pdo, $pMail, ['tagline' => '  Builds <b>bridges</b>  ', 'location' => 'Ikeja, Lagos', 'name' => 'Someone Else', 'role' => 'Chair', 'email' => $boss]);
ck('profileadmin portal: a member saves their own tagline and location (tags stripped)', $r['ok'] && $row($pid)['tagline'] === 'Builds bridges' && $row($pid)['location'] === 'Ikeja, Lagos');
ck('profileadmin portal: …their name, post and email are not theirs to change here', $row($pid)['name'] === "Portal Person $sfx" && $row($pid)['role'] === 'Outreach Lead' && strtolower($row($pid)['email']) === $pMail);
ck('profileadmin portal: …nobody else\'s profile changes', $row($nbr)['tagline'] === 'Untouched');
ck('profileadmin portal: …and it is in the audit trail, as them', $audits('profile_own_edit', $pid) === 1
    && (string) $pdo->query("SELECT actor FROM lms_audit WHERE action = 'profile_own_edit' AND target = 'team:$pid'")->fetchColumn() === $pMail);
ck('profileadmin portal: a tagline over the limit is refused', !ProfileAdmin::saveOwn($pdo, $pMail, ['tagline' => str_repeat('t', ProfileAdmin::LIMITS['tagline'] + 1)])['ok']);
ck('profileadmin portal: a link in the tagline is refused', !ProfileAdmin::saveOwn($pdo, $pMail, ['tagline' => 'See www.spam.example'])['ok']);
ck('profileadmin portal: an address in the location is refused', !ProfileAdmin::saveOwn($pdo, $pMail, ['location' => 'me@spam.example'])['ok']);
ck('profileadmin portal: a member not in the directory is told so (404)', ProfileAdmin::status(ProfileAdmin::saveOwn($pdo, "nobody.$sfx@example.org", ['tagline' => 'x'])) === 404);

$noCard = ProfileAdmin::saveOwn($pdo, $pMail, ['photo' => 'card']);
ck('profileadmin portal: "use my card photo" with no card photo is refused', !$noCard['ok'] && str_contains($noCard['error'], 'member card'));
ck('profileadmin portal: a typed photo address is refused: only keep, card or none', !ProfileAdmin::saveOwn($pdo, $pMail, ['photo' => 'https://evil.example/pixel.gif'])['ok'] && $row($pid)['photo_url'] === '');
Prefs::set($pUid, 'card_photo', 'javascript:alert(1)');
ck('profileadmin portal: a card photo that is not a safe address is refused', !ProfileAdmin::saveOwn($pdo, $pMail, ['photo' => 'card'])['ok']);
Prefs::set($pUid, 'card_photo', "https://res.cloudinary.com/demo/image/upload/v1/card$sfx.jpg");
ck('profileadmin portal: their own card photo goes on their profile', ProfileAdmin::saveOwn($pdo, $pMail, ['photo' => 'card'])['ok'] && str_contains($row($pid)['photo_url'], "card$sfx.jpg"));
ck('profileadmin portal: …and the portal knows they have one', av_team_listing_state($pdo, $pMail)['card_photo'] === true);
ck('profileadmin portal: "no photo" clears it', ProfileAdmin::saveOwn($pdo, $pMail, ['photo' => 'none'])['ok'] && $row($pid)['photo_url'] === '');

/* ── each side's choice stands: the Studio's hide, the member's leaving ── */
ProfileAdmin::setShown($pdo, $pid, false, 'Under review this week', $boss);
av_team_opt_in($pdo, $pMail);
$st = av_team_listing_state($pdo, $pMail);
ck('profileadmin portal: saying yes again does not undo the Studio\'s hide', (int) $row($pid)['active'] === 0 && (av_team_public_one($pdo, $pid)['status'] ?? '') !== 'ok');
ck('profileadmin portal: …the yes is kept, and the member sees the reason', $st['consented'] && !$st['listed'] && $st['held'] === 'Under review this week');
ck('profileadmin portal: the Studio shows it again and it is public, with the reason gone', ProfileAdmin::setShown($pdo, $pid, true, '', $boss)['ok']
    && (av_team_public_one($pdo, $pid)['status'] ?? '') === 'ok' && av_team_listing_state($pdo, $pMail)['held'] === null);
av_team_opt_out($pdo, $pMail);
$back = ProfileAdmin::setShown($pdo, $pid, true, '', $boss);
ck('profileadmin portal: the Studio cannot put back somebody who took themselves off (409)', !$back['ok'] && $back['code'] === 'member_choice'
    && ProfileAdmin::status($back) === 409 && (av_team_public_one($pdo, $pid)['status'] ?? '') !== 'ok');
ck('profileadmin portal: …nor does an edit in the Studio', ProfileAdmin::save($pdo, ['id' => $pid, 'name' => "Portal Person $sfx", 'role' => 'Outreach Lead', 'email' => $pMail, 'active' => 1], $boss)['ok']
    && (int) $row($pid)['active'] === 0);
av_team_opt_in($pdo, $pMail);
ck('profileadmin portal: when they say yes again, they are back', (av_team_public_one($pdo, $pid)['status'] ?? '') === 'ok' && trim((string) $row($pid)['opted_out_at']) === '');

/* The Studio hides a profile while its member is off the page: the hide still holds when they say yes. */
av_team_opt_out($pdo, $pMail);
ck('profileadmin portal: the Studio can hide a profile whose member is off the page', ProfileAdmin::setShown($pdo, $pid, false, 'Photo needs replacing', $boss)['ok']
    && trim((string) $row($pid)['hidden_at']) !== '');
av_team_opt_in($pdo, $pMail);
ck('profileadmin portal: …so their yes does not publish it', (av_team_public_one($pdo, $pid)['status'] ?? '') !== 'ok' && av_team_listing_state($pdo, $pMail)['held'] === 'Photo needs replacing');
ProfileAdmin::setShown($pdo, $pid, true, '', $boss);

/* ── "Remove my profile" ────────────────────────────────────────────────── */
ProfileAdmin::saveOwn($pdo, $pMail, ['tagline' => 'Builds bridges', 'photo' => 'card']);
av_team_set_bio($pdo, $pMail, 'I run outreach in Ikeja.');
av_team_set_socials($pdo, $pMail, ['li' => 'https://www.linkedin.com/in/portal' . $sfx]);
$rm = ProfileAdmin::removeOwn($pdo, $pMail);
$after = $row($pid);
ck('profileadmin portal: "Remove my profile" takes them off the page', $rm['ok'] && (av_team_public_one($pdo, $pid)['status'] ?? '') !== 'ok' && trim((string) $after['listed_consent_at']) === '');
ck('profileadmin portal: …clears what they wrote', $after['bio'] === '' && $after['tagline'] === '' && $after['location'] === '' && $after['photo_url'] === '' && $after['socials'] === '');
ck('profileadmin portal: …keeps their name and post with the Studio', $after['name'] === "Portal Person $sfx" && $after['role'] === 'Outreach Lead');
ck('profileadmin portal: …and the Studio cannot show it again', ProfileAdmin::setShown($pdo, $pid, true, '', $boss)['code'] === 'member_choice');
ck('profileadmin portal: …logged as them, naming what was cleared, not its words', $audits('profile_own_remove', $pid) === 1
    && !str_contains((string) $pdo->query("SELECT detail || diff FROM lms_audit WHERE action = 'profile_own_remove' AND target = 'team:$pid'")->fetchColumn(), 'Ikeja'));
ck('profileadmin portal: removing when not in the directory is a 404', ProfileAdmin::status(ProfileAdmin::removeOwn($pdo, "nobody.$sfx@example.org")) === 404);

/* ── the portal door: their own row only, CSRF, rate-limited ───────────── */
$door = (string) file_get_contents(AV_ROOT . '/portal/people-listing.php');
ck('profileadmin portal: the portal saves details and removes through ProfileAdmin, with the session\'s email',
    str_contains($door, 'ProfileAdmin::saveOwn($pdo, $email,') && str_contains($door, 'ProfileAdmin::removeOwn($pdo, $email)')
    && str_contains($door, "\$email = strtolower(trim((string) (\$u['email'] ?? '')));"));
ck('profileadmin portal: …behind sign-in, the CSRF check and a rate limit',
    strpos($door, "LmsAuth::user()") < strpos($door, 'av_csrf_require();') && strpos($door, 'av_csrf_require();') < strpos($door, 'ProfileAdmin::saveOwn($pdo')
    && str_contains($door, "av_rate_ok('ppl_' . \$action . '_' . \$email, 20, 3600)"));
ck('profileadmin portal: a migration adds the columns, and ensure() does too',
    is_file(AV_ROOT . '/db/migrations/0016_team_hidden_by_staff.php') && str_contains((string) file_get_contents(AV_ROOT . '/lib/people.php'), 'ADD COLUMN opted_out_at'));

$pdo->prepare('DELETE FROM lms_users WHERE id = ?')->execute([$pUid]);
$pdo->prepare('DELETE FROM team WHERE name LIKE ?')->execute(["%$sfx%"]);
$pdo->prepare('DELETE FROM lms_users WHERE id = ?')->execute([$memUid]);
