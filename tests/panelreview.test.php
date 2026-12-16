<?php
/**
 * tests/panelreview.test.php — Phase 3: the end-of-course presentation judged
 * by an independent panel (lib/PanelReview.php), its certificate gate, the
 * outside examiner through lib/CourseInvites, the panellist's and learner's
 * pages, and the role gating over HTTP.
 * Runbook: docs/academy/panel-presentations.md.
 */
declare(strict_types=1);
require_once __DIR__ . '/_grading.php';
require_once AV_ROOT . '/academy/_panel_actions.php';
require_once AV_ROOT . '/lib/StudioSections.php';

PanelReview::ensure();
CourseTeam::ensure();
$pdo = Database::pdo();
$lms = new LmsRepository();
$tag = 'pr' . getmypid();

/* ══ Schema: the runtime DDL and the three schema files agree ═══════════ */
$prCols = static function (string $sql, string $table): ?array {
    if (!preg_match('~CREATE TABLE IF NOT EXISTS ' . $table . '\s*\((.*?)\n\s*\)~s', $sql, $m)) return null;
    $cols = [];
    foreach (preg_split('/\r?\n/', $m[1]) as $line) {
        if (preg_match('/^\s*([a-z_][a-z0-9_]*)\s+[A-Z]/', $line, $mm) && !in_array(strtoupper($mm[1]), ['UNIQUE', 'PRIMARY', 'KEY', 'INDEX', 'CONSTRAINT'], true)) $cols[] = $mm[1];
    }
    sort($cols);
    return $cols;
};
$ddl = PanelReview::ddl();
foreach (['schema.sql', 'schema.mysql.sql', 'schema.pgsql.sql'] as $f) {
    $sql = (string) file_get_contents(AV_ROOT . '/db/' . $f);
    ck("schema: $f has a Phase 3 block", str_contains($sql, 'Phase 3'));
    $same = true;
    foreach (PanelReview::TABLES as $t) { $a = $prCols($ddl, $t); $b = $prCols($sql, $t); if ($a === null || $a !== $b) { $same = false; echo "    ($f: $t differs)\n"; } }
    ck("schema: $f declares every panel table with the runtime columns", $same);
}
ck('schema: MySQL creates its panel indexes without IF NOT EXISTS', !preg_match('~CREATE INDEX IF NOT EXISTS idx_panel~', (string) file_get_contents(AV_ROOT . '/db/schema.mysql.sql')));

/* ══ Fixtures ══════════════════════════════════════════════════════════ */
$prLesson = static function (int $cid, string $slug) use ($lms): array {
    $mid = $lms->addModule($cid, 'Module ' . $slug);
    return $lms->lessonById($lms->saveLesson(['module_id' => $mid, 'slug' => $slug, 'title' => 'Lesson ' . $slug, 'body_html' => '<p>l</p>', 'video_url' => '', 'quiz_json' => '']));
};
$cid = gt_course('Panel Course ' . $tag);
$slug = (string) $pdo->query('SELECT slug FROM courses WHERE id = ' . $cid)->fetchColumn();
$lesson = $prLesson($cid, $tag . '-l1');
$done = static function (int $uid) use ($cid, $lesson, $lms): void { gt_enrol($uid, $cid); $lms->markComplete($uid, $lesson); };

$lead = gt_user('Pr Lead');         CourseTeam::add($cid, $lead, 'lead', CourseTeam::STUDIO);
$teacher = gt_user('Pr Teacher');   CourseTeam::add($cid, $teacher, 'instructor', CourseTeam::STUDIO);
$indie = gt_user('Pr Independent');                                      // no teaching seat
$L1 = gt_user('Pr Learner One');    $done($L1);
$L2 = gt_user('Pr Learner Two');    $done($L2);
$L3 = gt_user('Pr Learner Three');  gt_enrol($L3, $cid);                 // coursework not done
$LX = gt_user('Pr Learner Early');  $done($LX);
$A = 'registrar@test.invalid';

/* ══ Required on every course (ADR 0047) ══════════════════════════════ */
/* A certificate issued before the rule: written as the old code wrote it, since none can be issued now. */
$heldBefore = static function (int $uid, int $course) use ($pdo): void {
    $pdo->prepare(Database::insertIgnore('certificates', ['user_id', 'course_id', 'serial']))->execute([$uid, $course, 'AV-' . strtoupper(bin2hex(random_bytes(6))) . '-2026']);
};
$s0 = PanelReview::settings($cid);
ck('required: a course nobody has set up still requires the presentation', $s0['enabled'] === true && $s0['required'] === true && $s0['saved'] === false && PanelReview::enabled($cid));
ck('required: the gate is shut until a passing result is released', PanelReview::certificateGate($L1, $cid) === false);
ck('required: a generated brief draws on the course and its lessons', str_contains($s0['brief'], 'Panel Course ' . $tag) && str_contains($s0['brief'], 'Lesson ' . $tag . '-l1'));
ck('required: the default rubric is 100 points; the pass mark is the course\'s own', $s0['max_points'] == 100 && $s0['pass_mark'] === Grading::passMark($cid));
ck('required: a learner who finishes the lessons is not certified on that alone', ($lms->completeIfDone($LX, $cid)['cert'] ?? null) === null && $lms->getCertificate($LX, $cid) === null);
$heldBefore($LX, $cid);
ck('required: the learner page is there without any setup', !str_contains(render_page(AV_ROOT . '/academy/presentation.php', ['course' => $slug]), 'Page not found'));
ck('required: every site sweeps again under the new rule', PanelReview::SWEEP_META !== 'panel_unpresented_sweep_v1');

