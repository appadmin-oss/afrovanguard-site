<?php
/**
 * tests/workprojects.test.php — projects members run, their evidence, reports and the
 * people tagged in them, and face recognition in group photos (lib/WorkProjects.php,
 * lib/FaceMatch.php, ADR 0028).
 *
 * Pinned: who may change a project (leads), add to it (people involved) and take people
 * off it (a lead, or themselves; never the last lead); evidence is typed by its bytes and
 * links are https; drafts are seen by their author and the leads only; a tagged member
 * is told and sees the project on their profile, archived ones never. Faces: only adults
 * who agreed are enrolled or suggested; a suggestion needs a close match clearly ahead of
 * the next person, one person once per photo; descriptors of a group photo are never
 * stored; only whoever added the photo, or a lead, confirms; "Not me" is never suggested
 * again; turning it off deletes the templates and unconfirmed suggestions.
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/PortalNav.php';

$pdo = Database::pdo();
Notifications::ensure();
Birthdays::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
WorkProjects::ensure();
$sfx = bin2hex(random_bytes(4));
$today = gmdate('Y-m-d');
$mk = static function (string $who, int $birthYear = 0) use ($pdo, $sfx): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, role, created_at, birth_year) VALUES (?,?,'','active','member',?,?)")
        ->execute(["$who $sfx", strtolower($who) . ".$sfx@example.org", gmdate('Y-m-d H:i:s'), $birthYear]);
    return (int) $pdo->lastInsertId();
};
$lead = $mk('Lena');
$mem = $mk('Mo');
$out = $mk('Ola');
$ada = $mk('Ada');
$bayo = $mk('Bayo');
$cid = $mk('Cid');
$kid = $mk('Kid', (int) gmdate('Y') - 12);
$pdo->exec("UPDATE face_enrolments SET user_id = -user_id WHERE user_id > 0");   // earlier runs' templates: out of the way
$audits = static function (string $action, int $pid) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?');
    $st->execute([$action, 'project:' . $pid]);
    return (int) $st->fetchColumn();
};
$notes = static function (int $uid, string $kind) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND kind = ?');
    $st->execute([$uid, $kind]);
    return (int) $st->fetchColumn();
};
$tmpFiles = [];
$file = static function (string $bytes, string $name) use (&$tmpFiles): array {
    $t = tempnam(sys_get_temp_dir(), 'avprj');
    file_put_contents($t, $bytes);
    $tmpFiles[] = $t;
    return ['name' => $name, 'tmp_name' => $t, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
};
ob_start(); $im = imagecreatetruecolor(8, 8); imagejpeg($im); $jpeg = (string) ob_get_clean();
$pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";

/* ── who may use it ───────────────────────────────────────────────────── */
ck('workprojects: an org member may use projects', WorkProjects::allowed(['id' => $mem, 'role' => 'member']));
ck('workprojects: a learner who is not a volunteer may not', !WorkProjects::allowed(['id' => 0, 'role' => 'learner']));

/* A Studio admin's own account is often a learner record: they run projects all the same (P49). */
AdminRoles::ensure();
$staffMail = "staff.$sfx@afrovanguard.org.ng";
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, role, created_at) VALUES (?,?,'','active','learner',?)")->execute(["Staff $sfx", $staffMail, gmdate('Y-m-d H:i:s')]);
$staffId = (int) $pdo->lastInsertId();
$staffRow = ['id' => $staffId, 'role' => 'learner', 'email' => $staffMail];
ck('workprojects: before joining the Studio team, a learner account may not use projects', !WorkProjects::allowed($staffRow) && !WorkProjects::staff($staffRow));
$pdo->prepare("INSERT INTO admin_users (email, role, added_by, created_at) VALUES (?, 'admin', 'test', ?)")->execute([$staffMail, gmdate('c')]);
ck('workprojects: on the Studio team, the same account may (WorkProjects::staff)', WorkProjects::staff($staffRow) && WorkProjects::allowed($staffRow));
ck('workprojects: an off-domain address on the team list grants nothing', !WorkProjects::staff(['id' => 0, 'role' => 'learner', 'email' => "staff.$sfx@example.org"]));
$sp = WorkProjects::create($pdo, $staffId, ['title' => "Staff reading club $sfx", 'summary' => 'Run by a member of staff.', 'kind' => 'solo']);
ck('workprojects: a Studio admin starts a project of their own and leads it', $sp['ok'] && WorkProjects::role($pdo, (int) $sp['id'], $staffId) === 'lead');
ck('workprojects: the Studio can name a Studio admin as lead', in_array($staffId, array_column(WorkProjects::findLeads($pdo, "Staff $sfx"), 'id'), true));
ck('workprojects: every portal lists Projects, whoever is signed in (ADR 0058)', PortalNav::visible('projects', ['staff' => true]) && PortalNav::visible('projects', []) && PortalNav::visible('projects', ['ngv' => true]));
ck('workprojects: the portal sets the staff flag from WorkProjects::staff', str_contains((string) file_get_contents(AV_ROOT . '/portal/index.php'), "'staff' => WorkProjects::staff(\$u)"));
$pdo->prepare('DELETE FROM admin_users WHERE email = ?')->execute([$staffMail]);
ck('workprojects: off the team again, the account may not', !WorkProjects::allowed($staffRow));

/* A vanguard's account is often a learner record nobody has confirmed as a member (ADR 0058). */
$vgMail = "vanguard.$sfx@example.org";
$pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, role, created_at) VALUES (?,?,'','active','learner',?)")->execute(["Vanguard $sfx", $vgMail, gmdate('Y-m-d H:i:s')]);
$vgId = (int) $pdo->lastInsertId();
$vgRow = ['id' => $vgId, 'role' => 'learner', 'email' => $vgMail];
ck('workprojects: before the programme, a learner account may not use projects', !WorkProjects::allowed($vgRow));
NgvDb::pdo()->prepare("INSERT INTO ngv_participants (member_id, name, email, status, start_date, created_at, updated_at) VALUES (?, ?, ?, 'active', ?, ?, ?)")
    ->execute([$vgId, "Vanguard $sfx", $vgMail, $today, $today, $today]);
ck('workprojects: an active NextGen Vanguard may use projects though not confirmed as a member', NgvMember::isVanguard($vgId) && WorkProjects::allowed($vgRow));
$vgP = WorkProjects::create($pdo, $vgId, ['title' => "Vanguard reading drive $sfx", 'summary' => 'Run by a vanguard.', 'kind' => 'solo']);
ck('workprojects: a vanguard starts a project and leads it', $vgP['ok'] && WorkProjects::role($pdo, (int) $vgP['id'], $vgId) === 'lead');
ck('workprojects: a vanguard can be named as a lead', in_array($vgId, array_column(WorkProjects::findLeads($pdo, "Vanguard $sfx"), 'id'), true));
MemberVerification::decline($vgId, 'test: declined', 'test');
MemberVerification::forget($vgId);
ck('workprojects: declined as a member, a vanguard may not', !WorkProjects::allowed($vgRow));
ck('workprojects: nor is a declined vanguard offered as a lead', !in_array($vgId, array_column(WorkProjects::findLeads($pdo, "Vanguard $sfx"), 'id'), true));
NgvDb::pdo()->prepare('DELETE FROM ngv_participants WHERE member_id = ?')->execute([$vgId]);

/* Somebody who may not run projects finds the section, told why and how, never the form. */
$prjView = static function (array $u): string { ob_start(); require AV_ROOT . '/portal/views/projects.php'; return (string) ob_get_clean(); };
$lockedHtml = $prjView(['id' => 0, 'role' => 'learner', 'email' => '']);
ck('workprojects: an unconfirmed account sees why Projects are closed', str_contains($lockedHtml, 'Projects open once your membership is confirmed') && str_contains($lockedHtml, 'href="#membership"'));
ck('workprojects: and gets no project app or form', !str_contains($lockedHtml, 'id="prjApp"') && !str_contains($lockedHtml, 'data-prj-create'));
$declHtml = $prjView($vgRow);
ck('workprojects: a declined account is told plainly, with no waiting chip', str_contains($declHtml, 'Projects are for members') && !str_contains($declHtml, 'Waiting'));
$openHtml = $prjView(['id' => $mem, 'role' => 'member', 'email' => '']);
ck('workprojects: a member gets the app', str_contains($openHtml, 'id="prjApp"') && !str_contains($openHtml, 'prj-locked'));

