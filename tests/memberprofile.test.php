<?php
/**
 * tests/memberprofile.test.php — member profiles (ADR 0029): profession, the open links
 * (personal, business), pictures on one's own profile, projects by how they took part,
 * and meetings counted only when joined before the start.
 *
 * Pinned: each write touches the member's own row only; what is typed is checked; a
 * picture is an image by its bytes, at most MAX, removable only by its owner or by the
 * Studio with a reason (never on the admin's own profile); removing a profile clears its
 * profession and pictures; a late or self-recorded meeting is never counted.
 */
declare(strict_types=1);

require_once AV_ROOT . '/lib/people.php';

$pdo = Database::pdo();
av_team_ensure($pdo);
ProfileGallery::ensure();
Notifications::ensure();
MeetingDiary::ensure();
WorkProjects::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
$sfx = bin2hex(random_bytes(4));
$mine = "mp.$sfx@example.org";
$theirs = "mp2.$sfx@example.org";
$admin = "mpadmin.$sfx@afrovanguard.org.ng";
foreach ([[$mine, "Mira Prof $sfx"], [$theirs, "Tobi Prof $sfx"]] as [$em, $nm]) {
    $pdo->prepare("INSERT INTO team (name, role, email, active) VALUES (?, 'Volunteer', ?, 1)")->execute([$nm, $em]);
}
$tid = (int) $pdo->query("SELECT id FROM team WHERE email = '$mine'")->fetchColumn();
$tid2 = (int) $pdo->query("SELECT id FROM team WHERE email = '$theirs'")->fetchColumn();
$row = static fn(int $id) => ProfileAdmin::row($pdo, $id);
$audits = static function (string $action, int $id) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?');
    $st->execute([$action, 'team:' . $id]);
    return (int) $st->fetchColumn();
};

/* ── profession ─────────────────────────────────────────────────────── */
$r = ProfileAdmin::saveOwn($pdo, $mine, ['profession' => '  Civil   engineer ']);
ck('profession: a member sets their own', $r['ok'] && $row($tid)['profession'] === 'Civil engineer' && $audits('profile_own_edit', $tid) === 1);
ck('profession: …and nobody else\'s', (string) $row($tid2)['profession'] === '');
ck('profession: longer than 120 characters is refused', !ProfileAdmin::saveOwn($pdo, $mine, ['profession' => str_repeat('a', 121)])['ok'] && $row($tid)['profession'] === 'Civil engineer');
ck('profession: a link in it is refused', !ProfileAdmin::saveOwn($pdo, $mine, ['profession' => 'see https://x.example'])['ok']);
ck('profession: tags are stripped', ProfileAdmin::saveOwn($pdo, $mine, ['profession' => '<b>Nurse</b>'])['ok'] && $row($tid)['profession'] === 'Nurse');
ck('profession: it is in the member dict, the listing state and the search checklist (first, flagged important)',
    av_team_member_dict($row($tid))['profession'] === 'Nurse' && av_team_listing_state($pdo, $mine)['profession'] === 'Nurse'
    && (PersonImpact::strength(av_team_member_dict($row($tid)), PersonImpact::forMember($pdo, av_team_member_dict($row($tid))))['items'][0]['important'] ?? false) === true);
ck('profession: the People desk counts a missing one as a gap', str_contains((string) file_get_contents(AV_ROOT . '/lib/PeopleDesk.php'), "=== '' ? 'profession' : ''"));
$keep = av_team_save($pdo, ['id' => $tid, 'name' => "Mira Prof $sfx", 'role' => 'Volunteer', 'email' => $mine]);
ck('profession: a Studio save that does not send it keeps the member\'s', $row($tid)['profession'] === 'Nurse');

/* ── links: personal and business on any https host; networks on their own ─ */
$r = av_team_set_socials($pdo, $mine, ['pl' => 'mira.example.net', 'biz' => 'https://shop.example.com/mira', 'ig' => 'instagram.com/mira', 'fb' => 'https://facebook.com/mira', 'tw' => 'https://x.com/mira', 'web' => 'https://mira.dev']);
$soc = json_decode((string) $row($tid)['socials'], true) ?: [];
ck('links: personal, business, website, Instagram, Facebook and X are saved', $r['ok'] && $soc['pl'] === 'https://mira.example.net' && $soc['biz'] === 'https://shop.example.com/mira' && $soc['ig'] === 'https://instagram.com/mira' && isset($soc['fb'], $soc['tw'], $soc['web']));
ck('links: a business link that is not https is refused', !av_team_set_socials($pdo, $mine, ['biz' => 'http://shop.example.com'])['ok'] && !av_team_set_socials($pdo, $mine, ['pl' => 'javascript:alert(1)'])['ok']);
ck('links: Instagram on another host is still refused', !av_team_set_socials($pdo, $mine, ['ig' => 'https://evil.example/ig'])['ok']);
ck('links: the profile page has an icon for every link a member can set', (bool) array_product(array_map(fn($k) => (int) str_contains((string) file_get_contents(AV_ROOT . '/people/index.php'), "'$k' => '<svg"), array_keys(AV_TEAM_SOCIALS))));

