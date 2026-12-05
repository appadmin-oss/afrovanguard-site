<?php
/**
 * lib/Nudges.php — reminders: things sent because time passed.
 *
 * Many parts of the site wait on a date or on a person: dues that expire, an
 * offline exception that runs out, a waiver held for a second approver, a
 * notice window, an appeal window, a book claim waiting for a reviewer. Most
 * of them told nobody when time ran short. This is the one place those
 * reminders are sent from, so they all behave the same way:
 *
 *   ONCE      every reminder has a key; Notifications::push refuses a key it
 *             has seen for that person, and email goes only when the bell
 *             was new. A cron tick every five minutes sends each one once.
 *   BELL      always: the portal bell, with a link to where to act.
 *   EMAIL     too, unless the person switched email off for that kind of
 *             reminder (portal → Settings → Reminders). Reminders about a
 *             deadline that affects their rights (DEADLINES) cannot be
 *             switched off: missing an appeal window is not a preference.
 *   GUARDIAN  a minor's proved guardian gets a copy of deadline reminders
 *             (Guardians::copy), the way they get adverse notices.
 *   STAFF     one digest a day per admin of everything waiting on staff,
 *             instead of a ping per item.
 *
 * Rules live in groups (money, staff, and the ones added later); cronTick()
 * runs every group, each in its own try, so one failing does not stop the rest.
 *
 * Owner: operations. Runbook: docs/enforcement.md, "Reminders".
 */
declare(strict_types=1);

final class Nudges
{
    public const CATEGORIES = [
        'deadlines' => 'Deadlines about a case, a fine or a review (always emailed)',
        'money'     => 'Dues, fees and payments',
        'learning'  => 'Courses and assignments',
        'reading'   => 'Reading and book claims',
        'growth'    => 'Levels, quests and mentorship',
        'events'    => 'Events and registration',
        'staff'     => 'Daily list of what is waiting for staff',
    ];
    /** Emailed whatever the setting says. */
    public const ESSENTIAL = ['deadlines'];

    public const DUES_AHEAD = [14, 3];        // days before expiry
    public const DUES_AFTER = 7;              // days after a lapse, once
    public const EXCEPTION_AHEAD = 5;         // days before an offline exception ends

    /** Tests pin the clock. */
    public static ?int $nowForTests = null;
    private static function t(): int { return self::$nowForTests ?? time(); }
    private static function now(): string { return gmdate('Y-m-d H:i:s', self::t()); }
    private static function lagosDay(): string { return gmdate('Y-m-d', self::t() + 3600); }

    /* ══ Sending ════════════════════════════════════════════════════════════ */

    /**
     * One reminder to one person, once. True when it was new (and so sent).
     * $opt: guardian (bool) copy a minor's guardian; cta (string) button text.
     */
    public static function send(int $uid, string $cat, string $key, string $title, string $body, string $path, array $opt = []): bool
    {
        if ($uid <= 0 || $key === '' || !class_exists('Notifications')) return false;
        $id = 0;
        try { $id = Notifications::push($uid, 'reminder', $title, $body, $path, 'nudge:' . $key); }
        catch (Throwable $e) { error_log('[nudges] push: ' . $e->getMessage()); return false; }
        if ($id <= 0) return false;
        if (self::emailOn($uid, $cat)) self::mail($uid, $title, $body, $path, (string) ($opt['cta'] ?? 'Open'));
        if (!empty($opt['guardian']) && class_exists('Guardians')) {
            try { Guardians::copy($uid, $title, self::html($title, $body, $path, (string) ($opt['cta'] ?? 'Open'))); }
            catch (Throwable $e) { error_log('[nudges] guardian: ' . $e->getMessage()); }
        }
        return true;
    }

    /** Does this person get email for this kind of reminder? */
    public static function emailOn(int $uid, string $cat): bool
    {
        if (in_array($cat, self::ESSENTIAL, true)) return true;
        if (!class_exists('Prefs')) return true;
        return Prefs::get($uid, 'nudge_mail:' . $cat, '1') !== '0';
    }

