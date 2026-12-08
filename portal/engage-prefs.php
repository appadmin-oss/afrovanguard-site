<?php
/**
 * portal/engage-prefs.php — a member's messages from Afrovanguard (lib/Engage.php).
 *
 *   GET            → { ok, prefs, channels: {sms, whatsapp} (can the site send them), has_phone }
 *   POST (JSON)    → any of { channels[], affirm, affirm_at, digest, onboarding, paused_until }
 *   POST { declare: 'Y-m-d' } → records "I declare it" on that day's affirmation (EngageLevels)
 *
 * The member's own settings only; same-origin, CSRF and rate-limited like the other prefs.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$u = LmsAuth::user();
if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401);
$uid = (int) $u['id'];
$state = static fn(array $p): array => ['ok' => true, 'prefs' => $p, 'has_phone' => $p['phone'] !== '',
    'channels' => ['sms' => EngageChannels::available('sms'), 'whatsapp' => EngageChannels::available('whatsapp')]];
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') json_out($state(Engage::prefs($uid)));
av_require_write($uid, 'engage_prefs', 30, 600);
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) json_out(['ok' => false, 'error' => 'Nothing to save.'], 422);
/* A channel the site cannot send on yet is not offered, so it cannot be chosen either. */
if (isset($in['channels']) && is_array($in['channels'])) {
    $in['channels'] = array_values(array_filter($in['channels'], static fn($c) => $c === 'email' || EngageChannels::available((string) $c)));
}
/* "I declare it" on Today's affirmation: an engagement signal, once a day. */
if (isset($in['declare'])) {
    $day = (string) $in['declare'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) json_out(['ok' => false, 'error' => 'Which day?'], 422);
    EngageLevels::record($uid, 'declare', 'affirm:' . $day);
    json_out(['ok' => true, 'declared' => $day]);
}
$r = Engage::savePrefs($uid, $in);
json_out($r['ok'] ? $state($r['prefs']) : $r + ['ok' => false], $r['ok'] ? 200 : 422);
