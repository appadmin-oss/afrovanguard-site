<?php
/**
 * NgvGuarantor — every vanguard has a guarantor on record, seen in person.
 *
 * A vanguard registered at the CACENTRE desk brought their guarantor, and the
 * desk recorded them on the application (NgvRegistration::guarantorSeen). But
 * a vanguard enrolled another way — before the desk existed, from NGG, by
 * staff — may have none, or one only named on a form and never seen. This
 * makes the gap visible and closable:
 *
 *   • of($memberId): the guarantor on record and how far they are proved —
 *     'seen' (in person, with ID), 'named' (on a form, never seen) or 'none'.
 *     A guarantor recorded at the console (table ngv_guarantors) wins over
 *     one on an older application: it is the newer word.
 *   • record(): staff record or replace a vanguard's guarantor, seen in person
 *     with their ID. The same rules as the form: a child's guarantor is their
 *     parent or guardian, with an email; the email is not the vanguard's own.
 *   • missing(): active and paused vanguards without a guarantor seen. The
 *     console and the register list them; nothing is blocked.
 *   • A child's guarantor recorded here is also the guardian copied on
 *     adverse notices (lib/Guardians.php), because they were seen.
 */
declare(strict_types=1);

final class NgvGuarantor
{
    public const STATES = ['seen' => 'Seen in person', 'named' => 'Named, not yet seen', 'none' => 'None on record'];

