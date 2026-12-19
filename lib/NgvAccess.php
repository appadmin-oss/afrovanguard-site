<?php
/**
 * Who may do what on the NGV desks (audit 2026-12-05, finding 5; P1).
 *
 * Before this, every admin ran every NGV desk: the person who marks the
 * register could waive a fee, and the person who reviews a book report could
 * withdraw a participant. NGG splits the same work into capabilities granted
 * to a person; this is that model in miniature.
 *
 *   ngv_desk        intake, enrolment, visits, MoUs, certificates, training
 *   ngv_attendance  the register: corrections, excuses, held days, probation
 *   ngv_money       fees, charges, waivers, write-offs, fines, statements
 *   ngv_reading     books, courses and their reviews
 *
 * A Super Admin holds them all. An admin holds the ones granted
 * (AdminRoles::CAPS). An auditor sees every NGV page and changes nothing.
 * Every page action is listed in MAP; an action that is not listed is refused
 * to everybody below Super Admin, so a new button cannot arrive ungated
 * (tests/enforcement28 reads each page's actions and checks each is mapped).
 *
 * An admin may also be confined to some centres (admin_users.centres). Money
 * acts on a participant outside them are refused in NgvLedger::selfDealing,
 * the one sentence every money mutator already asks.
 */
declare(strict_types=1);

final class NgvAccess
{
    public const MAP = [
        'members' => [
            'admin' => 'ngv_desk', 'enroll' => 'ngv_desk', 'app_enroll' => 'ngv_desk', 'app_guardian_record' => 'ngv_desk',
            'app_guardian_resend' => 'ngv_desk', 'app_invite' => 'ngv_desk', 'app_status' => 'ngv_desk', 'cert' => 'ngv_desk',
            'cert_revoke' => 'ngv_desk', 'journey_set' => 'ngv_desk', 'training' => 'ngv_desk', 'training_stop' => 'ngv_desk',
            'request' => 'ngv_desk', 'ref_resend' => 'ngv_desk', 'ref_offline' => 'ngv_desk', 'guarantor_save' => 'ngv_desk',
            'damage_photos' => 'ngv_money', 'payment_offline' => 'ngv_money',
            'accrue' => 'ngv_money', 'backfill_preview' => 'ngv_money', 'backfill_run' => 'ngv_money', 'charge' => 'ngv_money',
            'damage' => 'ngv_money', 'damage_advance' => 'ngv_money', 'damage_notify' => 'ngv_money', 'fees_reviewed' => 'ngv_money',
            'fees_settings' => 'ngv_money', 'hold_decide' => 'ngv_money', 'payment' => 'ngv_money', 'receipt' => 'ngv_money',
            'remind_off' => 'ngv_money', 'remind_preview' => 'ngv_money', 'remind_run' => 'ngv_money', 'statement' => 'ngv_money',
            'statement_run' => 'ngv_money', 'void' => 'ngv_money', 'waive' => 'ngv_money', 'writeoff' => 'ngv_money',
            'book_review' => 'ngv_reading', 'book_spot' => 'ngv_reading', 'course_reopen' => 'ngv_reading', 'course_review' => 'ngv_reading',
        ],
        'attendance' => [
            'birthday' => 'ngv_attendance', 'card' => 'ngv_attendance', 'correct' => 'ngv_attendance', 'decide' => 'ngv_attendance',
            'excuse_day' => 'ngv_attendance', 'held' => 'ngv_attendance', 'lift' => 'ngv_attendance', 'probation' => 'ngv_attendance',
            'withdraw' => 'ngv_attendance', 'photo_ok' => 'ngv_attendance', 'photo_reject' => 'ngv_attendance',
        ],
        'books' => [
            'active' => 'ngv_reading', 'cover' => 'ngv_reading', 'ebook' => 'ngv_reading', 'people' => 'ngv_reading',
            'reviewer' => 'ngv_reading', 'save' => 'ngv_reading',
        ],
        'courses' => [
            'active' => 'ngv_reading', 'cover' => 'ngv_reading', 'save' => 'ngv_reading', 'target' => 'ngv_reading',
        ],
        'desk' => [
            'arrive' => 'ngv_desk', 'complete' => 'ngv_desk', 'guarantor' => 'ngv_desk', 'mou' => 'ngv_desk',
            'noshow' => 'ngv_desk', 'tick' => 'ngv_desk',
        ],
        'fines' => [
            'catalogue' => 'ngv_money', 'import' => 'ngv_money', 'issue' => 'ngv_money', 'pay' => 'ngv_money',
            'pay_offline' => 'ngv_money', 'people' => 'ngv_money', 'void' => 'ngv_money', 'waive' => 'ngv_money',
            'import_runs' => 'ngv_money', 'import_undo' => 'ngv_money',
        ],
        'reading-review' => [
            'book_review' => 'ngv_reading', 'book_spot' => 'ngv_reading', 'course_reopen' => 'ngv_reading', 'course_review' => 'ngv_reading',
        ],
    ];

