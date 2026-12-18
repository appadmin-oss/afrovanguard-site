<?php
declare(strict_types=1);
/**
 * lib/ProjectCalendar.php — projects on the calendar (ADR 0074).
 *
 * A project (lib/WorkProjects.php) has a start and usually an end. The calendar shows it
 * across those days, so upcoming work such as LCASP 2027 is on it as well as events.
 *
 *   who sees     A member or volunteer who may open the portal's projects (WorkProjects::
 *                allowed) sees every project that is not archived and has a start date,
 *                as the portal's project list already shows them.
 *                Everyone else sees a project only once it is public: its record is published
 *                (lib/PublicProjects.php), or management staff have announced its dates here.
 *   announcing   A public record needs work done first, so an upcoming project cannot have
 *                one. Announcing puts only its title, initiative, dates and place on the
 *                public calendar: never its people, summary or evidence. Management staff
 *                announce or take it off, never on a project they are part of; every change
 *                is audited. An archived project leaves the calendar whatever was announced.
 */
final class ProjectCalendar
{
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        PublicProjects::ensure();
        require_once AV_ROOT . '/lib/Migrations.php';
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0037_project_calendar.main.sql');
    }

    public static function isShown(PDO $pdo, int $pid): bool
    {
        self::ensure();
        $st = $pdo->prepare('SELECT COUNT(*) FROM work_project_calendar WHERE project_id = ?');
        $st->execute([$pid]);
        return (int) $st->fetchColumn() > 0;
    }

    /** Announce a project's dates on the public calendar ($on), or take them off. */
    public static function show(PDO $pdo, int $pid, bool $on, string $actor): array
    {
        self::ensure();
        $p = WorkProjects::get($pdo, $pid);
        if (!$p) return self::no('not_found', 'That project no longer exists.');
        if (PublicProjects::ownBlocks($pdo, $pid, $actor)) return self::no('own_record', 'You are part of this project, so another member of staff must decide it.');
        $was = self::isShown($pdo, $pid);
        if ($on === $was) return ['ok' => true, 'shown' => $on, 'unchanged' => true];
        if ($on) {
            if ($p['status'] === 'archived') return self::no('invalid', 'An archived project cannot go on the calendar.');
            if ((string) $p['starts_on'] === '') return self::no('invalid', 'Give the project a start date first, under Review and edit.');
            $pdo->prepare('INSERT INTO work_project_calendar (project_id, shown_by, shown_at) VALUES (?,?,?)')->execute([$pid, mb_substr($actor, 0, 191), gmdate('Y-m-d H:i:s')]);
        } else {
            $pdo->prepare('DELETE FROM work_project_calendar WHERE project_id = ?')->execute([$pid]);
        }
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('projects', $on ? 'project_calendar_show' : 'project_calendar_hide', 'project:' . $pid,
                ($on ? 'Announced on the public calendar: "' : 'Taken off the public calendar: "') . $p['title'] . '"', null, $actor); } catch (Throwable $e) {}
        }
        return ['ok' => true, 'shown' => $on];
    }

    /**
     * The projects this viewer may see that touch [$from, $to], by start date. A project with
     * no end touches only its first day.
     * @return list<array{id:int, title:string, initiative:string, starts_on:string, ends_on:string, location:string, url:string, audience:string}>
     */
    public static function forRange(PDO $pdo, string $from, string $to, ?array $u): array
    {
        self::ensure();
        $member = $u !== null && WorkProjects::allowed($u);
        $st = $pdo->prepare("SELECT p.id, p.title, p.parent_id, p.starts_on, p.ends_on, p.location,
                                    CASE WHEN x.state = 'published' THEN 1 ELSE 0 END AS published,
                                    CASE WHEN c.project_id IS NULL THEN 0 ELSE 1 END AS shown
                             FROM work_projects p
                             LEFT JOIN work_project_public x ON x.project_id = p.id
                             LEFT JOIN work_project_calendar c ON c.project_id = p.id
                             WHERE p.status <> 'archived' AND p.starts_on <> '' AND p.starts_on <= ?
                               AND (CASE WHEN p.ends_on = '' THEN p.starts_on ELSE p.ends_on END) >= ?
                             ORDER BY p.starts_on, p.id");
        $st->execute([$to, $from]);
        $inits = PublicProjects::initiatives();
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $public = (int) $r['published'] === 1 || (int) $r['shown'] === 1;
            if (!$public && !$member) continue;
            $sd = (string) $r['starts_on']; $ed = (string) $r['ends_on'];
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $sd) || ($ed !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ed) || $ed < $sd))) continue;
            $init = $inits[PublicProjects::initiativeOf((int) $r['parent_id'])];
            $url = (int) $r['published'] === 1 ? PublicProjects::url((int) $r['id'], (string) $r['title'])
                 : ($member ? '/portal/#projects' : ($init['ext'] ? '' : $init['href']));
            $out[] = ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'initiative' => $init['slug'] === 'org' ? '' : $init['name'],
                'starts_on' => $sd, 'ends_on' => $ed, 'location' => (string) $r['location'], 'url' => $url, 'audience' => $public ? 'public' : 'members'];
        }
        return $out;
    }

    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
