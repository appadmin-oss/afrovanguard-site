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
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0038_project_cover.main.sql');
    }

    /* ── Cover photos (ADR 0076) ──────────────────────────────────────────── */

    /** The cover staff set for a project, or ''. */
    public static function coverSet(PDO $pdo, int $pid): string
    {
        self::ensure();
        $st = $pdo->prepare('SELECT url FROM work_project_cover WHERE project_id = ?');
        $st->execute([$pid]);
        return (string) ($st->fetchColumn() ?: '');
    }

    /**
     * Set a project's cover photo ($url), or remove it ($url ''). Management staff, never on a
     * project they are part of; audited. The photo is a link starting https:// or a path on
     * this site, as an event's cover is (SiteEvents::save).
     */
    public static function setCover(PDO $pdo, int $pid, string $url, string $actor): array
    {
        self::ensure();
        $p = WorkProjects::get($pdo, $pid);
        if (!$p) return self::no('not_found', 'That project no longer exists.');
        if (PublicProjects::ownRefuses($pdo, $pid, $actor, 'Set the cover')) return self::no('own_record', 'You are part of this project, so another member of staff must decide it.');
        $url = trim($url);
        if ($url !== '' && (!preg_match('~^(https://[^\s"<>]{3,490}|/(?!/)[^\s"<>]{1,490})$~i', $url) || av_safe_asset_url($url) === '')) {
            return self::no('invalid', 'The cover is a photo uploaded here, or a link starting https://.');
        }
        $was = self::coverSet($pdo, $pid);
        if ($url === $was) return ['ok' => true, 'cover' => $url, 'unchanged' => true];
        $pdo->prepare('DELETE FROM work_project_cover WHERE project_id = ?')->execute([$pid]);
        if ($url !== '') $pdo->prepare('INSERT INTO work_project_cover (project_id, url, set_by, set_at) VALUES (?,?,?,?)')->execute([$pid, $url, mb_substr($actor, 0, 191), gmdate('Y-m-d H:i:s')]);
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('projects', $url === '' ? 'project_cover_remove' : 'project_cover_set', 'project:' . $pid, $url === '' ? 'Removed the cover photo of "' . $p['title'] . '"' : 'Set the cover photo of "' . $p['title'] . '"'); }
            catch (Throwable $e) { error_log('[project cover] audit: ' . $e->getMessage()); }
        }
        return ['ok' => true, 'cover' => $url];
    }

    /**
     * The photo a project is shown with: the one staff set; else, once its record is published,
     * the record's own cover (its first public photograph); else none.
     * @param list<int> $ids  @return array<int, string>
     */
    public static function covers(PDO $pdo, array $ids): array
    {
        self::ensure();
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $out = [];
        try {
            $st = $pdo->prepare("SELECT e.project_id, e.url FROM work_evidence_public x JOIN work_project_evidence e ON e.id = x.evidence_id
                                 JOIN work_project_public pp ON pp.project_id = e.project_id AND pp.state = 'published'
                                 WHERE e.project_id IN ($in) AND e.kind = 'photo' ORDER BY e.id");
            $st->execute($ids);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(int) $r['project_id']] ??= (string) $r['url'];
        } catch (Throwable $e) { error_log('[project cover] record photo: ' . $e->getMessage()); }
        $st = $pdo->prepare("SELECT project_id, url FROM work_project_cover WHERE project_id IN ($in)");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) if ((string) $r['url'] !== '') $out[(int) $r['project_id']] = (string) $r['url'];
        return $out;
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
        if (PublicProjects::ownRefuses($pdo, $pid, $actor, $on ? 'Showed it on the calendar' : 'Took it off the calendar')) return self::no('own_record', 'You are part of this project, so another member of staff must decide it.');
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

    /**
     * The projects this viewer may see, in the shape SiteEvents::shape() gives an event, so the
     * site keeps one list of what is coming (ADR 0076). 'upcoming': every project still running
     * or ahead, soonest first. 'past': those that ended in the last year, latest first.
     * @return list<array<string, mixed>>
     */
    public static function listFor(PDO $pdo, ?array $u, string $scope = 'upcoming', ?int $now = null): array
    {
        $today = (new DateTimeImmutable('@' . ($now ?? time())))->setTimezone(new DateTimeZone(SiteEvents::TZ))->format('Y-m-d');
        $past = $scope === 'past';
        $day = static fn(string $rel): string => (new DateTimeImmutable($today))->modify($rel)->format('Y-m-d');
        $rows = self::forRange($pdo, $past ? $day('-1 year') : $today, $past ? $day('-1 day') : $day('+2 years'), $u);
        $covers = self::covers($pdo, array_column($rows, 'id'));
        $out = [];
        foreach ($rows as $p) {
            $end = $p['ends_on'] !== '' ? $p['ends_on'] : $p['starts_on'];
            if ($past !== ($end < $today)) continue;
            $out[] = self::shape($p, $today, $covers[$p['id']] ?? '');
        }
        if ($past) usort($out, static fn($a, $b) => strcmp($b['last'], $a['last']));
        return $out;
    }

    /** One project as the site's lists show an event: all-day, from its first day to its last. */
    public static function shape(array $p, string $today, string $cover = ''): array
    {
        $tz = new DateTimeZone(SiteEvents::TZ);
        $s = new DateTimeImmutable($p['starts_on'], $tz);
        $e = $p['ends_on'] !== '' && $p['ends_on'] !== $p['starts_on'] ? new DateTimeImmutable($p['ends_on'], $tz) : null;
        $last = $p['ends_on'] !== '' ? $p['ends_on'] : $p['starts_on'];
        $when = $e === null ? $s->format('D, j M Y')
            : $s->format($s->format('Y') === $e->format('Y') ? 'j M' : 'j M Y') . ' – ' . $e->format('j M Y');
        $url = $p['url'] !== '' ? $p['url'] : '/events/calendar/?m=' . substr($p['starts_on'], 0, 7);
        return [
            'source' => 'project', 'id' => 'project-' . (int) $p['id'], 'slug' => '', 'title' => $p['title'], 'url' => $url,
            'rsvp' => '', 'online' => '', 'join_open' => false, 'calendar' => '',
            'when' => $when, 'day' => $s->format('j'), 'month' => strtoupper($s->format('M')),
            'iso' => $s->format(DATE_ATOM), 'ends_iso' => (new DateTimeImmutable($last . ' 23:59', $tz))->format(DATE_ATOM),
            'date' => $p['starts_on'], 'last' => $last, 'time' => '', 'end_time' => '', 'all_day' => true,
            'ongoing' => $p['starts_on'] <= $today && $last >= $today,
            'location' => $p['location'],
            'excerpt' => $p['initiative'] !== '' ? 'A ' . $p['initiative'] . ' project.' : 'An Afrovanguard project.',
            'image' => $cover, 'category' => 'Project', 'audience' => $p['audience'], 'cancelled' => false,
            'host' => $p['initiative'] !== '' ? $p['initiative'] : 'Afrovanguard',
        ];
    }

    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