/* ══ Settings ═════════════════════════════════════════════════════════ */
ck('settings: a malformed rubric is refused', !PanelReview::saveSettings($cid, ['enabled' => 1, 'rubric' => 'nonsense'], $A)['ok']);
ck('settings: a threshold of 0 is refused', (PanelReview::saveSettings($cid, ['enabled' => 1, 'threshold' => '0'], $A)['code'] ?? '') === 'threshold');
$r = PanelReview::saveSettings($cid, ['enabled' => 1, 'threshold' => '15', 'duration_min' => '20'], $A);
ck('settings: staff turn the presentation on', $r['ok'] && PanelReview::enabled($cid));
ck('settings: it cannot be turned off, with or without a reason', PanelReview::saveSettings($cid, ['enabled' => 0], $A)['ok'] && PanelReview::enabled($cid)
   && PanelReview::saveSettings($cid, ['enabled' => 0, 'reason' => 'pilot paused for review'], $A)['ok'] && PanelReview::enabled($cid) && PanelReview::settings($cid)['enabled']
   && !array_filter(PanelReview::events($cid), static fn($e) => str_contains((string) $e['detail'], 'turned OFF')));
ck('settings: the Studio overview shows every course as on', (bool) array_filter(PanelReview::overview(), static fn($o) => $o['id'] === $cid && $o['enabled'] === 1));
PanelReview::saveSettings($cid, ['enabled' => 1, 'brief' => "Your brief\n- Outcome one"], $A);
ck('settings: the edited brief is kept', PanelReview::settings($cid)['brief'] === "Your brief\n- Outcome one");

/* ══ The gate, on ═════════════════════════════════════════════════════ */
ck('gate: coursework done but no panel result: requirements not met', $lms->courseworkMet($L1, $cid) && !$lms->requirementsMet($L1, $cid));
ck('gate: no certificate is issued', ($lms->completeIfDone($L1, $cid)['cert'] ?? null) === null && $lms->issueCertificate($L1, $cid) === null);
/* The presentation MUST be done: a certificate issued while it was off does not stand once it is on. */
$rowX = $lms->certificateRow($LX, $cid);
ck('required: a certificate held without the presentation is revoked when it is turned on', $lms->getCertificate($LX, $cid) === null
   && CertRegister::isRevoked($rowX) && (string) $rowX['revoke_reason'] === PanelReview::NO_PRESENTATION);
ck('required: the revocation is on the certificate\'s trail and the panel log', (bool) array_filter(CertRegister::events((int) $rowX['id']), static fn($e) => $e['action'] === 'revoked')
   && (bool) array_filter(PanelReview::events($cid), static fn($e) => $e['action'] === 'sweep'));
ck('required: staff cannot reinstate it while the presentation is not passed', (CertRegister::reinstate((int) $rowX['id'], 'Issued before the rule changed', $A)['code'] ?? '') === 'presentation');
$LY = gt_user('Pr Learner Override'); $done($LY);
ck('required: not even an override issues the certificate without the presentation',
   (CertRegister::issue($LY, $cid, 'Finished the course', true, 'Director asked for it', $A)['code'] ?? '') === 'presentation' && $lms->certificateRow($LY, $cid) === null);
/* A course nobody ever set the presentation up on is swept too: the rule is every course. */
$cOff = gt_course('Panel Unset Course ' . $tag); $lOff = $prLesson($cOff, $tag . '-off'); $LZ = gt_user('Pr Learner Unset');
gt_enrol($LZ, $cOff); $lms->markComplete($LZ, $lOff); $heldBefore($LZ, $cOff);
ck('required: before the sweep the old certificate stands', $lms->getCertificate($LZ, $cOff) !== null);
$sw = PanelReview::revokeUnpresented(null, $A);
$rowZ = $lms->certificateRow($LZ, $cOff);
ck('required: the sweep takes back a certificate on a course with no presentation set up', $sw['ok'] && $lms->getCertificate($LZ, $cOff) === null
   && CertRegister::isRevoked($rowZ) && (string) $rowZ['revoke_reason'] === PanelReview::NO_PRESENTATION && in_array((string) $rowZ['serial'], $sw['serials'], true));
av_test_presented($LZ, $cOff); PanelReview::restoreAfterPass($LZ, $cOff);
ck('required: …and gives it back once that learner passes', $lms->getCertificate($LZ, $cOff) !== null);
/* Passing later gives the certificate back; a certificate revoked for another reason stays with staff. */
$bookX = (int) $pdo->query('SELECT COALESCE(MAX(id),0)+1000 FROM panel_bookings')->fetchColumn();
$pdo->prepare("INSERT INTO panel_results (booking_id, course_id, user_id, agreed_pct, passed, released_by, released_at) VALUES (?,?,?,?,1,?,?)")->execute([$bookX, $cid, $LX, 90, $A, gmdate('Y-m-d H:i:s')]);
PanelReview::restoreAfterPass($LX, $cid);
ck('required: once the learner passes, the certificate taken for want of it is reinstated', $lms->getCertificate($LX, $cid) !== null);
CertRegister::revoke((int) $rowX['id'], 'Found to be plagiarised work', $A);
PanelReview::restoreAfterPass($LX, $cid);
ck('required: a certificate revoked for another reason is not brought back', $lms->getCertificate($LX, $cid) === null);

