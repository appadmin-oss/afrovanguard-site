<?php
declare(strict_types=1);

/**
 * lib/PublicProjects.php — the public, accountable record of the work under each initiative (ADR 0042).
 *
 * Afrovanguard's initiatives (Street-To-Stardom, Techome, MediaPro, KAP, Africa GATES, BEC,
 * Career Hub: lib/projects_content.php) are the umbrellas. The projects members run
 * (lib/WorkProjects.php) sit under them. This class decides what of a project the world sees.
 *
 *   publication   A lead asks ("Ask to publish this project"). Management staff publish it, or
 *                 send it back with a note. Never a project the staff member is on. A published
 *                 record can be withdrawn, with a reason. Every step is audited.
 *   what shows    Title, initiative, status, dates, place, summary, events, collaborators,
 *                 PUBLISHED reports, and only the photos and documents a lead has chosen to show.
 *                 A lead shows a photo only after confirming that everyone recognisable agreed;
 *                 a photo with a recognised child also needs the lead to confirm that child's
 *                 parent's or guardian's consent (children take part with it). Drafts, links'
 *                 owners and emails never show.
 *   people        Named when they have a public People page (children too: that page already
 *                 names them, with consent); everyone else is counted ("14 people took part").
 *
 * Read by projects/record.php, projects/feed.php, projects/partners/, projects/_detail.php
 * and lib/Gallery.php.
 */
final class PublicProjects
{
    public const STATES = ['asked' => 'Waiting for review', 'published' => 'Published', 'returned' => 'Sent back', 'withdrawn' => 'Withdrawn'];
    public const SUMMARY_MIN = 60;
    public const NOTE_MAX = 300;
    /** NGG runs under Street-To-Stardom (lib/projects_content.php); the rest are Afrovanguard-wide. */
    private const UNDER = ['ngg' => 'sts'];

