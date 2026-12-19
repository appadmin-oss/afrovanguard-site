<?php
/**
 * tests/roledirectory.test.php — the framework's role directory (lib/RoleDirectory.php,
 * §8.2) and what every appointment now carries (§8.3: deliverables, a review date).
 *
 *   A  the catalogue: sections A–I, every role a known department and kind
 *   B  an appointment naming a role takes its department, kind, title and duties
 *   C  deliverables and the review date, checked
 *   D  a role that carries authority is held for a second admin even when the
 *      form names only the role (the kind comes from the role)
 *   E  the review reminder: whoever they report to, once per review date
 *   F  the directory shows how many hold each role, and the Studio has it
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$pdo = Database::pdo();
(new ReflectionMethod('AdminAudit', 'ensure'))->invoke(null);
Appointments::ensure(); Notifications::ensure();
$sfx = bin2hex(random_bytes(4));
$mk = static function (string $name) use ($pdo, $sfx): int {
    $pdo->prepare("INSERT INTO lms_users (name, email, password_hash, role, status, email_verified) VALUES (?,?,'x','member','active',1)")
        ->execute([$name . ' ' . $sfx, strtolower(str_replace(' ', '.', $name)) . ".$sfx@example.org"]);
    return (int) $pdo->lastInsertId();
};
$notes = static function (int $uid, string $like) use ($pdo): int {
    $st = $pdo->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$uid, $like]);
    return (int) $st->fetchColumn();
};
$ada = $mk('Ada Roles'); $bola = $mk('Bola Roles'); $chi = $mk('Chi Roles');
$actor = "staff.$sfx@afrovanguard.org.ng";

/* ── A: the catalogue ────────────────────────────────────────────────── */
ck('A: about ninety roles, as the framework proposes', count(RoleDirectory::ROLES) >= 90);
$secs = array_unique(array_map(fn($r) => $r[0], RoleDirectory::ROLES));
sort($secs);
ck('A: every section A–I has roles, and no other section is used', $secs === array_keys(RoleDirectory::SECTIONS));
ck('A: every role\'s department is a known department', array_filter(RoleDirectory::ROLES, fn($r) => !isset(Appointments::DEPARTMENTS[$r[2]])) === []);
ck('A: every role\'s kind is a known kind', array_filter(RoleDirectory::ROLES, fn($r) => !isset(Appointments::KINDS[$r[3]])) === []);
$titles = array_map(fn($r) => strtolower($r[1]), RoleDirectory::ROLES);
ck('A: no two roles share a title', count($titles) === count(array_unique($titles)));
ck('A: keys fit the column', array_filter(array_keys(RoleDirectory::ROLES), fn($k) => strlen($k) > 40 || !preg_match('/^[a-z_]+$/', $k)) === []);
ck('A: the framework\'s own examples are there', RoleDirectory::has('media_documentation') && RoleDirectory::has('mobilisation_officer') && RoleDirectory::has('music_instructor') && RoleDirectory::has('project_coordinator'));
ck('A: specialised programme roles have their own department', RoleDirectory::get('chess_instructor')['department'] === 'programmes' && isset(Appointments::DEPARTMENTS['programmes']));
ck('A: an unknown key is not a role', RoleDirectory::get('chief_wizard') === null);

/* ── B: a role fills the appointment ─────────────────────────────────── */
$r = Appointments::appoint(['user_id' => $ada, 'role_key' => 'photographer'], $actor);
ck('B: naming only the role is enough', $r['ok'] ?? false);
$a = $r['appointment'] ?? [];
ck('B: it takes the role\'s title, department, kind and duties', $a['title'] === 'Photographer' && $a['department'] === 'communications' && $a['kind'] === 'officer' && $a['duties'] === 'Documents activities through photography');
ck('B: and keeps the role', $a['role_key'] === 'photographer' && $a['role_title'] === 'Photographer');
$r = Appointments::appoint(['user_id' => $ada, 'role_key' => 'media_documentation', 'title' => 'STS Media Documentation Officer', 'duties' => 'Keeps the STS photo archive'], $actor);
ck('B: what the form says wins over the role (a specific title, own duties)', ($r['appointment']['title'] ?? '') === 'STS Media Documentation Officer' && $r['appointment']['duties'] === 'Keeps the STS photo archive' && $r['appointment']['role_key'] === 'media_documentation');
$r = Appointments::appoint(['user_id' => $ada, 'role_key' => 'chief_wizard'], $actor);
ck('B: a role that is not in the directory is refused', !$r['ok'] && str_contains($r['error'], 'directory'));
$r = Appointments::appoint(['user_id' => $bola, 'department' => 'community', 'title' => 'Borehole steward', 'kind' => 'volunteer'], $actor);
ck('B: a function the directory lacks can still be appointed', ($r['ok'] ?? false) && $r['appointment']['role_key'] === '' && $r['appointment']['role_title'] === '');
$r = Appointments::appoint(['user_id' => $bola, 'role_key' => 'photographer'], $actor, $bola);
ck('B: still nobody appoints themselves', !$r['ok'] && $r['code'] === 'own_record');