/* ══ Sessions ═════════════════════════════════════════════════════════ */
ck('session: a venue or link is required', (PanelReview::saveSession($cid, ['starts' => '2026-12-20 10:00'], $A)['code'] ?? '') === 'where');
ck('session: an http (not https) link is refused', (PanelReview::saveSession($cid, ['starts' => '2026-12-20 10:00', 'link' => 'http://meet.test.invalid/x'], $A)['code'] ?? '') === 'link');
ck('session: a start is required', (PanelReview::saveSession($cid, ['venue' => 'Hall'], $A)['code'] ?? '') === 'starts');
$r = PanelReview::saveSession($cid, ['starts' => '2026-12-20T10:00', 'venue' => 'Studio Hall', 'link' => 'https://meet.test.invalid/panel', 'capacity' => 2], $A);
$sid = (int) ($r['id'] ?? 0);
ck('session: scheduled (Lagos time stored as UTC)', $r['ok'] && PanelReview::session($sid)['starts_at'] === '2026-12-20 09:00:00');

/* ══ Booking ══════════════════════════════════════════════════════════ */
ck('book: coursework must be complete', (PanelReview::book($sid, $L3, $A)['code'] ?? '') === 'coursework');
$b1 = (int) (PanelReview::book($sid, $L1, $A)['id'] ?? 0);
ck('book: a learner with the coursework done is booked', $b1 > 0 && PanelReview::openBooking($L1, $cid) !== null);
ck('book: not twice', (PanelReview::book($sid, $L1, $A)['code'] ?? '') === 'booked');
$b2 = (int) (PanelReview::book($sid, $L2, $A)['id'] ?? 0);
$L4 = gt_user('Pr Learner Four'); $done($L4);
ck('book: a full session refuses', $b2 > 0 && (PanelReview::book($sid, $L4, $A)['code'] ?? '') === 'full');

/* ══ The panel: size and independence ═════════════════════════════════ */
$mT = (int) PanelReview::addPanellist($sid, $teacher, $A)['id'];
ck('panel: one panellist is not a panel', !PanelReview::panelCheck($sid)['ok']);
$mL = (int) PanelReview::addPanellist($sid, $lead, $A)['id'];
$chk = PanelReview::panelCheck($sid);
ck('panel: two teaching-team seats (lead, instructor) are not independent', !$chk['ok'] && $chk['size'] === 2 && $chk['independent'] === 0);
ck('panel: nobody can score until the panel is valid', (PanelReview::canScore($mT, $b1)['code'] ?? '') === 'panel');
$aT = gt_user('Pr Assistant'); CourseTeam::add($cid, $aT, 'assistant', CourseTeam::STUDIO);
ck('panel: an assistant seat is not independent either', !PanelReview::isIndependent(['user_id' => $aT], $cid));
$mP = (int) PanelReview::addPanellist($sid, $indie, $A)['id'];
ck('panel: someone with no teaching seat makes it valid', PanelReview::panelCheck($sid)['ok'] && PanelReview::panelCheck($sid)['independent'] === 1);
ck('panel: a booked learner cannot sit on it', (PanelReview::addPanellist($sid, $L1, $A)['code'] ?? '') === 'learner');
ck('panel: nobody twice', (PanelReview::addPanellist($sid, $indie, $A)['code'] ?? '') === 'dup');

