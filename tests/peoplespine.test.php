<?php
/**
 * tests/peoplespine.test.php — the people spine (ADR 0060): appointments, one membership
 * status, private aspirations, and member details with consent.
 *
 * Pinned: nobody appoints, changes or ends their own appointment; nobody reports to
 * themselves and a reporting line never loops; the same appointment is not held twice;
 * an appointment ends with a reason and is never deleted; every step is audited; volunteer
 * placements become appointments once (and again only after a new placement); the status
 * follows the engagement level, "returning" after inactive, and the alumni flag set by
 * staff survives the sweep; aspirations are private unless shared, shared ones reach only
 * an active mentor, staff see counts and never words; details are refused without consent
 * and skills only from the list. And the site: the Studio has the screen, the actions are
 * gated, a lead or coordinator waits for a second admin, and the portal has "My growth".
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once AV_ROOT . '/lib/StudioSections.php';

$pdo = Database::pdo();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
Appointments::ensure(); EngageLevels::ensure(); Notifications::ensure(); VolunteerProjects::ensure(); Mentorship::ensure();
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $name) use ($pdo, $sfx): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, email_verified) VALUES (?,?,'x','member','active',1)")
        ->execute([$name . ' ' . $sfx, strtolower(str_replace(' ', '.', $name)) . ".$sfx@example.org"]);
    return (int) $pdo->lastInsertId();
};
$audits = static function (string $action, string $target) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM lms_audit WHERE action = ? AND target = ?');
    $st->execute([$action, $target]);
    return (int) $st->fetchColumn();
};
$ada = $mk('Ada Spine'); $bola = $mk('Bola Spine'); $chi = $mk('Chi Spine'); $dayo = $mk('Dayo Spine');
$actor = "staff.$sfx@afrovanguard.org.ng";
$base = static fn(int $uid, array $o = []): array => $o + ['user_id' => $uid, 'department' => 'communications', 'project_id' => 0, 'title' => 'Documentation officer', 'kind' => 'officer'];

/* ── appointments ────────────────────────────────────────────────────── */
$r = Appointments::appoint($base($ada), $actor, $ada);
ck('spine: nobody appoints themselves', !$r['ok'] && $r['code'] === 'own_record');
$r = Appointments::appoint($base($ada, ['reports_to' => $ada]), $actor, $dayo);
ck('spine: nobody reports to themselves', !$r['ok'] && $r['code'] === 'invalid');
$r = Appointments::appoint($base($ada, ['department' => 'nonsense']), $actor, $dayo);
ck('spine: the department comes from the list', !$r['ok']);
$r = Appointments::appoint($base($ada, ['kind' => 'emperor']), $actor, $dayo);
ck('spine: the kind comes from the list', !$r['ok']);
$r = Appointments::appoint($base($ada, ['starts_on' => '2027-03-01', 'ends_on' => '2027-01-01']), $actor, $dayo);
ck('spine: a planned end before the start is refused', !$r['ok']);
$r = Appointments::appoint($base(99999999), $actor, $dayo);
ck('spine: only an existing member is appointed', !$r['ok'] && $r['code'] === 'not_found');