/* ── starting a project, and what is checked ─────────────────────────── */
$parents = WorkProjects::parents();
$parentId = (int) (array_key_first($parents) ?? 0);
$c = WorkProjects::create($pdo, $lead, ['title' => "Lagos outreach $sfx", 'summary' => "Two days <b>in</b> Ikeja.", 'parent_id' => $parentId,
    'starts_on' => '2026-03-01', 'ends_on' => '2026-03-02', 'location' => 'Ikeja']);
$pid = (int) ($c['id'] ?? 0);
ck('workprojects: a member starts a project', $c['ok'] && $pid > 0);
ck('workprojects: …and is its lead', WorkProjects::role($pdo, $pid, $lead) === 'lead');
ck('workprojects: …tags are stripped from what is typed', WorkProjects::get($pdo, $pid)['summary'] === 'Two days in Ikeja.');
ck('workprojects: …and it is in the audit trail', $audits('project_create', $pid) === 1);
$bad = static fn(array $in) => WorkProjects::create($pdo, $lead, $in + ['title' => "Valid title $sfx"]);
ck('workprojects: a title under 4 characters is refused', !$bad(['title' => 'abc'])['ok']);
ck('workprojects: a title over 120 characters is refused', !$bad(['title' => str_repeat('t', 121)])['ok']);
ck('workprojects: a summary over 2,000 characters is refused', !$bad(['summary' => str_repeat('s', 2001)])['ok']);
ck('workprojects: a parent that is not one of Afrovanguard\'s projects is refused', !$bad(['parent_id' => 987654])['ok']);
ck('workprojects: a date that is not a date is refused', !$bad(['starts_on' => '2026-02-30'])['ok']);
ck('workprojects: ending before it starts is refused', !$bad(['starts_on' => '2026-03-02', 'ends_on' => '2026-03-01'])['ok']);
$r = $bad(['title' => 'x']);
ck('workprojects: a refusal is a 422', $r['code'] === 'invalid' && WorkProjects::status($r) === 422);
ck('workprojects: nobody signed in starts nothing (401)', WorkProjects::status(WorkProjects::create($pdo, 0, ['title' => 'Signed out'])) === 401);

/* ── editing: leads only ─────────────────────────────────────────────── */
$r = WorkProjects::update($pdo, $pid, $out, ['title' => 'Taken over']);
ck('workprojects: somebody not involved cannot edit (403)', !$r['ok'] && WorkProjects::status($r) === 403 && WorkProjects::get($pdo, $pid)['title'] === "Lagos outreach $sfx");
ck('workprojects: a lead edits', WorkProjects::update($pdo, $pid, $lead, ['location' => 'Ikeja, Lagos'])['ok'] && WorkProjects::get($pdo, $pid)['location'] === 'Ikeja, Lagos');
ck('workprojects: …logged old → new', $audits('project_edit', $pid) === 1);
ck('workprojects: a status that is not one is refused', !WorkProjects::update($pdo, $pid, $lead, ['status' => 'deleted'])['ok']);
ck('workprojects: editing a project that is gone is a 404', WorkProjects::status(WorkProjects::update($pdo, 99999999, $lead, [])) === 404);

/* ── tagging people ──────────────────────────────────────────────────── */
$r = WorkProjects::tag($pdo, $pid, $mem, $out);
ck('workprojects: somebody who is not a lead cannot tag (403)', !$r['ok'] && $r['code'] === 'not_lead' && WorkProjects::role($pdo, $pid, $out) === '');
ck('workprojects: a lead tags a member', WorkProjects::tag($pdo, $pid, $lead, $mem)['ok'] && WorkProjects::role($pdo, $pid, $mem) === 'member');
ck('workprojects: …who is told', $notes($mem, 'project_tag') === 1);
ck('workprojects: …once', WorkProjects::tag($pdo, $pid, $lead, $mem)['ok'] && $notes($mem, 'project_tag') === 1);
ck('workprojects: tagging somebody who is not an active member is refused', !WorkProjects::tag($pdo, $pid, $lead, 99999999)['ok']);
ck('workprojects: a role that is not one is refused', !WorkProjects::tag($pdo, $pid, $lead, $out, 'owner')['ok']);
$r = WorkProjects::tag($pdo, $pid, $lead, $lead, 'member');
ck('workprojects: the last lead cannot step down to member', !$r['ok'] && $r['code'] === 'last_lead' && WorkProjects::status($r) === 409);
$r = WorkProjects::untag($pdo, $pid, $lead, $lead);
ck('workprojects: the last lead cannot leave', !$r['ok'] && $r['code'] === 'last_lead' && WorkProjects::role($pdo, $pid, $lead) === 'lead');
ck('workprojects: a member cannot take somebody else off', !WorkProjects::untag($pdo, $pid, $mem, $lead)['ok']);
WorkProjects::tag($pdo, $pid, $lead, $cid);
$r = WorkProjects::untag($pdo, $pid, $mem, $cid);
ck('workprojects: …not even another member', !$r['ok'] && $r['code'] === 'not_lead' && WorkProjects::role($pdo, $pid, $cid) === 'member');
ck('workprojects: a lead takes a member off', WorkProjects::untag($pdo, $pid, $lead, $cid)['ok'] && WorkProjects::role($pdo, $pid, $cid) === '');

/* ── the profile ─────────────────────────────────────────────────────── */
$inv = WorkProjects::involvedFor($pdo, $mem);
ck('workprojects: a tagged member has the project on their profile', count($inv) === 1 && $inv[0]['title'] === "Lagos outreach $sfx" && $inv[0]['role'] === 'Took part');
ck('workprojects: …with the Afrovanguard project it sits under', $parentId === 0 || $inv[0]['parent'] === $parents[$parentId]);
ck('workprojects: …and its date', $inv[0]['date'] === '2026-03-01');
ck('workprojects: PersonRecord reads it for the profile, published projects only', str_contains((string) file_get_contents(AV_ROOT . '/lib/PersonRecord.php'), 'WorkProjects::involvedFor($pdo, $uid, true)'));
ck('workprojects: …only where the rest of the work record shows ($work)', (bool) preg_match('/\$involved\s*=\s*\$work\s*&&/', (string) file_get_contents(AV_ROOT . '/lib/PersonRecord.php')));
ck('workprojects: the People page shows it', str_contains((string) file_get_contents(AV_ROOT . '/people/index.php'), "\$rec['involved']"));

/* ── evidence ────────────────────────────────────────────────────────── */
$r = WorkProjects::addEvidence($pdo, $pid, $out, 'link', null, 'https://example.org/a', '');
ck('workprojects: somebody not involved cannot add evidence (403)', !$r['ok'] && WorkProjects::status($r) === 403);
ck('workprojects: a link must be https', !WorkProjects::addEvidence($pdo, $pid, $mem, 'link', null, 'http://example.org/a', '')['ok']);
ck('workprojects: a javascript: link is refused', !WorkProjects::addEvidence($pdo, $pid, $mem, 'link', null, 'javascript:alert(1)', '')['ok']);
ck('workprojects: a kind that is not one is refused', !WorkProjects::addEvidence($pdo, $pid, $mem, 'video', null, 'https://example.org/a', '')['ok']);
ck('workprojects: a caption over 300 characters is refused', !WorkProjects::addEvidence($pdo, $pid, $mem, 'link', null, 'https://example.org/a', str_repeat('c', 301))['ok']);
$link = WorkProjects::addEvidence($pdo, $pid, $mem, 'link', null, 'https://example.org/report', 'Press');
ck('workprojects: a member involved adds a link', $link['ok']);
ck('workprojects: a PDF is not a photo', !WorkProjects::addEvidence($pdo, $pid, $mem, 'photo', $file($pdf, 'x.jpg'), '', '')['ok']);
ck('workprojects: text named .jpg is not a photo', !WorkProjects::addEvidence($pdo, $pid, $mem, 'photo', $file('<?php echo 1;', 'x.jpg'), '', '')['ok']);
ck('workprojects: a JPEG is not a document', !WorkProjects::addEvidence($pdo, $pid, $mem, 'document', $file($jpeg, 'x.pdf'), '', '')['ok']);
ck('workprojects: no file is refused', !WorkProjects::addEvidence($pdo, $pid, $mem, 'photo', null, '', '')['ok']);
$photo = WorkProjects::addEvidence($pdo, $pid, $mem, 'photo', $file($jpeg, 'group.jpg'), '', 'The team');
$doc = WorkProjects::addEvidence($pdo, $pid, $lead, 'document', $file($pdf, 'plan.pdf'), '', 'Plan');
ck('workprojects: a JPEG is a photo', $photo['ok'] && (int) $photo['id'] > 0);
ck('workprojects: a PDF is a document', $doc['ok']);
$eid = (int) $photo['id'];
ck('workprojects: …in the audit trail', $audits('evidence_add', $pid) === 3);
$r = WorkProjects::removeEvidence($pdo, (int) $doc['id'], $mem);
ck('workprojects: a member cannot remove what somebody else added', !$r['ok'] && WorkProjects::evidence($pdo, (int) $doc['id']) !== null);
ck('workprojects: whoever added it removes it', WorkProjects::removeEvidence($pdo, (int) $link['id'], $mem)['ok'] && WorkProjects::evidence($pdo, (int) $link['id']) === null);
ck('workprojects: a lead removes anyone\'s', WorkProjects::removeEvidence($pdo, (int) $doc['id'], $lead)['ok']);

