<?php
/** engage_contact_stops: People-page contacts with no account who stopped WhatsApp, by number (lib/EngageContacts.php, ADR 0166). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    EngageContacts::ensure();
}];
