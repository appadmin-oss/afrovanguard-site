<?php
/**
 * people/ask.php — "Ask about <name>" on a People profile (ADR 0026).
 *
 *   POST JSON { id, q } → { ok, answer }
 *
 * Public: same-origin, POST only, rate-limited per visitor (8 in 10 minutes) and per
 * profile (150 a day, which caps what one profile can cost). Only a profile the People
 * page lists, and never anyone under 18. The answer comes from that profile alone
 * (ProfileAi::answer); the question is not stored.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
require_once AV_ROOT . '/lib/people.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') json_out(['ok' => false, 'error' => 'Use POST.'], 405);
require_same_origin();
if (!av_rate_ok('ppl_ask', 8, 600)) json_out(['ok' => false, 'error' => 'You have asked several questions in a few minutes. Try again shortly.'], 429);

$in = json_decode((string) file_get_contents('php://input'), true);
$in = is_array($in) ? $in : [];
$id = (int) ($in['id'] ?? 0);
$pub = av_team_public_one(Database::pdo(), $id);
if (($pub['status'] ?? '') !== 'ok') json_out(['ok' => false, 'error' => 'No such profile.'], 404);
if (!av_rate_ok_for('ppl_ask_p', (string) $id, 150, 86400)) json_out(['ok' => false, 'error' => 'This profile has answered many questions today. Try again tomorrow.'], 429);

$r = ProfileAi::answer(Database::pdo(), $pub['member'], (string) ($in['q'] ?? ''));
if (empty($r['ok'])) json_out(['ok' => false, 'error' => $r['error']], (int) ($r['status'] ?? 422));
json_out(['ok' => true, 'answer' => $r['answer']]);