/* ── pictures ───────────────────────────────────────────────────────── */
$png = sys_get_temp_dir() . "/mp-$sfx.png";
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$txt = sys_get_temp_dir() . "/mp-$sfx.txt";
file_put_contents($txt, "<?php echo 'no'; ?>");
$stored = 0;
$put = static function (string $tmp, string $name) use (&$stored, $sfx): array { $stored++; return ['url' => "/uploads/people/$sfx-$stored.png"]; };
$file = static fn(string $p) => ['name' => basename($p), 'tmp_name' => $p, 'error' => UPLOAD_ERR_OK, 'size' => filesize($p)];
$r = ProfileGallery::addOwn($pdo, $mine, $file($png), 'At the Lagos clean-up', $put);
ck('pictures: a member adds one to their own profile', $r['ok'] && count(ProfileGallery::forTeam($pdo, $tid)) === 1 && ProfileGallery::forTeam($pdo, $tid)[0]['caption'] === 'At the Lagos clean-up' && $audits('picture_add', $tid) === 1);
ck('pictures: it is on their own profile only', ProfileGallery::forTeam($pdo, $tid2) === []);
ck('pictures: a file that is not an image, whatever its name, is refused', !ProfileGallery::addOwn($pdo, $mine, ['name' => 'x.png'] + $file($txt), '', $put)['ok']);
ck('pictures: no file is refused', !ProfileGallery::addOwn($pdo, $mine, null, '', $put)['ok']);
ck('pictures: a link in the caption is refused', !ProfileGallery::addOwn($pdo, $mine, $file($png), 'www.spam.example', $put)['ok']);
ck('pictures: a caption over 200 characters is refused', !ProfileGallery::addOwn($pdo, $mine, $file($png), str_repeat('c', 201), $put)['ok']);
ck('pictures: somebody not in the directory adds nothing', ProfileGallery::addOwn($pdo, "nobody.$sfx@example.org", $file($png), '', $put)['code'] === 'not_found');
for ($i = 1; $i < ProfileGallery::MAX; $i++) ProfileGallery::addOwn($pdo, $mine, $file($png), '', $put);
$r = ProfileGallery::addOwn($pdo, $mine, $file($png), '', $put);
ck('pictures: at most ' . ProfileGallery::MAX . ' on a profile', count(ProfileGallery::forTeam($pdo, $tid)) === ProfileGallery::MAX && !$r['ok'] && $r['code'] === 'full');
$pic = ProfileGallery::forTeam($pdo, $tid)[0]['id'];
$r = ProfileGallery::removeOwn($pdo, $theirs, $pic);
ck('pictures: nobody removes a picture from somebody else\'s profile', !$r['ok'] && $r['code'] === 'not_found' && ProfileGallery::get($pdo, $pic) !== null);
ck('pictures: the owner removes their own', ProfileGallery::removeOwn($pdo, $mine, $pic)['ok'] && ProfileGallery::get($pdo, $pic) === null && $audits('picture_remove', $tid) === 1);
$pic = ProfileGallery::forTeam($pdo, $tid)[0]['id'];
ck('pictures: the Studio needs a reason to take one down', !ProfileGallery::removeAsStaff($pdo, $pic, 'no', $admin)['ok'] && ProfileGallery::get($pdo, $pic) !== null);
$r = ProfileGallery::removeAsStaff($pdo, $pic, 'Not suitable for the public page', $mine);
ck('pictures: …and never on the admin\'s own profile', !$r['ok'] && $r['code'] === 'own_record' && ProfileGallery::get($pdo, $pic) !== null);
ck('pictures: …with a reason it comes down, audited', ProfileGallery::removeAsStaff($pdo, $pic, 'Not suitable for the public page', $admin)['ok'] && ProfileGallery::get($pdo, $pic) === null && $audits('picture_remove_staff', $tid) === 1);
ck('pictures: the listing state carries them, and the profile page shows them except for anyone under 18',
    count(av_team_listing_state($pdo, $mine)['pictures']) === ProfileGallery::MAX - 2
    && str_contains((string) file_get_contents(AV_ROOT . '/people/index.php'), "\$pictures = !\$rec['minor'] ? ProfileGallery::forTeam"));

