<?php
/**
 * lib/Approvals.php — an admin's sensitive member actions wait for a second person.
 *
 * NGG queues a club admin's acts that take somebody's access away
 * (api/_lib/domain/approvals.php); this is the same rule for the Studio. An
 * admin who suspends members, or ends their dues in a crowd, is not refused —
 * the request is KEPT, exactly as it was made and by whom, and runs only when
 * somebody else approves it. A Super Admin's acts run at once, as NGG's full
 * admins' do.
 *
 *   · One seam: admin/api.php asks intercept() before the member desk's write
 *     actions, so a sensitive act cannot reach around the queue by another
 *     screen.
 *   · Two people, always. The approver is a Super Admin or another admin; the
 *     requester never approves their own.
 *   · On approval the act runs AS THE REQUESTER: the desk's own checks (your
 *     own record, staff accounts, the role ceiling) still apply to the person
 *     who asked, and the approver is named in the audit.
 *   · Claimed before it runs, so two approvers pressing at once run it once.
 *   · A request nobody decided in EXPIRE_DAYS expires rather than waiting to
 *     surprise somebody months later.
 */
declare(strict_types=1);

final class Approvals
{
    public const EXPIRE_DAYS = 14;
    public const STATUSES = ['pending', 'running', 'approved', 'rejected', 'failed', 'withdrawn', 'expired'];

    /** Whose acts wait: the Studio roles that are not trusted to act alone.
     *  A Super Admin is bound too (Batch L2), but only while another Super
     *  Admin exists to decide: one Super Admin alone acts alone, or a new
     *  install could never change anything. A Super Admin's request waits
     *  for another Super Admin, never for an admin. */
    public const BOUND_ROLES = ['admin', 'superadmin'];

    private static bool $running = false;

