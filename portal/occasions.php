<?php
/**
 * portal/occasions.php — the member's special days beyond the birthday, and whether people
 * near them celebrate their birthday (lib/MemberOccasions.php, ADR 0126).
 *
 *   POST ?action=save      { id?, kind, title, day, month, year, shared } → { ok, occasion }
 *   POST ?action=remove    { id }                                         → { ok }
 *   POST ?action=birthday  { share }                                      → { ok, share }
 *
 * The member's own rows only: the id comes from the session, never the body. Same-origin,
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
av_require_write($uid, 'occasions', 30, 600);
$in = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($in)) $in = [];
$r = match ((string) ($_GET['action'] ?? '')) {
    'save' => MemberOccasions::save($uid, $in),
    'remove' => MemberOccasions::remove($uid, (int) ($in['id'] ?? 0)),
    'birthday' => (static function () use ($uid, $in): array {
        $on = !empty($in['share']);
        Prefs::set($uid, Milestones::PREF_BIRTHDAY, $on ? '1' : '');
        return ['ok' => true, 'share' => $on];
    })(),
    default => null,
};
if ($r === null) json_out(['ok' => false, 'error' => 'Unknown action.'], 404);
json_out($r, !empty($r['ok']) ? 200 : 422);
