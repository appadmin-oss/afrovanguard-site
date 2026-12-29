<?php
/**
 * lib/AccessReview.php — who still needs Studio access, and who covers for whom.
 *
 * Audit 2026-12-05, finding 13 (P5, joiner–mover–leaver): nobody could say
 * when an admin last used their access, an admin who left kept it until
 * somebody remembered, and work owned by someone on leave sat until they came
 * back. This is the record and the routine:
 *
 *   · Last used: every Studio request a person makes stamps the day (at most
 *     once every ten minutes), and the activity trail fills in what came
 *     before. lastUsed() is the later of the two.
 *   · Dormant: on the team and not used for DORMANT_DAYS (or never).
 *   · No recent second factor: not enrolled, or not used for MFA_STALE_DAYS.
 *   · Orphan Super Admin: a Super Admin whose member account is missing or not
 *     active, so nobody can actually sign in as them. They still count towards
 *     "two Super Admins", which is the danger.
 *   · Quarterly attestation: each quarter a Super Admin confirms every admin
 *     (keep, or remove). Removing goes through AdminRoles::revoke, so the last
 *     Super Admin and two-person rules still hold. Nobody attests their own
 *     access when another Super Admin exists.
 *   · Away and cover: an admin away names who covers; the cover is told what
 *     of theirs is late (Nudges::staffDigest), and the board shows it.
 *   · The daily list to Super Admins (Nudges::accessDigest) names the dormant,
 *     those without a recent factor, orphans and the attestations still due.
 */
declare(strict_types=1);

final class AccessReview
{
    public const DORMANT_DAYS = 45;
    public const MFA_STALE_DAYS = 30;
    public const TOUCH_EVERY = 600;
    public const DECISIONS = ['keep' => 'Keep as is', 'remove' => 'Remove from the team'];
    /** For tests. */
    public static ?int $now = null;

    private static function t(): int { return self::$now ?? time(); }
    private static function at(int $t): string { return gmdate('Y-m-d H:i:s', $t); }