/* ── reports ─────────────────────────────────────────────────────────── */
$r = WorkProjects::saveReport($pdo, $pid, $out, ['title' => 'Mine', 'body' => str_repeat('x', 30)]);
ck('workprojects: somebody not involved cannot write a report', !$r['ok'] && $r['code'] === 'not_involved');
ck('workprojects: a report under 20 characters is refused', !WorkProjects::saveReport($pdo, $pid, $mem, ['title' => 'Day one', 'body' => 'Too short'])['ok']);
$rep = WorkProjects::saveReport($pdo, $pid, $mem, ['title' => 'Day one', 'body' => 'We met forty young people in Ikeja.']);
$rid = (int) ($rep['id'] ?? 0);
ck('workprojects: a member writes a draft', $rep['ok'] && WorkProjects::report($pdo, $rid)['status'] === 'draft');
WorkProjects::tag($pdo, $pid, $lead, $bayo);
$seen = static fn(int $who) => array_column(WorkProjects::detail($pdo, $pid, $who)['reports'] ?? [], 'id');
ck('workprojects: a draft is seen by its author', in_array($rid, $seen($mem), true));
ck('workprojects: …and the leads', in_array($rid, $seen($lead), true));
ck('workprojects: …not by others involved', !in_array($rid, $seen($bayo), true));
ck('workprojects: …nor by people outside it', !in_array($rid, $seen($out), true));
ck('workprojects: another member cannot edit somebody\'s draft', !WorkProjects::saveReport($pdo, $pid, $bayo, ['id' => $rid, 'title' => 'Mine now', 'body' => str_repeat('y', 30)])['ok']);
ck('workprojects: …nor remove it', !WorkProjects::removeReport($pdo, $rid, $bayo)['ok'] && WorkProjects::report($pdo, $rid) !== null);
$r = WorkProjects::publishReport($pdo, $rid, $mem);
ck('workprojects: its author cannot publish it', !$r['ok'] && $r['code'] === 'not_lead');
ck('workprojects: a lead publishes it', WorkProjects::publishReport($pdo, $rid, $lead)['ok'] && WorkProjects::report($pdo, $rid)['status'] === 'published');
ck('workprojects: …then everybody who can see the project reads it', in_array($rid, $seen($out), true));
ck('workprojects: …and its author no longer changes it', !WorkProjects::saveReport($pdo, $pid, $mem, ['id' => $rid, 'title' => 'Day one', 'body' => str_repeat('z', 30)])['ok']);
ck('workprojects: …nor removes it', !WorkProjects::removeReport($pdo, $rid, $mem)['ok']);
ck('workprojects: a lead removes it', WorkProjects::removeReport($pdo, $rid, $lead)['ok'] && WorkProjects::report($pdo, $rid) === null);

/* ── faces: turning it on ────────────────────────────────────────────── */
$v = static function (int $k, float $x): array { $a = array_fill(0, 128, 0.0); $a[$k] = $x; return $a; };
ck('facematch: 128 numbers within [-1, 1] are a descriptor', FaceMatch::valid($v(0, 0.5)));
ck('facematch: 127 are not', !FaceMatch::valid(array_fill(0, 127, 0.0)));
ck('facematch: a number over 1 is not', !FaceMatch::valid($v(3, 1.5)));
ck('facematch: NAN is not', !FaceMatch::valid($v(3, NAN)));
ck('facematch: strings are not', !FaceMatch::valid(array_fill(0, 128, '0.1')));
ck('facematch: keys out of order are not', !FaceMatch::valid(array_combine(range(1, 128), array_fill(0, 128, 0.0))));
$r = FaceMatch::enrol($pdo, $ada, [$v(0, 0.9)], false, $today);
ck('facematch: without agreeing, nothing is enrolled', !$r['ok'] && $r['code'] === 'no_consent' && !FaceMatch::enrolled($pdo, $ada));
$r = FaceMatch::enrol($pdo, $kid, [$v(2, 0.9)], true, $today);
ck('facematch: a member under 18 cannot turn it on', !$r['ok'] && $r['code'] === 'minor' && !FaceMatch::enrolled($pdo, $kid));
ck('facematch: no templates is refused', !FaceMatch::enrol($pdo, $ada, [], true, $today)['ok']);
ck('facematch: more than five is refused', !FaceMatch::enrol($pdo, $ada, array_fill(0, 6, $v(0, 0.9)), true, $today)['ok']);
ck('facematch: a bad template is refused', !FaceMatch::enrol($pdo, $ada, [$v(0, 0.9), [1, 2]], true, $today)['ok']);
ck('facematch: an adult who agrees is enrolled', FaceMatch::enrol($pdo, $ada, [$v(0, 0.9), $v(0, 0.92)], true, $today)['ok'] && FaceMatch::enrolled($pdo, $ada));
$st = $pdo->prepare('SELECT COUNT(*), MAX(consent_text) FROM face_enrolments WHERE user_id = ?');
$st->execute([$ada]);
[$n, $words] = $st->fetch(PDO::FETCH_NUM);
ck('facematch: …with the words they agreed to', (int) $n === 2 && $words === FaceMatch::CONSENT);
ck('facematch: enrolling again replaces, not adds', FaceMatch::enrol($pdo, $ada, [$v(0, 0.9)], true, $today)['ok'] && (function () use ($pdo, $ada) { $s = $pdo->prepare('SELECT COUNT(*) FROM face_enrolments WHERE user_id = ?'); $s->execute([$ada]); return (int) $s->fetchColumn() === 1; })());
FaceMatch::enrol($pdo, $bayo, [$v(1, 0.9)], true, $today);
/* A child's template, as if their age became known after enrolling. */
$pdo->prepare('INSERT INTO face_enrolments (user_id, descriptor, model, consent_text, consented_at) VALUES (?,?,?,?,?)')
    ->execute([$kid, json_encode($v(2, 0.9)), FaceMatch::MODEL, FaceMatch::CONSENT, gmdate('Y-m-d H:i:s')]);

/* ── faces: matching ─────────────────────────────────────────────────── */
$m = FaceMatch::match($pdo, [$v(0, 0.8)], $today);
ck('facematch: a close face is matched to the right member', ($m[0]['uid'] ?? 0) === $ada);
ck('facematch: a face past the threshold is nobody', FaceMatch::match($pdo, [$v(0, 0.35)], $today)[0] === null);
ck('facematch: a child is never suggested, even with a template', FaceMatch::match($pdo, [$v(2, 0.9)], $today)[0] === null);
ck('facematch: somebody who said "Not me" for that face is not suggested', FaceMatch::match($pdo, [$v(0, 0.8)], $today, [], [[$ada]])[0] === null);
ck('facematch: somebody already confirmed in the photo is not suggested', FaceMatch::match($pdo, [$v(0, 0.8)], $today, [$ada])[0] === null);
$m = FaceMatch::match($pdo, [$v(0, 0.8), $v(0, 0.85)], $today);
ck('facematch: one person once per photo, to the closer face', $m[0] === null && ($m[1]['uid'] ?? 0) === $ada);
$m = FaceMatch::match($pdo, [$v(0, 0.8), $v(1, 0.85)], $today);
ck('facematch: two people in one photo are both found', ($m[0]['uid'] ?? 0) === $ada && ($m[1]['uid'] ?? 0) === $bayo);
FaceMatch::enrol($pdo, $cid, [$v(0, 0.84)], true, $today);
ck('facematch: two people too alike for a face: nobody is suggested', FaceMatch::match($pdo, [$v(0, 0.87)], $today)[0] === null);
ck('facematch: …but one clearly closer is', (FaceMatch::match($pdo, [$v(0, 0.78)], $today)[0]['uid'] ?? 0) === $cid);
FaceMatch::withdraw($pdo, $cid);

