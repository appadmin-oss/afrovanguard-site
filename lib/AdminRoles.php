<?php
/**
 * lib/AdminRoles.php — structured admin levels for the Studio.
 *
 *   superadmin  full control (roles, DB tools, destructive actions, undo)
 *   admin       day-to-day management (content, people, mentorship, webhooks, undo)
 *   editor      content only (Diary, Academy, Moderation)
 *
 * The break-glass ADMIN_TOKEN (bearer or token login) is always SUPERADMIN.
 *
 * Only an organisation address (@afrovanguard.org.ng, AV_ORG_DOMAIN) can be an
 * admin. Refused when added, and — because a row written before this rule, or
 * straight into the table, would otherwise still open the Studio — ignored
 * when read: an off-domain entry grants nothing. The address is the identity
 * the organisation controls; a personal mailbox is one it cannot suspend.
 * Additional admins are member accounts listed in admin_users(email→role); when
 * such a member is signed in (LmsAuth) and opens the Studio, they're bridged to
 * an admin session cookie carrying their role (so CSRF/session work as usual).
 */
declare(strict_types=1);

final class AdminRoles
{
    /* An auditor ranks below an editor: it may look at everything an admin
       looks at, and change nothing (P1 — NGG keeps a read-only auditor for the
       treasurer and the board). can('editor') is false for it, so every
       ranked gate already refuses it; require_admin() and the Studio refuse
       its writes by name as well. */
    const RANK = ['auditor' => 0, 'editor' => 1, 'admin' => 2, 'superadmin' => 3];
    public const LABELS = ['auditor' => 'Auditor (read-only)', 'editor' => 'Editor', 'admin' => 'Admin', 'superadmin' => 'Super Admin'];

    private static bool $ready = false;
    /** Carried between current() and a re-issue within one request. */
    private static bool $mfa = false;

    public static function ensure(): void
    {
        if (self::$ready) return;
        try {
            Database::pdo()->exec("CREATE TABLE IF NOT EXISTS admin_users (
                email VARCHAR(191) PRIMARY KEY,
                role VARCHAR(16) NOT NULL DEFAULT 'editor',
                added_by VARCHAR(191) NOT NULL DEFAULT '',
                created_at VARCHAR(32) NOT NULL DEFAULT ''
            )");
            /* Trusts granted per person, on top of the role (see CAPS). */
            if (!Database::columnExists('admin_users', 'caps')) Database::pdo()->exec("ALTER TABLE admin_users ADD COLUMN caps VARCHAR(120) NOT NULL DEFAULT ''");
            /* Centres an admin's NGV acts are confined to; '' is every centre. */
            if (!Database::columnExists('admin_users', 'centres')) Database::pdo()->exec("ALTER TABLE admin_users ADD COLUMN centres VARCHAR(255) NOT NULL DEFAULT ''");
            self::migrateNgv();
        } catch (Throwable $e) { error_log('[adminroles] ensure: ' . $e->getMessage()); }
        self::$ready = true;
    }

    /**
     * Once: the admins already on the team keep the NGV desks they ran the day
     * the trusts arrived. The marker row in admin_meta means it never runs
     * again, so a trust a Super Admin later withdraws stays withdrawn.
     */
    private static function migrateNgv(): void
    {
        $pdo = Database::pdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_meta (k VARCHAR(64) PRIMARY KEY, v VARCHAR(255) NOT NULL DEFAULT '')");
        $st = $pdo->prepare('SELECT v FROM admin_meta WHERE k = ?'); $st->execute(['ngv_caps_granted']);
        if ($st->fetchColumn() !== false) return;
        foreach ($pdo->query("SELECT email, caps FROM admin_users WHERE role = 'admin'")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $have = array_filter(array_map('trim', explode(',', (string) $r['caps'])));
            $pdo->prepare('UPDATE admin_users SET caps = ? WHERE email = ?')->execute([implode(',', array_values(array_unique(array_merge($have, self::NGV_CAPS)))), $r['email']]);
        }
        $pdo->prepare('INSERT INTO admin_meta (k, v) VALUES (?, ?)')->execute(['ngv_caps_granted', gmdate('Y-m-d H:i:s')]);
    }

