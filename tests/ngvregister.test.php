<?php
/**
 * tests/ngvregister.test.php — applying, being enrolled, and NGG promotions.
 *
 *   • A repeat application for an address overwrote the first — name, phone,
 *     message — with no proof of owning the address.
 *   • Enrolment matched the account by exact email, so a capitalised address
 *     typed on a phone found "no account" though one existed.
 *   • Enrolling from an application issued no NGV card, dropped the plan, and
 *     blanked an existing track.
 *   • Two NGG members sharing a parent's email became one account and one
 *     vanguard; a staff account under an address was enrolled too.
 *
 * Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);
require_once __DIR__ . '/_ngvdesk.php';

$rgPdo = Database::pdo();
$rgNgv = NgvDb::pdo();
foreach (['ngv_applications', 'ngv_participants'] as $t) { try { $rgNgv->exec('DELETE FROM ' . $t); } catch (Throwable $e) {} }
$rgPdo->exec("DELETE FROM lms_users WHERE email LIKE '%@reg.test'");

/* ── A repeat cannot rewrite somebody else's application ────────────────── */
$a1 = NgvMember::submitApplication(['name' => 'Bisi Real', 'email' => 'Bisi@Reg.test', 'phone' => '08011111111', 'message' => 'I want to learn.']);
$a2 = NgvMember::submitApplication(['name' => 'Somebody Else', 'email' => 'bisi@reg.test', 'phone' => '09099999999', 'message' => 'withdraw me please']);
$app = NgvMember::application($a1);
ck('ngv register: a repeat from the same address is the same application', $a1 > 0 && $a1 === $a2);
ck('ngv register: …and does not replace what the first said', $app['name'] === 'Bisi Real' && $app['phone'] === '08011111111');
ck('ngv register: …what it would change is recorded for the reviewer, marked unverified',
   str_contains($app['message'], 'unverified') && str_contains($app['message'], 'Somebody Else') && str_contains($app['message'], 'I want to learn.'));
ck('ngv register: the address is stored lowercased, as accounts are', $app['email'] === 'bisi@reg.test');

/* ── Enrolment finds the account whatever the case, and completes it ───── */
$rgPdo->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')->execute(['Ada Obi', 'ada.obi@reg.test', 'x', 'learner', 'active']);
$ada = (int) $rgPdo->lastInsertId();
$rgNgv->prepare("INSERT INTO ngv_applications (name, email, track, plan, status) VALUES (?, ?, ?, ?, 'new')")->execute(['Ada Obi', 'Ada.Obi@Reg.test', '', '']);
$appId = (int) $rgNgv->lastInsertId();
ck('ngv register: an application typed with capitals still finds the account', NgvMember::autolinkApplication($appId));
NgvMember::ensureParticipant($ada, ['name' => 'Ada Obi', 'email' => 'ada.obi@reg.test']);
$rgNgv->exec("UPDATE ngv_participants SET track = 'TECHOME' WHERE member_id = $ada");
$en = NgvMember::enrollApplication($appId, 0);
ck('ngv register: enrolling from it succeeds', !empty($en['ok']) && (int) $en['member_id'] === $ada);
ck('ngv register: …an empty track on the application does not blank the participant\'s', (string) NgvMember::participant($ada)['track'] === 'TECHOME');
ck('ngv register: …and they get an NGV ID card, as NGG promotions always did', (bool) preg_match(GateAttendance::CARD_PATTERN, (string) GateAttendance::cardFor($ada)));

/* ── NGG promotions: one email is not one person ────────────────────────── */
NgvIntake::ensure();
$rgPdo->exec("DELETE FROM ngv_intake WHERE email LIKE '%@reg.test'");
$rgNgv->exec("DELETE FROM ngv_applications WHERE email IN ('parent@reg.test', 'demote@reg.test', 'notyet@reg.test')");
$s1 = NgvIntake::take(['nggMemberId' => 'NGG-REG-1', 'name' => 'Tola Ade', 'email' => 'parent@reg.test']);
$s2 = NgvIntake::take(['nggMemberId' => 'NGG-REG-2', 'name' => 'Femi Ade', 'email' => 'parent@reg.test']);
ck('ngv register: the first sibling is promoted — invited to register', !empty($s1['ok']) && ($s1['status'] ?? '') === 'invited');
ck('ngv register: the second, on the same parent\'s email, is held for a person rather than merged into the first',
   ($s2['status'] ?? '') === 'needs_review' && in_array('NGG-REG-2', array_column(NgvIntake::waiting(), 'ngg_member_id'), true));
ck('ngv register: …and the first one\'s application keeps their own name', (string) NgvMember::application((int) $s1['application_id'])['name'] === 'Tola Ade');
$s1d = ngv_test_register((int) $s1['application_id']);
$s2b = NgvIntake::take(['nggMemberId' => 'NGG-REG-2', 'name' => 'Femi Ade', 'email' => 'parent@reg.test']);
ck('ngv register: …and once the first is registered, the second is still held, not given the first\'s account',
   !empty($s1d['ok']) && ($s2b['status'] ?? '') === 'needs_review' && (string) NgvMember::participant((int) $s1d['member_id'])['name'] === 'Tola Ade');
$rgPdo->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')->execute(['Coord', 'coord@reg.test', 'x', 'admin', 'active']);
$st = NgvIntake::take(['nggMemberId' => 'NGG-REG-3', 'name' => 'Child Of Coord', 'email' => 'coord@reg.test']);
ck('ngv register: a promotion onto a staff account is held, not enrolled', ($st['status'] ?? '') === 'needs_review');