$a1 = Appointments::appoint($base($ada, ['reports_to' => $bola]), $actor, $dayo);
ck('spine: an appointment is made, reporting to a supervisor', $a1['ok'] && $a1['appointment']['reports_to_name'] === "Bola Spine $sfx");
ck('spine: …audited', $audits('appoint', 'appointment:' . $a1['id']) === 1);
ck('spine: …and the member is told', (int) $pdo->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $ada AND kind = 'appointment'")->fetchColumn() === 1);
$r = Appointments::appoint($base($ada, ['title' => 'DOCUMENTATION OFFICER']), $actor, $dayo);
ck('spine: the same appointment is not held twice', !$r['ok'] && $r['code'] === 'duplicate');
$r = Appointments::appoint($base($ada, ['title' => 'Photographer', 'department' => 'projects']), $actor, $dayo);
ck('spine: one person holds several appointments', $r['ok'] && count(Appointments::forUser($ada)) === 2);

$b1 = Appointments::appoint($base($bola, ['title' => 'Media lead', 'kind' => 'lead', 'reports_to' => $chi]), $actor, $dayo);
$r = Appointments::appoint($base($chi, ['title' => 'Coordinator', 'kind' => 'coordinator', 'reports_to' => $ada]), $actor, $dayo);
ck('spine: a reporting line never loops (Chi → Ada → Bola → Chi)', !$r['ok'] && str_contains($r['error'], 'loop'));
$r = Appointments::change($b1['id'], ['reports_to' => $ada], $actor, $dayo);
ck('spine: …nor by changing a supervisor (Bola → Ada → Bola)', !$r['ok'] && str_contains($r['error'], 'loop'));
ck('spine: who reports to Bola', array_column(Appointments::reportsOf($bola), 'user_id') === [$ada]);

$r = Appointments::change($a1['id'], ['reports_to' => $chi], $actor, $ada);
ck('spine: nobody changes their own appointment', !$r['ok'] && $r['code'] === 'own_record');
$r = Appointments::change($a1['id'], ['reports_to' => $chi], $actor, $dayo);
ck('spine: a supervisor is changed', $r['ok'] && $r['appointment']['reports_to'] === $chi && $audits('appointment_change', 'appointment:' . $a1['id']) === 1);

$r = Appointments::end($a1['id'], 'Moving on', $actor, $ada);
ck('spine: nobody ends their own appointment', !$r['ok'] && $r['code'] === 'own_record');
$r = Appointments::end($a1['id'], 'no', $actor, $dayo);
ck('spine: an appointment ends only with a reason', !$r['ok'] && $r['code'] === 'invalid');
$r = Appointments::end($a1['id'], 'Moved to Abuja for work', $actor, $dayo);
ck('spine: an appointment is ended, kept, and audited', $r['ok'] && Appointments::find($a1['id'])['status'] === 'ended' && $audits('appointment_end', 'appointment:' . $a1['id']) === 1);
ck('spine: …it is history, not current', count(Appointments::forUser($ada)) === 1 && count(Appointments::forUser($ada, true)) === 2);
$r = Appointments::change($a1['id'], ['title' => 'Something else'], $actor, $dayo);
ck('spine: an ended appointment is not changed', !$r['ok'] && $r['code'] === 'ended');
ck('spine: a lead carries authority, an officer does not', Appointments::carriesAuthority('lead') && Appointments::carriesAuthority('coordinator') && !Appointments::carriesAuthority('officer'));

/* ── placements become appointments ──────────────────────────────────── */
$pdo->prepare('INSERT INTO vol_projects (slug, name) VALUES (?,?)')->execute(["sts-$sfx", "STS $sfx"]);
$proj = (int) $pdo->lastInsertId();
VolunteerProjects::assign([$dayo], $proj, 'general', 0);
$dry = Appointments::syncPlacements(false);
$mine = array_values(array_filter($dry['add'], static fn($x) => $x['user_id'] === $dayo));
ck('spine: a dry run of placements writes nothing', count($mine) === 1 && count(Appointments::forUser($dayo)) === 0);
Appointments::syncPlacements(true);
ck('spine: an active placement becomes an appointment in its project', count(Appointments::forUser($dayo)) === 1 && Appointments::forUser($dayo)[0]['project_id'] === $proj);
Appointments::syncPlacements(true);
ck('spine: …once (the sync is idempotent)', count(Appointments::forUser($dayo, true)) === 1);
$pdo->prepare("UPDATE vol_assignments SET status = 'ended', ended_at = ? WHERE user_id = ? AND project_id = ?")->execute([gmdate('Y-m-d H:i:s'), $dayo, $proj]);
Appointments::syncPlacements(true);
ck('spine: an ended placement ends its appointment', count(Appointments::forUser($dayo)) === 0 && count(Appointments::forUser($dayo, true)) === 1);
Appointments::syncPlacements(true);
ck('spine: …and does not bring it back', count(Appointments::forUser($dayo, true)) === 1);
$pdo->prepare("UPDATE appointments SET updated_at = '2020-01-01 00:00:00' WHERE user_id = ?")->execute([$dayo]);
VolunteerProjects::assign([$dayo], $proj, 'general', 0);
Appointments::syncPlacements(true);
ck('spine: placed again later, the appointment comes back', count(Appointments::forUser($dayo)) === 1 && count(Appointments::forUser($dayo, true)) === 2);
$cur = Appointments::forUser($dayo)[0]['id'];
Appointments::end($cur, 'Stepped back from the role for exams', $actor, $ada);
Appointments::syncPlacements(true);
ck('spine: a role ended by hand while the placement runs on stays ended', count(Appointments::forUser($dayo)) === 0 && count(Appointments::forUser($dayo, true)) === 2);

/* ── one membership status ───────────────────────────────────────────── */
$today = '2027-03-01';
ck('spine: new, at risk and inactive follow the level', MemberStatus::derive('new') === 'new' && MemberStatus::derive('at_risk') === 'at_risk' && MemberStatus::derive('dormant') === 'inactive' && MemberStatus::derive('sunset') === 'inactive');
ck('spine: active again after inactive is "returning"', MemberStatus::derive('active', 'inactive', '2027-01-01', $today) === 'returning');
ck('spine: …for sixty days, then active', MemberStatus::derive('champion', 'returning', '2027-02-15', $today) === 'returning' && MemberStatus::derive('active', 'returning', '2026-12-01', $today) === 'active');
$lvl = $pdo->prepare('INSERT INTO engage_levels (user_id, level, since, updated_at) VALUES (?,?,?,?)');
$lvl->execute([$ada, 'dormant', $today, $today]); $lvl->execute([$bola, 'active', $today, $today]);
MemberStatus::sweep($today);
ck('spine: the sweep writes each status', MemberStatus::of($ada) === 'inactive' && MemberStatus::of($bola) === 'active');
$pdo->prepare("UPDATE engage_levels SET level = 'active' WHERE user_id = ?")->execute([$ada]);
MemberStatus::sweep('2027-03-02');
ck('spine: …and logs the way back (inactive → returning)', MemberStatus::of($ada) === 'returning' && MemberStatus::returnedSince('2027-03-01') >= 1);
$r = MemberStatus::setAlumni($chi, true, 'Led media 2023–2025', $actor, $chi);
ck('spine: nobody marks themselves alumni', !$r['ok'] && $r['code'] === 'own_record');
$r = MemberStatus::setAlumni($bola, true, 'no', $actor, $dayo);
ck('spine: alumni needs a note', !$r['ok']);
$r = MemberStatus::setAlumni($bola, true, 'Led media 2023 to 2025, now in Canada', $actor, $dayo);
ck('spine: staff mark somebody alumni, audited', $r['ok'] && MemberStatus::of($bola) === 'alumni' && $audits('alumni_on', 'member:' . $bola) === 1);
MemberStatus::sweep('2027-03-03');
ck('spine: the sweep never undoes alumni', MemberStatus::of($bola) === 'alumni');
MemberStatus::setAlumni($bola, false, 'Back home and active again', $actor, $dayo);
ck('spine: …staff can take it off', MemberStatus::of($bola) !== 'alumni');

/* ── aspirations: private by default ─────────────────────────────────── */
$r = Aspirations::add($ada, ['category' => 'nonsense', 'text' => 'Finish my diploma']);
ck('spine: a goal\'s kind comes from the list', !$r['ok']);
$p1 = Aspirations::add($ada, ['category' => 'education', 'text' => 'Finish my diploma in accounting']);
$p2 = Aspirations::add($ada, ['category' => 'enterprise', 'text' => 'Start a poultry business', 'share' => 'mentor']);
ck('spine: a member adds their goals', $p1['ok'] && $p2['ok'] && count(Aspirations::mine($ada)) === 2);
ck('spine: private goals are not read by another member', Aspirations::visibleTo($chi, $ada) === []);
$pdo->prepare("INSERT INTO mentorships (mentor_id, mentee_id, status) VALUES (?,?,'pending')")->execute([$dayo, $ada]);
ck('spine: …nor by a mentor until the mentorship is active', Aspirations::visibleTo($dayo, $ada) === []);
$pdo->prepare("UPDATE mentorships SET status = 'active' WHERE mentor_id = ? AND mentee_id = ?")->execute([$dayo, $ada]);
$seen = Aspirations::visibleTo($dayo, $ada);
ck('spine: an active mentor reads only what was shared', count($seen) === 1 && $seen[0]['text'] === 'Start a poultry business');
$r = Aspirations::update($chi, $p1['id'], ['text' => 'Hijacked']);
ck('spine: nobody edits another member\'s goal', !$r['ok'] && $r['code'] === 'not_found');
$r = Aspirations::review($chi, $p1['id'], 'x', 'achieved');
ck('spine: …or reviews it', !$r['ok']);
$r = Aspirations::review($ada, $p1['id'], 'Passed the final exams', 'achieved');
ck('spine: the member reviews their own goal', $r['ok'] && Aspirations::mine($ada)[0]['status'] === 'achieved');
for ($i = 0; $i < Aspirations::PER_YEAR; $i++) $last = Aspirations::add($ada, ['category' => 'personal', 'text' => "Goal number $i here"]);
ck('spine: a year holds at most ' . Aspirations::PER_YEAR . ' goals', !$last['ok'] && $last['code'] === 'limit');
$sum = Aspirations::staffSummary();
ck('spine: staff see counts by kind', $sum['by_category']['education'] >= 1 && $sum['achieved'] >= 1);
ck('spine: …and never the words', !str_contains(json_encode($sum), 'poultry') && !str_contains(json_encode($sum), 'diploma'));

/* ── member details: consent first ───────────────────────────────────── */
$d = ['education' => 'BSc Microbiology', 'days' => ['sat', 'sun', 'xyz'], 'hours' => '3-5', 'mode' => 'either', 'skills' => ['photography', 'video_editing'], 'interests' => ['technology']];
$r = MemberDetails::save($chi, $d);
ck('spine: details are not saved without consent', !$r['ok'] && $r['code'] === 'consent' && MemberDetails::of($chi)['education'] === '');
$r = MemberDetails::save($chi, $d + ['consent' => true, 'consent_version' => '1999-01']);
ck('spine: …nor with consent to an old text', !$r['ok'] && $r['code'] === 'consent');
$r = MemberDetails::save($chi, ['skills' => ['juggling']] + $d + ['consent' => true, 'consent_version' => MemberDetails::CONSENT_VERSION]);
ck('spine: skills come only from the list', !$r['ok']);
$r = MemberDetails::save($chi, $d + ['consent' => true, 'consent_version' => MemberDetails::CONSENT_VERSION]);
ck('spine: with consent, details are saved', $r['ok'] && $r['details']['consented'] && $r['details']['days'] === ['sat', 'sun']);
ck('spine: …and staff find people by skill', in_array($chi, array_column(MemberDetails::withSkill('video_editing'), 'id'), true));
$r = MemberDetails::save($chi, ['education' => 'MSc'] + $d);
ck('spine: once agreed, later saves need no new tick', $r['ok'] && MemberDetails::of($chi)['education'] === 'MSc');
ck('spine: the birthday stays with the office by default', MemberDetails::of($chi)['birthday_show'] === 'office');
MemberDetails::clear($chi);
ck('spine: the member erases their details', MemberDetails::of($chi)['education'] === '' && !MemberDetails::of($chi)['consented'] && !in_array($chi, array_column(MemberDetails::withSkill('video_editing'), 'id'), true));

/* ── the site ────────────────────────────────────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
preg_match('/\$managementOnly = \[(.*?)\];/s', $api, $mo);
foreach (['people_summary', 'appt_list', 'appt_create', 'appt_change', 'appt_end', 'appt_sync', 'member_alumni'] as $act) {
    ck("spine: $act is for management only", str_contains($mo[1] ?? '', "'$act'"));
}
ck('spine: a lead or coordinator waits for a second admin', (bool) preg_match("/'appt_create' && Appointments::carriesAuthority.*?Approvals::hold\('appointment_create'/s", $api));
ck('spine: the held appointment runs, refusing the one appointed as approver', str_contains((string) file_get_contents(AV_ROOT . '/lib/Approvals.php'), "case 'appointment_create':"));
ck('spine: the Studio has the screen', str_contains((string) file_get_contents(AV_ROOT . '/lib/StudioSections.php'), "'id' => 'appointments'"));
ck('spine: the portal has My growth', isset(PortalNav::SECTIONS['growth']) && is_file(AV_ROOT . '/portal/views/growth.php') && isset(PortalNav::ICONS['growth']));
$gp = (string) file_get_contents(AV_ROOT . '/portal/growth.php');
ck('spine: the portal endpoint guards every write', str_contains($gp, "av_require_write(\$uid, 'growth'") && !preg_match('/\$_GET\[.(user_id|uid).\]|\$body\[.(user_id|uid).\]/', $gp));
ck('spine: the daily sweep is wired', str_contains((string) file_get_contents(AV_ROOT . '/lib/Engage.php'), 'MemberStatus::sweep('));