    /** May the person acting now open the NGV staff pages at all? Admins, Super Admins and the auditor. */
    public static function canView(): bool
    {
        $role = function_exists('av_admin_role') ? av_admin_role() : '';
        return in_array($role, ['auditor', 'admin', 'superadmin'], true);
    }

    /** Does the person acting now hold this NGV trust? */
    public static function can(string $cap): bool
    {
        return class_exists('AdminRoles') && AdminRoles::hasCap($cap);
    }

    /** The capability an action needs, or '' when it is not listed (then only a Super Admin may run it). */
    public static function capFor(string $page, string $act): string
    {
        return self::MAP[$page][$act] ?? '';
    }

    /** May the person acting now run this page action? */
    public static function mayAct(string $page, string $act): bool
    {
        $role = function_exists('av_admin_role') ? av_admin_role() : '';
        if ($role === 'superadmin') return true;
        if ($role !== 'admin') return false;
        $cap = self::capFor($page, $act);
        return $cap !== '' && self::can($cap);
    }

    /** The refusal, or null when the action may run. Pages pass it straight to json_out. */
    public static function refusal(string $page, string $act): ?array
    {
        if (self::mayAct($page, $act)) return null;
        $role = function_exists('av_admin_role') ? av_admin_role() : '';
        if ($role === 'auditor') return ['ok' => false, 'code' => 'read_only', 'error' => 'An auditor can look, not change anything.'];
        $cap = self::capFor($page, $act);
        if ($cap === '') return ['ok' => false, 'code' => 'superadmin_only', 'error' => 'That action needs a Super Admin.'];
        $label = class_exists('AdminRoles') ? (AdminRoles::CAPS[$cap] ?? $cap) : $cap;
        return ['ok' => false, 'code' => 'ngv_cap', 'cap' => $cap, 'error' => 'You need the “' . explode(' — ', $label)[0] . '” trust for that. A Super Admin grants it on the Team screen.'];
    }

    /** Stop the request here unless the action may run. */
    public static function require(string $page, string $act): void
    {
        $no = self::refusal($page, $act);
        if ($no !== null) json_out($no, 403);
    }

    /* ── Centre scope ── */

    public static function centreOf(int $memberId): string
    {
        try {
            $st = Database::pdo()->prepare('SELECT centre FROM member_profiles WHERE user_id = ?');
            $st->execute([$memberId]);
            return trim((string) $st->fetchColumn());
        } catch (Throwable $e) { return ''; }
    }

    /** The centres a member of staff (by account id) is confined to; [] is every centre. */
    public static function centresOfStaff(int $uid): array
    {
        if ($uid <= 0 || !class_exists('AdminRoles')) return [];
        try {
            $st = Database::pdo()->prepare('SELECT email FROM lms_users WHERE id = ?');
            $st->execute([$uid]);
            $email = (string) $st->fetchColumn();
        } catch (Throwable $e) { return []; }
        if ($email === '' || AdminRoles::roleForEmail($email) === 'superadmin') return [];
        return AdminRoles::centresForEmail($email);
    }

    /** '' when this member of staff may act on this participant; otherwise why not. */
    public static function outOfScope(int $memberId, int $byUid): string
    {
        $mine = self::centresOfStaff($byUid);
        if (!$mine) return '';
        $theirs = self::centreOf($memberId);
        foreach ($mine as $c) if (strcasecmp($c, $theirs) === 0) return '';
        return 'This participant is at ' . ($theirs !== '' ? $theirs : 'no centre') . '. You act for ' . implode(', ', $mine) . ' only.';
    }
}
