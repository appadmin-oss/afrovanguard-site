<?php
/**
 * lib/CertRegister.php — the Academy's certificate register.
 *
 * Runbook: docs/academy/people-and-certificates.md (owner: Academy Registrar).
 *
 * What it promises:
 *
 *   · A certificate row is never deleted by staff. Revoking sets status =
 *     'revoked' with who, when and why; reinstating sets it back with a
 *     reason. The serial keeps verifying, and verify.php says "Revoked on
 *     <date>" — never the reason, which is staff-only.
 *   · Staff issue only with a written reason. By default the learner must
 *     have met the course's requirements (LmsRepository::requirementsMet);
 *     an admin may override with a second, written reason, and the override
 *     is recorded as such.
 *   · The learner confirms, once, the exact name to print before the
 *     certificate is first generated. Staff may correct it afterwards, with
 *     a reason.
 *   · Every one of those writes a row to certificate_events (shown in the
 *     register) and a line in the Studio's audit trail (lms_audit).
 *
 * Schema: db/schema.sql (certificates.status … issue_reason, and the
 * certificate_events table). ensure() adds the same columns on a database
 * that missed the migration, the same self-healing Grading uses for grade_pct.
 */
declare(strict_types=1);

final class CertRegister
{
    public const STATUSES = ['valid', 'revoked'];
    public const REASON_MIN = 5;
    public const NAME_MAX = 120;

    private static bool $ready = false;

    /** Columns added to `certificates` after release, with a driver-neutral declaration. */
    private const COLUMNS = [
        'grade_pct' => 'REAL',
        'status' => "VARCHAR(16) NOT NULL DEFAULT 'valid'",
        'revoked_at' => 'VARCHAR(32)',
        'revoked_by' => 'VARCHAR(191)',
        'revoke_reason' => 'TEXT',
        'printed_name' => 'TEXT',
        'name_confirmed_at' => 'VARCHAR(32)',
        'issued_by' => 'VARCHAR(191)',
        'issue_reason' => 'TEXT',
    ];

    public static function ensure(): void
    {
        if (self::$ready) return;
        self::$ready = true;
        $db = Database::pdo();
        try {
            if (Database::tableExists('certificates')) {
                foreach (self::COLUMNS as $col => $decl) {
                    if (!Database::columnExists('certificates', $col)) Database::execSchema($db, "ALTER TABLE certificates ADD COLUMN $col $decl");
                }
            }
            if (!Database::tableExists('certificate_events')) {
                Database::execSchema($db, "CREATE TABLE IF NOT EXISTS certificate_events (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, certificate_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
                    course_id INTEGER NOT NULL, serial VARCHAR(191) NOT NULL DEFAULT '', action VARCHAR(32) NOT NULL,
                    reason TEXT, detail TEXT, actor VARCHAR(191) NOT NULL DEFAULT '', ip VARCHAR(64) NOT NULL DEFAULT '',
                    created_at TEXT NOT NULL DEFAULT (datetime('now')));
                  CREATE INDEX IF NOT EXISTS idx_cert_events_cert ON certificate_events(certificate_id);");
            }
        } catch (Throwable $e) { error_log('[certregister] ensure: ' . $e->getMessage()); }
    }

