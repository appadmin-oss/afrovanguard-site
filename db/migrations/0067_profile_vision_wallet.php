<?php
/** Adds the profile's vision, qualifications and business columns on member_details (lib/MemberDetails.php) and member_wallets, the member's own wallet activation (lib/MemberWallet.php), for the 12-step journey (ADR 0125). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    MemberDetails::ensure();
    MemberWallet::ensure();
}];