/* ── The form ───────────────────────────────────────────────────────────── */
$form = (string) file_get_contents(dirname(__DIR__) . '/academy/ngv/register.php');
/* The guardian's agreement used to be a box the applicant ticked. It is the
   guardian's own now (tests/ngvguardian.test.php holds the behaviour); the form
   must take their email and must not read a self-ticked box as consent. */
ck('ngv register: an applicant under 18 names their parent or guardian as guarantor, with their email — who is then told',
   str_contains($form, 'NgvRegistration::cleanGuarantor($old, $minor') && str_contains($form, 'NgvMember::askGuardian(')
   && !str_contains($form, "\$_POST['guardian_consent']")
   && !NgvRegistration::cleanGuarantor(['g_name' => 'X', 'g_relationship' => 'employer', 'g_phone' => '1'], true, 'a@b.test')['ok']);
ck('ngv register: everybody agrees to the privacy notice before anything is stored', strpos($form, "elseif (!\$agreed)") < strpos($form, 'NgvMember::submitApplication('));
$js = (string) file_get_contents(dirname(__DIR__) . '/academy/ngv/reading.js');
ck('ngv register: book claims post to the dashboard, which handles them, from wherever the page is shown',
   str_contains($js, "fetch('/academy/ngv/dashboard.php'") && !str_contains($js, 'fetch(location.pathname'));

/* ── Demoted on NGG ⇒ not a vanguard here; promoted again ⇒ back ────────── */
$rgPdo->exec("DELETE FROM ngv_intake WHERE ngg_member_id = 'NGG-REG-9'");
$rgPdo->exec("DELETE FROM lms_users WHERE email = 'demote@reg.test'");
$p9 = NgvIntake::take(['nggMemberId' => 'NGG-REG-9', 'name' => 'Demo Ted', 'email' => 'demote@reg.test']);
$m9 = (int) (ngv_test_register((int) ($p9['application_id'] ?? 0))['member_id'] ?? 0);
ck('ngv register: promoted from NGG, a vanguard with a card', NgvMember::isVanguard($m9) && GateAttendance::cardFor($m9) !== null);
$rv = NgvIntake::revoke(['nggMemberId' => 'NGG-REG-9']);
$rvCase = Sanctions::get((int) ($rv['case_id'] ?? 0));
ck('ngv register: demoted on NGG, a withdrawal is raised as a case — nothing changes yet', ($rv['status'] ?? '') === 'revoked'
   && $rvCase && $rvCase['kind'] === 'withdrawal' && $rvCase['status'] === 'proposed'
   && NgvMember::isVanguard($m9) && GateAttendance::cardFor($m9) !== null);
Conduct::ensure();
Database::pdo()->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?,?,?,?,?)')->execute(['Reg Committee', 'cm' . bin2hex(random_bytes(3)) . '@reg.test', 'x', 'member', 'active']);
$rgCm = (int) Database::pdo()->lastInsertId();
Database::pdo()->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$rgCm, 'test', gmdate('Y-m-d H:i:s')]);
Sanctions::$nowForTests = time() + (Sanctions::noticeDays() + 1) * 86400;
$rgDec = Sanctions::decide((int) $rvCase['id'], ['id' => $rgCm, 'email' => 'cm@reg.test'], 'confirm', 'NGG confirmed the demotion in writing.');
Sanctions::$nowForTests = null;
ck('ngv register: confirmed, withdrawn here — no longer a vanguard or a member', !empty($rgDec['ok'])
   && !NgvMember::isVanguard($m9) && (string) NgvMember::participant($m9)['status'] === 'withdrawn');
ck('ngv register: …and their NGV card stops opening the gate', GateAttendance::cardFor($m9) === null);
$rgPdo->exec("DELETE FROM ngv_intake WHERE ngg_member_id = 'NGG-REG-8'");
$p8 = NgvIntake::take(['nggMemberId' => 'NGG-REG-8', 'name' => 'Not Yet', 'email' => 'notyet@reg.test']);
$r8 = NgvIntake::revoke(['nggMemberId' => 'NGG-REG-8']);
ck('ngv register: demoted while only invited — the invitation is withdrawn, so the desk cannot register them',
   ($r8['status'] ?? '') === 'revoked' && (string) NgvMember::application((int) $p8['application_id'])['status'] === 'withdrawn'
   && !NgvRegistration::complete((int) $p8['application_id'], 0, ['how' => 'waived', 'reason' => 'x'])['ok']);
ck('ngv register: a demotion for somebody never linked is acknowledged, changing nothing', NgvIntake::revoke(['nggMemberId' => 'NGG-NOBODY'])['status'] === 'unknown');
$back = NgvIntake::take(['nggMemberId' => 'NGG-REG-9', 'name' => 'Demo Ted', 'email' => 'demote@reg.test']);
ck('ngv register: promoted again, the same account is back on the programme with a card',
   ($back['status'] ?? '') === 'restored' && (int) $back['member_id'] === $m9 && NgvMember::isVanguard($m9) && GateAttendance::cardFor($m9) !== null);
$hook = (string) file_get_contents(dirname(__DIR__) . '/integrations/ngg.php');
ck('ngv register: the NGG webhook acts on a demotion', str_contains($hook, "if (\$event === 'private.ngv.revoked')"));
