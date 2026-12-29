<?php
/**
 * oauth/token.php — the token endpoint (lib/McpOAuth.php, ADR 0024):
 * authorization_code (with PKCE) and refresh_token, form-encoded or JSON.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

/* No CORS: Claude trades codes for keys from its servers (ADR 0149 amendment 2). */
header('Cache-Control: no-store');
header('Pragma: no-cache');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method === 'OPTIONS') { http_response_code(204); exit; }
if ($method !== 'POST') { header('Allow: POST'); json_out(['error' => 'invalid_request'], 405); }
if (!av_rate_ok('oauth_token', 120, 600)) json_out(['error' => 'slow_down'], 429);
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 16384) json_out(['error' => 'invalid_request'], 413);
$in = $_POST;
if (!$in && str_contains(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'json')) $in = (array) json_decode((string) file_get_contents('php://input', false, null, 0, 16384), true);
unset($in['_basic']);
$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if (stripos($auth, 'Basic ') === 0) $in['_basic'] = trim(substr($auth, 6));
[$status, $body] = McpOAuth::token($in);
json_out($body, $status);
