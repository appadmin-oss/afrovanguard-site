<?php
/**
 * indexnow.php — /indexnow.txt: the site's IndexNow key, as the protocol asks (plain
 * UTF-8 text, the key and nothing else, status 200). lib/IndexNow.php, ADR 0026.
 */
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';

if (!IndexNow::enabled()) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit("Not found\n"); }
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
echo IndexNow::key();