    public static function ensure(): void
    {
        static $done = false;
        if ($done) return;
        Database::execSchema(NgvDb::pdo(), "CREATE TABLE IF NOT EXISTS ngv_guarantors (
          id                   INTEGER PRIMARY KEY AUTOINCREMENT,
          member_id            INTEGER NOT NULL DEFAULT 0,
          g_name               VARCHAR(120) NOT NULL DEFAULT '',
          g_relationship       VARCHAR(24) NOT NULL DEFAULT '',
          g_relationship_other VARCHAR(80) NOT NULL DEFAULT '',
          g_phone              VARCHAR(40) NOT NULL DEFAULT '',
          g_email              VARCHAR(160) NOT NULL DEFAULT '',
          id_seen              VARCHAR(120) NOT NULL DEFAULT '',
          seen_at              VARCHAR(19) NOT NULL DEFAULT '',
          recorded_by          VARCHAR(120) NOT NULL DEFAULT '',
          created_at           VARCHAR(19) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_ngv_guar_member ON ngv_guarantors (member_id, id)");
        $done = true;
    }

    /**
     * The guarantor on record for a member.
     * @return array{state:string, name:string, relationship:string, phone:string, email:string, seen_at:string, source:string}
     */
    public static function of(int $memberId): array
    {
        $none = ['state' => 'none', 'name' => '', 'relationship' => '', 'phone' => '', 'email' => '', 'seen_at' => '', 'source' => ''];
        if ($memberId <= 0) return $none;
        self::ensure();
        try {
            $st = NgvDb::pdo()->prepare('SELECT * FROM ngv_guarantors WHERE member_id = ? ORDER BY id DESC LIMIT 1');
            $st->execute([$memberId]);
            if ($g = $st->fetch(PDO::FETCH_ASSOC)) {
                return ['state' => 'seen', 'name' => (string) $g['g_name'], 'relationship' => NgvRegistration::relationshipLabel($g),
                        'phone' => (string) $g['g_phone'], 'email' => (string) $g['g_email'], 'seen_at' => (string) $g['seen_at'], 'source' => 'console'];
            }
            $st = NgvDb::pdo()->prepare("SELECT * FROM ngv_applications WHERE member_id = ? AND g_name <> '' ORDER BY (CASE WHEN g_present_at <> '' THEN 0 ELSE 1 END), id DESC LIMIT 1");
            $st->execute([$memberId]);
            if ($a = $st->fetch(PDO::FETCH_ASSOC)) {
                $seen = trim((string) ($a['g_present_at'] ?? ''));
                return ['state' => $seen !== '' ? 'seen' : 'named', 'name' => (string) $a['g_name'], 'relationship' => NgvRegistration::relationshipLabel($a),
                        'phone' => (string) $a['g_phone'], 'email' => (string) $a['g_email'], 'seen_at' => $seen, 'source' => 'application'];
            }
        } catch (Throwable $e) { error_log('[ngv] guarantor of #' . $memberId . ': ' . $e->getMessage()); }
        return $none;
    }

    /** Under 18 today: from their application if any, else the birth year the office recorded. */
    public static function isMinor(int $memberId): bool
    {
        try {
            $st = NgvDb::pdo()->prepare('SELECT * FROM ngv_applications WHERE member_id = ? ORDER BY id DESC');
            $st->execute([$memberId]);
            $apps = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $withDob = array_values(array_filter($apps, static fn($a) => NgvMember::ageFromDob((string) ($a['dob'] ?? '')) !== null));
            if ($withDob || $apps) return NgvMember::isMinorNow($withDob[0] ?? $apps[0]);
            $st = Database::pdo()->prepare('SELECT birth_year, birthday FROM lms_users WHERE id = ?');
            $st->execute([$memberId]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            $y = (int) ($u['birth_year'] ?? 0);
            if ($y < 1900) return false;
            $md = (string) ($u['birthday'] ?? '');
            $dob = preg_match('/^\d{2}-\d{2}$/', $md) ? sprintf('%04d-%s', $y, $md) : sprintf('%04d-12-31', $y);
            $age = NgvMember::ageFromDob($dob);
            return $age !== null && $age < 18;
        } catch (Throwable $e) { return false; }
    }

    /** Staff record (or replace) a vanguard's guarantor, seen in person with their ID. */
    public static function record(int $memberId, array $g, string $idSeen, string $by): array
    {
        self::ensure();
        $p = NgvMember::participant($memberId);
        if (!$p) return ['ok' => false, 'error' => 'Not a NextGen Vanguard participant.'];
        $idSeen = mb_substr(trim($idSeen), 0, 120);
        if ($idSeen === '') return ['ok' => false, 'error' => 'Say which ID of the guarantor’s you saw. A guarantor is recorded only once seen in person.'];
        $u = class_exists('MemberRoster') ? (MemberRoster::get($memberId) ?? []) : [];
        $minor = self::isMinor($memberId);
        $c = NgvRegistration::cleanGuarantor($g, $minor, (string) ($u['email'] ?? ''));
        if (empty($c['ok'])) return ['ok' => false, 'error' => str_replace(['knows you', 'Your guarantor', 'You are under 18', 'your guarantor', 'your parent', 'about your application'], ['knows them', 'The guarantor', 'They are under 18', 'the guarantor', 'their parent', 'about this'], (string) $c['error'])];
        $own = substr((string) preg_replace('/\D/', '', (string) ($u['phone'] ?? '')), -10);
        if ($own !== '' && substr((string) preg_replace('/\D/', '', $c['g']['g_phone']), -10) === $own) return ['ok' => false, 'error' => 'The guarantor’s phone must be their own, not the vanguard’s.'];
        $now = gmdate('Y-m-d H:i:s');
        NgvDb::pdo()->prepare('INSERT INTO ngv_guarantors (member_id, g_name, g_relationship, g_relationship_other, g_phone, g_email, id_seen, seen_at, recorded_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$memberId, $c['g']['g_name'], $c['g']['g_relationship'], $c['g']['g_relationship_other'], $c['g']['g_phone'], $c['g']['g_email'], $idSeen, $now, mb_substr($by, 0, 120), $now]);
        return ['ok' => true, 'minor' => $minor];
    }

    /**
     * Active and paused vanguards without a guarantor seen in person.
     * @return list<array{member_id:int, name:string, state:string}>
     */
    public static function missing(int $limit = 500): array
    {
        self::ensure();
        $out = [];
        try {
            foreach (NgvDb::pdo()->query("SELECT member_id, name FROM ngv_participants WHERE status IN ('active','paused') ORDER BY name, member_id LIMIT 5000")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $p) {
                $g = self::of((int) $p['member_id']);
                if ($g['state'] !== 'seen') $out[] = ['member_id' => (int) $p['member_id'], 'name' => (string) $p['name'], 'state' => $g['state']];
                if (count($out) >= $limit) break;
            }
        } catch (Throwable $e) { error_log('[ngv] guarantor missing: ' . $e->getMessage()); }
        return $out;
    }
}
