<?php
/**
 * lib/MemberRoster.php — the member desk: creating, managing and importing
 * Afrovanguard's members, the way NGG's Control Room does it.
 *
 * Members are lms_users. Until this, the Studio could make one from a name, an
 * email and an access level, and nothing else: no phone, centre or join date,
 * no validation beyond the email, no way in for a membership that already
 * lives in a spreadsheet, and no card the CACENTRE gate could read.
 *
 * Every write goes the same way, which is what makes it safe to hand to
 * somebody who is not a developer:
 *
 *   validate → dry run (what WOULD happen, and a digest naming it)
 *            → apply  (only the dry run that was read: the digest must match)
 *            → audit  (lms_audit, a line per member, and a run record)
 *
 * A single "add member" is the one-row case of the same thing: validated
 * first, refused in words, never half-written.
 *
 * ── WHAT IS DELIBERATELY NOT DONE ───────────────────────────────────────────
 *   · Two members with one email. Sign-in resolves an email to one account;
 *     a second would never be able to sign in. Refused, never merged.
 *   · Merging by name. "A. Bello" and "Ade Bello" may be one person or two;
 *     the duplicates list shows them, a person decides.
 *   · Changing a staff member's access from a spreadsheet. A coordinator or
 *     admin is not a row; their role, status, name and email stay as they are.
 *
 * ── ONE PERSON, ONE ACCOUNT, BY EMAIL ───────────────────────────────────────
 * Every member has an email: it is how they sign in, so an import row without
 * one is refused, not invented. An email that already has an account IS that
 * account — the row updates it and links it, never creates a second. Linking
 * also reaches the NGV side: an NGV application or enrolment held under the
 * same address is attached to the account (NgvMember::linkByEmail).
 *
 * NextGen Vanguards are members too, with the same @afrovanguard.org.ng
 * address as staff. They are told apart by their NGV record — enrolment or an
 * X-NGV-YY-NNNN card — never by the email (NgvMember::isVanguard).
 */
declare(strict_types=1);

final class MemberRoster
{
    public const MAX_ROWS = 2000;

    /* ── Who is an Afrovanguard member ───────────────────────────────────────
     * Not everybody with an account, and not everybody who pays dues. Three
     * populations share lms_users and must not be counted as one:
     *
     *   LEARNER       signed up to take a course in the Academy. Not a member,
     *                 no gate card, not on the member desk.
     *   DUES PAYER    holds a dues membership (lib/Membership.php) — which
     *                 opens paid courses. A learner can pay dues and is still
     *                 a learner; paying dues does not make anybody a member.
     *   MEMBER        an account at member level or above, or a NextGen
     *                 Vanguard. The member desk is these people.
     *
     * Over `lms_users u`; memberWhere() adds the vanguards. */
    public const MEMBER_SQL = "u.role <> 'learner'";

    /**
     * MEMBER_SQL, plus every NextGen Vanguard and everybody VERIFIED — and
     * minus anybody the office has considered and declined.
     *
     * A vanguard is a member whatever their account began as; the NGV record
     * lives in its own database, so its ids are inlined (integers only). A
     * verified learner is a member because somebody said so, which is the
     * whole point of lib/MemberVerification.php. Declined beats all three:
     * the office looked and said no, and an elevated role left over from an
     * old import must not quietly overrule that.
     */
    public static function memberWhere(): string
    {
        $ids = array_keys(self::vanguardIds());
        $or = [self::MEMBER_SQL];
        if ($ids) $or[] = 'u.id IN (' . implode(',', array_map('intval', $ids)) . ')';
        if (class_exists('MemberVerification')) $or[] = MemberVerification::countsSql();
        $w = count($or) > 1 ? '(' . implode(' OR ', $or) . ')' : self::MEMBER_SQL;
        if (class_exists('MemberVerification')) $w = '(' . $w . ' AND NOT ' . MemberVerification::declinedSql() . ')';
        return $w;
    }

    public static function isMember(int $id): bool
    {
        $st = Database::pdo()->prepare('SELECT 1 FROM lms_users u WHERE u.id = ? AND ' . self::memberWhere());
        $st->execute([$id]);
        return (bool) $st->fetchColumn();
    }
    private static bool $ready = false;

