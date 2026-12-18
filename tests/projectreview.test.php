<?php
/**
 * tests/projectreview.test.php — P50: staff review and correct a project from the Studio
 * (lib/ProjectReview.php, ADR 0055); an unpublished project never shows on a profile; the
 * evidence-photo face reader reads small faces and never blocks a photo.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$pdo = Database::pdo();
Notifications::ensure();
WorkProjects::ensure();
ProjectActivity::ensure();
PublicProjects::ensure();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
require_once AV_ROOT . '/lib/people.php';
av_team_ensure($pdo);
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $who) use ($pdo, $sfx): array {
    $email = strtolower($who) . ".rv.$sfx@example.org";
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, status, role, created_at) VALUES (?,?,'','active','member',?)")->execute(["$who $sfx", $email, gmdate('Y-m-d H:i:s')]);
    return ['id' => (int) $pdo->lastInsertId(), 'email' => $email];
};
$lead = $mk('Lead'); $staff = $mk('Staff'); $other = $mk('Other');
$c = WorkProjects::create($pdo, $lead['id'], ['title' => "Carol concert $sfx", 'summary' => 'Short.', 'kind' => 'general']);
$pid = (int) $c['id'];
$audits = static function () use ($pdo, $pid): array {
    $st = $pdo->prepare("SELECT action, actor FROM lms_audit WHERE target = ? ORDER BY id"); $st->execute(["project:$pid"]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
};

/* ── Review ── */
$v = ProjectReview::view($pdo, $pid, $staff['id']);
ck('review: staff open the whole project', $v['ok'] && $v['project']['title'] === "Carol concert $sfx" && count($v['project']['people']) === 1 && $v['project']['people'][0]['role'] === 'Lead');
ck('review: …with what publishing still needs', in_array(false, array_column($v['project']['checks'], 'ok'), true) && $v['project']['own'] === false);
ck('review: a lead opening it is told it is their own', ProjectReview::view($pdo, $pid, $lead['id'])['project']['own'] === true);
ck('review: a missing project is said plainly', ProjectReview::view($pdo, 999999999, $staff['id'])['code'] === 'not_found');

/* ── Correct details ── */
$long = str_repeat('The concert brought forty choirs together for one night. ', 2);
$r = ProjectReview::update($pdo, $pid, $staff['id'], ['summary' => $long, 'location' => 'Alimosho']);
$p = WorkProjects::get($pdo, $pid);
ck('review: staff correct the summary and place', $r['ok'] && trim((string) $p['summary']) === trim($long) && $p['location'] === 'Alimosho' && $p['title'] === "Carol concert $sfx");
ck('review: the correction is audited under the staff member, with what changed',
   (bool) array_filter($audits(), static fn($a) => $a['action'] === 'project_staff_edit' && $a['actor'] === $staff['email']));
WorkProjects::$actor = 'superadmin (token)';
$tokEdit = ProjectReview::update($pdo, $pid, 0, ['location' => 'Ikeja']);
ck('review: the admin token (no person behind it) may correct a project', !empty($tokEdit['ok']) && WorkProjects::get($pdo, $pid)['location'] === 'Ikeja');
ck('review: and the audit trail names the token', (string) $pdo->query("SELECT actor FROM lms_audit WHERE target = 'project:$pid' AND action = 'project_staff_edit' ORDER BY id DESC LIMIT 1")->fetchColumn() === 'superadmin (token)');
WorkProjects::$actor = '';
ProjectReview::update($pdo, $pid, 0, ['location' => 'Alimosho']);
ck('review: never a project you are on', ProjectReview::update($pdo, $pid, $lead['id'], ['location' => 'X'])['code'] === 'own_record' && WorkProjects::get($pdo, $pid)['location'] === 'Alimosho');
ck('review: the same rules as everywhere (title length)', ProjectReview::update($pdo, $pid, $staff['id'], ['title' => 'ab'])['code'] === 'invalid');
ck('review: a type must be one of the three, and chosen (not left blank)', ProjectReview::update($pdo, $pid, $staff['id'], ['kind' => 'secret'])['code'] === 'invalid'
   && ProjectReview::update($pdo, $pid, $staff['id'], ['kind' => ''])['code'] === 'invalid');
