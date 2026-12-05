<?php
/**
 * lib/CourseInvites.php — putting people on a teaching team by email,
 * including people who have no Academy account yet.
 *
 * ONE entry point, addByEmail(), is what every screen calls: the Academy
 * Studio, the main Studio's course editor and the teach console's Team tab.
 *
 *   - The email has an account → they go straight onto the team
 *     (CourseTeam::add) and are emailed that they were added, with a link to
 *     the course's teach page.
 *   - It has none → a PENDING INVITATION (course_invites): a single-use token,
 *     stored only as its SHA-256 hash, that expires after TTL_DAYS, emailed to
 *     the address through the site mailer. Opening the link
 *     (academy/join.php) lets them set a name and password — or sign in, if
 *     an account has appeared since — and the seat is applied as they accept.
 *
 * Who may invite is who may change the team: CourseTeam::mayManage() (the
 * course lead, Academy staff, or the Studio's admin console). Pending
 * invitations are listed on the team screens, where they can be resent (a
 * fresh token; the old link stops working) or revoked. Every step is on the
 * Academy audit trail (lms_audit) as team.invite*.
 *
 * Rate limiting is the CALLER's job (the endpoints use av_rate_ok_for), so this
 * class stays callable from tests and scripts. The table is created by
 * CourseTeam::ddl() with the rest of the team tables.
 */
declare(strict_types=1);

final class CourseInvites
{
    /** How long an invitation link works. */
    public const TTL_DAYS = 14;

    private static ?int $clock = null;

    /** Pin "now" for tests. */
    public static function setClock(?int $ts): void { self::$clock = $ts; }
    private static function now(): int { return self::$clock ?? time(); }
    private static function stamp(?int $ts = null): string { return gmdate('Y-m-d H:i:s', $ts ?? self::now()); }

    /**
     * Put this email on the course's team with this role, inviting them if
     * they have no account. The one way every screen adds somebody.
     * @return array{ok:bool, error?:string, code?:string, added?:bool, invited?:bool, invite_id?:int, sent?:bool}
     */
    public static function addByEmail(int $courseId, string $email, string $role, int $by): array
    {
        CourseTeam::ensure();
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Enter a valid email address.'];
        if (!in_array($role, CourseTeam::ROLES, true)) return ['ok' => false, 'error' => 'Choose a role: lead instructor, instructor, teaching assistant or external examiner.'];
        if (!CourseTeam::mayManage($courseId, $by)) return ['ok' => false, 'error' => 'Only the course lead or Academy staff can change the teaching team.'];
        $course = self::course($courseId);
        if (!$course) return ['ok' => false, 'error' => 'Course not found.'];

        $u = (new LmsRepository())->findUserByEmail($email);
        if ($u) {
            $was = CourseTeam::roleOf($courseId, (int) $u['id']);
            $r = CourseTeam::add($courseId, (int) $u['id'], $role, $by);
            if (empty($r['ok'])) return $r;
            if ($was === null) self::mailAdded($course, $u, $role);
            // Any invitation still pending for this address is now moot.
            Database::pdo()->prepare("UPDATE course_invites SET revoked_at = ? WHERE course_id = ? AND email = ? AND accepted_at = '' AND revoked_at = ''")
                ->execute([self::stamp(), $courseId, $email]);
            return ['ok' => true, 'added' => true, 'user_id' => (int) $u['id'], 'changed' => !empty($r['changed']),
                    'message' => $was === null ? $email . ' already has an account: added as ' . CourseTeam::label($role) . ' and emailed.' : 'Role changed to ' . CourseTeam::label($role) . '.'];
        }

        if ($role !== 'lead' && !CourseTeam::hasLead($courseId)) {
            return ['ok' => false, 'code' => 'needs_lead', 'error' => 'This course has no lead yet, so the first person on its team must be the lead instructor. Choose "Lead instructor" and add them again.'];
        }
        $db = Database::pdo();
        $token = bin2hex(random_bytes(32));
        $now = self::now();
        $existing = self::pendingFor($courseId, $email);
        if ($existing) {
            $db->prepare('UPDATE course_invites SET role = ?, token_hash = ?, expires_at = ?, sent_at = ?, sent_count = sent_count + 1, invited_by = ?, invited_actor = ? WHERE id = ?')
               ->execute([$role, hash('sha256', $token), self::stamp($now + self::TTL_DAYS * 86400), self::stamp($now), max(0, $by), CourseTeam::actor($by), (int) $existing['id']]);
            $id = (int) $existing['id'];
        } else {
            $db->prepare('INSERT INTO course_invites (course_id, email, role, token_hash, invited_by, invited_actor, created_at, expires_at, sent_at, sent_count) VALUES (?,?,?,?,?,?,?,?,?,1)')
               ->execute([$courseId, $email, $role, hash('sha256', $token), max(0, $by), CourseTeam::actor($by), self::stamp($now), self::stamp($now + self::TTL_DAYS * 86400), self::stamp($now)]);
            $id = (int) $db->lastInsertId();
        }
        $sent = self::mailInvite($course, $email, $role, $token);
        self::audit('team.invite', $courseId, $email, CourseTeam::label($role) . ($existing ? ' (re-invited)' : '') . ($sent ? '' : ' · email not delivered'), $by);
        return ['ok' => true, 'invited' => true, 'invite_id' => $id, 'sent' => $sent,
                'message' => $sent ? 'No account uses ' . $email . ' yet, so an invitation was emailed. It works once and expires in ' . self::TTL_DAYS . ' days.'
                                   : 'Invitation saved for ' . $email . ', but the email could not be sent. Use "Resend" once mail is working.'];
    }

