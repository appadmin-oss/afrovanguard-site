<?php
/**
 * portal/alignment.php — a member's Daily Alignment (lib/Alignment.php, ADR 0062).
 *
 *   GET                                       → { ok, alignment, settings }
 *   POST { op: 'ack', day, my_action }        → "I affirm. I act. I grow." for that day
 *   POST { op: 'reflect', week, body }        → the week's reflection (theirs alone)
 *   POST { op: 'settings', focus?, zodiac? }  → their focus, and their sign (kept under the hood; no screen shows it)
 *
 * The member's own record only; same-origin, CSRF-checked and rate-limited.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
$uid = (int) $u['id'];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    json_out(['ok' => true, 'alignment' => Alignment::forMember($uid, Engage::today()), 'settings' => Alignment::settings($uid)]);
}
av_require_write($uid, 'alignment', 40, 600);
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) json_out(['ok' => false, 'error' => 'Nothing to save.'], 422);
$r = match ((string) ($in['op'] ?? '')) {
    'ack'      => Alignment::acknowledge($uid, (string) ($in['day'] ?? ''), (string) ($in['my_action'] ?? '')),
    'reflect'  => Alignment::reflect($uid, (string) ($in['week'] ?? ''), (string) ($in['body'] ?? '')),
    'settings' => Alignment::saveSettings($uid, array_intersect_key($in, ['focus' => 1, 'zodiac' => 1])),
    default    => ['ok' => false, 'error' => 'Unknown request.'],
};
json_out($r, $r['ok'] ? 200 : 422);