ck('review: completed needs an end date, never in the future',
   ProjectReview::update($pdo, $pid, $staff['id'], ['status' => 'completed', 'ends_on' => ''])['code'] === 'invalid'
   && ProjectReview::update($pdo, $pid, $staff['id'], ['status' => 'completed', 'ends_on' => gmdate('Y-m-d', time() + 86400 * 3)])['code'] === 'invalid');
ck('review: staff cannot archive or publish through an edit', ProjectReview::update($pdo, $pid, $staff['id'], ['status' => 'archived'])['code'] === 'invalid'
   && PublicProjects::state($pdo, $pid)['state'] !== 'published');

/* ── Events: the blocker in the Studio screenshot ── */
$e = ProjectReview::saveEvent($pdo, $pid, $staff['id'], ['title' => 'Concert night', 'kind' => 'other', 'on_date' => '2026-12-10', 'attendance' => 400]);
ck('review: staff add an event', $e['ok'] && (int) $e['id'] > 0);
ck('review: …and the project is now ready to publish', PublicProjects::readiness($pdo, $pid) === null);
$e2 = ProjectReview::saveEvent($pdo, $pid, $staff['id'], ['event_id' => $e['id'], 'title' => 'Concert night (corrected)', 'kind' => 'other', 'on_date' => '2026-12-10']);
$row = $pdo->query('SELECT title FROM work_project_events WHERE id = ' . (int) $e['id'])->fetchColumn();
ck('review: staff correct an event', $e2['ok'] && $row === 'Concert night (corrected)');
ck('review: an event must be valid (date)', ProjectReview::saveEvent($pdo, $pid, $staff['id'], ['title' => 'Bad', 'kind' => 'other', 'on_date' => '10/12/2026'])['code'] === 'invalid');
ck('review: a lead cannot add events through the Studio (own record)', ProjectReview::saveEvent($pdo, $pid, $lead['id'], ['title' => 'Mine', 'kind' => 'other', 'on_date' => '2026-12-11'])['code'] === 'own_record');
$c2 = WorkProjects::create($pdo, $other['id'], ['title' => "Other work $sfx", 'kind' => 'solo']);
ck('review: an event from another project cannot be changed through this one',
   ProjectReview::saveEvent($pdo, (int) $c2['id'], $staff['id'], ['event_id' => $e['id'], 'title' => 'Hijack', 'kind' => 'other', 'on_date' => '2026-12-10'])['code'] === 'not_found'
   && ProjectReview::removeEvent($pdo, (int) $c2['id'], (int) $e['id'], $staff['id'])['code'] === 'not_found');
$tmp = ProjectReview::saveEvent($pdo, $pid, $staff['id'], ['title' => 'Rehearsal', 'kind' => 'other', 'on_date' => '2026-12-01']);
$rm = ProjectReview::removeEvent($pdo, $pid, (int) $tmp['id'], $staff['id']);
ck('review: staff remove an event', $rm['ok'] && !$pdo->query('SELECT COUNT(*) FROM work_project_events WHERE id = ' . (int) $tmp['id'])->fetchColumn());
ck('review: the lead cannot remove through the Studio', ProjectReview::removeEvent($pdo, $pid, (int) $e['id'], $lead['id'])['code'] === 'own_record');
$acts = array_column($audits(), 'action');
ck('review: event add, change and remove are all audited', in_array('project_staff_event_add', $acts, true) && in_array('project_staff_event_edit', $acts, true) && in_array('project_staff_event_remove', $acts, true));

