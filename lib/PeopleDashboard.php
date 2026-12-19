<?php
/**
 * lib/PeopleDashboard.php — the framework's two dashboards (§16, §16.1; ADR 0064).
 *
 *   member($uid)    "My Afrovanguard": ten tiles, each one line about the member
 *                   and a link to where it lives in the portal: profile, goals,
 *                   cycles, roles, tasks, achievements, learning, opportunities,
 *                   Daily Alignment and community updates.
 *   institution()   the leadership's view of the membership, as counts: members
 *                   and their status, new registrations, roles by department and
 *                   project, cycles, opportunities and sign-ups, task
 *                   completion, training, volunteering and contributions.
 *
 * It owns no table and writes nothing. Each source is read only where it exists
 * on this install, so a missing table is a zero, never an error. The member's
 * tiles are the member's own; the institution's view is counts only, never a
 * name, a goal or a task title.
 */
declare(strict_types=1);

final class PeopleDashboard
{
    /** One number from SQL, or 0 when the table or column is not on this install. */
    private static function n(string $sql, array $args = []): int
    {
        try { $st = Database::pdo()->prepare($sql); $st->execute($args); return (int) $st->fetchColumn(); }
        catch (Throwable $e) { return 0; }
    }

    private static function daysAgo(int $d): string { return gmdate('Y-m-d H:i:s', time() - $d * 86400); }

    private static function tile(string $key, string $label, string $value, string $hint, string $href, bool $attention = false): array
    {
        return ['key' => $key, 'label' => $label, 'value' => $value, 'hint' => $hint, 'href' => $href, 'attention' => $attention];
    }

    /** "My Afrovanguard": the member's own ten tiles. */
    public static function member(int $uid): array
    {
        $t = [];
        try { $pct = (int) MemberDetails::completeness($uid); } catch (Throwable $e) { $pct = 0; }
        $t[] = self::tile('profile', 'My profile', $pct . '%', $pct >= 100 ? 'Complete' : 'Add your skills and availability', '#growth', $pct < 60);

        $year = Aspirations::planningYear();
        $goals = self::n("SELECT COUNT(*) FROM aspirations WHERE user_id = ? AND year = ? AND status = 'open'", [$uid, $year]);
        $done = self::n("SELECT COUNT(*) FROM aspirations WHERE user_id = ? AND year = ? AND status = 'achieved'", [$uid, $year]);
        $t[] = self::tile('goals', 'My goals', (string) $goals, $goals || $done ? $done . ' achieved in ' . $year : 'Set your goals for ' . $year, '#growth', $goals + $done === 0);

        $cy = Cycles::forMember($uid);
        $joined = count(array_filter($cy['mine'], static fn($c) => $c['my_status'] === 'joined'));
        $inv = count($cy['mine']) - $joined;
        $t[] = self::tile('cycles', 'My cycles', (string) $joined, $inv ? $inv . ' invitation' . ($inv === 1 ? '' : 's') . ' waiting' : ($joined ? 'Cycles you are part of' : count($cy['open']) . ' open to join'), '#cycles', $inv > 0);

        $roles = count(Appointments::forUser($uid));
        $t[] = self::tile('roles', 'My roles', (string) $roles, $roles ? 'Roles you hold now' : 'No appointment yet', '#growth');

        $tc = Collab::statusCounts($uid);
        /* CACENTRE's tasks span several organisations, so they are never added into
           this number. A member CACENTRE gives tasks to sees how many, apart; anyone
           else sees nothing of CACENTRE (CacTasks answers only for that member, and
           the portal has already asked, so this costs no second call). */
        $cac = 0;
        try { if (class_exists('CacTasks')) $cac = count(CacTasks::openFor($uid)); } catch (Throwable $e) { $cac = 0; }
        $hint = $tc['overdue'] ? $tc['overdue'] . ' overdue' : ($tc['waiting_for_yes'] ? $tc['waiting_for_yes'] . ' waiting for your yes' : $tc['completed'] . ' completed');
        if ($cac > 0) $hint .= ' · ' . $cac . ' more at CACENTRE';
        $t[] = self::tile('tasks', 'My tasks', (string) $tc['outstanding'], $hint, '#tasks', $tc['overdue'] > 0 || $tc['waiting_for_yes'] > 0);

        $certs = self::n('SELECT COUNT(*) FROM certificates WHERE user_id = ?' . (Database::columnExists('certificates', 'revoked_at') ? " AND (revoked_at IS NULL OR revoked_at = '')" : ''), [$uid]);
        $mins = self::n('SELECT COALESCE(SUM(minutes), 0) FROM vol_hours WHERE user_id = ?', [$uid]);
        $tasksDone = self::n('SELECT COUNT(*) FROM collab_tasks WHERE assignee_id = ? AND done = 1', [$uid]);
        $t[] = self::tile('achievements', 'My achievements', (string) ($certs + $done), $certs . ' certificate' . ($certs === 1 ? '' : 's') . ' · ' . intdiv($mins, 60) . ' volunteer hours · ' . $tasksDone . ' tasks done', '#membership');

        $learning = self::n('SELECT COUNT(DISTINCT course_id) FROM course_access WHERE user_id = ?', [$uid]);
        $t[] = self::tile('learning', 'Learning Centre', (string) $learning, $learning ? 'Courses open to you' : 'Browse the courses', '#learning');

        $opps = self::n("SELECT COUNT(*) FROM vol_opportunities WHERE status = 'open' AND starts_at >= ?", [gmdate('Y-m-d')]);
        $mine = self::n("SELECT COUNT(*) FROM vol_signups s JOIN vol_opportunities o ON o.id = s.opportunity_id WHERE s.user_id = ? AND s.status = 'signed' AND o.starts_at >= ?", [$uid, gmdate('Y-m-d')]);
        $t[] = self::tile('opportunities', 'Opportunities', (string) $opps, $mine ? 'You are signed up for ' . $mine : 'Open to sign up for', '#volunteer');

        $acked = false;
        try { $ed = Engage::today(); if ($ed) $acked = self::n('SELECT COUNT(*) FROM alignment_acks WHERE user_id = ? AND day = ?', [$uid, (string) $ed['day']]) > 0; } catch (Throwable $e) {}
        $streak = self::n('SELECT COUNT(*) FROM alignment_acks WHERE user_id = ? AND day >= ?', [$uid, gmdate('Y-m-d', time() - 6 * 86400)]);
        $t[] = self::tile('alignment', 'Daily Alignment', $acked ? 'Affirmed' : 'Waiting', $streak . ' of the last 7 days', '#overview', !$acked);

        $unread = class_exists('Notifications') ? Notifications::unreadCount($uid) : 0;
        $t[] = self::tile('updates', 'Community updates', (string) $unread, $unread ? 'Unread' : 'You are up to date', '#community', false);
        return $t;
    }