    /** The settings page: which kinds of reminder are emailed. */
    public static function prefs(int $uid): array
    {
        $out = [];
        foreach (self::CATEGORIES as $k => $label) {
            $out[] = ['key' => $k, 'label' => $label, 'email' => self::emailOn($uid, $k), 'locked' => in_array($k, self::ESSENTIAL, true)];
        }
        return $out;
    }

    public static function setPref(int $uid, string $cat, bool $email): array
    {
        if (!isset(self::CATEGORIES[$cat])) return ['ok' => false, 'error' => 'Unknown kind of reminder.'];
        if (in_array($cat, self::ESSENTIAL, true)) return ['ok' => false, 'code' => 'essential', 'error' => 'Deadline reminders are always emailed: missing one can cost you a right to answer or appeal.'];
        Prefs::set($uid, 'nudge_mail:' . $cat, $email ? '1' : '0');
        return ['ok' => true, 'prefs' => self::prefs($uid)];
    }

    private static function html(string $title, string $body, string $path, string $cta): string
    {
        $url = (defined('SITE_URL') ? rtrim(SITE_URL, '/') : '') . $path;
        $rows = array_map(static fn($p) => htmlspecialchars($p, ENT_QUOTES, 'UTF-8'), array_values(array_filter(explode("\n", $body), static fn($x) => trim($x) !== '')));
        $rows[] = '<span style="color:#5f6874;font-size:13px">You can choose which reminders are emailed in your portal, under Settings → Reminders.</span>';
        return class_exists('Mailer') ? Mailer::shell($title, $rows, ['text' => $cta, 'url' => $url]) : '';
    }

    private static function mail(int $uid, string $title, string $body, string $path, string $cta): void
    {
        try {
            if (!class_exists('Mailer') || Mailer::disabled() || (defined('ENABLE_EMAIL_NOTIFICATIONS') && !ENABLE_EMAIL_NOTIFICATIONS)) return;
            $st = Database::pdo()->prepare('SELECT email FROM lms_users WHERE id = ?'); $st->execute([$uid]);
            $to = (string) $st->fetchColumn();
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return;
            Mailer::send($to, $title, self::html($title, $body, $path, $cta));
        } catch (Throwable $e) { error_log('[nudges] mail: ' . $e->getMessage()); }
    }

    /* ══ Who ════════════════════════════════════════════════════════════════ */

