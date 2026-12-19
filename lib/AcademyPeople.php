<?php
/**
 * lib/AcademyPeople.php — learners and members in one list, with their
 * Academy progress. The Studio's "Learners" screen (admin/learners.js).
 *
 * Runbook: docs/academy/people-and-certificates.md (owner: Academy Registrar).
 *
 * ONE PERSON, ONE ROW. An Academy account and an organisation member are the
 * same table here (lms_users): a member is an account whose role is above
 * learner, a NextGen Vanguard, or somebody the office verified, and not one it
 * declined (MemberRoster::memberWhere). So the two are joined by user id and
 * nobody is listed twice; dues come from the memberships table.
 *
 * Everything is filtered, sorted and paged in SQL that runs on SQLite and
 * MySQL alike: correlated sub-queries, LIKE with an explicit ESCAPE, dates
 * compared as 'Y-m-d H:i:s' strings worked out in PHP, LIMIT/OFFSET bound
 * as integers. No GREATEST, no date functions, no driver branches.
 *
 * Personal data (Nigeria Data Protection Act 2023): the list shows what staff
 * need to support a learner — name, email, membership, role, progress and
 * certificates — and nothing else (no phone, birthday, address). Opening a
 * person's full record and exporting the list are logged (admin/api.php).
 */
declare(strict_types=1);

final class AcademyPeople
{
    public const STALLED_DAYS = 14;
    public const STATUSES = ['in_progress', 'stalled', 'completed', 'not_started'];
    public const SORTS = ['name', 'email', 'role', 'enrolled', 'in_progress', 'completed', 'certs', 'last_activity', 'joined'];

    /** "Valid certificate" in SQL, alias c. */
    private const VALID = "(c.status IS NULL OR c.status <> 'revoked')";

    private static function cutoff(): string { return gmdate('Y-m-d H:i:s', time() - self::STALLED_DAYS * 86400); }

    /**
     * The per-person columns, as correlated sub-queries over `lms_users u`.
     * $courseId > 0 narrows every count to that one course.
     */
    private static function columns(int $courseId): array
    {
        $ce = $courseId > 0 ? ' AND e.course_id = ' . $courseId : '';
        $cc = $courseId > 0 ? ' AND c.course_id = ' . $courseId : '';
        $cl = $courseId > 0 ? ' AND lp.course_id = ' . $courseId : '';
        return [
            'enrolled' => "(SELECT COUNT(*) FROM course_enrolment e WHERE e.user_id = u.id$ce)",
            'completed' => "(SELECT COUNT(*) FROM certificates c WHERE c.user_id = u.id AND " . self::VALID . "$cc)",
            'certs' => "(SELECT COUNT(*) FROM certificates c WHERE c.user_id = u.id$cc)",
            'revoked' => "(SELECT COUNT(*) FROM certificates c WHERE c.user_id = u.id AND c.status = 'revoked'$cc)",
            'in_progress' => "(SELECT COUNT(*) FROM course_enrolment e WHERE e.user_id = u.id$ce"
                . " AND EXISTS (SELECT 1 FROM lesson_progress lp WHERE lp.user_id = u.id AND lp.course_id = e.course_id)"
                . " AND NOT EXISTS (SELECT 1 FROM certificates c WHERE c.user_id = u.id AND c.course_id = e.course_id))",
            'last_activity' => "(SELECT MAX(lp.completed_at) FROM lesson_progress lp WHERE lp.user_id = u.id$cl)",
        ];
    }

    /** A course in this person's list that is enrolled and not finished. */
    private static function openCourseSql(int $courseId): string
    {
        return "FROM course_enrolment e WHERE e.user_id = u.id" . ($courseId > 0 ? ' AND e.course_id = ' . $courseId : '')
            . " AND NOT EXISTS (SELECT 1 FROM certificates c WHERE c.user_id = u.id AND c.course_id = e.course_id)";
    }