    /** The centres this address's NGV acts are confined to; [] means every centre. */
    public static function centresForEmail(string $email): array
    {
        $email = strtolower(trim($email)); if ($email === '') return [];
        self::ensure();
        try {
            $st = Database::pdo()->prepare('SELECT centres FROM admin_users WHERE email = ?'); $st->execute([$email]);
            return array_values(array_filter(array_map('trim', explode(',', (string) $st->fetchColumn())), 'strlen'));
        } catch (Throwable $e) { return []; }
    }

    /** The acting person's centres; [] is every centre (a Super Admin, the token, or an unconfined admin). */
    public static function currentCentres(): array
    {
        if (self::effective() === 'superadmin') return [];
        return self::centresForEmail(self::email());
    }

    /** Confine an admin's NGV acts to some centres, or [] for all. A Super Admin is never confined. */
    public static function setCentres(string $email, array $centres): array
    {
        $email = strtolower(trim($email));
        $role = self::roleForEmail($email);
        if ($role === '') return ['ok' => false, 'code' => 'not_admin', 'error' => 'Add them to the team first.'];
        if ($role === 'superadmin') return ['ok' => false, 'code' => 'superadmin', 'error' => 'A Super Admin works across every centre.'];
        $centres = array_values(array_unique(array_filter(array_map(static fn($c) => mb_substr(trim((string) $c), 0, 60), $centres), 'strlen')));
        $csv = implode(',', $centres);
        if (strlen($csv) > 255) return ['ok' => false, 'error' => 'Too many centres.'];
        self::ensure();
        try { Database::pdo()->prepare('UPDATE admin_users SET centres = ? WHERE email = ?')->execute([$csv, $email]); return ['ok' => true, 'centres' => $centres]; }
        catch (Throwable $e) { return ['ok' => false, 'error' => 'Could not save.']; }
    }

    /**
     * Trusts that no role carries: granted to a person, by a Super Admin. NGG
     * keeps money and the institutional record out of every bundle for the
     * same reason — an admin runs the office; who may see donors and move
     * money is a separate decision about a person. A Super Admin holds them all.
     *
     *   money           donations, donors, bank transfers to record and verify, appeals
     *   ngv_desk        NGV intake, enrolment, visits, MoUs, certificates, training
     *   ngv_attendance  the NGV register: corrections, excuses, held days, probation
     *   ngv_money       NGV fees, charges, waivers, write-offs, fines, statements
     *   ngv_reading     NGV books and courses: the catalogue and the reviews
     *
     * Admins on the team when the NGV trusts arrived were given all four once
     * (migrateNgv), so nobody lost a desk overnight; an admin added after that
     * holds none until a Super Admin grants them.
     */
    public const CAPS = [
        'money'          => 'Money — donations, donors, bank transfers, appeals',
        'people'         => 'People — the People desk (engagement, tracking, effectiveness, achievements) and face recognition for members',
        'ngv_desk'       => 'NGV desk — intake, enrolment, visits, MoUs, certificates',
        'ngv_attendance' => 'NGV attendance — register corrections, excuses, held days',
        'ngv_money'      => 'NGV money — fees, charges, waivers, write-offs, fines',
        'ngv_reading'    => 'NGV reading — books, courses and their reviews',
    ];
    public const NGV_CAPS = ['ngv_desk', 'ngv_attendance', 'ngv_money', 'ngv_reading'];

    /** The trusts this address was granted (not counting a Super Admin's, who holds all). */
    public static function capsForEmail(string $email): array
    {
        $email = strtolower(trim($email)); if ($email === '' || !self::orgEmail($email)) return [];
        self::ensure();
        try {
            $st = Database::pdo()->prepare('SELECT caps FROM admin_users WHERE email = ?'); $st->execute([$email]);
            return array_values(array_intersect(array_map('trim', explode(',', (string) $st->fetchColumn())), array_keys(self::CAPS)));
        } catch (Throwable $e) { return []; }
    }

