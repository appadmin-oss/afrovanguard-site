<?php
/**
 * tests/enforcement6.test.php — docs/enforcement.md, phase 6: what the docs
 * promised and the code did not do.
 *
 *   • The registration desk credited the membership fee on the word of
 *     whoever stood at it: no receipt, no second person (N8).
 *   • The certificate code fell back to a key printed in the source, so with
 *     no secret anybody could mint a valid certificate link (N11).
 *   (N10 and A15 — the two switches that let one person, or nobody, move
 *   money or a level — are pinned in offlinepayments.test and rules.test.)
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

require_once __DIR__ . '/_ngvdesk.php';

$e6 = Database::pdo();
$e6->exec("DELETE FROM lms_users WHERE email LIKE '%@p6.test'");
NgvDb::pdo()->exec("DELETE FROM ngv_applications WHERE email LIKE '%@p6.test'");
$feesWere = NgvLedger::settings();
NgvLedger::saveSettings(['enabled' => true, 'accrueFrom' => '2026-01-01'], 'test');

/* The receipt reader is a stub here, as in offlinepayments.test: it reads what it is told. */
$readerWas = OfflinePayments::$reader;
$memFee = (int) (NgvLedger::amounts()['membership']['amount'] ?? 0);
OfflinePayments::$reader = static fn(string $b, string $m): array => ['ok' => true, 'data' => [
    'is_payment_evidence' => true, 'amount' => $memFee, 'currency' => 'NGN', 'date' => gmdate('Y-m-d'),
    'reference' => 'DESK' . substr(md5($b), 0, 6), 'payee_name' => 'AFROVANGUARD FOUNDATION', 'payee_account' => '0123456789',
    'payer_name' => 'DESK PAYER', 'bank' => 'GTBank', 'status' => 'successful', 'tampering_signs' => [], 'confidence' => 'high']];

$e6Ready = static function (string $email): int {
    $years = (string) (((int) date('Y')) - 22) . '-03-01';
    $id = NgvMember::submitApplication(['name' => 'Desk ' . $email, 'email' => $email, 'dob' => $years, 'centre' => 'Test Hall',
        'g_name' => 'Mr Guarantor', 'g_relationship' => 'faith_leader', 'g_phone' => '08031111111', 'understood' => true]);
    NgvRegistration::invite($id, 0);
    NgvRegistration::tick($id, array_keys(NgvRegistration::checklistFor(NgvMember::application($id))), 0);
    NgvRegistration::guarantorSeen($id, ['g_name' => 'Mr Guarantor', 'g_relationship' => 'faith_leader', 'g_phone' => '08031111111'], 'NIN slip', 0);
    NgvRegistration::setMouVersion($id, 'NGV-MoU-test');
    return $id;
};

/* ── N8: the desk records the fee with its receipt; a second admin credits it ── */
$a1 = $e6Ready('paid.desk@p6.test');
/* Paystack first: taking the fee offline needs an exception on their account, opened before the desk. */
$e6->prepare("INSERT INTO lms_users (name, email, password_hash, role) VALUES ('Desk Paid', 'paid.desk@p6.test', 'x', 'member')")->execute();
OfflinePayments::grantException((int) $e6->lastInsertId(), 'ngv', 'Family pays the office in cash (test).', 'grantor@p6.test', 'superadmin');
$noReceipt = NgvRegistration::complete($a1, 0, ['how' => 'paid', 'amount' => $memFee, 'method' => 'cash', 'actor' => 'desk.officer@p6.test']);
ck('enforcement P6: "paid" at the desk without a receipt is refused, and nobody is registered',
   empty($noReceipt['ok']) && ($noReceipt['code'] ?? '') === 'evidence_required' && (string) NgvMember::application($a1)['status'] !== 'enrolled');

$done = NgvRegistration::complete($a1, 0, ['how' => 'paid', 'amount' => $memFee, 'method' => 'cash',
    'evidence' => "\xFF\xD8\xFF\xE0" . str_repeat('deskreceipt', 40), 'mime' => 'image/jpeg', 'actor' => 'desk.officer@p6.test']);
$mid = (int) ($done['member_id'] ?? 0);
$off = $e6->prepare('SELECT * FROM offline_payments WHERE user_id = ? ORDER BY id DESC LIMIT 1');
$off->execute([$mid]);
$op = $off->fetch(PDO::FETCH_ASSOC) ?: [];
ck('enforcement P6: with its receipt they are registered, and the fee is recorded for checking, not credited',
   !empty($done['ok']) && $mid > 0 && ($done['membership'] ?? '') === 'receipt_checked'
   && ($op['status'] ?? '') === 'checked' && ($op['submitted_by'] ?? '') === 'desk.officer@p6.test');
ck('enforcement P6: until a second admin confirms it, the fee still shows as owing',
   (int) (NgvLedger::balance($mid)['due']['membership'] ?? 0) > 0);
ck('enforcement P6: the desk officer cannot confirm their own desk payment',
   empty(OfflinePayments::confirm((int) $op['id'], 'Counted the cash myself', 'desk.officer@p6.test', 'admin')['ok']));
ck('enforcement P6: another admin confirms it, and only then is it credited',
   !empty(OfflinePayments::confirm((int) $op['id'], 'Cash in the safe, counted 4 Dec', 'treasurer@p6.test', 'admin')['ok'])
   && (int) (NgvLedger::balance($mid)['due']['membership'] ?? 0) === 0);

/* A waiver still needs a reason, as before. */
$a2 = $e6Ready('waived.desk@p6.test');
ck('enforcement P6: a waiver at the desk needs a reason', empty(NgvRegistration::complete($a2, 0, ['how' => 'waived'])['ok']));

/* ── N11: no certificate code from a key anybody can read ─────────────── */
$cm = $mid;
NgvMember::addCertification($cm, ['title' => 'Desk certificate', 'issued_on' => date('Y-m-d')]);
$cert = NgvMember::certifications($cm)[0] ?? [];
$forged = 'NGV-' . strtoupper(substr(hash_hmac('sha256', 'ngv-cert:' . (int) ($cert['id'] ?? 0), 'ngv-cert-fallback'), 0, 10));
ck('enforcement P6: a real certificate verifies', ($cert['code'] ?? '') !== '' && NgvMember::certForVerify((int) $cert['id'], (string) $cert['code']) !== null);
ck('enforcement P6: a code made with the old fallback key does not', NgvMember::certForVerify((int) ($cert['id'] ?? 0), $forged) === null);
ck('enforcement P6: an empty code never verifies', NgvMember::certForVerify((int) ($cert['id'] ?? 0), '') === null);

OfflinePayments::$reader = $readerWas;
NgvLedger::saveSettings($feesWere, 'test');