/* ── faces: reading a group photo ────────────────────────────────────── */
$faces = [['box' => [0.1, 0.1, 0.2, 0.2], 'descriptor' => $v(0, 0.8)], ['box' => [0.5, 0.1, 0.2, 0.2], 'descriptor' => $v(1, 0.85)],
          ['box' => [0.7, 0.5, 0.2, 0.2], 'descriptor' => $v(5, 0.9)]];
$r = FaceMatch::analyse($pdo, $eid, $out, $faces, $today);
ck('facematch: somebody not involved cannot read a photo', !$r['ok'] && $r['code'] === 'not_involved' && FaceMatch::faces($pdo, $eid) === []);
ck('facematch: a box outside the photo is refused', !FaceMatch::analyse($pdo, $eid, $mem, [['box' => [0.9, 0.1, 0.2, 0.2], 'descriptor' => $v(0, 0.8)]], $today)['ok']);
ck('facematch: more than 60 faces is refused', !FaceMatch::analyse($pdo, $eid, $mem, array_fill(0, 61, $faces[2]), $today)['ok']);
$r = FaceMatch::analyse($pdo, $eid, $mem, $faces, $today);
ck('facematch: a member involved reads the photo', $r['ok'] && $r['faces'] === 3 && $r['suggested'] === 2);
$byStatus = static fn(string $s) => array_values(array_filter(FaceMatch::faces($pdo, $eid), static fn($f) => $f['status'] === $s));
ck('facematch: …Ada and Bayo are suggested, the stranger is unknown', array_map('intval', array_column($byStatus('suggested'), 'person_id')) === [$ada, $bayo] && count($byStatus('unknown')) === 1);
$row = $pdo->query('SELECT * FROM work_photo_faces WHERE evidence_id = ' . $eid . ' LIMIT 1')->fetch(PDO::FETCH_ASSOC);
ck('facematch: no descriptor of a face in the photo is stored', !str_contains(json_encode($row), '0.85') && !isset($row['descriptor']));
ck('facematch: the photo is marked as read', WorkProjects::evidence($pdo, $eid)['analysed_at'] !== '');
ck('facematch: no API returns templates', !str_contains((string) file_get_contents(AV_ROOT . '/portal/projects.php'), 'face_enrolments'));

/* who sees a suggestion */
$faceOf = static function (int $viewer, int $person) use ($pdo, $pid, $eid): ?array {
    foreach (WorkProjects::detail($pdo, $pid, $viewer)['evidence'] ?? [] as $e) if ($e['id'] === $eid) foreach ($e['faces'] as $f) if ($f['person'] === $person) return $f;
    return null;
};
ck('facematch: whoever added the photo sees the suggestion', $faceOf($mem, $ada) !== null);
ck('facematch: …a lead does', $faceOf($lead, $ada) !== null);
ck('facematch: …the person suggested does, as theirs', ($faceOf($ada, $ada)['mine'] ?? false) === true);
ck('facematch: …nobody else does', $faceOf($bayo, $ada) === null && $faceOf($out, $ada) === null);

/* deciding */
$adaFace = (int) $byStatus('suggested')[0]['id'];
$bayoFace = (int) $byStatus('suggested')[1]['id'];
$strFace = (int) $byStatus('unknown')[0]['id'];
$r = FaceMatch::confirm($pdo, $adaFace, $bayo, 0, $today);
ck('facematch: somebody who did not add the photo, and is not a lead, cannot confirm', !$r['ok'] && $r['code'] === 'not_lead' && FaceMatch::face($pdo, $adaFace)['status'] === 'suggested');
ck('facematch: whoever added it confirms the suggestion', FaceMatch::confirm($pdo, $adaFace, $mem, 0, $today)['ok'] && FaceMatch::face($pdo, $adaFace)['status'] === 'confirmed');
ck('facematch: …which tags them in the project, from the photo', WorkProjects::role($pdo, $pid, $ada) === 'member'
    && $pdo->query("SELECT source FROM work_project_people WHERE project_id = $pid AND user_id = $ada")->fetchColumn() === 'photo');
ck('facematch: …and tells them', $notes($ada, 'project_photo') === 1);
ck('facematch: …in the audit trail', $audits('face_confirm', $pid) === 1);
$r = FaceMatch::confirm($pdo, $strFace, $lead, $ada, $today);
ck('facematch: the same person twice in one photo is refused', !$r['ok'] && FaceMatch::face($pdo, $strFace)['status'] === 'unknown');
$r = FaceMatch::confirm($pdo, $strFace, $lead, $kid, $today);
ck('facematch: a child is not tagged by hand either', !$r['ok'] && $r['code'] === 'minor' && WorkProjects::role($pdo, $pid, $kid) === '');
ck('facematch: confirming nobody is refused', !FaceMatch::confirm($pdo, $strFace, $lead, 0, $today)['ok']);
ck('facematch: a stranger can be named by hand', FaceMatch::confirm($pdo, $strFace, $lead, $out, $today)['ok'] && WorkProjects::role($pdo, $pid, $out) === 'member');
$r = FaceMatch::notMe($pdo, $strFace, $bayo);
ck('facematch: only the person tagged says "Not me"', !$r['ok'] && $r['code'] === 'not_yours' && WorkProjects::status($r) === 403);
ck('facematch: the person tagged says "Not me"', FaceMatch::notMe($pdo, $strFace, $out)['ok'] && FaceMatch::face($pdo, $strFace)['status'] === 'unknown');
ck('facematch: …and cannot then be confirmed for it', !FaceMatch::confirm($pdo, $strFace, $lead, $out, $today)['ok']);
ck('facematch: a suggestion is rejected by whoever added the photo', FaceMatch::reject($pdo, $bayoFace, $mem)['ok'] && FaceMatch::face($pdo, $bayoFace)['status'] === 'unknown');
ck('facematch: …only by them or a lead', !FaceMatch::reject($pdo, $adaFace, $out)['ok']);
FaceMatch::analyse($pdo, $eid, $mem, $faces, $today);
ck('facematch: read again, a confirmed face stays confirmed', FaceMatch::face($pdo, $adaFace)['status'] === 'confirmed');
ck('facematch: …and is not read twice', count(FaceMatch::faces($pdo, $eid)) === 3);
ck('facematch: …a rejected suggestion is not made again', !in_array($bayo, array_map('intval', array_column($byStatus('suggested'), 'person_id')), true));
FaceMatch::analyse($pdo, $eid, $mem, $faces, $today);
ck('facematch: …nor on the read after that', !in_array($bayo, array_map('intval', array_column($byStatus('suggested'), 'person_id')), true));
$again = array_values(array_filter(FaceMatch::faces($pdo, $eid), static fn($f) => json_decode((string) $f['box'], true) === [0.7, 0.5, 0.2, 0.2]))[0] ?? null;
ck('facematch: …and "Not me" holds for the face across reads', $again && !FaceMatch::confirm($pdo, (int) $again['id'], $lead, $out, $today)['ok']);

