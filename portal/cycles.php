<?php
/**
 * portal/cycles.php — JSON API for "My cycles" (lib/Cycles.php, ADR 0063).
 *
 *   GET  ?action=load                                   → { ok, mine, open, past, activities }
 *   POST ?action=join      {id}                         → { ok }
 *   POST ?action=leave     {id}                         → { ok }   (declines an invitation too)
 *   POST ?action=ask       {id, circle_id, note}       → { ok }   (ask to join one of the cycle's COI circles; its Lead answers)
 *   POST ?action=activity  {id, kind, title, body, on_day}  → { ok }   (the cycle's coordinator only)
 *
 * Only the signed-in member's own membership, ever. Writes are same-origin + CSRF + rate-limited.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
if (!LmsAuth::isOrgMember($u)) json_out(['ok' => false, 'error' => 'This is for Afrovanguard members.'], 403);
$uid = (int) $u['id'];

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_GET['action'] ?? 'load');
$body = $method === 'POST' ? (json_decode(file_get_contents('php://input') ?: '', true) ?: []) : [];
if ($method === 'POST') av_require_write($uid, 'cycles', 40);
elseif ($action !== 'load') json_out(['ok' => false, 'error' => 'POST required.'], 405);
$id = (int) ($body['id'] ?? 0);

$r = match ($action) {
    'load'     => ['ok' => true, 'activities' => Cycles::ACTIVITIES] + Cycles::forMember($uid),
    'join'     => Cycles::join($uid, $id),
    'leave'    => Cycles::leave($uid, $id),
    'ask'      => Cycles::askCircle($uid, $id, (int) ($body['circle_id'] ?? 0), (string) ($body['note'] ?? '')),
    'activity' => Cycles::addActivity($id, (array) $body, $uid),
    default    => ['ok' => false, 'error' => 'Unknown request.'],
};
json_out($r, $r['ok'] ? 200 : match ((string) ($r['code'] ?? '')) { 'not_found' => 404, 'forbidden' => 403, 'full', 'coordinator', 'closed', 'circle' => 409, default => 422 });
