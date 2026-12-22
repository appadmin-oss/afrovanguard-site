<?php
/**
 * portal/circle-board.php — a circle's own board (lib/CircleBoard.php, ADR 0098).
 *
 *   GET  ?action=list                    → { ok, posts }        (a member of the circle, or its Lead)
 *   POST ?action=post   {kind, body}     → { ok, id }
 *   POST ?action=answer {id}             → { ok }               (anyone in the circle but the author)
 *   POST ?action=remove {id}             → { ok }               (the author or the circle's Lead)
 *
 * Who may do what is decided in lib/CircleBoard.php from the session's user,
 * never from the request. Writes are same-origin, CSRF-checked and rate-limited.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
$uid = (int) $u['id'];
$action = (string) ($_GET['action'] ?? 'list');
if ($action === 'list') { $r = CircleBoard::list($uid); json_out($r, $r['ok'] ? 200 : 403); }
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
av_require_write($uid, 'circleboard', 30, 600);
$b = json_decode((string) file_get_contents('php://input'), true);
$b = is_array($b) ? $b : [];
$r = match ($action) {
    'post'   => CircleBoard::post($uid, 0, (string) ($b['kind'] ?? ''), (string) ($b['body'] ?? '')),
    'answer' => CircleBoard::answer($uid, (int) ($b['id'] ?? 0)),
    'remove' => CircleBoard::remove($uid, (int) ($b['id'] ?? 0)),
    default  => ['ok' => false, 'error' => 'Unknown action.'],
};
json_out($r, $r['ok'] ? 200 : 422);
