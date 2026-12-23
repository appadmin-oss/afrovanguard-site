<?php
/**
 * lib/PersonRecord.php — what a person on the People page has done, read live from
 * the records the site already keeps, so a profile fills itself in (ADR 0023).
 *
 * It owns no table and writes nothing. A team row is matched to an account by its
 * email (the same join the directory sync uses), and each source is read only if
 * its table exists on this install; a missing table is simply an empty part.
 *
 * What a profile shows, as the owner set it:
 *   - the bio (theirs; when blank, one plain sentence made from the facts below);
 *   - member since: the join date staff recorded; without one, the earliest of
 *     their account, their directory row and their first project or team;
 *   - tasks completed: tasks given to them (or theirs to do) and marked done;
 *   - projects executed: goals that are finished, as LED (they set it), SOLO
 *     (they set it and did every finished task on it themselves) or
 *     COLLABORATIVE (they finished tasks on a goal somebody else set);
 *   - then a short timeline: projects and teams joined, certificates,
 *     Volunteer of the Month and Diary entries under their name.
 *
 * Counts only. Goal and task titles are internal and never shown. A person can
 * hide their activity from their profile in the portal (team.activity_hidden,
 * through portal/people-listing.php). Nobody under 18 shows tasks, projects, teams or
 * certificates, whatever the setting; age comes from minorFor(), which reads the
 * account's birth year and NGV records, not only the directory's "MM-DD".
 */
declare(strict_types=1);