    /** Does the person acting now hold this trust? A Super Admin always does; a role alone never does. */
    public static function hasCap(string $cap): bool
    {
        if (!isset(self::CAPS[$cap])) return false;
        $role = self::effective();
        if ($role === 'superadmin') return true;
        if ($role === '' || $role === 'auditor') return false;
        return in_array($cap, self::capsForEmail(self::email()), true);
    }

    /** What the acting person holds, for the Studio to show and hide by. */
    public static function currentCaps(): array
    {
        return array_values(array_filter(array_keys(self::CAPS), [self::class, 'hasCap']));
    }

    /** Grant or withdraw a person's trusts. Only for an admin already on the team; a Super Admin's need no grant. */
    public static function setCaps(string $email, array $caps): array
    {
        $email = strtolower(trim($email));
        $role = self::roleForEmail($email);
        if ($role === '') return ['ok' => false, 'code' => 'not_admin', 'error' => 'Add them to the team first.'];
        if ($role === 'superadmin') return ['ok' => false, 'code' => 'superadmin', 'error' => 'A Super Admin already holds every trust.'];
        if ($role === 'auditor' && array_filter($caps)) return ['ok' => false, 'code' => 'auditor', 'error' => 'An auditor looks and changes nothing, so holds no trust.'];
        $caps = array_values(array_intersect(array_map('strval', $caps), array_keys(self::CAPS)));
        self::ensure();
        try { Database::pdo()->prepare('UPDATE admin_users SET caps = ? WHERE email = ?')->execute([implode(',', $caps), $email]); return ['ok' => true, 'caps' => $caps]; }
        catch (Throwable $e) { return ['ok' => false, 'error' => 'Could not save.']; }
    }

    public static function roleForEmail(string $email): string
    {
        $email = strtolower(trim($email)); if ($email === '') return '';
        if (!self::orgEmail($email)) return '';
        self::ensure();
        try {
            $s = Database::pdo()->prepare('SELECT role FROM admin_users WHERE email = ?'); $s->execute([$email]);
            $r = (string) $s->fetchColumn();
            return isset(self::RANK[$r]) ? $r : '';
        } catch (Throwable $e) { return ''; }
    }

    /** Resolve the CURRENT request's admin role ('' if not an admin). Bridges a
     *  signed-in member-admin to a role cookie so the rest of the session works. */
    public static function current(): string
    {
        if (function_exists('av_admin_bearer_ok') && av_admin_bearer_ok()) return 'superadmin';
        $c = function_exists('av_admin_cookie_parse') ? av_admin_cookie_parse() : null;
        self::$mfa = $c !== null && !empty($c['mfa']);
        /* A token sign-in: av_admin_cookie_parse() has already checked the role
           against RANK and the MAC against the ADMIN_TOKEN it was issued under,
           so rotating the token ends it. */
        if ($c !== null && $c['src'] !== 'm') return (string) $c['role'];
        /* A bridged session is the member's: it holds only while they are
           signed in and still on the admin team, at the level they hold NOW. */
        $live = '';
        if (class_exists('LmsAuth')) {
            $u = LmsAuth::user();
            if ($u && !empty($u['email'])) $live = self::roleForEmail((string) $u['email']);
        }
        if ($live === '') {
            if ($c !== null && function_exists('av_admin_cookie_clear')) av_admin_cookie_clear();
            return '';
        }
        /* Re-issuing keeps whatever the factor said: a bridge refreshed because
           the role changed must not quietly drop a second factor already
           passed, and must not invent one that was not. */
        if (($c === null || $c['role'] !== $live) && function_exists('av_admin_cookie_issue')) av_admin_cookie_issue(43200, $live, 'm', self::$mfa);
        return $live;
    }