    public static function ensure(): void
    {
        static $done = false;
        if ($done) return;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS admin_last_seen (
          email    VARCHAR(191) PRIMARY KEY,
          last_at  VARCHAR(19) NOT NULL DEFAULT ''
        );
        CREATE TABLE IF NOT EXISTS access_reviews (
          id        INTEGER PRIMARY KEY AUTOINCREMENT,
          quarter   VARCHAR(7) NOT NULL DEFAULT '',
          email     VARCHAR(191) NOT NULL DEFAULT '',
          role      VARCHAR(16) NOT NULL DEFAULT '',
          caps      VARCHAR(120) NOT NULL DEFAULT '',
          decision  VARCHAR(10) NOT NULL DEFAULT '',
          note      VARCHAR(500) NOT NULL DEFAULT '',
          by_email  VARCHAR(191) NOT NULL DEFAULT '',
          at        VARCHAR(19) NOT NULL DEFAULT ''
        );
        CREATE UNIQUE INDEX IF NOT EXISTS idx_access_review ON access_reviews (quarter, email);
        CREATE TABLE IF NOT EXISTS admin_away (
          id        INTEGER PRIMARY KEY AUTOINCREMENT,
          email     VARCHAR(191) NOT NULL DEFAULT '',
          delegate  VARCHAR(191) NOT NULL DEFAULT '',
          from_day  VARCHAR(10) NOT NULL DEFAULT '',
          to_day    VARCHAR(10) NOT NULL DEFAULT '',
          note      VARCHAR(300) NOT NULL DEFAULT '',
          by_email  VARCHAR(191) NOT NULL DEFAULT '',
          ended_at  VARCHAR(19) NOT NULL DEFAULT '',
          created_at VARCHAR(19) NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS idx_admin_away ON admin_away (email)");
        $done = true;
    }

    /* ══ Last used ═══════════════════════════════════════════════════════════ */

    /** Stamp a Studio request. Cheap: one write at most every TOUCH_EVERY seconds. */
    public static function touch(string $email): void
    {
        $email = strtolower(trim($email));
        if ($email === '') return;
        try {
            self::ensure();
            $pdo = Database::pdo();
            $st = $pdo->prepare('SELECT last_at FROM admin_last_seen WHERE email = ?');
            $st->execute([$email]);
            $was = $st->fetchColumn();
            $now = self::at(self::t());
            if ($was === false) {
                $pdo->prepare('INSERT INTO admin_last_seen (email, last_at) VALUES (?, ?)')->execute([$email, $now]);
            } elseif ((int) strtotime((string) $was . ' UTC') < self::t() - self::TOUCH_EVERY) {
                $pdo->prepare('UPDATE admin_last_seen SET last_at = ? WHERE email = ?')->execute([$now, $email]);
            }
        } catch (Throwable $e) { error_log('[access] touch: ' . $e->getMessage()); }
    }

    /** The later of the last Studio request and the last thing done in the trail; '' if never. */
    public static function lastUsed(string $email): string
    {
        $email = strtolower(trim($email));
        self::ensure();
        $st = Database::pdo()->prepare('SELECT last_at FROM admin_last_seen WHERE email = ?');
        $st->execute([$email]);
        $a = (string) ($st->fetchColumn() ?: '');
        $b = '';
        try {
            $st = Database::pdo()->prepare('SELECT MAX(created_at) FROM lms_audit WHERE lower(actor) = ?');
            $st->execute([$email]);
            $b = (string) ($st->fetchColumn() ?: '');
        } catch (Throwable $e) { /* no trail yet */ }
        return max($a, $b);
    }

    private static function daysSince(string $at): ?int
    {
        if ($at === '') return null;
        $t = strtotime($at . ' UTC');
        return $t === false ? null : max(0, intdiv(self::t() - $t, 86400));
    }

    /* ══ Quarters ════════════════════════════════════════════════════════════ */

    public static function quarter(?int $t = null): string
    {
        $t = $t ?? self::t();
        return gmdate('Y', $t) . '-Q' . (intdiv((int) gmdate('n', $t) - 1, 3) + 1);
    }

    /* ══ The review ══════════════════════════════════════════════════════════ */

    /**
     * One row per admin: what they hold, when they last used it, their factor,
     * whether they are away, and this quarter's attestation.
     */
    public static function report(): array
    {
        self::ensure();
        $q = self::quarter();
        $att = [];
        $st = Database::pdo()->prepare('SELECT * FROM access_reviews WHERE quarter = ?');
        $st->execute([$q]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $att[strtolower((string) $r['email'])] = $r;
        $rows = [];
        foreach (AdminRoles::list() as $a) {
            $em = strtolower((string) $a['email']);
            $last = self::lastUsed($em);
            $days = self::daysSince($last);
            $mfa = class_exists('AdminMfa') ? AdminMfa::row($em) : [];
            $enrolled = trim((string) ($mfa['secret'] ?? '')) !== '';
            $mfaDays = self::daysSince((string) ($mfa['last_used'] ?? ''));
            $away = self::awayNow($em);
            $rows[] = [
                'email' => $em, 'role' => (string) $a['role'], 'caps' => (string) ($a['caps'] ?? ''), 'valid' => !empty($a['valid']),
                'added_by' => (string) ($a['added_by'] ?? ''), 'added_at' => (string) ($a['created_at'] ?? ''),
                'last_used' => $last, 'days_idle' => $days,
                'dormant' => ($days ?? self::daysSince((string) ($a['created_at'] ?? '')) ?? PHP_INT_MAX) >= self::DORMANT_DAYS,
                'mfa_enrolled' => $enrolled, 'mfa_last' => (string) ($mfa['last_used'] ?? ''),
                'mfa_stale' => !$enrolled || $mfaDays === null || $mfaDays >= self::MFA_STALE_DAYS,
                'orphan' => (string) $a['role'] === 'superadmin' && !self::accountActive($em),
                'away' => $away ? ['delegate' => (string) $away['delegate'], 'to' => (string) $away['to_day']] : null,
                'attested' => isset($att[$em]) ? ['decision' => (string) $att[$em]['decision'], 'by' => (string) $att[$em]['by_email'], 'at' => (string) $att[$em]['at'], 'note' => (string) $att[$em]['note']] : null,
            ];
        }
        return ['quarter' => $q, 'rows' => $rows];
    }

    private static function accountActive(string $email): bool
    {
        try {
            $st = Database::pdo()->prepare("SELECT status FROM lms_users WHERE lower(email) = ?");
            $st->execute([$email]);
            $s = $st->fetchColumn();
            return $s !== false && (string) $s === 'active';
        } catch (Throwable $e) { return false; }
    }

    /** Who still needs this quarter's attestation. */
    public static function pending(): array
    {
        return array_values(array_map(static fn($r) => $r['email'], array_filter(self::report()['rows'], static fn($r) => $r['attested'] === null)));
    }

    /**
     * A Super Admin confirms one admin for this quarter.
     * 'remove' takes them off the team through AdminRoles::revoke (its rules hold).
     */
    public static function attest(string $email, string $decision, string $note, string $by): array
    {
        self::ensure();
        $email = strtolower(trim($email)); $by = strtolower(trim($by));
        if (!isset(self::DECISIONS[$decision])) return ['ok' => false, 'error' => 'Choose keep or remove.'];
        if (AdminRoles::roleForEmail($by) !== 'superadmin') return ['ok' => false, 'code' => 'superadmin', 'error' => 'A Super Admin confirms access.'];
        $role = AdminRoles::roleForEmail($email);
        if ($role === '') return ['ok' => false, 'error' => 'That person is not on the team.'];
        if ($email === $by && !AdminRoles::alone($by, 'access', 'Confirmed their own access (' . $decision . ')', $email) && count(AdminRoles::superadmins()) > 1) return ['ok' => false, 'code' => 'own_account', 'error' => 'Another Super Admin confirms your own access.'];
        $note = trim($note);
        if ($decision === 'remove' && mb_strlen($note) < 5) return ['ok' => false, 'error' => 'Say why they are being removed.'];
        $q = self::quarter();
        $st = Database::pdo()->prepare('SELECT 1 FROM access_reviews WHERE quarter = ? AND email = ?');
        $st->execute([$q, $email]);
        if ($st->fetchColumn()) return ['ok' => false, 'error' => 'Already confirmed this quarter.'];
        if ($decision === 'remove') {
            $r = AdminRoles::revoke($email, $by);
            if (empty($r['ok'])) return $r;   // held for a second Super Admin, or refused: nothing attested yet
        }
        $caps = implode(',', AdminRoles::capsForEmail($email));
        Database::pdo()->prepare('INSERT INTO access_reviews (quarter, email, role, caps, decision, note, by_email, at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$q, $email, $role, $caps, $decision, mb_substr($note, 0, 500), $by, self::at(self::t())]);
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('admins', $decision === 'remove' ? 'access_review_remove' : 'access_review_keep', $email, 'Access review ' . $q . ': ' . self::DECISIONS[$decision] . ' (' . $role . ($caps !== '' ? '; ' . $caps : '') . ')' . ($note !== '' ? ' — ' . $note : ''), null, $by,
                $decision === 'remove' ? ['role' => ['from' => $role, 'to' => '']] : []); } catch (Throwable $e) {}
        }
        return ['ok' => true, 'quarter' => $q];
    }

    /* ══ Away and cover ══════════════════════════════════════════════════════ */

    /**
     * Set who covers while someone is away. The person themselves, or a Super Admin.
     * The cover must be on the team and not the same person.
     */
    public static function setAway(string $email, string $delegate, string $from, string $to, string $note, string $by): array
    {
        self::ensure();
        $email = strtolower(trim($email)); $delegate = strtolower(trim($delegate)); $by = strtolower(trim($by));
        if (AdminRoles::roleForEmail($email) === '') return ['ok' => false, 'error' => 'That person is not on the team.'];
        if ($by !== $email && AdminRoles::roleForEmail($by) !== 'superadmin') return ['ok' => false, 'code' => 'forbidden', 'error' => 'You set your own cover; a Super Admin sets anybody\'s.'];
        if ($delegate === '' || $delegate === $email || AdminRoles::roleForEmail($delegate) === '') return ['ok' => false, 'error' => 'Choose somebody else on the team to cover.'];
        $ok = static fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d . ' UTC') !== false;
        if (!$ok($from) || !$ok($to) || $to < $from) return ['ok' => false, 'error' => 'Give the first and last day away, in order.'];
        if ($to < gmdate('Y-m-d', self::t())) return ['ok' => false, 'error' => 'That time away is already over.'];
        if (self::awayOn($delegate, $from) || self::awayOn($delegate, $to)) return ['ok' => false, 'error' => 'The person covering is away then too.'];
        Database::pdo()->prepare('INSERT INTO admin_away (email, delegate, from_day, to_day, note, by_email, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$email, $delegate, $from, $to, mb_substr(trim($note), 0, 300), $by, self::at(self::t())]);
        $id = (int) Database::pdo()->lastInsertId();
        if (class_exists('AdminAudit')) { try { AdminAudit::log('admins', 'away_set', $email, 'Away ' . $from . ' to ' . $to . '; ' . $delegate . ' covers', null, $by); } catch (Throwable $e) {} }
        return ['ok' => true, 'id' => $id];
    }

    public static function endAway(int $id, string $by): array
    {
        self::ensure();
        $by = strtolower(trim($by));
        $st = Database::pdo()->prepare("SELECT * FROM admin_away WHERE id = ? AND ended_at = ''");
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['ok' => false, 'error' => 'No such time away.'];
        if ($by !== strtolower((string) $r['email']) && AdminRoles::roleForEmail($by) !== 'superadmin') return ['ok' => false, 'code' => 'forbidden', 'error' => 'You end your own time away; a Super Admin ends anybody\'s.'];
        Database::pdo()->prepare('UPDATE admin_away SET ended_at = ? WHERE id = ?')->execute([self::at(self::t()), $id]);
        if (class_exists('AdminAudit')) { try { AdminAudit::log('admins', 'away_end', (string) $r['email'], 'Back; cover by ' . $r['delegate'] . ' ended', null, $by); } catch (Throwable $e) {} }
        return ['ok' => true];
    }

    private static function awayOn(string $email, string $day): ?array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM admin_away WHERE email = ? AND ended_at = '' AND from_day <= ? AND to_day >= ? ORDER BY id DESC LIMIT 1");
        $st->execute([strtolower($email), $day, $day]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Is this person away today? */
    public static function awayNow(string $email): ?array
    {
        return self::awayOn($email, gmdate('Y-m-d', self::t()));
    }

    /** Who covers for this person today ('' if nobody, or they are here). */
    public static function coverFor(string $email): string
    {
        $a = self::awayNow($email);
        return $a ? (string) $a['delegate'] : '';
    }

    /** Current and coming time away, for the screen. */
    public static function awayList(): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("SELECT id, email, delegate, from_day, to_day, note FROM admin_away WHERE ended_at = '' AND to_day >= ? ORDER BY from_day, id");
        $st->execute([gmdate('Y-m-d', self::t())]);
        return array_map(static fn($r) => ['id' => (int) $r['id']] + $r, $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /* ══ The daily list for Super Admins ═════════════════════════════════════ */

    /** Lines for Nudges::accessDigest. Empty when there is nothing to say. */
    public static function digestLines(): array
    {
        $rep = self::report();
        $lines = [];
        $dorm = array_filter($rep['rows'], static fn($r) => $r['dormant']);
        $nomfa = array_filter($rep['rows'], static fn($r) => $r['mfa_stale']);
        $orph = array_filter($rep['rows'], static fn($r) => $r['orphan']);
        $name = static fn($r) => $r['email'] . ' (' . $r['role'] . ($r['days_idle'] === null ? ', never used' : ', ' . $r['days_idle'] . ' days') . ')';
        if ($orph) $lines[] = 'Super Admins nobody can sign in as (' . count($orph) . '): ' . implode(', ', array_map(static fn($r) => $r['email'], $orph)) . '. They still count towards two Super Admins.';
        if ($dorm) $lines[] = 'Not used for ' . self::DORMANT_DAYS . ' days (' . count($dorm) . '): ' . implode(', ', array_map($name, array_slice(array_values($dorm), 0, 8))) . (count($dorm) > 8 ? ' and ' . (count($dorm) - 8) . ' more' : '') . '.';
        if ($nomfa) $lines[] = 'No second factor used in ' . self::MFA_STALE_DAYS . ' days (' . count($nomfa) . '): ' . implode(', ', array_map(static fn($r) => $r['email'] . ($r['mfa_enrolled'] ? '' : ' (not set up)'), array_slice(array_values($nomfa), 0, 8))) . (count($nomfa) > 8 ? ' and ' . (count($nomfa) - 8) . ' more' : '') . '.';
        $pend = array_filter($rep['rows'], static fn($r) => $r['attested'] === null);
        /* The attestation is asked for from the first day of the quarter; after 30 days it says it is overdue. */
        $dayOfQ = (int) floor((self::t() - (int) strtotime(substr(ReportPacks::range($rep['quarter'])[0] ?? gmdate('Y-m-01'), 0, 10) . ' UTC')) / 86400);
        if ($pend) $lines[] = 'Access review ' . $rep['quarter'] . ': ' . count($pend) . ' of ' . count($rep['rows']) . ' still to confirm' . ($dayOfQ >= 30 ? ' — overdue' : '') . '.';
        return $lines;
    }
}
