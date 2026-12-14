<?php
/** Projects members run, their evidence, reports and the people involved; and face recognition in group photos for members who opt in (lib/WorkProjects.php, lib/FaceMatch.php, ADR 0028). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0017_work_projects_and_faces.main.sql');
}];
