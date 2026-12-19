<?php
/**
 * portal/privacy.php — a member's own data (audit L6, lib/PrivacyRequests.php).
 *
 *   GET                → their privacy requests
 *   GET ?download=1    → a copy of everything held about them, as a JSON file (logged)
 *   POST (JSON)        → { kind: 'correct' | 'erase', detail } opens a request, due in 30 days
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Cache-Control: no-store');
$u = LmsAuth::user();
if (!$u) { header('Content-Type: application/json; charset=utf-8'); json_out(['ok' => false, 'error' => 'Please sign in.'], 401); }
$uid = (int) $u['id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    if (!empty($_GET['download'])) {
        /* A link click carries no token, and a copy changes nothing; it is capped so it cannot be hammered. */
        if (!av_rate_ok('privacy_export_' . $uid, 5, 3600)) { header('Content-Type: application/json; charset=utf-8'); json_out(['ok' => false, 'error' => 'You have taken several copies in the last hour. Try again later.'], 429); }
        $r = PrivacyRequests::selfExport($uid);
        if (empty($r['ok'])) { header('Content-Type: application/json; charset=utf-8'); json_out($r, 404); }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="afrovanguard-my-data-' . gmdate('Y-m-d') . '.json"');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($r['export'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    json_out(['ok' => true, 'requests' => PrivacyRequests::forUser($uid), 'due_days' => PrivacyRequests::DUE_DAYS]);
}

header('Content-Type: application/json; charset=utf-8');
av_require_write($uid, 'privacy_request', 5, 3600);
$in = json_decode((string) file_get_contents('php://input'), true) ?: [];
$kind = (string) ($in['kind'] ?? '');
if (!in_array($kind, ['correct', 'erase'], true)) json_out(['ok' => false, 'error' => 'Choose a correction or erasure. A copy you can download straight away.'], 422);
$r = PrivacyRequests::open($uid, $kind, (string) ($in['detail'] ?? ''), 'self');
json_out($r, empty($r['ok']) ? 422 : 200);