/* ── The Studio wiring ── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('review: the four actions are admin-and-above (management list)', str_contains($api, "'project_view', 'project_staff_save', 'project_staff_event_save', 'project_staff_event_remove',"));
ck('review: writes need POST, and any Studio admin (the token too) is named in the audit trail', (bool) preg_match("/case 'project_staff_event_remove':\s*if \(\\\$method !== 'POST'\)[^\n]*\n\s*WorkProjects::\\\$actor = av_admin_actor\(\);/", $api));
ck('review: the Studio acts as the signed-in person', str_contains($api, "\$psMe = (int) \$memberCtx()['self_id'];"));
$js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('review: every record has "Review and edit" (or "View project" when it is yours)', str_contains($js, "(x.own ? 'View project' : 'Review and edit')"));
ck('review: the screen saves, adds and removes events through the review actions',
   str_contains($js, "post('project_staff_save'") && str_contains($js, "post('project_staff_event_save'") && str_contains($js, "post('project_staff_event_remove'"));

/* ── Live site: an unpublished project never shows on a profile ── */
$pdo->prepare("INSERT INTO team (name, role, email, active) VALUES (?, 'Volunteer', ?, 1)")->execute(["Lead Person $sfx", $lead['email']]);
$m = $pdo->query('SELECT * FROM team WHERE email = ' . $pdo->quote($lead['email']))->fetch(PDO::FETCH_ASSOC);
$titles = static fn() => array_column(PersonRecord::forMember($pdo, $m)['involved'] ?? [], 'title');
ck('live: a project nobody approved is not on the lead\'s public record', !in_array("Carol concert $sfx", $titles(), true));
ck('live: …though their own list (staff, letters) still has it', in_array("Carol concert $sfx", array_column(WorkProjects::involvedFor($pdo, $lead['id']), 'title'), true));
$pub = PublicProjects::decide($pdo, $pid, 'publish', '', $staff['email']);
$inv = PersonRecord::forMember($pdo, $m)['involved'] ?? [];
ck('live: once published it shows, linked to its public record', $pub['ok'] && in_array("Carol concert $sfx", array_column($inv, 'title'), true)
   && str_starts_with((string) ($inv[array_search("Carol concert $sfx", array_column($inv, 'title'), true)]['url'] ?? ''), '/projects/record/' . $pid));
PublicProjects::decide($pdo, $pid, 'withdraw', 'Checking the record.', $staff['email']);
ck('live: withdrawn, it goes from the profile again', !in_array("Carol concert $sfx", $titles(), true));
ck('live: the profile page links a published project', str_contains((string) file_get_contents(AV_ROOT . '/people/index.php'), "<?php if ((\$iv['url'] ?? '') !== ''): ?><a href=\"<?= e(\$iv['url']) ?>\">"));

/* ── The face reader on evidence photos (portal/projects.js) ── */
$pj = (string) file_get_contents(AV_ROOT . '/portal/projects.js');
ck('faces: large photos are read in overlapping tiles too, small ones enlarged', str_contains($pj, 'if (Math.max(W, H) >= TILE_FROM) {') && str_contains($pj, "scale: W < ENLARGE_BELOW && H < ENLARGE_BELOW ? 2 : 1"));
ck('faces: the same face from two passes is kept once', str_contains($pj, 'if (!kept.some(function (k) { return iou(k, f) > 0.4; })) kept.push(f);'));
ck('faces: a face too small to identify is counted, never suggested', str_contains($pj, 'if (Math.min(f.w, f.h) < FACE_MIN_PX) { small++; return; }'));
ck('faces: no face, or a failed read, says the photo still counts and publishing needs no faces',
   str_contains($pj, "' That is fine: a photo needs no faces to count as evidence or to be published.'") && str_contains($pj, "' The photo is saved all the same, and faces are not needed to publish.'"));
ck('faces: publishing has no face rule (the checklist is summary and something done)', array_column(PublicProjects::checklist($pdo, $pid), 'key') === ['live', 'summary', 'done']);

/* tidy */
foreach ([$pid, (int) $c2['id']] as $x) {
    foreach (['work_project_events', 'work_project_people', 'work_project_public'] as $t) $pdo->prepare("DELETE FROM $t WHERE project_id = ?")->execute([$x]);
    $pdo->prepare('DELETE FROM work_projects WHERE id = ?')->execute([$x]);
}
$pdo->prepare('DELETE FROM team WHERE email = ?')->execute([$lead['email']]);
