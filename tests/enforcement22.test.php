<?php
/**
 * tests/enforcement22.test.php — Paystack first; offline as the exception.
 *
 *   • Anybody could pay offline: a member uploaded a receipt, or the office
 *     typed one in for them, and every route took it. Payments now go
 *     through Paystack, where the gateway says the money arrived.
 *   • Offline stays for a member who cannot pay online, but only once a
 *     Super Admin opens it for them, for one purpose, with a reason they
 *     read, for 30 days, never on their own account. It closes when a
 *     payment under it is credited.
 *   • The second person: whoever opened the exception cannot also confirm
 *     the money arrived, or approve the receipt against the check.
 *   • The registration desk leaves the fee owing, to be paid through
 *     Paystack; taking it offline needs the exception too.
 *
 * Behaviour, plus route checks. Run via tests/run.php (provides ck()).
 */
declare(strict_types=1);

$e22 = Database::pdo();
$e22Prev = getenv('AV_PRIVATE_DIR');
$e22Dir = sys_get_temp_dir() . '/av-test-private-e22-' . getmypid();
@mkdir($e22Dir, 0700, true);
putenv('AV_PRIVATE_DIR=' . $e22Dir);
OfflinePayments::ensure(); Membership::ensure(); Notifications::ensure();
$e22User = static function (string $name) use ($e22): int {
    $e22->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
       ->execute([$name, 'u' . bin2hex(random_bytes(4)) . '@p22.test', 'x', 'member', 'active']);
    return (int) $e22->lastInsertId();
};
$e22Email = static function (int $id) use ($e22): string {
    $st = $e22->prepare('SELECT email FROM lms_users WHERE id = ?'); $st->execute([$id]); return (string) $st->fetchColumn();
};
$e22Told = static function (int $id, string $like) use ($e22): int {
    $st = $e22->prepare('SELECT COUNT(*) FROM user_notifications WHERE user_id = ? AND title LIKE ?');
    $st->execute([$id, $like]);
    return (int) $st->fetchColumn();
};
$readerWas = OfflinePayments::$reader;
$says = [];
OfflinePayments::$reader = function () use (&$says): array { return ['ok' => true, 'data' => $says]; };
$slip = fn(int $amount, string $ref) => ['is_payment_evidence' => true, 'amount' => $amount, 'currency' => 'NGN', 'date' => gmdate('Y-m-d'),
    'reference' => $ref, 'payee_name' => 'AFROVANGUARD FOUNDATION', 'payee_account' => '0123456789', 'payer_name' => 'A PAYER',
    'bank' => 'GTBank', 'status' => 'successful', 'tampering_signs' => [], 'confidence' => 'high'];
$img = fn(string $seed) => "\xFF\xD8\xFF\xE0" . str_repeat($seed . bin2hex(random_bytes(3)), 40);
$year = OfflinePayments::duesPrice(12);
$dues = fn(int $months = 12) => ['purpose' => 'dues', 'months' => $months, 'amount_ngn' => OfflinePayments::duesPrice($months), 'method' => 'transfer', 'paid_on' => gmdate('Y-m-d')];
$boss = 'boss@p22.test'; $treasurer = 'treasurer@p22.test';

/* ── Paystack first ──────────────────────────────────────────────────── */
$m = $e22User('Payer TwentyTwo');
ck('enforcement P22: a member cannot pay offline without an exception',
   (OfflinePayments::submit($m, $dues(), $img('a'), 'image/jpeg', $e22Email($m))['code'] ?? '') === 'paystack_first');
ck('enforcement P22: …nor can the office record it for them',
   (OfflinePayments::submit($m, $dues(), $img('b'), 'image/jpeg', 'desk@p22.test', 'staff')['code'] ?? '') === 'paystack_first');
ck('enforcement P22: refused before anything is stored',
   (int) $e22->query('SELECT COUNT(*) FROM offline_payments WHERE user_id = ' . $m)->fetchColumn() === 0);

/* ── Who opens it, and how ───────────────────────────────────────────── */
ck('enforcement P22: an admin who is not a Super Admin cannot open it',
   (OfflinePayments::grantException($m, 'dues', 'No card; pays at the branch.', $boss, 'admin')['code'] ?? '') === 'superadmin_only');
ck('enforcement P22: not without a reason the member reads',
   (OfflinePayments::grantException($m, 'dues', 'cash', $boss, 'superadmin')['code'] ?? '') === 'reason_required');