    /**
     * Has this session passed its second factor (lib/AdminMfa)?
     *
     * The break-glass ADMIN_TOKEN stands on its own credential and is exempt
     * — see the note in AdminMfa — so a bearer or token session answers true.
     */
    public static function mfaPassed(): bool
    {
        if (function_exists('av_admin_bearer_ok') && av_admin_bearer_ok()) return true;
        $c = function_exists('av_admin_cookie_parse') ? av_admin_cookie_parse() : null;
        if ($c === null) return false;
        if (($c['src'] ?? '') === 't') return true;
        return !empty($c['mfa']);
    }

    /** Who the Studio is for, as an address — '' for a token session. */
    public static function email(): string
    {
        if (!class_exists('LmsAuth')) return '';
        try { $u = LmsAuth::user(); return $u && !empty($u['email']) ? strtolower((string) $u['email']) : ''; }
        catch (Throwable $e) { return ''; }
    }

    /**
     * Mark this session as having passed the factor. Re-issues the bridged
     * cookie with the flag inside the signature, so nothing the browser holds
     * can set it.
     */
    public static function markMfaPassed(): void
    {
        $role = self::current();
        if ($role === '' || !function_exists('av_admin_cookie_issue')) return;
        self::$mfa = true;
        av_admin_cookie_issue(43200, $role, 'm', true);
    }

    /**
     * The one question every guarded surface asks: is this request allowed to
     * act at $min? A Studio role that has not passed its second factor is NOT
     * — the gate is here rather than at a hundred call sites, which is the
     * same reason the role check is.
     */

    public static function orgEmail(string $email): bool
    {
        return class_exists('LmsAuth') && LmsAuth::isOrgEmail($email);
    }

    public static function domain(): string
    {
        return strtolower((string) (defined('AV_ORG_DOMAIN') ? AV_ORG_DOMAIN : 'afrovanguard.org.ng'));
    }

    public static function can(string $min): bool
    {
        $cur = self::effective();
        return $cur !== '' && (self::RANK[$cur] ?? 0) >= (self::RANK[$min] ?? 99);
    }

    /**
     * The role this request may ACT with: the role it holds, or '' when a
     * second factor is required and has not been passed.
     *
     * This, not current(), is what av_admin_role() answers — so require_admin()
     * and the forty pages and API actions that ask for a role are gated by
     * the same sentence, with no edit each. current() stays the raw answer,
     * for the two endpoints that must run BEFORE the factor is passed (setting
     * one up, and entering a code) and for the Studio page, which has to tell
     * "not an admin" from "an admin who needs to finish signing in".
     */
    public static function effective(): string
    {
        $role = self::current();
        if ($role === '') return '';
        return (AdminMfa::required($role) && !self::mfaPassed()) ? '' : $role;
    }

    public static function list(): array
    {
        self::ensure();
        /* `valid` says whether the row still grants anything: an off-domain entry is listed so it can be removed, never honoured. */
        try { return array_map(static fn($r) => $r + ['valid' => self::orgEmail((string) $r['email'])],
                  Database::pdo()->query('SELECT email, role, caps, centres, added_by, created_at FROM admin_users ORDER BY role DESC, email ASC')->fetchAll(PDO::FETCH_ASSOC) ?: []); }
        catch (Throwable $e) { return []; }
    }

    public static function add(string $email, string $role, string $by = ''): array
    {
        self::ensure();
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return ['ok' => false, 'error' => 'Enter a valid email.'];
        if (!self::orgEmail($email)) return ['ok' => false, 'code' => 'org_email', 'error' => 'Only @' . self::domain() . ' addresses can be admins.'];
        if (!isset(self::RANK[$role])) return ['ok' => false, 'error' => 'Unknown role.'];
        try {
            $db = Database::pdo();
            $exists = $db->prepare('SELECT 1 FROM admin_users WHERE email=?'); $exists->execute([$email]);
            if ($exists->fetchColumn()) $db->prepare('UPDATE admin_users SET role=? WHERE email=?')->execute([$role, $email]);
            else $db->prepare('INSERT INTO admin_users (email, role, added_by, created_at) VALUES (?,?,?,?)')->execute([$email, $role, $by, gmdate('Y-m-d H:i:s')]);
            return ['ok' => true];
        } catch (Throwable $e) { return ['ok' => false, 'error' => 'Could not save.']; }
    }

