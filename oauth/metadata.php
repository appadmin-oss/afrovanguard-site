<?php
/**
 * oauth/metadata.php — discovery for MCP clients (lib/McpOAuth.php, ADR 0024).
 *   /.well-known/oauth-authorization-server   → ?kind=as        (RFC 8414)
 *   /.well-known/oauth-protected-resource[/mcp] → ?kind=resource (RFC 9728)
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Access-Control-Allow-Origin: *');
header('Cache-Control: public, max-age=3600');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }
$kind = (string) ($_GET['kind'] ?? '');
if ($kind === 'as') { header('Content-Type: application/json'); echo json_encode(McpOAuth::serverMetadata(), JSON_UNESCAPED_SLASHES); exit; }
if ($kind === 'resource') { header('Content-Type: application/json'); echo json_encode(McpOAuth::resourceMetadata(), JSON_UNESCAPED_SLASHES); exit; }
http_response_code(404);
header('Content-Type: application/json');
echo '{"error":"not_found"}';
