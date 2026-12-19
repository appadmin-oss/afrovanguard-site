<?php
/**
 * tasks/engage-worker.php — where the Cloudflare Worker (workers/engage-relay) fetches queued
 * SMS and WhatsApp sends and gives back the results (lib/EngageWorker.php).
 *
 *   POST {"action":"pull","max":50}                → {ok, jobs:[{id, channel, to, title, text}]}
 *   POST {"action":"report","results":[{id, ok, provider, error, code}]} → {ok, written}
 *
 * Signed with AV_WORKER_SECRET (headers X-AV-Timestamp, X-AV-Signature); off until it is set.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { http_response_code(405); echo json_encode(['ok' => false, 'error' => 'POST only.']); exit; }
if (function_exists('av_rate_ok') && !av_rate_ok('engage_worker', 120, 60)) { http_response_code(429); echo json_encode(['ok' => false, 'error' => 'Too many calls.']); exit; }
$raw = (string) file_get_contents('php://input', false, null, 0, 262144);
$why = EngageWorker::refuse((string) ($_SERVER['HTTP_X_AV_TIMESTAMP'] ?? ''), (string) ($_SERVER['HTTP_X_AV_SIGNATURE'] ?? ''), $raw);
if ($why !== null) { http_response_code(strlen(EngageWorker::secret()) < 32 ? 503 : 401); echo json_encode(['ok' => false, 'error' => $why]); exit; }
$in = json_decode($raw, true);
if (!is_array($in)) { http_response_code(422); echo json_encode(['ok' => false, 'error' => 'JSON body expected.']); exit; }
switch ((string) ($in['action'] ?? '')) {
    case 'pull': echo json_encode(['ok' => true, 'jobs' => EngageWorker::pull((int) ($in['max'] ?? EngageWorker::BATCH))], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); break;
    case 'report': echo json_encode(EngageWorker::report(is_array($in['results'] ?? null) ? $in['results'] : [])); break;
    default: http_response_code(422); echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
}