/* ══ The outside examiner, through CourseInvites ══════════════════════ */
$exEmail = 'examiner.' . $tag . '@test.invalid';
$r = PanelReview::inviteExaminer($sid, $exEmail, $A);
$inv = $pdo->query("SELECT * FROM course_invites WHERE email = '" . $exEmail . "'")->fetch(PDO::FETCH_ASSOC);
ck('examiner: invited through course_invites with the External examiner role', $r['ok'] && !empty($r['invited']) && $inv && $inv['role'] === 'examiner');
ck('examiner: no second token system (no panel_examiners table)', !in_array('panel_examiners', PanelReview::TABLES, true) && !str_contains($ddl, 'token'));
ck('examiner: listed as invited, not yet on the panel', count(PanelReview::invited($sid)) === 1 && count(PanelReview::panel($sid)) === 3);
ck('examiner: the invitation is recognised as a panel invitation (join.php sends them to My panels)', PanelReview::inviteIsForPanel((int) $inv['id']));
$tok = bin2hex(random_bytes(32));
$pdo->prepare('UPDATE course_invites SET token_hash = ? WHERE id = ?')->execute([hash('sha256', $tok), (int) $inv['id']]);
$ex = (int) @CourseInvites::acceptNew($tok, 'Pr Outside Examiner', 'a-long-test-password-1')['ok'] ? (int) $lms->findUserByEmail($exEmail)['id'] : 0;
$mE = $ex ? (int) (PanelReview::memberFor($sid, $ex)['id'] ?? 0) : 0;
ck('examiner: accepting seats them as External examiner and fills their panel seat', $ex > 0 && CourseTeam::roleOf($cid, $ex) === 'examiner' && $mE > 0);
$exRow = array_values(array_filter(PanelReview::panel($sid), static fn($m) => (int) $m['user_id'] === $ex))[0] ?? [];
ck('examiner: an External examiner seat counts as independent', ($exRow['kind'] ?? '') === 'examiner' && !empty($exRow['independent']) && PanelReview::panelCheck($sid)['independent'] === 2);
ck('examiner: somebody who teaches on the course is not made its examiner', (PanelReview::inviteExaminer($sid, (string) $pdo->query('SELECT email FROM lms_users WHERE id = ' . $teacher)->fetchColumn(), $A)['code'] ?? '') === 'teaches');
$ex2 = gt_user('Pr Examiner Two'); $ex2Email = (string) $pdo->query('SELECT email FROM lms_users WHERE id = ' . $ex2)->fetchColumn();
$s2 = (int) PanelReview::saveSession($cid, ['starts' => '2026-12-21 10:00', 'venue' => 'Room 2', 'capacity' => 4], $A)['id'];
$r = PanelReview::inviteExaminer($s2, $ex2Email, $A);
ck('examiner: an existing account is seated and put on the panel at once', $r['ok'] && !empty($r['added']) && CourseTeam::roleOf($cid, $ex2) === 'examiner' && PanelReview::memberFor($s2, $ex2) !== null);
ck('examiner: reaches only their assigned sessions', PanelReview::memberFor($sid, $ex2) === null && count(PanelReview::myPanels($ex2)) === 1);

/* ══ Conflicts of interest ════════════════════════════════════════════ */
ck('conflict: no scoring before a declaration', (PanelReview::canScore($mT, $b1)['code'] ?? '') === 'declare');
ck('conflict: "no conflict" recorded', PanelReview::declareInterest($mT, $L1, false, '', 'teacher')['ok'] && PanelReview::standingFor($mT, $L1) === 'clear' && PanelReview::canScore($mT, $b1)['ok']);
ck('conflict: a conflict needs a description', (PanelReview::declareInterest($mP, $L1, true, 'x', 'indie')['code'] ?? '') === 'detail');
PanelReview::declareInterest($mP, $L1, true, 'We worked together last year', 'indie');
ck('conflict: a declared conflict blocks scoring until an admin decides', PanelReview::standingFor($mP, $L1) === 'pending' && (PanelReview::canScore($mP, $b1)['code'] ?? '') === 'pending');
ck('conflict: the panellist cannot withdraw it', (PanelReview::declareInterest($mP, $L1, false, '', 'indie')['code'] ?? '') === 'conflict');
$dP = (int) PanelReview::declaration($mP, $L1)['id'];
ck('conflict: deciding needs a reason', (PanelReview::decideConflict($dP, 'accepted', '', $A)['code'] ?? '') === 'reason');
ck('conflict: an admin accepts it with a reason: they may score', PanelReview::decideConflict($dP, 'accepted', 'Distant; no current tie', $A)['ok'] && PanelReview::canScore($mP, $b1)['ok']);
/* A conflict the lead declared when marking this course's work (grading_conflicts) blocks a panel "no conflict". */
$pdo->prepare(Database::insertIgnore('grading_conflicts', ['course_id', 'marker_id', 'learner_id', 'reason', 'declared_at']))->execute([$cid, $lead, $L1, 'sibling', gmdate('Y-m-d H:i:s')]);
ck('conflict: a marking conflict (grading_conflicts) blocks a panel "no conflict"', (PanelReview::declareInterest($mL, $L1, false, '', 'lead')['code'] ?? '') === 'marking_conflict');
PanelReview::declareInterest($mL, $L1, true, 'My sibling, declared when marking', 'lead');
$dL = (int) PanelReview::declaration($mL, $L1)['id'];
PanelReview::decideConflict($dL, 'excluded', 'Close family: excluded', $A);
ck('conflict: an excluded panellist cannot score that learner', PanelReview::standingFor($mL, $L1) === 'excluded' && (PanelReview::canScore($mL, $b1)['code'] ?? '') === 'excluded');
PanelReview::declareInterest($mE, $L1, false, '', 'examiner');

