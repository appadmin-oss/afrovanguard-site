<?php
/**
 * portal/birthday.php — birthday wishes, gifts and the gift wallet (lib/BirthdayGifts.php, ADR 0093).
 *
 *   POST ?action=wish      { to, body, occasion }            → { ok }
 *   POST ?action=gift      { to, naira, note, occasion }     → { ok, url }  (the checkout)
 *   (occasion: 0 or left out for a birthday; another shared day's id, ADR 0126)
 *   GET  ?action=return&ref=…                                → back to Today, with the outcome
 *   POST ?action=withdraw  { naira, bank, account_no, account_name } → { ok, balance_kobo }
 *   POST ?action=cancel    { id }                            → { ok, balance_kobo }
 *   POST ?action=share     { share }                         → { ok, share }   (let people near me celebrate)
 *
 * The member's own record only: the id comes from the session, never the body. Writes are
 * same-origin, CSRF-checked and rate-limited.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Cache-Control: no-store');
$u = LmsAuth::user();
$action = (string) ($_GET['action'] ?? '');

if ($action === 'return') {
    if (!$u) { header('Location: /portal/'); exit; }
    $ref = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($_GET['ref'] ?? $_GET['reference'] ?? ''));
    $r = $ref !== '' ? BirthdayGifts::confirm((int) $u['id'], $ref) : ['ok' => false];
    header('Location: /portal/?gift=' . (!empty($r['ok']) ? 'sent' : 'pending') . '#overview');
    exit;
}

header('Content-Type: application/json; charset=utf-8');
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
$uid = (int) $u['id'];
av_require_write($uid, 'birthday', 30, 600);
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];
$code = static fn(array $r): int => !empty($r['ok']) ? 200 : 422;

switch ($action) {
    case 'wish':
        $r = BirthdayGifts::wish($uid, (int) ($in['to'] ?? 0), (string) ($in['body'] ?? ''), null, (int) ($in['occasion'] ?? 0));
        json_out($r, $code($r));
    case 'gift':
        $r = BirthdayGifts::prepare($uid, (int) ($in['to'] ?? 0), $in['naira'] ?? '', (string) ($in['note'] ?? ''), null, (int) ($in['occasion'] ?? 0));
        if (!$r['ok']) json_out($r, 422);
        $base = rtrim((string) SITE_URL, '/');
        $co = Payments::startCheckout((string) $u['email'], (int) $r['amount_kobo'], (string) $r['reference'],
            $base . '/portal/birthday.php?action=return&ref=' . rawurlencode((string) $r['reference']),
            'birthday_gift', ($r['what'] === 'birthday' ? 'Birthday gift' : 'Gift') . ' for ' . $r['first'], (string) ($u['name'] ?? ''), ['bday_gift' => (int) $r['id']]);
        json_out($co['ok'] ? ['ok' => true, 'url' => $co['url']] : ['ok' => false, 'error' => (string) ($co['error'] ?? 'Could not start the payment.')], $co['ok'] ? 200 : 503);
    case 'withdraw':
        $r = BirthdayGifts::requestWithdrawal($uid, $in['naira'] ?? '', (string) ($in['bank'] ?? ''), (string) ($in['account_no'] ?? ''), (string) ($in['account_name'] ?? ''));
        json_out($r, $code($r));
    case 'cancel':
        $r = BirthdayGifts::cancelWithdrawal($uid, (int) ($in['id'] ?? 0));
        json_out($r, $code($r));
    case 'share':
        $on = !empty($in['share']);
        Prefs::set($uid, Milestones::PREF_BIRTHDAY, $on ? '1' : '');
        json_out(['ok' => true, 'share' => $on]);
    default:
        json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
}
