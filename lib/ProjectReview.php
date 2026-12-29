<?php
declare(strict_types=1);

/**
 * lib/ProjectReview.php — staff open, check and correct a project from the Studio (P50, ADR 0055).
 *
 * Before, the Studio's Project records offered one thing per project: Publish. Staff could not
 * see the project behind the card (its people, events, evidence, reports) nor fix anything, so
 * a record held back by "an event or a published report" waited on the lead.
 *
 *   view()        the whole project as staff review it, with what publishing still needs
 *   update()      correct its details: title, summary, type, initiative, dates, place, status
 *   saveEvent()   add or correct an event (ProjectActivity's rules, one set for everyone)
 *   removeEvent() take one off
 *   showEvidence() put a photo, document or link on the public record, or take it off
 *
 * The rules:
 *   - a named person: the admin token alone cannot (staff uid 0), as for "Add a project";
 *   - never a project you are on (own record): you change it as its lead, from your portal;
 *   - every change is in the audit trail, under the staff member's address, with the diff;
 *   - publishing is still PublicProjects::decide, never a side effect of an edit. An edit to a
 *     published record keeps it published: the record is the organisation's, and staff answer
 *     for it (the audit trail says who changed what).
 */
final class ProjectReview
{
    /** The whole project, for review. */
    public static function view(PDO $pdo, int $pid, int $staffUid): array
    {
        WorkProjects::ensure(); ProjectActivity::ensure(); PublicProjects::ensure();
        $p = WorkProjects::get($pdo, $pid);
        if (!$p) return self::no('not_found', 'That project no longer exists.');
        $q = static function (string $sql) use ($pdo, $pid): array { $s = $pdo->prepare($sql); $s->execute([$pid]); return $s->fetchAll(PDO::FETCH_ASSOC) ?: []; };
        $people = array_map(static fn($r) => ['id' => (int) $r['user_id'], 'name' => (string) $r['name'], 'role' => WorkProjects::ROLES[$r['role']] ?? ''],
            $q("SELECT pp.user_id, pp.role, u.name FROM work_project_people pp JOIN lms_users u ON u.id = pp.user_id WHERE pp.project_id = ? ORDER BY CASE pp.role WHEN 'lead' THEN 0 ELSE 1 END, u.name"));
        $events = array_map(static fn($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'kind' => (string) $r['kind'],
            'kind_label' => ProjectActivity::EVENT_KINDS[$r['kind']] ?? 'Other', 'on_date' => (string) $r['on_date'], 'place' => (string) $r['place'],
            'summary' => (string) $r['summary'], 'attendance' => (int) $r['attendance']],
            $q('SELECT * FROM work_project_events WHERE project_id = ? ORDER BY on_date DESC, id DESC'));
        $partners = array_map(static fn($r) => ['name' => (string) $r['name'], 'kind' => ProjectActivity::PARTNER_KINDS[$r['kind']] ?? '', 'contribution' => (string) $r['contribution'],
            'logo' => PartnerLogos::url((string) $r['name'])],
            $q('SELECT * FROM work_project_partners WHERE project_id = ? ORDER BY id'));
        $shown = PublicProjects::shownIds($pdo, $pid);
        $evidence = array_map(static fn($r) => ['id' => (int) $r['id'], 'kind' => (string) $r['kind'], 'url' => (string) $r['url'], 'caption' => (string) $r['caption'],
            'public' => in_array((int) $r['id'], $shown, true), 'date' => substr((string) $r['created_at'], 0, 10)],
            $q('SELECT * FROM work_project_evidence WHERE project_id = ? ORDER BY id DESC'));
        $reports = array_map(static fn($r) => ['title' => (string) $r['title'], 'status' => (string) $r['status'], 'period_on' => (string) $r['period_on']],
            $q('SELECT title, status, period_on FROM work_project_reports WHERE project_id = ? ORDER BY id DESC'));
        return ['ok' => true, 'project' => [
            'id' => $pid, 'title' => (string) $p['title'], 'summary' => (string) $p['summary'], 'kind' => (string) ($p['kind'] ?? ''),
            'parent_id' => (int) $p['parent_id'], 'status' => (string) $p['status'], 'starts_on' => (string) $p['starts_on'],
            'ends_on' => (string) $p['ends_on'], 'location' => (string) $p['location'],
            'people' => $people, 'events' => $events, 'partners' => $partners, 'evidence' => $evidence, 'reports' => $reports,
            'checks' => PublicProjects::checklist($pdo, $pid), 'state' => PublicProjects::state($pdo, $pid)['state'],
            'own' => WorkProjects::role($pdo, $pid, $staffUid) !== '' && !AdminRoles::soleSuperadminId($staffUid),
        ]];
    }