/* ══ Independent scoring and visibility ═══════════════════════════════ */
ck('score: a draft may be incomplete', PanelReview::saveScore($mT, $b1, [0 => 20], 'started', false, 'teacher')['ok']);
ck('score: another panellist never sees a draft', PanelReview::scoresVisibleTo($mP, $b1)['others'] === [] && PanelReview::submittedScores($b1) === []);
ck('score: a submission needs every criterion', (PanelReview::saveScore($mT, $b1, [0 => 20], 'x', true, 'teacher')['code'] ?? '') === 'incomplete');
ck('score: a submission needs comments', (PanelReview::saveScore($mT, $b1, [30, 30, 20, 20], '', true, 'teacher')['code'] ?? '') === 'comments');
ck('score: out of range is refused', (PanelReview::saveScore($mT, $b1, [31, 30, 20, 20], 'x', true, 'teacher')['code'] ?? '') === 'range');
ck('score: the teacher submits 100%', (PanelReview::saveScore($mT, $b1, [30, 30, 20, 20], 'Excellent throughout', true, 'teacher')['pct'] ?? 0) == 100);
ck('score: before submitting, the independent panellist cannot see it', PanelReview::scoresVisibleTo($mP, $b1)['locked'] === true && PanelReview::scoresVisibleTo($mP, $b1)['others'] === []);
PanelReview::saveScore($mP, $b1, [15, 15, 10, 10], 'Covered half the outcomes', true, 'indie');
$vP = PanelReview::scoresVisibleTo($mP, $b1);
ck('score: after submitting, they see the others\' submitted scores', !$vP['locked'] && count($vP['others']) === 1 && (int) $vP['others'][0]['member_id'] === $mT);
ck('score: the examiner, not yet submitted, still sees none', PanelReview::scoresVisibleTo($mE, $b1)['others'] === []);
ck('score: the excluded panellist sees none', PanelReview::scoresVisibleTo($mL, $b1)['others'] === []);
ck('score: a submitted score cannot change', (PanelReview::saveScore($mT, $b1, [10, 10, 10, 10], 'changed', true, 'teacher')['code'] ?? '') === 'submitted');
ck('score: removing a panellist who has scored is refused', (PanelReview::removePanellist($mT, 'no longer available', $A)['code'] ?? '') === 'scored');
ck('score: removing needs a reason', (PanelReview::removePanellist($mE, '', $A)['code'] ?? '') === 'reason');

/* ══ Agreement: threshold, lock, amendment ═══════════════════════════ */
$st = PanelReview::agreementState($b1);
ck('agree: blocked while an eligible panellist has not submitted', !$st['ok'] && (bool) array_filter($st['blockers'], static fn($x) => str_contains($x, 'Pr Outside Examiner')));
ck('agree: refused while blocked', (PanelReview::agree($b1, null, 'n', 'fb', $A)['code'] ?? '') === 'not_ready');
PanelReview::saveScore($mE, $b1, [25, 25, 15, 15], 'Solid, some gaps', true, 'examiner');
$st = PanelReview::agreementState($b1);
ck('agree: the excluded panellist is not counted; the spread is computed', $st['ok'] && $st['eligible'] === 3 && $st['submitted'] === 3 && $st['spread'] == 50 && $st['needs_note']);
ck('agree: with three scores (100, 50, 80) the suggestion is the median, not the mean', $st['suggested'] == 80 && $st['median'] == 80 && abs($st['mean'] - 76.7) < 0.01 && $st['low'] == 50 && $st['high'] == 100);
ck('agree: each criterion carries the panel mean and spread', count($st['criteria']) === 4 && abs($st['criteria'][0]['mean'] - 23.33) < 0.01 && $st['criteria'][0]['spread'] == 50 && $st['weak'] === []);
ck('agree: a spread over the threshold needs a reconciliation note', (PanelReview::agree($b1, 80, '', 'Good work', $A)['code'] ?? '') === 'note');
ck('agree: feedback is required', (PanelReview::agree($b1, 80, 'Discussed: teacher generous', '', $A)['code'] ?? '') === 'feedback');
$csrf = av_csrf_token();
$who = ['id' => $teacher, 'email' => 'teacher@test.invalid'];
ck('agree: a panel form without a valid CSRF token is refused', !avpn_panel_action($who, ['act' => 'agree', 'booking' => $b1, 'pct' => '80', 'note' => 'n', 'feedback' => 'f'])['ok']);
$r = avpn_panel_action($who, ['csrf' => $csrf, 'act' => 'agree', 'booking' => $b1, 'pct' => '80', 'note' => 'Discussed; the teacher was generous on scope', 'feedback' => 'A clear presentation; tighten the evidence.']);
ck('agree: a panellist agrees from the panel page; the result is locked', $r['ok'] && PanelReview::result($b1) !== null && (float) PanelReview::result($b1)['agreed_pct'] == 80);
ck('agree: a second agreement is refused (locked)', (PanelReview::agree($b1, 90, 'n again', 'fb', $A)['code'] ?? '') === 'locked');
ck('agree: nobody scores after agreement', (PanelReview::canScore($mE, $b1)['code'] ?? '') === 'agreed');
ck('agree: the booking cannot be cancelled', (PanelReview::unbook($b1, 'learner asked', $A)['code'] ?? '') === 'agreed');
ck('agree: the session cannot be cancelled', (PanelReview::cancelSession($sid, 'venue unavailable', $A)['code'] ?? '') === 'agreed');
ck('agree: not released yet, so no certificate', !$lms->requirementsMet($L1, $cid) && ($lms->completeIfDone($L1, $cid)['cert'] ?? null) === null);
$lv = PanelReview::learnerView($L1, $cid);
ck('agree: the learner sees "awaiting", not the result', $lv['awaiting'] && $lv['results'] === []);
ck('amend: needs a reason', (PanelReview::amend($b1, 85, '', '', $A)['code'] ?? '') === 'reason');
ck('amend: an admin changes the agreed result with a reason, logged old → new', PanelReview::amend($b1, 85, 'Arithmetic slip in the mean', '', $A)['ok']
   && (float) PanelReview::result($b1)['agreed_pct'] == 85 && (bool) array_filter(PanelReview::events($cid), static fn($e) => $e['action'] === 'amend' && str_contains((string) $e['detail'], '80% → 85%')));

