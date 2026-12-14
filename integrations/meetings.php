<?php
/**
 * integrations/meetings.php — the meeting diary API (ADR 0024). Reached as
 *
 *   POST /api/diaries     {title, date, start_time?, summary, decisions[], action_items[{task, owner, due}], source}
 *                         → 201 {ok, id, entry_id, url}
 *   POST /api/attendance  {diary_id, attendees[{email, name, on_time}]}
 *                         → {ok, diary_id, matched[], unmatched[]}
 *   GET  /api/members?query=  → {ok, members[{id, name, email}]}
 *
 * Authorization: Bearer <access token> from the site's OAuth server
 * (lib/McpOAuth.php). The token speaks for one member; only an admin or a
 * member of the secretariat may use these (MeetingDiary::canPost), and every
 * post is logged under that member. The MCP tools (mcp.php) call the same code.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Cache-Control: no-store');
$route = (string) ($_GET['route'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$routes = ['diaries' => 'POST', 'attendance' => 'POST', 'members' => 'GET'];
if (!isset($routes[$route])) json_out(['ok' => false, 'error' => 'No such endpoint. Use /api/diaries, /api/attendance or /api/members.'], 404);
if ($method !== $routes[$route]) { header('Allow: ' . $routes[$route]); json_out(['ok' => false, 'error' => 'Use ' . $routes[$route] . ' here.'], 405); }

$u = McpOAuth::userFor(McpOAuth::bearer());
if (!$u) {
    header('WWW-Authenticate: ' . McpOAuth::challenge(McpOAuth::bearer() === '' ? '' : 'invalid_token'));
    json_out(['ok' => false, 'error' => 'Send an access token: Authorization: Bearer <token>.'], 401);
}
if (!av_rate_ok_for('meetings_api', (string) $u['id'], 240, 600)) json_out(['ok' => false, 'error' => 'Too many requests. Wait a few minutes.'], 429);

$in = [];
if ($method === 'POST') {
    $in = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($in)) json_out(['ok' => false, 'error' => 'The body must be a JSON object.'], 400);
}
$r = match ($route) {
    'diaries' => MeetingDiary::post($u, $in, 'api', (string) ($u['oauth_client'] ?? '')),
    'attendance' => MeetingDiary::attend($u, (int) ($in['diary_id'] ?? 0), is_array($in['attendees'] ?? null) ? $in['attendees'] : []),
    'members' => MeetingDiary::search($u, (string) ($_GET['query'] ?? '')),
};
$status = (int) ($r['status'] ?? (empty($r['ok']) ? 422 : ($route === 'diaries' ? 201 : 200)));
unset($r['status']);
json_out($r, $status);
