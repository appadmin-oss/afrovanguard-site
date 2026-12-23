<?php
/** Adds the essentials every account gives (ADR 0107) to member_profiles: first_name, last_name, gender, ec_name, ec_relation, ec_phone. The date of birth stays in lms_users.birthday / birth_year. Owner, 2026-12-23; lib/MemberSetup.php. Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    MemberSetup::ensure();
}];