/* ══ Release issues the certificate through the one path ══════════════ */
$r = PanelReview::release($b1, 0, $A);
ck('release: a passing result releases and issues the certificate', $r['ok'] && $r['certificates'] === 1 && $lms->getCertificate($L1, $cid) !== null && PanelReview::hasPassed($L1, $cid));
ck('required: the sweep leaves a learner who passed the presentation alone', PanelReview::revokeUnpresented($cid, $A)['ok'] && $lms->getCertificate($L1, $cid) !== null);
ck('release: nothing to release twice', (PanelReview::release($b1, 0, $A)['code'] ?? '') === 'nothing');
ck('release: logged to lms_audit too', (int) $pdo->query("SELECT COUNT(*) FROM lms_audit WHERE action LIKE 'panel.%'")->fetchColumn() >= 10);

/* A failing result: released, no certificate. */
foreach ([$mT, $mP, $mL, $mE] as $m) PanelReview::declareInterest($m, $L2, false, '', 'p');
foreach ([[$mT, [10, 10, 5, 5]], [$mP, [12, 10, 5, 5]], [$mL, [10, 12, 5, 5]], [$mE, [10, 10, 6, 5]]] as [$m, $sc]) PanelReview::saveScore($m, $b2, $sc, 'Below the bar', true, 'p');
$st = PanelReview::agreementState($b2);
ck('fail: a small spread needs no note', $st['ok'] && !$st['needs_note']);
ck('fail: every criterion below the floor is named', $st['weak'] === ['Covers the course\'s scope', 'Understanding and accuracy', 'Application', 'Communication and answers to questions']);
ck('agree: a score outside the panel\'s range needs a written reason', (PanelReview::agree($b2, 95, '', 'Generous', $A)['code'] ?? '') === 'outside' && PanelReview::result($b2) === null);
/* The criterion floor: a total over the pass mark does not cover a criterion left unmet. */
$crit = PanelReview::settings($cid)['criteria'];
$sheets = [['scores' => [30, 30, 20, 2]], ['scores' => [30, 30, 20, 4]]];   // 83% overall; 15% on communication
$cs = PanelReview::criterionStats($crit, $sheets, 15);
$weak = array_values(array_map(static fn($c) => $c['name'], array_filter($cs, static fn($c) => $c['weak'])));
ck('floor: 83% overall with communication at 15% is not a pass', $weak === ['Communication and answers to questions']
   && !PanelReview::passes(83.0, ['pass_mark' => 70, 'weak' => $weak]) && PanelReview::passes(83.0, ['pass_mark' => 70, 'weak' => []]));
ck('floor: exactly at the floor is met', !PanelReview::criterionStats($crit, [['scores' => [12, 12, 8, 8]]], 15)[3]['weak']);
ck('split: panellists far apart on one criterion are flagged even when the totals agree',
   PanelReview::criterionStats($crit, [['scores' => [30, 0, 20, 20]], ['scores' => [0, 30, 20, 20]]], 15)[0]['divergent']);
ck('median: odd and even counts', PanelReview::median([50, 100, 80]) == 80.0 && PanelReview::median([60, 70, 80, 100]) == 75.0);
ck('fail: agreed below the pass mark', PanelReview::agree($b2, null, '', 'Not yet: revisit modules 2 and 3.', $A)['passed'] === false);
PanelReview::release(0, $sid, $A);
ck('fail: released, no certificate', $lms->getCertificate($L2, $cid) === null && !$lms->requirementsMet($L2, $cid) && PanelReview::learnerView($L2, $cid)['results'] !== []);
ck('fail: the learner can be booked again', PanelReview::openBooking($L2, $cid) === null);
/* A panel that agrees on the total but splits on a criterion still has to say how it settled it. */
$sidS = (int) PanelReview::saveSession($cid, ['starts' => '2026-12-21T10:00', 'venue' => 'Split Room'], $A)['id'];
$bS = (int) (PanelReview::book($sidS, $L4, $A)['id'] ?? 0);
$sT = (int) PanelReview::addPanellist($sidS, $teacher, $A)['id']; $sP = (int) PanelReview::addPanellist($sidS, $indie, $A)['id'];
foreach ([$sT, $sP] as $m) PanelReview::declareInterest($m, $L4, false, '', 'p');
PanelReview::saveScore($sT, $bS, [30, 0, 20, 20], 'Scope full, accuracy poor', true, 'p');
PanelReview::saveScore($sP, $bS, [0, 30, 20, 20], 'Accurate, scope thin', true, 'p');
$stS = PanelReview::agreementState($bS);
ck('split: equal totals (70 and 70) but a split on two criteria needs a note', $bS > 0 && $stS['ok'] && $stS['spread'] == 0 && $stS['needs_note']
   && (PanelReview::agree($bS, null, '', 'Mixed', $A)['code'] ?? '') === 'note' && PanelReview::result($bS) === null);

