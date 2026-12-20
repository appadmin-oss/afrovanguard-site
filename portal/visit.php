<?php
/**
 * portal/visit.php — a portal section a member opened (lib/MemberVisits.php).
 *
 *   POST { section }   → { ok }
 *
 * Their own record only (the id comes from the session); same-origin, CSRF-checked and
 * rate-limited. Only a section name from the portal's own list is kept.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
$uid = (int) $u['id'];
av_require_write($uid, 'visit', 120, 600);
$in = json_decode((string) file_get_contents('php://input'), true);
$section = is_array($in) ? (string) ($in['section'] ?? '') : '';
if (!class_exists('PortalNav') || !isset(PortalNav::SECTIONS[$section])) json_out(['ok' => false, 'error' => 'Unknown section.'], 422);
json_out(['ok' => MemberVisits::touch($uid, $section, false)]);