/* untag clears faces; withdrawing deletes templates and unconfirmed suggestions */
WorkProjects::untag($pdo, $pid, $ada, $ada);
ck('facematch: taking yourself off a project clears your tags in its photos', FaceMatch::face($pdo, $adaFace)['status'] === 'unknown' && (int) FaceMatch::face($pdo, $adaFace)['person_id'] === 0);
FaceMatch::analyse($pdo, $eid, $mem, [['box' => [0.1, 0.1, 0.2, 0.2], 'descriptor' => $v(0, 0.8)]], $today);
ck('facematch: (Ada suggested again in a fresh read)', in_array($ada, array_map('intval', array_column($byStatus('suggested'), 'person_id')), true));
FaceMatch::withdraw($pdo, $ada);
ck('facematch: turning it off deletes the templates', !FaceMatch::enrolled($pdo, $ada));
ck('facematch: …and every unconfirmed suggestion of them', !in_array($ada, array_map('intval', array_column(FaceMatch::faces($pdo, $eid), 'person_id')), true));
ck('facematch: …so they are not suggested again', FaceMatch::match($pdo, [$v(0, 0.8)], $today)[0] === null);
ck('facematch: a privacy erasure deletes templates', in_array('face_enrolments', (new ReflectionClassConstant('PrivacyRequests', 'DELETE'))->getValue(), true));

/* ── archive, profile, and leaving ───────────────────────────────────── */
WorkProjects::update($pdo, $pid, $lead, ['status' => 'archived']);
ck('workprojects: an archived project leaves the profile', WorkProjects::involvedFor($pdo, $mem) === []);
ck('workprojects: …and is hidden from people outside it', WorkProjects::detail($pdo, $pid, $bayo) !== null && WorkProjects::detail($pdo, $pid, $cid) === null);
ck('workprojects: …and from their list', !in_array($pid, array_column(WorkProjects::listFor($pdo, $cid), 'id'), true));
$r = WorkProjects::addEvidence($pdo, $pid, $mem, 'link', null, 'https://example.org/late', '');
ck('workprojects: nothing is added to an archived project', !$r['ok'] && $r['code'] === 'archived');
ck('workprojects: a member takes themselves off', WorkProjects::untag($pdo, $pid, $mem, $mem)['ok'] && WorkProjects::role($pdo, $pid, $mem) === '');
WorkProjects::tag($pdo, $pid, $lead, $bayo, 'lead');
ck('workprojects: with a second lead, the first may step down', WorkProjects::untag($pdo, $pid, $lead, $lead)['ok']);

/* ── the portal ──────────────────────────────────────────────────────── */
$ep = (string) file_get_contents(AV_ROOT . '/portal/projects.php');
ck('workprojects: the endpoint is for members and volunteers', str_contains($ep, 'WorkProjects::allowed($u)'));
ck('workprojects: …every POST checks the CSRF token before any action', ($a = strpos($ep, 'av_csrf_require()')) !== false && $a < strpos($ep, 'switch ($action)'));
ck('workprojects: …and is rate-limited', ($b = strpos($ep, "av_rate_ok('proj_' . \$action")) !== false && $b < strpos($ep, 'switch ($action)'));
ck('workprojects: …turning faces on needs agree === true', str_contains($ep, "(\$in['agree'] ?? false) === true"));
ck('workprojects: …and no SQL in the page', !preg_match('/\b(SELECT|INSERT|UPDATE|DELETE)\s/', $ep));
ck('workprojects: the portal has a Projects section', isset(PortalNav::SECTIONS['projects']) && PortalNav::SECTIONS['projects']['view'] === 'projects');
ck('workprojects: the migration is there', is_file(AV_ROOT . '/db/migrations/0017_work_projects_and_faces.php'));
ck('workprojects: the face models are served from this site', is_file(AV_ROOT . '/assets/vendor/face-api/face-api.js') && is_file(AV_ROOT . '/assets/vendor/face-api/model/face_recognition_model-weights_manifest.json'));
ck('workprojects: the browser never sends a photo elsewhere', !preg_match('~https?://~', (string) preg_replace('~//[^\n]*~', '', (string) file_get_contents(AV_ROOT . '/portal/projects.js'))));