/* ── removing one's profile clears profession and pictures ───────────── */
ProfileAdmin::removeOwn($pdo, $mine);
ck('remove: removing your profile clears your profession and pictures', (string) $row($tid)['profession'] === '' && ProfileGallery::forTeam($pdo, $tid) === []);
ck('privacy: an erasure deletes the pictures on their profile', str_contains((string) file_get_contents(AV_ROOT . '/lib/PrivacyRequests.php'), 'ProfileGallery::clearTeam('));

/* ── projects: led, collaborated on, did alone ───────────────────────── */
ck('projects: the only person on a project did it alone', WorkProjects::how('lead', 1) === 'solo' && WorkProjects::how('member', 1) === 'solo');
ck('projects: a lead with others led it; anyone else collaborated', WorkProjects::how('lead', 3) === 'led' && WorkProjects::how('member', 2) === 'collab');
$p = (string) file_get_contents(AV_ROOT . '/people/index.php');
ck('projects: the profile groups them as Led, Collaborated on, Did alone', str_contains($p, "'led' => 'Led', 'collab' => 'Collaborated on', 'solo' => 'Did alone'"));

/* ── meetings: counted only when joined before the start ─────────────── */
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, created_at) VALUES (?,?,'','active',?)")->execute(["Mira Prof $sfx", $mine, gmdate('Y-m-d H:i:s')]);
$uid = (int) $pdo->lastInsertId();
$ins = $pdo->prepare('INSERT INTO meeting_diary_attendance (diary_id, member_id, name, email, matched_by, on_time, counted, recorded_by, recorded_at) VALUES (?,?,?,?,?,?,?,?,?)');
$base = 900000000 + random_int(0, 9999999);
$ins->execute([$base + 1, $uid, 'Mira', $mine, 'email', 1, 1, 1, gmdate('Y-m-d H:i:s')]);   // on time, recorded by somebody else
$ins->execute([$base + 2, $uid, 'Mira', $mine, 'email', 1, 1, 1, gmdate('Y-m-d H:i:s')]);
$ins->execute([$base + 3, $uid, 'Mira', $mine, 'email', 0, 0, 1, gmdate('Y-m-d H:i:s')]);   // joined late
$ins->execute([$base + 4, $uid, 'Mira', $mine, 'email', 1, 0, $uid, gmdate('Y-m-d H:i:s')]); // recorded themselves
ck('meetings: only meetings joined before the start, recorded by somebody else, count', PersonRecord::meetingsAttended($pdo, $uid) === 2);
ck('meetings: nobody has meetings without an account', PersonRecord::meetingsAttended($pdo, 0) === 0);
ck('meetings: the profile shows them beside tasks done', str_contains($p, '<dt>Meetings attended</dt>') && str_contains($p, 'joined before the start'));

/* ── editing on one's own page ───────────────────────────────────────── */
$ep = (string) file_get_contents(AV_ROOT . '/portal/people-listing.php');
$js = (string) file_get_contents(AV_ROOT . '/people/profile-edit.js');
ck('edit: the profile page loads its editor, revealed only for the profile\'s own member', str_contains($p, "av_asset('/people/profile-edit.js')") && str_contains($p, 'data-ppl-own=') && str_contains($js, "+d.id !== pageId"));
ck('edit: the endpoint adds and removes pictures for the signed-in member only, CSRF-checked and rate-limited',
    preg_match('~av_csrf_require\(\);.*picture_add.*ProfileGallery::addOwn\(\$pdo, \$email~s', $ep) === 1 && str_contains($ep, "av_rate_ok('ppl_pic_'") && str_contains($ep, 'ProfileGallery::removeOwn($pdo, $email'));
ck('edit: the email comes from the session, never the request', !preg_match('~\$email\s*=\s*[^;]*\$_(POST|GET|REQUEST)~', $ep));
ck('edit: the listing state names their own row, which the page compares', av_team_listing_state($pdo, $theirs)['id'] === $tid2);

@unlink($png); @unlink($txt);

$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('studio: taking a picture down is management-only and goes through ProfileGallery::removeAsStaff', str_contains($api, "'team_use_card_photo', 'team_picture_remove',") && str_contains($api, 'ProfileGallery::removeAsStaff(Database::pdo()'));