    /** @return array{0:string,1:list<mixed>} WHERE clause and its arguments */
    public static function where(array $f): array
    {
        $w = []; $a = [];
        $courseId = max(0, (int) ($f['course'] ?? 0));
        $q = trim(mb_substr((string) ($f['q'] ?? ''), 0, 80));
        if ($q !== '') {
            $like = '%' . strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $w[] = "(LOWER(u.name) LIKE ? ESCAPE '!' OR LOWER(u.email) LIKE ? ESCAPE '!')";
            $a[] = $like; $a[] = $like;
        }
        $role = (string) ($f['role'] ?? '');
        if ($role !== '' && isset(LmsAuth::ROLE_RANK[$role])) { $w[] = 'u.role = ?'; $a[] = $role; }
        $member = (string) ($f['member'] ?? '');
        if ($member === 'member') $w[] = MemberRoster::memberWhere();
        elseif ($member === 'non') $w[] = 'NOT ' . MemberRoster::memberWhere();
        if ($courseId > 0) $w[] = "EXISTS (SELECT 1 FROM course_enrolment e WHERE e.user_id = u.id AND e.course_id = $courseId"
                                . " UNION SELECT 1 FROM certificates c WHERE c.user_id = u.id AND c.course_id = $courseId)";
        $cut = self::cutoff();
        switch ((string) ($f['status'] ?? '')) {
            case 'completed':
                $w[] = 'EXISTS (SELECT 1 FROM certificates c WHERE c.user_id = u.id AND ' . self::VALID . ($courseId > 0 ? ' AND c.course_id = ' . $courseId : '') . ')';
                break;
            case 'in_progress':   // started, not finished, active within the window
                $w[] = 'EXISTS (SELECT 1 ' . self::openCourseSql($courseId)
                     . ' AND EXISTS (SELECT 1 FROM lesson_progress lp WHERE lp.user_id = u.id AND lp.course_id = e.course_id AND lp.completed_at >= ?))';
                $a[] = $cut;
                break;
            case 'stalled':       // an open course with nothing done in it for STALLED_DAYS (counting from enrolment)
                $w[] = 'EXISTS (SELECT 1 ' . self::openCourseSql($courseId) . ' AND e.created_at < ?'
                     . ' AND NOT EXISTS (SELECT 1 FROM lesson_progress lp WHERE lp.user_id = u.id AND lp.course_id = e.course_id AND lp.completed_at >= ?))';
                $a[] = $cut; $a[] = $cut;
                break;
            case 'not_started':
                $w[] = 'EXISTS (SELECT 1 ' . self::openCourseSql($courseId)
                     . ' AND NOT EXISTS (SELECT 1 FROM lesson_progress lp WHERE lp.user_id = u.id AND lp.course_id = e.course_id))';
                break;
        }
        $academy = (string) ($f['academy'] ?? '');
        if ($academy === 'yes') $w[] = 'EXISTS (SELECT 1 FROM course_enrolment e WHERE e.user_id = u.id)';
        return [$w ? ' WHERE ' . implode(' AND ', $w) : '', $a];
    }