/* ── C: deliverables and the review date ─────────────────────────────── */
$today = gmdate('Y-m-d');
$soon = gmdate('Y-m-d', time() + 30 * 86400);
$r = Appointments::appoint(['user_id' => $bola, 'role_key' => 'videographer', 'deliverables' => 'A two-minute film of each event', 'review_on' => $soon], $actor);
ck('C: deliverables and a review date are kept', ($r['ok'] ?? false) && $r['appointment']['deliverables'] === 'A two-minute film of each event' && $r['appointment']['review_on'] === $soon && !$r['appointment']['review_due']);
$vid = (int) $r['id'];
$r = Appointments::appoint(['user_id' => $bola, 'role_key' => 'video_editor', 'starts_on' => $today, 'review_on' => gmdate('Y-m-d', time() - 5 * 86400)], $actor);
ck('C: a review before the start is refused', !$r['ok'] && str_contains($r['error'], 'review date is before'));
$r = Appointments::appoint(['user_id' => $bola, 'role_key' => 'video_editor', 'review_on' => 'next spring'], $actor);
ck('C: a review date that is not a date is refused', !$r['ok'] && str_contains($r['error'], 'not a date'));
$r = Appointments::appoint(['user_id' => $bola, 'role_key' => 'video_editor', 'deliverables' => str_repeat('x', Appointments::DELIVERABLES_MAX + 1)], $actor);
ck('C: deliverables over the limit are refused', !$r['ok'] && str_contains($r['error'], 'deliverables'));
$r = Appointments::change($vid, ['deliverables' => 'A film of each event, and the raw footage filed', 'review_on' => gmdate('Y-m-d', time() + 60 * 86400)], $actor);
ck('C: both can be changed later', ($r['ok'] ?? false) && Appointments::find($vid)['deliverables'] === 'A film of each event, and the raw footage filed');
$st = $pdo->prepare("SELECT detail FROM lms_audit WHERE action = 'appointment_change' AND target = ? ORDER BY id DESC LIMIT 1");
$st->execute(['appointment:' . $vid]);
ck('C: and the change is audited', (string) $st->fetchColumn() !== '');
ck('C: the role cannot be swapped by a change (end it and appoint anew)', (Appointments::change($vid, ['role_key' => 'photographer'], $actor)['ok'] ?? false) && Appointments::find($vid)['role_key'] === 'videographer');

/* ── D: authority comes from the role too ────────────────────────────── */
ck('D: naming a lead role with no kind is a lead', Appointments::kindOf(['role_key' => 'communications_lead']) === 'lead' && Appointments::carriesAuthority(Appointments::kindOf(['role_key' => 'communications_lead'])));
ck('D: a coordinator role is held too', Appointments::carriesAuthority(Appointments::kindOf(['role_key' => 'project_coordinator'])));
ck('D: an officer role is not', !Appointments::carriesAuthority(Appointments::kindOf(['role_key' => 'photographer'])));
ck('D: a kind written on the form still counts', Appointments::kindOf(['role_key' => 'photographer', 'kind' => 'lead']) === 'lead');
ck('D: nothing at all is a volunteer', Appointments::kindOf([]) === 'volunteer');
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('D: the Studio holds by the resolved kind, not the raw form field', str_contains($api, "Appointments::carriesAuthority(Appointments::kindOf(\$body))") && !str_contains($api, "Appointments::carriesAuthority((string) (\$body['kind']"));

