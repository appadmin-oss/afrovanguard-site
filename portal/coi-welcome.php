<?php
/**
 * portal/coi-welcome.php — the member commits to their circle's principle (lib/CoiCharter.php, ADR 0098).
 *
 *   POST ?action=accept → { ok, accepted_at }
 *
 * The member's own record only (the id comes from the session); same-origin,
 * CSRF-checked and rate-limited.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
$uid = (int) $u['id'];
av_require_write($uid, 'coiwelcome', 10, 600);
if ((string) ($_GET['action'] ?? '') !== 'accept') json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
$r = CoiCharter::accept($uid);
json_out($r, $r['ok'] ? 200 : 422);
