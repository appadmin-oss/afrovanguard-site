<?php
/**
 * lib/LmsAuth.php — learner / instructor accounts for the Academy.
 * DB-backed sessions (httpOnly cookie holding a random token; only its
 * SHA-256 hash is stored, so a DB leak ≠ session takeover).
 */
declare(strict_types=1);

final class LmsAuth
{
    const COOKIE = 'av_lms';
    const TTL = 2592000; // 30 days

    /**
     * Access ladder. `role` is the single RBAC field; higher rank ⊇ lower.
     *   learner   — public account (email or generic Google)
     *   member    — @afrovanguard.org.ng (verified) → mentorship access
     *   mentor    — member + can manage mentees
     *   instructor— legacy/teaching peer of mentor (kept for course authoring)
     *   coordinator — manages members + programmes
     *   admin     — full control
     */
    const ROLE_RANK = ['learner' => 0, 'member' => 10, 'mentor' => 20, 'instructor' => 20, 'coordinator' => 30, 'admin' => 40];

    private static ?array $cache = null;
    private static bool $checked = false;

    /* ── Role / access helpers ─────────────────────────────────── */
    public static function rank(?string $role): int { return self::ROLE_RANK[$role ?? 'learner'] ?? 0; }
    public static function atLeast(?array $u, string $role): bool { return $u !== null && self::rank((string) ($u['role'] ?? 'learner')) >= (self::ROLE_RANK[$role] ?? 99); }
    public static function isOrgEmail(string $email): bool {
        $at = strrchr(strtolower(trim($email)), '@');
        return $at !== false && substr($at, 1) === strtolower((string) (defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng'));
    }
    /**
     * Is this an Afrovanguard member? An elevated ROLE (an act by the office),
     * or an explicit VERIFICATION (lib/MemberVerification.php). Being declined
     * beats both.
     *
     * It used to be "or an org-domain email", which made a member of anybody
     * the organisation had ever given an address to — a contractor, a
     * one-week volunteer, somebody who left two years ago, a shared inbox —
     * for ever, with no record of anybody having decided it. Everybody that
     * rule covered on the day this changed is grandfathered, so nobody lost
     * access; the address confers nothing on anyone new.
     *
     * The domain is still read for what it actually tells you — whether to
     * require a sign-in code, which Workspace account somebody has, how the
     * community segments — and none of that is membership.
     */
    public static function isOrgMember(?array $u): bool {
        if ($u === null) return false;
        $id = (int) ($u['id'] ?? 0);
        if ($id > 0 && class_exists('MemberVerification')) {
            if (MemberVerification::isDeclined($id)) return false;
            if (MemberVerification::isVerified($id)) return true;
        }
        return self::rank((string) ($u['role'] ?? '')) >= self::ROLE_RANK['member'];
    }
    public static function canMentor(?array $u): bool { return self::atLeast($u, 'mentor'); }
    public static function canManageMembers(?array $u): bool { return self::atLeast($u, 'coordinator'); }
    public static function canTeach(?array $u): bool { return $u !== null && in_array((string) ($u['role'] ?? ''), ['instructor', 'coordinator', 'admin'], true); }

    public static function register(string $name, string $email, string $password, string $role = 'learner'): array
    {
        $name = trim($name); $email = strtolower(trim($email));
        if ($name === '') return ['ok' => false, 'error' => 'Please enter your name.'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Enter a valid email address.'];
        if ($e = AuthPolicy::passwordError($password)) return ['ok' => false, 'error' => $e];
        self::ensureSecurity();
        $db = Database::pdo();
        $ex = $db->prepare('SELECT id FROM lms_users WHERE email = ?'); $ex->execute([$email]);
        if ($ex->fetchColumn()) return ['ok' => false, 'error' => 'An account with that email already exists. Try signing in.'];
        $role = in_array($role, ['learner', 'instructor'], true) ? $role : 'learner';
        // New password accounts start UNVERIFIED — no session until the emailed
        // link is clicked. (Google/OAuth accounts are created already-verified.)
        $db->prepare('INSERT INTO lms_users (name, email, password_hash, role, email_verified, has_password) VALUES (?,?,?,?,0,1)')
           ->execute([$name, $email, password_hash($password, PASSWORD_BCRYPT), $role]);
        $id = (int) $db->lastInsertId();
        $full = self::byId($id);
        if ($full) self::sendVerification($full);
        if (class_exists('Events')) Events::emit('member.created', ['email' => $email, 'name' => $name, 'role' => $role, 'via' => 'register']);
        return ['ok' => true, 'verify_required' => true, 'email' => $email,
                'message' => 'Account created. Check your inbox for a link to verify your email and finish signing in.'];
    }

    /** Issue a fresh single-use verification token and email the link (24h TTL). */
    private static function sendVerification(array $u): void
    {
        $token = bin2hex(random_bytes(32));
        Database::pdo()->prepare('UPDATE lms_users SET verify_hash = ?, verify_expires = ? WHERE id = ?')
            ->execute([hash('sha256', $token), date('Y-m-d H:i:s', time() + 86400), (int) $u['id']]);
        if (!class_exists('Mailer')) return;
        $site = defined('SITE_URL') ? rtrim(SITE_URL, '/') : 'https://afrovanguard.org.ng';
        $link = $site . '/academy/api.php?action=verify-email&token=' . $token;
        $html = Mailer::shell(
            'Confirm your email',
            [
                'Hi ' . htmlspecialchars((string) $u['name'], ENT_QUOTES) . ',',
                'Welcome to Afrovanguard. Confirm this email address to activate your account and sign in.',
                'This link expires in 24 hours. If you didn’t create an account, you can safely ignore this message.',
            ],
            ['url' => $link, 'text' => 'Verify my email'],
            'Confirm your email to activate your Afrovanguard account.'
        );
        Mailer::send((string) $u['email'], 'Verify your email — Afrovanguard', $html);
    }

    /**
     * Redeem a verification token (single-use). On success marks the account
     * verified, clears the token, starts a session, and returns the user.
     */
    public static function verifyEmailToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        $db = Database::pdo();
        // Bind UTC now (== SQLite datetime('now')) so the TEXT comparison is
        // identical on SQLite and portable to MySQL/Postgres (text vs text).
        $st = $db->prepare('SELECT * FROM lms_users WHERE verify_hash = ? AND verify_expires > ?');
        $st->execute([hash('sha256', $token), gmdate('Y-m-d H:i:s')]);
        $u = $st->fetch();
        if (!$u) return null;
        $db->prepare('UPDATE lms_users SET email_verified = 1, verify_hash = NULL, verify_expires = NULL WHERE id = ?')->execute([$u['id']]);
        /* The address is proven either way; a session is only for an active
           account. A verification link used to sign in a suspended one, past
           the refusal the password and the code both give. */
        if (($u['status'] ?? 'active') !== 'active') return null;
        self::startSession((int) $u['id']);
        if (class_exists('Notify')) { try { Notify::welcome($u); } catch (Throwable $e) {} }
        return self::byId((int) $u['id']);
    }

    /** Re-send a verification link. Enumeration-safe (caller rate-limits). */
    public static function resendVerification(string $email): void
    {
        $email = strtolower(trim($email));
        $u = self::byEmail($email);
        if ($u && (int) ($u['email_verified'] ?? 1) === 0) self::sendVerification($u);
    }

    public static function login(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        if (!AuthPolicy::allows('password')) {
            return ['ok' => false, 'error' => 'Password sign-in is turned off — use a sign-in code instead.', 'use_otp' => true];
        }
        if (AuthPolicy::passwordBlockedFor($email)) {
            return ['ok' => false, 'error' => 'For your security, this account signs in with a code. We can email you one.', 'use_otp' => true];
        }
        if ($lock = self::lockoutRemaining($email)) {
            return ['ok' => false, 'error' => 'Too many attempts. Try again in about ' . ceil($lock / 60) . ' min, or use a sign-in code.', 'use_otp' => true];
        }
        $u = self::byEmail($email);
        if (!$u || $u['status'] !== 'active' || !password_verify($password, (string) $u['password_hash'])) {
            self::recordFailure($email);
            return ['ok' => false, 'error' => 'Incorrect email or password.'];
        }
        if ((int) ($u['email_verified'] ?? 1) === 0) {
            return ['ok' => false, 'verify_required' => true, 'email' => $u['email'],
                    'error' => 'Please verify your email first — we sent you a link when you signed up. Check your inbox, or request a new one.'];
        }
        self::clearFailures($email);
        Database::pdo()->prepare('UPDATE lms_users SET last_login = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $u['id']]);
        self::startSession((int) $u['id']);
        return ['ok' => true, 'user' => self::publicUser($u)];
    }

    /**
     * Passwordless sign-in (or sign-up) with an emailed one-time code.
     * A correct code proves the address — so an unknown email creates a fresh,
     * already-verified account (org-domain emails get `member`). $name is only
     * used when the account is being created.
     */
    public static function loginWithOtp(string $email, string $code, string $name = ''): array
    {
        $email = strtolower(trim($email));
        if (!AuthPolicy::allows('otp')) return ['ok' => false, 'error' => 'Code sign-in is turned off.'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Enter a valid email address.'];
        if (!Otp::check($email, $code, 'login')) {
            return ['ok' => false, 'error' => 'That code is wrong or has expired. Request a new one.'];
        }
        $db = Database::pdo();
        $u = self::byEmail($email);
        if (!$u) {
            $display = trim($name) !== '' ? trim($name) : ucfirst(explode('@', $email)[0]);
            /* An org address is no longer a membership. A new account starts
               as a learner whatever it is, and somebody at the office verifies
               them — MemberVerification::toVerify() is where they appear. */
            $role = 'learner';
            $db->prepare('INSERT INTO lms_users (name, email, password_hash, role, email_verified) VALUES (?,?,?,?,1)')
               ->execute([$display, $email, password_hash(bin2hex(random_bytes(18)), PASSWORD_BCRYPT), $role]);
            $u = self::byEmail($email);
            if ($u && class_exists('Notify')) { try { Notify::welcome($u); } catch (Throwable $e) {} }
            if ($u && class_exists('Events')) Events::emit('member.created', ['email' => $email, 'name' => (string) $u['name'], 'role' => (string) $u['role'], 'via' => 'otp']);
        } else {
            if (($u['status'] ?? 'active') !== 'active') return ['ok' => false, 'error' => 'This account is not active. Please contact us.'];
            if ((int) ($u['email_verified'] ?? 0) === 0) self::claimUnverified((int) $u['id']);
            /* Signing in used to PROMOTE a learner on an org address to
               member. It does not: nobody becomes a member by signing in. */
        }
        if (!$u) return ['ok' => false, 'error' => 'Could not complete sign-in. Please try again.'];
        self::clearFailures($email);
        $db->prepare('UPDATE lms_users SET last_login = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $u['id']]);
        self::startSession((int) $u['id']);
        return ['ok' => true, 'user' => self::publicUser($u), 'has_password' => self::hasPassword((int) $u['id'])];
    }

    /**
     * Create an account whose address is ALREADY proven, and sign it in. The
     * only caller is an accepted teaching invitation (lib/CourseInvites.php):
     * the single-use link was emailed to this address, so whoever holds it
     * reads that inbox — the same proof an emailed sign-in code gives. Like a
     * code sign-in, the account starts as a learner; the team seat it is being
     * created for decides anything more (CourseTeam::syncUserRole).
     * @return array{ok:bool, error?:string, id?:int}
     */
    public static function registerVerified(string $name, string $email, string $password): array
    {
        $name = mb_substr(trim($name), 0, 120); $email = strtolower(trim($email));
        if ($name === '') return ['ok' => false, 'error' => 'Please enter your name.'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Enter a valid email address.'];
        if ($e = AuthPolicy::passwordError($password)) return ['ok' => false, 'error' => $e];
        self::ensureSecurity();
        if (self::byEmail($email)) return ['ok' => false, 'error' => 'An account with that email already exists. Sign in instead.'];
        $db = Database::pdo();
        $db->prepare("INSERT INTO lms_users (name, email, password_hash, role, email_verified, has_password, status) VALUES (?,?,?,'learner',1,1,'active')")
           ->execute([$name, $email, password_hash($password, PASSWORD_BCRYPT)]);
        $id = (int) $db->lastInsertId();
        if (class_exists('Events')) Events::emit('member.created', ['email' => $email, 'name' => $name, 'role' => 'learner', 'via' => 'teaching_invite']);
        $db->prepare('UPDATE lms_users SET last_login = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $id]);
        self::startSession($id);
        return ['ok' => true, 'id' => $id];
    }

    /**
     * The address's owner has just proved it (an emailed code, or Google) on an
     * account that was never verified. Whoever registered that account first
     * chose its password without ever proving the address, so that password is
     * not the owner's: it is discarded, with any session, before the owner is
     * signed in. Kept, it let somebody register a member's email in advance and
     * sign in as them the moment the member first used a code or Google.
     */
    private static function claimUnverified(int $id): void
    {
        self::ensureSecurity();
        $db = Database::pdo();
        $db->prepare('UPDATE lms_users SET email_verified = 1, verify_hash = NULL, verify_expires = NULL, password_hash = ?, has_password = 0 WHERE id = ? AND email_verified = 0')
           ->execute([password_hash(bin2hex(random_bytes(18)), PASSWORD_BCRYPT), $id]);
        $db->prepare('DELETE FROM lms_sessions WHERE user_id = ?')->execute([$id]);
        if (class_exists('McpOAuth')) { try { McpOAuth::revokeAllFor($id); } catch (Throwable $e) { error_log('[auth] claim: could not end app connections: ' . $e->getMessage()); } }
    }

    /** Set (or change) the signed-in member's password — the "add a password
     *  after verifying" path. Validated against the live security policy. */
    public static function setPassword(int $userId, string $new): array
    {
        if ($userId <= 0) return ['ok' => false, 'error' => 'Please sign in first.'];
        if ($e = AuthPolicy::passwordError($new)) return ['ok' => false, 'error' => $e];
        self::ensureSecurity();
        Database::pdo()->prepare('UPDATE lms_users SET password_hash = ?, has_password = 1 WHERE id = ?')
            ->execute([password_hash($new, PASSWORD_BCRYPT), $userId]);
        /* Every other device signs in again; this one stays signed in. */
        $mine = (string) ($_COOKIE[self::COOKIE] ?? '');
        Database::pdo()->prepare('DELETE FROM lms_sessions WHERE user_id = ? AND token_hash <> ?')
            ->execute([$userId, preg_match('/^[a-f0-9]{40}$/', $mine) ? hash('sha256', $mine) : '']);
        /* Apps connected through the old password end too (ADR 0149 amendment 2). */
        if (class_exists('McpOAuth')) { try { McpOAuth::revokeAllFor($userId); } catch (Throwable $e) { error_log('[auth] password: could not end app connections: ' . $e->getMessage()); } }
        if (class_exists('Events')) { try { Events::emit('member.password.set', ['user_id' => $userId]); } catch (Throwable $e) {} }
        return ['ok' => true, 'message' => 'Password saved. You can now sign in with it.'];
    }

    /* ── Forgotten password ──────────────────────────────────────────────────
       The site signs people in by emailed code as well as by password, so a
       reset is not the only way back in — but an account WITH a password and
       no way to change it is a dead end, and it was one.

       Two rules shape what follows:

       1. It never says whether an address has an account. The answer to
          "forgot password" is the same sentence either way, or the form
          becomes a way to ask the site who its members are. The existing
          otp-request endpoint already works this way.
       2. The token is stored hashed and used once. A reset link sitting in a
          mailbox is a password; it is treated like one. */

    public const RESET_TTL = 3600;   // one hour

    /** Start a reset. Always reports the same thing, account or no account. */
    public static function requestPasswordReset(string $email): array
    {
        $same = ['ok' => true, 'message' => 'If that address has an account, a reset link is on its way.'];
        $email = strtolower(trim($email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) return $same;
        self::ensureSecurity();
        try {
            $db = Database::pdo();
            $st = $db->prepare("SELECT id, name, email FROM lms_users WHERE email = ? AND status = 'active'");
            $st->execute([$email]);
            $u = $st->fetch(PDO::FETCH_ASSOC);
            if (!$u) return $same;

            /* One live token per account: asking twice retires the first, so a
               link forwarded or logged earlier stops working. */
            $db->prepare("UPDATE lms_password_resets SET used_at = ? WHERE user_id = ? AND used_at = ''")
               ->execute([gmdate('Y-m-d H:i:s'), (int) $u['id']]);

            $token = bin2hex(random_bytes(32));
            $ip    = function_exists('av_client_ip') ? (string) av_client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            $db->prepare('INSERT INTO lms_password_resets (user_id, token_hash, ip, expires_at, used_at, created_at) VALUES (?,?,?,?,?,?)')
               ->execute([(int) $u['id'], hash('sha256', $token), $ip,
                          gmdate('Y-m-d H:i:s', time() + self::RESET_TTL), '', gmdate('Y-m-d H:i:s')]);

            if (class_exists('Mailer') && method_exists('Mailer', 'sendTemplate')) {
                $site = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '';
                Mailer::sendTemplate((string) $u['email'], 'password_reset', [
                    'first_name'       => explode(' ', trim((string) $u['name']))[0] ?: 'there',
                    'reset_url'        => $site . '/login/?reset=' . $token,
                    'expires_minutes'  => (string) (int) (self::RESET_TTL / 60),
                    'request_time'     => date('j M Y, g:ia'),
                    'request_location' => $ip !== '' ? $ip : 'an unrecognised device',
                ]);
            }
        } catch (Throwable $e) { error_log('[auth] reset request: ' . $e->getMessage()); }
        return $same;
    }

    /** Whose reset this token is, if it is live. Null for spent/expired/junk. */
    public static function resetTokenUser(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        self::ensureSecurity();
        try {
            $st = Database::pdo()->prepare(
                "SELECT r.id, r.user_id, u.name, u.email
                   FROM lms_password_resets r JOIN lms_users u ON u.id = r.user_id
                  WHERE r.token_hash = ? AND r.used_at = '' AND r.expires_at > ?
                  LIMIT 1");
            $st->execute([hash('sha256', $token), gmdate('Y-m-d H:i:s')]);
            return $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) { return null; }
    }

    /**
     * Finish a reset: set the password, spend the token, and sign every other
     * session out — whoever took the account is holding a cookie, and a new
     * password that leaves their session alive has changed nothing.
     */
    public static function completePasswordReset(string $token, string $password): array
    {
        $row = self::resetTokenUser($token);
        if (!$row) return ['ok' => false, 'error' => 'That reset link has expired or been used. Ask for a new one.'];
        if ($e = AuthPolicy::passwordError($password)) return ['ok' => false, 'error' => $e];
        $db = Database::pdo();
        /* email_verified too: clicking a link we posted to that mailbox IS
           proof of control over it. Without this, somebody who never got
           round to verifying can complete a reset and still be told to
           verify — a dead end at the end of the road out of a dead end. */
        /* The link is spent FIRST and only once: of two requests carrying it,
           only the one that changed the row sets a password. */
        $spend = $db->prepare("UPDATE lms_password_resets SET used_at = ? WHERE id = ? AND used_at = ''");
        $spend->execute([gmdate('Y-m-d H:i:s'), (int) $row['id']]);
        if ($spend->rowCount() !== 1) return ['ok' => false, 'error' => 'That reset link has expired or been used. Ask for a new one.'];
        $db->prepare('UPDATE lms_users SET password_hash = ?, has_password = 1, email_verified = 1 WHERE id = ?')
           ->execute([password_hash($password, PASSWORD_BCRYPT), (int) $row['user_id']]);
        /* A reset exists for the case where somebody else is reading the inbox.
           Every other way in through that inbox ends with it: a sign-in code
           taken from the mailbox beforehand is a complete credential that needs
           no password, and it used to stay live for its whole window. */
        try { Otp::ensure(); $db->prepare('UPDATE lms_otps SET consumed = 1 WHERE email = ? AND consumed = 0')->execute([strtolower((string) $row['email'])]); }
        catch (Throwable $e) { error_log('[auth] reset: could not retire sign-in codes: ' . $e->getMessage()); }
        try { $db->prepare('DELETE FROM lms_sessions WHERE user_id = ?')->execute([(int) $row['user_id']]); }
        catch (Throwable $e) { error_log('[auth] reset: could not clear sessions: ' . $e->getMessage()); }
        if (class_exists('McpOAuth')) { try { McpOAuth::revokeAllFor((int) $row['user_id']); } catch (Throwable $e) { error_log('[auth] reset: could not end app connections: ' . $e->getMessage()); } }
        if (class_exists('Events')) { try { Events::emit('member.password.reset', ['user_id' => (int) $row['user_id']]); } catch (Throwable $e) {} }
        /* The only mail this flow sent was the one ASKING, which an attacker in
           the inbox simply deletes. The notice after the fact is the one they
           cannot pre-empt, and it says what to do instead of "reset it again". */
        if (class_exists('Mailer')) {
            try {
                $first = htmlspecialchars(explode(' ', trim((string) $row['name']))[0] ?: 'there', ENT_QUOTES, 'UTF-8');
                Mailer::send((string) $row['email'], 'Your Afrovanguard password was changed',
                    '<p>Hello ' . $first . ',</p><p>The password on your Afrovanguard account was changed on '
                    . htmlspecialchars(gmdate('j M Y, H:i') . ' UTC', ENT_QUOTES, 'UTF-8') . '. Every device was signed out.</p>'
                    . '<p>If this was not you, someone may be able to read your email. Secure your email account first, then contact us at the Academy so we can lock the account.</p>');
            } catch (Throwable $e) { error_log('[auth] reset notice: ' . $e->getMessage()); }
        }
        return ['ok' => true, 'message' => 'Password changed. Sign in with it now.'];
    }

    /**
     * Sign in (or provision) an account from a verified OAuth profile (Google).
     * Funnels every OAuth path through one place: find-or-create by email,
     * grant `member` on a VERIFIED org-domain email (never downgrade an existing
     * higher role), then start the session. Created accounts are passwordless
     * (a random unusable hash) so password login can't be used against them.
     */
    public static function oauthSignIn(string $email, string $name, bool $emailVerified, string $provider = 'google', ?bool $orgDomainVerified = null): array
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Your provider did not return a usable email.'];
        /* An unverified address proves nothing about who holds it, and this
           finds the account BY that address — so it would sign a stranger in
           as its owner. Refused, whatever the caller does. */
        if (!$emailVerified) return ['ok' => false, 'code' => 'unverified', 'error' => 'Your provider has not verified that email address.'];
        /* $orgDomainVerified — Google's hd claim, via GoogleAuth::orgVerified —
           used to decide the member role here, and no longer decides
           anything: a provider vouching for a domain proves who holds the
           address, not that the organisation considers them a member. It
           stays on the signature because callers pass it and it is the right
           signal to have in hand; nothing in this method reads it now. */
        $db = Database::pdo();
        $u = self::byEmail($email);
        if (!$u) {
            $display = $name !== '' ? $name : ucfirst(explode('@', $email)[0]);
            $role = 'learner';
            $db->prepare('INSERT INTO lms_users (name, email, password_hash, role, email_verified) VALUES (?,?,?,?,?)')
               ->execute([$display, $email, password_hash(bin2hex(random_bytes(18)), PASSWORD_BCRYPT), $role, $emailVerified ? 1 : 0]);
            $u = self::byEmail($email);
            if ($u && class_exists('Notify')) Notify::welcome($u);
            if ($u && class_exists('Events')) Events::emit('member.created', ['email' => $email, 'name' => (string) $u['name'], 'role' => (string) $u['role'], 'via' => $provider]);
        } else {
            if (($u['status'] ?? 'active') !== 'active') return ['ok' => false, 'code' => 'inactive', 'error' => 'This account is not active. Please contact us.'];
            // A successful OAuth sign-in proves email ownership — clear any pending verification.
            if ($emailVerified && (int) ($u['email_verified'] ?? 0) === 0) self::claimUnverified((int) $u['id']);
            /* Signing in with Google used to promote a learner on an org
               address to member. It does not: nobody becomes a member by
               signing in, by any door. */
        }
        if (!$u) return ['ok' => false, 'error' => 'Could not complete sign-in. Please try again.'];
        $db->prepare('UPDATE lms_users SET last_login = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s'), $u['id']]);
        self::startSession((int) $u['id']);
        return ['ok' => true, 'user' => self::publicUser($u)];
    }

    public static function logout(): void
    {
        $tok = $_COOKIE[self::COOKIE] ?? '';
        if ($tok && preg_match('/^[a-f0-9]{40}$/', $tok)) {
            Database::pdo()->prepare('DELETE FROM lms_sessions WHERE token_hash = ?')->execute([hash('sha256', $tok)]);
        }
        setcookie(self::COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
        self::hint(false);
        unset($_COOKIE[self::COOKIE]); self::$cache = null; self::$checked = false;
        /* Signing out of the site ends the Studio too. A bridged admin cookie
           would be refused on its next request anyway (AdminRoles::current
           re-checks the member), but a credential that lingers in the jar after
           "Sign out" is one a shared computer's next user inherits. */
        if (function_exists('av_admin_cookie_clear')) av_admin_cookie_clear();
    }

    /**
     * `av_si` — a readable "signed in" hint for pages the server does not
     * render (the static .html pages), so their nav can show My portal instead
     * of Sign in / Join the Movement before first paint. It carries nothing
     * but "1": the session itself stays in the HttpOnly `av_lms` cookie, and a
     * hint that outlives its session is cleared the next time PHP sees it.
     */
    const HINT = 'av_si';
    public static function hint(bool $on, int $ttl = 0): void
    {
        if ($on) $_COOKIE[self::HINT] = '1'; else unset($_COOKIE[self::HINT]);
        if (headers_sent()) return;
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        setcookie(self::HINT, $on ? '1' : '', ['expires' => $on ? time() + $ttl : time() - 3600, 'path' => '/', 'secure' => $secure, 'httponly' => false, 'samesite' => 'Lax']);
    }

    public static function user(): ?array
    {
        if (self::$checked) return self::$cache;
        self::$checked = true;
        $tok = $_COOKIE[self::COOKIE] ?? '';
        if (!$tok || !preg_match('/^[a-f0-9]{40}$/', $tok)) { if (!empty($_COOKIE[self::HINT])) self::hint(false); return self::$cache = null; }
        $st = Database::pdo()->prepare(
            'SELECT u.* FROM lms_sessions s JOIN lms_users u ON u.id = s.user_id
             WHERE s.token_hash = ? AND s.expires_at > ? AND u.status = \'active\''
        );
        $st->execute([hash('sha256', $tok), gmdate('Y-m-d H:i:s')]);
        $u = $st->fetch();
        if (!$u && !empty($_COOKIE[self::HINT])) self::hint(false);
        return self::$cache = ($u ?: null);
    }

    public static function require(): array { $u = self::user(); if (!$u) json_out(['ok' => false, 'error' => 'Please sign in.'], 401); return $u; }
    public static function publicUser(array $u): array {
        return ['id' => (int) $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'],
                'org' => self::isOrgMember($u), 'can_mentor' => self::canMentor($u)];
    }

    private static function byId(int $id): ?array { $s = Database::pdo()->prepare('SELECT * FROM lms_users WHERE id = ?'); $s->execute([$id]); return $s->fetch() ?: null; }
    private static function byEmail(string $e): ?array { $s = Database::pdo()->prepare('SELECT * FROM lms_users WHERE email = ?'); $s->execute([$e]); return $s->fetch() ?: null; }

    /** Does this account carry a usable (member-set) password? OAuth/OTP-created
     *  accounts get a random unusable hash and read as false. */
    public static function hasPassword(int $userId): bool
    {
        self::ensureSecurity();
        $s = Database::pdo()->prepare('SELECT has_password FROM lms_users WHERE id = ?'); $s->execute([$userId]);
        return (int) $s->fetchColumn() === 1;
    }

    private static function startSession(int $userId): void
    {
        $ttl = class_exists('AuthPolicy') ? AuthPolicy::sessionTtlSeconds() : self::TTL;
        $token = bin2hex(random_bytes(20));
        Database::pdo()->prepare('INSERT INTO lms_sessions (token_hash, user_id, ip, ua, expires_at) VALUES (?,?,?,?,?)')
            ->execute([hash('sha256', $token), $userId, av_client_ip(), substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 240), date('Y-m-d H:i:s', time() + $ttl)]);
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        setcookie(self::COOKIE, $token, ['expires' => time() + $ttl, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
        self::hint(true, $ttl);
        $_COOKIE[self::COOKIE] = $token; self::$cache = null; self::$checked = false;
        /* A volunteer is recognised as they sign in (lib/Volunteers.php). */
        /* An NGG volunteer seeded from a file is linked to them first (lib/VolunteerSeeds.php). */
        if (class_exists('VolunteerSeeds')) VolunteerSeeds::claim($userId);
        if (class_exists('Volunteers')) Volunteers::recognizeAtLogin($userId);
    }

    /* ── security tables / brute-force lockout ──────────────────────
       Additive, lazily ensured so existing databases pick them up with no
       manual migration: a has_password flag on lms_users + a small per
       (email+IP) throttle table. Driver-aware. */
    private static function ensureSecurity(): void
    {
        static $done = false;
        if ($done) return;
        $db = Database::pdo();
        try {
            if (class_exists('Database') && method_exists('Database', 'columnExists')
                && !Database::columnExists('lms_users', 'has_password')) {
                $db->exec('ALTER TABLE lms_users ADD COLUMN has_password INTEGER NOT NULL DEFAULT 0');
            }
        } catch (Throwable $e) { /* column already there / race — fine */ }
        $ddl = "CREATE TABLE IF NOT EXISTS lms_login_throttle (
            ident VARCHAR(64) PRIMARY KEY,
            fails INTEGER NOT NULL DEFAULT 0,
            locked_until VARCHAR(32) NOT NULL DEFAULT '',
            updated_at VARCHAR(32) NOT NULL DEFAULT ''
        );
        CREATE TABLE IF NOT EXISTS lms_password_resets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL DEFAULT 0,
            token_hash VARCHAR(64) NOT NULL DEFAULT '',
            ip VARCHAR(64) NOT NULL DEFAULT '',
            expires_at VARCHAR(32) NOT NULL DEFAULT '',
            used_at VARCHAR(32) NOT NULL DEFAULT '',
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        );";
        $drv = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        try { Database::execSchema($db, $ddl); } catch (Throwable $e) {}
        $done = true;
    }

    private static function throttleIdent(string $email): string
    {
        return hash('sha1', strtolower(trim($email)) . '|' . av_client_ip());
    }

    /** Seconds remaining on a lockout for this email+IP, or 0 if clear/off. */
    private static function lockoutRemaining(string $email): int
    {
        $threshold = (int) AuthPolicy::get()['lockout_threshold'];
        if ($threshold <= 0) return 0;
        self::ensureSecurity();
        $s = Database::pdo()->prepare('SELECT locked_until FROM lms_login_throttle WHERE ident = ?');
        $s->execute([self::throttleIdent($email)]);
        $until = (string) ($s->fetchColumn() ?: '');
        if ($until === '') return 0;
        $left = strtotime($until . ' UTC') - time();
        return $left > 0 ? $left : 0;
    }

    private static function recordFailure(string $email): void
    {
        $threshold = (int) AuthPolicy::get()['lockout_threshold'];
        if ($threshold <= 0) return;
        self::ensureSecurity();
        $db = Database::pdo();
        $ident = self::throttleIdent($email);
        $now = gmdate('Y-m-d H:i:s');
        /* ATOMIC. This read the count, added one in PHP and wrote it back, so a
           burst of parallel wrong passwords all read the same count and the
           lockout came late or never. Now: make sure the row exists, add one
           in the database (fails = fails + 1 — concurrent updates of one row
           queue up), and lock it once the count reaches the threshold. */
        try {
            $db->prepare("INSERT INTO lms_login_throttle (ident, fails, locked_until, updated_at) VALUES (?, 0, '', ?)")->execute([$ident, $now]);
        } catch (Throwable $e) { /* the row is there already */ }
        $db->prepare('UPDATE lms_login_throttle SET fails = fails + 1, updated_at = ? WHERE ident = ?')->execute([$now, $ident]);
        $until = gmdate('Y-m-d H:i:s', time() + (int) AuthPolicy::get()['lockout_minutes'] * 60);
        $db->prepare('UPDATE lms_login_throttle SET locked_until = ?, fails = 0 WHERE ident = ? AND fails >= ?')->execute([$until, $ident, $threshold]);
    }

    private static function clearFailures(string $email): void
    {
        if ((int) AuthPolicy::get()['lockout_threshold'] <= 0) return;
        self::ensureSecurity();
        Database::pdo()->prepare('DELETE FROM lms_login_throttle WHERE ident = ?')->execute([self::throttleIdent($email)]);
    }
}