    /** Pending (not accepted, not revoked) invitations on a course, newest first, each flagged `expired`. */
    public static function pending(int $courseId): array
    {
        CourseTeam::ensure();
        $st = Database::pdo()->prepare("SELECT id, course_id, email, role, created_at, expires_at, sent_at, sent_count, invited_actor FROM course_invites
                                         WHERE course_id = ? AND accepted_at = '' AND revoked_at = '' ORDER BY id DESC");
        $st->execute([$courseId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['id'] = (int) $r['id'];
            $r['label'] = CourseTeam::label((string) $r['role']);
            $r['expired'] = (string) $r['expires_at'] <= self::stamp();
            $out[] = $r;
        }
        return $out;
    }

    public static function get(int $id): ?array
    {
        CourseTeam::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM course_invites WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Send a pending invitation again, with a fresh link (the old one stops working) and a fresh expiry. */
    public static function resend(int $inviteId, int $by): array
    {
        $inv = self::get($inviteId);
        if (!$inv || (string) $inv['accepted_at'] !== '' || (string) $inv['revoked_at'] !== '') return ['ok' => false, 'error' => 'That invitation is no longer pending.'];
        if (!CourseTeam::mayManage((int) $inv['course_id'], $by)) return ['ok' => false, 'error' => 'Only the course lead or Academy staff can change the teaching team.'];
        $course = self::course((int) $inv['course_id']);
        if (!$course) return ['ok' => false, 'error' => 'Course not found.'];
        $token = bin2hex(random_bytes(32));
        $now = self::now();
        Database::pdo()->prepare('UPDATE course_invites SET token_hash = ?, expires_at = ?, sent_at = ?, sent_count = sent_count + 1 WHERE id = ?')
            ->execute([hash('sha256', $token), self::stamp($now + self::TTL_DAYS * 86400), self::stamp($now), $inviteId]);
        $sent = self::mailInvite($course, (string) $inv['email'], (string) $inv['role'], $token);
        self::audit('team.invite.resend', (int) $inv['course_id'], (string) $inv['email'], $sent ? 'sent' : 'email not delivered', $by);
        return ['ok' => true, 'sent' => $sent, 'message' => $sent ? 'Invitation sent again; the earlier link no longer works.' : 'A new link was made, but the email could not be sent.'];
    }

    /** Withdraw a pending invitation; its link stops working at once. */
    public static function revoke(int $inviteId, int $by): array
    {
        $inv = self::get($inviteId);
        if (!$inv || (string) $inv['accepted_at'] !== '' || (string) $inv['revoked_at'] !== '') return ['ok' => false, 'error' => 'That invitation is no longer pending.'];
        if (!CourseTeam::mayManage((int) $inv['course_id'], $by)) return ['ok' => false, 'error' => 'Only the course lead or Academy staff can change the teaching team.'];
        Database::pdo()->prepare('UPDATE course_invites SET revoked_at = ? WHERE id = ?')->execute([self::stamp(), $inviteId]);
        self::audit('team.invite.revoke', (int) $inv['course_id'], (string) $inv['email'], CourseTeam::label((string) $inv['role']), $by);
        return ['ok' => true, 'message' => 'Invitation withdrawn; its link no longer works.'];
    }

    /**
     * The invitation a link carries, if it can still be used: not accepted,
     * not revoked, not expired. Adds the course row as `course`.
     */
    public static function lookup(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        CourseTeam::ensure();
        $st = Database::pdo()->prepare("SELECT * FROM course_invites WHERE token_hash = ? AND accepted_at = '' AND revoked_at = '' AND expires_at > ?");
        $st->execute([hash('sha256', $token), self::stamp()]);
        $inv = $st->fetch(PDO::FETCH_ASSOC);
        if (!$inv) return null;
        $inv['course'] = self::course((int) $inv['course_id']);
        return $inv['course'] ? $inv : null;
    }

    /**
     * A signed-in person accepts. Their account's email must be the one
     * invited. The token is claimed BEFORE the seat is given, so two clicks at
     * once seat them once; if the seat is refused the claim is undone.
     * @return array{ok:bool, error?:string, code?:string, course?:array, role?:string}
     */
    public static function accept(string $token, int $userId): array
    {
        $inv = self::lookup($token);
        if (!$inv) return ['ok' => false, 'code' => 'invalid', 'error' => 'This invitation link has expired, been replaced by a newer one, or was already used. Ask the course lead or an Academy admin to send it again.'];
        $st = Database::pdo()->prepare('SELECT id, email, status FROM lms_users WHERE id = ?');
        $st->execute([$userId]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u || ($u['status'] ?? 'active') !== 'active') return ['ok' => false, 'error' => 'Sign in to accept this invitation.'];
        if (strtolower((string) $u['email']) !== strtolower((string) $inv['email'])) {
            return ['ok' => false, 'code' => 'wrong_account', 'error' => 'This invitation is for ' . $inv['email'] . ', and you are signed in as ' . $u['email'] . '. Sign out, then open the link again.'];
        }
        $db = Database::pdo();
        $claim = $db->prepare("UPDATE course_invites SET accepted_at = ?, accepted_user = ? WHERE id = ? AND accepted_at = '' AND revoked_at = ''");
        $claim->execute([self::stamp(), $userId, (int) $inv['id']]);
        if ($claim->rowCount() !== 1) return ['ok' => false, 'code' => 'invalid', 'error' => 'This invitation was already used.'];
        $r = CourseTeam::seatFromInvite((int) $inv['course_id'], $userId, (string) $inv['role'], (int) $inv['invited_by'], (int) $inv['id']);
        if (empty($r['ok'])) {
            $db->prepare("UPDATE course_invites SET accepted_at = '', accepted_user = 0 WHERE id = ?")->execute([(int) $inv['id']]);
            return $r;
        }
        self::audit('team.invite.accept', (int) $inv['course_id'], (string) $inv['email'], CourseTeam::label((string) $inv['role']), $userId);
        return ['ok' => true, 'course' => $inv['course'], 'role' => (string) $inv['role']];
    }

    /**
     * Somebody with no account accepts: the account is created from the name
     * and password they chose (its address is proven — the link reached it),
     * they are signed in, and the seat applied.
     */
    public static function acceptNew(string $token, string $name, string $password): array
    {
        $inv = self::lookup($token);
        if (!$inv) return ['ok' => false, 'code' => 'invalid', 'error' => 'This invitation link has expired, been replaced by a newer one, or was already used. Ask the course lead or an Academy admin to send it again.'];
        if ((new LmsRepository())->findUserByEmail((string) $inv['email'])) {
            return ['ok' => false, 'code' => 'has_account', 'error' => 'An account already uses ' . $inv['email'] . '. Sign in with it, then open this link again.'];
        }
        $reg = LmsAuth::registerVerified($name, (string) $inv['email'], $password);
        if (empty($reg['ok'])) return $reg;
        return self::accept($token, (int) $reg['id']);
    }

    /** The link an invitation email carries. */
    public static function link(string $token): string { return academy_url('join.php?token=' . $token); }

    /* ══ Internals ════════════════════════════════════════════════════════ */

    private static function pendingFor(int $courseId, string $email): ?array
    {
        $st = Database::pdo()->prepare("SELECT * FROM course_invites WHERE course_id = ? AND email = ? AND accepted_at = '' AND revoked_at = '' ORDER BY id DESC LIMIT 1");
        $st->execute([$courseId, $email]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function course(int $id): ?array
    {
        if ($id <= 0) return null;
        $st = Database::pdo()->prepare('SELECT id, slug, title FROM courses WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

    /** The invitation email. Best effort: a failed send is reported, never thrown. */
    private static function mailInvite(array $course, string $email, string $role, string $token): bool
    {
        if (!class_exists('Mailer')) return false;
        try {
            $subject = 'You are invited to teach ' . $course['title'] . ' — Afrovanguard Academy';
            $html = Mailer::shell('You are invited to teach', [
                'Hello,',
                'You have been invited to join the teaching team of <strong>' . self::h((string) $course['title']) . '</strong> on the Afrovanguard Academy as <strong>' . self::h(CourseTeam::label($role)) . '</strong>.',
                self::h(CourseTeam::ROLE_HELP[$role] ?? ''),
                'Open the link to set your name and password (or sign in, if you already have an account). It works once and expires in ' . self::TTL_DAYS . ' days.',
                'If you were not expecting this, you can ignore this email.',
            ], ['url' => self::link($token), 'text' => 'Accept the invitation'], 'An invitation to teach on the Afrovanguard Academy.', ['eyebrow' => 'Afrovanguard Academy']);
            return Mailer::send($email, $subject, $html);
        } catch (Throwable $e) { error_log('[invite] mail: ' . $e->getMessage()); return false; }
    }

    /** "You were added" — for somebody who already had an account. */
    private static function mailAdded(array $course, array $u, string $role): void
    {
        if (!class_exists('Mailer')) return;
        try {
            $first = explode(' ', trim((string) ($u['name'] ?? '')))[0] ?: 'there';
            $subject = 'You have been added to the teaching team of ' . $course['title'];
            $html = Mailer::shell('You are on the teaching team', [
                'Hi ' . self::h($first) . ',',
                'You have been added to the teaching team of <strong>' . self::h((string) $course['title']) . '</strong> as <strong>' . self::h(CourseTeam::label($role)) . '</strong>.',
                self::h(CourseTeam::ROLE_HELP[$role] ?? ''),
                'Your teaching page is where the course\'s marking, gradebook and team live. Sign in with ' . self::h((string) $u['email']) . ' to open it.',
            ], ['url' => academy_url('teach/' . $course['slug'] . '/'), 'text' => 'Open your teaching page'], 'You have been added to a teaching team.', ['eyebrow' => 'Afrovanguard Academy']);
            Mailer::send((string) $u['email'], $subject, $html);
        } catch (Throwable $e) { error_log('[invite] added mail: ' . $e->getMessage()); }
    }

    private static function audit(string $action, int $courseId, string $email, string $detail, int $by): void
    {
        try { (new LmsRepository())->audit($action, 'course#' . $courseId . ' ' . $email, $detail, CourseTeam::actor($by)); }
        catch (Throwable $e) { error_log('[invite] audit: ' . $e->getMessage()); }
    }
}