    public static function ensure(): void
    {
        static $done = false; if ($done) return; $done = true;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS av_approvals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            op VARCHAR(40) NOT NULL DEFAULT '',
            args TEXT NOT NULL,
            summary VARCHAR(480) NOT NULL DEFAULT '',
            requester VARCHAR(191) NOT NULL DEFAULT '',
            requester_role VARCHAR(20) NOT NULL DEFAULT '',
            requester_id INTEGER NOT NULL DEFAULT 0,
            status VARCHAR(12) NOT NULL DEFAULT 'pending',
            decided_by VARCHAR(191) NOT NULL DEFAULT '',
            decided_at VARCHAR(32) NOT NULL DEFAULT '',
            reason VARCHAR(480) NOT NULL DEFAULT '',
            result TEXT,
            created_at VARCHAR(32) NOT NULL DEFAULT ''
        )");
        /* Who may approve: '' any admin, 'superadmin' a Super Admin only (Batch L1). */
        try { if (!Database::columnExists('av_approvals', 'needs_role')) Database::pdo()->exec("ALTER TABLE av_approvals ADD COLUMN needs_role VARCHAR(20) NOT NULL DEFAULT ''"); }
        catch (Throwable $e) { /* raced */ }
    }

    public static function running(): bool { return self::$running; }

    /**
     * Keep any action for a second person (Batch L1): admin grants, the NGV
     * fine catalogue, large dues grants. The op is run by runHeld() when
     * approved, as the requester. $needsRole 'superadmin' means only a Super
     * Admin (other than the requester) may approve.
     */
    public static function hold(string $op, array $args, string $summary, string $actor, string $role, int $selfId = 0, string $needsRole = ''): array
    {
        self::ensure();
        self::expire();
        $pdo = Database::pdo();
        $json = (string) json_encode($args, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        /* Who can say yes, by name, and where: "a second admin" left people pressing Delete again. */
        $who = class_exists('AdminRoles') ? AdminRoles::otherApprovers($actor, $needsRole) : [];
        $whoText = ($needsRole === 'superadmin' ? 'another Super Admin' : 'a second admin')
            . ($who ? ' (' . implode(', ', array_slice($who, 0, 4)) . (count($who) > 4 ? ' and ' . (count($who) - 4) . ' more' : '') . ')' : '');
        $where = ' They approve it in Members → Approvals.';
        /* Asked again while the first request still waits: the same request, not another copy (and no second round of emails). */
        $st = $pdo->prepare("SELECT id FROM av_approvals WHERE op = ? AND args = ? AND requester = ? AND status = 'pending' ORDER BY id DESC LIMIT 1");
        $st->execute([$op, $json, mb_substr($actor, 0, 191)]);
        if ($dup = (int) $st->fetchColumn()) {
            return ['ok' => false, 'held' => true, 'code' => 'approval_pending', 'approval_id' => $dup, 'summary' => $summary, 'repeat' => true,
                    'error' => 'Already waiting for approval (request #' . $dup . '). Nothing changes until ' . $whoText . ' approves it.' . $where];
        }
        $pdo->prepare('INSERT INTO av_approvals (op, args, summary, requester, requester_role, requester_id, status, result, created_at, needs_role) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$op, $json, mb_substr($summary, 0, 480),
                       mb_substr($actor, 0, 191), $role, $selfId, 'pending', '', self::now(), $needsRole]);
        $id = (int) $pdo->lastInsertId();
        self::audit('approval.requested', $id, $summary, $actor);
        self::tellApprovers($id, $summary, $actor, $needsRole);
        return ['ok' => false, 'held' => true, 'code' => 'approval_pending', 'approval_id' => $id, 'summary' => $summary,
                'error' => 'Sent for approval. Nothing changes until ' . $whoText . ' approves it.' . $where];
    }

    /** How a held op that is not a member-desk write runs once approved. */
    public static function runHeld(string $op, array $args, string $actor, array $ctx): array
    {
        switch ($op) {
            case 'admin_grant':  return AdminRoles::add((string) ($args['email'] ?? ''), (string) ($args['role'] ?? ''), $actor);
            case 'admin_remove': return AdminRoles::remove((string) ($args['email'] ?? ''));
            case 'roster_import_undo': return MemberRoster::undoImport((int) ($args['run_id'] ?? 0), (string) ($args['reason'] ?? ''), $actor, $ctx, true);
            case 'privacy_erase': return class_exists('PrivacyRequests') ? PrivacyRequests::erase((int) ($args['request_id'] ?? 0), $actor, true) : ['ok' => false, 'error' => 'Not available.'];
            case 'ngv_fine_catalogue': return class_exists('NgvFines') ? NgvFines::saveCatalogue((array) ($args['amounts'] ?? []), $actor, true) : ['ok' => false, 'error' => 'NGV is not installed.'];
            case 'ngv_enrolment':
                if (!class_exists('NgvMember')) return ['ok' => false, 'error' => 'NGV is not installed.'];
                $mid = (int) ($args['member_id'] ?? 0);
                if (!NgvMember::participant($mid)) return ['ok' => false, 'error' => 'No longer an NGV participant.'];
                /* Nobody approves a change to their own enrolment. */
                if (preg_match('/\(approved by ([^)]+)\)$/', $actor, $am) && ($uid = self::userIdOf(trim($am[1]))) === $mid && !AdminRoles::alone(trim($am[1]), 'ngv', 'Approved a change to their own enrolment', 'ngv:member:' . $mid)) return ['ok' => false, 'code' => 'own_account', 'error' => 'Somebody else approves a change to your own enrolment.'];
                $desc = NgvMember::describeMoneyPatch($mid, (array) ($args['patch'] ?? []));
                NgvMember::setAdmin($mid, (array) ($args['patch'] ?? []));
                if (class_exists('AdminAudit')) AdminAudit::log('ngv', 'ngv_enrolment', 'ngv:member:' . $mid, 'Enrolment money change applied: ' . $desc . ' — ' . $actor);
                return ['ok' => true, 'summary' => 'Applied'];
            case 'team_delete':
                if (!class_exists('ProfileAdmin')) return ['ok' => false, 'error' => 'Not available.'];
                require_once dirname(__DIR__) . '/lib/people.php';
                return ProfileAdmin::delete(Database::pdo(), (int) ($args['id'] ?? 0), $actor, '', 0, true);
            case 'reference_letter':
                if (!class_exists('ReferenceLetters')) return ['ok' => false, 'error' => 'Not available.'];
                return ReferenceLetters::issue((int) ($args['user_id'] ?? 0), $args, $actor, class_exists('Engage') ? Engage::hqToday() : date('Y-m-d'), true);
            case 'verify_withdraw':
                if (!class_exists('VerifyHub')) return ['ok' => false, 'error' => 'Not available.'];
                return VerifyHub::withdraw((string) ($args['serial'] ?? ''), (string) ($args['reason'] ?? ''), $actor);
            case 'testimony_erase':
                if (!class_exists('Testimonials')) return ['ok' => false, 'error' => 'Not available.'];
                return Testimonials::erase((int) ($args['id'] ?? 0), (string) ($args['reason'] ?? ''), $actor);
            case 'appointment_create':
                /* A lead or coordinator appointment, run once a second admin agrees. The approver may not be the one appointed. */
                if (!class_exists('Appointments')) return ['ok' => false, 'error' => 'Not available.'];
                if (preg_match('/\(approved by ([^)]+)\)$/', $actor, $am) && self::userIdOf(trim($am[1])) === (int) ($args['user_id'] ?? 0) && !AdminRoles::alone(trim($am[1]), 'members', 'Approved their own appointment', 'user:' . (int) ($args['user_id'] ?? 0))) return ['ok' => false, 'code' => 'own_record', 'error' => 'Somebody else approves your own appointment.'];
                return Appointments::appoint($args, $actor, (int) ($ctx['self_id'] ?? 0));
            case 'dues_grant':   return class_exists('Membership') ? Membership::runHeldGrant($args, $actor) : ['ok' => false, 'error' => 'Unknown action.'];
        }
        return ['ok' => false, 'error' => 'Unknown action.'];
    }

    private static function now(): string { return gmdate('Y-m-d H:i:s'); }

    public static function bound(string $role, string $me = ''): bool { return self::needsFor($role, $me) !== null; }

    /**
     * Who must decide what this person asks for: '' any other admin or Super
     * Admin, 'superadmin' another Super Admin, null nobody (they act alone).
     */
    public static function needsFor(string $role, string $me): ?string
    {
        if (!in_array($role, self::BOUND_ROLES, true)) return null;
        /* Nobody else to ask (ADR 0106): the only admin acts alone, recorded, instead of
           waiting for an approver who does not exist. A Super Admin waits only for another. */
        $needs = $role === 'admin' ? '' : 'superadmin';
        return class_exists('AdminRoles') && AdminRoles::otherApprovers($me, $needs) ? $needs : null;
    }

    /* ══ What is sensitive ═════════════════════════════════════════════════ */

    /** The role of whoever is asking, while intercept() weighs their request. */
    private static string $asking = '';

    /**
     * The members a request would actually change: never the requester. Staff are counted when the
     * desk lets this person act on them: a level or a gift of dues (any admin may), or a suspension,
     * email or reinstatement asked by a Super Admin (the only one the desk lets change a staff member's
     * status). Leaving staff out let one person raise a colleague's level or gift them dues alone
     * (audit, 2026-12-23).
     */
    private static function live(array $ids, int $selfId, ?bool $staff = null): array
    {
        $staff ??= self::$asking === 'superadmin';
        $out = [];
        foreach (array_values(array_unique(array_map('intval', $ids))) as $id) {
            if ($id <= 0 || $id === $selfId) continue;
            $u = MemberRoster::get($id);
            if (!$u || (!$staff && MemberRoster::isStaff($u))) continue;
            $out[$id] = $u;
        }
        return $out;
    }

    private static function names(array $members): string
    {
        $n = array_map(static fn($u) => (string) $u['name'], array_values($members));
        return count($n) <= 3 ? implode(', ', $n) : implode(', ', array_slice($n, 0, 3)) . ' and ' . (count($n) - 3) . ' more';
    }

    /** The members whose level $op would actually change, with the level it would set. */
    private static function levelMoves(string $op, array $args, int $selfId): array
    {
        if (!class_exists('Levels')) return [];
        if ($op === 'roster_bulk' && (string) ($args['action'] ?? '') === 'level') {
            $to = (string) (((array) ($args['value'] ?? []))['level'] ?? '');
            $ids = (array) ($args['ids'] ?? []);
        } elseif ($op === 'roster_update' && isset($args['level']) && (string) $args['level'] !== '') {
            $to = (string) $args['level'];
            $ids = [(int) ($args['id'] ?? 0)];
        } else {
            return [];
        }
        $out = [];
        foreach (self::live($ids, $selfId, true) as $u) {
            $from = Levels::of((int) $u['id']);
            if ($to !== '' && strcasecmp($from, $to) !== 0) $out[] = ['u' => $u, 'from' => $from, 'to' => $to];
        }
        return $out;
    }

    public static function changesLevel(string $op, array $args, int $selfId): bool { return self::levelMoves($op, $args, $selfId) !== []; }

    /**
     * A sentence saying what $op with $args would do, when it is sensitive.
     * Null means it runs straight away: not sensitive, or nothing would change.
     */
    public static function summary(string $op, array $args, int $selfId): ?string
    {
        $moves = self::levelMoves($op, $args, $selfId);
        $lv = '';
        if ($moves) {
            $n = count($moves);
            $lv = $n === 1
                ? 'Change the level of ' . $moves[0]['u']['name'] . ' from ' . $moves[0]['from'] . ' to ' . $moves[0]['to']
                : 'Change the level of ' . $n . ' members to ' . $moves[0]['to'] . ': ' . self::names(array_column($moves, 'u'));
        }
        $rest = self::summaryOther($op, $args, $selfId);
        return $lv === '' ? $rest : ($rest === null ? $lv : $rest . '; ' . $lv);
    }

    private static function summaryOther(string $op, array $args, int $selfId): ?string
    {
        if ($op === 'roster_bulk') {
            $action = (string) ($args['action'] ?? '');
            $value = (array) ($args['value'] ?? []);
            $isSuspend = $action === 'status' && (string) ($value['status'] ?? '') === 'suspended';
            /* Lifting suspensions undoes a sanction: the same second person as imposing one. */
            if ($action === 'status' && (string) ($value['status'] ?? '') === 'active') {
                $back = array_filter(self::live((array) ($args['ids'] ?? []), $selfId), static fn($u) => (string) $u['status'] === 'suspended');
                if (!$back) return null;
                $n = count($back);
                return 'Lift the suspension of ' . $n . ' member' . ($n === 1 ? '' : 's') . ': ' . self::names($back) . ' — they can sign in and pass the gate again';
            }
            if ($action === 'membership_grant') {
                /* Months with no money are a gift of dues: a second person's decision (L2). */
                $live = self::live((array) ($args['ids'] ?? []), $selfId, true);
                if (!$live) return null;
                $n = count($live); $m = (int) ($value['months'] ?? 0);
                return 'Give ' . $m . ' month' . ($m === 1 ? '' : 's') . ' of dues without payment to ' . $n . ' member' . ($n === 1 ? '' : 's') . ': ' . self::names($live)
                     . ' — “' . mb_substr(trim((string) ($value['note'] ?? ($value['method'] ?? ''))), 0, 120) . '”';
            }
            if (!$isSuspend && $action !== 'membership_cancel') return null;
            $live = self::live((array) ($args['ids'] ?? []), $selfId);
            if ($isSuspend) $live = array_filter($live, static fn($u) => (string) $u['status'] !== 'suspended');
            if (!$live) return null;
            $n = count($live);
            return $isSuspend
                ? 'Suspend ' . $n . ' member' . ($n === 1 ? '' : 's') . ': ' . self::names($live) . ' — they are signed out and their gate pass stops'
                : 'End the dues of ' . $n . ' member' . ($n === 1 ? '' : 's') . ': ' . self::names($live) . ' — “' . mb_substr(trim((string) ($value['note'] ?? '')), 0, 120) . '”';
        }
        if ($op === 'roster_update') {
            $live = self::live([(int) ($args['id'] ?? 0)], $selfId);
            $u = reset($live);
            if (!$u) return null;
            $says = [];
            if ((string) ($args['status'] ?? '') === 'suspended' && (string) $u['status'] !== 'suspended') {
                $says[] = 'Suspend ' . $u['name'] . ' (' . $u['email'] . ') — they are signed out and their gate pass stops'
                        . (trim((string) ($args['reason'] ?? '')) !== '' ? ': “' . mb_substr(trim((string) $args['reason']), 0, 160) . '”' : '');
            }
            if ((string) ($args['status'] ?? '') === 'active' && (string) $u['status'] === 'suspended') {
                $says[] = 'Lift the suspension of ' . $u['name'] . ' (' . $u['email'] . ') — they can sign in and pass the gate again'
                        . (trim((string) ($args['reason'] ?? '')) !== '' ? ': “' . mb_substr(trim((string) $args['reason']), 0, 160) . '”' : '');
            }
            /* An email address is who the account is: the organisation's Google, the
               Studio's admin list and every sign-in follow it. Moving it is a second
               person's decision, like a suspension. */
            $to = strtolower(trim((string) ($args['email'] ?? '')));
            if ($to !== '' && strcasecmp($to, (string) $u['email']) !== 0) {
                $says[] = 'Change the email of ' . $u['name'] . ' from ' . $u['email'] . ' to ' . $to . ' — they are signed out and must confirm the new address';
            }
            return $says ? implode('; ', $says) : null;
        }
        return null;
    }

    /**
     * Before a member-desk write runs. Null lets it run; otherwise the reply
     * for a request that has been kept for a second person instead.
     *
     * @param array{studio_role:string,self_id:int} $ctx
     */
    public static function intercept(string $op, array $args, array $ctx, string $actor): ?array
    {
        /* A level is progression (Constitution Art. V §3): a change to one waits
           for a second person whoever asks, a Super Admin included. Everything
           else here binds the roles in BOUND_ROLES. */
        if (self::$running) return null;
        $role = (string) ($ctx['studio_role'] ?? '');
        self::$asking = $role;
        $level = self::changesLevel($op, $args, (int) ($ctx['self_id'] ?? 0));
        if (!in_array($role, self::BOUND_ROLES, true) && !$level) return null;
        $summary = self::summary($op, $args, (int) ($ctx['self_id'] ?? 0));
        if ($summary === null) return null;
        $needs = self::needsFor($role, $actor);
        /* A level change waits for any second admin, a lone Super Admin's included. With
           nobody else to ask, it runs now and the log says it was done alone (ADR 0106). */
        if ($needs === null && $level && class_exists('AdminRoles') && AdminRoles::otherApprovers($actor, '')) $needs = '';
        if ($needs === null) {
            if (!class_exists('AdminRoles') || !AdminRoles::otherApprovers($actor, '')) self::audit('approval.alone', 0, '[alone: no other admin to approve] ' . $summary, $actor);
            return null;
        }
        self::ensure();
        $keep = array_intersect_key($args, array_flip(['ids', 'action', 'value', 'id', 'name', 'email', 'phone', 'centre', 'role', 'status', 'level', 'birthday', 'joined_on', 'notes', 'work_roles', 'about', 'reason']));
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO av_approvals (op, args, summary, requester, requester_role, requester_id, status, result, created_at, needs_role) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$op, (string) json_encode($keep, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), mb_substr($summary, 0, 480),
                       mb_substr($actor, 0, 191), (string) $ctx['studio_role'], (int) ($ctx['self_id'] ?? 0), 'pending', '', self::now(), $needs]);
        $id = (int) $pdo->lastInsertId();
        self::audit('approval.requested', $id, $summary, $actor);
        self::tellApprovers($id, $summary, $actor, $needs);
        return ['ok' => false, 'code' => 'approval_pending', 'approval_id' => $id, 'summary' => $summary, 'needs_role' => $needs,
                'error' => 'Sent for approval. Nothing changes until ' . ($needs === 'superadmin' ? 'another Super Admin' : 'a second admin') . ' approves it.'];
    }

    /* ══ The queue ═════════════════════════════════════════════════════════ */

    /** Requests nobody decided in time stop waiting. */
    private static function expire(): void
    {
        $cut = gmdate('Y-m-d H:i:s', time() - self::EXPIRE_DAYS * 86400);
        Database::pdo()->prepare("UPDATE av_approvals SET status = 'expired', decided_at = ? WHERE status = 'pending' AND created_at < ?")->execute([self::now(), $cut]);
    }

    private static function row(int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM av_approvals WHERE id = ?');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function publicRow(array $r, string $me): array
    {
        $res = json_decode((string) ($r['result'] ?? ''), true);
        $mine = strcasecmp((string) $r['requester'], $me) === 0;
        return [
            'id' => (int) $r['id'], 'op' => (string) $r['op'], 'summary' => (string) $r['summary'], 'status' => (string) $r['status'],
            'requester' => (string) $r['requester'], 'mine' => $mine, 'created_at' => (string) $r['created_at'],
            'decided_by' => (string) $r['decided_by'], 'decided_at' => (string) $r['decided_at'], 'reason' => (string) $r['reason'],
            'outcome' => is_array($res) ? self::outcome($res) : '',
        ];
    }

    /** What happened when it ran, in a line. */
    private static function outcome(array $res): string
    {
        if (empty($res['ok'])) return 'Could not run: ' . (string) ($res['error'] ?? 'refused');
        if (isset($res['applied'])) return (int) $res['applied'] . ' changed · ' . (int) ($res['unchanged'] ?? 0) . ' already so · ' . (int) ($res['refused'] ?? 0) . ' refused';
        return 'Done';
    }

    /**
     * The queue: pending first, then the last decisions. Everybody on the desk
     * sees it; `can_decide` is true on a row only for somebody who may decide it.
     */
    public static function list(string $status, string $me): array
    {
        self::ensure();
        self::expire();
        if (!in_array($status, [...self::STATUSES, 'all'], true)) $status = 'pending';
        $pdo = Database::pdo();
        $st = $status === 'all'
            ? $pdo->query('SELECT * FROM av_approvals ORDER BY id DESC LIMIT 200')
            : $pdo->prepare('SELECT * FROM av_approvals WHERE status = ? ORDER BY id DESC LIMIT 200');
        if ($status !== 'all') $st->execute([$status]);
        $mine = self::roleOf($me);
        $rows = array_map(fn($r) => self::publicRow($r, $me) + ['can_decide' => $r['status'] === 'pending' && strcasecmp((string) $r['requester'], $me) !== 0
                && !str_ends_with($me, '(token)') && $mine !== 'auditor' && ((string) ($r['needs_role'] ?? '') !== 'superadmin' || $mine === 'superadmin'), 'needs_role' => (string) ($r['needs_role'] ?? '')],
            $st->fetchAll(PDO::FETCH_ASSOC));
        return ['ok' => true, 'approvals' => $rows, 'pending' => self::pendingCount()];
    }

    public static function pendingCount(): int
    {
        self::ensure();
        return (int) Database::pdo()->query("SELECT COUNT(*) FROM av_approvals WHERE status = 'pending'")->fetchColumn();
    }

    /**
     * Approve (run it, as the requester) or reject it. Never the requester's
     * own: that is one person, and the point is two.
     *
     * @param callable(string $op, array $args, string $actor, array $ctx): array $run  how an op is run (admin/api.php)
     */
    public static function decide(int $id, string $decision, string $reason, string $me, callable $run): array
    {
        self::ensure();
        self::expire();
        $r = self::row($id);
        if (!$r) return ['ok' => false, 'error' => 'No such request.'];
        if ($r['status'] !== 'pending') return ['ok' => false, 'code' => 'already_decided', 'error' => 'This request is already ' . $r['status'] . '.'];
        /* The only Super Admin has nobody to ask, so their own request is theirs to decide, recorded as alone (ADR 0153). */
        if (strcasecmp((string) $r['requester'], $me) === 0 && !(class_exists('AdminRoles') && AdminRoles::alone($me, 'members', 'Decided their own request: ' . $r['summary'], 'approval#' . $id))) return ['ok' => false, 'code' => 'own_request', 'error' => 'Somebody else decides your own request. That is the point of asking.'];
        if (str_ends_with($me, '(token)')) return ['ok' => false, 'code' => 'named_person', 'error' => 'A decision needs a named person. Sign in with your own account.'];
        if (in_array(self::roleOf($me), ['auditor', 'editor'], true)) return ['ok' => false, 'code' => 'not_approver', 'error' => 'Only an admin or a Super Admin decides a request.'];
        if ((string) ($r['needs_role'] ?? '') === 'superadmin' && self::roleOf($me) !== 'superadmin') return ['ok' => false, 'code' => 'superadmin_only', 'error' => 'Only another Super Admin can approve this.'];
        if (!in_array($decision, ['approve', 'reject'], true)) return ['ok' => false, 'error' => 'Approve or reject.'];
        $reason = mb_substr(trim($reason), 0, 480);
        $pdo = Database::pdo();
        if ($decision === 'reject') {
            if ($reason === '') return ['ok' => false, 'code' => 'reason_required', 'error' => 'Say why, so the person who asked knows.'];
            $pdo->prepare("UPDATE av_approvals SET status = 'rejected', decided_by = ?, decided_at = ?, reason = ? WHERE id = ? AND status = 'pending'")->execute([$me, self::now(), $reason, $id]);
            self::audit('approval.rejected', $id, $r['summary'] . ' — ' . $reason, $me);
            self::tellRequester($r, 'rejected', $reason, $me);
            return ['ok' => true, 'status' => 'rejected'];
        }
        /* Claimed first: two approvers pressing at once run it once. */
        $claim = $pdo->prepare("UPDATE av_approvals SET status = 'running', decided_by = ?, decided_at = ? WHERE id = ? AND status = 'pending'");
        $claim->execute([$me, self::now(), $id]);
        if ($claim->rowCount() < 1) return ['ok' => false, 'code' => 'already_decided', 'error' => 'Somebody decided it a moment ago.'];
        $args = json_decode((string) $r['args'], true);
        $args = is_array($args) ? $args : [];
        $ctx = ['studio_role' => (string) $r['requester_role'], 'self_id' => (int) $r['requester_id']];
        self::$running = true;
        try { $res = $run((string) $r['op'], $args, $r['requester'] . ' (approved by ' . $me . ')', $ctx); }
        catch (Throwable $e) { $res = ['ok' => false, 'error' => 'It failed while running: ' . $e->getMessage()]; }
        finally { self::$running = false; }
        $ok = !empty($res['ok']);
        $pdo->prepare('UPDATE av_approvals SET status = ?, reason = ?, result = ? WHERE id = ?')
            ->execute([$ok ? 'approved' : 'failed', $reason, (string) json_encode($res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $id]);
        self::audit('approval.approved', $id, $r['summary'] . ' — ' . self::outcome($res), $me);
        self::tellRequester($r, $ok ? 'approved' : 'failed', $ok ? self::outcome($res) : (string) ($res['error'] ?? 'refused'), $me);
        return ['ok' => true, 'status' => $ok ? 'approved' : 'failed', 'outcome' => self::outcome($res), 'result' => $res];
    }

    /** The requester changes their mind before anybody decides. */
    public static function withdraw(int $id, string $me): array
    {
        self::ensure();
        $st = Database::pdo()->prepare("UPDATE av_approvals SET status = 'withdrawn', decided_by = ?, decided_at = ? WHERE id = ? AND status = 'pending' AND LOWER(requester) = ?");
        $st->execute([$me, self::now(), $id, strtolower($me)]);
        if ($st->rowCount() < 1) return ['ok' => false, 'error' => 'Only a pending request of your own can be withdrawn.'];
        self::audit('approval.withdrawn', $id, '', $me);
        return ['ok' => true, 'status' => 'withdrawn'];
    }

    /* ══ Telling people ════════════════════════════════════════════════════ */

    /** Everybody who could decide it, by email. Best effort: the Studio badge is the record. */
    private static function userIdOf(string $email): int
    {
        try { $st = Database::pdo()->prepare('SELECT id FROM lms_users WHERE LOWER(email) = ?'); $st->execute([strtolower($email)]); return (int) $st->fetchColumn(); }
        catch (Throwable $e) { return 0; }
    }

    private static function roleOf(string $me): string
    {
        if (str_ends_with($me, '(token)')) return trim(substr($me, 0, -7));
        return class_exists('AdminRoles') ? AdminRoles::roleForEmail($me) : '';
    }

    private static function tellApprovers(int $id, string $summary, string $requester, string $needsRole = ''): void
    {
        if (!class_exists('Mailer') || !class_exists('AdminRoles')) return;
        $link = (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '') . '/admin/#members';
        foreach (AdminRoles::list() as $a) {
            $to = strtolower((string) $a['email']);
            if (empty($a['valid']) || $to === strtolower($requester) || !in_array((string) $a['role'], $needsRole === 'superadmin' ? ['superadmin'] : ['admin', 'superadmin'], true)) continue;
            try {
                Mailer::send($to, 'Waiting for your approval: ' . mb_substr($summary, 0, 80),
                    '<p>' . htmlspecialchars($requester) . ' asked for this, and it needs a second admin before it happens:</p>'
                    . '<p><strong>' . htmlspecialchars($summary) . '</strong></p>'
                    . '<p>Approve or reject it in the Studio → Members → Approvals: <a href="' . htmlspecialchars($link) . '">' . htmlspecialchars($link) . '</a></p>');
            } catch (Throwable $e) { error_log('[approvals] mail: ' . $e->getMessage()); }
        }
    }

    private static function tellRequester(array $r, string $outcome, string $why, string $by): void
    {
        $to = strtolower((string) $r['requester']);
        if (!class_exists('Mailer') || !filter_var($to, FILTER_VALIDATE_EMAIL)) return;
        $title = ['approved' => 'Approved and done', 'rejected' => 'Not approved', 'failed' => 'Approved, but it could not run'][$outcome] ?? 'Decided';
        try {
            Mailer::send($to, $title . ': ' . mb_substr((string) $r['summary'], 0, 80),
                '<p>' . htmlspecialchars($by) . ' looked at your request:</p><p><strong>' . htmlspecialchars((string) $r['summary']) . '</strong></p>'
                . ($why !== '' ? '<p>' . ($outcome === 'rejected' ? 'Why: ' : ($outcome === 'failed' ? 'What went wrong: ' : 'Result: ')) . htmlspecialchars($why) . '</p>' : ''));
        } catch (Throwable $e) { error_log('[approvals] mail: ' . $e->getMessage()); }
    }

    private static function audit(string $action, int $id, string $detail, string $actor): void
    {
        try { if (class_exists('AdminAudit')) AdminAudit::log('members', $action, 'approval#' . $id, mb_substr($detail, 0, 900), null, $actor); }
        catch (Throwable $e) {}
    }
}
