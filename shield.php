<?php
/** shield.php — the public half of form protection for the browser (lib/FormGuard.php): the Turnstile site key, or none. */
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=600');
header('X-Content-Type-Options: nosniff');
echo json_encode(FormGuard::publicConfig());
