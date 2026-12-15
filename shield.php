<?php
/** shield.php — the public half of form protection for the browser (lib/FormGuard.php): the Turnstile site key, or none, and the av_pass browser proof (lib/BotShield.php, ADR 0041). */
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');   /* it sets the browser proof cookie: never cached by a proxy */
BotShield::issuePass();
header('X-Content-Type-Options: nosniff');
echo json_encode(FormGuard::publicConfig());
