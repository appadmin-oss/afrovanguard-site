<?php
/**
 * tests/enforcement20.test.php — fairness audit, batch G: nothing taken
 * without a reason.
 *
 *   • A certificate could be revoked, a learner's progress reset or a
 *     learner unenrolled with one click: no reason, no notice, no record.
 *     A certificate could be issued by hand to oneself.
 *   • Re-running the founding-member seed put everybody back to the list's
 *     level (undoing promotions, and demotions decided in a case) and
 *     brought withdrawn gate cards back to life; any admin could run it.
 *   • Ending a membership, or declining or withdrawing a verification,
 *     told the member nothing, and an admin could verify themselves.
 *
 * Behaviour, plus one route check. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e20 = Database::pdo();
$e20User = static function (string $name, string $role = 'member') use ($e20): int {
    $e20->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p20.test', 'x', $role, 'active']);
    return (int) $e20->lastInsertId();
};
$e20Told = static function (int $id, string $like) use ($e20): int {
    $st = $e20->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$id, $like]);
    return (int) $st->fetchColumn();
};
$e20Email = static function (int $id) use ($e20): string {
    $st = $e20->prepare('SELECT email FROM lms_users WHERE id = ?'); $st->execute([$id]); return (string) $st->fetchColumn();
};
$staff = $e20User('Staff Twenty', 'admin');

/* ── A learner's certificate and progress ────────────────────────────── */
$lms = new LmsRepository();
$e20->prepare("INSERT INTO courses (slug, title, summary, status, access_type, pass_mark) VALUES (?, 'Twenty Course', 'x', 'published', 'open', 70)")
    ->execute(['p20-course-' . bin2hex(random_bytes(3))]);
$course = ['id' => (int) $e20->lastInsertId(), 'title' => 'Twenty Course'];
$learner = $e20User('Learner Twenty', 'learner');
$lms->enrol($learner, $course['id']);
av_test_presented($learner, $course['id']);   // every course requires the panel presentation (ADR 0047)

ck('enforcement P20: nobody issues a certificate to themselves by hand', (LearnerActions::issueCertificate($lms, $staff, $course, $staff)['code'] ?? '') === 'own_account');
ck('enforcement P20: a hand issue needs a reason (the certificate register)', (LearnerActions::issueCertificate($lms, $learner, $course, $staff)['code'] ?? '') === 'reason');
ck('enforcement P20: …and an override with its own reason when the course is not finished',
   (LearnerActions::issueCertificate($lms, $learner, $course, $staff, 'Completed the course on paper at the centre.')['code'] ?? '') === 'requirements');
$iss = LearnerActions::issueCertificate($lms, $learner, $course, $staff, 'Completed the course on paper at the centre.', true, 'The paper record was checked by the Registrar.');
ck('enforcement P20: staff issue one to a learner', !empty($iss['ok']) && !empty($iss['serial']));
ck('enforcement P20: a certificate is not revoked without a reason', (LearnerActions::revokeCertificate($lms, $learner, $course, '', $staff)['code'] ?? '') === 'reason'
   && $lms->getCertificate($learner, $course['id']) !== null);
$rv = LearnerActions::revokeCertificate($lms, $learner, $course, 'Issued to the wrong learner by mistake.', $staff);
ck('enforcement P20: with one, it is', !empty($rv['ok']) && $lms->getCertificate($learner, $course['id']) === null);
$e20CertId = (int) ($lms->certificateRow($learner, $course['id'])['id'] ?? 0);
ck('enforcement P20: the Learners screen cannot reinstate one\'s own certificate', (LearnerActions::reinstateCertificateById($e20CertId, 'Reinstating my own certificate here.', $learner)['code'] ?? '') === 'own_account');
ck('enforcement P20: …and the register keeps the row, marked revoked', ($lms->certificateRow($learner, $course['id'])['status'] ?? '') === 'revoked');
ck('enforcement P20: …and the learner is told why', $e20Told($learner, 'Your certificate for Twenty Course has been withdrawn%') === 1);
ck('enforcement P20: progress is not reset without a reason', (LearnerActions::resetProgress($lms, $learner, $course, 'no', $staff)['code'] ?? '') === 'reason');
LearnerActions::resetProgress($lms, $learner, $course, 'Restarting with the new cohort in January.', $staff);
ck('enforcement P20: …and when it is, the learner is told', $e20Told($learner, 'Your progress in Twenty Course has been reset%') === 1);
ck('enforcement P20: nobody unenrols themselves through the desk', (LearnerActions::unenrol($lms, $staff, $course, 'Testing my own account here.', $staff)['code'] ?? '') === 'own_account');
LearnerActions::unenrol($lms, $learner, $course, 'Moved to the evening class at their request.', $staff);
ck('enforcement P20: an unenrolled learner is told', $e20Told($learner, 'You have been unenrolled from Twenty Course%') === 1);
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('enforcement P20: the Studio routes go through these rules', substr_count($api, 'LearnerActions::') >= 6 && str_contains($api, 'LearnerActions::revokeCertificateById') && str_contains($api, 'LearnerActions::reinstateCertificateById') && !str_contains($api, '$lms->revokeCertificate('));

/* ── The seed does not undo what happened since ──────────────────────── */
ck('enforcement P20: only a Super Admin re-runs the founding list',
   (bool) preg_match("/\\\$superadminOnly = \\[[^\\]]*'member_seed'/s", $api));
MemberSeed::run('test');
$seeded = (int) $e20->query("SELECT id FROM lms_users WHERE LOWER(email) = 'imabong@afrovanguard.org.ng'")->fetchColumn();
/* Another file may have left this card number on an account since removed: clear it, so the card is theirs. */
$e20->prepare("DELETE FROM gate_member_cards WHERE code = 'B-NGV-25-0005' AND member_id <> ?")->execute([$seeded]);
MemberSeed::run('test');
Levels::set($seeded, 'C', 'case#test');
$e20->prepare("UPDATE gate_member_cards SET status = 'void' WHERE member_id = ? AND code = 'B-NGV-25-0005'")->execute([$seeded]);
MemberSeed::run('test');
ck('enforcement P20: re-running the seed keeps a level changed since', Levels::of($seeded) === 'C');
ck('enforcement P20: …and does not bring a withdrawn card back',
   (string) $e20->query("SELECT status FROM gate_member_cards WHERE code = 'B-NGV-25-0005' AND member_id = $seeded")->fetchColumn() === 'void');

/* ── Membership and verification are told ────────────────────────────── */
$mem = $e20User('Member Twenty');
Membership::grant($mem, ['months' => 12, 'method' => 'cash', 'note' => 'Paid at the office', 'actor' => 'desk@p20.test']);
Membership::cancel($mem, 'Asked to leave by letter dated 1 December.', 'desk@p20.test');
ck('enforcement P20: a member whose membership is ended is told why', $e20Told($mem, 'Your Afrovanguard membership has ended%') === 1);
ck('enforcement P20: nobody verifies themselves', (MemberVerification::verify($staff, 'Known to the team', $e20Email($staff))['code'] ?? '') === 'own_account');
MemberVerification::verify($mem, 'Known to the team for five years', 'desk@p20.test');
MemberVerification::unverify($mem, 'The referee says they do not know them.', 'other@p20.test');
ck('enforcement P20: a member whose verification is withdrawn is told', $e20Told($mem, 'Your Afrovanguard membership verification was withdrawn%') === 1);
MemberVerification::decline($mem, 'No record of them at the branch named.', 'other@p20.test');
ck('enforcement P20: …and one declined is told too', $e20Told($mem, 'Your Afrovanguard membership was not confirmed%') === 1);
