<?php
/**
 * lib/LearnerActions.php — what staff do to one learner on a course, done
 * with a reason, a notice and a record.
 *
 * Revoking a certificate, resetting progress and unenrolling each take
 * something a learner earned. They used to run on one click with nothing
 * written down and nobody told: a certificate simply stopped verifying.
 * Now each needs a reason the learner reads, is refused on one's own
 * account, is audited with that reason, and tells the learner. Issuing a
 * certificate by hand (it skips the completion check) is refused on one's
 * own account and audited too.
 *
 * Certificates: the change itself is made by the certificate register
 * (lib/CertRegister.php), which keeps every certificate and its history;
 * this class adds the own-account refusal and the notice to the learner.
 *
 * Owner: academy. Runbooks: docs/enforcement.md, "Fairness audit fixes",
 * batch G; docs/academy/people-and-certificates.md.
 */
declare(strict_types=1);

final class LearnerActions
{
    public const REASON_MIN = 10;

    /**
     * Revoke a learner's certificate for a course. The guards are this
     * class's (a reason the learner reads, never on one's own account, the
     * learner is told); the change itself is the certificate register's
     * (lib/CertRegister.php): the row is kept with status revoked, who and
     * why, and verify.php shows "Revoked" without the reason.
     * @param array $course a row with id and title
     */
    public static function revokeCertificate(LmsRepository $lms, int $userId, array $course, string $reason, int $by): array
    {
        if ($no = self::refuse($userId, $by, $reason)) return $no;
        $cert = $lms->getCertificate($userId, (int) $course['id']);
        if (!$cert) return ['ok' => false, 'code' => 'missing', 'error' => 'They hold no certificate for this course.'];
        $r = $lms->revokeCertificate($userId, (int) $course['id'], $reason, self::actor($by));
        if (empty($r['ok'])) return $r;
        self::afterRevoke($userId, $course, (string) ($cert['serial'] ?? ''), $reason, $by);
        return ['ok' => true];
    }

    /** The register's revoke and reinstate by certificate id (Studio > Learners & certificates), with the same guards. */
    public static function revokeCertificateById(int $certId, string $reason, int $by): array
    {
        $cert = CertRegister::get($certId);
        if (!$cert) return ['ok' => false, 'code' => 'missing', 'error' => 'No such certificate.'];
        if ($no = self::refuse((int) $cert['user_id'], $by, $reason)) return $no;
        $r = CertRegister::revoke($certId, $reason, self::actor($by));
        if (empty($r['ok'])) return $r;
        self::afterRevoke((int) $cert['user_id'], self::course((int) $cert['course_id']), (string) ($cert['serial'] ?? ''), $reason, $by);
        return $r;
    }

    public static function reinstateCertificateById(int $certId, string $reason, int $by): array
    {
        $cert = CertRegister::get($certId);
        if (!$cert) return ['ok' => false, 'code' => 'missing', 'error' => 'No such certificate.'];
        if ($by > 0 && $by === (int) $cert['user_id'] && !AdminRoles::alone($by, 'academy', 'Reinstated their own certificate', 'cert:' . $certId)) return ['ok' => false, 'code' => 'own_account', 'error' => 'This is your own account. Another member of staff does this.'];
        $r = CertRegister::reinstate($certId, $reason, self::actor($by));
        if (!empty($r['ok'])) {
            $course = self::course((int) $cert['course_id']);
            self::record('cert_reinstate', (int) $cert['user_id'], $course, 'Serial ' . (string) ($cert['serial'] ?? '') . ' — ' . $reason, $by);
            self::tell((int) $cert['user_id'], 'Your certificate for ' . self::title($course) . ' is valid again', 'Why: ' . trim($reason) . ' It verifies again from today.');
        }
        return $r;
    }

    private static function afterRevoke(int $userId, array $course, string $serial, string $reason, int $by): void
    {
        self::record('cert_revoke', $userId, $course, 'Serial ' . $serial . ' — ' . $reason, $by);
        self::tell($userId, 'Your certificate for ' . self::title($course) . ' has been withdrawn',
            'Why: ' . trim($reason) . ' It no longer verifies. If you think this is wrong, reply to this message or write to the Academy: a person who did not withdraw it will look at it.');
    }

    private static function actor(int $by): string
    {
        return $by > 0 ? 'user#' . $by : '';
    }

    /** @return array{id:int,title:string} */
    private static function course(int $courseId): array
    {
        $st = Database::pdo()->prepare('SELECT title FROM courses WHERE id = ?');
        $st->execute([$courseId]);
        return ['id' => $courseId, 'title' => (string) ($st->fetchColumn() ?: '')];
    }

