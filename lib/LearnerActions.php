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
 * Owner: academy. Runbook: docs/enforcement.md, "Fairness audit fixes", batch G.
 */
declare(strict_types=1);

final class LearnerActions
{
    public const REASON_MIN = 10;

    /** @param array $course a row with id and title */
    public static function revokeCertificate(LmsRepository $lms, int $userId, array $course, string $reason, int $by): array
    {
        if ($no = self::refuse($userId, $by, $reason)) return $no;
        $cert = $lms->getCertificate($userId, (int) $course['id']);
        if (!$cert) return ['ok' => false, 'error' => 'They hold no certificate for this course.'];
        $lms->revokeCertificate($userId, (int) $course['id']);
        $title = 'Your certificate for ' . self::title($course) . ' has been withdrawn';
        self::record('cert_revoke', $userId, $course, 'Serial ' . (string) ($cert['serial'] ?? '') . ' — ' . $reason, $by);
        self::tell($userId, $title, 'Why: ' . trim($reason) . ' It no longer verifies. If you think this is wrong, reply to this message or write to the Academy: a person who did not withdraw it will look at it.');
        return ['ok' => true];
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

    /** Issue by hand, skipping the completion check: never to oneself. */
    public static function issueCertificate(LmsRepository $lms, int $userId, array $course, int $by): array
    {
        if ($userId <= 0) return ['ok' => false, 'error' => 'No such learner.'];
        if ($by > 0 && $by === $userId) return ['ok' => false, 'code' => 'own_account', 'error' => 'This is your own account. Another member of staff issues it.'];
        $had = $lms->getCertificate($userId, (int) $course['id']);
        $cert = $lms->adminIssueCertificate($userId, (int) $course['id']);
        if (!$cert) return ['ok' => false, 'error' => 'The certificate could not be issued.'];
        if (!$had) self::record('cert_issue', $userId, $course, 'Issued by hand (completion check skipped) — serial ' . (string) ($cert['serial'] ?? ''), $by);
        return ['ok' => true, 'serial' => $cert['serial'] ?? null];
    }

    private static function refuse(int $userId, int $by, string $reason): ?array
    {
        if ($userId <= 0) return ['ok' => false, 'error' => 'No such learner.'];
        if ($by > 0 && $by === $userId) return ['ok' => false, 'code' => 'own_account', 'error' => 'This is your own account. Another member of staff does this.'];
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