/* ══ Pages ═════════════════════════════════════════════════════════════ */
gt_sign_in($L1);
$h = render_page(AV_ROOT . '/academy/presentation.php', ['course' => $slug]);
ck('learner page: shows the released result and feedback', str_contains($h, '85') && str_contains($h, 'tighten the evidence') && str_contains($h, 'Your brief'));
gt_sign_in($L4);
$h = render_page(AV_ROOT . '/academy/presentation.php', ['course' => $slug]);
ck('learner page: an unbooked learner sees the brief, not anyone\'s result', str_contains($h, 'Your brief') && !str_contains($h, 'tighten the evidence'));
ck('learner: a learner cannot score (not on the panel)', !avpn_panel_action(['id' => $L4, 'email' => 'l4@test.invalid'], ['csrf' => $csrf, 'act' => 'score', 'booking' => $b1, 's' => [30, 30, 20, 20], 'comments' => 'me', 'submit' => '1'])['ok']);
ck('learner: …nor declare on a panel', !avpn_panel_action(['id' => $L4, 'email' => 'l4@test.invalid'], ['csrf' => $csrf, 'act' => 'declare', 'session' => $sid, 'learner' => $L1, 'conflict' => '0'])['ok']);
$h = render_page(AV_ROOT . '/academy/panels.php', ['session' => (string) $sid]);
ck('panels page: a learner opening a session is a 404', str_contains($h, 'Page not found'));
gt_sign_in($teacher);
$h = render_page(AV_ROOT . '/academy/panels.php');
ck('panels page: "My panels" lists the panellist\'s sessions', str_contains($h, 'Panel Course ' . $tag));
$h = render_page(AV_ROOT . '/academy/panels.php', ['session' => (string) $sid]);
ck('panels page: a session shows the panel, the brief and the learners', str_contains($h, 'Pr Outside Examiner') && str_contains($h, 'External examiner') && str_contains($h, 'Pr Learner One') && str_contains($h, 'Outcome one'));
gt_sign_in($ex2);
$h = render_page(AV_ROOT . '/academy/panels.php', ['session' => (string) $sid]);
ck('panels page: an examiner opening another session is a 404', str_contains($h, 'Page not found'));
gt_sign_in(0);

/* ══ The person drawer (Phase 4) ══════════════════════════════════════ */
$pp = AcademyPeople::person($L1);
$pc = array_values(array_filter($pp['courses'] ?? [], static fn($c) => (int) ($c['id'] ?? $c['course_id'] ?? 0) === $cid))[0] ?? null;
ck('people: the person record carries the panel result', $pc !== null && ($pc['panel']['state'] ?? '') === 'passed' && (float) $pc['panel']['agreed_pct'] == 85);

/* ══ Studio registry and HTTP role gating ═════════════════════════════ */
$apiSrc = (string) file_get_contents(AV_ROOT . '/admin/api.php');
preg_match('~\$managementOnly\s*=\s*\[(.*?)\];~s', $apiSrc, $mo);
$panelActs = ['panel_overview', 'panel_course', 'panel_settings_save', 'panel_brief', 'panel_session_save', 'panel_session_cancel', 'panel_member_add', 'panel_member_remove', 'panel_book', 'panel_unbook', 'panel_conflict_decide', 'panel_agree', 'panel_amend', 'panel_release', 'panel_examiner_invite', 'panel_slides'];
ck('studio: every panel action is admin-and-above', count(array_filter($panelActs, static fn($a) => str_contains($mo[1] ?? '', "'" . $a . "'"))) === count($panelActs));
ck('studio: a Presentations section exists for admins', (StudioSections::minRoles()['panels'] ?? '') === 'admin');