    public static function resetProgress(LmsRepository $lms, int $userId, array $course, string $reason, int $by): array
    {
        if ($no = self::refuse($userId, $by, $reason)) return $no;
        $lms->resetProgress($userId, (int) $course['id']);
        self::record('roster_reset', $userId, $course, $reason, $by);
        self::tell($userId, 'Your progress in ' . self::title($course) . ' has been reset',
            'Your lessons, quiz attempts and submissions in this course were cleared. Why: ' . trim($reason) . ' If you think this is wrong, write to the Academy.');
        return ['ok' => true];
    }

    public static function unenrol(LmsRepository $lms, int $userId, array $course, string $reason, int $by): array
    {
        if ($no = self::refuse($userId, $by, $reason)) return $no;
        $lms->unenrol($userId, (int) $course['id']);
        self::record('roster_unenrol', $userId, $course, $reason, $by);
        self::tell($userId, 'You have been unenrolled from ' . self::title($course),
            'Your place and your progress in this course were removed. Why: ' . trim($reason) . ' If you think this is wrong, write to the Academy.');
        return ['ok' => true];
    }

    /**
     * Staff issue: never to oneself, and through the certificate register,
     * which asks for a reason and checks the requirements (an override needs
     * its own written reason). Audited here and in the register.
     */
    public static function issueCertificate(LmsRepository $lms, int $userId, array $course, int $by, string $reason = '', bool $override = false, string $overrideReason = ''): array
    {
        if ($userId <= 0) return ['ok' => false, 'error' => 'No such learner.'];
        if ($by > 0 && $by === $userId && !AdminRoles::alone($by, 'academy', 'Issued themselves a certificate for course ' . (int) ($course['id'] ?? 0), 'user:' . $userId)) return ['ok' => false, 'code' => 'own_account', 'error' => 'This is your own account. Another member of staff issues it.'];
        $r = CertRegister::issue($userId, (int) $course['id'], $reason, $override, $overrideReason, self::actor($by));
        if (empty($r['ok'])) return $r;
        if (trim((string) ($course['title'] ?? '')) === '') $course = self::course((int) $course['id']);
        $serial = (string) ($r['cert']['serial'] ?? '');
        self::record('cert_issue', $userId, $course, ($override ? 'Issued by hand, requirements overridden: ' . trim($overrideReason) : 'Issued by hand') . ' — serial ' . $serial . ' — ' . trim($reason), $by);
        return $r + ['serial' => $serial];
    }

    private static function refuse(int $userId, int $by, string $reason): ?array
    {
        if ($userId <= 0) return ['ok' => false, 'error' => 'No such learner.'];
        if ($by > 0 && $by === $userId && !AdminRoles::alone($by, 'academy', 'Acted on their own learner record', 'user:' . $userId)) return ['ok' => false, 'code' => 'own_account', 'error' => 'This is your own account. Another member of staff does this.'];
        if (mb_strlen(trim($reason)) < self::REASON_MIN) return ['ok' => false, 'code' => 'reason', 'error' => 'Say why — the learner reads it (at least ' . self::REASON_MIN . ' characters).'];
        return null;
    }

    private static function title(array $course): string
    {
        return trim((string) ($course['title'] ?? '')) ?: 'a course';
    }

    private static function record(string $action, int $userId, array $course, string $detail, int $by): void
    {
        if (!class_exists('AdminAudit')) return;
        try { AdminAudit::log('academy', $action, 'user#' . $userId, self::title($course) . ': ' . mb_substr(trim($detail), 0, 300), null, $by > 0 ? 'user#' . $by : 'admin'); }
        catch (Throwable $e) { error_log('[learner] audit: ' . $e->getMessage()); }
    }

    private static function tell(int $userId, string $title, string $body): void
    {
        if (class_exists('Notifications')) {
            try { Notifications::push($userId, 'info', $title, mb_substr($body, 0, 590), '/academy/', 'learner:' . md5($title . $body)); } catch (Throwable $e) {}
        }
        if (!class_exists('Mailer')) return;
        try {
            $st = Database::pdo()->prepare('SELECT name, email FROM lms_users WHERE id = ?');
            $st->execute([$userId]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if (!$u || !filter_var((string) $u['email'], FILTER_VALIDATE_EMAIL)) return;
            $h = static fn(string $x): string => htmlspecialchars($x, ENT_QUOTES, 'UTF-8');
            Mailer::send((string) $u['email'], $title, '<p>Hello ' . $h((string) $u['name']) . ',</p><p><b>' . $h($title) . '</b></p><p>' . $h($body) . '</p>');
        } catch (Throwable $e) { error_log('[learner] mail: ' . $e->getMessage()); }
    }
}
