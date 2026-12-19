<?php
/**
 * lib/StaffContacts.php — who staff alerts go to. One place, so they reach people.
 *
 * WHY THIS EXISTS. Five alerts (sanction escalations, overdue queue items, the
 * deciders' digest, the audit's integrity alarm) looked for Super Admins with
 * `lms_users.role = 'superadmin'`. No account ever has that role: Studio roles
 * live in `admin_users` (lib/AdminRoles.php), keyed by email. So every one of
 * those alerts went to nobody. superadminIds() reads the Studio's own list and
 * finds each person's portal account by email, so the bell rings for them.
 *
 * NGV mailboxes. "Contact an admin" requests, fine reviews and escalations go to
 * the addresses in AV_NGV_ESCALATION_EMAILS (Studio → System → NextGen Vanguard),
 * by default academy@ and cacentre@, plus admins who hold an NGV trust. A shared
 * mailbox survives a handover; a list of named admins does not.
 */
declare(strict_types=1);

final class StaffContacts
{
    public const NGV_DEFAULT = 'academy@afrovanguard.org.ng, cacentre@afrovanguard.org.ng';

    /** Portal account ids of the Studio's Super Admins (and any legacy portal superadmin role). */
    public static function superadminIds(): array
    {
        return self::idsForRoles(['superadmin']);
    }

    /** Portal account ids for Studio people with one of these roles (optionally holding one of these trusts). */
    public static function idsForRoles(array $roles, array $caps = []): array
    {
        $emails = [];
        try {
            if (class_exists('AdminRoles')) foreach (AdminRoles::list() as $a) {
                $email = strtolower(trim((string) ($a['email'] ?? '')));
                if ($email === '' || !in_array((string) ($a['role'] ?? ''), $roles, true)) continue;
                if ($caps && (string) $a['role'] !== 'superadmin') {
                    $held = array_filter(array_map('trim', explode(',', (string) ($a['caps'] ?? ''))));
                    if (!array_intersect($caps, $held)) continue;
                }
                $emails[] = $email;
            }
        } catch (Throwable $e) { error_log('[staffcontacts] ' . $e->getMessage()); }
        $ids = [];
        try {
            $db = Database::pdo();
            if ($emails) {
                $in = implode(',', array_fill(0, count($emails), '?'));
                $st = $db->prepare("SELECT id FROM lms_users WHERE LOWER(email) IN ($in) AND status = 'active'");
                $st->execute($emails);
                $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
            }
            if (in_array('superadmin', $roles, true)) {
                $ids = array_merge($ids, array_map('intval', $db->query("SELECT id FROM lms_users WHERE role = 'superadmin' AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN) ?: []));
            }
        } catch (Throwable $e) { error_log('[staffcontacts] ids: ' . $e->getMessage()); }
        return array_values(array_unique($ids));
    }

    /** The NGV mailboxes (configurable), valid addresses only, never empty unless set to "none". */
    public static function ngvEmails(): array
    {
        $raw = getenv('AV_NGV_ESCALATION_EMAILS');
        $raw = ($raw === false || trim((string) $raw) === '') ? self::NGV_DEFAULT : (string) $raw;
        if (strtolower(trim($raw)) === 'none') return [];
        $out = [];
        foreach (preg_split('/[,;\s]+/', $raw) ?: [] as $e) {
            $e = strtolower(trim($e));
            if ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL)) $out[] = $e;
        }
        return array_values(array_unique($out));
    }

    /** Emails of admins who can act on NGV money or the desk (not editors, not auditors). */
    public static function ngvAdminEmails(): array
    {
        $out = [];
        try {
            if (class_exists('AdminRoles')) foreach (AdminRoles::list() as $a) {
                $email = strtolower(trim((string) ($a['email'] ?? '')));
                $role = (string) ($a['role'] ?? '');
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
                $held = array_filter(array_map('trim', explode(',', (string) ($a['caps'] ?? ''))));
                if ($role === 'superadmin' || ($role === 'admin' && array_intersect(['ngv_money', 'ngv_desk'], $held))) $out[] = $email;
            }
        } catch (Throwable $e) {}
        return array_values(array_unique($out));
    }

    /**
     * Email the NGV mailboxes and the admins who can act. Best effort: the request or review
     * is already saved, so a mail failure loses nothing. Returns how many accepted it.
     */
    public static function mailNgv(string $subject, array $paras, string $url, string $cta = 'Open the console', string $replyTo = ''): int
    {
        if (!class_exists('Mailer')) return 0;
        $to = array_values(array_unique(array_merge(self::ngvEmails(), self::ngvAdminEmails())));
        if (!$to) return 0;
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : '';
        $html = Mailer::shell('NextGen Vanguard', $paras, ['url' => $site . $url, 'text' => $cta], $subject);
        $n = 0;
        foreach (array_slice($to, 0, 12) as $addr) {
            try { if (@Mailer::send($addr, $subject, $html, $replyTo !== '' ? ['replyTo' => $replyTo] : [])) $n++; }
            catch (Throwable $e) { error_log('[staffcontacts] mail: ' . $e->getMessage()); }
        }
        return $n;
    }
}
