<?php
/**
 * Guardians — who to copy when something adverse happens to a member under 18.
 *
 * A fine, a damage charge or a sanction against a child is told to the child
 * AND to their parent or guardian. Only an address the guardian has proved is
 * theirs counts: one they confirmed by the emailed link
 * (NgvMember::confirmGuardian) or one recorded at the desk with the guardian
 * standing there (NgvRegistration::guarantorSeen). An address the applicant
 * merely typed is not used — a typo would send a child's fine to a stranger.
 *
 * The age is read from the date of birth on the member's NGV application, or
 * from the age typed on an older one plus the years since (NgvMember::
 * isMinorNow); an adult gets no copy.
 */
declare(strict_types=1);

final class Guardians
{
    /** @return list<string> verified guardian addresses for a member under 18; [] otherwise */
    public static function emailsFor(int $memberId): array
    {
        if ($memberId <= 0 || !class_exists('NgvDb') || !class_exists('NgvMember')) return [];
        try {
            $st = NgvDb::pdo()->prepare('SELECT * FROM ngv_applications WHERE member_id = ? ORDER BY id DESC LIMIT 1');
            $st->execute([$memberId]);
            $app = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
        if (!$app || !NgvMember::isMinorNow($app)) return [];
        /* Each address counts only by its own proof: the link proves guardian_email,
           the desk proves the guarantor's (which, for a child, it also wrote there). */
        $proved = [];
        if (trim((string) ($app['guardian_confirmed_at'] ?? '')) !== '') $proved[] = (string) ($app['guardian_email'] ?? '');
        if (trim((string) ($app['g_present_at'] ?? '')) !== '') $proved[] = (string) ($app['g_email'] ?? '');
        $own = mb_strtolower(trim((string) ($app['email'] ?? '')));
        $out = [];
        foreach ($proved as $e) {
            $e = mb_strtolower(trim($e));
            if ($e !== '' && $e !== $own && filter_var($e, FILTER_VALIDATE_EMAIL) && !in_array($e, $out, true)) $out[] = $e;
        }
        return $out;
    }

    /** Copy an adverse notice to a minor's guardians. Returns how many were sent. */
    public static function copy(int $memberId, string $subject, string $html): int
    {
        if (!class_exists('Mailer')) return 0;
        $n = 0;
        foreach (self::emailsFor($memberId) as $to) {
            try {
                if (@Mailer::send($to, $subject . ' (your child’s account)',
                    '<p>You are receiving this as the parent or guardian on record. It is a copy of what was sent to them.</p>' . $html)) $n++;
            } catch (Throwable $e) {
                error_log('[guardians] mail: ' . $e->getMessage());
            }
        }
        return $n;
    }
}
