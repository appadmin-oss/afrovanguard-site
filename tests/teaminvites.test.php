<?php
/**
 * tests/teaminvites.test.php — adding people to a teaching team by email
 * (lib/CourseInvites), the global role following the team (CourseTeam::
 * syncUserRole), teaches() following the team, the Studio's team actions being
 * admin-only (editors cannot touch the team, through ac_save or otherwise), and
 * the one pass mark (lib/Grading::passMark, mirrored to courses.pass_mark).
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once __DIR__ . '/_grading.php';
require_once AV_ROOT . '/academy/_grading_actions.php';

$db = Database::pdo();
Grading::reset(); Grading::ensure(); CourseTeam::reset(); CourseTeam::ensure();
CourseInvites::setClock(null);

/* Suppressed mail is written to a directory (AV_MAIL_CAPTURE_DIR): read the link from it. */
$capDir = sys_get_temp_dir() . '/av-invite-cap-' . getmypid();
@mkdir($capDir, 0700, true);
array_map('unlink', glob($capDir . '/*') ?: []);
putenv('AV_MAIL_CAPTURE_DIR=' . $capDir);
$mailWas = getenv('AV_MAIL_DISABLED');
putenv('AV_MAIL_DISABLED=1');   // another suite may have switched it off and faked the roads
$mails = static function () use ($capDir): array {
    $out = [];
    foreach (glob($capDir . '/*.html') ?: [] as $f) $out[] = (string) file_get_contents($f);
    return $out;
};
$tokenIn = static function (string $html): string { return preg_match('~join\.php\?token=([a-f0-9]{64})~', $html, $m) ? $m[1] : ''; };

$course = gt_course('Invites Course ' . getmypid());
$crow = $db->query('SELECT * FROM courses WHERE id = ' . $course)->fetch(PDO::FETCH_ASSOC);
$coord = gt_user('Coral Coordinator', 'coordinator');

/* ══ No lead yet: the first person must be the lead ═════════════════════ */

ck('invite: a course with no lead defaults the picker to Lead', CourseTeam::defaultRole($course) === 'lead' && !CourseTeam::hasLead($course));
$email = 'new.lead.' . getmypid() . '@test.invalid';
$r = CourseInvites::addByEmail($course, $email, 'assistant', CourseTeam::STUDIO);
ck('invite: inviting an assistant to a lead-less course is refused, saying why', !$r['ok'] && ($r['code'] ?? '') === 'needs_lead' && str_contains($r['error'], 'lead'));

/* ══ Invite someone with no account ═════════════════════════════════════ */