    public static string $today = '';
    private static bool $ready = false;
    private static ?array $inits = null;

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        WorkProjects::ensure();
        require_once AV_ROOT . '/lib/Migrations.php';
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0027_public_project_records.main.sql');
        Migrations::runSql(Database::pdo(), AV_ROOT . '/db/migrations/0041_evidence_default.main.sql');
        try { if (!Database::columnExists('work_evidence_public', 'basis')) Database::pdo()->exec("ALTER TABLE work_evidence_public ADD COLUMN basis VARCHAR(10) NOT NULL DEFAULT ''"); } catch (Throwable $e) {}
    }

    /* ══ Initiatives ═════════════════════════════════════════════════════ */

    /**
     * The seven initiatives in the site's order, and one bucket for work across Afrovanguard.
     * @return array<string, array{slug:string, name:string, abbr:string, img:string, art:string, href:string, ext:bool, d:string, mail:string}>
     */
    public static function initiatives(): array
    {
        if (self::$inits !== null) return self::$inits;
        $all = (array) (@require AV_ROOT . '/lib/projects_content.php');
        $out = [];
        foreach ($all as $slug => $p) $out[(string) $slug] = ['slug' => (string) $slug, 'name' => (string) $p['name'], 'abbr' => (string) $p['abbr'],
            'img' => (string) $p['img'], 'art' => (string) ($p['art'] ?? $p['img']), 'href' => (string) $p['href'], 'ext' => (bool) $p['ext'], 'd' => (string) $p['d'], 'mail' => (string) ($p['mail'] ?? '')];
        $out['org'] = ['slug' => 'org', 'name' => 'Across Afrovanguard', 'abbr' => 'Afrovanguard', 'img' => '/Images/career1.png', 'art' => '/Images/career1.png', 'href' => '/projects/across/',
            'ext' => false, 'd' => 'Work for the organisation as a whole, and programmes that sit outside one expression.', 'mail' => 'info@afrovanguard.org.ng'];
        return self::$inits = $out;
    }

    /** The initiative a project's parent (a vol_projects id) belongs to. */
    public static function initiativeOf(int $parentId): string
    {
        if ($parentId <= 0 || !class_exists('VolunteerProjects')) return 'org';
        $row = VolunteerProjects::byId($parentId);
        $slug = (string) ($row['slug'] ?? '');
        $slug = self::UNDER[$slug] ?? $slug;
        return isset(self::initiatives()[$slug]) ? $slug : 'org';
    }

    /** vol_projects ids under an initiative. */
    private static function parentIds(string $initiative): array
    {
        if (!class_exists('VolunteerProjects')) return [];
        $ids = [];
        foreach (VolunteerProjects::projects(false) as $p) if (self::initiativeOf((int) $p['id']) === $initiative) $ids[] = (int) $p['id'];
        return $ids;
    }

    /* ══ Publication ═════════════════════════════════════════════════════ */

    public static function state(PDO $pdo, int $pid): array
    {
        self::ensure();
        $st = $pdo->prepare('SELECT * FROM work_project_public WHERE project_id = ?');
        $st->execute([$pid]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        return ['state' => (string) ($r['state'] ?? ''), 'label' => self::STATES[(string) ($r['state'] ?? '')] ?? 'Not public',
                'note' => (string) ($r['note'] ?? ''), 'decided_at' => (string) ($r['decided_at'] ?? ''), 'asked_at' => (string) ($r['asked_at'] ?? '')];
    }

    public static function isPublished(PDO $pdo, int $pid): bool { return self::state($pdo, $pid)['state'] === 'published'; }

    /**
     * What a public record needs, as a checklist the Studio shows ticked or not.
     * "Across Afrovanguard" (no parent) is a home of its own on the projects page, so it counts.
     * @return list<array{key:string, label:string, ok:bool, fix:string}>
     */
    public static function checklist(PDO $pdo, int $pid): array
    {
        $p = WorkProjects::get($pdo, $pid);
        if (!$p) return [];
        $n = static function (string $sql) use ($pdo, $pid): int { $s = $pdo->prepare($sql); $s->execute([$pid]); return (int) $s->fetchColumn(); };
        $done = $n('SELECT COUNT(*) FROM work_project_events WHERE project_id = ?') + $n("SELECT COUNT(*) FROM work_project_reports WHERE project_id = ? AND status = 'published'");
        return [
            ['key' => 'live', 'label' => 'Not archived', 'ok' => $p['status'] !== 'archived', 'fix' => 'An archived project cannot be published.'],
            ['key' => 'summary', 'label' => 'A summary of ' . self::SUMMARY_MIN . '+ characters', 'ok' => mb_strlen(trim((string) $p['summary'])) >= self::SUMMARY_MIN,
             'fix' => 'Write a summary of at least ' . self::SUMMARY_MIN . ' characters first: it opens the public record.'],
            ['key' => 'done', 'label' => 'An event or a published report', 'ok' => $done > 0,
             'fix' => 'Record at least one event or publish a report first, so the record shows what was done.'],
        ];
    }

    /** What is missing before a project can be published, or null. */
    public static function readiness(PDO $pdo, int $pid): ?string
    {
        $list = self::checklist($pdo, $pid);
        if (!$list) return 'That project no longer exists.';
        foreach ($list as $c) if (!$c['ok']) return $c['fix'];
        return null;
    }

    /** A lead asks for the project to be published. */
    public static function ask(PDO $pdo, int $pid, int $uid): array
    {
        self::ensure();
        if (WorkProjects::role($pdo, $pid, $uid) !== 'lead') return self::no('not_lead', 'Only a lead of this project can ask to publish it.');
        $cur = self::state($pdo, $pid)['state'];
        if ($cur === 'published') return ['ok' => true, 'unchanged' => true];
        if ($cur === 'asked') return ['ok' => true, 'unchanged' => true];
        if (($why = self::readiness($pdo, $pid)) !== null) return self::no('not_ready', $why);
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare('DELETE FROM work_project_public WHERE project_id = ?')->execute([$pid]);
        $pdo->prepare("INSERT INTO work_project_public (project_id, state, asked_by, asked_at) VALUES (?, 'asked', ?, ?)")->execute([$pid, $uid, $now]);
        WorkProjects::audit('project_publish_ask', $pid, 'Asked for the project to be published on the projects page', $uid);
        return ['ok' => true];
    }

    /** Is this staff member (by email) on the project? Then they may not decide it. */
    public static function own(PDO $pdo, int $pid, string $actorEmail): bool
    {
        $uid = class_exists('PersonRecord') ? PersonRecord::accountId($pdo, $actorEmail) : 0;
        return $uid > 0 && WorkProjects::role($pdo, $pid, $uid) !== '';
    }

    /** Part of the project and someone else could decide instead: the only Super Admin decides alone (ADR 0068). */
    public static function ownBlocks(PDO $pdo, int $pid, string $actorEmail): bool
    {
        return self::own($pdo, $pid, $actorEmail) && !AdminRoles::soleSuperadmin($actorEmail);
    }

    /** ownBlocks() at the moment of acting: when the only Super Admin goes ahead, the audit trail says so (ADR 0153). */
    public static function ownRefuses(PDO $pdo, int $pid, string $actorEmail, string $what): bool
    {
        return self::own($pdo, $pid, $actorEmail) && !AdminRoles::alone($actorEmail, 'projects', $what . ' on a project they are part of', 'project:' . $pid);
    }

    /**
     * Staff decide: 'publish', 'return' (send back, with a note) or 'withdraw' (take a published
     * record down, with a reason). Never on a project they are part of.
     */
    public static function decide(PDO $pdo, int $pid, string $verb, string $note, string $actor): array
    {
        self::ensure();
        $p = WorkProjects::get($pdo, $pid);
        if (!$p) return self::no('not_found', 'That project no longer exists.');
        if (self::ownRefuses($pdo, $pid, $actor, 'Decided (' . $verb . ')')) return self::no('own_record', 'You are part of this project, so another member of staff must decide it.');
        $note = trim(WorkProjects::clean($note));
        if (mb_strlen($note) > self::NOTE_MAX) return self::no('invalid', 'Keep the note under ' . self::NOTE_MAX . ' characters.');
        $cur = self::state($pdo, $pid)['state'];
        $now = gmdate('Y-m-d H:i:s');
        switch ($verb) {
            case 'publish':
                if ($cur === 'published') return ['ok' => true, 'unchanged' => true];
                if (($why = self::readiness($pdo, $pid)) !== null) return self::no('not_ready', $why);
                $next = 'published'; break;
            case 'return':
                if ($cur !== 'asked') return self::no('invalid', 'Only a project waiting for review can be sent back.');
                if (mb_strlen($note) < 5) return self::no('invalid', 'Say what the team should change before it is published.');
                $next = 'returned'; break;
            case 'withdraw':
                if ($cur !== 'published') return self::no('invalid', 'That project is not published.');
                if (mb_strlen($note) < 5) return self::no('invalid', 'Give the reason it comes down. The team sees it.');
                $next = 'withdrawn'; break;
            default: return self::no('invalid', 'Publish, send back or withdraw.');
        }
        if ($cur === '') $pdo->prepare('INSERT INTO work_project_public (project_id, state, decided_by, decided_at, note) VALUES (?,?,?,?,?)')->execute([$pid, $next, $actor, $now, $note]);
        else $pdo->prepare('UPDATE work_project_public SET state = ?, decided_by = ?, decided_at = ?, note = ? WHERE project_id = ?')->execute([$next, $actor, $now, $note, $pid]);
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('projects', 'project_' . $verb, 'project:' . $pid, ucfirst($verb) . ' "' . $p['title'] . '"' . ($note !== '' ? ': ' . $note : ''), null, $actor); } catch (Throwable $e) {}
        }
        if ($next === 'published') self::showByDefault($pdo, $pid, 0, $actor);
        self::tellLeads($pdo, $pid, (string) $p['title'], $next, $note);
        return ['ok' => true, 'state' => $next];
    }

    /** The Studio's tabs: 'draft' is every live project nobody has published or asked about yet. */
    public const TABS = ['draft' => 'Not public yet', 'asked' => 'Waiting for review', 'published' => 'Published', 'returned' => 'Sent back', 'withdrawn' => 'Withdrawn'];

    /** How many projects sit in each tab. @return array<string,int> */
    public static function tabCounts(PDO $pdo): array
    {
        self::ensure();
        $out = array_fill_keys(array_keys(self::TABS), 0);
        foreach ($pdo->query('SELECT x.state, COUNT(*) AS n FROM work_project_public x JOIN work_projects p ON p.id = x.project_id GROUP BY x.state')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r)
            if (isset($out[(string) $r['state']])) $out[(string) $r['state']] = (int) $r['n'];
        $out['draft'] = (int) $pdo->query("SELECT COUNT(*) FROM work_projects p LEFT JOIN work_project_public x ON x.project_id = p.id WHERE x.project_id IS NULL AND p.status <> 'archived'")->fetchColumn();
        return $out;
    }

    /** Projects for the Studio: one tab ('draft', a state, or 'all'), newest first. */
    public static function queue(PDO $pdo, string $state = 'asked'): array
    {
        self::ensure();
        if ($state === 'draft') {
            $st = $pdo->query("SELECT p.*, '' AS state, '' AS asked_at, '' AS decided_by, '' AS decided_at, '' AS note FROM work_projects p
                               LEFT JOIN work_project_public x ON x.project_id = p.id WHERE x.project_id IS NULL AND p.status <> 'archived' ORDER BY p.id DESC LIMIT 200");
        } else {
            $where = isset(self::STATES[$state]) ? 'WHERE x.state = ?' : '';
            $st = $pdo->prepare("SELECT p.*, x.state, x.asked_at, x.decided_by, x.decided_at, x.note FROM work_project_public x JOIN work_projects p ON p.id = x.project_id $where ORDER BY x.asked_at DESC, x.id DESC LIMIT 200");
            $st->execute($where ? [$state] : []);
        }
        $inits = self::initiatives();
        return array_map(static function ($r) use ($pdo, $inits) {
            $init = self::initiativeOf((int) $r['parent_id']);
            return ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'summary' => (string) $r['summary'], 'initiative' => $inits[$init]['name'],
                'state' => (string) $r['state'], 'state_label' => self::STATES[(string) $r['state']] ?? self::TABS['draft'], 'asked_at' => (string) $r['asked_at'],
                'decided_by' => (string) $r['decided_by'], 'decided_at' => (string) $r['decided_at'], 'note' => (string) $r['note'],
                'ready' => self::readiness($pdo, (int) $r['id']), 'checks' => self::checklist($pdo, (int) $r['id']),
                'type_label' => WorkProjects::TYPES[WorkProjects::typeOf($pdo, $r)] ?? '', 'url' => self::url((int) $r['id'], (string) $r['title']),
                'counts' => self::counts($pdo, (int) $r['id']),
                'starts_on' => (string) $r['starts_on'], 'ends_on' => (string) $r['ends_on'],
                'on_calendar' => class_exists('ProjectCalendar') && ProjectCalendar::isShown($pdo, (int) $r['id']),
                'cover_url' => class_exists('ProjectCalendar') ? ProjectCalendar::coverSet($pdo, (int) $r['id']) : ''];
        }, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /* ══ Evidence shown to the public ════════════════════════════════════ */

    /**
     * A lead shows or hides one photo, document or link on the public record. Showing a photo
     * needs the lead's word that everyone recognisable agreed. Children take part with their
     * parent's or guardian's consent, so a photo with a recognised child is shown too, but only
     * once the lead confirms that consent for this photo as well ($guardian), and the audit
     * trail records it.
     */
    public static function showEvidence(PDO $pdo, int $eid, int $uid, bool $show, bool $consent, bool $guardian = false): array
    {
        self::ensure();
        $e = WorkProjects::evidence($pdo, $eid);
        if (!$e) return self::no('not_found', 'That evidence no longer exists.');
        if (WorkProjects::role($pdo, (int) $e['project_id'], $uid) !== 'lead') return self::no('not_lead', 'Only a lead chooses what the public sees.');
        return self::setShown($pdo, $e, $uid, $show, $consent, $guardian);
    }

    /**
     * Staff show or hide evidence from the Studio (ProjectReview::showEvidence, which refuses
     * a project they are on). A project added from the Studio and published there has no lead
     * at the portal to choose its photos, so its evidence never reached the public record.
     * The same consent rules as a lead's.
     */
    public static function staffShowEvidence(PDO $pdo, array $e, int $staffUid, bool $show, bool $consent, bool $guardian): array
    {
        self::ensure();
        return self::setShown($pdo, $e, $staffUid, $show, $consent, $guardian);
    }

    private static function setShown(PDO $pdo, array $e, int $uid, bool $show, bool $consent, bool $guardian): array
    {
        $eid = (int) $e['id'];
        $pid = (int) $e['project_id'];
        if (!$show) {
            $pdo->prepare('DELETE FROM work_evidence_public WHERE evidence_id = ?')->execute([$eid]);
            $pdo->prepare('DELETE FROM work_evidence_hidden WHERE evidence_id = ?')->execute([$eid]);
            $pdo->prepare('INSERT INTO work_evidence_hidden (evidence_id, hidden_by, hidden_at) VALUES (?,?,?)')->execute([$eid, $uid, gmdate('Y-m-d H:i:s')]);
            WorkProjects::audit('evidence_hide_public', $pid, 'Took a ' . $e['kind'] . ' off the public record', $uid);
            return ['ok' => true, 'shown' => false];
        }
        if ($e['kind'] === 'photo' && !$consent) return self::no('no_consent', 'Confirm that everyone recognisable agreed to being shown, and a parent for any child.');
        $child = $e['kind'] === 'photo' && self::hasMinor($pdo, $eid);
        if ($child && !$guardian) return self::no('guardian_consent', 'A child is recognised in this photo. Confirm that their parent or guardian agreed to it being shown publicly.');
        $pdo->prepare('DELETE FROM work_evidence_public WHERE evidence_id = ?')->execute([$eid]);
        $pdo->prepare('DELETE FROM work_evidence_hidden WHERE evidence_id = ?')->execute([$eid]);
        $pdo->prepare('INSERT INTO work_evidence_public (evidence_id, shown_by, shown_at, basis) VALUES (?,?,?,?)')->execute([$eid, $uid, gmdate('Y-m-d H:i:s'), $child ? 'guardian' : 'consent']);
        WorkProjects::audit('evidence_show_public', $pid, 'Showed a ' . $e['kind'] . ' on the public record' . ($e['kind'] === 'photo' ? ($child ? ' (consent confirmed, and a parent\'s or guardian\'s for the child in it)' : ' (consent confirmed)') : ''), $uid);
        return ['ok' => true, 'shown' => true];
    }

    /**
     * Evidence shows on a published record by default (owner, 2026-12-19; ADR 0080): every
     * photo, document and link of the project goes on it, except
     *   - one somebody took off the public record (work_evidence_hidden): the default never
     *     brings it back;
     *   - a photo in which a child is recognised: that stays private until a lead or staff
     *     confirm their parent's or guardian's consent (showEvidence), as before.
     * Runs when a record is published, when evidence is added to a published record, and
     * once for every record published before (migration 0041). "basis" says how each went
     * on: 'default', 'consent' (confirmed for this photo) or 'guardian' (a child's parent too).
     * @return int how many were put on the record
     */
    public static function showByDefault(PDO $pdo, int $pid, int $uid, string $actor = ''): int
    {
        self::ensure();
        if (self::state($pdo, $pid)['state'] !== 'published') return 0;
        $st = $pdo->prepare('SELECT e.id, e.kind FROM work_project_evidence e
                             LEFT JOIN work_evidence_public x ON x.evidence_id = e.id LEFT JOIN work_evidence_hidden h ON h.evidence_id = e.id
                             WHERE e.project_id = ? AND x.id IS NULL AND h.id IS NULL ORDER BY e.id');
        $st->execute([$pid]);
        $ins = $pdo->prepare("INSERT INTO work_evidence_public (evidence_id, shown_by, shown_at, basis) VALUES (?,?,?,'default')");
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $e) {
            if ($e['kind'] === 'photo' && self::hasMinor($pdo, (int) $e['id'])) continue;
            $ins->execute([(int) $e['id'], $uid, gmdate('Y-m-d H:i:s')]);
            $n++;
        }
        if ($n > 0) {
            $prev = WorkProjects::$actor;
            if ($actor !== '') WorkProjects::$actor = $actor;
            WorkProjects::audit('evidence_show_default', $pid, 'Put ' . $n . ' piece(s) of evidence on the public record, as published records show their evidence by default', $uid);
            WorkProjects::$actor = $prev;
        }
        return $n;
    }

    /** Evidence ids shown on a project's public record. */
    public static function shownIds(PDO $pdo, int $pid): array
    {
        self::ensure();
        $st = $pdo->prepare('SELECT x.evidence_id FROM work_evidence_public x JOIN work_project_evidence e ON e.id = x.evidence_id WHERE e.project_id = ?');
        $st->execute([$pid]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    private static function hasMinor(PDO $pdo, int $eid): bool
    {
        if (!class_exists('FaceMatch')) return false;
        foreach (FaceMatch::faces($pdo, $eid) as $f) {
            if ((string) $f['status'] !== 'confirmed' || (int) $f['person_id'] <= 0) continue;
            if (FaceMatch::minor($pdo, (int) $f['person_id'], self::today())) return true;
        }
        return false;
    }

    /* ══ Reading, for the public ═════════════════════════════════════════ */

    /**
     * The default cover of a record with no photo of its own: its expression's cover art
     * (assets/img/expressions/art-<slug>-<width>.webp, ADR 0080), or '' when there is none
     * (Across Afrovanguard: the record hero keeps its plain texture).
     */
    public static function art(string $initiative, int $width = 960): string
    {
        $f = '/assets/img/expressions/art-' . preg_replace('/[^a-z0-9-]/', '', $initiative) . '-' . $width . '.webp';
        return is_file(AV_ROOT . $f) ? $f : '';
    }

    /**
     * The year a project ran, when that is all that is known: a record dated 1 January
     * to 31 December of one year (past work from the annual report, lib/PastWork.php)
     * shows as "2021", not as two exact dates nobody recorded. Otherwise ''.
     */
    public static function wholeYear(string $starts, string $ends): string
    {
        return preg_match('/^(\d{4})-01-01$/', $starts, $m) && $ends === $m[1] . '-12-31' ? $m[1] : '';
    }

    public static function url(int $id, string $title): string
    {
        $s = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-');
        return '/projects/record/' . $id . ($s !== '' ? '-' . substr($s, 0, 60) : '') . '/';
    }

    /** @return array{people:int, events:int, reached:int, reports:int, partners:int, photos:int, documents:int} */
    public static function counts(PDO $pdo, int $pid): array
    {
        $n = static function (string $sql) use ($pdo, $pid): int { $s = $pdo->prepare($sql); $s->execute([$pid]); return (int) $s->fetchColumn(); };
        return [
            'people' => $n('SELECT COUNT(*) FROM work_project_people WHERE project_id = ?'),
            'events' => $n('SELECT COUNT(*) FROM work_project_events WHERE project_id = ?'),
            'reached' => $n('SELECT COALESCE(SUM(attendance), 0) FROM work_project_events WHERE project_id = ?'),
            'reports' => $n("SELECT COUNT(*) FROM work_project_reports WHERE project_id = ? AND status = 'published'"),
            'partners' => $n('SELECT COUNT(*) FROM work_project_partners WHERE project_id = ?'),
            'photos' => $n("SELECT COUNT(*) FROM work_evidence_public x JOIN work_project_evidence e ON e.id = x.evidence_id WHERE e.project_id = ? AND e.kind = 'photo'"),
            'documents' => $n("SELECT COUNT(*) FROM work_evidence_public x JOIN work_project_evidence e ON e.id = x.evidence_id WHERE e.project_id = ? AND e.kind IN ('document', 'link')"),
        ];
    }

    /* ══ The projects directory, /projects/records/ (ADR 0078) ══════════════ */

    public const PER_PAGE = 24;
    /** The public word for the 'org' bucket in addresses: /projects/across/, ?expression=across. */
    public const ACROSS = 'across';

    /**
     * The directory's filters from a query string, each checked against what exists.
     * @return array{expression:string, year:string, status:string, q:string, sort:string, page:int}
     */
    public static function filters(array $get): array
    {
        /* A query string can carry arrays (?year[]=…): anything that is not a plain value is dropped. */
        $get = array_map(static fn($v) => is_scalar($v) ? (string) $v : '', $get);
        $x = strtolower(trim((string) ($get['expression'] ?? '')));
        if ($x === self::ACROSS) $x = 'org';
        if (!isset(self::initiatives()[$x])) $x = '';
        $y = (string) ($get['year'] ?? '');
        $st = (string) ($get['status'] ?? '');
        return [
            'expression' => $x,
            'year' => preg_match('/^(19|20)\d{2}$/', $y) ? $y : '',
            'status' => in_array($st, ['active', 'completed'], true) ? $st : '',
            'q' => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($get['q'] ?? '')) ?? ''), 0, 80),
            'sort' => ($get['sort'] ?? '') === 'old' ? 'old' : 'new',
            'page' => max(1, min(1000, (int) ($get['page'] ?? 1))),
        ];
    }

    /** The slug an address uses for an initiative: 'across' for the organisation-wide bucket. */
    public static function publicSlug(string $init): string { return $init === 'org' ? self::ACROSS : $init; }

    /** A directory link with these filters (empty ones left out). */
    public static function directoryUrl(array $f = []): string
    {
        $q = [];
        foreach (['expression', 'year', 'status', 'q'] as $k) if (($f[$k] ?? '') !== '') $q[$k] = $k === 'expression' ? self::publicSlug((string) $f[$k]) : (string) $f[$k];
        if (($f['sort'] ?? 'new') === 'old') $q['sort'] = 'old';
        if ((int) ($f['page'] ?? 1) > 1) $q['page'] = (int) $f['page'];
        return '/projects/records/' . ($q ? '?' . http_build_query($q) : '');
    }

    /**
     * One page of published projects matching the filters, and how many there are under each
     * choice (counted with the other filters applied), so an empty choice can say so.
     * Cards are built only for the page shown.
     *
     * @return array{cards:list<array>, total:int, page:int, pages:int, facets:array{expression:array<string,int>, year:array<string,int>, status:array<string,int>}}
     */
    public static function directory(PDO $pdo, array $f): array
    {
        self::ensure();
        $rows = $pdo->query("SELECT p.* FROM work_projects p JOIN work_project_public x ON x.project_id = p.id
                             WHERE x.state = 'published' AND p.status <> 'archived'
                             ORDER BY COALESCE(NULLIF(p.starts_on, ''), p.created_at) DESC, p.id DESC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $q = mb_strtolower((string) ($f['q'] ?? ''));
        $facts = [];
        foreach ($rows as $r) {
            $when = (string) ($r['starts_on'] !== '' ? $r['starts_on'] : $r['created_at']);
            $facts[] = ['r' => $r, 'expression' => self::initiativeOf((int) $r['parent_id']), 'year' => substr($when, 0, 4), 'status' => (string) $r['status'],
                'q' => $q === '' || str_contains(mb_strtolower($r['title'] . ' ' . $r['summary'] . ' ' . $r['location']), $q)];
        }
        $keep = static function (array $x, string $skip = '') use ($f): bool {
            if (!$x['q']) return false;
            foreach (['expression', 'year', 'status'] as $k) if ($k !== $skip && ($f[$k] ?? '') !== '' && $x[$k] !== $f[$k]) return false;
            return true;
        };
        $facets = ['expression' => [], 'year' => [], 'status' => []];
        foreach ($facts as $x) foreach (array_keys($facets) as $k) if ($keep($x, $k)) $facets[$k][$x[$k]] = ($facets[$k][$x[$k]] ?? 0) + 1;
        krsort($facets['year']);
        $hit = array_values(array_filter($facts, static fn($x) => $keep($x)));
        if (($f['sort'] ?? 'new') === 'old') $hit = array_reverse($hit);
        $total = count($hit);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, (int) ($f['page'] ?? 1)), $pages);
        $cards = [];
        foreach (array_slice($hit, ($page - 1) * self::PER_PAGE, self::PER_PAGE) as $x) $cards[] = self::card($pdo, $x['r'], $x['expression']);
        return ['cards' => $cards, 'total' => $total, 'page' => $page, 'pages' => $pages, 'facets' => $facets];
    }

    /** Up to $n other published projects under the same initiative, newest first: a record's "More from". */
    public static function related(PDO $pdo, int $pid, string $initiative, int $n = 3): array
    {
        $out = [];
        foreach (self::cards($pdo, $initiative, $n + 1) as $c) if ($c['id'] !== $pid && count($out) < $n) $out[] = $c;
        return $out;
    }

    /**
     * What site search reads (ADR 0078): every published project's title, summary,
     * place and expression, in one query, without the counts a card carries.
     */
    public static function searchable(PDO $pdo, int $limit = 300): array
    {
        self::ensure();
        $st = $pdo->prepare("SELECT p.id, p.title, p.summary, p.location, p.parent_id FROM work_projects p JOIN work_project_public x ON x.project_id = p.id
                             WHERE x.state = 'published' AND p.status <> 'archived' ORDER BY p.id DESC LIMIT " . max(1, min(1000, $limit)));
        $st->execute();
        $all = self::initiatives();
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $i = $all[self::initiativeOf((int) $r['parent_id'])];
            $out[] = ['title' => (string) $r['title'], 'url' => self::url((int) $r['id'], (string) $r['title']), 'summary' => (string) $r['summary'],
                'location' => (string) $r['location'], 'expression' => (string) $i['name'], 'abbr' => (string) $i['abbr']];
        }
        return $out;
    }

    /** Published projects, newest first; under one initiative when $initiative is given. */
    public static function cards(PDO $pdo, string $initiative = '', int $limit = 60): array
    {
        self::ensure();
        $rows = $pdo->query("SELECT p.* FROM work_projects p JOIN work_project_public x ON x.project_id = p.id
                             WHERE x.state = 'published' AND p.status <> 'archived'
                             ORDER BY COALESCE(NULLIF(p.starts_on, ''), p.created_at) DESC, p.id DESC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $r) {
            $init = self::initiativeOf((int) $r['parent_id']);
            if ($initiative !== '' && $init !== $initiative) continue;
            $out[] = self::card($pdo, $r, $init);
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    private static function card(PDO $pdo, array $r, string $init): array
    {
        $pid = (int) $r['id'];
        $i = self::initiatives()[$init];
        $cover = $pdo->prepare("SELECT e.url, e.caption FROM work_evidence_public x JOIN work_project_evidence e ON e.id = x.evidence_id WHERE e.project_id = ? AND e.kind = 'photo' ORDER BY e.id LIMIT 1");
        $cover->execute([$pid]);
        $c = $cover->fetch(PDO::FETCH_ASSOC) ?: null;
        $sum = trim((string) $r['summary']);
        return ['id' => $pid, 'title' => (string) $r['title'], 'url' => self::url($pid, (string) $r['title']),
            'excerpt' => mb_strlen($sum) > 180 ? rtrim(mb_substr($sum, 0, 177)) . '…' : $sum,
            'initiative' => ['slug' => $init, 'name' => $i['name'], 'abbr' => $i['abbr']],
            'status' => (string) $r['status'], 'status_label' => WorkProjects::STATUSES[(string) $r['status']] ?? '',
            'type_label' => WorkProjects::TYPES[WorkProjects::typeOf($pdo, $r)],
            'starts_on' => (string) $r['starts_on'], 'ends_on' => (string) $r['ends_on'], 'location' => (string) $r['location'],
            'cover' => $c ? ['url' => (string) $c['url'], 'caption' => (string) $c['caption']] : null,
            'counts' => self::counts($pdo, $pid), 'updated' => substr((string) $r['updated_at'], 0, 10)];
    }

    /**
     * A record card's picture (owner, 2026-12-19): its own first published photo, or, with none,
     * a made cover — its year and expression on one of six tones picked by its id — so no two
     * neighbouring records share a borrowed photograph. assets/site/records.js draws the same.
     */
    public static function coverHtml(array $c): string
    {
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $tag = '<span class="rc-tag rc-tag--' . $h((string) ($c['status'] ?? '')) . '"><i></i>' . $h((string) (($c['status_label'] ?? '') ?: 'On the record')) . '</span>';
        $url = (string) ($c['cover']['url'] ?? '');
        if ($url !== '') return '<div class="rc-pic"><img src="' . $h($url) . '" alt="" loading="lazy" decoding="async" />' . $tag . '</div>';
        return '<div class="rc-pic rc-made rc-made--t' . self::tone((int) ($c['id'] ?? 0)) . '">'
            . '<span class="rc-made-k" aria-hidden="true">' . $h((string) ($c['initiative']['abbr'] ?? '')) . '</span>'
            . '<span class="rc-made-y" aria-hidden="true">' . $h(self::years((string) ($c['starts_on'] ?? ''), (string) ($c['ends_on'] ?? ''))) . '</span>' . $tag . '</div>';
    }

    /** Which of the six made-cover tones a record wears: by id, so neighbours differ. */
    public static function tone(int $id): int
    {
        return (($id % 6) + 6) % 6;
    }

    /** "2019", or "2019–21" for a record that runs into another year; '' with no date. */
    public static function years(string $from, string $to): string
    {
        $a = preg_match('/^(\d{4})/', $from, $m) ? $m[1] : (preg_match('/^(\d{4})/', $to, $m) ? $m[1] : '');
        $b = preg_match('/^(\d{4})/', $to, $m) ? $m[1] : '';
        return $a !== '' && $b !== '' && $b > $a ? $a . '–' . substr($b, 2) : $a;
    }

    /** The whole public record, or null when it is not published. */
    public static function record(PDO $pdo, int $pid): ?array
    {
        self::ensure();
        $p = WorkProjects::get($pdo, $pid);
        if (!$p || $p['status'] === 'archived' || !self::isPublished($pdo, $pid)) return null;
        $init = self::initiativeOf((int) $p['parent_id']);
        $card = self::card($pdo, $p, $init);
        $state = self::state($pdo, $pid);
        $q = static function (string $sql) use ($pdo, $pid): array { $s = $pdo->prepare($sql); $s->execute([$pid]); return $s->fetchAll(PDO::FETCH_ASSOC) ?: []; };
        $events = array_map(static fn($e) => ['title' => (string) $e['title'], 'kind' => ProjectActivity::EVENT_KINDS[(string) $e['kind']] ?? 'Other',
            'date' => (string) $e['on_date'], 'place' => (string) $e['place'], 'summary' => (string) $e['summary'], 'attendance' => (int) $e['attendance']],
            $q('SELECT * FROM work_project_events WHERE project_id = ? ORDER BY on_date DESC, id DESC'));
        $partners = array_map(static fn($c) => ['name' => (string) $c['name'], 'kind' => ProjectActivity::PARTNER_KINDS[(string) $c['kind']] ?? '',
            'contribution' => (string) $c['contribution'], 'url' => preg_match('~^https://~i', (string) $c['url']) ? (string) $c['url'] : '',
            'logo' => PartnerLogos::url((string) $c['name'])],
            $q('SELECT * FROM work_project_partners WHERE project_id = ? ORDER BY id'));
        $reports = array_map(static fn($r) => ['id' => (int) $r['id'], 'title' => (string) $r['title'], 'body' => (string) $r['body'],
            'date' => (string) ($r['period_on'] ?: substr((string) $r['created_at'], 0, 10))],
            $q("SELECT * FROM work_project_reports WHERE project_id = ? AND status = 'published' ORDER BY COALESCE(NULLIF(period_on, ''), created_at) DESC"));
        $photos = []; $docs = [];
        foreach ($q('SELECT e.* FROM work_evidence_public x JOIN work_project_evidence e ON e.id = x.evidence_id WHERE e.project_id = ? ORDER BY e.id') as $e) {
            $url = (string) $e['url'];
            if (!preg_match('~^(https://|/)~', $url) || str_starts_with($url, '//')) continue;
            if ($e['kind'] === 'photo') $photos[] = ['url' => $url, 'caption' => (string) $e['caption'], 'date' => substr((string) $e['created_at'], 0, 10)];
            else $docs[] = ['kind' => $e['kind'] === 'link' ? 'Link' : 'PDF', 'url' => $url, 'title' => (string) ($e['caption'] ?: ($e['kind'] === 'link' ? 'A link' : 'A document'))];
        }
        [$named, $total] = self::people($pdo, $pid);
        return $card + ['summary' => (string) $p['summary'], 'events' => $events, 'partners' => $partners, 'reports' => $reports,
            'photos' => $photos, 'documents' => $docs, 'people' => $named, 'people_total' => $total,
            'timeline' => self::timeline($p, $events, $partners, $reports, $photos),
            'opened' => substr((string) $p['created_at'], 0, 10), 'published' => substr($state['decided_at'], 0, 10),
            'changes' => self::changes($pid), 'initiative_info' => self::initiatives()[$init]];
    }

    /**
     * The people shown by name: those with a public People page, children included (they take
     * part with their parent's or guardian's consent, and their People page already names them).
     * Everyone else is counted.
     * @return array{0: list<array{name:string, role:string, url:string}>, 1:int}
     */
    public static function people(PDO $pdo, int $pid): array
    {
        $st = $pdo->prepare('SELECT pp.user_id, pp.role, u.email FROM work_project_people pp JOIN lms_users u ON u.id = pp.user_id WHERE pp.project_id = ? ORDER BY CASE pp.role WHEN \'lead\' THEN 0 ELSE 1 END, u.name');
        $st->execute([$pid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (!function_exists('av_team_listable')) require_once AV_ROOT . '/lib/people.php';
        $named = [];
        $tm = Database::tableExists('team') ? $pdo->prepare('SELECT * FROM team WHERE LOWER(email) = ? AND active = 1 LIMIT 1') : null;
        foreach ($rows as $r) {
            if (!$tm) break;
            $tm->execute([strtolower(trim((string) $r['email']))]);
            $m = $tm->fetch(PDO::FETCH_ASSOC);
            if (!$m || !av_team_listable($m)) continue;
            $named[] = ['name' => (string) $m['name'], 'role' => WorkProjects::ROLES[(string) $r['role']] ?? '', 'url' => av_person_url($m)];
        }
        return [$named, count($rows)];
    }

    /** The public timeline: only what the public record holds. Never who joined unless named. */
    private static function timeline(array $p, array $events, array $partners, array $reports, array $photos): array
    {
        $t = [];
        /* A record known only by its year has no start or end day to put on a timeline. */
        $exact = self::wholeYear((string) $p['starts_on'], (string) $p['ends_on']) === '';
        if ($exact && $p['starts_on'] !== '') $t[] = ['date' => $p['starts_on'], 'kind' => 'start', 'text' => 'The project started'];
        if ($exact && $p['ends_on'] !== '' && $p['status'] === 'completed') $t[] = ['date' => $p['ends_on'], 'kind' => 'end', 'text' => 'The project was completed'];
        foreach ($events as $e) $t[] = ['date' => $e['date'], 'kind' => 'event', 'text' => ($e['kind'] !== 'Other' ? $e['kind'] . ': ' : '') . $e['title'] . ($e['place'] !== '' ? ', ' . $e['place'] : '') . ($e['attendance'] > 0 ? ' (' . number_format($e['attendance']) . ' came)' : '')];
        foreach ($reports as $r) $t[] = ['date' => $r['date'], 'kind' => 'report', 'text' => 'Report published: ' . $r['title']];
        $byDay = [];
        foreach ($photos as $ph) $byDay[$ph['date']] = ($byDay[$ph['date']] ?? 0) + 1;
        foreach ($byDay as $d => $n) $t[] = ['date' => $d, 'kind' => 'photo', 'text' => $n === 1 ? 'A photo was added' : $n . ' photos were added'];
        $t = array_values(array_filter($t, static fn($e) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $e['date'])));
        usort($t, static fn($a, $b) => strcmp($b['date'], $a['date']));
        return $t;
    }

    /** How many changes the audit trail holds for this project: the record is open to scrutiny. */
    private static function changes(int $pid): int
    {
        if (!Database::tableExists('lms_audit')) return 0;
        try {
            $st = Database::pdo()->prepare("SELECT COUNT(*) FROM lms_audit WHERE target = ?");
            $st->execute(['project:' . $pid]);
            return (int) $st->fetchColumn();
        } catch (Throwable $e) { return 0; }
    }

    /**
     * Totals across the published record: for /projects/, an initiative's page and the partner page.
     * @return array{projects:int, completed:int, events:int, reached:int, reports:int, partners:int, people:int, photos:int}
     */
    public static function ledger(PDO $pdo, string $initiative = ''): array
    {
        $t = ['projects' => 0, 'completed' => 0, 'events' => 0, 'reached' => 0, 'reports' => 0, 'partners' => 0, 'people' => 0, 'photos' => 0];
        foreach (self::cards($pdo, $initiative, 10000) as $c) {
            $t['projects']++;
            if ($c['status'] === 'completed') $t['completed']++;
            foreach (['events', 'reached', 'reports', 'partners', 'people', 'photos'] as $k) $t[$k] += $c['counts'][$k];
        }
        return $t;
    }

    /** Per initiative: its totals and its latest three projects. */
    public static function byInitiative(PDO $pdo): array
    {
        $cards = self::cards($pdo, '', 10000);
        $out = [];
        foreach (self::initiatives() as $slug => $i) {
            $mine = array_values(array_filter($cards, static fn($c) => $c['initiative']['slug'] === $slug));
            $tot = ['projects' => count($mine), 'events' => 0, 'reached' => 0, 'reports' => 0];
            foreach ($mine as $c) foreach (['events', 'reached', 'reports'] as $k) $tot[$k] += $c['counts'][$k];
            $out[$slug] = ['initiative' => $i, 'totals' => $tot, 'latest' => array_slice($mine, 0, 3)];
        }
        return $out;
    }

    /** Organisations and communities that worked on published projects, once each. */
    public static function partnersAll(PDO $pdo, string $initiative = ''): array
    {
        self::ensure();
        $rows = $pdo->query("SELECT c.name, c.kind, c.url, c.contribution, p.id AS pid, p.title, p.parent_id FROM work_project_partners c JOIN work_projects p ON p.id = c.project_id
                             JOIN work_project_public x ON x.project_id = p.id WHERE x.state = 'published' AND p.status <> 'archived' ORDER BY c.name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $r) {
            /* Only what is on a published record: a partner is listed for an initiative because a
               project under it, checked and published, names them. */
            if ($initiative !== '' && self::initiativeOf((int) $r['parent_id']) !== $initiative) continue;
            $k = self::partnerKey((string) $r['name']);
            if ($k === '') continue;
            $out[$k] ??= ['name' => trim((string) $r['name']), 'kind' => ProjectActivity::PARTNER_KINDS[(string) $r['kind']] ?? '', 'kind_key' => (string) $r['kind'],
                'url' => preg_match('~^https://~i', (string) $r['url']) ? (string) $r['url'] : '', 'contribution' => '', 'projects' => []];
            if ($out[$k]['contribution'] === '' && trim((string) $r['contribution']) !== '') $out[$k]['contribution'] = trim((string) $r['contribution']);
            $out[$k]['projects'][] = ['title' => (string) $r['title'], 'url' => self::url((int) $r['pid'], (string) $r['title']), 'initiative' => self::initiativeOf((int) $r['parent_id'])];
        }
        /* Who worked on most first, then by name. */
        uasort($out, static fn($a, $b) => [count($b['projects']), $a['name']] <=> [count($a['projects']), $b['name']]);
        return array_values($out);
    }

    /** How a partner's name is matched across records and the People page: case, accents and spacing folded. */
    public static function partnerKey(string $name): string
    {
        $s = mb_strtolower(trim($name));
        if (class_exists('Normalizer')) { $n = Normalizer::normalize($s, Normalizer::FORM_D); if (is_string($n)) $s = (string) preg_replace('/\p{Mn}+/u', '', $n); }
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /**
     * The published projects a person partnered on, by name: partner rows of any kind whose name
     * is theirs. For the People page's Partners (past members). @return list<array{title:string,url:string,initiative:string}>
     */
    public static function partneredBy(PDO $pdo, string $name): array
    {
        if (self::$partnerIndex === null) { self::$partnerIndex = []; foreach (self::partnersAll($pdo) as $p) self::$partnerIndex[self::partnerKey($p['name'])] = $p['projects']; }
        return self::$partnerIndex[self::partnerKey($name)] ?? [];
    }
    /** Read once per request; a test that adds partner rows calls this to read again. */
    public static function forgetPartners(): void { self::$partnerIndex = null; }
    private static ?array $partnerIndex = null;

    /* ══ Inside ══════════════════════════════════════════════════════════ */

    private static function today(): string { return self::$today !== '' ? self::$today : gmdate('Y-m-d'); }

    private static function tellLeads(PDO $pdo, int $pid, string $title, string $state, string $note): void
    {
        if (!class_exists('Mailer')) return;
        $words = ['published' => 'is now on the projects page', 'returned' => 'was sent back before publishing', 'withdrawn' => 'was taken off the projects page'][$state] ?? '';
        if ($words === '') return;
        $st = $pdo->prepare("SELECT u.email, u.name FROM work_project_people pp JOIN lms_users u ON u.id = pp.user_id WHERE pp.project_id = ? AND pp.role = 'lead'");
        $st->execute([$pid]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $l) {
            $html = '<p>Hello ' . htmlspecialchars((string) $l['name'], ENT_QUOTES, 'UTF-8') . ',</p><p>"' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '" ' . $words . '.</p>'
                  . ($note !== '' ? '<p>' . htmlspecialchars($note, ENT_QUOTES, 'UTF-8') . '</p>' : '')
                  . ($state === 'published' ? '<p><a href="' . htmlspecialchars(rtrim((string) (defined('SITE_URL') ? SITE_URL : 'https://afrovanguard.org.ng'), '/') . self::url($pid, $title), ENT_QUOTES, 'UTF-8') . '">See the public record</a></p>' : '');
            try { Mailer::send((string) $l['email'], 'Your project "' . mb_substr($title, 0, 60) . '" ' . $words, $html); } catch (Throwable $e) {}
        }
    }

    private static function no(string $code, string $error): array { return ['ok' => false, 'code' => $code, 'error' => $error]; }
}
