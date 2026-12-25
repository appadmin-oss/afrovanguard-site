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
        'tasks'     => 'Tasks: due soon, due today and missed',
        'staff'     => 'Daily list of what is waiting for staff',
    ];
    /** Emailed whatever the setting says. */
    public const ESSENTIAL = ['deadlines'];

    public const DUES_AHEAD = [14, 3];        // days before expiry
    public const DUES_AFTER = 7;              // days after a lapse, once
    public const EXCEPTION_AHEAD = 5;         // days before an offline exception ends
    public const NOTICE_AHEAD = 1;            // the last day of the chance to answer a case (notice is often 2 days)
    public const APPEAL_AHEAD = 3;            // days before the chance to appeal closes
    public const ASSIGN_AHEAD = 2;            // days before an assignment is due
    public const RESUBMIT_AFTER = 3;          // days a book claim may sit sent back before a reminder
    public const GOAL_AHEAD = 3;              // days before a mentorship goal is due
    public const INACTIVE_AHEAD = 7;          // days before inactivity is raised as a demotion
    public const TASK_AHEAD = 2;              // days before a task is due
    public const PROJECT_AHEAD = 3;           // days before a project of theirs starts
    public const JOURNEY_GAP = 14;            // days between reminders of a member's next step (ADR 0128)
    public const JOURNEY_DAILY_MAX = 300;     // next-step reminders sent in one day, at most
    public const AWAY_DAYS = 30;              // days without a visit before "we miss you", once
    /** The twelve steps reminded of, in this order, when not done (MemberJourney::STEPS). */
    public const JOURNEY_NUDGES = [
        'wallet'         => ['Turn your wallet on', 'Add the account the office pays into and agree how the wallet works. It unlocks the community benefits that are funded.', '/portal/#wallet', 'Turn my wallet on'],
        'celebrations'   => ['Let people celebrate with you', 'Share your birthday or another special day with your circle, mentors and centre. Nobody else learns the date.', '/portal/#growth', 'Choose my special days'],
        'business'       => ['Run a business? List it', 'Add it under My growth and tick the directory, so other members can patronise it.', '/portal/#growth', 'Add my business'],
        'responsibility' => ['Ask for a role', 'Choose a role you would like to serve in. Staff confirm it, and it counts toward your leadership development.', '/portal/#growth', 'Ask for a role'],
        'legacy'         => ['Record your impact', 'Write down who you helped and ask someone near you to confirm it. Confirmed impact builds your legacy record.', '/portal/#growth', 'Record my impact'],
        'influence'      => ['Pass it on', 'Mentor someone, or bring a friend into Afrovanguard with your link. Influence is a step of its own.', '/portal/#mentorship', 'See my circle'],
    ];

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
        $rows[] = '<span style="color:#5f6874;font-size:13px">You can choose which reminders are emailed in your portal, under Membership → Reminders.</span>';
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
        try { $ids = array_merge($ids, array_map('intval', (class_exists('StaffContacts') ? StaffContacts::superadminIds() : []))); } catch (Throwable $e) {}
        return array_values(array_diff(array_unique($ids), array_map('intval', $except)));
    }

    /* ══ The tick ═══════════════════════════════════════════════════════════ */

    public static function cronTick(): array
    {
        $out = [];
        foreach (['dues', 'offlineExpiring', 'staffDigest', 'noticeClosing', 'appealClosing', 'inactiveWarning', 'decidersWeekly', 'assignmentsDue', 'readingResubmit', 'goalsDue', 'ngvVisits', 'eventsWeekly', 'eventsTomorrow', 'tasksDue', 'projectsAhead', 'queueEscalation', 'accessDigest', 'journeySteps', 'awayMonth'] as $rule) {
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
        $add('Offline payments whose receipt passed: confirm the money arrived', '/admin/#members/offline',
            static fn() => $one($db, "SELECT COUNT(*), MIN(created_at) FROM offline_payments WHERE status = 'checked'"));
        $add('Offline payments held: check again, reject or approve', '/admin/#members/offline',
            static fn() => $one($db, "SELECT COUNT(*), MIN(created_at) FROM offline_payments WHERE status = 'held'"));
        $add('Changes waiting for a second admin (they expire after 14 days)', '/admin/#members/approvals',
            static fn() => $one($db, "SELECT COUNT(*), MIN(created_at) FROM av_approvals WHERE status = 'pending'"));
        $add('Gate absences asked to be excused', '/academy/ngv/attendance.php',
            static fn() => $one($db, "SELECT COUNT(*), MIN(created_at) FROM gate_excuses WHERE status = 'pending'"));
        $add('NGV applications not yet looked at', '/academy/ngv/members.php#applications',
            static fn() => $ngv ? $one($ngv, "SELECT COUNT(*), MIN(created_at) FROM ngv_applications WHERE status IN ('new','reviewing')") : [0, '']);
        $add('Book claims waiting for a reviewer', '/academy/ngv/reading-review.php',
            static fn() => $ngv ? $one($ngv, "SELECT COUNT(*), MIN(submitted_at) FROM ngv_book_claims WHERE status = 'submitted'") : [0, '']);
        $add('Members asking to be verified', '/admin/#members/verify',
            static fn() => class_exists('MemberVerification') ? [MemberVerification::waitingCount(), ''] : [0, '']);
        $add('Member requests waiting', '/admin/#members/approvals',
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
        /* Name what is late, and whose it is (lib/QueueOwners.php): a count nobody owns is how a hold sat 40 days. */
        $late = class_exists('QueueOwners') ? QueueOwners::late() : [];
        if ($late) {
            $lines[] = '';
            $lines[] = 'Late (' . count($late) . '):';
            foreach (array_slice($late, 0, 10) as $r) $lines[] = '• ' . QueueOwners::line($r);
            if (count($late) > 10) $lines[] = '• and ' . (count($late) - 10) . ' more — see the Studio Overview.';
        }
        $n = 0;
        foreach (self::staffIds() as $sid) {
            $n += (int) self::send($sid, 'staff', 'staff-digest:' . $day, $total . ' thing' . ($total === 1 ? '' : 's') . ' waiting for staff', implode("\n", $lines), (string) $w[0]['path'], ['cta' => 'Open the first']);
        }
        /* Each owner is told, by name, what of theirs is late. */
        $byOwner = [];
        foreach ($late as $r) if ($r['assignee'] !== '') {
            $byOwner[$r['assignee']][] = $r;
            /* Away: whoever covers is told too (lib/AccessReview.php). */
            $cover = class_exists('AccessReview') ? AccessReview::coverFor((string) $r['assignee']) : '';
            if ($cover !== '' && strcasecmp($cover, (string) $r['assignee']) !== 0) $byOwner[$cover][] = $r + ['covering' => (string) $r['assignee']];
        }
        foreach ($byOwner as $email => $rows) {
            $st = Database::pdo()->prepare('SELECT id FROM lms_users WHERE lower(email) = ?');
            $st->execute([strtolower($email)]);
            $uid = (int) $st->fetchColumn();
            if ($uid > 0) $n += (int) self::send($uid, 'staff', 'queue-late:' . $day, count($rows) . ' of your queue item' . (count($rows) === 1 ? ' is' : 's are') . ' late',
                implode("\n", array_map(static fn($r) => QueueOwners::line($r) . (isset($r['covering']) ? ' (covering for ' . $r['covering'] . ')' : ''), $rows)) . "\nDeal with them, or hand them back so somebody else can.", '/admin/#overview', ['cta' => 'Open the Overview']);
        }
        return $n;
    }

    /**
     * Audit L6 (finding 13): the Super Admins' daily access list — dormant admins,
     * no recent second factor, Super Admins nobody can sign in as, and the
     * quarter's attestations still to do. Nothing is sent on a quiet day.
     */
    public static function accessDigest(): int
    {
        if (!class_exists('AccessReview')) return 0;
        $lines = AccessReview::digestLines();
        if (!$lines) return 0;
        $n = 0;
        try { $ids = array_map('intval', (class_exists('StaffContacts') ? StaffContacts::superadminIds() : []) ?: []); }
        catch (Throwable $e) { $ids = []; }
        foreach (AdminRoles::superadmins() as $em) {
            $st = Database::pdo()->prepare('SELECT id FROM lms_users WHERE lower(email) = ? AND status = \'active\'');
            $st->execute([$em]);
            if ($u = (int) $st->fetchColumn()) $ids[] = $u;
        }
        foreach (array_unique($ids) as $uid) {
            $n += (int) self::send($uid, 'staff', 'access-review:' . self::lagosDay(), 'Studio access to look at', implode("\n", $lines) . "\nConfirm or remove each person in Team & roles → Access review.", '/admin/#admins', ['cta' => 'Open Team & roles']);
        }
        return $n;
    }

    /** Queue items late by QueueOwners::ESCALATE_DAYS go to the Super Admins, once each. */
    public static function queueEscalation(): int
    {
        return class_exists('QueueOwners') ? QueueOwners::escalate() : 0;
    }

    /* ══ Deadlines (Batch K2) ═══════════════════════════════════════════════ */

    private static function within(string $until, int $days): bool
    {
        $u = strtotime($until . ' UTC');
        return $u !== false && $u > self::t() && $u <= self::t() + $days * 86400;
    }

    /** A case proposed against a member: the chance to answer closes soon and they have not answered. */
    public static function noticeClosing(): int
    {
        $n = 0;
        if (class_exists('Sanctions')) {
            Sanctions::ensure();
            $st = Database::pdo()->prepare("SELECT * FROM av_sanctions WHERE status = 'proposed' AND answer = '' AND notice_until > ? AND notice_until <= ?");
            $st->execute([self::now(), gmdate('Y-m-d H:i:s', self::t() + self::NOTICE_AHEAD * 86400)]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $c['payload'] = json_decode((string) ($c['payload'] ?? ''), true) ?: [];
                $n += (int) self::send((int) $c['subject_id'], 'deadlines', 'sanc-notice:' . (int) $c['id'],
                    'Your chance to answer closes on ' . substr((string) $c['notice_until'], 0, 10),
                    'A ' . strtolower(Sanctions::label($c)) . ' has been proposed. You can accept it or give your side before ' . substr((string) $c['notice_until'], 0, 16) . ' UTC. After that it may be decided without your answer.',
                    '/portal/#bills', ['cta' => 'Answer it', 'guardian' => true]);
            }
        }
        if (class_exists('Conduct')) {
            Conduct::ensure();
            $days = Conduct::noticeDays();
            $st = Database::pdo()->prepare("SELECT * FROM conduct_cases WHERE status = 'proposed' AND kind IN ('fine', 'deduction') AND response = '' AND mentor_kind <> 'self'");
            $st->execute();
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $until = gmdate('Y-m-d H:i:s', (int) strtotime((string) $c['created_at'] . ' UTC +' . $days . ' days'));
                if (!self::within($until, self::NOTICE_AHEAD)) continue;
                $n += (int) self::send((int) $c['mentee_id'], 'deadlines', 'cond-notice:' . (int) $c['id'],
                    'Your chance to answer closes on ' . substr($until, 0, 10),
                    'Your mentor proposed a ' . $c['kind'] . ($c['title'] !== '' ? ': ' . $c['title'] : '') . '. Accept it or contest it before ' . substr($until, 0, 16) . ' UTC; the committee reads your side beside theirs.',
                    '/portal/#bills', ['cta' => 'Answer it', 'guardian' => true]);
            }
        }
        return $n;
    }

    /** A decision went against a member: the chance to appeal closes soon and they have not appealed. */
    public static function appealClosing(): int
    {
        $n = 0;
        if (class_exists('Sanctions')) {
            Sanctions::ensure();
            $days = Sanctions::appealDays();
            $st = Database::pdo()->prepare("SELECT * FROM av_sanctions WHERE status = 'confirmed' AND appeal_status = '' AND decided_at <> '' AND decided_at > ?");
            $st->execute([gmdate('Y-m-d H:i:s', self::t() - ($days + 1) * 86400)]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $until = gmdate('Y-m-d H:i:s', (int) strtotime((string) $c['decided_at'] . ' UTC +' . $days . ' days'));
                if (!self::within($until, self::APPEAL_AHEAD)) continue;
                $c['payload'] = json_decode((string) ($c['payload'] ?? ''), true) ?: [];
                $n += (int) self::send((int) $c['subject_id'], 'deadlines', 'sanc-appeal:' . (int) $c['id'],
                    'Last days to appeal: ' . Sanctions::label($c),
                    'You can appeal this decision until ' . substr($until, 0, 10) . '. Somebody who did not decide it hears the appeal.',
                    '/portal/#bills', ['cta' => 'Appeal it', 'guardian' => true]);
            }
        }
        if (class_exists('Conduct')) {
            Conduct::ensure();
            $days = Conduct::appealDays();
            $st = Database::pdo()->prepare("SELECT c.* FROM conduct_cases c WHERE c.status = 'approved' AND c.kind IN ('fine', 'deduction') AND c.mentor_kind <> 'self'
                                            AND c.decided_at > ? AND NOT EXISTS (SELECT 1 FROM conduct_appeals a WHERE a.case_id = c.id)");
            $st->execute([gmdate('Y-m-d H:i:s', self::t() - ($days + 1) * 86400)]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $until = gmdate('Y-m-d H:i:s', (int) strtotime((string) $c['decided_at'] . ' UTC +' . $days . ' days'));
                if (!self::within($until, self::APPEAL_AHEAD)) continue;
                $n += (int) self::send((int) $c['mentee_id'], 'deadlines', 'cond-appeal:' . (int) $c['id'],
                    'Last days to appeal the ' . $c['kind'] . ($c['title'] !== '' ? ': ' . $c['title'] : ''),
                    'You can appeal it until ' . substr($until, 0, 10) . ', once, on written grounds.',
                    '/portal/#bills', ['cta' => 'Appeal it', 'guardian' => true]);
            }
        }
        return $n;
    }

    /** A week before inactivity is raised as a demotion, the member is told, while there is time to act. */
    public static function inactiveWarning(): int
    {
        if (!class_exists('QuestLadder') || !class_exists('AvRules') || !AvRules::bool('quest.demotion_suggestions')) return 0;
        $today = gmdate('Y-m-d', self::t());
        $soon = QuestLadder::inactive(gmdate('Y-m-d', self::t() + self::INACTIVE_AHEAD * 86400));
        $already = QuestLadder::inactive($today);
        $n = 0;
        foreach ($soon as $m => $last) {
            if (isset($already[$m])) continue;
            $n += (int) self::send((int) $m, 'deadlines', 'inactive-warn:' . ($last !== '' ? $last : 'none'),
                'Your level is at risk in ' . self::INACTIVE_AHEAD . ' days',
                'Your last recorded activity was ' . ($last !== '' ? $last : 'some time ago') . '. After ' . AvRules::int('quest.inactive_days') . ' days without a session, points or a sign-in at the gate, a move down one level is put to the committee. One session or sign-in resets the clock.',
                '/portal/', ['cta' => 'See your record', 'guardian' => true]);
        }
        return $n;
    }

    /**
     * Once a day: each org member is reminded of their next step not done, at most one
     * reminder every JOURNEY_GAP days and the same step at most once a month (ADR 0128).
     * "Run a business?" only for a member who has filled in their potential but named no
     * business. Never more than JOURNEY_DAILY_MAX in a day.
     */
    public static function journeySteps(): int
    {
        if (!class_exists('MemberJourney') || !class_exists('Prefs')) return 0;
        $day = self::lagosDay();
        if (Database::metaGet('nudge_journey_day') === $day) return 0;
        Database::metaSet('nudge_journey_day', $day);
        $month = substr($day, 0, 7);
        $n = 0;
        foreach (Database::pdo()->query("SELECT id, role, email FROM lms_users WHERE status = 'active' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $u) {
            if ($n >= self::JOURNEY_DAILY_MAX) break;
            $uid = (int) $u['id'];
            if (!LmsAuth::isOrgMember($u)) continue;
            $last = (string) Prefs::get($uid, 'journey_nudge_at', '');
            if ($last !== '' && $last > gmdate('Y-m-d', self::t() - self::JOURNEY_GAP * 86400)) continue;
            $step = self::journeyNext($uid);
            if ($step === null) continue;
            [$title, $body, $path, $cta] = self::JOURNEY_NUDGES[$step];
            if (self::send($uid, 'growth', 'journey:' . $step . ':' . $month, $title, $body, $path, ['cta' => $cta])) {
                Prefs::set($uid, 'journey_nudge_at', $day);
                if ($step === 'business') Prefs::set($uid, 'journey_business_asked', '1');
                $n++;
            }
        }
        return $n;
    }

    /** The step to remind $uid of next, or null when each one reminded of is done. */
    public static function journeyNext(int $uid): ?string
    {
        $done = MemberJourney::done($uid);
        foreach (array_keys(self::JOURNEY_NUDGES) as $step) {
            if ($step === 'business') {
                $d = []; try { $d = MemberDetails::of($uid); } catch (Throwable $e) {}
                if (!empty($done['discovery']) && ($d['business_name'] ?? '') === '' && Prefs::get($uid, 'journey_business_asked', '') === '') return 'business';
                continue;
            }
            if (empty($done[$step])) return $step;
        }
        return null;
    }

    /** "We miss you", once, to a member whose last visit was AWAY_DAYS to twice that ago. */
    public static function awayMonth(): int
    {
        if (!class_exists('MemberVisits')) return 0;
        MemberVisits::ensure();
        $today = self::lagosDay();
        $cut = gmdate('Y-m-d', strtotime($today . ' -' . self::AWAY_DAYS . ' days'));
        $floor = gmdate('Y-m-d', strtotime($today . ' -' . (2 * self::AWAY_DAYS) . ' days'));
        $st = Database::pdo()->prepare("SELECT v.user_id, MAX(v.day) AS last FROM member_visits v JOIN lms_users u ON u.id = v.user_id AND u.status = 'active'
            GROUP BY v.user_id HAVING MAX(v.day) <= ? AND MAX(v.day) > ?");
        $st->execute([$cut, $floor]);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $n += (int) self::send((int) $r['user_id'], 'growth', 'away:' . $r['last'], 'We have not seen you in a while',
                'Your circle and your steps are waiting. Come and see what is new, and what is next for you.', '/portal/', ['cta' => 'Open my portal']);
        }
        return $n;
    }

    /** What the deciders have open: cases, appeals, fine reviews, suggestions. */
    public static function decisions(): array
    {
        $out = [];
        $add = static function (string $label, string $path, string $sql) use (&$out): void {
            try { $r = Database::pdo()->query($sql)->fetch(PDO::FETCH_NUM); if ((int) ($r[0] ?? 0) > 0) $out[] = ['label' => $label, 'count' => (int) $r[0], 'oldest' => (string) ($r[1] ?? ''), 'path' => $path]; }
            catch (Throwable $e) { /* not installed here */ }
        };
        $add('Sanctions ready to decide (the member has answered or the notice is over)', '/coi/compliance/?s=sanctions#sanctions',
             "SELECT COUNT(*), MIN(created_at) FROM av_sanctions WHERE status = 'proposed' AND kind <> 'fine_review' AND (answer <> '' OR (notice_until <> '' AND notice_until <= '" . self::now() . "'))");
        $add('Sanction appeals waiting to be heard', '/coi/compliance/?s=sanctions#sanctions',
             "SELECT COUNT(*), MIN(appealed_at) FROM av_sanctions WHERE appeal_status = 'open' AND kind <> 'fine_review'");
        $add('Fine reviews waiting', '/coi/compliance/?s=sanctions#sanctions',
             "SELECT COUNT(*), MIN(created_at) FROM av_sanctions WHERE kind = 'fine_review' AND appeal_status = 'open'");
        $add('Mentor fines and deductions to decide', '/coi/compliance/?s=queue',
             "SELECT COUNT(*), MIN(created_at) FROM conduct_cases WHERE status = 'proposed'");
        $add('Conduct appeals waiting to be heard', '/coi/compliance/?s=appeals#appeals',
             "SELECT COUNT(*), MIN(created_at) FROM conduct_appeals WHERE status = 'open'");
        $add('Quest suggestions (demotions, suspensions) to decide', '/coi/compliance/?s=ladder',
             "SELECT COUNT(*), MIN(created_at) FROM quest_suggestions WHERE status = 'open'");
        return $out;
    }

    /** Once a week (Monday, Lagos time) each decider gets the list, if anything is open. */
    public static function decidersWeekly(): int
    {
        $w = self::decisions();
        if (!$w) return 0;
        $week = gmdate('o\WW', self::t() + 3600);
        $lines = array_map(static function ($x) {
            $age = $x['oldest'] !== '' ? (int) floor((self::t() - (int) strtotime($x['oldest'] . ' UTC')) / 86400) : -1;
            return $x['count'] . ' — ' . $x['label'] . ($age > 0 ? ' (oldest ' . $age . ' day' . ($age === 1 ? '' : 's') . ')' : '');
        }, $w);
        $total = array_sum(array_column($w, 'count'));
        $n = 0;
        foreach (self::deciderIds() as $id) {
            $n += (int) self::send($id, 'staff', 'decide-week:' . $week, $total . ' decision' . ($total === 1 ? '' : 's') . ' waiting on the committee',
                implode("\n", $lines) . "\nA member waiting on a decision cannot move on. Anyone named in a case cannot decide it.", (string) $w[0]['path'], ['cta' => 'Open the first']);
        }
        return $n;
    }

    /* ══ Learning, reading, growth, events (Batch K3) ═══════════════════════ */

    /** An assignment due within ASSIGN_AHEAD days that an enrolled learner has not handed in. */
    public static function assignmentsDue(): int
    {
        $n = 0;
        try {
            $st = Database::pdo()->prepare("SELECT g.id, g.title, g.due_at, g.course_id, c.slug, c.title AS course FROM graded_items g JOIN courses c ON c.id = g.course_id
                                            WHERE g.status = 'published' AND g.kind NOT IN ('quiz', 'live') AND g.due_at > ? AND g.due_at <= ?");
            $st->execute([self::now(), gmdate('Y-m-d H:i:s', self::t() + self::ASSIGN_AHEAD * 86400)]);
            $items = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return 0; }
        foreach ($items as $it) {
            $q = Database::pdo()->prepare("SELECT e.user_id FROM course_enrolment e JOIN lms_users u ON u.id = e.user_id AND u.status = 'active'
                                           WHERE e.course_id = ? AND NOT EXISTS (SELECT 1 FROM grade_submissions s WHERE s.item_id = ? AND s.user_id = e.user_id)");
            $q->execute([(int) $it['course_id'], (int) $it['id']]);
            $lagos = gmdate('D j M, H:i', (int) strtotime((string) $it['due_at'] . ' UTC') + 3600);
            foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $uid) {
                if (class_exists('CourseTeam') && CourseTeam::roleOf((int) $it['course_id'], (int) $uid) !== null) continue;
                $n += (int) self::send((int) $uid, 'learning', 'due:' . (int) $it['id'] . ':' . (int) $uid, 'Due ' . $lagos . ': ' . $it['title'],
                    'In ' . $it['course'] . ': "' . $it['title'] . '" is due ' . $lagos . ' (Lagos time) and you have not handed it in yet.',
                    '/academy/grades.php?course=' . rawurlencode((string) $it['slug']) . '&item=' . (int) $it['id'], ['cta' => 'Hand it in']);
            }
        }
        return $n;
    }

    /** A book claim the reviewer sent back, untouched for RESUBMIT_AFTER days. */
    public static function readingResubmit(): int
    {
        if (!class_exists('NgvDb')) return 0;
        try {
            $st = NgvDb::pdo()->prepare("SELECT id, member_id, title, review_note, reviewed_at FROM ngv_book_claims WHERE status = 'resubmit' AND reviewed_at <> '' AND reviewed_at <= ?");
            $st->execute([gmdate('Y-m-d H:i:s', self::t() + 3600 - self::RESUBMIT_AFTER * 86400)]);   // reviewed_at is Lagos time
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return 0; }
        $n = 0;
        foreach ($rows as $c) {
            $n += (int) self::send((int) $c['member_id'], 'reading', 'resubmit:' . (int) $c['id'] . ':' . substr((string) $c['reviewed_at'], 0, 19),
                'Your book claim is waiting for you: ' . $c['title'],
                'It was sent back for more work' . (trim((string) $c['review_note']) !== '' ? ': ' . mb_substr(trim((string) $c['review_note']), 0, 300) : '.') . ' Revise it and send it again so it can count.',
                '/academy/ngv/dashboard.php#reading', ['cta' => 'Revise it', 'guardian' => true]);
        }
        return $n;
    }

    /** A mentorship goal due within GOAL_AHEAD days: both people hear it. */
    public static function goalsDue(): int
    {
        try {
            $st = Database::pdo()->prepare("SELECT g.id, g.title, g.due_on, m.mentor_id, m.mentee_id FROM mentor_goals g JOIN mentorships m ON m.id = g.mentorship_id AND m.status = 'active'
                                            WHERE g.status = 'open' AND g.due_on <> '' AND g.due_on >= ? AND g.due_on <= ?");
            $st->execute([gmdate('Y-m-d', self::t() + 3600), gmdate('Y-m-d', self::t() + 3600 + self::GOAL_AHEAD * 86400)]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return 0; }
        $n = 0;
        foreach ($rows as $g) {
            foreach ([(int) $g['mentee_id'], (int) $g['mentor_id']] as $who) {
                $n += (int) self::send($who, 'growth', 'goal:' . (int) $g['id'] . ':' . $g['due_on'], 'Goal due ' . $g['due_on'] . ': ' . $g['title'],
                    'A goal you set together is due on ' . $g['due_on'] . '. Mark it done, or agree a new date at your next session.', '/portal/#mentorship', ['cta' => 'Open the goal']);
            }
        }
        return $n;
    }

    /** NGV applicants have no account yet: their reminders are emails, kept once by NgvRegistration. */
    public static function ngvVisits(): array
    {
        return class_exists('NgvRegistration') ? NgvRegistration::remind(gmdate('Y-m-d', self::t() + 3600)) : [];
    }

    /** Once a week (Lagos), members get the week's published events, if there are any. */
    public static function eventsWeekly(): int
    {
        if (!class_exists('SiteEvents')) return 0;
        try {
            /* Every date in the coming week, repeating events included (ADR 0083). */
            $from = gmdate('Y-m-d', self::t() + 3600); $to = gmdate('Y-m-d', self::t() + 3600 + 7 * 86400);
            $ev = array_slice(SiteEvents::between(['public', 'members'], $from, $to), 0, 12);
        } catch (Throwable $e) { return 0; }
        if (!$ev) return 0;
        $lines = array_map(static fn($e) => (new DateTimeImmutable((string) $e['starts_at']))->format($e['all_day'] ? 'D j M' : 'D j M, g:ia') . ' — ' . $e['title'] . ((string) $e['venue'] !== '' ? ' (' . $e['venue'] . ')' : ''), $ev);
        $week = gmdate('o\WW', self::t() + 3600);
        $n = 0;
        foreach (Database::pdo()->query("SELECT id FROM lms_users WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            $n += (int) self::send((int) $uid, 'events', 'events-week:' . $week, count($ev) . ' event' . (count($ev) === 1 ? '' : 's') . ' this week',
                implode("\n", $lines), '/events/calendar/', ['cta' => 'Open the calendar']);
        }
        return $n;
    }

    /**
     * The day before: a reminder for each one-off event tomorrow, as a calendar would give
     * one. Nobody signs up — it is already on everyone's calendar. Repeating events (the weekly
     * Expression meetings) are in the weekly list instead, so nobody gets seven a week.
     */
    public static function eventsTomorrow(): int
    {
        if (!class_exists('SiteEvents')) return 0;
        $day = gmdate('Y-m-d', self::t() + 3600 + 86400);
        try {
            $ev = array_values(array_filter(SiteEvents::between(['public', 'members'], $day, $day),
                static fn($e) => substr((string) $e['starts_at'], 0, 10) === $day && SiteEvents::rule($e) === null));
        } catch (Throwable $e) { return 0; }
        if (!$ev) return 0;
        $n = 0;
        $users = Database::pdo()->query("SELECT id FROM lms_users WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_slice($ev, 0, 3) as $e) {
            $at = (new DateTimeImmutable((string) $e['starts_at']))->format($e['all_day'] ? 'l j F' : 'l j F, g:ia');
            $where = trim((string) $e['venue']) !== '' ? (string) $e['venue'] : ((string) $e['online_url'] !== '' ? 'Online' : '');
            foreach ($users as $uid) {
                $n += (int) self::send((int) $uid, 'events', 'event-tomorrow:' . $e['id'] . ':' . $day, 'Tomorrow: ' . $e['title'],
                    $at . ($where !== '' ? ' · ' . $where : '') . ($e['summary'] !== '' ? "\n" . $e['summary'] : ''), '/events/' . $e['slug'] . '/', ['cta' => 'See the event']);
            }
        }
        return $n;
    }
    /* ══ Tasks ══════════════════════════════════════════════════════════════ */

    /**
     * A task's holder is reminded TASK_AHEAD days before it is due, on the day, and the
     * day after it is missed: once each (the key holds the date, so a moved date is a
     * new reminder). Only tasks they have said yes to: a suggestion waiting for an
     * answer is not theirs yet. Off with tasks.due_reminders.
     */
    public static function tasksDue(): int
    {
        if (class_exists('AvRules') && !AvRules::bool('tasks.due_reminders')) return 0;
        $today = self::lagosDay();
        $ahead = gmdate('Y-m-d', (strtotime($today . 'T12:00:00Z') ?: self::t()) + self::TASK_AHEAD * 86400);
        $late = gmdate('Y-m-d', (strtotime($today . 'T12:00:00Z') ?: self::t()) - 86400);
        try {
            if (!Database::tableExists('collab_tasks')) return 0;
            $st = Database::pdo()->prepare("SELECT t.id, t.title, t.due, t.outcome, t.assignee_id FROM collab_tasks t JOIN lms_users u ON u.id = t.assignee_id AND u.status = 'active'
                                            WHERE t.done = 0 AND t.assignee_id > 0 AND t.accept_state = '' AND t.due IN (?, ?, ?)");
            $st->execute([$ahead, $today, $late]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) { return 0; }
        $n = 0;
        foreach ($rows as $t) {
            $uid = (int) $t['assignee_id'];
            $due = (string) $t['due'];
            $when = $due === $today ? 'today' : ($due === $late ? 'missed' : 'soon');
            $done = (string) $t['outcome'] !== '' ? ' Done when: ' . $t['outcome'] . '.' : '';
            [$title, $body] = match ($when) {
                'soon'   => ['Due ' . date('D j M', strtotime($due)) . ': ' . $t['title'], 'This task is due in ' . self::TASK_AHEAD . ' days.' . $done . ' If the date will not work, propose another from Tasks now rather than later.'],
                'today'  => ['Due today: ' . $t['title'], 'This task is due today.' . $done . ' Tick it when it is done, or say it is blocked so somebody can help.'],
                default  => ['Missed yesterday: ' . $t['title'], 'This task was due yesterday.' . $done . ' Propose a new date, say what is in the way, or hand it back to the pool.'],
            };
            $n += (int) self::send($uid, 'tasks', 'task-' . $when . ':' . (int) $t['id'] . ':' . $due, $title, $body, '/portal/#tasks', ['cta' => 'Open my tasks']);
        }
        return $n;
    }

    /**
     * PROJECT_AHEAD days before a project starts, the people on it and the volunteers of
     * the project it sits under are told, once (lib/TaskCalendar::projectsFor).
     */
    public static function projectsAhead(): int
    {
        if (!class_exists('TaskCalendar')) return 0;
        $day = gmdate('Y-m-d', (strtotime(self::lagosDay() . 'T12:00:00Z') ?: self::t()) + self::PROJECT_AHEAD * 86400);
        $n = 0;
        try {
            if (!Database::tableExists('work_projects')) return 0;
            $st = Database::pdo()->prepare("SELECT DISTINCT w.user_id FROM work_project_people w JOIN work_projects p ON p.id = w.project_id WHERE p.starts_on = ? AND p.status <> 'archived'
                                            UNION SELECT DISTINCT a.user_id FROM vol_assignments a JOIN work_projects p ON p.parent_id = a.project_id WHERE p.starts_on = ? AND p.status <> 'archived' AND a.status = 'active'");
            $st->execute([$day, $day]);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        } catch (Throwable $e) { return 0; }
        foreach ($ids as $uid) {
            foreach (TaskCalendar::projectsFor($uid, $day, $day) as $p) {
                $n += (int) self::send($uid, 'events', 'project-ahead:' . $p['id'] . ':' . $p['starts_on'], $p['title'] . ' starts ' . date('D j M', strtotime($p['starts_on'])),
                    'A project you are part of starts in ' . self::PROJECT_AHEAD . ' days' . ($p['location'] !== '' ? ', at ' . $p['location'] : '') . '. Check your tasks for it are on track.', '/portal/#projects', ['cta' => 'Open the project']);
            }
        }
        return $n;
    }
}
