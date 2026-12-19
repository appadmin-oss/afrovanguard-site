<?php
/** Face templates record who made them: the member, or an admin with photos of the member, and the basis the admin gave (lib/FaceMatch.php, ADR 0028 addendum). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0018_face_enrolments_added_by.main.sql');
}];
