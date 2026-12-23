<?php
/** Adds team.late and team.late_on: someone who has passed stays on the People page, in their place, with a "Late" badge (ADR 0117). Adds the late Elizabeth Soares Obiageli, STS Volunteer, at the owner's request (2026-12-23). Never edit once it has run — fix forward with a new number. */
declare(strict_types=1);

return ['up' => static function (PDO $main, PDO $ngv, string $driver): void {
    if (!function_exists('av_team_ensure')) require_once AV_ROOT . '/lib/people.php';
    av_team_ensure($main);
    $name = 'Elizabeth Soares Obiageli';
    $st = $main->prepare('SELECT id FROM team WHERE LOWER(name) = LOWER(?) LIMIT 1');
    $st->execute([$name]);
    $id = (int) ($st->fetchColumn() ?: 0);
    if ($id > 0) {
        $main->prepare("UPDATE team SET late = 1, body = 'sts', office = 'volunteer' WHERE id = ?")->execute([$id]);
        return;
    }
    av_team_save($main, ['name' => $name, 'role' => 'Volunteer', 'tier' => 'volunteer', 'body' => 'sts', 'office' => 'volunteer', 'late' => 1, 'active' => 1]);
}];