$sa = $e22User('Super TwentyTwo');
ck('enforcement P22: a Super Admin cannot open it on their own account',
   (OfflinePayments::grantException($sa, 'dues', 'I would rather pay in cash.', $e22Email($sa), 'superadmin')['code'] ?? '') === 'own_account');
$g = OfflinePayments::grantException($m, 'dues', 'No bank card; the family pays at the branch.', $boss, 'superadmin');
ck('enforcement P22: a Super Admin opens it, for 30 days',
   !empty($g['ok']) && ($g['exception']['status'] ?? '') === 'open'
   && abs(strtotime((string) $g['exception']['expires_at']) - (time() + OfflinePayments::EXCEPTION_DAYS * 86400)) < 120);
ck('enforcement P22: …and the member is told, with the reason', $e22Told($m, 'You may pay offline%') === 1);
ck('enforcement P22: opening it twice gives the same exception',
   !empty(OfflinePayments::grantException($m, 'dues', 'No bank card; asked again.', $boss, 'superadmin')['unchanged']));
ck('enforcement P22: an exception for dues does not open the NGV account',
   OfflinePayments::openException($m, 'ngv') === null);

/* ── Paid under it; a second person confirms; then it closes ─────────── */
$says = $slip($year, 'E22-ONE');
$r = OfflinePayments::submit($m, $dues(), $img('c'), 'image/jpeg', $e22Email($m));
ck('enforcement P22: with the exception open, the receipt is taken and checked', ($r['status'] ?? '') === 'checked');
$pid = (int) $r['payment']['id'];
ck('enforcement P22: whoever opened the exception cannot confirm the money',
   (OfflinePayments::confirm($pid, 'Seen in the statement', $boss, 'superadmin')['code'] ?? '') === 'granted');
$cf = OfflinePayments::confirm($pid, 'GTB statement, today', $treasurer, 'admin');
ck('enforcement P22: another admin can, and it is credited', !empty($cf['ok']) && ($cf['status'] ?? '') === 'verified');
$ex = OfflinePayments::exception((int) $g['exception']['id']);
ck('enforcement P22: the exception closes on the payment it was used for', ($ex['status'] ?? '') === 'used' && (int) $ex['payment_id'] === $pid);
ck('enforcement P22: the next payment is through Paystack again',
   (OfflinePayments::submit($m, $dues(1), $img('d'), 'image/jpeg', $e22Email($m))['code'] ?? '') === 'paystack_first');

/* ── A rejected receipt can be sent again while it is open ───────────── */
$n = $e22User('Resend TwentyTwo');
OfflinePayments::grantException($n, 'dues', 'Lives far from any bank branch.', $boss, 'superadmin');
$says = ['is_payment_evidence' => false, 'confidence' => 'low'] + $slip($year, '');
$h = OfflinePayments::submit($n, $dues(), $img('e'), 'image/jpeg', $e22Email($n));
OfflinePayments::reject((int) $h['payment']['id'], 'That is a photo of a shop receipt.', $treasurer);
$says = $slip($year, 'E22-TWO');
ck('enforcement P22: a rejected receipt leaves the exception open, to send a better one',
   (OfflinePayments::submit($n, $dues(), $img('f'), 'image/jpeg', $e22Email($n))['status'] ?? '') === 'checked');
$says = ['confidence' => 'low'] + $slip($year, 'E22-THREE');
$hh = OfflinePayments::submit($n, $dues(1) + ['amount_ngn' => $year], $img('g'), 'image/jpeg', $e22Email($n));
ck('enforcement P22: whoever opened it cannot approve a held receipt against the check either',
   ($hh['status'] ?? '') === 'held' && (OfflinePayments::override((int) $hh['payment']['id'], 'I know this family well enough.', $boss, 'superadmin')['code'] ?? '') === 'granted');

