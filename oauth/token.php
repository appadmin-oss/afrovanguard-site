<?php
/**
 * oauth/token.php — the token endpoint (lib/McpOAuth.php, ADR 0024):
 * authorization_code (with PKCE) and refresh_token, form-encoded or JSON.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store');
header('Pragma: no-cache');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') { http_response_code(204); exit; }
if ($method !== 'POST') { header('Allow: POST'); json_out(['error' => 'invalid_request'], 405); }
if (!av_rate_ok('oauth_token', 120, 600)) json_out(['error' => 'slow_down'], 429);
$in = $_POST;
if (!$in && str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'json')) $in = (array) json_decode((string) file_get_contents('php://input'), true);
unset($in['_basic']);
$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if (stripos($auth, 'Basic ') === 0) $in['_basic'] = trim(substr($auth, 6));
[$status, $body] = McpOAuth::token($in);
json_out($body, $status);