if (!defined('ADMIN_TOKEN')) define('ADMIN_TOKEN', 'cr-test-admin-token-0123456789abcdef0123456789');
$prKeep = getenv('AV_ADMIN_TOKEN'); putenv('AV_ADMIN_TOKEN=' . ADMIN_TOKEN);
$prPort = 0;
if ($sv = @stream_socket_server('tcp://127.0.0.1:0', $e1, $e2)) { $nm = (string) stream_socket_get_name($sv, false); $prPort = (int) substr($nm, strrpos($nm, ':') + 1); fclose($sv); }
$prLog = tempnam(sys_get_temp_dir(), 'avpr');
$prProc = $prPort > 0 ? @proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $prPort, AV_ROOT . '/router.php'], [0 => ['pipe', 'r'], 1 => ['file', $prLog, 'a'], 2 => ['file', $prLog, 'a']], $prPipes, AV_ROOT) : null;
$prUp = false;
if (is_resource($prProc)) for ($i = 0; $i < 100 && !$prUp; $i++) { $so = @fsockopen('127.0.0.1', $prPort, $e1, $e2, 0.2); if ($so) { fclose($so); $prUp = true; } else usleep(50000); }
$prHttp = static function (string $path, array $hdr = [], ?array $post = null) use ($prPort): array {
    $opt = ['method' => $post === null ? 'GET' : 'POST', 'ignore_errors' => true, 'timeout' => 20, 'header' => implode("\r\n", array_merge(['Content-Type: application/json', 'User-Agent: Mozilla/5.0 (X11; Linux x86_64) AvTest'], $hdr))];
    if ($post !== null) $opt['content'] = (string) json_encode($post);
    $raw = (string) @file_get_contents('http://127.0.0.1:' . $prPort . $path, false, stream_context_create(['http' => $opt]));
    $code = 0; foreach ($http_response_header ?? [] as $hh) if (preg_match('~^HTTP/\S+ (\d{3})~', $hh, $mm)) $code = (int) $mm[1];
    return [$code, json_decode($raw, true), $raw];
};
if (!$prUp) {
    echo "  (skipped: could not start a loopback HTTP server)\n";
} else {
    $lc = static function (int $uid) use ($pdo): string {
        $t = bin2hex(random_bytes(20));
        $pdo->prepare('INSERT INTO lms_sessions (user_id, token_hash, expires_at) VALUES (?,?,?)')->execute([$uid, hash('sha256', $t), gmdate('Y-m-d H:i:s', time() + 3600)]);
        return 'Cookie: ' . LmsAuth::COOKIE . '=' . $t;
    };
    $ed = 'Cookie: ' . AV_ADMIN_COOKIE . '=' . av_admin_cookie_value(time() + 600, 'p1', 'editor', 't', av_secret(), true);
    $ad = 'Cookie: ' . AV_ADMIN_COOKIE . '=' . av_admin_cookie_value(time() + 600, 'p2', 'admin', 't', av_secret(), true);
    [$code] = $prHttp('/admin/api.php?action=panel_overview', [$ed]);
    ck('http: an editor gets 403 on the presentations overview', $code === 403);
    [$code] = $prHttp('/admin/api.php?action=panel_agree', [$ed, 'X-CSRF-Token: ' . av_csrf_token()], ['booking_id' => $b1, 'pct' => 99, 'feedback' => 'x']);
    ck('http: an editor cannot agree a result (403)', $code === 403);
    [$code] = $prHttp('/admin/api.php?action=panel_course&course_id=' . $cid, [$lc($L4)]);
    ck('http: a signed-in learner is refused the Studio (401)', $code === 401);
    [$code] = $prHttp('/admin/api.php?action=panel_amend', [$lc($L4)], ['booking_id' => $b1, 'pct' => 0, 'reason' => 'learner tries']);
    ck('http: a learner cannot amend a result (401), and it is unchanged', $code === 401 && (float) PanelReview::result($b1)['agreed_pct'] == 85);
    [$code] = $prHttp('/admin/api.php?action=panel_course&course_id=' . $cid, [$lc($ex)]);
    ck('http: an outside examiner\'s account cannot reach the Studio (401)', $code === 401);
    [$code] = $prHttp('/admin/api.php?action=panel_release', [$lc($ex)], ['booking_id' => $b1]);
    ck('http: …nor release a result', $code === 401);
    [$code, , $raw] = $prHttp('/academy/panels.php?session=' . $s2, [$lc($ex)]);
    ck('http: an examiner opening a session they are not on gets 404', $code === 404);
    [$code, , $raw] = $prHttp('/academy/panels.php?session=' . $sid, [$lc($ex)]);
    ck('http: …and their own session opens (200)', $code === 200 && str_contains($raw, 'Pr Learner One'));
    [$code, , $raw] = $prHttp('/academy/panels.php?file=' . $b1, [$lc($L4)]);
    ck('http: a learner cannot download another learner\'s slides', $code === 404);
    [$code, $j] = $prHttp('/admin/api.php?action=panel_course&course_id=' . $cid, [$ad]);
    ck('http: an admin gets the course detail', $code === 200 && !empty($j['ok']) && count($j['sessions']) === 3);
    [$code, $j] = $prHttp('/admin/api.php?action=panel_amend', ['Authorization: Bearer ' . ADMIN_TOKEN], ['booking_id' => $b1, 'pct' => 70]);
    ck('http: an amendment without a reason is 422', $code === 422 && ($j['code'] ?? '') === 'reason');
    [$code, $j] = $prHttp('/admin/api.php?action=panel_session_save', ['Authorization: Bearer ' . ADMIN_TOKEN], ['course_id' => $cid, 'starts' => '2026-12-22 10:00', 'venue' => 'Room 3']);
    ck('http: an admin schedules a session', $code === 200 && !empty($j['ok']));
}
if (is_resource($prProc)) { proc_terminate($prProc); proc_close($prProc); }
@unlink($prLog);
putenv($prKeep === false ? 'AV_ADMIN_TOKEN' : 'AV_ADMIN_TOKEN=' . $prKeep);

/* ══ Source rules: no inline JS on the new pages ══════════════════════ */
foreach (['academy/panels.php', 'academy/presentation.php', 'academy/_panel_actions.php', 'admin/panels.js'] as $f) {
    $src = (string) file_get_contents(AV_ROOT . '/' . $f);
    ck("csp: $f has no inline handlers or script blocks", !preg_match('~\son[a-z]+\s*=\s*["\']|<script(?![^>]*\bsrc=)~i', $src));
}