/* ── Expired or closed, it does not count ────────────────────────────── */
$x = $e22User('Expired TwentyTwo');
$gx = OfflinePayments::grantException($x, 'dues', 'Pays by cash at the office.', $boss, 'superadmin');
$e22->prepare('UPDATE offline_exceptions SET expires_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 60), (int) $gx['exception']['id']]);
ck('enforcement P22: an expired exception does not open offline payment',
   (OfflinePayments::submit($x, $dues(), $img('h'), 'image/jpeg', $e22Email($x))['code'] ?? '') === 'paystack_first');
$y = $e22User('Revoked TwentyTwo');
$gy = OfflinePayments::grantException($y, 'dues', 'Pays by cash at the office.', $boss, 'superadmin');
ck('enforcement P22: only a Super Admin closes it',
   (OfflinePayments::revokeException((int) $gy['exception']['id'], 'Has a card now, pays online.', $treasurer, 'admin')['code'] ?? '') === 'superadmin_only');
ck('enforcement P22: …with a reason', (OfflinePayments::revokeException((int) $gy['exception']['id'], 'no', 'boss2@p22.test', 'superadmin')['code'] ?? '') === 'reason_required');
OfflinePayments::revokeException((int) $gy['exception']['id'], 'Has a card now, pays online.', 'boss2@p22.test', 'superadmin');
ck('enforcement P22: closed, offline payment is refused again',
   (OfflinePayments::submit($y, $dues(), $img('i'), 'image/jpeg', $e22Email($y))['code'] ?? '') === 'paystack_first');

/* ── The registration desk ───────────────────────────────────────────── */
$feesWere = NgvLedger::settings();
NgvLedger::saveSettings(['enabled' => true, 'accrueFrom' => '2026-01-01'], 'test');
$memFee = (int) (NgvLedger::amounts()['membership']['amount'] ?? 0);
NgvDb::pdo()->exec("DELETE FROM ngv_applications WHERE email LIKE '%@d22.test'");
$e22->exec("DELETE FROM lms_users WHERE email LIKE '%@d22.test'");
$ready = static function (string $email): int {
    $id = NgvMember::submitApplication(['name' => 'Desk ' . $email, 'email' => $email, 'dob' => (((int) date('Y')) - 22) . '-03-01', 'centre' => 'Test Hall',
        'g_name' => 'Mr Guarantor', 'g_relationship' => 'faith_leader', 'g_phone' => '08031111111', 'understood' => true]);
    NgvRegistration::invite($id, 0);
    NgvRegistration::tick($id, array_keys(NgvRegistration::checklistFor(NgvMember::application($id))), 0);
    NgvRegistration::guarantorSeen($id, ['g_name' => 'Mr Guarantor', 'g_relationship' => 'faith_leader', 'g_phone' => '08031111111'], 'NIN slip', 0);
    NgvRegistration::setMouVersion($id, 'NGV-MoU-test');
    return $id;
};
$d1 = $ready('cash.desk@d22.test');
$says = $slip($memFee, 'E22-DESK');
$cash = NgvRegistration::complete($d1, 0, ['how' => 'paid', 'amount' => $memFee, 'method' => 'cash', 'evidence' => $img('desk'), 'mime' => 'image/jpeg', 'actor' => 'desk@p22.test']);
ck('enforcement P22: the desk cannot take the fee offline without an exception, and nobody is registered',
   ($cash['code'] ?? '') === 'paystack_first' && (string) NgvMember::application($d1)['status'] !== 'enrolled');
$on = NgvRegistration::complete($d1, 0, ['how' => 'online', 'actor' => 'desk@p22.test']);
$dm = (int) ($on['member_id'] ?? 0);
ck('enforcement P22: “pay through Paystack” registers them, with the fee owing and nothing recorded offline',
   !empty($on['ok']) && $dm > 0 && (int) (NgvLedger::balance($dm)['due']['membership'] ?? 0) > 0
   && (int) $e22->query('SELECT COUNT(*) FROM offline_payments WHERE user_id = ' . $dm)->fetchColumn() === 0);
NgvLedger::saveSettings($feesWere, 'test');

/* ── Routes ──────────────────────────────────────────────────────────── */
$api = (string) file_get_contents(AV_ROOT . '/admin/api.php');
ck('enforcement P22: opening and closing an exception are Super Admin actions in the Studio',
   (bool) preg_match("/\\\$superadminOnly = \\[[^\\]]*'offline_exception_grant', 'offline_exception_revoke'/s", $api));
ck('enforcement P22: offline payments need Money access',
   (bool) preg_match("/\\\$moneyOnly = \\[[^\\]]*'offline_submit', 'offline_decide'/s", $api));
$views = (string) file_get_contents(AV_ROOT . '/portal/views/membership.php') . (string) file_get_contents(AV_ROOT . '/academy/ngv/_dashboard-body.php');
ck('enforcement P22: the portal shows the offline form only under an open exception',
   substr_count($views, 'OfflinePayments::openException(') === 2 && !str_contains($views, 'pay by transfer, cash or POS and send the receipt below'));

OfflinePayments::$reader = $readerWas;
putenv($e22Prev === false ? 'AV_PRIVATE_DIR' : 'AV_PRIVATE_DIR=' . $e22Prev);
