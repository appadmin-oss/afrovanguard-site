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
            $st = NgvDb::pdo()->prepare('SELECT * FROM ngv_applications WHERE member_id = ? ORDER BY id DESC');
            $st->execute([$memberId]);
            $apps = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
        /* A vanguard enrolled without an application can still have a guarantor
           seen at the console (lib/NgvGuarantor); their age is then from the
           birth year the office recorded. */
        if (!$apps && !(class_exists('NgvGuarantor') && NgvGuarantor::isMinor($memberId))) return [];
        /* Every application counts, not only the latest: a re-application that
           left out the date of birth, or whose guardian has not confirmed yet,
           does not hide a child's age or the guardian already proved on an
           earlier one. The age comes from an application with a date of birth
           if any has one. */
        $withDob = array_values(array_filter($apps, static fn($a) => NgvMember::ageFromDob((string) ($a['dob'] ?? '')) !== null));
        if ($apps && !NgvMember::isMinorNow($withDob[0] ?? $apps[0])) return [];
        $own = []; $proved = [];
        try { $st = Database::pdo()->prepare('SELECT email FROM lms_users WHERE id = ?'); $st->execute([$memberId]); $own[] = mb_strtolower(trim((string) $st->fetchColumn())); } catch (Throwable $e) {}
        if (class_exists('NgvGuarantor')) {
            $cg = NgvGuarantor::of($memberId);
            if ($cg['source'] === 'console') $proved[] = $cg['email'];   // seen in person, with ID
        }
        foreach ($apps as $app) {
            $own[] = mb_strtolower(trim((string) ($app['email'] ?? '')));
            /* Each address counts only by its own proof: the link proves guardian_email,
               the desk proves the guarantor's (which, for a child, it also wrote there). */
            if (trim((string) ($app['guardian_confirmed_at'] ?? '')) !== '') $proved[] = (string) ($app['guardian_email'] ?? '');
            if (trim((string) ($app['g_present_at'] ?? '')) !== '') $proved[] = (string) ($app['g_email'] ?? '');
        }
        $out = [];
        foreach ($proved as $e) {
            $e = mb_strtolower(trim($e));
            if ($e !== '' && !in_array($e, $own, true) && filter_var($e, FILTER_VALIDATE_EMAIL) && !in_array($e, $out, true)) $out[] = $e;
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