    /** Active admins and Super Admins, by account id. */
    public static function staffIds(array $except = []): array
    {
        $ids = [];
        try {
            $ids = array_map('intval', Database::pdo()->query("SELECT id FROM lms_users WHERE role IN ('admin','superadmin') AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN));
            if (class_exists('AdminRoles')) {
                foreach (AdminRoles::list() as $a) {
                    if (empty($a['valid'])) continue;
                    $st = Database::pdo()->prepare("SELECT id FROM lms_users WHERE LOWER(email) = ? AND status = 'active'");
                    $st->execute([strtolower((string) $a['email'])]);
                    if ($id = (int) $st->fetchColumn()) $ids[] = $id;
                }
            }
        } catch (Throwable $e) { error_log('[nudges] staff: ' . $e->getMessage()); }
        return array_values(array_diff(array_unique($ids), array_map('intval', $except)));
    }

    /** The compliance committee and Super Admins: who decides cases. */
    public static function deciderIds(array $except = []): array
    {
        $ids = [];
        try { $ids = array_map('intval', Database::pdo()->query('SELECT user_id FROM compliance_members')->fetchAll(PDO::FETCH_COLUMN)); } catch (Throwable $e) {}
        try { $ids = array_merge($ids, array_map('intval', Database::pdo()->query("SELECT id FROM lms_users WHERE role = 'superadmin' AND status = 'active'")->fetchAll(PDO::FETCH_COLUMN))); } catch (Throwable $e) {}
        return array_values(array_diff(array_unique($ids), array_map('intval', $except)));
    }

    /* ══ The tick ═══════════════════════════════════════════════════════════ */

    public static function cronTick(): array
    {
        $out = [];
        foreach (['dues', 'offlineExpiring', 'staffDigest'] as $rule) {
            try { $out[$rule] = self::$rule(); }
            catch (Throwable $e) { error_log('[nudges] ' . $rule . ': ' . $e->getMessage()); $out[$rule] = 'error'; }
        }
        return $out;
    }

    /* ══ Money ══════════════════════════════════════════════════════════════ */

    /** Dues: 14 and 3 days before they end, the day they end, and once a week after. */
    public static function dues(): int
    {
        if (!class_exists('Membership') || empty(Membership::settings()['enabled'])) return 0;
        Membership::ensure();
        $pdo = Database::pdo();
        $from = gmdate('Y-m-d H:i:s', self::t() - (self::DUES_AFTER + 2) * 86400);
        $to   = gmdate('Y-m-d H:i:s', self::t() + (max(self::DUES_AHEAD) + 1) * 86400);
        /* Each person's latest paid-through date, and nobody with a lifetime row or a cancelled membership. */
        $st = $pdo->prepare("SELECT m.user_id, MAX(m.expires_at) AS exp FROM memberships m JOIN lms_users u ON u.id = m.user_id AND u.status = 'active'
                              WHERE m.status = 'active' AND m.expires_at IS NOT NULL
                                AND NOT EXISTS (SELECT 1 FROM memberships l WHERE l.user_id = m.user_id AND l.status = 'active' AND l.expires_at IS NULL)
                              GROUP BY m.user_id HAVING MAX(m.expires_at) BETWEEN ? AND ?");
        $st->execute([$from, $to]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $uid = (int) $r['user_id']; $exp = (string) $r['exp'];
            $days = (int) floor((strtotime($exp . ' UTC') - self::t()) / 86400);
            $day = substr($exp, 0, 10);
            $pay = self::duesHow($uid);
            if ($days >= 0) {
                $stage = null;
                foreach (self::DUES_AHEAD as $d) if ($days < $d) $stage = $d;   // the nearest stage already reached
                if ($days === 0) $stage = 0;
                if ($stage === null) continue;
                $title = $stage === 0 ? 'Your membership dues end today' : 'Your membership dues end on ' . $day;
                $n += (int) self::send($uid, 'money', 'dues:' . $day . ':' . $stage, $title,
                    'Your Afrovanguard membership is paid up to ' . $day . '. Renew to keep your membership, your card and your place in the levels.' . "\n" . $pay, '/portal/#membership', ['cta' => 'Renew']);
            } elseif ($days >= -self::DUES_AFTER) {
                $n += (int) self::send($uid, 'money', 'dues:' . $day . ':lapsed', 'Your membership has lapsed',
                    'Your dues ran out on ' . $day . '. While they are unpaid your card shows "not active". Renew whenever you are ready.' . "\n" . $pay, '/portal/#membership', ['cta' => 'Renew']);
            }
        }
        return $n;
    }

    private static function duesHow(int $uid): string
    {
        $bits = [];
        if (class_exists('Payments') && Payments::canCollect()) $bits[] = 'Pay through Paystack from your portal: card, transfer or USSD.';
        if (class_exists('OfflinePayments') && OfflinePayments::openException($uid, 'dues')) $bits[] = 'Offline payment is open for you: send the receipt from your portal.';
        if (!$bits) $bits[] = 'Online payment is not switched on yet. If you cannot wait, ask the office: offline payment can be opened for you.';
        return implode(' ', $bits);
    }

    /** An offline exception about to run out, not yet used. */
    public static function offlineExpiring(): int
    {
        if (!class_exists('OfflinePayments')) return 0;
        OfflinePayments::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM offline_exceptions WHERE status = 'open' AND expires_at > ? AND expires_at <= ?");
        $st->execute([self::now(), gmdate('Y-m-d H:i:s', self::t() + self::EXCEPTION_AHEAD * 86400)]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) {
            $what = $x['purpose'] === 'dues' ? 'your membership dues' : 'your NGV account';
            $n += (int) self::send((int) $x['user_id'], 'money', 'offex-end:' . (int) $x['id'], 'Offline payment closes on ' . substr((string) $x['expires_at'], 0, 10),
                'You can pay ' . $what . ' offline until ' . substr((string) $x['expires_at'], 0, 10) . '. Send the receipt from your portal before then. After that, payment is through Paystack again.',
                $x['purpose'] === 'dues' ? '/portal/#membership' : '/portal/#ngv-account', ['cta' => 'Send the receipt']);
        }
        return $n;
    }

    /* ══ Staff ══════════════════════════════════════════════════════════════ */

    /**
     * What is waiting on staff: one line each, with how many and how long the
     * oldest has waited. Each source is read on its own; one missing table
     * leaves the others.
     */
    public static function waiting(): array
    {
        $out = [];
        $add = static function (string $label, string $path, callable $q) use (&$out): void {
            try { [$n, $oldest] = $q(); if ((int) $n > 0) $out[] = ['label' => $label, 'count' => (int) $n, 'oldest' => (string) $oldest, 'path' => $path]; }
            catch (Throwable $e) { /* that feature is not installed here */ }
        };
        $one = static fn(PDO $pdo, string $sql): array => array_values($pdo->query($sql)->fetch(PDO::FETCH_NUM) ?: [0, '']);
        $db = Database::pdo();
        $ngv = class_exists('NgvDb') ? NgvDb::pdo() : null;
        $add('Waivers, write-offs and voids held for a second approver', '/academy/ngv/members.php#holds',
            static fn() => $ngv ? $one($ngv, "SELECT COUNT(*), MIN(requested_at) FROM ngv_money_holds WHERE status = 'pending'") : [0, '']);
        $add('Offline payments whose receipt passed: confirm the money arrived', '/admin/#members',
            static fn() => $one($db, "SELECT COUNT(*), MIN(created_at) FROM offline_payments WHERE status = 'checked'"));
        $add('Offline payments held: check again, reject or approve', '/admin/#members',
            static fn() => $one($db, "SELECT COUNT(*), MIN(created_at) FROM offline_payments WHERE status = 'held'"));
        $add('Changes waiting for a second admin (they expire after 14 days)', '/admin/#approvals',
            static fn() => $one($db, "SELECT COUNT(*), MIN(created_at) FROM av_approvals WHERE status = 'pending'"));
        $add('Gate absences asked to be excused', '/academy/ngv/attendance.php',
            static fn() => $one($db, "SELECT COUNT(*), MIN(created_at) FROM gate_excuses WHERE status = 'pending'"));
        $add('NGV applications not yet looked at', '/academy/ngv/members.php#applications',
            static fn() => $ngv ? $one($ngv, "SELECT COUNT(*), MIN(created_at) FROM ngv_applications WHERE status IN ('new','reviewing')") : [0, '']);
        $add('Book claims waiting for a reviewer', '/academy/ngv/reading.php',
            static fn() => $ngv ? $one($ngv, "SELECT COUNT(*), MIN(submitted_at) FROM ngv_book_claims WHERE status = 'submitted'") : [0, '']);
        $add('Members asking to be verified', '/admin/#members',
            static fn() => class_exists('MemberVerification') ? [MemberVerification::waitingCount(), ''] : [0, '']);
        $add('Member requests waiting', '/admin/#members',
            static fn() => $one($db, "SELECT COUNT(*), MIN(created_at) FROM av_member_requests WHERE status = 'pending'"));
        return $out;
    }

    /** Once a Lagos day, each admin gets the list, if anything is waiting. */
    public static function staffDigest(): int
    {
        $w = self::waiting();
        if (!$w) return 0;
        $day = self::lagosDay();
        $lines = array_map(static function ($x) {
            $age = $x['oldest'] !== '' ? (int) floor((self::t() - (int) strtotime($x['oldest'] . ' UTC')) / 86400) : -1;
            return $x['count'] . ' — ' . $x['label'] . ($age > 0 ? ' (oldest ' . $age . ' day' . ($age === 1 ? '' : 's') . ')' : '');
        }, $w);
        $total = array_sum(array_column($w, 'count'));
        $n = 0;
        foreach (self::staffIds() as $sid) {
            $n += (int) self::send($sid, 'staff', 'staff-digest:' . $day, $total . ' thing' . ($total === 1 ? '' : 's') . ' waiting for staff', implode("\n", $lines), (string) $w[0]['path'], ['cta' => 'Open the first']);
        }
        return $n;
    }
}