    /** Correct a project's details. */
    public static function update(PDO $pdo, int $pid, int $staffUid, array $in): array
    {
        if (($no = self::guard($pdo, $pid, $staffUid)) !== null) return $no;
        $p = WorkProjects::get($pdo, $pid);
        $in += ['title' => $p['title'], 'summary' => $p['summary'], 'parent_id' => $p['parent_id'], 'starts_on' => $p['starts_on'],
                'ends_on' => $p['ends_on'], 'location' => $p['location'], 'status' => $p['status'], 'kind' => $p['kind'] ?? ''];
        if (($e = WorkProjects::check($in)) !== null) return self::no('invalid', $e);
        $status = (string) $in['status'];
        if (!in_array($status, ['active', 'completed'], true)) return self::no('invalid', 'Choose whether the project is under way or completed.');
        if ($status === 'completed' && (string) $in['ends_on'] === '') return self::no('invalid', 'A completed project needs the date it ended.');
        if ($status === 'completed' && (string) $in['ends_on'] > gmdate('Y-m-d')) return self::no('invalid', 'A completed project cannot end in the future.');
        if (!isset(WorkProjects::TYPES[(string) $in['kind']])) return self::no('invalid', 'Choose the type: Solo, Collaborative or General.');
        $new = ['title' => WorkProjects::clean((string) $in['title']), 'summary' => WorkProjects::text((string) $in['summary']), 'parent_id' => (int) $in['parent_id'],
                'status' => $status, 'starts_on' => (string) $in['starts_on'], 'ends_on' => (string) $in['ends_on'],
                'location' => WorkProjects::clean((string) $in['location']), 'kind' => (string) $in['kind']];
        $pdo->prepare('UPDATE work_projects SET title = ?, summary = ?, parent_id = ?, status = ?, starts_on = ?, ends_on = ?, location = ?, kind = ?, updated_at = ? WHERE id = ?')
            ->execute([...array_values($new), gmdate('Y-m-d H:i:s'), $pid]);
        WorkProjects::audit('project_staff_edit', $pid, 'Corrected the project "' . $new['title'] . '" from the Studio', $staffUid, AdminAudit::changes(array_intersect_key($p, $new), $new));
        return ['ok' => true];
    }

    /** Add (no event_id) or correct (event_id) an event. */
    public static function saveEvent(PDO $pdo, int $pid, int $staffUid, array $in): array
    {
        if (($no = self::guard($pdo, $pid, $staffUid)) !== null) return $no;
        $p = WorkProjects::get($pdo, $pid);
        if ($p['status'] === 'archived') return self::no('archived', 'This project is archived.');
        [$v, $err] = ProjectActivity::eventInput($in);
        if ($err !== null) return self::no('invalid', $err);
        $eid = (int) ($in['event_id'] ?? 0);
        if ($eid > 0) {
            $st = $pdo->prepare('SELECT * FROM work_project_events WHERE id = ?'); $st->execute([$eid]);
            $old = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if (!$old || (int) $old['project_id'] !== $pid) return self::no('not_found', 'That event is not on this project.');
            $pdo->prepare('UPDATE work_project_events SET title = ?, kind = ?, on_date = ?, place = ?, summary = ?, attendance = ? WHERE id = ?')->execute([...array_values($v), $eid]);
            WorkProjects::audit('project_staff_event_edit', $pid, 'Corrected the event "' . $v['title'] . '" on "' . $p['title'] . '" from the Studio', $staffUid, AdminAudit::changes(array_intersect_key($old, $v), $v));
            return ['ok' => true, 'id' => $eid];
        }
        $n = $pdo->prepare('SELECT COUNT(*) FROM work_project_events WHERE project_id = ?'); $n->execute([$pid]);
        if ((int) $n->fetchColumn() >= ProjectActivity::EVENTS_MAX) return self::no('full', 'This project has ' . ProjectActivity::EVENTS_MAX . ' events, the most it holds.');
        $pdo->prepare('INSERT INTO work_project_events (project_id, title, kind, on_date, place, summary, attendance, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$pid, ...array_values($v), $staffUid, gmdate('Y-m-d H:i:s')]);
        $id = (int) $pdo->lastInsertId();
        WorkProjects::audit('project_staff_event_add', $pid, 'Added the event "' . $v['title'] . '" (' . $v['on_date'] . ') to "' . $p['title'] . '" from the Studio', $staffUid);
        return ['ok' => true, 'id' => $id];
    }

    public static function removeEvent(PDO $pdo, int $pid, int $eid, int $staffUid): array
    {
        if (($no = self::guard($pdo, $pid, $staffUid)) !== null) return $no;
        $st = $pdo->prepare('SELECT * FROM work_project_events WHERE id = ?'); $st->execute([$eid]);
        $e = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$e || (int) $e['project_id'] !== $pid) return self::no('not_found', 'That event is not on this project.');
        $pdo->prepare('DELETE FROM work_project_events WHERE id = ?')->execute([$eid]);
        WorkProjects::audit('project_staff_event_remove', $pid, 'Removed the event "' . $e['title'] . '" (' . $e['on_date'] . ') from the Studio', $staffUid);
        return ['ok' => true];
    }

    /** Named, the project exists, and not their own. */
    /**
     * Show or hide a photo, document or link on the public record. A lead does it from the
     * portal; a project added and published from the Studio may have nobody there to do it,
     * so staff can too, never on a project they are on, with the same consent rules.
     */
    public static function showEvidence(PDO $pdo, int $pid, int $eid, int $staffUid, bool $show, bool $consent, bool $guardian): array
    {
        if (($no = self::guard($pdo, $pid, $staffUid)) !== null) return $no;
        $e = WorkProjects::evidence($pdo, $eid);
        if (!$e || (int) $e['project_id'] !== $pid) return self::no('not_found', 'That evidence is not on this project.');
        return PublicProjects::staffShowEvidence($pdo, $e, $staffUid, $show, $consent, $guardian);
    }

    private static function guard(PDO $pdo, int $pid, int $staffUid): ?array
    {
        WorkProjects::ensure(); ProjectActivity::ensure();
        /* $staffUid 0 is the admin-token sign-in: it may change any project, and the audit trail names it. */
        if (!WorkProjects::get($pdo, $pid)) return self::no('not_found', 'That project no longer exists.');
        if ($staffUid > 0 && WorkProjects::role($pdo, $pid, $staffUid) !== '' && !AdminRoles::alone($staffUid, 'projects', 'Changed a project they are on', 'project:' . $pid)) return self::no('own_record', 'You are on this project, so change it as one of its team from your portal (Work, then Projects).');
        return null;
    }

    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