$r = CourseInvites::addByEmail($course, strtoupper($email), 'lead', CourseTeam::STUDIO);
ck('invite: an unknown email becomes a pending invitation', $r['ok'] && !empty($r['invited']) && (int) $r['invite_id'] > 0);
$pend = CourseInvites::pending($course);
ck('invite: it shows as pending, lower-cased, as Lead', count($pend) === 1 && $pend[0]['email'] === $email && $pend[0]['role'] === 'lead' && !$pend[0]['expired']);
$m = $mails();
ck('invite: an email carrying a join link was sent (captured)', count($m) === 1 && str_contains($m[0], $email) && $tokenIn($m[0]) !== '');
$tok1 = $tokenIn($m[0] ?? '');
$row = CourseInvites::get((int) $r['invite_id']);
ck('invite: only the token\'s hash is stored', $row['token_hash'] === hash('sha256', $tok1) && !str_contains(json_encode($row), $tok1));
ck('invite: the link resolves to the invitation and its course', (CourseInvites::lookup($tok1)['course']['id'] ?? 0) == $course);
ck('invite: a made-up token resolves to nothing', CourseInvites::lookup(str_repeat('a', 64)) === null && CourseInvites::lookup('') === null);
$aud = (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'team.invite'")->fetchColumn();
ck('invite: the invitation is in the audit log', $aud >= 1);

/* Resend: a fresh link; the old one stops working. */
array_map('unlink', glob($capDir . '/*') ?: []);
ck('invite: resend works', CourseInvites::resend((int) $r['invite_id'], CourseTeam::STUDIO)['ok']);
$tok2 = $tokenIn($mails()[0] ?? '');
ck('invite: resending makes a new link and kills the old one', $tok2 !== '' && $tok2 !== $tok1 && CourseInvites::lookup($tok1) === null && CourseInvites::lookup($tok2) !== null);
ck('invite: the sent count goes up', (int) CourseInvites::get((int) $r['invite_id'])['sent_count'] === 2);

/* Expiry. */
CourseInvites::setClock(time() + (CourseInvites::TTL_DAYS + 1) * 86400);
ck('invite: after its expiry the link is dead and the list says expired', CourseInvites::lookup($tok2) === null && CourseInvites::pending($course)[0]['expired'] === true);
CourseInvites::setClock(null);

/* A learner cannot invite; the wrong account cannot accept. */
$learner = gt_user('Lola Learner');
ck('invite: a learner cannot add anyone', !CourseInvites::addByEmail($course, 'x@test.invalid', 'lead', $learner)['ok']);
$other = gt_user('Otto Other');
$acc = CourseInvites::accept($tok2, $other);
ck('invite: an account with a different email cannot accept', !$acc['ok'] && ($acc['code'] ?? '') === 'wrong_account' && CourseInvites::lookup($tok2) !== null);

/* Accept as a new account. */
$res = @CourseInvites::acceptNew($tok2, 'Nadia Newlead', 'a-strong-passphrase-2026');
$nid = (int) ($db->query("SELECT id FROM lms_users WHERE email = " . $db->quote($email))->fetchColumn());
ck('invite: accepting creates a verified account and seats it as lead', $res['ok'] && $nid > 0 && CourseTeam::roleOf($course, $nid) === 'lead'
   && (int) $db->query('SELECT email_verified FROM lms_users WHERE id = ' . $nid)->fetchColumn() === 1);
ck('invite: the accepted invitation is no longer pending', CourseInvites::pending($course) === []);
ck('invite: the link works once', CourseInvites::lookup($tok2) === null && !CourseInvites::accept($tok2, $nid)['ok']);
ck('invite: the new lead\'s Academy role became instructor', $db->query('SELECT role FROM lms_users WHERE id = ' . $nid)->fetchColumn() === 'instructor');
ck('invite: acceptance is audited', (int) $db->query("SELECT COUNT(*) FROM lms_audit WHERE action = 'team.invite.accept'")->fetchColumn() >= 1);

/* ══ Existing account holders are added at once, and told ════════════════ */

array_map('unlink', glob($capDir . '/*') ?: []);
$ada = gt_user('Ada Assistant');
$adaEmail = (string) $db->query('SELECT email FROM lms_users WHERE id = ' . $ada)->fetchColumn();
$r = CourseInvites::addByEmail($course, $adaEmail, CourseTeam::defaultRole($course), $nid);
ck('invite: once there is a lead, the default role is assistant', CourseTeam::defaultRole($course) === 'assistant');
ck('invite: an existing account is added straight away', $r['ok'] && !empty($r['added']) && CourseTeam::roleOf($course, $ada) === 'assistant');
$m = $mails();
ck('invite: and is emailed that they were added, with the teach link', count($m) === 1 && str_contains($m[0], 'teaching team') && str_contains($m[0], 'teach/' . $crow['slug']));
ck('invite: an assistant seat does not make someone an instructor', $db->query('SELECT role FROM lms_users WHERE id = ' . $ada)->fetchColumn() === 'learner');

/* Revoke. */
$r = CourseInvites::addByEmail($course, 'second.' . getmypid() . '@test.invalid', 'instructor', $nid);
$t3 = $tokenIn(array_values(array_filter($mails(), static fn($h) => str_contains($h, 'second.')))[0] ?? '');
ck('invite: revoking works and the link dies', CourseInvites::revoke((int) $r['invite_id'], $nid)['ok'] && CourseInvites::lookup($t3) === null && CourseInvites::pending($course) === []);

/* ══ The global role follows the team ════════════════════════════════════ */

$ike = gt_user('Ike Instructor');
CourseTeam::add($course, $ike, 'instructor', $nid);
ck('role: an instructor seat makes a learner an instructor', $db->query('SELECT role FROM lms_users WHERE id = ' . $ike)->fetchColumn() === 'instructor');
CourseTeam::add($course, $ike, 'assistant', $nid);
ck('role: down to assistant, they go back to learner', $db->query('SELECT role FROM lms_users WHERE id = ' . $ike)->fetchColumn() === 'learner');
CourseTeam::add($course, $ike, 'instructor', $nid);
CourseTeam::remove($course, $ike, $nid);
ck('role: removed from every team, back to what they were', $db->query('SELECT role FROM lms_users WHERE id = ' . $ike)->fetchColumn() === 'learner');
$mem = gt_user('Mo Member', 'member');
CourseTeam::add($course, $mem, 'instructor', $nid); CourseTeam::remove($course, $mem, $nid);
ck('role: a member returns to member, not learner', $db->query('SELECT role FROM lms_users WHERE id = ' . $mem)->fetchColumn() === 'member');
CourseTeam::add($course, $coord, 'instructor', $nid); CourseTeam::remove($course, $coord, $nid);
ck('role: a coordinator is never demoted', $db->query('SELECT role FROM lms_users WHERE id = ' . $coord)->fetchColumn() === 'coordinator');

/* ══ teaches() and the "Teaching" link follow the team ═══════════════════ */

$lms = new LmsRepository();
$u = static fn(int $id) => $db->query('SELECT * FROM lms_users WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
ck('teaches: the lead teaches the course', $lms->teaches($u($nid), $crow));
ck('teaches: an assistant on the team does too (view)', $lms->teaches($u($ada), $crow));
ck('teaches: someone off the team does not, whatever their role', !$lms->teaches($u($ike), $crow) && !$lms->teaches(['id' => $other, 'role' => 'instructor'], $crow));
ck('teaches: the api "me" call says who teaches (for the "Teaching" link)', CourseTeam::teachesAnything($ada) && !CourseTeam::teachesAnything($other));
$avh = (string) file_get_contents(AV_ROOT . '/assets/site/avh.js');
ck('teaches: the header relabels "Teach with us" as "Teaching" for them', str_contains($avh, "d.teaches") && str_contains($avh, "'Teaching'"));

/* ══ The teach console's team form: invites, refusals in plain words ═══ */

$csrf = av_csrf_token();
array_map('unlink', glob(AV_ROOT . '/db/cache/rl/*teach_team_invite*') ?: []);
$r = avgr_teach_action($crow, $ada, ['act' => 'team_add', 'email' => 'z@test.invalid', 'role' => 'lead', 'csrf' => $csrf]);
ck('console: an assistant cannot add to the team', !$r['ok'] && str_contains($r['msg'], 'lead'));
$r = avgr_teach_action($crow, $nid, ['act' => 'team_add', 'email' => 'console.' . getmypid() . '@test.invalid', 'role' => 'examiner', 'csrf' => $csrf]);
ck('console: the lead invites an external examiner by email', $r['ok'] && stripos($r['msg'], 'invitation') !== false);
$pi = CourseInvites::pending($course)[0] ?? null;
ck('console: the lead can resend and revoke it', $pi && avgr_teach_action($crow, $nid, ['act' => 'invite_resend', 'id' => $pi['id'], 'csrf' => $csrf])['ok']
   && avgr_teach_action($crow, $nid, ['act' => 'invite_revoke', 'id' => $pi['id'], 'csrf' => $csrf])['ok'] && CourseInvites::pending($course) === []);
$r = avgr_teach_action($crow, $nid, ['act' => 'team_remove', 'id' => $nid, 'csrf' => $csrf]);
ck('console: the last lead cannot be removed, and the page says why', !$r['ok'] && str_contains(strtolower($r['msg']), 'lead'));
array_map('unlink', glob(AV_ROOT . '/db/cache/rl/*teach_team_invite*') ?: []);

/* ══ The Studio: team changes are admin-only; ac_save cannot touch the team ═ */

$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
preg_match('~\$managementOnly\s*=\s*\[(.*?)\];~s', $api, $mo);
foreach (['ac_team', 'ac_team_add', 'ac_team_role', 'ac_team_remove', 'ac_team_invite_resend', 'ac_team_invite_revoke'] as $a) {
    ck("studio: $a is for admins only (an editor is refused)", isset($mo[1]) && str_contains($mo[1], "'$a'"));
}
preg_match('~case \'ac_save\':(.*?)case \'ac_team\':~s', $api, $save);
ck('studio: ac_save no longer reads instructor_email (an editor could appoint a lead with it)', isset($save[1]) && !str_contains($save[1], "\$body['instructor_email']") && !str_contains($save[1], 'CourseTeam::add'));
ck('studio: ac_save sets the pass mark through Grading, and never for an editor', isset($save[1]) && str_contains($save[1], "\$role !== 'editor'") && str_contains($save[1], 'Grading::setPassMark'));
ck('studio: adding by email goes through invitations, rate-limited', str_contains($api, 'CourseInvites::addByEmail') && str_contains($api, "av_rate_ok_for('ac_team_invite'"));
$studioJs = (string) file_get_contents(AV_ROOT . '/academy/studio/studio.js');
$studioHtml = (string) file_get_contents(AV_ROOT . '/academy/studio/index.php');
ck('studio: the Academy Studio team panel is not a form nested in the course form', !str_contains($studioHtml, 'id="teamForm"') && str_contains($studioHtml, 'id="teamAddBtn"') && str_contains($studioHtml, 'type="button" id="teamAddBtn"'));
$adminHtml = (string) file_get_contents(AV_ROOT . '/admin/index.php');
ck('studio: the main Studio has a team list instead of one instructor email', !str_contains($adminHtml, 'id="c_instructor"') && str_contains($adminHtml, 'id="c_team_list"'));
ck('studio: both Studios warn "No lead: nobody can grade this course"', str_contains($adminHtml, 'No lead: nobody can grade this course') && str_contains($studioHtml, 'No lead: nobody can grade this course')
   && str_contains($studioJs, 'has_lead === false'));

/* ══ One pass mark ══════════════════════════════════════════════════════ */

$c2 = gt_course('Pass Mark Course ' . getmypid());
$db->prepare('UPDATE courses SET pass_mark = 60 WHERE id = ?')->execute([$c2]);
ck('pass: with no grading rule yet, the course column is the fallback', Grading::passMark($c2) === 60);
ck('pass: the Studio (as admin) sets it through the grading rule', Grading::setPassMark($c2, 75, CourseTeam::STUDIO)['ok'] && Grading::passMark($c2) === 75);
ck('pass: and the course column is kept in step', (int) $db->query('SELECT pass_mark FROM courses WHERE id = ' . $c2)->fetchColumn() === 75);
$db->prepare('UPDATE courses SET pass_mark = 10 WHERE id = ?')->execute([$c2]);
ck('pass: course_grading wins over a stale column', Grading::passMark($c2) === 75);
$c2row = $db->query('SELECT * FROM courses WHERE id = ' . $c2)->fetch(PDO::FETCH_ASSOC);
$book = (new LmsCourseware(null, $lms))->grades(gt_user('Pat Passer'), $c2row);
ck('pass: lesson-graded courses (LmsCourseware) use the same pass mark', (int) $book['pass_mark'] === 75);
ck('pass: a learner cannot set it', !Grading::setPassMark($c2, 10, $learner)['ok']);

putenv('AV_MAIL_CAPTURE_DIR');
putenv($mailWas === false ? 'AV_MAIL_DISABLED' : 'AV_MAIL_DISABLED=' . $mailWas);
array_map('unlink', glob($capDir . '/*') ?: []);
@rmdir($capDir);

/* ══ The roster's certificate Issue/Revoke ask for a reason (lib/CertRegister) ═ */
$sj = (string) file_get_contents(AV_ROOT . '/academy/studio/studio.js');
$sh = (string) file_get_contents(AV_ROOT . '/academy/studio/index.php');
ck('cert: Issue and Revoke open a reason dialog, not prompt() or confirm()', str_contains($sj, "certAction('cert_issue'") && str_contains($sj, "certAction('cert_revoke'")
   && str_contains($sh, '<dialog class="reason-dlg" id="certReasonDlg"') && !preg_match('~rosterAction\(\'cert_~', $sj) && !str_contains($sj, 'window.prompt'));
ck('cert: the reason is sent, and a 422 message is shown in the dialog', str_contains($sj, 'reason: reason') && str_contains($sj, "err.textContent = (d && d.error)") && str_contains($sh, 'id="certReasonErr" class="team-err small" role="alert"'));
ck('cert: unmet requirements offer an override with its own reason', str_contains($sj, "d.code === 'requirements'") && str_contains($sj, 'payload.override_reason'));

/* The Studio's ac_team payload (admin/api.php $teamState) reads these from outside the class. */
$state = ['labels' => CourseTeam::LABELS, 'help' => CourseTeam::ROLE_HELP, 'roles' => CourseTeam::ROLES, 'invites' => CourseInvites::pending($course), 'default_role' => CourseTeam::defaultRole($course)];
ck('studio: the team payload builds (labels and help are public)', count($state['labels']) === 4 && count($state['help']) === 4);
