<?php
/**
 * portal/profile-update.php — "Your profile" saves here (lib/ProfileReview.php, ADR 0146).
 *
 *   POST (JSON { first_name, last_name, gender, phone, profession, location, about, ec_name,
 *               ec_relation, ec_phone }) → { ok, status: applied|held|unchanged, message }
 *                                        | { ok: false, error }
 *
 * Their own account only: the id and email come from the session. CSRF-checked, and at most
 * 20 saves an hour.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') json_out(['ok' => false, 'error' => 'POST required.'], 405);
av_csrf_require();
if (!av_rate_ok('profile_review_' . (int) $u['id'], 20, 3600)) json_out(['ok' => false, 'error' => 'You have saved several times in the last hour. Try again later.'], 429);
$in = json_decode((string) file_get_contents('php://input'), true);
$r = ProfileReview::submit((int) $u['id'], (string) ($u['email'] ?? ''), is_array($in) ? $in : []);
json_out($r, $r['ok'] ? 200 : 422);