    public static function remove(string $email): array
    {
        self::ensure();
        $email = strtolower(trim($email));
        /* The floor, whoever asks and by whatever door: the Studio is never left without a Super Admin. */
        if (self::roleForEmail($email) === 'superadmin' && count(self::superadmins()) <= 1) {
            return ['ok' => false, 'code' => 'last_superadmin', 'error' => 'This is the last Super Admin. Add another before removing this one.'];
        }
        try { Database::pdo()->prepare('DELETE FROM admin_users WHERE email=?')->execute([$email]); return ['ok' => true]; }
        catch (Throwable $e) { return ['ok' => false, 'error' => 'Could not remove.']; }
    }

    /** Valid Super Admins by email: an org address with the superadmin role. */
    /**
     * The organisation has exactly one Super Admin and this is them. Every "a second person
     * must approve" rule gives way for them: with nobody to ask, a hold would wait for ever.
     * What they do alone is still written to the audit trail, saying so (ADR 0068).
     */
    public static function soleSuperadmin(string $email): bool
    {
        $email = strtolower(trim($email));
        if ($email === '') return false;
        $sa = self::superadmins();
        return count($sa) === 1 && $sa[0] === $email;
    }

    /** The same, from an account id (lms_users). */
    public static function soleSuperadminId(int $uid): bool
    {
        if ($uid <= 0) return false;
        try { $s = Database::pdo()->prepare('SELECT email FROM lms_users WHERE id = ?'); $s->execute([$uid]); $em = (string) $s->fetchColumn(); }
        catch (Throwable $e) { return false; }
        return self::soleSuperadmin($em);
    }

    /**
     * ADR 0153: the one question every "somebody else must…" refusal asks. True only when
     * $who — an address, or an lms_users id — is the organisation's only Super Admin, so
     * there is nobody else to ask. Anything else (a token sign-in, an ordinary admin, one of
     * two Super Admins) is false, and the refusal stands.
     */
    public static function solo(string|int $who): bool
    {
        if (is_int($who)) return self::soleSuperadminId($who);
        $who = trim($who);
        if ($who !== '' && ctype_digit($who)) return self::soleSuperadminId((int) $who);
        /* A held act runs as "requester (approved by approver)": it is the only Super Admin's
           alone only when every person it names is them. */
        $named = self::named($who);
        if (!$named) return false;
        foreach ($named as $em) if (!self::soleSuperadmin($em)) return false;
        return true;
    }

    /** @return list<string> the addresses an actor string names, lower-cased. */
    private static function named(string $who): array
    {
        if (!preg_match_all('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', $who, $m)) return [];
        return array_values(array_unique(array_map('strtolower', $m[0])));
    }