    /**
     * The list. $f: q, role, member (member|non), course (id), status
     * (in_progress|stalled|completed|not_started), academy (yes), sort, dir,
     * page, per (1–100).
     *
     * @return array{rows:list<array>, total:int, page:int, per:int, pages:int}
     */
    public static function list(array $f, bool $all = false): array
    {
        CertRegister::ensure();
        MemberRoster::ensure();
        $db = Database::pdo();
        $courseId = max(0, (int) ($f['course'] ?? 0));
        [$where, $args] = self::where($f);
        $st = $db->prepare('SELECT COUNT(*) FROM lms_users u' . $where); $st->execute($args);
        $total = (int) $st->fetchColumn();
        $per = $all ? 5000 : max(1, min(100, (int) ($f['per'] ?? 25)));
        $pages = max(1, (int) ceil($total / $per));
        $page = $all ? 1 : max(1, min($pages, (int) ($f['page'] ?? 1)));
        $cols = self::columns($courseId);
        $sel = [];
        foreach ($cols as $k => $sql) $sel[] = "$sql AS $k";
        $sel[] = 'CASE WHEN ' . MemberRoster::memberWhere() . ' THEN 1 ELSE 0 END AS is_member';
        $sel[] = "(SELECT COUNT(*) FROM memberships m WHERE m.user_id = u.id AND m.status = 'active' AND (m.expires_at IS NULL OR m.expires_at > ?)) AS dues_live";
        $sel[] = '(SELECT COUNT(*) FROM memberships m WHERE m.user_id = u.id) AS dues_ever';
        $sort = in_array((string) ($f['sort'] ?? ''), self::SORTS, true) ? (string) $f['sort'] : 'name';
        $dir = strtolower((string) ($f['dir'] ?? '')) === 'desc' ? 'DESC' : 'ASC';
        $order = match ($sort) {
            'name' => "LOWER(u.name) $dir", 'email' => "LOWER(u.email) $dir", 'role' => "u.role $dir",
            'joined' => "u.created_at $dir",
            /* NULLs (never active) last whichever way, on both engines. */
            'last_activity' => "CASE WHEN last_activity IS NULL THEN 1 ELSE 0 END, last_activity $dir",
            default => "$sort $dir",
        };
        $sql = 'SELECT u.id, u.name, u.email, u.role, u.status, u.created_at, u.last_login, ' . implode(', ', $sel)
             . ' FROM lms_users u' . $where . " ORDER BY $order, u.id ASC LIMIT ? OFFSET ?";
        $st = $db->prepare($sql);
        $i = 1;
        $st->bindValue($i++, gmdate('Y-m-d H:i:s'));   // dues_live
        foreach ($args as $v) $st->bindValue($i++, $v);
        $st->bindValue($i++, $per, PDO::PARAM_INT);
        $st->bindValue($i, ($page - 1) * $per, PDO::PARAM_INT);
        $st->execute();
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            foreach (['enrolled', 'completed', 'certs', 'revoked', 'in_progress', 'is_member', 'dues_live', 'dues_ever'] as $k) $r[$k] = (int) $r[$k];
            $r['id'] = (int) $r['id'];
            $r['membership'] = self::membershipLabel($r['is_member'] === 1, $r['dues_live'] > 0, $r['dues_ever'] > 0);
            $rows[] = $r;
        }
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'per' => $per, 'pages' => $pages];
    }

    public static function membershipLabel(bool $member, bool $duesLive, bool $duesEver): string
    {
        if (!$member) return 'Not a member';
        if ($duesLive) return 'Member · dues paid';
        return $duesEver ? 'Member · dues lapsed' : 'Member';
    }

    /** The CSV of a filtered view: header + rows, every cell through Csv::cell (formula guard). */
    public static function csvRows(array $f): array
    {
        $out = [['Name', 'Email', 'Membership', 'Academy role', 'Courses enrolled', 'In progress', 'Completed (valid certificates)', 'Certificates revoked', 'Last activity (UTC)']];
        foreach (self::list($f, true)['rows'] as $r) {
            $out[] = [$r['name'], $r['email'], $r['membership'], $r['role'], $r['enrolled'], $r['in_progress'], $r['completed'], $r['revoked'], (string) ($r['last_activity'] ?? '')];
        }
        return $out;
    }

    /**
     * One person's full Academy record, for the detail drawer: every course
     * with progress, quiz attempts, graded items and standing, the final
     * grade; certificates; membership.
     */
    /** The course-taking record for one learner on one course. */
    private static function rulesOut(int $userId, array $course): array
    {
        if (!class_exists('CourseRules')) return [];
        try {
            $cid = (int) $course['id'];
            $pl = CourseRules::pledge($userId, $cid);
            return [
                'pledged_at' => $pl['pledged_at'] ?? null,
                'exceptions' => array_map(static fn($x) => ['id' => (int) $x['id'], 'kind' => (string) $x['kind'], 'label' => CourseRules::EXCEPTIONS[$x['kind']] ?? (string) $x['kind'],
                    'reason' => (string) $x['reason'], 'granted_by' => (string) $x['granted_by'], 'granted_at' => (string) $x['granted_at'],
                    'revoked_at' => (string) $x['revoked_at'], 'revoked_by' => (string) $x['revoked_by'], 'revoke_reason' => (string) ($x['revoke_reason'] ?? '')],
                    CourseRules::exceptions($userId, $cid)),
                'quizzes' => QuizEngine::summary($userId, $course),
            ];
        } catch (Throwable $e) { error_log('[academypeople] rules: ' . $e->getMessage()); return []; }
    }

    public static function person(int $id): ?array
    {
        CertRegister::ensure();
        $db = Database::pdo();
        $st = $db->prepare('SELECT id, name, email, role, status, created_at, last_login FROM lms_users WHERE id = ?');
        $st->execute([$id]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) return null;
        $u['id'] = (int) $u['id'];
        $lms = new LmsRepository();
        $cw = new LmsCourseware($db, $lms);

        $certs = [];
        $cs = $db->prepare('SELECT c.*, co.title AS course, co.slug AS course_slug FROM certificates c JOIN courses co ON co.id = c.course_id WHERE c.user_id = ? ORDER BY c.issued_at DESC');
        $cs->execute([$id]);
        foreach ($cs->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) $certs[(int) $c['course_id']] = $c;

        $es = $db->prepare('SELECT co.*, e.created_at AS enrolled_at FROM course_enrolment e JOIN courses co ON co.id = e.course_id WHERE e.user_id = ? ORDER BY e.created_at DESC');
        $es->execute([$id]);
        $courses = $es->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $seen = array_map(static fn($c) => (int) $c['id'], $courses);
        foreach ($certs as $cid => $c) {   // a certificate issued for a course they are not enrolled on still shows
            if (in_array($cid, $seen, true)) continue;
            $q = $db->prepare('SELECT co.*, NULL AS enrolled_at FROM courses co WHERE co.id = ?'); $q->execute([$cid]);
            if ($row = $q->fetch(PDO::FETCH_ASSOC)) $courses[] = $row;
        }
        $out = [];
        foreach ($courses as $co) {
            $cid = (int) $co['id'];
            $p = $lms->progress($id, $cid);
            $ls = $db->prepare('SELECT MAX(completed_at) FROM lesson_progress WHERE user_id = ? AND course_id = ?'); $ls->execute([$id, $cid]);
            $last = $ls->fetchColumn() ?: null;
            $qa = $db->prepare('SELECT COUNT(*) n, COUNT(DISTINCT q.lesson_id) lessons, SUM(CASE WHEN q.passed = 1 THEN 1 ELSE 0 END) passed FROM quiz_attempts q JOIN lessons l ON l.id = q.lesson_id WHERE q.user_id = ? AND l.course_id = ?');
            $qa->execute([$id, $cid]);
            $quiz = $qa->fetch(PDO::FETCH_ASSOC) ?: ['n' => 0, 'lessons' => 0, 'passed' => 0];
            $graded = []; $standing = null; $final = null; $model = 'none';
            try {
                if (Grading::hasGradedItems($cid)) {
                    $model = 'team';
                    $s = Grading::standing($id, $cid);
                    foreach ($s['items'] as $it) {
                        $graded[] = ['title' => (string) ($it['item']['title'] ?? ''), 'kind' => (string) ($it['item']['kind'] ?? ''),
                                     'score' => $it['result']['score'], 'passed' => (bool) $it['result']['passed'], 'status' => (string) $it['result']['status'],
                                     'share' => round((float) $it['share'], 1)];
                    }
                    $standing = ['grade' => $s['grade'], 'pass_mark' => $s['pass_mark'], 'remaining' => $s['remaining'], 'complete' => $s['complete'], 'passed' => $s['passed']];
                    $final = $s['complete'] ? $s['grade'] : null;
                } else {
                    $g = $cw->grades($id, $co);
                    if ((int) ($g['graded_count'] ?? 0) > 0) {
                        $model = 'courseware';
                        foreach ($g['items'] as $it) {
                            $graded[] = ['title' => (string) $it['title'], 'kind' => (string) $it['type'], 'score' => $it['score'], 'passed' => ($it['score'] ?? -1) >= (int) $it['pass'],
                                         'status' => (string) $it['status'], 'tries' => (int) ($it['tries'] ?? 0)];
                        }
                        $standing = ['grade' => $g['overall'], 'pass_mark' => $g['pass_mark'], 'passed' => (bool) $g['passed']];
                        $final = !empty($g['passed']) ? $g['overall'] : null;   // a grade so far is the standing, not a final grade
                    }
                }
            } catch (Throwable $e) { error_log('[academypeople] grades: ' . $e->getMessage()); }
            $cert = $certs[$cid] ?? null;
            if ($cert && $cert['grade_pct'] !== null) $final = (float) $cert['grade_pct'];
            $state = $cert && !CertRegister::isRevoked($cert) ? 'completed'
                   : ($p['completed'] > 0 ? (($last && $last < self::cutoff()) ? 'stalled' : 'in_progress')
                   : ($co['enrolled_at'] && $co['enrolled_at'] < self::cutoff() ? 'stalled' : 'not_started'));
            $out[] = ['id' => $cid, 'slug' => (string) $co['slug'], 'title' => (string) $co['title'], 'enrolled_at' => $co['enrolled_at'],
                      'lessons_done' => (int) $p['completed'], 'lessons_total' => (int) $p['total'], 'pct' => (int) $p['pct'], 'last_activity' => $last,
                      'quiz' => ['attempts' => (int) $quiz['n'], 'quizzes' => (int) $quiz['lessons'], 'passed' => (int) $quiz['passed']],
                      'grading' => $model, 'graded' => $graded, 'standing' => $standing, 'final_grade' => $final, 'state' => $state,
                      'certificate' => $cert ? self::certOut($cert) : null,
                      /* Course-taking rules (lib/CourseRules, lib/QuizEngine): the pledge,
                         staff exceptions, and each graded quiz's attempts, for the record. */
                      'rules' => self::rulesOut($id, $co),
                      /* Phase 3: the panel presentation, where the course has one (lib/PanelReview.php). */
                      'panel' => class_exists('PanelReview') ? PanelReview::summaryFor($id, $cid) : null];
        }

        $isMember = MemberRoster::isMember($id);
        $ms = null;
        try { $ms = Membership::summary($id); } catch (Throwable $e) { error_log('[academypeople] membership: ' . $e->getMessage()); }
        $profile = ['centre' => '', 'joined_on' => ''];
        try {
            MemberRoster::ensure();
            $pp = $db->prepare('SELECT centre, joined_on FROM member_profiles WHERE user_id = ?'); $pp->execute([$id]);
            $profile = $pp->fetch(PDO::FETCH_ASSOC) ?: $profile;
        } catch (Throwable $e) {}
        return [
            'user' => $u,
            'membership' => ['member' => $isMember, 'centre' => (string) $profile['centre'], 'joined_on' => (string) $profile['joined_on'],
                             'dues' => $ms ? ['state' => $ms['state'], 'paid_through' => $ms['paid_through'], 'since' => $ms['since']] : null],
            'courses' => $out,
            'certificates' => array_values(array_map([self::class, 'certOut'], $certs)),
        ];
    }

    /** A certificate as staff see it (the revoke reason included: staff-only). */
    public static function certOut(array $c): array
    {
        return ['id' => (int) $c['id'], 'serial' => (string) $c['serial'], 'course' => (string) ($c['course'] ?? ''), 'course_slug' => (string) ($c['course_slug'] ?? ''),
                'course_id' => (int) $c['course_id'], 'issued_at' => (string) $c['issued_at'], 'grade_pct' => $c['grade_pct'] !== null ? (float) $c['grade_pct'] : null,
                'status' => (string) ($c['status'] ?? 'valid') ?: 'valid', 'revoked_at' => $c['revoked_at'] ?? null, 'revoked_by' => $c['revoked_by'] ?? null,
                'revoke_reason' => $c['revoke_reason'] ?? null, 'printed_name' => $c['printed_name'] ?? null, 'name_confirmed_at' => $c['name_confirmed_at'] ?? null,
                'issued_by' => $c['issued_by'] ?? null, 'issue_reason' => $c['issue_reason'] ?? null];
    }

    /** The short version, for the Members drawer (roster_get). */
    public static function summary(int $id): array
    {
        CertRegister::ensure();
        $db = Database::pdo();
        $one = static function (string $sql) use ($db, $id): int { $s = $db->prepare($sql); $s->execute([$id]); return (int) $s->fetchColumn(); };
        $l = $db->prepare('SELECT MAX(completed_at) FROM lesson_progress WHERE user_id = ?'); $l->execute([$id]);
        return [
            'enrolled' => $one('SELECT COUNT(*) FROM course_enrolment WHERE user_id = ?'),
            'completed' => $one("SELECT COUNT(*) FROM certificates c WHERE c.user_id = ? AND " . self::VALID),
            'revoked' => $one("SELECT COUNT(*) FROM certificates WHERE user_id = ? AND status = 'revoked'"),
            'last_activity' => $l->fetchColumn() ?: null,
        ];
    }
}
