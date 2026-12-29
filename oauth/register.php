<?php
/**
 * oauth/register.php — dynamic client registration (RFC 7591) for MCP clients
 * such as Claude's custom connectors (lib/McpOAuth.php, ADR 0024).
 * POST a JSON body: { client_name, redirect_uris[], token_endpoint_auth_method: "none" }.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

/* No CORS: Claude registers from its servers, and a web page must not register apps from its visitors' browsers (ADR 0149 amendment 2). */
header('Cache-Control: no-store');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') { http_response_code(204); exit; }
if ($method !== 'POST') { header('Allow: POST'); json_out(['error' => 'invalid_request', 'error_description' => 'POST a JSON body.'], 405); }
if (!av_rate_ok_for('oauth_register_all', 'site', 300, 86400)) json_out(['error' => 'slow_down', 'error_description' => 'Too many registrations today. Try again tomorrow.'], 429);
$ip = av_client_ip();
if (!av_rate_ok_for('oauth_register_ip', McpOAuth::rateKey($ip), 20, 3600)) json_out(['error' => 'slow_down', 'error_description' => 'Too many registrations from here. Try again in an hour.'], 429);
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 16384) json_out(['error' => 'invalid_client_metadata', 'error_description' => 'The request is too large.'], 413);
$in = json_decode((string) file_get_contents('php://input', false, null, 0, 16384), true);
if (!is_array($in)) json_out(['error' => 'invalid_client_metadata', 'error_description' => 'The body must be JSON.'], 400);
$r = McpOAuth::register($in, $ip);
json_out($r, isset($r['error']) ? 400 : 201);
