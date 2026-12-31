<?php
/**
 * integrations/whatsapp.php — Meta's WhatsApp Cloud API webhook (lib/WhatsAppWebhook.php, ADR 0170).
 *
 *   GET   Meta's subscription handshake: hub.mode=subscribe, hub.verify_token (= AV_META_VERIFY_TOKEN), hub.challenge.
 *   POST  delivery reports and incoming messages, signed X-Hub-Signature-256 with the app secret.
 *
 * Nothing here is a staff action: Meta is the only caller, and every POST must carry
 * Meta's signature over the exact body, so no one else can write a delivery record.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'GET') {
    [$code, $body] = WhatsAppWebhook::verify($_GET);
} elseif ($method === 'POST') {
    $raw = (string) file_get_contents('php://input', false, null, 0, 1048576);
    [$code, $body] = WhatsAppWebhook::receive($raw, (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''));
} else {
    [$code, $body] = [405, 'Method not allowed.'];
}
http_response_code($code);
echo $body;
