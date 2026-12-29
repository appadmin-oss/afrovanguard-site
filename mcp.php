<?php
/**
 * mcp.php — the Afrovanguard connector for Claude: an MCP server at /mcp
 * (Streamable HTTP, stateless, JSON responses). ADR 0024.
 *
 * Add it in Claude: Settings → Connectors → Add custom connector, URL
 * https://<site>/mcp. Claude registers itself (oauth/register.php), the person
 * signs in and allows it (oauth/authorize.php), and every call after that
 * carries their token. The tools are in lib/McpServer.php.
 *
 *   POST  one JSON-RPC message (or a batch) → application/json
 *   GET   405: this server sends nothing unasked, so there is no stream to open
 *   no token / bad token → 401 with WWW-Authenticate naming the resource metadata
 */
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/* An Origin, when a browser sends one, must be https or this machine (MCP's DNS-rebinding rule). */
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
if ($origin !== '' && !preg_match('~^(https://[^/\s]+|http://(localhost|127\.0\.0\.1)(:\d+)?)$~i', $origin)) {
    json_out(McpServer::error(null, -32000, 'Requests from this origin are refused.'), 403);
}
if ($origin !== '') {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, Mcp-Protocol-Version, Mcp-Session-Id');
    header('Access-Control-Expose-Headers: WWW-Authenticate');
}
if ($method === 'OPTIONS') { http_response_code(204); exit; }
if ($method !== 'POST') { header('Allow: POST'); json_out(McpServer::error(null, -32000, 'POST JSON-RPC messages to this address.'), 405); }

$u = McpOAuth::userFor(McpOAuth::bearer());
if (!$u) {
    header('WWW-Authenticate: ' . McpOAuth::challenge(McpOAuth::bearer() === '' ? '' : 'invalid_token'));
    json_out(McpServer::error(null, -32001, 'Sign in to Afrovanguard to use this connector.'), 401);
}
if (!av_rate_ok_for('mcp', (string) $u['id'], 240, 600)) json_out(McpServer::error(null, -32000, 'Too many requests. Wait a few minutes.'), 429);

/* A size limit before anything is read, and a small batch (ADR 0149 amendment 2): this host runs without ModSecurity. */
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > McpOAuth::MAX_BODY) json_out(McpServer::error(null, -32600, 'The request is too large.'), 413);
$raw = (string) file_get_contents('php://input', false, null, 0, McpOAuth::MAX_BODY + 1);
if (strlen($raw) > McpOAuth::MAX_BODY) json_out(McpServer::error(null, -32600, 'The request is too large.'), 413);
$body = json_decode($raw, true);
if (!is_array($body)) json_out(McpServer::error(null, -32700, 'The body is not JSON.'), 400);
if (array_is_list($body) && count($body) > McpOAuth::MAX_BATCH) json_out(McpServer::error(null, -32600, 'At most ' . McpOAuth::MAX_BATCH . ' messages in one request.'), 413);
/* Every message counts toward the person's limit, not only the request. */
for ($i = 1, $n = array_is_list($body) ? count($body) : 1; $i < $n; $i++) {
    if (!av_rate_ok_for('mcp', (string) $u['id'], 240, 600)) json_out(McpServer::error(null, -32000, 'Too many requests. Wait a few minutes.'), 429);
}

if (array_is_list($body)) {
    $out = array_values(array_filter(array_map(static fn($m) => is_array($m) ? McpServer::handle($m, $u) : McpServer::error(null, -32600, 'Invalid request.'), $body)));
    if (!$out) { http_response_code(202); exit; }
    json_out($out);
}
$res = McpServer::handle($body, $u);
if ($res === null) { http_response_code(202); exit; }
json_out($res);
