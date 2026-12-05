<?php
/**
 * tests/enforcement12.test.php — audit fixes, batch 5.
 *
 *   • A typed age (no date of birth) never grew up: a 17-year-old's parent
 *     kept getting copies for ever. Now a year is added for each year since
 *     the application.
 *   • Rejecting an old account suspension made the account active again even
 *     when a newer suspension still stood.
 *   • The registration desk enrolled somebody, then found the receipt could
 *     not be taken, and still said "Registered". Now the receipt is checked
 *     first, and a fee that could not be recorded is said so.
 *
 * Behaviour only. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e12 = Database::pdo();
Sanctions::ensure(); Conduct::ensure();
$e12User = static function (string $name, string $role = 'member') use ($e12): int {
    $e12->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p12.test', 'x', $role, 'active']);
    return (int) $e12->lastInsertId();
};

/* ── A typed age grows up ────────────────────────────────────────────── */
$e12Apply = static function (int $id, string $age, string $createdAt): void {
    NgvDb::pdo()->prepare("INSERT INTO ngv_applications (name, email, dob, age, member_id, status, created_at, guardian_email, guardian_confirmed_at) VALUES (?,?,?,?,?,?,?,?,?)")
        ->execute(['Applicant ' . $id, 'app' . $id . '@p12.test', '', $age, $id, 'enrolled', $createdAt, 'mum' . $id . '@p12.test', '2026-01-02 10:00:00']);
};
$grew = $e12User('Grew Up'); $e12Apply($grew, '17', gmdate('Y-m-d H:i:s', strtotime('-2 years')));
$young = $e12User('Still Young'); $e12Apply($young, '15', gmdate('Y-m-d H:i:s', strtotime('-1 year')));
ck('enforcement P12: a typed age of 17, two years ago, is an adult now: their parent is not copied', Guardians::emailsFor($grew) === []);
ck('enforcement P12: a typed age of 15, a year ago, is still a child: their parent is', Guardians::emailsFor($young) === ['mum' . $young . '@p12.test']);

/* ── Undoing an old suspension does not lift a newer one ─────────────── */
$admin = $e12User('Admin Twelve');
$cm = $e12User('Committee Twelve');
$e12->prepare(Database::insertIgnore('compliance_members', ['user_id', 'added_by', 'created_at']))->execute([$cm, 'test', gmdate('Y-m-d H:i:s')]);
$by = ['id' => $cm, 'email' => 'c@p12.test'];
$sus = $e12User('Barred Twice');
$e12->prepare("UPDATE lms_users SET status = 'suspended' WHERE id = ?")->execute([$sus]);
Sanctions::$nowForTests = time() - 3600;
$old = Sanctions::interimSuspension($sus, 'Suspended at the desk for shouting at a facilitator in front of the group.', $admin);
Sanctions::$nowForTests = time();
$new = Sanctions::interimSuspension($sus, 'Suspended again a week later for taking money from the tuck shop till.', $admin);
Sanctions::$nowForTests = null;
$status = static fn(): string => (string) $e12->query('SELECT status FROM lms_users WHERE id = ' . $sus)->fetchColumn();
ck('enforcement P12: rejecting the old suspension leaves the account suspended while the newer one stands',
   !empty(Sanctions::decide((int) $old['id'], $by, 'reject', 'Not enough was seen to confirm it.')['ok']) && $status() === 'suspended');
ck('enforcement P12: rejecting the newer one too makes it active again',
   !empty(Sanctions::decide((int) $new['id'], $by, 'reject', 'Not enough was seen to confirm it either.')['ok']) && $status() === 'active');

/* ── The desk checks the receipt before it enrols anybody ────────────── */
$feesWere = NgvLedger::settings();
NgvLedger::saveSettings(['enabled' => true, 'accrueFrom' => '2026-01-01'], 'test');
$readerWas = OfflinePayments::$reader;
$memFee = (int) (NgvLedger::amounts()['membership']['amount'] ?? 0);
OfflinePayments::$reader = static fn(string $b, string $m): array => ['ok' => true, 'data' => [
    'is_payment_evidence' => true, 'amount' => $memFee, 'currency' => 'NGN', 'date' => gmdate('Y-m-d'),
    'reference' => 'DESK' . substr(md5($b), 0, 6), 'payee_name' => 'AFROVANGUARD FOUNDATION', 'payee_account' => '0123456789',
    'payer_name' => 'DESK PAYER', 'bank' => 'GTBank', 'status' => 'successful', 'tampering_signs' => [], 'confidence' => 'high']];
