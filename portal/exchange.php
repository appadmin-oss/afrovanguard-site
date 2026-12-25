<?php
/**
 * portal/exchange.php — the member's own needs and offers, and answers to others'
 * (lib/MemberExchange.php, ADR 0127).
 *
 *   POST ?action=post   { kind, category, skill, title, body } → { ok, id }
 *   POST ?action=close  { id }                                 → { ok }
 *   POST ?action=reply  { id, body }                           → { ok }
 *
 * The id of the member always comes from the session, never the body. Same-origin,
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
av_require_write($uid, 'exchange', 20, 600);
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];
$r = match ((string) ($_GET['action'] ?? '')) {
    'post' => MemberExchange::post($uid, $in),
    'close' => MemberExchange::close($uid, (int) ($in['id'] ?? 0)),
    'reply' => MemberExchange::reply($uid, (int) ($in['id'] ?? 0), (string) ($in['body'] ?? '')),
    default => null,
};
if ($r === null) json_out(['ok' => false, 'error' => 'Unknown action.'], 404);
json_out($r, !empty($r['ok']) ? 200 : 422);