    /** The institutional dashboard (§16.1). Counts only. */
    public static function institution(): array
    {
        $status = MemberStatus::counts();
        $appt = Appointments::counts();
        $byProject = [];
        try {
            foreach (Database::pdo()->query("SELECT project_id, COUNT(DISTINCT user_id) AS n FROM appointments WHERE status = 'active' AND project_id > 0 GROUP BY project_id ORDER BY n DESC")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $st = Database::pdo()->prepare('SELECT name FROM vol_projects WHERE id = ?');
                $st->execute([(int) $r['project_id']]);
                $byProject[] = ['project' => (string) ($st->fetchColumn() ?: 'Project #' . $r['project_id']), 'people' => (int) $r['n']];
            }
        } catch (Throwable $e) {}
        $d30 = self::daysAgo(30);
        $tasksDone = self::n("SELECT COUNT(*) FROM collab_tasks WHERE done = 1 AND done_at >= ?", [$d30]);
        $tasksOpen = self::n('SELECT COUNT(*) FROM collab_tasks WHERE done = 0 AND assignee_id > 0');
        $tasksLate = self::n("SELECT COUNT(*) FROM collab_tasks WHERE done = 0 AND assignee_id > 0 AND due <> '' AND due < ?", [gmdate('Y-m-d')]);
        $cyc = Cycles::summary();
        try { $cyc['needed'] = count(array_filter(Cycles::suggestions(), static fn($g) => $g['suggest'])); } catch (Throwable $e) { $cyc['needed'] = 0; }
        return [
            'members' => [
                'total' => self::n("SELECT COUNT(*) FROM lms_users WHERE status = 'active'"),
                'by_status' => $status,
                'new_30' => self::n('SELECT COUNT(*) FROM lms_users WHERE created_at >= ?', [$d30]),
                'new_90' => self::n('SELECT COUNT(*) FROM lms_users WHERE created_at >= ?', [self::daysAgo(90)]),
            ],
            'roles' => ['people' => $appt['people'], 'active' => $appt['active'], 'no_supervisor' => $appt['no_supervisor'],
                        'by_department' => $appt['by_department'], 'by_project' => $byProject,
                        'vacant_roles' => count(array_filter(RoleDirectory::withHolders(), static fn($r) => $r['holders'] === 0)), 'catalogue' => count(RoleDirectory::ROLES)],
            'cycles' => $cyc,
            'goals' => Aspirations::staffSummary(),
            'opportunities' => [
                'open' => self::n("SELECT COUNT(*) FROM vol_opportunities WHERE status = 'open' AND starts_at >= ?", [gmdate('Y-m-d')]),
                'signups_30' => self::n("SELECT COUNT(*) FROM vol_signups WHERE at >= ?", [$d30]),
            ],
            'tasks' => ['done_30' => $tasksDone, 'open' => $tasksOpen, 'overdue' => $tasksLate,
                        'on_time_rate' => $tasksOpen ? (int) round(100 * ($tasksOpen - $tasksLate) / $tasksOpen) : 100],
            'training' => [
                'certificates_30' => self::n('SELECT COUNT(*) FROM certificates WHERE issued_at >= ?', [$d30]),
                'learners_30' => self::n('SELECT COUNT(DISTINCT user_id) FROM quiz_attempts WHERE created_at >= ?', [$d30]),
            ],
            'volunteering' => [
                'placements' => self::n("SELECT COUNT(*) FROM vol_assignments WHERE status = 'active'"),
                'hours_30' => intdiv(self::n('SELECT COALESCE(SUM(minutes), 0) FROM vol_hours WHERE day >= ?', [gmdate('Y-m-d', time() - 30 * 86400)]), 60),
                'volunteers_30' => self::n('SELECT COUNT(DISTINCT user_id) FROM vol_hours WHERE day >= ?', [gmdate('Y-m-d', time() - 30 * 86400)]),
            ],
            'alignment' => ['affirmed_7' => self::n('SELECT COUNT(DISTINCT user_id) FROM alignment_acks WHERE day >= ?', [gmdate('Y-m-d', time() - 6 * 86400)])],
        ];
    }
}
