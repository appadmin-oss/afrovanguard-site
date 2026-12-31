<?php
/** wa_events: Meta's WhatsApp delivery reports and incoming messages, when WhatsApp goes straight to Meta (lib/WhatsAppWebhook.php, ADR 0170). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    WhatsAppWebhook::ensure();
}];