    /**
     * solo(), and when it is true, the audit trail says so: the act a second person would
     * have made goes ahead, recorded as done alone. Call it only where the refusal would
     * otherwise apply — `if ($own && !AdminRoles::alone($by, …)) return refusal;` — so the
     * note is written for the act that needed it, and only then.
     */
    public static function alone(string|int $who, string $area, string $what, string|int $target = ''): bool
    {
        if (!self::solo($who)) return false;
        /* One note per act: a rule asked twice in one request (a wrapper and the act it calls) is written once. */
        static $said = [];
        $key = strtolower($area . '|' . $target . '|' . $what . '|' . $who);
        if (isset($said[$key])) return true;
        $said[$key] = true;
        $actor = is_int($who) || ctype_digit(trim((string) $who)) ? self::emailOfId((int) $who) : (self::named((string) $who)[0] ?? '');
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log(mb_substr($area, 0, 24), 'alone', (string) $target, '[alone: only Super Admin] ' . $what, null, $actor); }
            catch (Throwable $e) { error_log('[adminroles] alone note: ' . $e->getMessage()); }
        }
        return true;
    }

    private static function emailOfId(int $uid): string
    {
        if ($uid <= 0) return '';
        try { $s = Database::pdo()->prepare('SELECT email FROM lms_users WHERE id = ?'); $s->execute([$uid]); return strtolower((string) $s->fetchColumn()); }
        catch (Throwable $e) { return ''; }
    }

    /**
     * Who besides $me could approve what $me asks (ADR 0106): valid Studio admins and
     * Super Admins, or only Super Admins when $needs is 'superadmin'. Empty means
     * nobody: the act runs at once, recorded as done alone, instead of waiting for
     * a second person who does not exist.
     */
    public static function otherApprovers(string $me, string $needs = ''): array
    {
        $me = strtolower(trim($me));
        $out = [];
        $list = self::list();
        /* A token sign-in ("superadmin (token)") names nobody, so the person holding it was counted
           as someone else who could approve: with one admin on the team, every hold waited on the
           only admin, who was the person asking. If the actor names nobody and the team has
           one admin or none (editors cannot approve), there is nobody else: they act alone, recorded as such (ADR 0118). */
        $team = array_values(array_unique(array_map(static fn($a) => strtolower(trim((string) $a['email'])), array_filter($list, static fn($a) => !empty($a['valid']) && in_array((string) ($a['role'] ?? ''), ['admin', 'superadmin'], true)))));
        if (!filter_var($me, FILTER_VALIDATE_EMAIL) && count($team) <= 1) return [];   /* names nobody: a named person off the team is someone else */
        foreach ($list as $a) {
            if (empty($a['valid'])) continue;
            $r = (string) ($a['role'] ?? '');
            if (!($needs === 'superadmin' ? $r === 'superadmin' : in_array($r, ['admin', 'superadmin'], true))) continue;
            $e = strtolower(trim((string) $a['email']));
            if ($e !== '' && $e !== $me) $out[] = $e;
        }
        return $out;
    }

    /** The same from an account id, counting staff accounts (lms_users admin/superadmin) too, as the money desks do. */
    public static function aloneId(int $uid): bool
    {
        if ($uid <= 0) return false;
        if (self::soleSuperadminId($uid)) return true;
        try {
            $s = Database::pdo()->prepare('SELECT email FROM lms_users WHERE id = ?'); $s->execute([$uid]);
            $em = (string) $s->fetchColumn();
            if (self::otherApprovers($em)) return false;
            $o = Database::pdo()->prepare("SELECT COUNT(*) FROM lms_users WHERE role IN ('admin','superadmin') AND status = 'active' AND id <> ?");
            $o->execute([$uid]);
            return (int) $o->fetchColumn() === 0;
        } catch (Throwable $e) { return false; }
    }

    public static function superadmins(): array
    {
        self::ensure();
        try { $rows = Database::pdo()->query("SELECT email FROM admin_users WHERE role = 'superadmin'")->fetchAll(PDO::FETCH_COLUMN) ?: []; }
        catch (Throwable $e) { return []; }
        return array_values(array_filter(array_map('strtolower', array_map('strval', $rows)), [self::class, 'orgEmail']));
    }

    /**
     * Grant or change a role from the Studio (Batch L1).
     *   • Nobody changes their own role: a raise is the hole, a drop is a lockout.
     *   • Making, demoting or (see revoke) removing a Super Admin waits for a
     *     second Super Admin, when one exists. On a new install with a single
     *     Super Admin there is nobody to ask: it goes through and says so.
     *   • The person who granted it is recorded, never "token".
     */
    public static function grant(string $email, string $role, string $actor): array
    {
        $email = strtolower(trim($email));
        if ($email !== '' && strcasecmp($email, $actor) === 0) return ['ok' => false, 'code' => 'own_account', 'error' => 'Somebody else changes your own access.'];
        if (!isset(self::RANK[$role])) return ['ok' => false, 'error' => 'Unknown role.'];
        $was = self::roleForEmail($email);
        if ($was === $role) return ['ok' => true, 'unchanged' => true];
        if (($role === 'superadmin' || $was === 'superadmin') && class_exists('Approvals') && !Approvals::running()) {
            if ($was === 'superadmin' && count(self::superadmins()) <= 1) return ['ok' => false, 'code' => 'last_superadmin', 'error' => 'This is the last Super Admin. Add another before changing this one.'];
            $others = array_diff(self::superadmins(), [strtolower($actor)]);
            if ($others) {
                $what = $role === 'superadmin' ? 'Make ' . $email . ' a Super Admin' : 'Change ' . $email . ' from Super Admin to ' . $role;
                return Approvals::hold('admin_grant', ['email' => $email, 'role' => $role], $what, $actor, 'superadmin', 0, 'superadmin');
            }
        }
        $res = self::add($email, $role, $actor);
        if (!empty($res['ok']) && $role === 'superadmin' && class_exists('Approvals') && !Approvals::running()) $res['note'] = 'There was no second Super Admin to approve this, so it went through. From now on, a Super Admin is made or removed by two.';
        return $res;
    }

    /** Remove someone from the team from the Studio: never yourself, never the last Super Admin, a Super Admin only with a second. */
    public static function revoke(string $email, string $actor): array
    {
        $email = strtolower(trim($email));
        if ($email !== '' && strcasecmp($email, $actor) === 0) return ['ok' => false, 'code' => 'own_account', 'error' => 'Somebody else removes your own access.'];
        if (self::roleForEmail($email) === 'superadmin' && class_exists('Approvals') && !Approvals::running()) {
            if (count(self::superadmins()) <= 1) return ['ok' => false, 'code' => 'last_superadmin', 'error' => 'This is the last Super Admin. Add another before removing this one.'];
            if (array_diff(self::superadmins(), [strtolower($actor), $email])) {
                return Approvals::hold('admin_remove', ['email' => $email], 'Remove Super Admin ' . $email . ' from the team', $actor, 'superadmin', 0, 'superadmin');
            }
        }
        return self::remove($email);
    }
}

