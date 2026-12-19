<?php
/** Evidence shows on a published record by default, and every record published so far gets its evidence (lib/PublicProjects.php, ADR 0080). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    Migrations::runSql($main, __DIR__ . '/0041_evidence_default.main.sql');
    PublicProjects::ensure();
    foreach ($main->query("SELECT project_id FROM work_project_public WHERE state = 'published'")->fetchAll(PDO::FETCH_COLUMN) ?: [] as $pid) {
        PublicProjects::showByDefault($main, (int) $pid, 0);
    }
}];
