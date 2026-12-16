<?php
/**
 * lib/ProjectActivity.php — what happens on a project beyond its people, evidence and
 * reports (lib/WorkProjects.php): its events, the organisations it works with, one
 * timeline of all of it, and its documentation in one place (ADR 0028 addendum).
 *
 *   events         a dated happening: a meeting, outreach, a workshop, a launch …, with
 *                  where, a summary and how many came. Anyone involved adds one; whoever
 *                  added it, or a lead, edits or removes it.
 *   collaborations an organisation, community, company, government body or person outside
 *                  Afrovanguard that worked with the project, with what they gave and an
 *                  optional https link. The same rules.
 *   timeline       read-only: start and end, events, people joining, collaborations,
 *                  evidence and published reports, newest first. Drafts never show.
 *   documentation  read-only: the documents and links in the evidence, and the published
 *                  reports, as one list.
 *
 * An archived project takes nothing new. Every write is audited through WorkProjects::audit.
 */
declare(strict_types=1);

final class ProjectActivity
{
    public const EVENT_KINDS = ['meeting' => 'Meeting', 'outreach' => 'Outreach', 'workshop' => 'Workshop or training',
        'launch' => 'Launch', 'visit' => 'Visit', 'fundraiser' => 'Fundraiser', 'other' => 'Other'];
    public const PARTNER_KINDS = ['organisation' => 'Organisation', 'community' => 'Community', 'company' => 'Company',
        'government' => 'Government body', 'school' => 'School or university', 'person' => 'Individual'];
    public const EVENTS_MAX = 200;
    public const PARTNERS_MAX = 50;
    private static bool $ready = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        WorkProjects::ensure();   // runs 0021 with the project tables
    }

    /* ══ Events ═══════════════════════════════════════════════════════════ */

    public static function events(PDO $pdo, int $pid, int $uid): array
    {
        self::ensure();
        $lead = WorkProjects::role($pdo, $pid, $uid) === 'lead';
        $st = $pdo->prepare('SELECT * FROM work_project_events WHERE project_id = ? ORDER BY on_date DESC, id DESC');
        $st->execute([$pid]);
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'kind' => (string) $r['kind'],
            'kind_label' => self::EVENT_KINDS[$r['kind']] ?? 'Other', 'on_date' => (string) $r['on_date'], 'place' => (string) $r['place'],
            'summary' => (string) $r['summary'], 'attendance' => (int) $r['attendance'],
            'may_edit' => $lead || (int) $r['created_by'] === $uid], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Add (no id) or edit (id) an event. */
    public static function saveEvent(PDO $pdo, int $pid, int $uid, array $in): array
    {
        self::ensure();
        $p = WorkProjects::get($pdo, $pid);
        if (!$p) return self::no('not_found', 'That project no longer exists.');
        $me = WorkProjects::role($pdo, $pid, $uid);
        if ($me === '') return self::no('not_involved', 'Only people involved in this project can add its events.');
        if ($p['status'] === 'archived') return self::no('archived', 'This project is archived.');
        $eid = (int) ($in['event_id'] ?? 0);
        if ($eid > 0) {
            $old = self::row($pdo, 'work_project_events', $eid);
            if (!$old || (int) $old['project_id'] !== $pid) return self::no('not_found', 'That event is not on this project.');
            if ($me !== 'lead' && (int) $old['created_by'] !== $uid) return self::no('not_yours', 'Only whoever added it, or a lead, can change it.');
        }
        [$v, $err] = self::eventInput($in);
        if ($err !== null) return self::no('invalid', $err);
        if ($eid > 0) {
            $pdo->prepare('UPDATE work_project_events SET title = ?, kind = ?, on_date = ?, place = ?, summary = ?, attendance = ? WHERE id = ?')
                ->execute([...array_values($v), $eid]);
            WorkProjects::audit('project_event_edit', $pid, 'Changed the event "' . $v['title'] . '" on "' . $p['title'] . '"', $uid, AdminAudit::changes(array_intersect_key($old, $v), $v));
            return ['ok' => true, 'id' => $eid];
        }
        if (self::count($pdo, 'work_project_events', $pid) >= self::EVENTS_MAX) return self::no('full', 'This project has ' . self::EVENTS_MAX . ' events, the most it holds.');
        $pdo->prepare('INSERT INTO work_project_events (project_id, title, kind, on_date, place, summary, attendance, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$pid, ...array_values($v), $uid, gmdate('Y-m-d H:i:s')]);
        $id = (int) $pdo->lastInsertId();
        WorkProjects::audit('project_event_add', $pid, 'Added the event "' . $v['title'] . '" (' . $v['on_date'] . ') to "' . $p['title'] . '"', $uid);
        return ['ok' => true, 'id' => $id];
    }

    /**
     * An event as typed, cleaned, and what is wrong with it (null when nothing).
     * One set of rules for the portal and the Studio's "Add a project".
     * @return array{0: array{title:string,kind:string,on_date:string,place:string,summary:string,attendance:int}, 1: ?string}
     */
    public static function eventInput(array $in): array
    {
        $v = [
            'title' => WorkProjects::clean((string) ($in['title'] ?? '')),
            'kind' => (string) ($in['kind'] ?? 'other'),
            'on_date' => (string) ($in['on_date'] ?? ''),
            'place' => WorkProjects::clean((string) ($in['place'] ?? '')),
            'summary' => WorkProjects::text((string) ($in['summary'] ?? '')),
            'attendance' => (int) ($in['attendance'] ?? 0),
        ];
        $err = match (true) {
            mb_strlen($v['title']) < 3 || mb_strlen($v['title']) > 160 => 'Give the event a title of 3 to 160 characters.',
            !isset(self::EVENT_KINDS[$v['kind']]) => 'Choose what kind of event it was.',
            !self::dateOk($v['on_date']) => 'Give the date as YYYY-MM-DD.',
            mb_strlen($v['place']) > 160 => 'Keep the place under 160 characters.',
            mb_strlen($v['summary']) > 3000 => 'Keep the summary under 3,000 characters.',
            $v['attendance'] < 0 || $v['attendance'] > 100000 => 'Give how many came as a number from 0 to 100,000.',
            default => null,
        };
        return [$v, $err];
    }

    /**
     * A partner (collaborator) as typed, cleaned, and what is wrong with it (null when nothing).
     * @return array{0: array{name:string,kind:string,contribution:string,url:string}, 1: ?string}
     */
    public static function partnerInput(array $in): array
    {
        $v = ['name' => WorkProjects::clean((string) ($in['name'] ?? '')), 'kind' => (string) ($in['kind'] ?? 'organisation'),
              'contribution' => WorkProjects::clean((string) ($in['contribution'] ?? '')), 'url' => trim((string) ($in['url'] ?? ''))];
        $err = match (true) {
            mb_strlen($v['name']) < 2 || mb_strlen($v['name']) > 160 => 'Give their name, 2 to 160 characters.',
            !isset(self::PARTNER_KINDS[$v['kind']]) => 'Choose what kind of collaborator they are.',
            mb_strlen($v['contribution']) > 300 => 'Keep what they gave under 300 characters.',
            $v['url'] !== '' && (strlen($v['url']) > 500 || !preg_match('~^https://~i', $v['url']) || filter_var($v['url'], FILTER_VALIDATE_URL) === false) => 'A link must be a full https:// address.',
            default => null,
        };
        return [$v, $err];
    }

    public static function removeEvent(PDO $pdo, int $eid, int $uid): array
    {
        self::ensure();
        $e = self::row($pdo, 'work_project_events', $eid);
        if (!$e) return self::no('not_found', 'That event no longer exists.');
        if ((int) $e['created_by'] !== $uid && WorkProjects::role($pdo, (int) $e['project_id'], $uid) !== 'lead') return self::no('not_yours', 'Only whoever added it, or a lead, can remove it.');
        $pdo->prepare('DELETE FROM work_project_events WHERE id = ?')->execute([$eid]);
        WorkProjects::audit('project_event_remove', (int) $e['project_id'], 'Removed the event "' . $e['title'] . '" (' . $e['on_date'] . ')', $uid);
        return ['ok' => true];
    }

    /* ══ Collaborations ═══════════════════════════════════════════════════ */

    public static function partners(PDO $pdo, int $pid, int $uid): array
    {
        self::ensure();
        $lead = WorkProjects::role($pdo, $pid, $uid) === 'lead';
        $st = $pdo->prepare('SELECT * FROM work_project_partners WHERE project_id = ? ORDER BY name');
        $st->execute([$pid]);
        return array_map(static fn($r) => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'kind' => (string) $r['kind'],
            'kind_label' => self::PARTNER_KINDS[$r['kind']] ?? '', 'contribution' => (string) $r['contribution'], 'url' => (string) $r['url'],
            'may_edit' => $lead || (int) $r['added_by'] === $uid], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public static function savePartner(PDO $pdo, int $pid, int $uid, array $in): array
    {
        self::ensure();
        $p = WorkProjects::get($pdo, $pid);
        if (!$p) return self::no('not_found', 'That project no longer exists.');
        $me = WorkProjects::role($pdo, $pid, $uid);
        if ($me === '') return self::no('not_involved', 'Only people involved in this project can add who it works with.');
        if ($p['status'] === 'archived') return self::no('archived', 'This project is archived.');
        $cid = (int) ($in['partner_id'] ?? 0);
        if ($cid > 0) {
            $old = self::row($pdo, 'work_project_partners', $cid);
            if (!$old || (int) $old['project_id'] !== $pid) return self::no('not_found', 'That collaboration is not on this project.');
            if ($me !== 'lead' && (int) $old['added_by'] !== $uid) return self::no('not_yours', 'Only whoever added it, or a lead, can change it.');
        }
        [$v, $err] = self::partnerInput($in);
        if ($err !== null) return self::no('invalid', $err);
        if ($cid > 0) {
            $pdo->prepare('UPDATE work_project_partners SET name = ?, kind = ?, contribution = ?, url = ? WHERE id = ?')->execute([...array_values($v), $cid]);
            WorkProjects::audit('project_partner_edit', $pid, 'Changed the collaboration with ' . $v['name'] . ' on "' . $p['title'] . '"', $uid, AdminAudit::changes(array_intersect_key($old, $v), $v));
            return ['ok' => true, 'id' => $cid];
        }
        if (self::count($pdo, 'work_project_partners', $pid) >= self::PARTNERS_MAX) return self::no('full', 'This project lists ' . self::PARTNERS_MAX . ' collaborators, the most it holds.');
        $dup = $pdo->prepare('SELECT 1 FROM work_project_partners WHERE project_id = ? AND LOWER(name) = ?');
        $dup->execute([$pid, mb_strtolower($v['name'])]);
        if ($dup->fetchColumn()) return self::no('invalid', $v['name'] . ' is already listed on this project.');
        $pdo->prepare('INSERT INTO work_project_partners (project_id, name, kind, contribution, url, added_by, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$pid, ...array_values($v), $uid, gmdate('Y-m-d H:i:s')]);
        $id = (int) $pdo->lastInsertId();
        WorkProjects::audit('project_partner_add', $pid, 'Listed ' . $v['name'] . ' as working with "' . $p['title'] . '"', $uid);
        return ['ok' => true, 'id' => $id];
    }

    public static function removePartner(PDO $pdo, int $cid, int $uid): array
    {
        self::ensure();
        $c = self::row($pdo, 'work_project_partners', $cid);
        if (!$c) return self::no('not_found', 'That collaboration no longer exists.');
        if ((int) $c['added_by'] !== $uid && WorkProjects::role($pdo, (int) $c['project_id'], $uid) !== 'lead') return self::no('not_yours', 'Only whoever added it, or a lead, can remove it.');
        $pdo->prepare('DELETE FROM work_project_partners WHERE id = ?')->execute([$cid]);
        WorkProjects::audit('project_partner_remove', (int) $c['project_id'], 'Took ' . $c['name'] . ' off the collaborations', $uid);
        return ['ok' => true];
    }

    /* ══ Timeline and documentation (read-only) ═══════════════════════════ */

    /** @return list<array{date:string, kind:string, text:string}> newest first, at most $limit */
    public static function timeline(PDO $pdo, int $pid, int $limit = 100): array
    {
        self::ensure();
        $p = WorkProjects::get($pdo, $pid);
        if (!$p) return [];
        $t = [];
        if ($p['starts_on'] !== '') $t[] = ['date' => $p['starts_on'], 'kind' => 'start', 'text' => 'The project started'];
        elseif ($p['created_at'] !== '') $t[] = ['date' => substr((string) $p['created_at'], 0, 10), 'kind' => 'start', 'text' => 'The project was set up'];
        if ($p['ends_on'] !== '' && $p['status'] === 'completed') $t[] = ['date' => $p['ends_on'], 'kind' => 'end', 'text' => 'The project was completed'];
        foreach (self::events($pdo, $pid, 0) as $e) $t[] = ['date' => $e['on_date'], 'kind' => 'event', 'text' => $e['kind_label'] . ': ' . $e['title'] . ($e['place'] !== '' ? ', ' . $e['place'] : '') . ($e['attendance'] > 0 ? ' (' . number_format($e['attendance']) . ' came)' : '')];
        $q = static function (string $sql) use ($pdo, $pid): array { $s = $pdo->prepare($sql); $s->execute([$pid]); return $s->fetchAll(PDO::FETCH_ASSOC) ?: []; };
        foreach ($q("SELECT u.name, pp.role, pp.created_at FROM work_project_people pp JOIN lms_users u ON u.id = pp.user_id WHERE pp.project_id = ?") as $r)
            if ((string) $r['created_at'] !== '') $t[] = ['date' => substr((string) $r['created_at'], 0, 10), 'kind' => 'person', 'text' => $r['name'] . ($r['role'] === 'lead' ? ' joined as a lead' : ' joined')];
        foreach ($q('SELECT name, created_at FROM work_project_partners WHERE project_id = ?') as $r)
            $t[] = ['date' => substr((string) $r['created_at'], 0, 10), 'kind' => 'partner', 'text' => 'Began working with ' . $r['name']];
        foreach ($q('SELECT kind, caption, created_at FROM work_project_evidence WHERE project_id = ?') as $r)
            $t[] = ['date' => substr((string) $r['created_at'], 0, 10), 'kind' => 'evidence', 'text' => 'Added a ' . strtolower(WorkProjects::KINDS[$r['kind']] ?? 'file') . ($r['caption'] !== '' ? ': ' . $r['caption'] : '')];
        foreach ($q("SELECT title, period_on, created_at FROM work_project_reports WHERE project_id = ? AND status = 'published'") as $r)
            $t[] = ['date' => (string) ($r['period_on'] ?: substr((string) $r['created_at'], 0, 10)), 'kind' => 'report', 'text' => 'Report published: ' . $r['title']];
        $t = array_values(array_filter($t, static fn($e) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $e['date'])));
        usort($t, static fn($a, $b) => strcmp($b['date'], $a['date']));
        return array_slice($t, 0, $limit);
    }

    /** The documents and links among the evidence, and the published reports. */
    public static function documentation(PDO $pdo, int $pid): array
    {
        self::ensure();
        $out = [];
        $s = $pdo->prepare("SELECT id, kind, url, caption, created_at FROM work_project_evidence WHERE project_id = ? AND kind IN ('document', 'link') ORDER BY id DESC");
        $s->execute([$pid]);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[] = ['kind' => (string) $r['kind'], 'title' => (string) ($r['caption'] ?: ($r['kind'] === 'link' ? 'A link' : 'A document')),
            'url' => (string) $r['url'], 'date' => substr((string) $r['created_at'], 0, 10)];
        $s = $pdo->prepare("SELECT id, title, period_on, created_at FROM work_project_reports WHERE project_id = ? AND status = 'published' ORDER BY COALESCE(NULLIF(period_on, ''), created_at) DESC");
        $s->execute([$pid]);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[] = ['kind' => 'report', 'title' => (string) $r['title'], 'url' => '', 'report_id' => (int) $r['id'],
            'date' => (string) ($r['period_on'] ?: substr((string) $r['created_at'], 0, 10))];
        return $out;
    }

    /* ══ Inside ═══════════════════════════════════════════════════════════ */

    private static function dateOk(string $d): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
    }

    private static function row(PDO $pdo, string $table, int $id): ?array
    {
        $st = $pdo->prepare("SELECT * FROM $table WHERE id = ?");   // $table is one of this class's two, never input
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function count(PDO $pdo, string $table, int $pid): int
    {
        $st = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE project_id = ?");
        $st->execute([$pid]);
        return (int) $st->fetchColumn();
    }

    private static function no(string $code, string $error): array
    {
        return ['ok' => false, 'code' => $code, 'error' => $error];
    }
}