/** Global helper used by require_admin() and the API. */
function av_admin_role(): string { return AdminRoles::effective(); }

/**
 * Who is acting, for provenance on records that outlive the session — "who set
 * this rule" is the first question anyone asks of a policy change.
 *
 * A bridged member-admin is identified by email. A break-glass token sign-in has
 * no identity beyond its role, so it reports that honestly rather than borrowing
 * a name it cannot prove.
 */
function av_admin_actor(): string
{
    try {
        if (class_exists('LmsAuth')) {
            $u = LmsAuth::user();
            if ($u && !empty($u['email'])) return (string) $u['email'];
        }
    } catch (Throwable $e) { /* fall through to the role */ }
    $role = av_admin_role();
    return $role !== '' ? $role . ' (token)' : 'admin';
}

/**
 * Money and member records are changed by a named person (Batch L1). The
 * ADMIN_TOKEN is a break-glass key: it signs in and manages the admin team,
 * but a write it makes would be "superadmin (token)" in every record — nobody.
 * Call on any staff write that is not admin management.
 */
function av_named_staff_required(): void
{
    $named = false;
    try { $named = class_exists('LmsAuth') && ($u = LmsAuth::user()) && !empty($u['id']); } catch (Throwable $e) { $named = false; }
    if ($named) return;
    if (function_exists('json_out')) json_out(['ok' => false, 'code' => 'named_person', 'error' => 'Sign in with your own account to do this. The admin token can manage the team, but money and member records need a named person.'], 403);
    http_response_code(403); exit;
}