final class PersonRecord
{
    /**
     * @param array $m  a member dict (av_team_member_dict) plus 'votm_month', 'activity_hidden', 'created_at' if known
     * @return array{uid:int, shown:bool, minor:bool, since:string, tasks:int, executed:array, timeline:array, summary:string,
     *                projects:array, teams:array, certs:array, writing:array, votm:?array}
     */
    public static function forMember(PDO $pdo, array $m, ?string $today = null): array
    {
        $today = $today ?: gmdate('Y-m-d');
        $uid   = self::accountId($pdo, (string) ($m['email'] ?? ''));
        $minor = self::minorFor($pdo, $m, $uid, $today);
        $shown = empty($m['activity_hidden']);
        $work  = $shown && !$minor && $uid > 0;

        $since    = self::memberSince($pdo, $uid, (string) ($m['created_at'] ?? ''));
        /* Only the year is known when it comes from their printed ID alone: the page shows no month then. */
        $jn = $uid && class_exists('MemberRoster') ? MemberRoster::joined($uid) : null;
        $sinceExact = !($jn && $jn['source'] === 'id' && !$jn['exact'] && $since === $jn['date']);
        $tasks    = $work ? self::tasksDone($pdo, $uid) : 0;
        /* Meetings counted only when they joined before the start (MeetingDiary on_time and counted). */
        $meetings = $work ? self::meetingsAttended($pdo, $uid) : 0;
        $executed = $work ? self::executed($pdo, $uid) : ['led' => 0, 'solo' => 0, 'collab' => 0, 'total' => 0];
        $projects = $work ? self::projects($pdo, $uid) : [];
        $teams    = $work ? self::teams($pdo, $uid) : [];
        /* Work projects members are tagged into (lib/WorkProjects.php): published ones only, since
           this record is what visitors read; archived ones never show. */
        $involved = $work && class_exists('WorkProjects') ? WorkProjects::involvedFor($pdo, $uid, true) : [];
        $certs    = $work ? self::certificates($pdo, $uid) : [];
        /* Quarterly commitment certificates (lib/MeetingDiary.php, ADR 0032): CPI 500+ in a quarter. */
        $commit   = $work && class_exists('MeetingDiary') ? MeetingDiary::certificatesFor($uid) : [];
        $writing  = $shown ? self::writing($pdo, (string) ($m['name'] ?? '')) : [];
        $votm     = self::votm((string) ($m['votm_month'] ?? ''), $today);

        /* Never a "member since" later than what the page itself shows they did as a
           member: Volunteer of the Month in November 2017 beside "Member since 2026"
           (an account made long after they joined, no date recorded, no ID read).
           A date staff recorded stands; otherwise the earliest dated fact wins, by year (ADR 0103). */
        $evidence = [];
        if ($votm) $evidence[] = (string) $votm['date'];
        foreach ([$projects, $teams] as $list) foreach ($list as $x) $evidence[] = (string) ($x['since'] ?? '');
        foreach ($involved as $x) $evidence[] = (string) ($x['date'] ?? '');
        foreach ($certs as $x) $evidence[] = (string) ($x['date'] ?? '');
        foreach ($commit as $x) $evidence[] = (string) ($x['issued_at'] ?? '');
        $evidence = array_filter(array_map(static fn($d) => substr($d, 0, 10), $evidence), static fn($d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && $d <= $today);
        if ($evidence && !($jn && $jn['source'] === 'recorded')) {
            $first = min($evidence);
            if ($since === '' || $first < $since) { $since = $first; $sinceExact = false; }
        }

        $t = [];
        foreach ($projects as $p) if ($p['since'] !== '') $t[] = ['date' => $p['since'], 'kind' => 'project', 'text' => 'Joined ' . $p['name'], 'url' => $p['url']];
        foreach ($teams as $tm) if ($tm['since'] !== '') $t[] = ['date' => $tm['since'], 'kind' => 'team', 'text' => ($tm['lead'] ? 'Leads ' : 'Joined ') . $tm['name'], 'url' => ''];
        foreach ($involved as $iv) if ($iv['date'] !== '') $t[] = ['date' => $iv['date'], 'kind' => 'work', 'text' => ($iv['role'] === 'Lead' ? 'Led ' : 'Took part in ') . $iv['title'], 'url' => $iv['url'] ?? ''];
        foreach ($certs as $c) $t[] = ['date' => $c['date'], 'kind' => 'certificate', 'text' => 'Earned the ' . $c['course'] . ' certificate', 'url' => $c['verify']];
        foreach ($commit as $c) $t[] = ['date' => $c['issued_at'], 'kind' => 'certificate', 'text' => 'Earned the ' . str_replace('-', ' ', $c['quarter']) . ' commitment certificate (CPI ' . $c['cpi'] . ', ' . ucfirst($c['tier']) . ')',
            'url' => '/certificates/commitment.php?serial=' . rawurlencode($c['serial'])];
        if ($votm) $t[] = ['date' => $votm['date'], 'kind' => 'votm', 'text' => 'Volunteer of the Month, ' . $votm['label'], 'url' => ''];
        foreach ($writing as $w) $t[] = ['date' => $w['date'], 'kind' => 'writing', 'text' => 'Wrote “' . $w['title'] . '” in the Diary', 'url' => $w['url']];
        $t = array_values(array_filter($t, fn($e) => preg_match('/^\d{4}-\d{2}-\d{2}/', $e['date']) && substr($e['date'], 0, 10) <= $today));
        usort($t, fn($a, $b) => strcmp($b['date'], $a['date']));
        $t = array_slice($t, 0, 10);

        return [
            'uid' => $uid, 'shown' => $shown, 'minor' => $minor,
            'since' => $since, 'since_exact' => $sinceExact, 'tasks' => $tasks, 'meetings' => $meetings, 'executed' => $executed, 'timeline' => $t,
            /* The detail behind the timeline, for the impact record (lib/PersonImpact.php). */
            'projects' => $projects, 'involved' => $involved, 'teams' => $teams, 'certs' => $certs, 'commit' => $commit, 'writing' => $writing, 'votm' => $votm,
            'summary' => self::summary((string) ($m['name'] ?? ''), function_exists('av_person_role_line') ? av_person_role_line($m) : (string) ($m['role'] ?? ''),
                                       self::where($m), array_column($projects, 'name')),
        ];
    }

    /**
     * One plain sentence for a profile with no bio: the post they hold, where, and the
     * projects they serve in. The counts are not repeated here; the record shows them.
     */
    public static function summary(string $name, string $role, string $where, array $projectNames): string
    {
        $first = trim((string) (preg_split('/\s+/u', trim($name))[0] ?? ''));
        if ($first === '' || trim($role) === '') return '';
        $names = array_slice(array_values(array_filter($projectNames, fn($n) => $n !== '' && stripos($where, $n) === false)), 0, 2);
        return $first . ' serves as ' . $role . ($where !== '' ? ' in ' . $where : '')
             . ($names ? ', and works across ' . self::andList($names) : '') . '.';
    }

    /** "YYYY-MM-DD": the earliest of the account's creation, the directory row's, and the first project or team joined. */
    public static function memberSince(PDO $pdo, int $uid, string $teamCreated): string
    {
        /* When they joined, as every other screen has it (MemberRoster::joined): the date
           staff recorded, else the year in their printed ID. Without either, the earliest evidence. */
        if ($uid && class_exists('MemberRoster')) { $j = MemberRoster::joined($uid); if (in_array($j['source'], ['recorded', 'id'], true)) return $j['date']; }
        $c = [];
        /* The earliest evidence counts: a project or team joined before the account
           was made (records moved in from the old tools) still says when they began. */
        if ($uid && Database::tableExists('vol_assignments')) { $r = self::rows($pdo, "SELECT MIN(since) d FROM vol_assignments WHERE user_id = ? AND since <> ''", [$uid]); $d = (string) ($r[0]['d'] ?? ''); if (preg_match('/^\d{4}-\d{2}-\d{2}/', $d)) $c[] = substr($d, 0, 10); }
        if ($uid && Database::tableExists('vol_team_members')) { $r = self::rows($pdo, "SELECT MIN(joined_at) d FROM vol_team_members WHERE user_id = ? AND joined_at <> ''", [$uid]); $d = (string) ($r[0]['d'] ?? ''); if (preg_match('/^\d{4}-\d{2}-\d{2}/', $d)) $c[] = substr($d, 0, 10); }
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $teamCreated)) $c[] = substr($teamCreated, 0, 10);
        if ($uid) { $r = self::rows($pdo, 'SELECT created_at FROM lms_users WHERE id = ?', [$uid]); $d = (string) ($r[0]['created_at'] ?? ''); if (preg_match('/^\d{4}-\d{2}-\d{2}/', $d)) $c[] = substr($d, 0, 10); }
        return $c ? min($c) : '';
    }

    /** Tasks finished: given to them, or theirs with nobody else assigned. */
    public static function tasksDone(PDO $pdo, int $uid): int
    {
        if (!Database::tableExists('collab_tasks')) return 0;
        $r = self::rows($pdo, 'SELECT COUNT(*) n FROM collab_tasks WHERE done = 1 AND (assignee_id = ? OR (assignee_id = 0 AND creator_id = ?))', [$uid, $uid]);
        return (int) ($r[0]['n'] ?? 0);
    }

    /**
     * Meetings attended, counting only the ones they joined before the start: the same
     * rule as the quarterly commitment (MeetingDiary: on_time, and counted, so recorded
     * by somebody else). A late arrival is kept in the diary but never counted here.
     */
    public static function meetingsAttended(PDO $pdo, int $uid): int
    {
        if ($uid <= 0 || !Database::tableExists('meeting_diary_attendance')) return 0;
        $r = self::rows($pdo, 'SELECT COUNT(DISTINCT diary_id) n FROM meeting_diary_attendance WHERE member_id = ? AND on_time = 1 AND counted = 1', [$uid]);
        return (int) ($r[0]['n'] ?? 0);
    }

    /**
     * Finished goals (closed, or at 100%) this person took part in, by how:
     * led (they set it, others finished tasks on it), solo (they set it and every
     * finished task on it was theirs, or it had none), collaborative (somebody
     * else set it and they finished at least one task on it).
     * @return array{led:int, solo:int, collab:int, total:int}
     */
    public static function executed(PDO $pdo, int $uid): array
    {
        $out = ['led' => 0, 'solo' => 0, 'collab' => 0, 'total' => 0];
        if (!Database::tableExists('team_goals')) return $out;
        $hasTasks = Database::tableExists('collab_tasks') && Database::columnExists('collab_tasks', 'goal_id');
        /* CAST on the bound side: PDO binds as text, and SQLite never finds a computed
           integer equal to text ('1' <> 1), so every goal read as shared. */
        $doer = 'CASE WHEN t.assignee_id > 0 THEN t.assignee_id ELSE t.creator_id END';
        foreach (self::rows($pdo, 'SELECT id FROM team_goals WHERE author_id = ? AND (closed = 1 OR progress >= 100)', [$uid]) as $g) {
            $others = 0;
            if ($hasTasks) { $r = self::rows($pdo, "SELECT COUNT(*) n FROM collab_tasks t WHERE t.goal_id = ? AND t.done = 1 AND $doer <> CAST(? AS INTEGER)", [(int) $g['id'], $uid]); $others = (int) ($r[0]['n'] ?? 0); }
            $out[$others > 0 ? 'led' : 'solo']++;
        }
        if ($hasTasks) {
            $r = self::rows($pdo, "SELECT COUNT(DISTINCT g.id) n FROM team_goals g JOIN collab_tasks t ON t.goal_id = g.id
                                   WHERE g.author_id <> ? AND (g.closed = 1 OR g.progress >= 100) AND t.done = 1 AND $doer = CAST(? AS INTEGER)", [$uid, $uid]);
            $out['collab'] = (int) ($r[0]['n'] ?? 0);
        }
        $out['total'] = $out['led'] + $out['solo'] + $out['collab'];
        return $out;
    }

    /* ── Sources ─────────────────────────────────────────────────────── */

    public static function accountId(PDO $pdo, string $email): int
    {
        $email = strtolower(trim($email));
        if ($email === '' || !Database::tableExists('lms_users')) return 0;
        try {
            $st = $pdo->prepare('SELECT id FROM lms_users WHERE LOWER(email) = ? LIMIT 1');
            $st->execute([$email]);
            return (int) ($st->fetchColumn() ?: 0);
        } catch (Throwable $e) { return 0; }
    }

    /**
     * Is this person under 18, on anything the site knows? The directory keeps a birthday
     * as "MM-DD" (av_team_save), so its year is rarely there; the year lives on the account
     * (lms_users.birth_year, lib/Birthdays.php) and on NGV records (an application's date
     * of birth or typed age, an intake flagged minor). Any one source saying "under 18" is
     * enough. When none gives a year the person is treated as an adult, as before.
     */
    public static function minorFor(PDO $pdo, array $m, int $uid, string $today): bool
    {
        if (self::isMinor((string) ($m['birthday'] ?? ''), $today)) return true;
        if ($uid > 0 && Database::columnExists('lms_users', 'birth_year')) {
            $r = self::rows($pdo, 'SELECT birthday, birth_year FROM lms_users WHERE id = ?', [$uid])[0] ?? null;
            if ($r && (int) $r['birth_year'] > 0) {
                $md = preg_match('/^\d{2}-\d{2}$/', (string) $r['birthday']) ? (string) $r['birthday'] : '12-31';
                if (self::isMinor(sprintf('%04d-%s', (int) $r['birth_year'], $md), $today)) return true;
            }
        }
        $email = strtolower(trim((string) ($m['email'] ?? '')));
        if ($email === '') return false;
        /* NGV applications are in the NGV database, which may be a separate one (NgvDb). */
        $apps = [];
        if (class_exists('NgvDb')) {
            try { $apps = self::rows(NgvDb::pdo(), 'SELECT dob, age, created_at FROM ngv_applications WHERE LOWER(email) = ?', [$email]); }
            catch (Throwable $e) { $apps = []; }
        }
        foreach ($apps as $a) {
            if (self::isMinor((string) ($a['dob'] ?? ''), $today)) return true;
            /* An age typed on an older application: add the years since it was made. */
            if (preg_match('/^\s*(\d{1,3})\s*$/', (string) $a['age'], $g) && preg_match('/^(\d{4})-(\d{2}-\d{2})/', (string) $a['created_at'], $c)) {
                $years = (int) substr($today, 0, 4) - (int) $c[1] - (substr($today, 5, 5) < $c[2] ? 1 : 0);
                if ((int) $g[1] + max(0, $years) < 18) return true;
            }
        }
        if (Database::tableExists('ngv_intake') && Database::columnExists('ngv_intake', 'minor')) {
            $r = self::rows($pdo, 'SELECT received_at FROM ngv_intake WHERE LOWER(email) = ? AND minor = 1', [$email]);
            /* Flagged minor with no date of birth: count it for three years from when it arrived. */
            foreach ($r as $i) if ((string) $i['received_at'] === '' || substr((string) $i['received_at'], 0, 10) > date('Y-m-d', strtotime($today . ' -3 years'))) return true;
        }
        return false;
    }

    public static function isMinor(string $birthday, string $today): bool
    {
        /* A birthday with a year. "MM-DD" alone says nothing about age. */
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $birthday, $b)) return false;
        $age = (int) substr($today, 0, 4) - (int) $b[1] - (substr($today, 5, 5) < $b[2] . '-' . $b[3] ? 1 : 0);
        return $age < 18;
    }

    private static function rows(PDO $pdo, string $sql, array $args): array
    {
        try { $st = $pdo->prepare($sql); $st->execute($args); return $st->fetchAll(PDO::FETCH_ASSOC) ?: []; }
        catch (Throwable $e) { return []; }
    }

    private static function projects(PDO $pdo, int $uid): array
    {
        if (!Database::tableExists('vol_assignments') || !Database::tableExists('vol_projects')) return [];
        $out = [];
        foreach (self::rows($pdo, "SELECT p.name, p.url, a.since FROM vol_assignments a JOIN vol_projects p ON p.id = a.project_id
                                  WHERE a.user_id = ? AND a.status = 'active' AND p.active = 1 ORDER BY a.since ASC", [$uid]) as $r) {
            $url = (string) $r['url'];
            $out[] = ['name' => (string) $r['name'], 'url' => preg_match('~^/[^/]~', $url) ? $url : '', 'since' => substr((string) $r['since'], 0, 10)];
        }
        return $out;
    }

    private static function teams(PDO $pdo, int $uid): array
    {
        if (!Database::tableExists('vol_team_members') || !Database::tableExists('vol_teams')) return [];
        $out = [];
        foreach (self::rows($pdo, 'SELECT t.name, m.role, m.joined_at FROM vol_team_members m JOIN vol_teams t ON t.id = m.team_id
                                  WHERE m.user_id = ? AND t.archived = 0 ORDER BY m.joined_at ASC', [$uid]) as $r) {
            $out[] = ['name' => (string) $r['name'], 'lead' => (string) $r['role'] === 'lead', 'since' => substr((string) $r['joined_at'], 0, 10)];
        }
        return $out;
    }

    private static function certificates(PDO $pdo, int $uid): array
    {
        if (!Database::tableExists('certificates') || !Database::tableExists('courses')) return [];
        $out = [];
        foreach (self::rows($pdo, 'SELECT c.serial, c.issued_at, k.title FROM certificates c JOIN courses k ON k.id = c.course_id
                                  WHERE c.user_id = ? ORDER BY c.issued_at DESC', [$uid]) as $r) {
            $out[] = ['course' => (string) $r['title'], 'date' => substr((string) $r['issued_at'], 0, 10),
                      'verify' => VerifyHub::url((string) $r['serial'])];
        }
        return $out;
    }

    /** Published Diary entries whose byline names this person (the byline is prose: see DiaryRepository::authorCard). */
    private static function writing(PDO $pdo, string $name): array
    {
        $name = trim($name);
        if (mb_strlen($name) < 5 || !str_contains($name, ' ') || !Database::tableExists('articles')) return [];
        $out = [];
        foreach (self::rows($pdo, "SELECT slug, title, authors_html, published_at FROM articles WHERE published = 1 AND authors_html LIKE ? ORDER BY published_at DESC LIMIT 20",
                            ['%' . str_replace(['%', '_'], ['\%', '\_'], $name) . '%']) as $r) {
            /* The full name as words in the byline, not a substring of a longer name. */
            $by = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $r['authors_html'])));
            if (!preg_match('/(^|[^\p{L}])' . preg_quote($name, '/') . '($|[^\p{L}])/iu', $by)) continue;
            $out[] = ['title' => (string) $r['title'], 'url' => '/diary/' . rawurlencode((string) $r['slug']) . '/', 'date' => substr((string) $r['published_at'], 0, 10)];
        }
        return array_slice($out, 0, 6);
    }

    private static function votm(string $month, string $today): ?array
    {
        if (!preg_match('/^(\d{4})-(\d{2})$/', $month, $mm) || $month > substr($today, 0, 7)) return null;
        $label = date('F Y', (int) gmmktime(0, 0, 0, (int) $mm[2], 1, (int) $mm[1]));
        return ['date' => $month . '-01', 'label' => $label];
    }

    /** "Community Advancement Directorates · Street-to-Stardom (STS)": where the post sits, as the profile names it. */
    public static function where(array $m): string
    {
        if (!function_exists('av_team_placement') || !defined('AV_TEAM_STRUCTURE')) return '';
        $p = av_team_placement($m);
        $g = AV_TEAM_STRUCTURE[$p['group']] ?? null;
        if (!$g) return '';
        return count($g['bodies']) > 1 ? av_team_body_label($p['body']) : $g['label'];
    }

    private static function andList(array $xs): string
    {
        $xs = array_values($xs);
        if (count($xs) < 2) return (string) ($xs[0] ?? '');
        return implode(', ', array_slice($xs, 0, -1)) . ' and ' . end($xs);
    }
}