    /** Test seam: forget that ensure() ran (the drift tests drop columns under it). */
    public static function forget(): void { self::$ready = false; }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }

    public static function isRevoked(?array $cert): bool
    {
        return $cert !== null && (string) ($cert['status'] ?? 'valid') === 'revoked';
    }

    /** One certificate with its learner and course, or null. */
    public static function get(int $id): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare(
            'SELECT c.*, u.name AS learner, u.email AS email, co.title AS course, co.slug AS course_slug
               FROM certificates c JOIN lms_users u ON u.id = c.user_id JOIN courses co ON co.id = c.course_id WHERE c.id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function reasonOk(string $r): bool { return mb_strlen(trim($r)) >= self::REASON_MIN; }

    /**
     * Append to the trail: certificate_events (the register's own history)
     * and lms_audit (the Studio-wide trail). Never throws.
     */
    public static function event(array $cert, string $action, string $reason = '', string $detail = '', string $actor = ''): void
    {
        self::ensure();
        $actor = $actor !== '' ? $actor : (function_exists('av_admin_actor') ? av_admin_actor() : 'admin');
        $ip = function_exists('av_client_ip') ? (string) av_client_ip() : '';
        try {
            Database::pdo()->prepare('INSERT INTO certificate_events (certificate_id, user_id, course_id, serial, action, reason, detail, actor, ip, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([(int) $cert['id'], (int) $cert['user_id'], (int) $cert['course_id'], (string) $cert['serial'], $action,
                           mb_substr(trim($reason), 0, 1000), mb_substr($detail, 0, 1000), mb_substr($actor, 0, 191), mb_substr($ip, 0, 64), self::now()]);
        } catch (Throwable $e) { error_log('[certregister] event: ' . $e->getMessage()); }
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('academy', 'cert_' . $action, (string) $cert['serial'], trim($reason . ($detail !== '' ? ' · ' . $detail : '')), null, $actor); }
            catch (Throwable $e) { error_log('[certregister] audit: ' . $e->getMessage()); }
        }
    }

    /** The trail, newest first: one certificate's, or the latest across the register. */
    public static function events(int $certId = 0, int $limit = 100): array
    {
        self::ensure();
        $limit = max(1, min(500, $limit));
        $sql = 'SELECT e.*, u.name AS learner, co.title AS course FROM certificate_events e
                  LEFT JOIN lms_users u ON u.id = e.user_id LEFT JOIN courses co ON co.id = e.course_id';
        $args = [];
        if ($certId > 0) { $sql .= ' WHERE e.certificate_id = ?'; $args[] = $certId; }
        $sql .= ' ORDER BY e.id DESC LIMIT ' . $limit;
        $st = Database::pdo()->prepare($sql); $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Staff issue. $reason is required. Unless the learner has met the
     * course's requirements, $override must be true AND $overrideReason
     * written — and only an admin reaches this (admin/api.php gates it).
     *
     * @return array{ok:bool, error?:string, code?:string, cert?:array}
     */
    public static function issue(int $userId, int $courseId, string $reason, bool $override = false, string $overrideReason = '', string $actor = ''): array
    {
        self::ensure();
        $lms = new LmsRepository();
        if (!self::reasonOk($reason)) return ['ok' => false, 'code' => 'reason', 'error' => 'Write the reason for issuing (at least ' . self::REASON_MIN . ' characters).'];
        $db = Database::pdo();
        $u = $db->prepare('SELECT id FROM lms_users WHERE id = ?'); $u->execute([$userId]);
        if (!$u->fetchColumn()) return ['ok' => false, 'code' => 'user', 'error' => 'No such learner.'];
        $c = $db->prepare('SELECT id FROM courses WHERE id = ?'); $c->execute([$courseId]);
        if (!$c->fetchColumn()) return ['ok' => false, 'code' => 'course', 'error' => 'No such course.'];
        $cur = $lms->certificateRow($userId, $courseId);
        if ($cur) {
            return self::isRevoked($cur)
                ? ['ok' => false, 'code' => 'revoked', 'error' => 'This learner holds a revoked certificate for the course. Reinstate it instead, with a reason.', 'cert' => $cur]
                : ['ok' => false, 'code' => 'exists', 'error' => 'This learner already holds a valid certificate for the course.', 'cert' => $cur];
        }
        /* The presentation is not overridable: where the course requires it, it MUST be done. */
        if (!PanelReview::certificateGate($userId, $courseId)) return ['ok' => false, 'code' => 'presentation', 'error' => 'This course requires the panel presentation, and the learner has no passing result. Not even an override can issue the certificate without it.'];
        $met = $lms->requirementsMet($userId, $courseId);
        if (!$met) {
            if (!$override) return ['ok' => false, 'code' => 'requirements', 'error' => 'The learner has not met the course requirements. An admin may override, with a written reason.'];
            if (!self::reasonOk($overrideReason)) return ['ok' => false, 'code' => 'override_reason', 'error' => 'An override needs its own written reason (at least ' . self::REASON_MIN . ' characters).'];
        }
        $cert = $lms->adminIssueCertificate($userId, $courseId);
        if (!$cert) return ['ok' => false, 'error' => 'Could not issue the certificate.'];
        $actor = $actor !== '' ? $actor : (function_exists('av_admin_actor') ? av_admin_actor() : 'admin');
        $db->prepare('UPDATE certificates SET issued_by = ?, issue_reason = ? WHERE id = ?')
            ->execute([mb_substr($actor, 0, 191), mb_substr(trim($reason) . (!$met ? "\nOverride: " . trim($overrideReason) : ''), 0, 2000), (int) $cert['id']]);
        $cert = self::get((int) $cert['id']) ?? $cert;
        self::event($cert, $met ? 'issued' : 'issued_override', $reason, $met ? 'requirements met' : 'requirements NOT met — override: ' . trim($overrideReason), $actor);
        return ['ok' => true, 'cert' => $cert, 'override' => !$met];
    }

    /** Revoke: the row stays, the status changes. */
    public static function revoke(int $certId, string $reason, string $actor = ''): array
    {
        $cert = self::get($certId);
        if (!$cert) return ['ok' => false, 'code' => 'missing', 'error' => 'No such certificate.'];
        if (!self::reasonOk($reason)) return ['ok' => false, 'code' => 'reason', 'error' => 'Write the reason for revoking (at least ' . self::REASON_MIN . ' characters). It is never shown publicly.'];
        if (self::isRevoked($cert)) return ['ok' => false, 'code' => 'already', 'error' => 'This certificate is already revoked.'];
        $actor = $actor !== '' ? $actor : (function_exists('av_admin_actor') ? av_admin_actor() : 'admin');
        Database::pdo()->prepare("UPDATE certificates SET status = 'revoked', revoked_at = ?, revoked_by = ?, revoke_reason = ? WHERE id = ?")
            ->execute([self::now(), mb_substr($actor, 0, 191), mb_substr(trim($reason), 0, 2000), $certId]);
        self::event($cert, 'revoked', $reason, '', $actor);
        return ['ok' => true, 'cert' => self::get($certId)];
    }

    /** Reinstate a revoked certificate. The revocation stays in the trail. */
    public static function reinstate(int $certId, string $reason, string $actor = ''): array
    {
        $cert = self::get($certId);
        if (!$cert) return ['ok' => false, 'code' => 'missing', 'error' => 'No such certificate.'];
        if (!self::reasonOk($reason)) return ['ok' => false, 'code' => 'reason', 'error' => 'Write the reason for reinstating (at least ' . self::REASON_MIN . ' characters).'];
        if (!self::isRevoked($cert)) return ['ok' => false, 'code' => 'not_revoked', 'error' => 'This certificate is not revoked.'];
        if (!PanelReview::certificateGate((int) $cert['user_id'], (int) $cert['course_id'])) return ['ok' => false, 'code' => 'presentation', 'error' => 'This course requires the panel presentation, and the learner has no passing result, so the certificate cannot be reinstated.'];
        Database::pdo()->prepare("UPDATE certificates SET status = 'valid', revoked_at = NULL, revoked_by = NULL, revoke_reason = NULL WHERE id = ?")->execute([$certId]);
        self::event($cert, 'reinstated', $reason, 'was revoked ' . (string) $cert['revoked_at'] . ' by ' . (string) $cert['revoked_by'], $actor);
        return ['ok' => true, 'cert' => self::get($certId)];
    }

    /** A name fit to print: cleaned, not empty, not too long, no control characters. */
    public static function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[\p{C}]/u', '', $name)));
        if (class_exists('Normalizer')) { $n = Normalizer::normalize($name, Normalizer::FORM_C); if (is_string($n)) $name = $n; }
        return $name;
    }

    /** The learner confirms the name to print. Once: a second confirmation is refused. */
    public static function confirmName(int $certId, int $userId, string $name): array
    {
        $cert = self::get($certId);
        if (!$cert || (int) $cert['user_id'] !== $userId) return ['ok' => false, 'code' => 'missing', 'error' => 'No such certificate.'];
        if (self::isRevoked($cert)) return ['ok' => false, 'code' => 'revoked', 'error' => 'This certificate has been withdrawn.'];
        if ((string) ($cert['name_confirmed_at'] ?? '') !== '') return ['ok' => false, 'code' => 'already', 'error' => 'The name on this certificate is already confirmed. Contact the Academy to change it.'];
        $name = self::cleanName($name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) return ['ok' => false, 'code' => 'name', 'error' => 'Enter your full name as it should be printed (up to ' . self::NAME_MAX . ' characters).'];
        $st = Database::pdo()->prepare("UPDATE certificates SET printed_name = ?, name_confirmed_at = ? WHERE id = ? AND (name_confirmed_at IS NULL OR name_confirmed_at = '')");
        $st->execute([$name, self::now(), $certId]);
        if ($st->rowCount() < 1) return ['ok' => false, 'code' => 'already', 'error' => 'The name on this certificate is already confirmed.'];
        self::event($cert, 'name_confirmed', '', 'printed name: ' . $name, (string) ($cert['email'] ?? 'learner'));
        return ['ok' => true, 'name' => $name];
    }

    /** Staff correct the printed name, with a reason. */
    public static function correctName(int $certId, string $name, string $reason, string $actor = ''): array
    {
        $cert = self::get($certId);
        if (!$cert) return ['ok' => false, 'code' => 'missing', 'error' => 'No such certificate.'];
        if (!self::reasonOk($reason)) return ['ok' => false, 'code' => 'reason', 'error' => 'Write the reason for the correction (at least ' . self::REASON_MIN . ' characters).'];
        $name = self::cleanName($name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX) return ['ok' => false, 'code' => 'name', 'error' => 'Enter the name as it should be printed (up to ' . self::NAME_MAX . ' characters).'];
        $old = (string) ($cert['printed_name'] ?? '') ?: (string) $cert['learner'];
        Database::pdo()->prepare('UPDATE certificates SET printed_name = ?, name_confirmed_at = COALESCE(name_confirmed_at, ?) WHERE id = ?')->execute([$name, self::now(), $certId]);
        self::event($cert, 'name_corrected', $reason, 'from "' . $old . '" to "' . $name . '"', $actor);
        return ['ok' => true, 'cert' => self::get($certId)];
    }

    /** The name to print: the confirmed one, else the account name. */
    public static function printedName(array $cert, string $fallback): string
    {
        $n = trim((string) ($cert['printed_name'] ?? ''));
        return $n !== '' ? $n : $fallback;
    }

    /**
     * What the certificate states beyond the name and title: the final grade
     * (recorded at issue), the hours of learning (sum of lesson durations)
     * and the course's learning outcomes (courses.outcomes, one per line).
     *
     * @return array{grade_line:string, hours_line:string, outcomes:list<string>}
     */
    public static function content(array $cert): array
    {
        $db = Database::pdo();
        $courseId = (int) $cert['course_id'];
        $grade = $cert['grade_pct'] ?? null;
        if ($grade === null || $grade === '') $grade = self::coursewareGrade($cert);
        $gradeLine = $grade !== null && $grade !== '' ? 'with a final grade of ' . self::num((float) $grade) . '%' : '';
        $st = $db->prepare('SELECT COALESCE(SUM(duration_min), 0) FROM lessons WHERE course_id = ?'); $st->execute([$courseId]);
        $hoursLine = self::hoursLine((int) $st->fetchColumn());
        $st = $db->prepare('SELECT outcomes FROM courses WHERE id = ?'); $st->execute([$courseId]);
        $outcomes = array_values(array_filter(array_map(static fn($l) => trim((string) preg_replace('/^[\-\*•·\s]+/u', '', $l)), preg_split('/\r?\n/', (string) $st->fetchColumn()) ?: []), static fn($l) => $l !== ''));
        return ['grade_line' => $gradeLine, 'hours_line' => $hoursLine, 'outcomes' => array_slice($outcomes, 0, 6)];
    }

    /** "12 hours of learning", "1.5 hours…", "45 minutes…", or '' for none. */
    public static function hoursLine(int $minutes): string
    {
        if ($minutes <= 0) return '';
        if ($minutes < 60) return $minutes . ' minutes of learning';
        $h = round($minutes / 30) / 2;   // nearest half hour
        return self::num($h) . ' hour' . ($h == 1.0 ? '' : 's') . ' of learning';
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    }

    /**
     * The grade a courseware-graded course (quizzes and assignments in its
     * lessons) was passed with. Team-graded courses store theirs at issue
     * (grade_pct); a courseware grade is a best score, which only rises, so
     * reading it when the certificate is drawn gives the same figure.
     */
    public static function coursewareGrade(array $cert): ?float
    {
        try {
            $st = Database::pdo()->prepare('SELECT * FROM courses WHERE id = ?'); $st->execute([(int) $cert['course_id']]);
            $course = $st->fetch(PDO::FETCH_ASSOC);
            if (!$course) return null;
            $g = (new LmsCourseware())->grades((int) $cert['user_id'], $course);
            /* Only a grade the course was actually passed with: an override issue
               for somebody who never sat the quizzes must not print "0%". */
            if ((int) ($g['graded_count'] ?? 0) > 0 && !empty($g['passed']) && isset($g['overall']) && $g['overall'] !== null) return (float) $g['overall'];
        } catch (Throwable $e) { error_log('[certregister] courseware grade: ' . $e->getMessage()); }
        return null;
    }

    /* ══ The register ═════════════════════════════════════════════════════ */

    public const SORTS = [
        'issued' => 'c.issued_at', 'learner' => 'u.name', 'course' => 'co.title', 'status' => 'c.status', 'serial' => 'c.serial',
    ];

    /**
     * Every certificate, filtered and paged on the server.
     * $f: q (learner name/email or serial), course (id), status (valid|revoked),
     *     from / to (issued date, Y-m-d), user (id), sort, dir, page, per.
     *
     * @return array{rows:list<array>, total:int, page:int, per:int, pages:int}
     */
    public static function list(array $f): array
    {
        self::ensure();
        [$where, $args] = self::where($f);
        $db = Database::pdo();
        $from = ' FROM certificates c JOIN lms_users u ON u.id = c.user_id JOIN courses co ON co.id = c.course_id';
        $st = $db->prepare('SELECT COUNT(*)' . $from . $where); $st->execute($args);
        $total = (int) $st->fetchColumn();
        $per = max(1, min(100, (int) ($f['per'] ?? 25)));
        $pages = max(1, (int) ceil($total / $per));
        $page = max(1, min($pages, (int) ($f['page'] ?? 1)));
        $sort = self::SORTS[(string) ($f['sort'] ?? '')] ?? 'c.issued_at';
        $dir = strtolower((string) ($f['dir'] ?? '')) === 'asc' ? 'ASC' : 'DESC';
        $st = $db->prepare('SELECT c.id, c.user_id, c.course_id, c.serial, c.issued_at, c.grade_pct, c.status, c.revoked_at, c.revoked_by, c.revoke_reason,
                c.printed_name, c.name_confirmed_at, c.issued_by, c.issue_reason, u.name AS learner, u.email, co.title AS course, co.slug AS course_slug'
            . $from . $where . " ORDER BY $sort $dir, c.id DESC LIMIT ? OFFSET ?");
        $i = 1;
        foreach ($args as $a) $st->bindValue($i++, $a);
        $st->bindValue($i++, $per, PDO::PARAM_INT); $st->bindValue($i, ($page - 1) * $per, PDO::PARAM_INT);
        $st->execute();
        return ['rows' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total, 'page' => $page, 'per' => $per, 'pages' => $pages];
    }

    /** @return array{0:string,1:list<mixed>} */
    private static function where(array $f): array
    {
        $w = []; $a = [];
        $q = trim(mb_substr((string) ($f['q'] ?? ''), 0, 80));
        if ($q !== '') {
            $like = '%' . strtr(mb_strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $w[] = "(LOWER(u.name) LIKE ? ESCAPE '!' OR LOWER(u.email) LIKE ? ESCAPE '!' OR LOWER(c.serial) LIKE ? ESCAPE '!' OR LOWER(COALESCE(c.printed_name, '')) LIKE ? ESCAPE '!')";
            array_push($a, $like, $like, $like, $like);
        }
        if ((int) ($f['course'] ?? 0) > 0) { $w[] = 'c.course_id = ?'; $a[] = (int) $f['course']; }
        if ((int) ($f['user'] ?? 0) > 0) { $w[] = 'c.user_id = ?'; $a[] = (int) $f['user']; }
        $s = (string) ($f['status'] ?? '');
        if ($s === 'revoked') $w[] = "c.status = 'revoked'";
        elseif ($s === 'valid') $w[] = "(c.status IS NULL OR c.status <> 'revoked')";
        foreach (['from' => '>=', 'to' => '<'] as $k => $op) {
            $d = (string) ($f[$k] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) continue;
            $w[] = "c.issued_at $op ?";
            $a[] = $k === 'to' ? gmdate('Y-m-d', strtotime($d . ' +1 day')) . ' 00:00:00' : $d . ' 00:00:00';
        }
        return [$w ? ' WHERE ' . implode(' AND ', $w) : '', $a];
    }
}
