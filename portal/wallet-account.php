<?php
/**
 * portal/wallet-account.php — the member turns their wallet on or off (lib/MemberWallet.php, ADR 0125).
 *
 *   POST ?action=activate    { bank, account_no, account_name, agree, terms_version } → { ok, wallet }
 *   POST ?action=deactivate  {}                                                       → { ok, wallet }
 *
 * The member's own wallet only: the id comes from the session, never the body. Same-origin,
 * CSRF-checked and rate-limited, like every portal write.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
$uid = (int) $u['id'];
av_require_write($uid, 'wallet_account', 10, 600);
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];
$r = match ((string) ($_GET['action'] ?? '')) {
    'activate' => MemberWallet::activate($uid, $in),
    'deactivate' => MemberWallet::deactivate($uid),
    default => null,
};
if ($r === null) json_out(['ok' => false, 'error' => 'Unknown action.'], 404);
json_out($r, !empty($r['ok']) ? 200 : 422);