    /**
     * The date the member joined Afrovanguard, as staff recorded it ("Date joined" on
     * the member desk or the import), or '' when nobody has. This is the join date:
     * the account date only says when they first signed in to this site.
     */
    public static function joinedOn(int $uid): string
    {
        if ($uid <= 0) return '';
        self::ensure();
        try {
            $st = Database::pdo()->prepare('SELECT joined_on FROM member_profiles WHERE user_id = ?');
            $st->execute([$uid]);
            $j = trim((string) $st->fetchColumn());
        } catch (Throwable $e) { return ''; }
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $j) && checkdate((int) substr($j, 5, 2), (int) substr($j, 8, 2), (int) substr($j, 0, 4)) ? $j : '';
    }

    /**
     * When the member joined Afrovanguard, the one answer every screen and message uses
     * (dues excepted: Membership keeps its own anchor, because an earlier date there
     * would bill months nobody owes). In order of trust:
     *   1. the date staff recorded ("Date joined"): exact;
     *   2. the year in their printed ID ("E-AVM-17-0001" joined in 2017, as the ID card
     *      prints it): the year only, so the date is 1 January of it, unless the
     *      account was made that same year, when the account's date is the better guess;
     *   3. the day the account was made.
     * $row may carry joined_on and created_at already read, to save a query.
     * @return array{date:string, year:string, exact:bool, source:string}
     */
    public static function joined(int $uid, ?array $row = null): array
    {
        if ($uid <= 0) return self::joinedFrom('', '', '');
        if ($row === null) {
            self::ensure();
            try {
                $st = Database::pdo()->prepare('SELECT u.created_at, p.joined_on FROM lms_users u LEFT JOIN member_profiles p ON p.user_id = u.id WHERE u.id = ?');
                $st->execute([$uid]);
                $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            } catch (Throwable $e) { $row = []; }
        }
        /* Every ID they hold, not only the first: a gate card in another format came
           first and hid the printed member ID that carries the year (ADR 0103). */
        $ids = [];
        if (class_exists('IdCard')) { try { $ids[] = IdCard::printedId($uid); } catch (Throwable $e) {} }
        if (class_exists('MemberCards')) { try { foreach (MemberCards::of($uid) as $c) if (($c['kind'] ?? '') === 'printed' && ($c['status'] ?? '') === 'active') $ids[] = (string) $c['code']; } catch (Throwable $e) {} }
        $printed = '';
        foreach ($ids as $i) if (self::idYear($i) !== '') { $printed = $i; break; }
        return self::joinedFrom((string) ($row['joined_on'] ?? ''), $printed, (string) ($row['created_at'] ?? ''));
    }

    /** The year in a printed member ID ("E-AVM-17-0001" → "2017"), or '' when it has none or it is in the future. */
    public static function idYear(string $id): string
    {
        if (!preg_match('/^[A-Z]-[A-Z]+-(\d{2})-\d{3,}$/', strtoupper(trim($id)), $m)) return '';
        $y = '20' . $m[1];
        return $y <= gmdate('Y') ? $y : '';
    }

    /** The rule itself, from the three facts (see joined()). */
    public static function joinedFrom(string $recorded, string $printedId, string $createdAt): array
    {
        $recorded = trim($recorded);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $recorded) && checkdate((int) substr($recorded, 5, 2), (int) substr($recorded, 8, 2), (int) substr($recorded, 0, 4)))
            return ['date' => $recorded, 'year' => substr($recorded, 0, 4), 'exact' => true, 'source' => 'recorded'];
        $made = preg_match('/^\d{4}-\d{2}-\d{2}/', $createdAt) ? substr($createdAt, 0, 10) : '';
        if (($y = self::idYear($printedId)) !== '') {
            if ($made !== '' && substr($made, 0, 4) === $y) return ['date' => $made, 'year' => $y, 'exact' => true, 'source' => 'id'];
            return ['date' => $y . '-01-01', 'year' => $y, 'exact' => false, 'source' => 'id'];
        }
        if ($made !== '') return ['date' => $made, 'year' => substr($made, 0, 4), 'exact' => true, 'source' => 'account'];
        return ['date' => '', 'year' => '', 'exact' => false, 'source' => ''];
    }

    public static function ensure(): void
    {
        if (self::$ready) return; self::$ready = true;
        $pdo = Database::pdo();
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS member_profiles (
            user_id     INTEGER PRIMARY KEY,
            phone       VARCHAR(24) NOT NULL DEFAULT '',
            centre      VARCHAR(60) NOT NULL DEFAULT '',
            joined_on   VARCHAR(10) NOT NULL DEFAULT '',
            notes       TEXT,
            source      VARCHAR(16) NOT NULL DEFAULT '',
            updated_at  VARCHAR(32) NOT NULL DEFAULT ''
        )");
        /* What work a member does — several roles, and a line in their own words
           — so tasks go to the right person (lib/TaskMatch.php). */
        foreach (['work_roles' => "VARCHAR(300) NOT NULL DEFAULT ''", 'about' => "TEXT"] as $col => $decl) {
            try { if (!Database::columnExists('member_profiles', $col)) $pdo->exec("ALTER TABLE member_profiles ADD COLUMN $col $decl"); } catch (Throwable $e) {}
        }
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS member_import_runs (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            digest     VARCHAR(64) NOT NULL,
            source     VARCHAR(255) NOT NULL DEFAULT '',
            actor      VARCHAR(120) NOT NULL DEFAULT '',
            created    INTEGER NOT NULL DEFAULT 0,
            updated    INTEGER NOT NULL DEFAULT 0,
            unchanged  INTEGER NOT NULL DEFAULT 0,
            failed     INTEGER NOT NULL DEFAULT 0,
            cards      INTEGER NOT NULL DEFAULT 0,
            row_count  INTEGER NOT NULL DEFAULT 0,
            at         VARCHAR(32) NOT NULL DEFAULT ''
        )");
        foreach (['undone_at' => "VARCHAR(32) NOT NULL DEFAULT ''", 'undone_by' => "VARCHAR(120) NOT NULL DEFAULT ''", 'undo_reason' => "VARCHAR(300) NOT NULL DEFAULT ''"] as $col => $decl) {
            try { if (!Database::columnExists('member_import_runs', $col)) $pdo->exec("ALTER TABLE member_import_runs ADD COLUMN $col $decl"); } catch (Throwable $e) {}
        }
        /* What each applied import did to each member, so a run can be undone as a whole (undoImport). */
        Database::execSchema($pdo, "CREATE TABLE IF NOT EXISTS member_import_changes (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            run_id     INTEGER NOT NULL DEFAULT 0,
            member_id  INTEGER NOT NULL DEFAULT 0,
            action     VARCHAR(16) NOT NULL DEFAULT '',
            before_json TEXT,
            after_json TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_member_import_changes ON member_import_changes (run_id)");
        if (class_exists('Levels')) Levels::ensure();
        if (class_exists('Birthdays')) Birthdays::ensure();
        MemberCards::ensure();
    }

    private static function now(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
    private static function lms(): LmsRepository { return new LmsRepository(); }


    /** A Nigerian number that lost its leading zero to a spreadsheet's number column gets it back. */
    public static function cleanPhone(string $raw): string
    {
        $p = preg_replace('/[^\d+]/', '', trim($raw)) ?? '';
        if (preg_match('/^[789]\d{9}$/', $p)) $p = '0' . $p;
        return substr($p, 0, 24);
    }

    /* ══ Validation ═════════════════════════════════════════════════════════ */

    /**
     * One member's fields, checked. Returns the clean values and every problem
     * in words — not the first one, so a row is fixed in one pass.
     *
     * @return array{ok:bool, clean:array, errors:array<string,string>}
     */
    public static function validate(array $d, ?int $selfId = null): array
    {
        self::ensure();
        $e = []; $c = [];
        $c['name'] = trim(preg_replace('/\s+/', ' ', (string) ($d['name'] ?? '')) ?? '');
        if (mb_strlen($c['name']) < 2) $e['name'] = 'A member needs a name.';
        elseif (mb_strlen($c['name']) > 120) $e['name'] = 'That name is longer than 120 characters.';

        $email = strtolower(trim((string) ($d['email'] ?? '')));
        if ($email === '') {
            $e['email'] = 'An email is how a member signs in. Every member needs one.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $e['email'] = '“' . $email . '” is not an email address.';
        } else {
            $st = Database::pdo()->prepare('SELECT id, name FROM lms_users WHERE LOWER(email) = ?');
            $st->execute([$email]);
            $dup = $st->fetch(PDO::FETCH_ASSOC);
            if ($dup && (int) $dup['id'] !== (int) $selfId) $e['email'] = $email . ' already belongs to ' . ($dup['name'] ?: 'another member') . '. One email, one member.';
        }
        $c['email'] = $email;

        if (array_key_exists('role', $d) && (string) $d['role'] !== '') {
            $c['role'] = strtolower(trim((string) $d['role']));
            if (!isset(LmsAuth::ROLE_RANK[$c['role']])) $e['role'] = 'Access level is one of ' . implode(', ', array_keys(LmsAuth::ROLE_RANK)) . '.';
        }
        if (array_key_exists('status', $d) && (string) $d['status'] !== '') {
            $c['status'] = strtolower(trim((string) $d['status']));
            if (!in_array($c['status'], ['active', 'suspended'], true)) $e['status'] = 'Status is active or suspended.';
        }
        if (array_key_exists('level', $d) && (string) $d['level'] !== '') {
            $c['level'] = strtoupper(trim((string) $d['level']));
            $order = class_exists('Levels') ? Levels::order() : ['O', 'A', 'B', 'C'];
            if (!in_array($c['level'], $order, true)) $e['level'] = 'Level is one of ' . implode(', ', $order) . '.';
        }
        if (array_key_exists('birthday', $d) && trim((string) $d['birthday']) !== '') {
            $b = trim((string) $d['birthday']);
            if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $b, $m)) $b = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);   // a spreadsheet's 14/07/1998
            if (!preg_match('/^(\d{4}-)?\d{2}-\d{2}$/', $b)) $e['birthday'] = 'Give a birthday like 1998-07-14, or 07-14 without the year.';
            else {
                $md = substr($b, -5); [$mm, $dd] = array_map('intval', explode('-', $md));
                if (!checkdate($mm, $dd, 2024)) $e['birthday'] = 'That birthday is not a real date.';
            }
            $c['birthday'] = $b;
        }
        if (array_key_exists('phone', $d)) {
            $c['phone'] = self::cleanPhone((string) $d['phone']);
            if ($c['phone'] !== '' && strlen(preg_replace('/\D/', '', $c['phone'])) < 7) $e['phone'] = 'That phone number is too short.';
        }
        if (array_key_exists('centre', $d)) {
            /* One of the office's centres, in its spelling (lib/Centres.php) —
               or none. A retired centre stays on whoever already has it. */
            $cur = $selfId ? (string) (self::profile($selfId)['centre'] ?? '') : '';
            $raw = mb_substr(trim((string) $d['centre']), 0, 60);
            $at = class_exists('Centres') ? Centres::canonical($raw, $cur) : $raw;
            /* A retired centre is refused; one not on the list yet joins it
               when the record is written (writeProfile), in one spelling. */
            if ($at === null && Centres::isRetired($raw)) $e['centre'] = Centres::refusal($raw);
            $c['centre'] = $at ?? $raw;
        }
        if (array_key_exists('joined_on', $d) && trim((string) $d['joined_on']) !== '') {
            $j = trim((string) $d['joined_on']);
            if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $j, $m)) $j = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $j) || !checkdate((int) substr($j, 5, 2), (int) substr($j, 8, 2), (int) substr($j, 0, 4))) $e['joined_on'] = 'Joined is a date, like 2024-01-06.';
            elseif ($j > gmdate('Y-m-d')) $e['joined_on'] = 'Joined cannot be in the future.';
            $c['joined_on'] = $j;
        }
        if (array_key_exists('notes', $d)) $c['notes'] = mb_substr(trim((string) $d['notes']), 0, 4000);
        /* In the role list's spelling; a role it does not have yet joins it (lib/MemberRoles.php). */
        if (array_key_exists('work_roles', $d)) $c['work_roles'] = implode(', ', class_exists('MemberRoles') ? MemberRoles::adopt(self::workRoles($d['work_roles'])) : self::workRoles($d['work_roles']));
        if (array_key_exists('about', $d)) $c['about'] = mb_substr(Bio::tidy((string) $d['about']), 0, Bio::MAX);
        return ['ok' => !$e, 'clean' => $c, 'errors' => $e];
    }

    /**
     * A member's work roles: several, as a list or "Media, Events, Instructor".
     * Trimmed, at most eight, each under 40 characters, no repeats.
     */
    public static function workRoles(mixed $v): array
    {
        $parts = is_array($v) ? $v : preg_split('/[,;\n]+/u', (string) $v);
        $out = [];
        foreach ($parts ?: [] as $r) {
            $r = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $r) ?? ''), 0, 40);
            if ($r !== '' && !in_array(mb_strtolower($r), array_map('mb_strtolower', $out), true)) $out[] = $r;
            if (count($out) >= 8) break;
        }
        return $out;
    }

    /** A member describing their own work: their line, in their words. Roles are the office's to set. */
    public static function setAbout(int $uid, string $about): bool
    {
        self::ensure();
        if (!self::user($uid)) return false;
        $p = self::profile($uid);
        $p['about'] = mb_substr(Bio::tidy($about), 0, Bio::MAX);
        self::writeProfile($uid, $p, (string) ($p['source'] ?: 'self'));
        return true;
    }

    /* ══ Who may change what ════════════════════════════════════════════════
     *
     * $ctx describes the person acting: ['studio_role' => superadmin|admin|
     * editor, 'self_id' => their own lms_users id, or 0]. An empty $ctx is an
     * internal caller (the importer, NGV intake) and is not restricted here —
     * the importer has its own staff rule.
     *
     *   own_account    nobody changes their own access level, status or
     *                  sign-in email from the desk. An admin who suspends
     *                  themselves is locked out; one who promotes themselves
     *                  has granted themselves something.
     *   staff_account  a coordinator, admin or Studio admin is not a member
     *                  row: their access, status and email are a Super
     *                  Admin's to change.
     *   role_ceiling   below Super Admin, access is granted up to instructor.
     *                  Coordinator and admin are roles decisions.
     *   admin_email    an email on the Studio admin list is never given to
     *                  another account. Sign-in resolves an email to a Studio
     *                  role, so moving a known-password account onto a Super
     *                  Admin's address WAS a way to become one.
     */
    public const GUARDED = ['role', 'status', 'email'];

    public static function isStaff(array $u): bool
    {
        if (LmsAuth::rank((string) ($u['role'] ?? '')) > LmsAuth::ROLE_RANK['instructor']) return true;
        return class_exists('AdminRoles') && AdminRoles::roleForEmail((string) ($u['email'] ?? '')) !== '';
    }

    /** null if allowed, else ['ok'=>false, code, error]. $c is the clean patch, $u the current row (null when creating). */
    private static function guard(?array $u, array $c, array $ctx): ?array
    {
        /* Staff are organisation addresses — for every caller, the importer
           included. A coordinator or admin with a personal mailbox is an
           account the organisation cannot close. */
        $role = $c['role'] ?? ($u['role'] ?? 'member');
        $email = ($c['email'] ?? '') !== '' ? $c['email'] : strtolower((string) ($u['email'] ?? ''));
        $changing = !$u || (isset($c['role']) && $c['role'] !== (string) $u['role'])
                 || (($c['email'] ?? '') !== '' && $c['email'] !== strtolower((string) $u['email']));
        if ($changing && LmsAuth::rank((string) $role) > LmsAuth::ROLE_RANK['instructor'] && $email !== '' && !LmsAuth::isOrgEmail($email)) {
            $dom = class_exists('AdminRoles') ? AdminRoles::domain() : 'afrovanguard.org.ng';
            return ['ok' => false, 'code' => 'org_email', 'error' => 'Only @' . $dom . ' addresses can hold the ' . $role . ' access level.'];
        }
        if (!$ctx) return null;
        $super = ($ctx['studio_role'] ?? '') === 'superadmin';
        $no = static fn(string $code, string $msg) => ['ok' => false, 'code' => $code, 'error' => $msg];
        $touch = [];
        if ($u) {
            if (isset($c['role']) && $c['role'] !== (string) $u['role']) $touch[] = 'role';
            if (isset($c['status']) && $c['status'] !== (string) $u['status']) $touch[] = 'status';
            if (($c['email'] ?? '') !== '' && $c['email'] !== strtolower((string) $u['email'])) $touch[] = 'email';
        }
        /* Level is progression. Nobody promotes themselves — not one at a
           time, and not by being on the page they selected. */
        if ($u && (int) ($ctx['self_id'] ?? 0) === (int) $u['id'] && isset($c['level'])
            && (class_exists('Levels') ? Levels::of((int) $u['id']) : (string) ($u['level'] ?? 'O')) !== $c['level']) {
            $touch[] = 'level';
        }
        /* The record others keep about you is not yours to edit at the desk: the staff notes,
           the join date your tenure counts from, and the work roles you hold (audit, 2026-12-23).
           Name, phone, birthday and centre stay yours, as they are in the portal. */
        if ($u && (int) ($ctx['self_id'] ?? 0) === (int) $u['id']) {
            $mine = null;
            foreach (['notes' => 'notes', 'joined_on' => 'join date', 'work_roles' => 'work roles'] as $k => $label) {
                if (!array_key_exists($k, $c)) continue;
                $mine ??= self::profile((int) $u['id']);
                $now = $mine[$k] ?? ''; $to = $c[$k];
                if (is_array($now)) $now = implode(',', $now);
                if (is_array($to)) $to = implode(',', $to);
                if (trim((string) $to) !== trim((string) $now)) $touch[] = $label;
            }
        }
        /* The only Super Admin has nobody else to ask about their level, notes, join date or work roles, so
           those go ahead, recorded as alone (ADR 0153). Their own role, status and email never do here: a
           slip in any of them signs the only Super Admin out of the Studio, with nobody left to let them back in. */
        if ($u && $touch && (int) ($ctx['self_id'] ?? 0) === (int) $u['id']
            && (array_intersect($touch, ['role', 'status', 'email'])
                || !AdminRoles::alone((int) $u['id'], 'members', 'Changed their own ' . implode(', ', $touch), 'user:' . (int) $u['id']))) {
            return $no('own_account', 'You cannot change your own ' . implode(' or ', $touch) . ' here. Another admin can.');
        }
        if ($u && $touch && !$super && self::isStaff($u)) {
            return $no('staff_account', $u['name'] . ' is staff. Only a Super Admin changes a staff member’s ' . implode(', ', $touch) . '.');
        }
        $newRole = $c['role'] ?? null;
        if ($newRole !== null && (!$u || $newRole !== (string) $u['role']) && !$super && LmsAuth::rank($newRole) > LmsAuth::ROLE_RANK['instructor']) {
            return $no('role_ceiling', 'Giving somebody the ' . $newRole . ' access level is a Super Admin’s decision.');
        }
        $newEmail = $c['email'] ?? '';
        if ($newEmail !== '' && (!$u || $newEmail !== strtolower((string) $u['email']))
            && class_exists('AdminRoles') && AdminRoles::roleForEmail($newEmail) !== '' && !$super) {
            return $no('admin_email', $newEmail . ' is on the Studio admin list. It cannot be given to another account.');
        }
        return null;
    }

    /* ══ One member ═════════════════════════════════════════════════════════ */

    /**
     * Add a member. Validated first; a secure gate card issued at once, so a
     * member made here is printed with a card nobody can guess.
     */
    public static function create(array $d, string $actor, string $source = 'studio', array $ctx = []): array
    {
        /* An email that already has an account IS that account. Adding them
           again links to it: blanks are filled from what was typed, nothing
           already recorded is replaced, and nobody gets a second record. */
        $email = strtolower(trim((string) ($d['email'] ?? '')));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            self::ensure();
            $st = Database::pdo()->prepare('SELECT id FROM lms_users WHERE LOWER(email) = ?');
            $st->execute([$email]);
            if ($existing = (int) $st->fetchColumn()) {
                $have = self::get($existing);
                $fill = [];
                foreach (['phone', 'centre', 'level', 'birthday', 'joined_on', 'notes'] as $k) {
                    $given = trim((string) ($d[$k] ?? ''));
                    /* Level is never blank — everybody starts at the base — so
                       "unset" for it means still at the base level. */
                    $unset = $k === 'level' ? (string) ($have['level'] ?? '') === (class_exists('Levels') ? Levels::base() : 'O')
                                            : trim((string) ($have[$k] ?? '')) === '';
                    if ($given !== '' && $unset) $fill[$k] = $given;
                }
                $r = $fill ? self::update($existing, $fill, $actor, $ctx) : ['ok' => true, 'changed' => []];
                if (!$r['ok']) return $r;
                $card = MemberCards::ensureFor($existing, $actor, $source)['secure'];
                $linkedNgv = class_exists('NgvMember') ? NgvMember::linkByEmail($existing, $email) : 0;
                self::lms()->audit('member.link', $email, 'already a member — linked' . ($r['changed'] ? ', filled ' . implode(', ', $r['changed']) : ''), $actor);
                return ['ok' => true, 'id' => $existing, 'card' => $card, 'email' => $email, 'linked' => true,
                        'filled' => $r['changed'], 'ngv_linked' => $linkedNgv, 'name' => $have['name']];
            }
        }
        $v = self::validate($d, null);
        if (!$v['ok']) return ['ok' => false, 'error' => reset($v['errors']), 'errors' => $v['errors']];
        $c = $v['clean'];
        if (($c['role'] ?? 'member') === 'learner') return ['ok' => false, 'code' => 'learner', 'error' => 'Learners sign up through the Academy. The member desk adds members.', 'errors' => ['role' => 'Learners sign up through the Academy. The member desk adds members.']];
        if ($g = self::guard(null, $c, $ctx)) return $g;
        $email = $c['email'];
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO lms_users (name, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?)')
            ->execute([$c['name'], $email, password_hash(bin2hex(random_bytes(18)), PASSWORD_BCRYPT), $c['role'] ?? 'member', $c['status'] ?? 'active']);
        $id = (int) $pdo->lastInsertId();
        self::writeProfile($id, $c, $source);
        if (isset($c['level']) && class_exists('Levels')) Levels::set($id, $c['level'], $actor);
        if (isset($c['birthday']) && class_exists('Birthdays')) Birthdays::set($id, $c['birthday']);
        $card = MemberCards::issue($id, $actor, 'created');
        self::lms()->audit('member.create', $email, 'via ' . $source . ' · role ' . ($c['role'] ?? 'member'), $actor);
        if (class_exists('Events')) Events::emit('member.created', ['email' => $email, 'name' => $c['name'], 'role' => $c['role'] ?? 'member', 'via' => $source]);
        $linked = class_exists('NgvMember') ? NgvMember::linkByEmail($id, $email) : 0;
        return ['ok' => true, 'id' => $id, 'card' => $card, 'email' => $email, 'ngv_linked' => $linked];
    }

    /** Change a member. Only the fields given; each change audited by name, not value. */
    public static function update(int $id, array $d, string $actor, array $ctx = []): array
    {
        self::ensure();
        $notSanction = !empty($ctx['not_a_sanction']);
        unset($ctx['not_a_sanction']);
        $u = self::user($id);
        if (!$u) return ['ok' => false, 'error' => 'No such member.'];
        if (!array_key_exists('name', $d)) $d['name'] = $u['name'];
        $emailGiven = array_key_exists('email', $d);
        if (!$emailGiven) $d['email'] = $u['email'];
        $v = self::validate($d, $id);
        if (!$v['ok']) return ['ok' => false, 'error' => reset($v['errors']), 'errors' => $v['errors']];
        $c = $v['clean'];
        if ($g = self::guard($u, $c, $ctx)) return $g;
        $changed = [];
        $pdo = Database::pdo();
        if ($c['name'] !== (string) $u['name']) { $pdo->prepare('UPDATE lms_users SET name = ? WHERE id = ?')->execute([$c['name'], $id]); $changed[] = 'name'; }
        if ($emailGiven && $c['email'] !== '' && $c['email'] !== strtolower((string) $u['email'])) {
            /* The new address has to be proven before it counts: the account is
               unverified and signed out, so the next sign-in is a code sent to
               that address (which also drops any password set before it was
               proven, LmsAuth::claimUnverified). Kept verified and signed in, an
               account pointed at a staff mailbox became that person at once. */
            $pdo->prepare('UPDATE lms_users SET email = ?, email_verified = 0 WHERE id = ?')->execute([$c['email'], $id]);
            $pdo->prepare('DELETE FROM lms_sessions WHERE user_id = ?')->execute([$id]);
            $changed[] = 'email';
        }
        if (isset($c['role']) && $c['role'] !== (string) $u['role']) { $pdo->prepare('UPDATE lms_users SET role = ? WHERE id = ?')->execute([$c['role'], $id]); $changed[] = 'role'; }
        if (isset($c['status']) && $c['status'] !== (string) $u['status']) {
            $pdo->prepare('UPDATE lms_users SET status = ? WHERE id = ?')->execute([$c['status'], $id]);
            /* Suspending ends their sessions and withdraws the gate pass, as
               the old console did. The desk said "they are signed out" and left
               the sessions in place: unusable while suspended (a session is
               honoured only for an active account), but alive again the moment
               they were reactivated — on every device, including a lost one. */
            if ($c['status'] === 'suspended') {
                $pdo->prepare('DELETE FROM lms_sessions WHERE user_id = ?')->execute([$id]);
                if (class_exists('GatePass')) { try { GatePass::revoke($id); } catch (Throwable $e) { error_log('[gate] revoke on suspend #' . $id . ': ' . $e->getMessage()); } }
                /* A suspension is an interim measure (docs/enforcement.md, phase 2):
                   it bites now, for safety, and the member is told and can answer.
                   The committee confirms it or rejects it; a rejection reactivates
                   the account. A directory sync closing a departed account is not
                   a sanction and opens no case. */
                if (class_exists('Sanctions') && !$notSanction) {
                    $why = trim((string) ($d['reason'] ?? ''));
                    try {
                        Sanctions::interimSuspension($id, 'Account suspended at the member desk by ' . $actor . '. '
                            . ($why !== '' ? 'Reason given: ' . $why : 'No reason was given at the desk; the committee should ask for one.'), (int) ($ctx['self_id'] ?? 0));
                    } catch (Throwable $e) { error_log('[sanctions] interim suspension #' . $id . ': ' . $e->getMessage()); }
                }
            }
            /* The NGV programme clock: a suspended account is time off the
               programme, and its end moves out by it (NgvClock). Both ends go in
               the NGV status history; reactivation resumes whatever NGV status
               they had. */
            if (class_exists('NgvMember') && class_exists('NgvProgrammeFee')) {
                try {
                    $np = NgvMember::participant($id);
                    if ($np && in_array((string) $np['status'], ['active', 'paused'], true)) {
                        NgvProgrammeFee::logStatus($id, $c['status'] === 'suspended' ? 'suspended' : (string) $np['status']);
                    }
                } catch (Throwable $e) { error_log('[ngv] clock on suspend #' . $id . ': ' . $e->getMessage()); }
            }
            $changed[] = 'status';
        }
        if (isset($c['level']) && class_exists('Levels') && ($fromLevel = Levels::of($id)) !== $c['level']) {
            $toLevel = (string) $c['level'];
            $down = array_search($toLevel, Levels::ORDER, true) < array_search($fromLevel, Levels::ORDER, true);
            if ($down && class_exists('Sanctions') && !$notSanction) {
                /* A lower level is a demotion: a case with notice, an answer and a
                   decision by somebody else (docs/enforcement.md), not a field the
                   desk sets. The desk raises it; the level moves only if confirmed. */
                $why = trim((string) ($d['reason'] ?? ''));
                $case = Sanctions::propose('demotion', $id, 'A lower level (' . $fromLevel . ' to ' . $toLevel . ') was asked for at the member desk by ' . $actor . '. '
                    . ($why !== '' ? 'Reason given: ' . $why : 'No reason was given at the desk; the committee should ask for one.'),
                    (int) ($ctx['self_id'] ?? 0), ['payload' => ['from' => $fromLevel, 'to' => $toLevel]]);
                $changed[] = !empty($case['ok']) ? 'level_case' : 'level_refused';
            } else {
                Levels::set($id, $toLevel, $actor);
                $changed[] = 'level';
                /* The member is told their level moved, whoever moved it. */
                if (class_exists('Notifications')) {
                    try { Notifications::push($id, 'info', 'Your level is now ' . $toLevel, 'It was ' . $fromLevel . '. Changed at the member desk. If you think it is wrong, ask the office.', '/portal/', 'level:' . $id . ':' . $fromLevel . '>' . $toLevel); }
                    catch (Throwable $e) { /* best effort */ }
                }
            }
        }
        if (array_key_exists('birthday', $d) && class_exists('Birthdays')) {
            $was = Birthdays::of($id); Birthdays::set($id, (string) ($c['birthday'] ?? ''));
            if (Birthdays::of($id) !== $was) $changed[] = 'birthday';
        }
        $p = self::profile($id);
        $fields = ['phone', 'centre', 'joined_on', 'notes', 'work_roles', 'about'];
        foreach ($fields as $k) if (array_key_exists($k, $c) && (string) $c[$k] !== (string) ($p[$k] ?? '')) $changed[] = $k;
        if (array_intersect($changed, $fields)) self::writeProfile($id, $c + $p, (string) ($p['source'] ?? 'studio'));
        if ($changed) self::lms()->audit('member.update', (string) $u['email'], implode(', ', $changed), $actor);
        /* The audit is filed under an email, so a changed email kept the
           history under the old one, where the timeline never looked. The
           record keeps every address it has had (timeline()). */
        if (in_array('email', $changed, true)) {
            self::lms()->audit('member.email', 'member#' . $id, strtolower((string) $u['email']) . ' → ' . strtolower((string) $c['email']), $actor);
        }
        return ['ok' => true, 'changed' => $changed, 'member' => self::get($id)];
    }

    private static function writeProfile(int $id, array $c, string $source): void
    {
        $pdo = Database::pdo();
        if (($c['centre'] ?? '') !== '' && class_exists('Centres')) $c['centre'] = Centres::adopt((string) $c['centre']);
        $vals = [mb_substr((string) ($c['phone'] ?? ''), 0, 24), mb_substr((string) ($c['centre'] ?? ''), 0, 60), (string) ($c['joined_on'] ?? ''), (string) ($c['notes'] ?? ''),
                 mb_substr((string) ($c['work_roles'] ?? ''), 0, 300), mb_substr((string) ($c['about'] ?? ''), 0, Bio::MAX), $source, self::now()];
        $st = $pdo->prepare('UPDATE member_profiles SET phone = ?, centre = ?, joined_on = ?, notes = ?, work_roles = ?, about = ?, source = ?, updated_at = ? WHERE user_id = ?');
        $st->execute([...$vals, $id]);
        if ($st->rowCount() === 0) {
            $chk = $pdo->prepare('SELECT 1 FROM member_profiles WHERE user_id = ?'); $chk->execute([$id]);
            if (!$chk->fetchColumn()) $pdo->prepare('INSERT INTO member_profiles (phone, centre, joined_on, notes, work_roles, about, source, updated_at, user_id) VALUES (?,?,?,?,?,?,?,?,?)')->execute([...$vals, $id]);
        }
    }

    private static function user(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT id, name, email, role, status, created_at, last_login FROM lms_users WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** The member's own phone (member_profiles.phone), or ''. Private: staff screens only. */
    public static function phoneOf(int $id): string
    {
        self::ensure();
        return (string) (self::profile($id)['phone'] ?? '');
    }

    /**
     * Set only the member's phone, from a People profile linked to the account (ADR 0143).
     * The caller checks and audits; the number is cleaned here and never logged.
     */
    public static function setPhone(int $id, string $phone): void
    {
        self::ensure();
        $phone = mb_substr(self::cleanPhone($phone), 0, 24);
        $pdo = Database::pdo();
        $chk = $pdo->prepare('SELECT 1 FROM member_profiles WHERE user_id = ?'); $chk->execute([$id]);
        if ($chk->fetchColumn()) $pdo->prepare('UPDATE member_profiles SET phone = ?, updated_at = ? WHERE user_id = ?')->execute([$phone, gmdate('Y-m-d H:i:s'), $id]);
        else $pdo->prepare("INSERT INTO member_profiles (phone, source, updated_at, user_id) VALUES (?, 'people', ?, ?)")->execute([$phone, gmdate('Y-m-d H:i:s'), $id]);
    }

    private static function profile(int $id): array
    {
        /* profession and location: the member's own, from joining (lib/MemberSetup.php, ADR 0030); read here, written there. */
        $extra = Database::columnExists('member_profiles', 'profession') ? ', profession, location' : '';
        $st = Database::pdo()->prepare('SELECT phone, centre, joined_on, notes, work_roles, about, source' . $extra . ' FROM member_profiles WHERE user_id = ?');
        $st->execute([$id]);
        return ($st->fetch(PDO::FETCH_ASSOC) ?: ['phone' => '', 'centre' => '', 'joined_on' => '', 'notes' => '', 'work_roles' => '', 'about' => '', 'source' => '']) + ['profession' => '', 'location' => ''];
    }

    /** A member's whole record, for the drawer. */
    public static function get(int $id): ?array
    {
        self::ensure();
        $u = self::user($id);
        if (!$u) return null;
        $b = class_exists('Birthdays') ? Birthdays::of($id) : null;
        return $u + self::profile($id) + [
            'level' => class_exists('Levels') ? Levels::of($id) : 'O',
            'birthday' => $b ? (($b['year'] ?? 0) > 0 ? $b['year'] . '-' : '') . $b['birthday'] : '',
            'ngv' => class_exists('NgvMember') && NgvMember::isVanguard($id),
            'cards' => MemberCards::of($id),
            'staff' => self::isStaff($u),
            'learner' => !self::isMember($id),
            'membership' => Membership::summary($id),
            /* Volunteer is explicit (lib/Volunteers): why, if they are one. */
            'volunteer' => class_exists('Volunteers') ? Volunteers::why($u) : [],
            'volunteer_projects' => class_exists('VolunteerProjects') ? VolunteerProjects::forUser($u) : [],
        ];
    }

    /* ══ Dashboard segments ═════════════════════════════════════════════════
     *
     * Every tile on the member dashboard is one of these, and the roster
     * filters by the same SQL — so a tile's number is the length of the list it
     * opens, never a figure computed some other way. Over `lms_users u`, within
     * the members population (learners are counted on their own).
     *
     * Fines are the NGV ledger's (NgvFines::all reads each fine's standing the
     * way the ledger settles them); their member ids live in the NGV database,
     * so they are read once per request and inlined as integers.
     */
    public const SEGMENTS = [
        'active' => 'Active', 'suspended' => 'Suspended', 'joined30' => 'Joined in the last 30 days', 'joined365' => 'Joined in the last 12 months',
        'fined' => 'Have been fined', 'fines_owed' => 'Owe a fine', 'fines_cleared' => 'Fined, nothing owing',
        'level_raised' => 'Level raised in the last 12 months', 'review_open' => 'Promotion awaiting a decision',
        'dormant' => 'Active, not signed in for 60 days',
        /* Attendance at the CACENTRE gate (lib/GateAttendance.php), last 90 / 30
           days, judged only where there were at least ATT_MIN_DAYS counted days —
           two absences out of two is not a pattern. */
        'att_low' => 'Attendance under 70% (90 days)', 'often_late' => 'Late 3 or more times (30 days)',
        'att_strong' => 'Attendance 90%+ and on time (90 days)',
        'followup_due' => 'Follow-up due or late', 'followup_open' => 'Being followed up',
    ];
    public const ATT_MIN_DAYS = 5;
    /** The day a member joined, as SQL on `u`: their recorded join date, else the day the account was made (ADR 0099). */
    public const JOINED_SQL = "COALESCE((SELECT NULLIF(jp.joined_on, '') FROM member_profiles jp WHERE jp.user_id = u.id), SUBSTR(u.created_at, 1, 10))";
    private static ?array $fineCache = null;

    /** Per member: fines (not voided) and what is owing on them. */
    public static function fineStanding(): array
    {
        if (self::$fineCache !== null) return self::$fineCache;
        $out = [];
        try {
            foreach (NgvFines::all() as $f) {
                if ($f['status'] === 'voided') continue;
                $m = (int) $f['member_id'];
                $out[$m] = ['fines' => ($out[$m]['fines'] ?? 0) + 1, 'amount' => ($out[$m]['amount'] ?? 0) + (int) $f['amount'], 'owing' => ($out[$m]['owing'] ?? 0) + (int) $f['owing']];
            }
        } catch (Throwable $e) { error_log('[roster] fines: ' . $e->getMessage()); }
        return self::$fineCache = $out;
    }
    public static function forgetFines(): void { self::$fineCache = null; }

    private static function idIn(array $ids): string
    {
        return $ids ? 'u.id IN (' . implode(',', array_map('intval', $ids)) . ')' : '1 = 0';
    }

    /** @return array{0:string,1:array}|null */
    public static function segmentSql(string $seg): ?array
    {
        $fs = in_array($seg, ['fined', 'fines_owed', 'fines_cleared'], true) ? self::fineStanding() : [];
        switch ($seg) {
            case 'active':        return ["u.status = 'active'", []];
            case 'suspended':     return ["u.status = 'suspended'", []];
            /* Active on paper, absent in fact: the ones to call. */
            /* Not someone who joined last week and has not signed in yet: they have not had 60 days. */
            case 'dormant':       return ["u.status = 'active' AND (u.last_login IS NULL OR u.last_login = '' OR u.last_login < ?) AND u.created_at < ?", [gmdate('Y-m-d H:i:s', strtotime('-60 days')), gmdate('Y-m-d H:i:s', strtotime('-60 days'))]];
            /* By the day they JOINED (ADR 0099), not the day their account was made: an import of
               long-standing members is not a month of new joiners. */
            case 'joined30':      return [self::JOINED_SQL . ' >= ?', [gmdate('Y-m-d', strtotime('-30 days'))]];
            case 'joined365':     return [self::JOINED_SQL . ' >= ?', [gmdate('Y-m-d', strtotime('-365 days'))]];
            case 'fined':         return [self::idIn(array_keys($fs)), []];
            case 'fines_owed':    return [self::idIn(array_keys(array_filter($fs, static fn($x) => $x['owing'] > 0))), []];
            case 'fines_cleared': return [self::idIn(array_keys(array_filter($fs, static fn($x) => $x['owing'] === 0))), []];
            case 'level_raised':
                if (class_exists('Levels')) Levels::ensure();
                return ["u.level_at >= ? AND COALESCE(u.level, '') <> ?", [gmdate('c', strtotime('-365 days')), class_exists('Levels') ? Levels::base() : 'O']];
            case 'att_low':
            case 'att_strong':
            case 'often_late': {
                if (class_exists('GateAttendance')) GateAttendance::ensure();
                $since90 = gmdate('Y-m-d', strtotime('-90 days')); $since30 = gmdate('Y-m-d', strtotime('-30 days'));
                $counted = "SUM(CASE WHEN status IN ('present', 'late', 'absent') THEN 1 ELSE 0 END)";
                $came = "SUM(CASE WHEN status IN ('present', 'late') THEN 1 ELSE 0 END)";
                $onTime = "SUM(CASE WHEN status = 'present' THEN 1 ELSE 0 END)";
                /* Inlined, not bound: a bound value arrives as text, and SQLite
                   ranks every number below every text, so ">= '5'" is never true. */
                $min = (int) self::ATT_MIN_DAYS;
                /* The thresholds are the evaluation's (lib/MemberEvaluation.php), so a tile and the drawer agree. */
                $low = (int) MemberEvaluation::ATT_LOW; $hi = (int) MemberEvaluation::ATT_STRONG; $pu = (int) MemberEvaluation::PUNCT_STRONG; $lm = (int) MemberEvaluation::LATE_MANY;
                if ($seg === 'often_late') return ["u.id IN (SELECT member_id FROM gate_attendance WHERE day >= ? GROUP BY member_id HAVING SUM(CASE WHEN status = 'late' THEN 1 ELSE 0 END) >= $lm)", [$since30]];
                if ($seg === 'att_low') return ["u.id IN (SELECT member_id FROM gate_attendance WHERE day >= ? GROUP BY member_id HAVING $counted >= $min AND 100 * $came < $low * $counted)", [$since90]];
                return ["u.id IN (SELECT member_id FROM gate_attendance WHERE day >= ? GROUP BY member_id HAVING $counted >= $min AND 100 * $came >= $hi * $counted AND 100 * $onTime >= $pu * $counted)", [$since90]];
            }
            case 'followup_due':  return MemberFollowUps::segmentSql(true);
            case 'followup_open': return MemberFollowUps::segmentSql(false);
            case 'review_open':
                if (class_exists('Promotion')) Promotion::ensure();
                /* Open, and for a level not yet reached: a review for a level the
                   member has since passed is history (Promotion::queue's rule). */
                return ["EXISTS (SELECT 1 FROM av_promotion_reviews r WHERE r.user_id = u.id AND r.status = 'open' AND r.to_level <> COALESCE(u.level, ''))", []];
        }
        return null;
    }

    /** How many members are in a segment — the same SQL the roster filters with. */
    public static function segmentCount(string $seg): int
    {
        $q = self::segmentSql($seg);
        if (!$q) return 0;
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM lms_users u WHERE ' . self::memberWhere() . ' AND (' . $q[0] . ')');
        $st->execute($q[1]);
        return (int) $st->fetchColumn();
    }

    /* ══ The roster ═════════════════════════════════════════════════════════ */

    private const SORTS = ['name' => 'LOWER(u.name)', 'joined' => self::JOINED_SQL, 'role' => 'u.role', 'status' => 'u.status', 'centre' => 'p.centre'];

    /**
     * The roster's filter, once: the WHERE and its arguments every reader of
     * the roster shares — the page, the count, select-all-matching and the
     * export — so "all N matching" is always the N the list said.
     *
     * @return array{0:string,1:array,2:array} [FROM … WHERE, args, volunteer ids]
     */
    private static function filter(array $f): array
    {
        $w = []; $a = [];
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') { $like = '%' . str_replace(['%', '_', '\\'], '', mb_strtolower($q)) . '%'; $w[] = '(LOWER(u.name) LIKE ? OR LOWER(u.email) LIKE ? OR p.phone LIKE ?)'; array_push($a, $like, $like, $like); }
        foreach (['role' => 'u.role', 'status' => 'u.status', 'centre' => 'p.centre', 'level' => 'u.level'] as $k => $col) {
            if ((string) ($f[$k] ?? '') === '') continue;
            /* No stored level IS the base level — the dashboard counts it so,
               and a filter that disagreed lost those members from the list. */
            $base = class_exists('Levels') ? Levels::base() : 'O';
            if ($k === 'level' && strtoupper((string) $f[$k]) === $base) { $w[] = "(u.level = ? OR u.level IS NULL OR u.level = '')"; $a[] = $base; continue; }
            $w[] = "$col = ?"; $a[] = (string) $f[$k];
        }
        $missing = [
            'phone' => "COALESCE(p.phone, '') = ''",
            'birthday' => "COALESCE(u.birthday, '') = ''",
            'card' => "NOT EXISTS (SELECT 1 FROM av_member_cards c WHERE c.member_id = u.id AND c.kind = 'secure' AND c.status = 'active')",
        ];
        if (isset($missing[(string) ($f['missing'] ?? '')])) $w[] = $missing[(string) $f['missing']];
        /* Dues membership, by the same SQL the dashboard counts with. An
           unknown value falls back to everybody, so a stale link shows the
           roster rather than an error. */
        if (($ms = Membership::stateSql((string) ($f['membership'] ?? ''))) !== null) { $w[] = $ms[0]; array_push($a, ...$ms[1]); }
        if (($sg = self::segmentSql((string) ($f['segment'] ?? ''))) !== null) { $w[] = '(' . $sg[0] . ')'; array_push($a, ...$sg[1]); }
        /* NextGen Vanguards, or members who are not. The NGV record lives in its
           own database, so the ids are read there and filtered here. */
        $kind = (string) ($f['kind'] ?? '');
        /* Members by default. The Academy's learners when asked for, and
           everybody with an account for "all" — which is what a dues count is
           over, since a learner can pay dues without being a member. */
        if ($kind === 'learner') $w[] = 'NOT ' . self::memberWhere();
        elseif ($kind !== 'all') $w[] = self::memberWhere();
        if ($kind === 'ngv' || $kind === 'member') {
            $ids = array_keys(self::vanguardIds());
            if ($kind === 'ngv') $w[] = $ids ? 'u.id IN (' . implode(',', array_map('intval', $ids)) . ')' : '1 = 0';
            elseif ($ids) $w[] = 'u.id NOT IN (' . implode(',', array_map('intval', $ids)) . ')';
        }
        /* Holding a work role (lib/MemberRoles.php). */
        if (($wr = trim((string) ($f['work_role'] ?? ''))) !== '' && class_exists('MemberRoles')) {
            $hold = MemberRoles::holders($wr);
            $w[] = $hold ? 'u.id IN (' . implode(',', array_map('intval', $hold)) . ')' : '1 = 0';
        }
        /* Volunteers, or members who are not (lib/Volunteers decides). */
        $vol = (string) ($f['volunteer'] ?? '');
        $volIds = class_exists('Volunteers') ? Volunteers::volunteerIds() : [];
        if ($vol === 'yes') $w[] = $volIds ? 'u.id IN (' . implode(',', array_map('intval', array_keys($volIds))) . ')' : '1 = 0';
        elseif ($vol === 'no' && $volIds) $w[] = 'u.id NOT IN (' . implode(',', array_map('intval', array_keys($volIds))) . ')';
        $where = $w ? ' WHERE ' . implode(' AND ', $w) : '';
        return [' FROM lms_users u LEFT JOIN member_profiles p ON p.user_id = u.id' . $where, $a, $volIds];
    }

    /** Filtered, sorted and paged on the server — sorting a page in hand orders page three and calls it the roster. */
    public static function roster(array $f): array
    {
        self::ensure();
        [$from, $a, $volIds] = self::filter($f);
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT COUNT(*)' . $from); $st->execute($a);
        $total = (int) $st->fetchColumn();
        /* Allow-listed by name; anything else is the default, never an error. */
        $sortKey = isset(self::SORTS[(string) ($f['sort'] ?? '')]) ? (string) $f['sort'] : '';
        $sort = $sortKey !== '' ? self::SORTS[$sortKey] : 'u.id';
        $dir = strtolower((string) ($f['dir'] ?? '')) === 'asc' ? 'ASC' : 'DESC';
        $size = max(10, min(200, (int) ($f['page_size'] ?? 50)));
        $page = max(1, (int) ($f['page'] ?? 1));
        $st = $pdo->prepare('SELECT u.id, u.name, u.email, u.role, u.status, u.created_at, u.last_login, u.level, u.birthday, u.birth_year, p.phone, p.centre, p.joined_on, p.work_roles, p.about,
                (SELECT c.code FROM av_member_cards c WHERE c.member_id = u.id AND c.kind = \'secure\' AND c.status = \'active\' ORDER BY c.id DESC LIMIT 1) AS card,
                (SELECT MAX(CASE WHEN m.expires_at IS NULL THEN \'9999-12-31 00:00:00\' ELSE m.expires_at END) FROM memberships m WHERE m.user_id = u.id AND m.status = \'active\') AS paid_through'
            . $from . " ORDER BY $sort $dir, u.id DESC LIMIT $size OFFSET " . (($page - 1) * $size));
        $st->execute($a);
        $ngv = self::vanguardIds();
        $now = Membership::now(); $soon = gmdate('Y-m-d H:i:s', time() + Membership::DUE_SOON_DAYS * 86400);
        $page = $st->fetchAll(PDO::FETCH_ASSOC);
        /* What each member on the page is behind by: one query for the page. */
        $owed = Membership::arrearsFor(array_column($page, 'id'));
        $rows = array_map(static function ($r) use ($ngv, $now, $soon, $volIds, $owed) {
            $pt = (string) ($r['paid_through'] ?? '');
            $r['membership'] = $pt === '' || $pt <= $now ? 'none' : ($pt === '9999-12-31 00:00:00' ? 'lifetime' : ($pt <= $soon ? 'due_soon' : 'current'));
            if ($r['membership'] === 'lifetime') $r['paid_through'] = null;
            $o = $owed[(int) $r['id']] ?? null;
            return $r + ['ngv' => isset($ngv[(int) $r['id']]), 'volunteer' => isset($volIds[(int) $r['id']]),
                         'owes' => $o ? ['months' => $o['months'], 'amount_ngn' => $o['amount_ngn'], 'since' => $o['since'], 'next_due' => $o['next_due']] : null];
        }, $page);
        return ['members' => $rows, 'total' => $total, 'page' => $page, 'page_size' => $size, 'sort' => $sortKey, 'dir' => strtolower($dir)];
    }

    /** Every NextGen Vanguard's member id, as a set: enrolled, or holding an NGV card. */
    public static function vanguardIds(): array
    {
        $ids = [];
        /* The NGV record decides when there is one (NgvMember::MEMBER_STATUSES):
           a withdrawn vanguard or a mere applicant is not a member, whatever
           card they hold. A card counts only for somebody with no record. */
        $recorded = [];
        try {
            foreach (NgvDb::pdo()->query('SELECT member_id, status FROM ngv_participants WHERE member_id > 0')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $recorded[(int) $r['member_id']] = true;
                if (in_array((string) $r['status'], NgvMember::MEMBER_STATUSES, true)) $ids[(int) $r['member_id']] = true;
            }
        } catch (Throwable $e) {}
        try { GateAttendance::ensure(); foreach (Database::pdo()->query("SELECT member_id FROM gate_member_cards WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN) as $m) if (!isset($recorded[(int) $m])) $ids[(int) $m] = true; } catch (Throwable $e) {}
        return $ids;
    }

    /**
     * How many members there are, where, growing how fast — and what is wrong
     * with the records. Only problems that exist are listed: a panel of zeroes
     * trains people to skip it, including on the day it is not zero.
     */
    public static function overview(): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $col = static fn(string $sql) => $pdo->query($sql)->fetchAll(PDO::FETCH_KEY_PAIR);
        $one = static fn(string $sql) => (int) $pdo->query($sql)->fetchColumn();
        $M = self::memberWhere();
        $total = $one("SELECT COUNT(*) FROM lms_users u WHERE $M");
        $since = gmdate('Y-m-01', strtotime('-11 months'));
        $joined = [];
        foreach ($pdo->query("SELECT u.created_at FROM lms_users u WHERE $M AND u.created_at >= '$since'")->fetchAll(PDO::FETCH_COLUMN) as $at) {
            $m = substr((string) $at, 0, 7); $joined[$m] = ($joined[$m] ?? 0) + 1;
        }
        $months = [];
        for ($i = 11; $i >= 0; $i--) { $m = gmdate('Y-m', strtotime(gmdate('Y-m-01') . " -$i months")); $months[] = ['month' => $m, 'joined' => $joined[$m] ?? 0]; }
        $quality = array_filter([
            'phone' => ['n' => $one("SELECT COUNT(*) FROM lms_users u LEFT JOIN member_profiles p ON p.user_id = u.id WHERE $M AND COALESCE(p.phone, '') = ''"), 'label' => 'have no phone number'],
            'birthday' => ['n' => $one("SELECT COUNT(*) FROM lms_users u WHERE $M AND COALESCE(u.birthday, '') = ''"), 'label' => 'have no birthday recorded'],
            'card' => ['n' => $one("SELECT COUNT(*) FROM lms_users u WHERE $M AND u.status = 'active' AND NOT EXISTS (SELECT 1 FROM av_member_cards c WHERE c.member_id = u.id AND c.kind = 'secure' AND c.status = 'active')"), 'label' => 'have no card for the gate'],
            'duplicates' => ['n' => count(self::duplicates()), 'label' => 'names appear on more than one record'],
        ], static fn($x) => $x['n'] > 0);
        return [
            'total' => $total,
            'learners' => $one("SELECT COUNT(*) FROM lms_users u WHERE NOT $M"),   // Academy accounts, not members
            'vanguards' => count(array_intersect_key(self::vanguardIds(), array_flip(array_map('intval', $pdo->query("SELECT u.id FROM lms_users u WHERE $M")->fetchAll(PDO::FETCH_COLUMN))))),
            'by_status' => $col("SELECT u.status, COUNT(*) FROM lms_users u WHERE $M GROUP BY u.status"),
            'by_role' => $col("SELECT u.role, COUNT(*) FROM lms_users u WHERE $M GROUP BY u.role"),
            /* An empty level is the base level, as the roster filter counts it: one tile, not two (audit, 2026-12-23). */
            'by_level' => $col("SELECT COALESCE(NULLIF(u.level, ''), " . $pdo->quote(class_exists('Levels') ? Levels::base() : 'O') . "), COUNT(*) FROM lms_users u WHERE $M GROUP BY COALESCE(NULLIF(u.level, ''), " . $pdo->quote(class_exists('Levels') ? Levels::base() : 'O') . ")"),
            'by_centre' => $col("SELECT COALESCE(NULLIF(p.centre, ''), '(none)'), COUNT(*) FROM lms_users u LEFT JOIN member_profiles p ON p.user_id = u.id WHERE $M GROUP BY COALESCE(NULLIF(p.centre, ''), '(none)')"),
            'joined' => $months,
            'quality' => $quality,
            'membership' => Membership::counts(),
            'dashboard' => self::dashboard(),
        ];
    }

    /** The tiles: membership, fines, dues, progression. Each count is a segment or a dues state. */
    public static function dashboard(): array
    {
        $seg = [];
        foreach (array_keys(self::SEGMENTS) as $k) $seg[$k] = self::segmentCount($k);
        $mine = array_flip(array_map('intval', Database::pdo()->query('SELECT u.id FROM lms_users u WHERE ' . self::memberWhere())->fetchAll(PDO::FETCH_COLUMN)));
        $fs = array_intersect_key(self::fineStanding(), $mine);
        $st = Database::pdo()->prepare("SELECT COALESCE(SUM(amount_kobo), 0) FROM payments WHERE kind = 'membership' AND status = 'paid' AND paid_at >= ?");
        $st->execute([gmdate('Y-m-d H:i:s', strtotime('-365 days'))]);
        return [
            'segments' => $seg,
            'vanguards' => count(array_intersect_key(self::vanguardIds(), $mine)),
            'fines' => [
                'imposed_ngn' => array_sum(array_column($fs, 'amount')),
                'owing_ngn' => array_sum(array_column($fs, 'owing')),
                'count' => array_sum(array_column($fs, 'fines')),
            ],
            'dues' => Membership::counts() + ['received_12m_ngn' => (int) round(((int) $st->fetchColumn()) / 100)]
                + (static function (): array { $o = Membership::owingSummary(); return ['owing' => $o['members'], 'owing_ngn' => $o['amount_ngn'], 'owing_months' => $o['months']]; })()
                + ['obliged' => Membership::countWhere(Membership::obligedSql()), 'rules' => Membership::settings()],
            'offline' => class_exists('OfflinePayments') ? OfflinePayments::counts() : [],
        ];
    }

    /* ══ Many members at once ═══════════════════════════════════════════════
     *
     * One declaration per action, each delegating to the single-member write,
     * so a bulk change and a change made in the drawer cannot do different
     * things or be permitted differently. Validated before anything is
     * written; capped; every row gets its own verdict (applied, unchanged,
     * refused with a reason); one audit line for the run.
     */
    public const BULK_MAX = 500;
    public const BULK_ACTIONS = ['status', 'centre', 'level', 'membership_grant', 'membership_cancel', 'volunteer_add', 'volunteer_remove', 'work_role_add', 'work_role_remove'];

    public static function bulk(array $ids, string $action, array $value, string $actor, array $ctx = [], bool $dry = false): array
    {
        /* A dry run (audit 2026-12-05, finding 16): the same checks, row by row,
           and the same verdicts — "would apply", "unchanged", "refused" — with
           nothing written, nobody told and nothing audited. */
        self::ensure();
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn($i) => $i > 0)));
        if (!$ids) return ['ok' => false, 'error' => 'Choose at least one member.'];
        if (count($ids) > self::BULK_MAX) return ['ok' => false, 'code' => 'too_many', 'error' => 'At most ' . self::BULK_MAX . ' members at once — this is ' . count($ids) . '.'];
        if (!in_array($action, self::BULK_ACTIONS, true)) return ['ok' => false, 'error' => 'Unknown action.'];

        /* The whole payload is checked before any row is touched. */
        $patch = null;
        if ($action === 'status') {
            $to = (string) ($value['status'] ?? '');
            if (!in_array($to, ['active', 'suspended'], true)) return ['ok' => false, 'error' => 'Status is active or suspended.'];
            $patch = ['status' => $to];
        } elseif ($action === 'centre') {
            $raw = mb_substr(trim((string) ($value['centre'] ?? '')), 0, 60);
            $at = class_exists('Centres') ? Centres::canonical($raw) : $raw;
            if ($at === null) return ['ok' => false, 'code' => 'unknown_centre', 'error' => Centres::refusal($raw)];
            $patch = ['centre' => $at];
        } elseif ($action === 'level') {
            $lv = strtoupper(trim((string) ($value['level'] ?? '')));
            $order = class_exists('Levels') ? Levels::order() : ['O', 'A', 'B', 'C'];
            if (!in_array($lv, $order, true)) return ['ok' => false, 'error' => 'Level is one of ' . implode(', ', $order) . '.'];
            $patch = ['level' => $lv];
        } elseif ($action === 'membership_grant') {
            $months = (int) ($value['months'] ?? 0);
            if ($months < 1 || $months > Membership::MAX_MONTHS) return ['ok' => false, 'error' => 'Give between 1 and ' . Membership::MAX_MONTHS . ' months.'];
            /* Money is recorded one member at a time, against a receipt; a bulk
               grant is a waiver or carries a reason. */
            if ((string) ($value['method'] ?? '') !== 'waiver' && trim((string) ($value['note'] ?? '')) === '')
                return ['ok' => false, 'code' => 'reason_required', 'error' => 'Months with no payment need a reason — mark it a waiver, or say why.'];
        } elseif ($action === 'membership_cancel') {
            if (trim((string) ($value['note'] ?? '')) === '') return ['ok' => false, 'code' => 'reason_required', 'error' => 'Say why these memberships are ending.'];
        } elseif ($action === 'work_role_add' || $action === 'work_role_remove') {
            $role = mb_substr(trim((string) ($value['role'] ?? '')), 0, 40);
            if ($role === '' || preg_match('/[,;]/', $role)) return ['ok' => false, 'error' => 'Choose the work role.'];
        }

        $results = []; $applied = 0; $unchanged = 0; $refused = 0;
        $self = (int) ($ctx['self_id'] ?? 0);
        foreach ($ids as $id) {
            $u = self::user($id);
            if (!$u) { $results[] = ['id' => $id, 'outcome' => 'refused', 'code' => 'not_found', 'error' => 'No such member.']; $refused++; continue; }
            /* Your own record is never in a crowd: whatever the action, it is
               another admin's, one record at a time. */
            if ($ctx && $self === $id) { $results[] = ['id' => $id, 'name' => $u['name'], 'outcome' => 'refused', 'code' => 'own_account', 'error' => AdminRoles::solo($self) ? 'Change your own record on its own, in its drawer, not in a crowd.' : 'Your own record is changed by another admin.']; $refused++; continue; }
            /* A staff account's status is never changed in a crowd, Super Admin
               or not: suspending the coordinator because they were on the page
               you selected is not a decision anybody made. One at a time, in
               the drawer, where the guard and the person are both visible. */
            if ($action === 'status' && self::isStaff($u)) { $results[] = ['id' => $id, 'name' => $u['name'], 'outcome' => 'refused', 'code' => 'staff_account', 'error' => $u['name'] . ' is staff — change their status on their own record.']; $refused++; continue; }
            if (str_starts_with($action, 'volunteer_') && class_exists('Volunteers')) {
                $by = (int) ($ctx['self_id'] ?? 0);
                if ($dry) {
                    $why = Volunteers::why($u);
                    $on = (bool) array_intersect($why, ['roster', 'team']);
                    $still = array_values(array_diff($why, ['roster', 'team']));
                    $r = ['ok' => true];
                    if ($action === 'volunteer_add') $outcome = 'applied';
                    elseif (!$on) $outcome = 'unchanged';
                    elseif ($still) { $r = ['ok' => false, 'code' => 'still_volunteer', 'error' => $u['name'] . ' would still be a volunteer through ' . implode(' and ', $still) . '.']; $outcome = 'refused'; }
                    else $outcome = 'applied';
                } elseif ($action === 'volunteer_add') {
                    /* On a project, as a type (lib/VolunteerProjects); organisation-wide by default. */
                    $pj = (int) ($value['project_id'] ?? 0) ?: (int) ((VolunteerProjects::bySlug('afrovanguard') ?? [])['id'] ?? 0);
                    $r = VolunteerProjects::assign([$id], $pj, (string) ($value['type'] ?? 'general'), $by, (string) ($value['note'] ?? ''));
                    $outcome = !$r['ok'] ? 'refused' : (($r['placed'] || $r['updated'] || $r['new_volunteers']) ? 'applied' : 'unchanged');
                } else {
                    $why = Volunteers::why($u);
                    if (!array_intersect($why, ['roster', 'team'])) { $r = ['ok' => true]; $outcome = 'unchanged'; }
                    else { $r = Volunteers::unpromote($id, $by); $outcome = 'applied'; }
                    if ($r['ok'] && ($still = array_values(array_diff($why, ['roster', 'team'])))) {
                        $r = ['ok' => false, 'code' => 'still_volunteer', 'error' => $u['name'] . ' is still a volunteer through ' . implode(' and ', array_map(fn($w) => ['ngg' => 'NGG', 'people' => 'the People page'][$w] ?? $w, $still)) . '.'];
                        $outcome = 'refused';
                    }
                }
            } elseif (str_starts_with($action, 'work_role_')) {
                /* One role added to, or taken off, what each already holds. */
                $have = self::workRoles((string) (self::profile($id)['work_roles'] ?? ''));
                $next = $action === 'work_role_add'
                    ? array_merge($have, [$role])
                    : array_values(array_filter($have, static fn($x) => mb_strtolower($x) !== mb_strtolower($role)));
                if ($action === 'work_role_add' && count(self::workRoles($next)) === count($have) && in_array(mb_strtolower($role), array_map('mb_strtolower', $have), true)) { $r = ['ok' => true]; $outcome = 'unchanged'; }
                elseif ($action === 'work_role_add' && count($have) >= 8) { $r = ['ok' => false, 'code' => 'too_many_roles', 'error' => $u['name'] . ' already holds 8 roles, the most a member can.']; $outcome = 'refused'; }
                elseif ($dry) { $r = ['ok' => true]; $outcome = self::workRoles($next) === $have ? 'unchanged' : 'applied'; }
                else { $r = self::update($id, ['work_roles' => implode(', ', $next)], $actor, $ctx); $outcome = !$r['ok'] ? 'refused' : (empty($r['changed']) ? 'unchanged' : 'applied'); }
            } elseif (str_starts_with($action, 'membership_') && $dry) {
                $r = ['ok' => true];
                $outcome = $action === 'membership_grant' ? 'applied' : (Membership::live($id) ? 'applied' : 'unchanged');
            } elseif (str_starts_with($action, 'membership_')) {
                $r = $action === 'membership_grant'
                    ? Membership::grant($id, ['months' => (int) $value['months'], 'method' => (string) ($value['method'] ?? ''), 'note' => (string) ($value['note'] ?? ''), 'actor' => $actor])
                    : Membership::cancel($id, (string) $value['note'], $actor);
                $outcome = !$r['ok'] ? 'refused' : (!empty($r['unchanged']) ? 'unchanged' : 'applied');
            } elseif ($dry) {
                $cur = ['status' => (string) $u['status'], 'centre' => (string) (self::profile($id)['centre'] ?? ''), 'level' => class_exists('Levels') ? Levels::of($id) : ''];
                $moves = array_filter($patch, static fn($v, $k) => strcasecmp((string) ($cur[$k] ?? ''), (string) $v) !== 0, ARRAY_FILTER_USE_BOTH);
                $g = $moves ? self::guard($u, $moves, $ctx) : null;
                $r = $g ?? ['ok' => true];
                $outcome = $g ? 'refused' : ($moves ? 'applied' : 'unchanged');
            } else {
                $r = self::update($id, $patch, $actor, $ctx);
                $outcome = !$r['ok'] ? 'refused' : (empty($r['changed']) ? 'unchanged' : 'applied');
            }
            $results[] = ['id' => $id, 'name' => $u['name'], 'outcome' => $outcome] + ($r['ok'] ? [] : ['code' => $r['code'] ?? 'refused', 'error' => $r['error'] ?? 'Refused.']);
            if ($outcome === 'applied') $applied++; elseif ($outcome === 'unchanged') $unchanged++; else $refused++;
        }
        if ($dry) return ['ok' => true, 'dry_run' => true, 'partial' => $refused > 0, 'chosen' => count($ids), 'applied' => $applied, 'unchanged' => $unchanged, 'refused' => $refused, 'results' => $results];
        $what = $action . ($patch ? ' → ' . implode(', ', array_map('strval', $patch)) : (isset($value['months']) ? ' → ' . (int) $value['months'] . ' months' : (isset($role) ? ' → ' . $role : '')));
        self::lms()->audit('member.bulk', '', sprintf('%s · %d chosen · %d applied · %d unchanged · %d refused', $what, count($ids), $applied, $unchanged, $refused), $actor);
        return ['ok' => true, 'partial' => $refused > 0, 'chosen' => count($ids), 'applied' => $applied, 'unchanged' => $unchanged, 'refused' => $refused, 'results' => $results];
    }

    /** Every id matching a roster filter, so "select all N matching" is one request, capped like a run. */
    public static function ids(array $f): array
    {
        self::ensure();
        [$from, $a] = self::filter($f);
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT COUNT(*)' . $from); $st->execute($a);
        $total = (int) $st->fetchColumn();
        /* One query, the same WHERE as the list, capped like a run. */
        $st = $pdo->prepare('SELECT u.id' . $from . ' ORDER BY u.id DESC LIMIT ' . self::BULK_MAX);
        $st->execute($a);
        return ['ids' => array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), 'total' => $total, 'capped' => $total > self::BULK_MAX];
    }

    /* ══ What has happened to this member ═══════════════════════════════════ */

    private const EVENTS = [
        'member.create' => 'Added', 'member.link' => 'Linked to an existing account', 'member.update' => 'Changed',
        'member.import' => 'Imported', 'member.email' => 'Email changed', 'membership.grant' => 'Dues recorded', 'membership.lifetime' => 'Lifetime dues',
        'membership.cancel' => 'Dues ended', 'membership.reinstate' => 'Dues reinstated',
        'card.reissue' => 'New gate card', 'role_change' => 'Access level changed', 'suspend' => 'Suspended',
        'reactivate' => 'Reactivated', 'level_change' => 'Level changed', 'birthday' => 'Birthday', 'create_member' => 'Added',
    ];

    /** The audit trail for one member, as sentences: what, when, by whom. */
    public static function timeline(int $id): array
    {
        $u = self::user($id);
        if (!$u) return [];
        (new LmsRepository())->recentAudit(1);   // ensures the table
        $pdo = Database::pdo();
        $targets = [strtolower((string) $u['email']), 'member#' . $id];
        $was = $pdo->prepare("SELECT detail FROM lms_audit WHERE target = ? AND action = 'member.email'");
        $was->execute(['member#' . $id]);
        foreach ($was->fetchAll(PDO::FETCH_COLUMN) as $d) {
            foreach (explode(' → ', (string) $d) as $addr) if (($addr = strtolower(trim($addr))) !== '' && !in_array($addr, $targets, true)) $targets[] = $addr;
        }
        $st = $pdo->prepare('SELECT action, detail, actor, created_at FROM lms_audit WHERE LOWER(target) IN (' . implode(',', array_fill(0, count($targets), '?')) . ') ORDER BY id DESC LIMIT 100');
        $st->execute($targets);
        return array_map(static fn($r) => ['what' => self::EVENTS[$r['action']] ?? $r['action'], 'event' => $r['action'],
            'detail' => (string) $r['detail'], 'by' => (string) $r['actor'], 'at' => (string) $r['created_at']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Records that look like one person: the same name, or the same phone. Shown, never merged. */
    public static function duplicates(): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $groups = [];
        $rows = $pdo->query('SELECT u.id, u.name, u.email, p.phone FROM lms_users u LEFT JOIN member_profiles p ON p.user_id = u.id WHERE ' . self::memberWhere())->fetchAll(PDO::FETCH_ASSOC);
        $by = [];
        foreach ($rows as $r) {
            $n = preg_replace('/[^a-z]/', '', mb_strtolower((string) $r['name']));
            if ($n !== '' && strlen($n) >= 4) $by['name:' . $n][] = $r;
            $ph = preg_replace('/\D/', '', (string) ($r['phone'] ?? ''));
            if (strlen($ph) >= 7) $by['phone:' . substr($ph, -10)][] = $r;
        }
        foreach ($by as $k => $list) if (count($list) > 1) $groups[] = ['why' => str_starts_with($k, 'name:') ? 'same name' : 'same phone', 'members' => $list];
        return array_slice($groups, 0, 100);
    }

    /* ══ Import ═════════════════════════════════════════════════════════════ */

    /** Column names people actually use, to the field they mean. */
    private const HEADERS = [
        'name' => 'name', 'full name' => 'name', 'fullname' => 'name', 'member name' => 'name',
        'email' => 'email', 'email address' => 'email', 'e-mail' => 'email',
        'phone' => 'phone', 'phone number' => 'phone', 'mobile' => 'phone', 'mobile line' => 'phone', 'whatsapp' => 'phone',
        'centre' => 'centre', 'center' => 'centre', 'location' => 'centre',
        'role' => 'role', 'access level' => 'role', 'status' => 'status', 'level' => 'level',
        'birthday' => 'birthday', 'date of birth' => 'birthday', 'dob' => 'birthday',
        'joined' => 'joined_on', 'date joined' => 'joined_on', 'joined on' => 'joined_on',
        'ngv' => 'ngv', 'ngv number' => 'ngv', 'ngv id' => 'ngv', 'member id' => 'ngv', 'id number' => 'ngv',
        'id' => 'ngv', 'card id' => 'ngv', 'member number' => 'ngv', 'membership number' => 'ngv', 'av id' => 'ngv',
        'card' => 'card_code', 'card code' => 'card_code', 'card number' => 'card_code', 'old card' => 'card_code',
        'notes' => 'notes',
    ];

    /**
     * A spreadsheet saved as CSV, to rows. The file arrives as ONE value: a
     * host's firewall that counts the values in a request (NGG measured this
     * on cPanel: a few thousand values is a 406) passes a whole roster as one.
     */
    public static function parseCsv(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? $text;           // Excel's byte-order mark
        $lines = preg_split('/\r\n|\n|\r/', trim($text));
        if (!$lines || trim((string) $lines[0]) === '') return ['ok' => false, 'error' => 'The file is empty.'];
        $sep = substr_count($lines[0], ';') > substr_count($lines[0], ',') ? ';' : ',';
        $head = array_map(static fn($h) => strtolower(trim(preg_replace('/[_\s]+/', ' ', (string) $h) ?? '')), str_getcsv((string) array_shift($lines), $sep, '"', '\\'));
        $map = []; $unknown = [];
        foreach ($head as $i => $h) { if (isset(self::HEADERS[$h])) $map[$i] = self::HEADERS[$h]; elseif ($h !== '') $unknown[] = $h; }
        if (!in_array('name', $map, true)) return ['ok' => false, 'error' => 'There is no Name column. The first row must name the columns: Name, Email, Phone, Centre…'];
        $rows = [];
        foreach ($lines as $line) {
            if (trim($line) === '') continue;
            $cells = str_getcsv($line, $sep, '"', '\\');
            $r = [];
            foreach ($map as $i => $field) $r[$field] = trim((string) ($cells[$i] ?? ''));
            if (implode('', $r) !== '') $rows[] = $r;
            if (count($rows) > self::MAX_ROWS) return ['ok' => false, 'error' => 'More than ' . self::MAX_ROWS . ' rows — that is not this membership.'];
        }
        return ['ok' => true, 'rows' => $rows, 'columns' => array_values(array_unique($map)), 'unknown_columns' => $unknown];
    }

    /** What an import would DO, as a hash: row order, key order and blanks do not change it; the card format does. */
    public static function digest(array $rows, string $cardFormat, bool $overwrite, string $idFormat = ''): string
    {
        $norm = [];
        foreach ($rows as $r) {
            $r = array_filter(array_map(static fn($v) => trim((string) $v), (array) $r), static fn($v) => $v !== '');
            ksort($r); $norm[] = json_encode($r, JSON_UNESCAPED_UNICODE);
        }
        sort($norm);
        return hash('sha256', implode("\n", $norm) . "\n#" . $cardFormat . ($overwrite ? '#overwrite' : '') . ($idFormat !== '' ? '#id:' . $idFormat : ''));
    }

    private static function match(array $c, array $row, string $cardFormat, string $idFormat = ''): ?int
    {
        $pdo = Database::pdo();
        if (($c['email'] ?? '') !== '') {
            $st = $pdo->prepare('SELECT id FROM lms_users WHERE LOWER(email) = ?'); $st->execute([$c['email']]);
            if ($id = $st->fetchColumn()) return (int) $id;
        }
        if (($row['ngv'] ?? '') !== '') {
            GateAttendance::ensure();
            $st = $pdo->prepare('SELECT member_id FROM gate_member_cards WHERE code = ?'); $st->execute([strtoupper(trim((string) $row['ngv']))]);
            if ($id = $st->fetchColumn()) return (int) $id;
        }
        if (($row['card_code'] ?? '') !== '' && $cardFormat !== '') {
            $hit = MemberCards::lookup(null, $cardFormat, (string) $row['card_code']);
            if ($hit) return $hit['member_id'];
        }
        if (($row['id_code'] ?? '') !== '' && $idFormat !== '') {
            $hit = MemberCards::lookup(null, $idFormat, (string) $row['id_code']);
            if ($hit) return $hit['member_id'];
        }
        return null;
    }

    /**
     * Import members. A dry run unless `apply`; an apply must name the dry
     * run it is applying (`expect_digest`), or it is refused.
     *
     * opts: apply, expect_digest, overwrite (replace values a member already
     * has; default fills blanks only), card_format (the format the `card_code`
     * column is read by), source, actor.
     */
    public static function import(array $rows, array $opts = []): array
    {
        self::ensure();
        $apply = !empty($opts['apply']); $overwrite = !empty($opts['overwrite']);
        $actor = (string) ($opts['actor'] ?? 'studio');
        /* Who is importing, so the desk's guards apply row by row: the access
           ceiling, staff accounts, admin emails, their own record. Without it
           the import was a way round all of them. Changes a second person has
           to approve at the desk (a suspension, a new email) are not made here. */
        $ctx = (array) ($opts['ctx'] ?? []);
        $held = class_exists('Approvals') && Approvals::bound((string) ($ctx['studio_role'] ?? ''), $actor);
        $cardFormat = (string) ($opts['card_format'] ?? '');
        if ($cardFormat !== '' && !MemberCards::format($cardFormat)) return ['ok' => false, 'error' => 'No card format “' . $cardFormat . '”. Describe it first.'];
        /* The organisation's own member ID, when it is not an NGV number. Its
           cards' QR encodes the ID itself, so a format whose template is just
           the ID both validates the column and lets the gate read the card. */
        $idFormat = (string) ($opts['id_format'] ?? '');
        $idFmt = $idFormat !== '' ? MemberCards::format($idFormat) : null;
        if ($idFormat !== '' && !$idFmt) return ['ok' => false, 'error' => 'No ID format “' . $idFormat . '”. Define it from an example ID first.'];
        if (!$rows) return ['ok' => false, 'error' => 'There are no rows to import.'];
        if (count($rows) > self::MAX_ROWS) return ['ok' => false, 'error' => 'More than ' . self::MAX_ROWS . ' rows — that is not this membership.'];
        $digest = self::digest($rows, $cardFormat, $overwrite, $idFormat);
        if ($apply) {
            $expect = trim((string) ($opts['expect_digest'] ?? ''));
            if ($expect === '') return ['ok' => false, 'error' => 'Read the dry run first — an import has to name the dry run it is applying.', 'code' => 'preview_required'];
            if (!hash_equals($digest, $expect)) return ['ok' => false, 'error' => 'This is not the file you checked. Check it again before importing.', 'code' => 'roster_changed', 'digest' => $digest];
        }
        $pdo = Database::pdo();
        $prev = $pdo->prepare('SELECT at, actor, created, updated FROM member_import_runs WHERE digest = ? ORDER BY id DESC LIMIT 1');
        $prev->execute([$digest]);
        $report = ['ok' => true, 'applied' => $apply, 'digest' => $digest, 'previous' => $prev->fetch(PDO::FETCH_ASSOC) ?: null,
                   'created' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0, 'linked' => 0, 'rows' => [],
                   'cards' => ['issued' => 0, 'printed' => 0, 'ngv' => 0, 'ids' => 0, 'taken' => 0, 'would_issue' => 0, 'format' => $cardFormat, 'id_format' => $idFormat]];
        $seenEmail = [];
        /* An applied run is opened first, so every change it makes is kept against it. */
        $runId = 0;
        $keep = static function (int $memberId, string $what, array $before, array $after) use (&$runId, $pdo): void {
            $pdo->prepare('INSERT INTO member_import_changes (run_id, member_id, action, before_json, after_json) VALUES (?,?,?,?,?)')
                ->execute([$runId, $memberId, $what, (string) json_encode($before, JSON_UNESCAPED_UNICODE), (string) json_encode($after, JSON_UNESCAPED_UNICODE)]);
        };
        if ($apply) {
            $pdo->prepare('INSERT INTO member_import_runs (digest, source, actor, row_count, at) VALUES (?,?,?,?,?)')
                ->execute([$digest, mb_substr((string) ($opts['source'] ?? ''), 0, 255), mb_substr($actor, 0, 120), count($rows), self::now()]);
            $runId = (int) $pdo->lastInsertId();
            $report['run_id'] = $runId;
        }
        foreach ($rows as $i => $row) {
            $row = array_map(static fn($v) => trim((string) $v), (array) $row);
            $label = ($row['ngv'] ?? '') ?: ($row['email'] ?? '') ?: 'row ' . ($i + 2);
            /* An ID that is not an NGV number is the organisation's own, read by
               the ID format the importer named. Refused only when there is no
               format, or it does not fit — and the refusal says which. */
            $idError = '';
            if (($row['ngv'] ?? '') !== '' && !preg_match(GateAttendance::CARD_PATTERN, strtoupper($row['ngv']))) {
                if ($idFmt && MemberCards::decode($idFmt, $row['ngv']) !== null) { $row['id_code'] = strtoupper($row['ngv']); $row['ngv'] = ''; }
                elseif ($idFmt) $idError = '“' . $row['ngv'] . '” does not fit the ID format “' . ($idFmt['label'] ?? $idFormat) . '” (' . $idFmt['mask'] . ').';
                else $idError = '“' . $row['ngv'] . '” is not an NGV number (A-NGV-25-0001). If these are your own member IDs, define the ID format from one example and choose it.';
            }
            $id = null;
            $v0 = self::validate(['name' => $row['name'] ?? ''] + array_intersect_key($row, array_flip(['email', 'phone', 'centre', 'role', 'status', 'level', 'birthday', 'joined_on', 'notes'])), null);
            $c = $v0['clean'];
            $id = self::match($c, $row, $cardFormat, $idFormat);
            if ($id !== null) {
                /* The duplicate-email error is about another member; an existing
                   member matched on their own email is not a duplicate of themselves. */
                $v0 = self::validate(['name' => $row['name'] ?? ''] + array_intersect_key($row, array_flip(['email', 'phone', 'centre', 'role', 'status', 'level', 'birthday', 'joined_on', 'notes'])), $id);
                $c = $v0['clean'];
            }
            $errors = $v0['errors'];
            if ($c['email'] !== '' && isset($seenEmail[$c['email']])) $errors['email'] = $c['email'] . ' is also on row ' . $seenEmail[$c['email']] . '. One email, one member.';
            if ($c['email'] !== '') $seenEmail[$c['email']] = $i + 2;
            if ($idError !== '') $errors['ngv'] = $idError;
            /* One printed ID, one person: an ID already recorded for somebody else is refused before it is written. */
            /* $card, not $held: reusing $held here cleared the two-person flag for every later row (audit, 2026-12-23). */
            if (($row['id_code'] ?? '') !== '' && ($card = MemberCards::lookup(null, $idFormat, $row['id_code']))) {
                $owner = self::user($card['member_id']);
                /* Matched by the ID, but the row names a different email: that is
                   two people claiming one card, not one person to update. */
                if ($card['member_id'] !== $id || ($owner && $c['email'] !== '' && strtolower((string) $owner['email']) !== $c['email']))
                    $errors['ngv'] = 'ID ' . $row['id_code'] . ' is already ' . ($owner ? $owner['name'] . '’s (' . $owner['email'] . ')' : 'another member’s') . '. One ID, one person.';
            }
            if ($errors) {
                $report['failed']++;
                $report['rows'][] = ['ref' => $label, 'action' => 'failed', 'name' => $row['name'] ?? '', 'detail' => implode(' ', $errors)];
                continue;
            }
            $warn = [];
            if ($id === null) {
                /* The desk's refusals, in the dry run as well as the apply, so the
                   page shows them before anybody presses Apply. */
                if ($ctx && ($g = self::guard(null, $c, $ctx))) { $report['failed']++; $report['rows'][] = ['ref' => $label, 'action' => 'failed', 'name' => $c['name'], 'detail' => $g['error']]; continue; }
                $report['created']++;
                if (!$apply) $report['cards']['would_issue']++;
                $made = null;
                if ($apply) {
                    $made = self::create($c, $actor, 'import', $ctx);
                    if (!$made['ok']) { $report['created']--; $report['failed']++; $report['rows'][] = ['ref' => $label, 'action' => 'failed', 'name' => $c['name'], 'detail' => $made['error']]; continue; }
                    $id = (int) $made['id']; $report['cards']['issued']++;
                    $keep($id, 'create', [], ['name' => $c['name'], 'email' => $c['email'] ?? '']);
                }
                $report['rows'][] = ['ref' => $label, 'action' => 'create', 'name' => $c['name'], 'detail' => trim(($c['centre'] ?? '') . ' · ' . ($c['role'] ?? 'member'), ' ·'), 'warnings' => $warn];
            } else {
                $have = self::get($id);
                $isStaff = LmsAuth::rank((string) $have['role']) > LmsAuth::ROLE_RANK['member'];
                /* An email already on an account is that account: say so, so the
                   person reading the dry run sees the link before it is made. */
                $warn[] = 'linked to the existing account ' . $have['email'] . (!empty($have['ngv']) ? ' (NextGen Vanguard)' : '');
                if ($isStaff) $warn[] = 'holds the ' . $have['role'] . ' access level — name, email, access and status left as they are';
                $patch = [];
                foreach (['name', 'email', 'phone', 'centre', 'role', 'status', 'level', 'birthday', 'joined_on', 'notes'] as $k) {
                    if (!array_key_exists($k, $c) || (string) $c[$k] === '') continue;
                    if ($isStaff && in_array($k, ['name', 'email', 'role', 'status'], true)) continue;
                    $cur = (string) ($have[$k] ?? '');
                    if ($cur !== '' && !$overwrite) continue;
                    if (strcasecmp($cur, (string) $c[$k]) === 0) continue;
                    /* A level is progression: it waits for a second person whoever asks (Approvals::intercept), so an
                       import never moves one, while there is another admin to ask. */
                    $levelHeld = $k === 'level' && class_exists('AdminRoles') && AdminRoles::otherApprovers($actor, '');
                    if ($levelHeld || ($held && ($k === 'email' || ($k === 'status' && (string) $c[$k] === 'suspended')))) {
                        $warn[] = ($k === 'email' ? 'new email' : ($k === 'level' ? 'level change' : 'suspension')) . ' not made by the import: make it at the member desk, where a second admin approves it';
                        continue;
                    }
                    $patch[$k] = $c[$k];
                }
                if ($patch && $ctx && ($g = self::guard($have, $patch, $ctx))) { $report['failed']++; $report['rows'][] = ['ref' => $label, 'action' => 'failed', 'name' => $have['name'], 'detail' => $g['error']]; continue; }
                if (!$apply && MemberCards::secure($id) === null) $report['cards']['would_issue']++;
                if ($patch) {
                    if ($apply) {
                        $r = self::update($id, $patch, $actor, $ctx);
                        if (!$r['ok']) { $report['failed']++; $report['rows'][] = ['ref' => $label, 'action' => 'failed', 'name' => $c['name'], 'detail' => $r['error']]; continue; }
                        $keep($id, 'update', array_map(static fn($k) => (string) ($have[$k] ?? ''), array_combine(array_keys($patch), array_keys($patch))), array_map('strval', $patch));
                    }
                    $report['updated']++;
                    $report['rows'][] = ['ref' => $label, 'action' => 'update', 'name' => $have['name'], 'detail' => implode(', ', array_keys($patch)), 'warnings' => $warn];
                } else {
                    $report['unchanged']++;
                    if ($warn) $report['rows'][] = ['ref' => $label, 'action' => 'unchanged', 'name' => $have['name'], 'detail' => '', 'warnings' => $warn];
                }
            }
            /* Cards: a secure one for everybody the import touches, and the card
               they already hold kept working — their NGV number, or an old card
               read by the format the importer named. */
            if ($apply && $id !== null) {
                /* The NGV side of the same person, by the same email. */
                if (($c['email'] ?? '') !== '' && class_exists('NgvMember')) $report['linked'] += NgvMember::linkByEmail($id, $c['email']);
                $r = MemberCards::ensureFor($id, $actor, 'import', $cardFormat !== '' ? $cardFormat : null, (string) ($row['card_code'] ?? ''));
                if ($r['issued']) $report['cards']['issued']++;
                if ($r['printed'] === 'recorded') $report['cards']['printed']++;
                if ($r['printed'] === 'taken') $report['cards']['taken']++;
                if (($row['id_code'] ?? '') !== '') {
                    $p = MemberCards::recordPrinted($id, $idFormat, $row['id_code'], $actor, 'import');
                    if ($p === 'recorded') $report['cards']['ids']++; elseif ($p === 'taken') $report['cards']['taken']++;
                }
                if (($row['ngv'] ?? '') !== '' && GateAttendance::cardFor($id) !== strtoupper($row['ngv'])) {
                    $g = GateAttendance::assignCard($id, $row['ngv'], 0);
                    if (!empty($g['ok'])) $report['cards']['ngv']++; else $report['cards']['taken']++;
                }
            }
        }
        if ($apply) {
            $pdo->prepare('UPDATE member_import_runs SET created = ?, updated = ?, unchanged = ?, failed = ?, cards = ? WHERE id = ?')
                ->execute([$report['created'], $report['updated'], $report['unchanged'], $report['failed'], $report['cards']['issued'], $runId]);
            self::lms()->audit('member.import', (string) ($opts['source'] ?? ''), sprintf('%d new · %d updated · %d unchanged · %d unusable · %d cards', $report['created'], $report['updated'], $report['unchanged'], $report['failed'], $report['cards']['issued']), $actor);
        }
        return $report;
    }

    /* ══ Undoing an import run as a whole (audit 2026-12-05, finding 16) ════ */

    /** Recent applied imports, newest first, with what each did and whether it was undone. */
    public static function importRuns(int $limit = 20): array
    {
        self::ensure();
        $pdo = Database::pdo();
        $rows = $pdo->query('SELECT * FROM member_import_runs ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)))->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $n = $pdo->prepare('SELECT COUNT(*) FROM member_import_changes WHERE run_id = ?');
        return array_map(static function ($r) use ($n) {
            $n->execute([(int) $r['id']]);
            return ['id' => (int) $r['id'], 'source' => (string) $r['source'], 'actor' => (string) $r['actor'], 'at' => (string) $r['at'],
                    'created' => (int) $r['created'], 'updated' => (int) $r['updated'], 'unchanged' => (int) $r['unchanged'], 'failed' => (int) $r['failed'],
                    'undoable' => (int) $n->fetchColumn(), 'undone_at' => (string) ($r['undone_at'] ?? ''), 'undone_by' => (string) ($r['undone_by'] ?? ''), 'undo_reason' => (string) ($r['undo_reason'] ?? '')];
        }, $rows);
    }

    /**
     * Undo run N with one reason. Members it added are suspended (never
     * deleted: an account somebody has signed in to since is left for a person
     * to decide). Fields it changed go back to what they were, unless somebody
     * has changed them again since — that later change is kept and named.
     * Each member goes through update(), so the desk's guards still apply;
     * reverting is not a sanction, so it opens no case. Where a second person
     * must approve this admin's member changes, the whole undo waits for them.
     */
    public static function undoImport(int $runId, string $reason, string $actor, array $ctx = [], bool $approved = false): array
    {
        self::ensure();
        $reason = trim($reason);
        if (mb_strlen($reason) < 10) return ['ok' => false, 'code' => 'reason_required', 'error' => 'Say why the whole import is being undone (at least 10 characters).'];
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM member_import_runs WHERE id = ?');
        $st->execute([$runId]);
        $run = $st->fetch(PDO::FETCH_ASSOC);
        if (!$run) return ['ok' => false, 'error' => 'No such import.'];
        if ((string) ($run['undone_at'] ?? '') !== '') return ['ok' => false, 'code' => 'already_undone', 'error' => 'This import was undone on ' . substr((string) $run['undone_at'], 0, 10) . ' by ' . $run['undone_by'] . '.'];
        $st = $pdo->prepare('SELECT * FROM member_import_changes WHERE run_id = ? ORDER BY id DESC');
        $st->execute([$runId]);
        $changes = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if (!$changes) return ['ok' => false, 'code' => 'nothing_recorded', 'error' => 'This import changed nobody, or ran before changes were kept per import.'];
        if (!$approved && class_exists('Approvals') && !Approvals::running() && ($needs = Approvals::needsFor((string) ($ctx['studio_role'] ?? ''), $actor)) !== null) {
            return Approvals::hold('roster_import_undo', ['run_id' => $runId, 'reason' => $reason],
                'Undo member import #' . $runId . ' (' . ((string) $run['source'] ?: 'no file name') . ', ' . count($changes) . ' members) — “' . mb_substr($reason, 0, 120) . '”',
                $actor, (string) ($ctx['studio_role'] ?? ''), (int) ($ctx['self_id'] ?? 0), $needs);
        }
        $ctx['not_a_sanction'] = true;
        $out = ['suspended' => 0, 'restored' => 0, 'kept' => 0, 'refused' => 0, 'rows' => []];
        foreach ($changes as $ch) {
            $mid = (int) $ch['member_id'];
            $u = self::user($mid);
            if (!$u) { $out['kept']++; $out['rows'][] = ['id' => $mid, 'outcome' => 'kept', 'detail' => 'no longer on the roster']; continue; }
            if ($ch['action'] === 'create') {
                if ((string) $u['status'] === 'suspended') { $out['kept']++; $out['rows'][] = ['id' => $mid, 'name' => $u['name'], 'outcome' => 'kept', 'detail' => 'already suspended']; continue; }
                if (trim((string) ($u['last_login'] ?? '')) !== '') { $out['kept']++; $out['rows'][] = ['id' => $mid, 'name' => $u['name'], 'outcome' => 'kept', 'detail' => 'has signed in since — decide at the desk']; continue; }
                $r = self::update($mid, ['status' => 'suspended', 'reason' => 'Import #' . $runId . ' undone: ' . $reason], $actor, $ctx);
                $k = !$r['ok'] ? 'refused' : 'suspended';
                $out[$k]++;
                $out['rows'][] = ['id' => $mid, 'name' => $u['name'], 'outcome' => $k, 'detail' => $r['ok'] ? 'added by the import' : (string) ($r['error'] ?? '')];
                continue;
            }
            $before = json_decode((string) $ch['before_json'], true) ?: [];
            $after = json_decode((string) $ch['after_json'], true) ?: [];
            $cur = self::get($mid) ?: [];
            $back = []; $since = [];
            foreach ($after as $k => $v) {
                if (strcasecmp((string) ($cur[$k] ?? ''), (string) $v) === 0) $back[$k] = (string) ($before[$k] ?? '');
                else $since[] = $k;
            }
            if (!$back) { $out['kept']++; $out['rows'][] = ['id' => $mid, 'name' => $u['name'], 'outcome' => 'kept', 'detail' => 'changed again since: ' . implode(', ', $since)]; continue; }
            $r = self::update($mid, $back, $actor, $ctx);
            $k = !$r['ok'] ? 'refused' : 'restored';
            $out[$k]++;
            $out['rows'][] = ['id' => $mid, 'name' => $u['name'], 'outcome' => $k,
                              'detail' => $r['ok'] ? implode(', ', array_keys($back)) . ($since ? ' (kept, changed since: ' . implode(', ', $since) . ')' : '') : (string) ($r['error'] ?? '')];
        }
        $pdo->prepare('UPDATE member_import_runs SET undone_at = ?, undone_by = ?, undo_reason = ? WHERE id = ?')->execute([self::now(), mb_substr($actor, 0, 120), mb_substr($reason, 0, 300), $runId]);
        $line = sprintf('import #%d undone · %d suspended · %d restored · %d kept · %d refused — %s', $runId, $out['suspended'], $out['restored'], $out['kept'], $out['refused'], mb_substr($reason, 0, 200));
        self::lms()->audit('member.import_undo', (string) $run['source'], $line, $actor);
        if (class_exists('AdminAudit')) { try { AdminAudit::log('members', 'member_import_undo', 'import#' . $runId, $line, null, $actor); } catch (Throwable $e) {} }
        return ['ok' => true, 'run_id' => $runId] + $out;
    }
}