/* ── E: the review reminder ──────────────────────────────────────────── */
$due = Appointments::appoint(['user_id' => $chi, 'role_key' => 'field_officer', 'reports_to' => $ada, 'starts_on' => gmdate('Y-m-d', time() - 40 * 86400), 'review_on' => gmdate('Y-m-d', time() - 1 * 86400)], $actor);
$self = Appointments::appoint(['user_id' => $chi, 'role_key' => 'outreach_officer', 'starts_on' => gmdate('Y-m-d', time() - 40 * 86400), 'review_on' => $today], $actor);
$later = Appointments::appoint(['user_id' => $chi, 'role_key' => 'welfare_officer', 'reports_to' => $bola, 'review_on' => $soon], $actor);
ck('E: setup', ($due['ok'] ?? false) && ($self['ok'] ?? false) && ($later['ok'] ?? false) && Appointments::find((int) $due['id'])['review_due']);
$pdo->prepare('DELETE FROM user_notifications WHERE user_id IN (?,?,?)')->execute([$ada, $bola, $chi]);
Appointments::remindReviews($today);
ck('E: whoever they report to is told when the review is due', $notes($ada, 'Appointment review due') === 1);
ck('E: with nobody above them, the person is told', $notes($chi, 'Appointment review due') === 1);
ck('E: a review still to come tells nobody', $notes($bola, 'Appointment review due') === 0);
Appointments::remindReviews($today);
ck('E: once per review date, not every night', $notes($ada, 'Appointment review due') === 1 && $notes($chi, 'Appointment review due') === 1);
Appointments::end((int) $due['id'], 'Moved to another project', $actor);
Appointments::change((int) $self['id'], ['review_on' => gmdate('Y-m-d', time() - 40 * 86400 + 86400)], $actor);
$gone = Appointments::appoint(['user_id' => $chi, 'role_key' => 'field_research_officer', 'reports_to' => $bola, 'starts_on' => gmdate('Y-m-d', time() - 40 * 86400), 'review_on' => gmdate('Y-m-d', time() - 2 * 86400)], $actor);
Appointments::end((int) $gone['id'], 'The survey was cancelled', $actor);
Appointments::remindReviews($today);
ck('E: an appointment ended before its review is not reviewed', $notes($bola, 'Appointment review due') === 0);
ck('E: an ended appointment is not reviewed again', $notes($ada, 'Appointment review due') === 1);
ck('E: a new review date reminds again', $notes($chi, 'Appointment review due') === 2);
ck('E: the nightly run calls it', str_contains((string) file_get_contents(AV_ROOT . '/lib/Engage.php'), 'Appointments::remindReviews($today)'));

/* ── F: the directory and the Studio ─────────────────────────────────── */
$h = array_column(RoleDirectory::withHolders(), 'holders', 'key');
ck('F: the directory counts who holds each role now', ($h['photographer'] ?? 0) >= 1 && ($h['videographer'] ?? 0) >= 1);
ck('F: an ended appointment is not counted', ($h['field_officer'] ?? 0) === (int) $pdo->query("SELECT COUNT(*) FROM appointments WHERE role_key = 'field_officer' AND status = 'active'")->fetchColumn());
$ix = (string) file_get_contents(AV_ROOT . '/admin/index.php'); $js = (string) file_get_contents(AV_ROOT . '/admin/app.js');
ck('F: the Studio form has the role picker, deliverables and the review date', str_contains($ix, 'id="apRole"') && str_contains($ix, 'id="apDeliv"') && str_contains($ix, 'id="apReview"'));
ck('F: and sends them', str_contains($js, "role_key: \$('#apRole').value") && str_contains($js, "deliverables: \$('#apDeliv').value") && str_contains($js, "review_on: \$('#apReview').value"));
ck('F: the directory is listed with vacancies', str_contains($ix, 'id="apDir"') && str_contains($js, 'Vacant') && str_contains($api, "'roles' => RoleDirectory::withHolders()"));

foreach ([$ada, $bola, $chi] as $u) {
    $pdo->prepare('DELETE FROM appointments WHERE user_id = ?')->execute([$u]);
    $pdo->prepare('DELETE FROM user_notifications WHERE user_id = ?')->execute([$u]);
    $pdo->prepare('DELETE FROM lms_users WHERE id = ?')->execute([$u]);
}