$e12Ready = static function (string $email): int {
    $id = NgvMember::submitApplication(['name' => 'Desk ' . $email, 'email' => $email, 'dob' => (((int) date('Y')) - 22) . '-03-01', 'centre' => 'Test Hall',
        'g_name' => 'Mr Guarantor', 'g_relationship' => 'faith_leader', 'g_phone' => '08031111111', 'understood' => true]);
    NgvRegistration::invite($id, 0);
    NgvRegistration::tick($id, array_keys(NgvRegistration::checklistFor(NgvMember::application($id))), 0);
    NgvRegistration::guarantorSeen($id, ['g_name' => 'Mr Guarantor', 'g_relationship' => 'faith_leader', 'g_phone' => '08031111111'], 'NIN slip', 0);
    NgvRegistration::setMouVersion($id, 'NGV-MoU-test');
    return $id;
};
NgvDb::pdo()->exec("DELETE FROM ngv_applications WHERE email LIKE '%@p12.test'");
$e12->exec("DELETE FROM lms_users WHERE email LIKE 'desk.%@p12.test'");
$receipt = "\xFF\xD8\xFF\xE0" . str_repeat('p12receipt' . bin2hex(random_bytes(4)), 30);
/* Paystack first: offline at the desk needs an exception on their account. */
$e12Open = static function (string $email) use ($e12): void {
    $e12->prepare("INSERT INTO lms_users (name, email, password_hash, role) VALUES ('Desk', ?, 'x', 'member')")->execute([$email]);
    OfflinePayments::grantException((int) $e12->lastInsertId(), 'ngv', 'Family pays the office in cash (test).', 'grantor@p12.test', 'superadmin');
};
$a1 = $e12Ready('desk.one@p12.test'); $e12Open('desk.one@p12.test');
$txt = NgvRegistration::complete($a1, 0, ['how' => 'paid', 'amount' => $memFee, 'method' => 'cash', 'evidence' => 'just some words', 'mime' => 'text/plain', 'actor' => 'desk@p12.test']);
ck('enforcement P12: a receipt that is not a photo or PDF is refused, and nobody is registered',
   empty($txt['ok']) && (string) NgvMember::application($a1)['status'] !== 'enrolled');
$ok = NgvRegistration::complete($a1, 0, ['how' => 'paid', 'amount' => $memFee, 'method' => 'cash', 'evidence' => $receipt, 'mime' => 'image/jpeg', 'actor' => 'desk@p12.test']);
$a2 = $e12Ready('desk.two@p12.test'); $e12Open('desk.two@p12.test');
$dup = NgvRegistration::complete($a2, 0, ['how' => 'paid', 'amount' => $memFee, 'method' => 'cash', 'evidence' => $receipt, 'mime' => 'image/jpeg', 'actor' => 'desk@p12.test']);
ck('enforcement P12: a receipt already used for somebody else is refused before the second person is registered',
   !empty($ok['ok']) && empty($dup['ok']) && ($dup['code'] ?? '') === 'duplicate_evidence' && (string) NgvMember::application($a2)['status'] !== 'enrolled');
$bad = NgvRegistration::complete($a2, 0, ['how' => 'paid', 'amount' => $memFee, 'method' => 'barter', 'reference' => 'BRT-12345', 'evidence' => $receipt . 'x', 'mime' => 'image/jpeg', 'actor' => 'desk@p12.test']);
ck('enforcement P12: …and so is a way of paying that is not one we take', empty($bad['ok']) && (string) NgvMember::application($a2)['status'] !== 'enrolled');

OfflinePayments::$reader = $readerWas;
NgvLedger::saveSettings($feesWere, 'test');