/* ── an admin turns recognition on for a member (Studio, cap 'people') ─ */
$admin = "admin.$sfx@afrovanguard.org.ng";
$bayoMail = "bayo.$sfx@example.org";
$r = FaceMatch::enrolFor($pdo, $bayo, [$v(1, 0.9)], $bayoMail, 'Said yes at the meeting', $today);
ck('facematch: an admin cannot turn it on for themselves here', !$r['ok'] && $r['code'] === 'own_record');
$r = FaceMatch::enrolFor($pdo, $kid, [$v(2, 0.9)], $admin, 'Said yes at the meeting', $today);
ck('facematch: nor for a member under 18', !$r['ok'] && $r['code'] === 'minor');
ck('facematch: nor without saying how the member agreed', !FaceMatch::enrolFor($pdo, $bayo, [$v(1, 0.9)], $admin, 'ok', $today)['ok']);
ck('facematch: nor for somebody with no member account', FaceMatch::enrolFor($pdo, 0, [$v(1, 0.9)], $admin, 'Said yes at the meeting', $today)['code'] === 'no_account');
ck('facematch: nor with a bad template', !FaceMatch::enrolFor($pdo, $bayo, [[0.1]], $admin, 'Said yes at the meeting', $today)['ok']);
FaceMatch::enrol($pdo, $bayo, [$v(1, 0.9)], true, $today);   // Bayo's own template
$r = FaceMatch::enrolFor($pdo, $bayo, [$v(1, 0.88), $v(1, 0.91)], $admin, 'Said yes at the March meeting', $today);
$fs = FaceMatch::statusFor($pdo, $bayo);
ck('facematch: an admin turns it on for a member, at once', $r['ok'] && $fs['on'] && $fs['templates'] === 3 && $fs['own'] === 1);
ck('facematch: …recording who and how the member agreed', $fs['added_by'] === $admin && $fs['basis'] === 'Said yes at the March meeting');
ck('facematch: …the member is told', $notes($bayo, 'face_enrol') === 1);
ck('facematch: …it is in the audit trail', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'face_enrol_admin' AND target = 'user:$bayo'")->fetchColumn() === 1);
ck('facematch: …and they are suggested straight away', (FaceMatch::match($pdo, [$v(1, 0.87)], $today)[0]['uid'] ?? 0) === $bayo);
FaceMatch::enrolFor($pdo, $bayo, [$v(1, 0.9)], $admin, 'Said yes again in April', $today);
ck('facematch: adding photos again replaces the admin\'s, keeps the member\'s own', FaceMatch::statusFor($pdo, $bayo)['templates'] === 2 && FaceMatch::statusFor($pdo, $bayo)['own'] === 1);
ck('facematch: the Studio list knows who is on', isset(FaceMatch::enrolledEmails($pdo)[$bayoMail]));
ck('facematch: an admin cannot turn their own off here', FaceMatch::removeFor($pdo, $bayo, $bayoMail)['code'] === 'own_record' && FaceMatch::enrolled($pdo, $bayo));
ck('facematch: an admin turns it off for a member', FaceMatch::removeFor($pdo, $bayo, $admin)['ok'] && !FaceMatch::enrolled($pdo, $bayo));
ck('facematch: …in the audit trail', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'face_remove_admin' AND target = 'user:$bayo'")->fetchColumn() === 1);

$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
/* ── is it them? (checked before an admin saves photos) ───────────────── */
FaceMatch::enrol($pdo, $bayo, [$v(1, 0.9)], true, $today);
FaceMatch::enrol($pdo, $ada, [$v(0, 0.9)], true, $today);
$ck = FaceMatch::checkFor($pdo, $bayo, [$v(1, 0.88), $v(1, 0.2), $v(0, 0.88)], $today);
ck('facematch: a photo of the member matches their saved face', $ck[0]['verdict'] === 'match');
ck('facematch: a photo unlike them is flagged', $ck[1]['verdict'] === 'unlike');
ck('facematch: a photo of another member is named as them', $ck[2]['verdict'] === 'other' && ($ck[2]['other']['id'] ?? 0) === $ada);
ck('facematch: …and no template is returned', !str_contains(json_encode($ck), '0.9,') && !isset($ck[0]['descriptor']));
ck('facematch: with nothing saved for them, it says so', FaceMatch::checkFor($pdo, $cid, [$v(5, 0.9)], $today)[0]['verdict'] === 'unknown');
ck('facematch: a child is never named as the other person', (function () use ($pdo, $kid, $v, $today, $cid) {
    $pdo->prepare('INSERT INTO face_enrolments (user_id, descriptor, model, consent_text, consented_at) VALUES (?,?,?,?,?)')->execute([$kid, json_encode($v(7, 0.9)), FaceMatch::MODEL, '', '']);
    return FaceMatch::checkFor($pdo, $cid, [$v(7, 0.9)], $today)[0]['other'] === null;
})());
FaceMatch::withdraw($pdo, $bayo); FaceMatch::withdraw($pdo, $ada);

/* ── linking a profile to its member account ─────────────────────────── */
require_once AV_ROOT . '/lib/people.php';
av_team_ensure($pdo);
$acc = ProfileAdmin::findAccounts($pdo, "Cid $sfx", true);
ck('peopledesk: an account with the same name is offered for linking', count($acc) === 1 && $acc[0]['id'] === $cid && $acc[0]['email'] === "cid.$sfx@example.org");
ck('peopledesk: …found by part of the name too', in_array($cid, array_column(ProfileAdmin::findAccounts($pdo, "cid $sfx"), 'id'), true));
$pdo->prepare("INSERT INTO team (name, email, active) VALUES (?, ?, 1)")->execute(["Cid $sfx", "cid.$sfx@example.org"]);
ck('peopledesk: an account already linked to a profile is not offered again', ProfileAdmin::findAccounts($pdo, "Cid $sfx", true) === []);
$tid = (int) $pdo->query("SELECT id FROM team WHERE email = 'cid.$sfx@example.org'")->fetchColumn();
ck('people: a linked account with no card photo has nothing to use', ProfileAdmin::cardPhotoFor($pdo, ProfileAdmin::row($pdo, $tid)) === null && !ProfileAdmin::useCardPhoto($pdo, $tid, $admin)['ok']);
Prefs::set($cid, 'card_photo', '/uploads/cards/cid.jpg');
ck('people: a linked account showing initials offers its card photo', ProfileAdmin::cardPhotoFor($pdo, ProfileAdmin::row($pdo, $tid)) === '/uploads/cards/cid.jpg');
$r = ProfileAdmin::useCardPhoto($pdo, $tid, "cid.$sfx@example.org");
ck('people: nobody puts their own card photo on from here', !$r['ok'] && $r['code'] === 'own_record' && (string) ProfileAdmin::row($pdo, $tid)['photo_url'] === '');
ck('people: the card photo goes on the profile', ProfileAdmin::useCardPhoto($pdo, $tid, $admin)['ok'] && ProfileAdmin::row($pdo, $tid)['photo_url'] === '/uploads/cards/cid.jpg');
ck('people: once it has a photo, the card photo is no longer offered', ProfileAdmin::cardPhotoFor($pdo, ProfileAdmin::row($pdo, $tid)) === null);
ck('people: use-card-photo is management-only', str_contains($api, "'team_photo', 'team_use_card_photo',") && str_contains($api, 'ProfileAdmin::useCardPhoto(Database::pdo()'));
ck('people: a faceless profile gets a photo', ProfileAdmin::setPhoto($pdo, $tid, '/uploads/2026/12/cid.jpg', $admin)['ok'] && ProfileAdmin::row($pdo, $tid)['photo_url'] === '/uploads/2026/12/cid.jpg');
ck('people: …in the audit trail', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'profile_photo' AND target = 'team:$tid'")->fetchColumn() === 2);
ck('people: a photo that is not an upload or https is refused', !ProfileAdmin::setPhoto($pdo, $tid, 'javascript:alert(1)', $admin)['ok'] && !ProfileAdmin::setPhoto($pdo, $tid, 'http://x.example/a.jpg', $admin)['ok']);
$r = ProfileAdmin::setPhoto($pdo, $tid, '/uploads/me.jpg', "cid.$sfx@example.org");
ck('people: nobody sets their own photo here', !$r['ok'] && $r['code'] === 'own_record' && ProfileAdmin::row($pdo, $tid)['photo_url'] === '/uploads/2026/12/cid.jpg');
ck('people: a profile that is gone is a 404', ProfileAdmin::status(ProfileAdmin::setPhoto($pdo, 99999999, '/uploads/a.jpg', $admin)) === 404);
ck('people: the row action is management-only', str_contains($api, "'team_visibility', 'team_photo',") && str_contains($api, 'ProfileAdmin::setPhoto(Database::pdo()'));
ck('peopledesk: a short search finds nothing', ProfileAdmin::findAccounts($pdo, 'c') === []);
ck('peopledesk: the link search is management-only', str_contains($api, "'face_check_member', 'team_find_account',"));

/* ── the People admin and the People desk ─────────────────────────────── */
ck('peopledesk: "people" is a trust a Super Admin grants', isset(AdminRoles::CAPS['people']));
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('peopledesk: the desk and face actions need it', (bool) preg_match("/\\\$peopleOnly = \['people_desk', 'face_enrol_member', 'face_remove_member', 'face_check_member'\]/", $api) && str_contains($api, "!AdminRoles::hasCap('people')"));
ck('peopledesk: …and are management-only', str_contains($api, "'face_enrol_member', 'face_remove_member', 'people_desk',"));
ck('peopledesk: the Studio refuses an admin their own face here', str_contains($api, "\$fuid === \$memberCtx()['self_id']"));
require_once AV_ROOT . '/lib/StudioSections.php';
$sec = array_values(array_filter(StudioSections::all(), static fn($x) => $x['id'] === 'peopledesk'))[0] ?? [];
ck('peopledesk: the section shows only with the trust', ($sec['cap'] ?? '') === 'people');
ck('peopledesk: signed in this month is active', PeopleDesk::engagement('2026-12-01 10:00:00', '2026-12-14', true) === 'active');
ck('peopledesk: two months ago is quiet', PeopleDesk::engagement('2026-10-10 10:00:00', '2026-12-14', true) === 'quiet');
ck('peopledesk: half a year ago is gone quiet', PeopleDesk::engagement('2026-06-01 10:00:00', '2026-12-14', true) === 'gone');
ck('peopledesk: never signed in, and no account, are told apart', PeopleDesk::engagement('', '2026-12-14', true) === 'never' && PeopleDesk::engagement('', '2026-12-14', false) === 'none');
$desk = PeopleDesk::overview($pdo, $today);
ck('peopledesk: the overview adds up', isset($desk['totals']['people']) && $desk['totals']['people'] === count($desk['people'])
    && $desk['totals']['active'] + $desk['totals']['quiet'] + $desk['totals']['gone'] + $desk['totals']['never'] + $desk['totals']['no_account'] === $desk['totals']['people']);
ck('peopledesk: it carries no email and no template', !str_contains(json_encode($desk), '@') && !str_contains(json_encode($desk), 'descriptor'));

/* ── staff add a project from the Studio and name its lead (WorkProjects::createFor) ── */
$staff = $mk('Staffer');
$learnerId = (function () use ($pdo, $sfx): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, role, created_at) VALUES (?,?,'','active','learner',?)")
        ->execute(["Learner $sfx", "learner.$sfx@example.org", gmdate('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
})();
$sa = WorkProjects::createFor($pdo, $staff, $mem, ['title' => "Studio added $sfx", 'parent_id' => $parentId, 'summary' => 'Added for <i>Mo</i>.', 'kind' => 'solo']);
$sPid = (int) ($sa['id'] ?? 0);
ck('workprojects: staff add a project and name its lead', $sa['ok'] && $sPid > 0 && WorkProjects::role($pdo, $sPid, $mem) === 'lead');
ck('workprojects: …the member of staff is not on it', WorkProjects::role($pdo, $sPid, $staff) === '');
ck('workprojects: …the lead is told', $notes($mem, 'project_tag') >= 1 && (function () use ($pdo, $mem, $sPid): bool {
    $st = $pdo->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND dedupe_key = ?'); $st->execute([$mem, 'project_lead_' . $sPid]); return (int) $st->fetchColumn() === 1; })());
ck('workprojects: …it is audited under the member of staff', $audits('project_create_staff', $sPid) === 1);
ck('workprojects: …and what is typed is checked and cleaned', WorkProjects::get($pdo, $sPid)['summary'] === 'Added for Mo.'
   && WorkProjects::createFor($pdo, $staff, $mem, ['title' => 'No'])['code'] === 'invalid');
$selfLead = WorkProjects::createFor($pdo, $staff, $staff, ['title' => "Self led $sfx"]);
ck('workprojects: staff never add a project they would lead (own record)', !$selfLead['ok'] && $selfLead['code'] === 'own_record');
WorkProjects::$actor = 'superadmin (token)';
$tokAdd = WorkProjects::createFor($pdo, 0, $mem, ['title' => "Token added $sfx", 'parent_id' => $parentId, 'summary' => 'Added from the Studio with the admin token.', 'kind' => 'solo']);
WorkProjects::$actor = '';
ck('workprojects: …the admin token (no person) adds one too, named in the audit trail', !empty($tokAdd['ok'])
   && (string) $pdo->query("SELECT actor FROM lms_audit WHERE target = 'project:" . (int) ($tokAdd['id'] ?? 0) . "' AND action = 'project_create_staff' LIMIT 1")->fetchColumn() === 'superadmin (token)');
$notMember = WorkProjects::createFor($pdo, $staff, $learnerId, ['title' => "Learner led $sfx"]);
ck('workprojects: …a learner who is not a member or volunteer cannot lead one', !$notMember['ok'] && $notMember['code'] === 'invalid');
ck('workprojects: …nor somebody who does not exist', WorkProjects::createFor($pdo, $staff, 0, ['title' => "Nobody led $sfx"])['code'] === 'invalid');
$cnt = $pdo->prepare('SELECT COUNT(*) FROM work_projects WHERE title IN (?,?,?)'); $cnt->execute(["Self led $sfx", "Learner led $sfx", "Nobody led $sfx"]);
ck('workprojects: …and a refused one leaves nothing behind', (int) $cnt->fetchColumn() === 0);
$found = array_column(WorkProjects::findLeads($pdo, $sfx), 'id');
ck('workprojects: the lead search lists members, never learners', in_array($mem, $found, true) && !in_array($learnerId, $found, true));
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('workprojects: the Studio actions are management-only and pass the signed-in member as the one adding',
   (bool) preg_match("~managementOnly = \[.*'project_add_options', 'project_find_lead', 'project_add',~s", $api)
   && str_contains($api, "WorkProjects::createFor(Database::pdo(), (int) \$memberCtx()['self_id']")
   && str_contains((string) file_get_contents(AV_ROOT . '/admin/index.php'), 'id="paOpen" aria-expanded="false" aria-controls="paForm">Add a project</button>'));

/* The rest of the record, in the same step: status, team, partners and events (what the project page shows). */
$past = gmdate('Y-m-d', time() - 40 * 86400); $ended = gmdate('Y-m-d', time() - 10 * 86400); $future = gmdate('Y-m-d', time() + 5 * 86400);
$full = ['title' => "Full record $sfx", 'parent_id' => $parentId, 'summary' => 'A reading drive.', 'starts_on' => $past, 'ends_on' => $ended,
         'location' => 'Ikeja', 'status' => 'completed', 'kind' => 'collaborative', 'team' => [$ada, $bayo, $mem],
         'partners' => [['name' => "Ikeja Library $sfx", 'kind' => 'organisation', 'contribution' => 'Lent the hall.', 'url' => 'https://example.org/lib'],
                        ['name' => "Mrs Ade $sfx", 'kind' => 'person', 'contribution' => '', 'url' => '']],
         'events' => [['title' => 'Opening day', 'kind' => 'launch', 'on_date' => $past, 'place' => 'Ikeja', 'attendance' => 120, 'summary' => 'We opened.'],
                      ['title' => 'Closing day', 'kind' => 'other', 'on_date' => $ended, 'attendance' => 80]]];
$fr = WorkProjects::createFor($pdo, $staff, $mem, $full);
$fPid = (int) ($fr['id'] ?? 0);
$q1 = static function (string $sql, array $a) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(PDO::FETCH_ASSOC); };
ck('workprojects: staff can record a completed project in full', $fr['ok'] && WorkProjects::get($pdo, $fPid)['status'] === 'completed');
ck('workprojects: …with its team, each taking part, the lead kept as lead', WorkProjects::role($pdo, $fPid, $ada) === 'member' && WorkProjects::role($pdo, $fPid, $bayo) === 'member' && WorkProjects::role($pdo, $fPid, $mem) === 'lead');
ck('workprojects: …each told they were tagged', $notes($ada, 'project_tag') >= 1 && count($q1('SELECT 1 FROM user_notifications WHERE user_id = ? AND dedupe_key = ?', [$bayo, 'project_tag_' . $fPid . '_' . $bayo])) === 1);
ck('workprojects: …its partners, as typed', array_column($q1('SELECT name FROM work_project_partners WHERE project_id = ? ORDER BY name', [$fPid]), 'name') === ["Ikeja Library $sfx", "Mrs Ade $sfx"]);
ck('workprojects: …its events, with how many came', (int) $q1('SELECT SUM(attendance) AS n FROM work_project_events WHERE project_id = ?', [$fPid])[0]['n'] === 200);
ck('workprojects: …all of it on the timeline and audited', count(ProjectActivity::timeline($pdo, $fPid)) >= 6 && $audits('project_partner_add', $fPid) === 2 && $audits('project_event_add', $fPid) === 2 && $audits('project_tag', $fPid) === 2);
$refused = static fn(array $over, string $title) => WorkProjects::createFor($pdo, $staff, $mem, array_merge($full, ['title' => $title], $over));
$bad = [
    'a completed project with no end date' => [['ends_on' => ''], 'invalid'],
    'a completed project ending in the future' => [['ends_on' => $future], 'invalid'],
    'an archived one' => [['status' => 'archived'], 'invalid'],
    'a partner with no name' => [['partners' => [['name' => '', 'kind' => 'organisation']]], 'invalid'],
    'a partner of no known kind' => [['partners' => [['name' => 'Odd', 'kind' => 'spaceship']]], 'invalid'],
    'a partner link that is not https' => [['partners' => [['name' => 'Linky', 'kind' => 'company', 'url' => 'javascript:alert(1)']]], 'invalid'],
    'the same partner twice' => [['partners' => [['name' => 'Twice', 'kind' => 'company'], ['name' => 'TWICE', 'kind' => 'school']]], 'invalid'],
    'an event with no date' => [['events' => [['title' => 'Undated', 'kind' => 'other', 'on_date' => '']]], 'invalid'],
    'an event that has not happened' => [['events' => [['title' => 'Later on', 'kind' => 'other', 'on_date' => $future]]], 'invalid'],
    'an event of no known kind' => [['events' => [['title' => 'Strange', 'kind' => 'party', 'on_date' => $past]]], 'invalid'],
    'a team member who is a learner' => [['team' => [$learnerId]], 'invalid'],
    'the member of staff on the team (own record)' => [['team' => [$staff]], 'own_record'],
];
$k = 0;
foreach ($bad as $what => [$over, $code]) {
    $r = $refused($over, "Refused " . (++$k) . " $sfx");
    ck("workprojects: refuses $what", !$r['ok'] && ($r['code'] ?? '') === $code);
}
$left = $q1("SELECT COUNT(*) AS n FROM work_projects WHERE title LIKE ?", ["Refused % $sfx"])[0]['n'];
$leftP = $q1("SELECT COUNT(*) AS n FROM work_project_partners WHERE name IN ('Linky','Twice','TWICE','Odd')", [])[0]['n'];
ck('workprojects: …and a refusal anywhere in it saves none of it', (int) $left === 0 && (int) $leftP === 0);
/* Types: Solo, Collaborative, General. The type decides who may be on it. */
ck('workprojects: a project added from the Studio needs a type', $refused(['kind' => ''], "Untyped $sfx")['code'] === 'invalid' && $refused(['kind' => 'club'], "Badtype $sfx")['code'] === 'invalid');
ck('workprojects: …a solo project has nobody else on it, and no partners', !$refused(['kind' => 'solo'], "Solo with team $sfx")['ok']
   && !$refused(['kind' => 'solo', 'team' => []], "Solo with partners $sfx")['ok']);
ck('workprojects: …a collaborative one needs someone else or a partner', !$refused(['kind' => 'collaborative', 'team' => [], 'partners' => []], "Lonely collab $sfx")['ok']
   && $refused(['kind' => 'collaborative', 'team' => [], 'partners' => [['name' => "Only partner $sfx", 'kind' => 'school']], 'events' => []], "Partner collab $sfx")['ok']);
$gen = $refused(['kind' => 'general', 'team' => [], 'partners' => [], 'events' => []], "General work $sfx");
ck('workprojects: …a general one may stand with neither', $gen['ok'] && WorkProjects::typeOf($pdo, (array) WorkProjects::get($pdo, (int) $gen['id'])) === 'general');
ck('workprojects: the type is stored and shown', WorkProjects::typeOf($pdo, (array) WorkProjects::get($pdo, $fPid)) === 'collaborative' && WorkProjects::detail($pdo, $fPid, $mem)["type_label"] === 'Collaborative');
$old = WorkProjects::create($pdo, $mem, ['title' => "Untyped portal $sfx"]);
ck('workprojects: an older project with no type is worked out: one person is Solo', WorkProjects::typeOf($pdo, (array) WorkProjects::get($pdo, (int) $old['id'])) === 'solo');
WorkProjects::tag($pdo, (int) $old['id'], $mem, $ada);
ck('workprojects: …and with someone else on it, Collaborative', WorkProjects::typeOf($pdo, (array) WorkProjects::get($pdo, (int) $old['id'])) === 'collaborative');
ck('workprojects: the lead can set the type from the portal', WorkProjects::update($pdo, (int) $old['id'], $mem, ['kind' => 'general'])['ok'] && WorkProjects::typeOf($pdo, (array) WorkProjects::get($pdo, (int) $old['id'])) === 'general'
   && WorkProjects::update($pdo, (int) $old['id'], $mem, ['kind' => 'club'])['code'] === 'invalid');

/* Evidence with the project: photos, documents and links, checked like the portal's, private until published. */
$evd = [['kind' => 'photo', 'caption' => 'The hall', 'file' => $file($jpeg, 'hall.jpg')], ['kind' => 'document', 'caption' => 'Attendance sheet', 'file' => $file($pdf, 'sheet.pdf')],
        ['kind' => 'link', 'caption' => 'News story', 'url' => 'https://example.org/story']];
$withEv = $refused(['evidence' => $evd], "With evidence $sfx");
$evRows = $withEv['ok'] ? $q1('SELECT kind, url, caption, uploaded_by FROM work_project_evidence WHERE project_id = ? ORDER BY id', [(int) $withEv['id']]) : [];
ck('workprojects: staff add evidence with the project: a photo, a document and a link', array_column($evRows, 'kind') === ['photo', 'document', 'link'] && $evRows[2]['url'] === 'https://example.org/story');
ck('workprojects: …stored files, recorded under the member of staff, and audited', str_starts_with((string) ($evRows[0]['url'] ?? ''), '/uploads/') && (int) $evRows[0]['uploaded_by'] === $staff && $audits('evidence_add', (int) $withEv['id']) === 3);
PublicProjects::ensure();
ck('workprojects: …and none of it public yet', (int) $q1('SELECT COUNT(*) AS n FROM work_evidence_public x JOIN work_project_evidence e ON e.id = x.evidence_id WHERE e.project_id = ?', [(int) $withEv['id']])[0]['n'] === 0);
foreach ($evRows as $er) if (str_starts_with((string) $er['url'], '/uploads/') && !str_contains((string) $er['url'], '..')) @unlink(AV_ROOT . $er['url']);
$badEv = [
    'a photo that is not an image' => [['kind' => 'photo', 'file' => $file($pdf, 'not-a-photo.jpg')]],
    'a document that is not a PDF' => [['kind' => 'document', 'file' => $file($jpeg, 'not.pdf')]],
    'a link that is not https' => [['kind' => 'link', 'url' => 'javascript:alert(1)']],
    'a photo with no file' => [['kind' => 'photo']],
    'evidence of no known kind' => [['kind' => 'video', 'url' => 'https://example.org/v']],
];
foreach ($badEv as $what => $ev) {
    $r = $refused(['evidence' => array_merge([['kind' => 'link', 'url' => 'https://example.org/fine']], $ev)], "Bad evidence " . (++$k) . " $sfx");
    ck("workprojects: refuses $what, naming which", !$r['ok'] && str_starts_with((string) ($r['error'] ?? ''), 'Evidence 2:'));
}
ck('workprojects: …and saves none of that project', (int) $q1("SELECT COUNT(*) AS n FROM work_projects WHERE title LIKE ?", ["Bad evidence % $sfx"])[0]['n'] === 0
   && (int) $q1("SELECT COUNT(*) AS n FROM work_project_evidence WHERE url = 'https://example.org/fine'", [])[0]['n'] === 0);

$apiF = (string) file_get_contents(AV_ROOT . '/admin/api.php'); $idxF = (string) file_get_contents(AV_ROOT . '/admin/index.php'); $jsF = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('workprojects: the Studio form sends the status, team, partners and events',
   str_contains($apiF, "'team' => is_array(\$body['team'] ?? null)") && str_contains($apiF, "'partners' => is_array(\$body['partners'] ?? null)") && str_contains($apiF, "'events' => is_array(\$body['events'] ?? null)")
   && str_contains($jsF, "team: solo ? [] : Object.keys(paTeam).map(Number), partners: solo ? [] : paRows('#paPartners .pa-row'), events: paRows('#paEvents .pa-row')"));
ck('workprojects: …and its type and evidence, files in the same request',
   str_contains($apiF, "'kind' => (string) (\$body['kind'] ?? ''), 'evidence' => \$paEvidence") && str_contains($apiF, "\$_FILES['evidence_file_' . \$paN]") && str_contains($apiF, "is_array(\$paF) && is_uploaded_file((string) (\$paF['tmp_name'] ?? '')) ? \$paF : null")
   && str_contains($jsF, "fd.append('evidence_file_' + i, fi.files[0])") && str_contains($jsF, "fd.append('payload', JSON.stringify(payload))"));
ck('workprojects: …the form asks the type first, and a solo project hides the team and partners',
   str_contains($idxF, '<legend>Type</legend>') && substr_count($idxF, 'type="radio" name="kind"') === 3 && strpos($idxF, '<legend>Type</legend>') < strpos($idxF, '<legend>The basics</legend>')
   && str_contains($jsF, "$('#paTeamSet').hidden = solo; $('#paPartnerSet').hidden = solo;"));
ck('workprojects: …with an Evidence part that adds photos, documents and links',
   str_contains($idxF, '<legend>Evidence</legend>') && str_contains($idxF, 'data-pa-add-ev="photo">Add a photo</button>') && str_contains($idxF, 'data-pa-add-ev="document">Add a document</button>') && str_contains($idxF, 'data-pa-add-ev="link">Add a link</button>'));
ck('workprojects: …in labelled parts, with buttons that say what they do',
   str_contains($idxF, '<legend>The team</legend>') && str_contains($idxF, '<legend>Who worked with us</legend>') && str_contains($idxF, '<legend>What happened</legend>')
   && str_contains($idxF, '>Add a partner</button>') && str_contains($idxF, '>Add an event</button>') && str_contains($idxF, '<option value="completed">Completed</option>'));

$pjs = (string) file_get_contents(AV_ROOT . '/portal/projects.js'); $pview = (string) file_get_contents(AV_ROOT . '/portal/views/projects.php');
ck('workprojects: members choose the type when they start a project, and the lead can change it',
   str_contains($pview, '<input type="radio" name="kind" value="solo" required />') && substr_count($pview, 'name="kind"') === 3 && str_contains($pjs, "post('create', { title: f.title.value, kind: f.kind.value,") && str_contains($pjs, "kind: f.elements.kind.value,"));
$typed = WorkProjects::create($pdo, $mem, ['title' => "Typed portal $sfx", 'kind' => 'solo']);
ck('workprojects: …stored as chosen, and a type that is not one of the three is refused', WorkProjects::typeOf($pdo, (array) WorkProjects::get($pdo, (int) $typed['id'])) === 'solo'
   && WorkProjects::create($pdo, $mem, ['title' => "Odd type $sfx", 'kind' => 'club'])['code'] === 'invalid');

/* tidy: files this test stored, and its templates */
foreach ($tmpFiles as $t) @unlink($t);
foreach ([$photo['url'] ?? '', $doc['url'] ?? ''] as $u) if (str_starts_with((string) $u, '/uploads/') && !str_contains((string) $u, '..')) @unlink(AV_ROOT . $u);
$pdo->prepare('DELETE FROM face_enrolments WHERE user_id IN (?,?,?,?)')->execute([$ada, $bayo, $cid, $kid]);
