<?php
declare(strict_types=1);

/**
 * lib/PeopleDesk.php — the People desk: one screen for the People admin (AdminRoles cap
 * 'people', ADR 0028 addendum) to see how the team is doing.
 *
 *   engagement    when each person last signed in: active (30 days), quiet (31–90), gone quiet (90+), never;
 *   tracking      what their profile still lacks (photo, bio, contact email for an account);
 *   effectiveness tasks completed, projects they were tagged into, projects led, in the last 90 days and all time;
 *   achievements  certificates, Volunteer of the Month, projects completed.
 *
 * Reads only, from the same record the public profile is built from (lib/PersonRecord.php)
 * and the projects (lib/WorkProjects.php). It ranks nobody by a score: the lists are sorted
 * by plain counts, and "needs attention" is what a person in charge would act on.
 */
final class PeopleDesk
{
    public const ACTIVE_DAYS = 30;
    public const QUIET_DAYS = 90;

    public static function overview(PDO $pdo, ?string $today = null): array
    {
        $today = $today ?: gmdate('Y-m-d');
        require_once AV_ROOT . '/lib/people.php';
        WorkProjects::ensure();
        $face = FaceMatch::enrolledEmails($pdo);
        $people = [];
        foreach (av_team_rows($pdo, false) as $r) {
            $m = av_team_member_dict($r);
            $email = strtolower(trim((string) ($r['email'] ?? '')));
            $uid = $email !== '' ? PersonRecord::accountId($pdo, $email) : 0;
            $minor = PersonRecord::minorFor($pdo, ['email' => $email, 'birthday' => (string) ($r['birthday'] ?? '')], $uid, $today);
            $last = $uid > 0 ? self::lastLogin($pdo, $uid) : '';
            $people[] = [
                'id' => (int) $r['id'], 'name' => (string) $m['name'], 'role' => (string) ($m['role'] ?? ''), 'photo' => (string) ($m['photo'] ?? ''),
                'account' => $uid > 0, 'minor' => $minor,
                'shown' => (int) ($r['active'] ?? 0) === 1,
                'last_login' => $last, 'engagement' => self::engagement($last, $today, $uid > 0),
                'gaps' => array_values(array_filter([trim((string) ($m['profession'] ?? '')) === '' ? 'profession' : '', ($m['photo'] ?? '') === '' ? 'photo' : '', trim((string) ($m['bio'] ?? '')) === '' ? 'bio' : '', $email === '' ? 'email' : ''])),
                'tasks' => $uid > 0 ? PersonRecord::tasksDone($pdo, $uid) : 0,
                'tasks_90' => $uid > 0 ? self::tasksSince($pdo, $uid, self::ago($today, self::QUIET_DAYS)) : 0,
                'projects' => $uid > 0 ? self::count($pdo, 'SELECT COUNT(*) FROM work_project_people WHERE user_id = ?', [$uid]) : 0,
                'led' => $uid > 0 ? self::count($pdo, "SELECT COUNT(*) FROM work_project_people WHERE user_id = ? AND role = 'lead'", [$uid]) : 0,
                'completed' => $uid > 0 ? self::count($pdo, "SELECT COUNT(*) FROM work_project_people pp JOIN work_projects p ON p.id = pp.project_id WHERE pp.user_id = ? AND p.status = 'completed'", [$uid]) : 0,
                'certs' => $uid > 0 ? self::count($pdo, 'SELECT COUNT(*) FROM certificates WHERE user_id = ?', [$uid]) : 0,
                'votm' => (string) ($r['votm_month'] ?? ''),
                'face' => isset($face[$email]),
            ];
        }
        $n = count($people);
        $by = static fn(string $k) => count(array_filter($people, static fn($p) => $p['engagement'] === $k));
        $top = static function (string $k) use ($people): array {
            $xs = array_values(array_filter($people, static fn($p) => $p[$k] > 0 && !$p['minor']));
            usort($xs, static fn($a, $b) => $b[$k] <=> $a[$k] ?: strcmp($a['name'], $b['name']));
            return array_map(static fn($p) => ['id' => $p['id'], 'name' => $p['name'], 'n' => $p[$k]], array_slice($xs, 0, 5));
        };
        $attention = array_values(array_filter($people, static fn($p) => $p['shown'] && ($p['engagement'] === 'gone' || $p['engagement'] === 'never' || $p['gaps'])));
        usort($attention, static fn($a, $b) => (['gone' => 0, 'never' => 1, 'quiet' => 2, 'active' => 3, 'none' => 4][$a['engagement']] <=> ['gone' => 0, 'never' => 1, 'quiet' => 2, 'active' => 3, 'none' => 4][$b['engagement']]) ?: count($b['gaps']) <=> count($a['gaps']));
        return [
            'today' => $today,
            'totals' => [
                'people' => $n, 'on_page' => count(array_filter($people, static fn($p) => $p['shown'])),
                'active' => $by('active'), 'quiet' => $by('quiet'), 'gone' => $by('gone'), 'never' => $by('never'), 'no_account' => $by('none'),
                'complete' => count(array_filter($people, static fn($p) => !$p['gaps'])),
                'tasks_90' => array_sum(array_column($people, 'tasks_90')), 'projects' => self::count($pdo, "SELECT COUNT(*) FROM work_projects WHERE status <> 'archived'", []),
                'certs' => array_sum(array_column($people, 'certs')), 'face' => count(array_filter($people, static fn($p) => $p['face'])),
            ],
            'top' => ['tasks_90' => $top('tasks_90'), 'projects' => $top('projects'), 'led' => $top('led'), 'certs' => $top('certs')],
            'attention' => array_slice($attention, 0, 40),
            'people' => $people,
        ];
    }

    /** 'active', 'quiet', 'gone', 'never' (an account that never signed in) or 'none' (no account). */
    public static function engagement(string $lastLogin, string $today, bool $account): string
    {
        if (!$account) return 'none';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}/', $lastLogin)) return 'never';
        $d = (int) floor((strtotime($today . ' 00:00:00 UTC') - strtotime(substr($lastLogin, 0, 10) . ' 00:00:00 UTC')) / 86400);
        return $d <= self::ACTIVE_DAYS ? 'active' : ($d <= self::QUIET_DAYS ? 'quiet' : 'gone');
    }

    private static function lastLogin(PDO $pdo, int $uid): string
    {
        try { $st = $pdo->prepare('SELECT last_login FROM lms_users WHERE id = ?'); $st->execute([$uid]); return (string) ($st->fetchColumn() ?: ''); }
        catch (Throwable $e) { return ''; }
    }

    private static function tasksSince(PDO $pdo, int $uid, string $since): int
    {
        return self::count($pdo, "SELECT COUNT(*) FROM collab_tasks WHERE done = 1 AND (assignee_id = ? OR (assignee_id = 0 AND creator_id = ?)) AND done_at >= ?", [$uid, $uid, $since]);
    }

    private static function count(PDO $pdo, string $sql, array $args): int
    {
        try { $st = $pdo->prepare($sql); $st->execute($args); return (int) $st->fetchColumn(); } catch (Throwable $e) { return 0; }
    }

    private static function ago(string $today, int $days): string
    {
        return gmdate('Y-m-d', strtotime($today . ' 00:00:00 UTC') - $days * 86400);
    }
}
