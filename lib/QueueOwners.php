<?php
/**
 * lib/QueueOwners.php — every queue item has an owner and a due date.
 *
 * Audit 2026-12-05, findings 8 and 11: the Studio's queues (second-admin
 * approvals, offline payments, member requests, NGV money holds, gate excuses,
 * applications, book claims, fee requests, damage reports) were counted but
 * nobody owned an item. "Somebody will look" is how a held waiver sat 40 days.
 *
 *   · assign(): an admin takes an item, or gives it to another admin, with a
 *     due date (default: the queue's own turnaround). One owner per item.
 *   · board(): a queue's open items with owner, due date and whether they are
 *     late — filtered to "mine" or "unassigned" when asked.
 *   · counts(): per queue, open / mine / unassigned / late, for Studio Today.
 *   · late(): open items past due, or unowned past the queue's turnaround.
 *     The daily staff list names them (lib/Nudges.php staffDigest), and an
 *     item still late ESCALATE_DAYS later goes to every Super Admin, once.
 *   · An item that leaves its queue (decided, withdrawn) drops off on its own:
 *     every read joins against the queue's open rows. Nothing to clean up.
 */
declare(strict_types=1);

final class QueueOwners
{
    /** Days past late before Super Admins are told. */
    public const ESCALATE_DAYS = 3;
    /** The furthest a due date may be set. */
    public const MAX_DUE_DAYS = 60;

    /**
     * db: 'main' or 'ngv'. open: the SQL that says an item is still waiting.
     * since: when it started waiting. what: the columns naming it. days: turnaround.
     * ensure: the owning class's table set-up, run before the queue is read.
     */
    public const QUEUES = [
        'privacy'      => ['label' => 'Privacy requests', 'db' => 'main', 'table' => 'privacy_requests', 'open' => "status = 'open'", 'since' => 'created_at', 'what' => ['kind', 'email'], 'days' => 14, 'go' => 'privacy', 'tab' => '', 'min' => 'admin', 'ensure' => 'PrivacyRequests::ensure'],
        'unapplied'    => ['label' => 'Money not applied', 'db' => 'main', 'table' => 'unapplied_money', 'open' => "status = 'open'", 'since' => 'created_at', 'what' => ['kind', 'reference', 'reason'], 'days' => 2, 'go' => 'finance', 'tab' => '', 'min' => 'admin', 'ensure' => 'Reconcile::ensure'],
        'approvals'    => ['label' => 'Changes waiting for a second admin', 'db' => 'main', 'table' => 'av_approvals', 'open' => "status = 'pending'", 'since' => 'created_at', 'what' => ['summary'], 'days' => 2, 'go' => 'members', 'tab' => 'approvals', 'min' => 'admin', 'ensure' => 'Approvals::ensure'],
        'offline'      => ['label' => 'Offline payments to check', 'db' => 'main', 'table' => 'offline_payments', 'open' => "status IN ('held','checked')", 'since' => 'created_at', 'what' => ['purpose', 'amount_ngn', 'reference'], 'days' => 2, 'go' => 'members', 'tab' => 'offline', 'min' => 'admin', 'ensure' => 'OfflinePayments::ensure'],
        'requests'     => ['label' => 'Member requests', 'db' => 'main', 'table' => 'av_member_requests', 'open' => "status = 'pending'", 'since' => 'created_at', 'what' => ['kind', 'message'], 'days' => 3, 'go' => 'members', 'tab' => 'approvals', 'min' => 'admin', 'ensure' => 'MemberRequests::ensure'],
        'ngv_holds'    => ['label' => 'NGV waivers, write-offs and voids held', 'db' => 'ngv', 'table' => 'ngv_money_holds', 'open' => "status = 'pending'", 'since' => 'requested_at', 'what' => ['action', 'amount', 'reason'], 'days' => 2, 'go' => 'ngv', 'tab' => 'members', 'min' => 'admin', 'ensure' => 'NgvLedger::ensureHolds'],
        'ngv_excuses'  => ['label' => 'Gate absences asked to be excused', 'db' => 'main', 'table' => 'gate_excuses', 'open' => "status = 'pending'", 'since' => 'created_at', 'what' => ['day', 'reason'], 'days' => 2, 'go' => 'ngv', 'tab' => 'attendance', 'min' => 'admin', 'ensure' => 'GateAttendance::ensure'],
        'ngv_apps'     => ['label' => 'NGV applications not yet looked at', 'db' => 'ngv', 'table' => 'ngv_applications', 'open' => "status IN ('new','reviewing')", 'since' => 'created_at', 'what' => ['name', 'track'], 'days' => 5, 'go' => 'ngv', 'tab' => 'members', 'min' => 'admin'],
        'ngv_books'    => ['label' => 'Book claims waiting for a reviewer', 'db' => 'ngv', 'table' => 'ngv_book_claims', 'open' => "status = 'submitted'", 'since' => 'submitted_at', 'what' => ['title', 'author'], 'days' => 7, 'go' => 'ngv', 'tab' => 'reading', 'min' => 'admin', 'ensure' => 'NgvReading::ensure'],
        'ngv_fees'     => ['label' => 'NGV fee requests', 'db' => 'ngv', 'table' => 'ngv_fee_requests', 'open' => "status = 'open'", 'since' => 'created_at', 'what' => ['kind', 'message'], 'days' => 5, 'go' => 'ngv', 'tab' => 'fines', 'min' => 'admin'],
        'partners'     => ['label' => 'Partnership enquiries', 'db' => 'main', 'table' => 'partner_enquiries', 'open' => "status IN ('new','talking')", 'since' => 'created_at', 'what' => ['org_name', 'initiative'], 'days' => 5, 'go' => 'partners', 'tab' => '', 'min' => 'admin', 'ensure' => 'Partnerships::ensure'],
        'ngv_damages'  => ['label' => 'NGV damage reports to assess', 'db' => 'ngv', 'table' => 'ngv_damages', 'open' => "status IN ('reported','assessing')", 'since' => 'created_at', 'what' => ['item', 'description'], 'days' => 7, 'go' => 'ngv', 'tab' => 'fines', 'min' => 'admin'],
    ];

    public static function ensure(): void
    {
        static $done = false;
        if ($done) return;
        Database::execSchema(Database::pdo(), "CREATE TABLE IF NOT EXISTS queue_owners (
          id           INTEGER PRIMARY KEY AUTOINCREMENT,
          queue        VARCHAR(24) NOT NULL DEFAULT '',
          item_id      INTEGER NOT NULL DEFAULT 0,
          assignee     VARCHAR(160) NOT NULL DEFAULT '',
          due_by       VARCHAR(10) NOT NULL DEFAULT '',
          note         VARCHAR(300) NOT NULL DEFAULT '',
          assigned_by  VARCHAR(160) NOT NULL DEFAULT '',
          assigned_at  VARCHAR(19) NOT NULL DEFAULT '',
          escalated_on VARCHAR(10) NOT NULL DEFAULT ''
        );
        CREATE UNIQUE INDEX IF NOT EXISTS idx_queue_owner_item ON queue_owners (queue, item_id);
        CREATE INDEX IF NOT EXISTS idx_queue_owner_who ON queue_owners (assignee)");
        $done = true;
    }

    /** For tests: a fixed "now". */
    public static ?int $now = null;
    private static function t(): int { return self::$now ?? time(); }
    /** Today in Lagos, where the office keeps its days. */
    public static function today(): string { return gmdate('Y-m-d', self::t() + 3600); }

    private static function pdoFor(string $queue): ?PDO
    {
        $q = self::QUEUES[$queue] ?? null;
        if (!$q) return null;
        if ($q['db'] === 'ngv') return class_exists('NgvDb') ? NgvDb::pdo() : null;
        return Database::pdo();
    }

    /**
     * The queue's open items, oldest first.
     * @return list<array{id:int, since:string, what:string}>
     */
    public static function openItems(string $queue, int $limit = 1000): array
    {
        $q = self::QUEUES[$queue] ?? null;
        $pdo = self::pdoFor($queue);
        if (!$q || !$pdo) return [];
        if (isset($q['ensure']) && is_callable($q['ensure'])) ($q['ensure'])();   // its own table, made by its own class
        $rows = $pdo->query('SELECT id, ' . $q['since'] . ' AS since, ' . implode(', ', $q['what']) . ' FROM ' . $q['table']
                . ' WHERE ' . $q['open'] . ' ORDER BY ' . $q['since'] . ', id LIMIT ' . max(1, min(5000, $limit)))->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(static function ($r) use ($q): array {
            $bits = array_values(array_filter(array_map(static fn($c) => trim((string) ($r[$c] ?? '')), $q['what']), static fn($x) => $x !== ''));
            return ['id' => (int) $r['id'], 'since' => (string) $r['since'], 'what' => mb_substr(implode(' · ', $bits), 0, 140)];
        }, $rows);
    }

    /** @return array<int, array> owner rows for a queue, by item id */
    private static function owners(string $queue): array
    {
        self::ensure();
        $st = Database::pdo()->prepare('SELECT * FROM queue_owners WHERE queue = ?');
        $st->execute([$queue]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) $out[(int) $r['item_id']] = $r;
        return $out;
    }

    /** The day an unowned item becomes late: its turnaround after it started waiting. */
    private static function unownedDue(string $queue, string $since): string
    {
        $ts = strtotime($since . ' UTC');
        if ($ts === false || $since === '') return '';
        return gmdate('Y-m-d', $ts + 3600 + (int) self::QUEUES[$queue]['days'] * 86400);
    }

    /**
     * A queue's open items with their owners.
     * @param string $filter 'all' | 'mine' | 'unassigned' | 'late'
     */
    public static function board(string $queue, string $viewer = '', string $filter = 'all'): array
    {
        if (!isset(self::QUEUES[$queue])) return [];
        $own = self::owners($queue);
        $today = self::today();
        $viewer = strtolower(trim($viewer));
        $out = [];
        foreach (self::openItems($queue) as $it) {
            $o = $own[$it['id']] ?? null;
            $who = $o ? strtolower((string) $o['assignee']) : '';
            $due = $who !== '' ? (string) $o['due_by'] : self::unownedDue($queue, $it['since']);
            $row = $it + ['queue' => $queue, 'assignee' => $who, 'due_by' => $due, 'note' => $o ? (string) $o['note'] : '',
                          'late' => $due !== '' && $due < $today, 'mine' => $who !== '' && $who === $viewer];
            if ($filter === 'mine' && !$row['mine']) continue;
            if ($filter === 'unassigned' && $who !== '') continue;
            if ($filter === 'late' && !$row['late']) continue;
            $out[] = $row;
        }
        return $out;
    }

    /** Per queue: open, mine, unassigned, late. A queue that cannot be read is left out. */
    public static function counts(string $viewer = ''): array
    {
        $out = [];
        foreach (array_keys(self::QUEUES) as $k) {
            try { $b = self::board($k, $viewer); }
            catch (Throwable $e) { continue; }
            $out[$k] = ['open' => count($b), 'mine' => count(array_filter($b, static fn($r) => $r['mine'])),
                        'unassigned' => count(array_filter($b, static fn($r) => $r['assignee'] === '')),
                        'late' => count(array_filter($b, static fn($r) => $r['late']))];
        }
        return $out;
    }

    /** Give an item to an admin (or take it), due by a day. */
    public static function assign(string $queue, int $itemId, string $assignee, string $dueBy, string $by, string $note = ''): array
    {
        if (!isset(self::QUEUES[$queue])) return ['ok' => false, 'error' => 'No such queue.'];
        $assignee = strtolower(trim($assignee));
        if ($assignee === '' || !class_exists('AdminRoles') || AdminRoles::roleForEmail($assignee) === '' || AdminRoles::roleForEmail($assignee) === 'auditor') {
            return ['ok' => false, 'error' => 'An item can only be given to a Studio admin who can act on it.'];
        }
        $open = array_column(self::openItems($queue), null, 'id');
        if (!isset($open[$itemId])) return ['ok' => false, 'error' => 'That item is no longer waiting.'];
        $today = self::today();
        $dueBy = trim($dueBy);
        if ($dueBy === '') $dueBy = gmdate('Y-m-d', self::t() + 3600 + (int) self::QUEUES[$queue]['days'] * 86400);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueBy) || strtotime($dueBy . ' UTC') === false) return ['ok' => false, 'error' => 'Give the due date as a day.'];
        if ($dueBy < $today) return ['ok' => false, 'error' => 'The due date cannot be in the past.'];
        if ($dueBy > gmdate('Y-m-d', self::t() + 3600 + self::MAX_DUE_DAYS * 86400)) return ['ok' => false, 'error' => 'Due within ' . self::MAX_DUE_DAYS . ' days: a queue item is not a project.'];
        self::ensure();
        $now = gmdate('Y-m-d H:i:s', self::t());
        $note = mb_substr(trim($note), 0, 300);
        $prev = self::owners($queue)[$itemId] ?? null;
        self::upsert($queue, $itemId, ['assignee' => $assignee, 'due_by' => $dueBy, 'note' => $note, 'assigned_by' => mb_substr($by, 0, 160), 'assigned_at' => $now, 'escalated_on' => '']);
        self::audit('assign', $queue, $itemId, ($prev && $prev['assignee'] !== '' ? $prev['assignee'] . ' → ' : '') . $assignee . ', due ' . $dueBy, $by);
        if (strcasecmp($assignee, $by) !== 0) self::tell($assignee, 'Given to you: ' . self::QUEUES[$queue]['label'],
            $open[$itemId]['what'] . "\nDue " . $dueBy . ($note !== '' ? "\n" . $note : '') . "\nFrom " . $by . '.');
        return ['ok' => true, 'assignee' => $assignee, 'due_by' => $dueBy];
    }

    /** Hand an item back to the queue. */
    public static function release(string $queue, int $itemId, string $by): array
    {
        if (!isset(self::QUEUES[$queue])) return ['ok' => false, 'error' => 'No such queue.'];
        self::ensure();
        $prev = self::owners($queue)[$itemId] ?? null;
        if (!$prev || $prev['assignee'] === '') return ['ok' => true, 'unchanged' => true];
        Database::pdo()->prepare("UPDATE queue_owners SET assignee = '', due_by = '', note = '' WHERE queue = ? AND item_id = ?")->execute([$queue, $itemId]);
        self::audit('release', $queue, $itemId, 'was ' . $prev['assignee'], $by);
        return ['ok' => true];
    }

    /**
     * Every late item across the queues, the latest-due first.
     * @return list<array{queue:string,label:string,id:int,what:string,assignee:string,due_by:string,days_late:int}>
     */
    public static function late(): array
    {
        $out = [];
        $today = strtotime(self::today() . ' UTC');
        foreach (array_keys(self::QUEUES) as $k) {
            try { $rows = self::board($k, '', 'late'); } catch (Throwable $e) { continue; }
            foreach ($rows as $r) {
                $out[] = ['queue' => $k, 'label' => self::QUEUES[$k]['label'], 'id' => $r['id'], 'what' => $r['what'], 'assignee' => $r['assignee'],
                          'due_by' => $r['due_by'], 'days_late' => (int) floor(($today - (int) strtotime($r['due_by'] . ' UTC')) / 86400)];
            }
        }
        usort($out, static fn($a, $b) => $b['days_late'] <=> $a['days_late'] ?: strcmp($a['queue'], $b['queue']) ?: $a['id'] <=> $b['id']);
        return $out;
    }

    /** One line naming a late item, for the daily list. */
    public static function line(array $r): string
    {
        return $r['label'] . ' #' . $r['id'] . ' — ' . ($r['what'] !== '' ? mb_substr($r['what'], 0, 70) . ' — ' : '')
             . ($r['assignee'] !== '' ? $r['assignee'] : 'nobody owns it') . ', ' . $r['days_late'] . ' day' . ($r['days_late'] === 1 ? '' : 's') . ' late';
    }

    /**
     * Items late by ESCALATE_DAYS or more and not yet escalated go to every
     * Super Admin in one message. Each item is escalated once (until it is
     * given to somebody again). Returns how many items were escalated.
     */
    public static function escalate(): int
    {
        $due = array_values(array_filter(self::late(), static fn($r) => $r['days_late'] >= self::ESCALATE_DAYS));
        if (!$due) return 0;
        self::ensure();
        $pdo = Database::pdo();
        $fresh = [];
        foreach ($due as $r) {
            $st = $pdo->prepare('SELECT escalated_on FROM queue_owners WHERE queue = ? AND item_id = ?');
            $st->execute([$r['queue'], $r['id']]);
            $was = $st->fetchColumn();
            if ($was !== false && (string) $was !== '') continue;
            $fresh[] = $r;
        }
        if (!$fresh) return 0;
        $today = self::today();
        foreach ($fresh as $r) {
            self::upsert($r['queue'], $r['id'], ['escalated_on' => $today]);
        }
        /* A notice holds 600 characters: up to the worst six by name, as many as fit, then how many more. */
        $tail = static fn(int $n): string => $n > 0 ? "\nand " . $n . ' more — see Studio → Overview, filter Late.' : '';
        $lines = [];
        foreach (array_slice($fresh, 0, 6) as $i => $r) {
            $try = array_merge($lines, [self::line($r)]);
            if ($lines && mb_strlen(implode("\n", $try) . $tail(count($fresh) - count($try))) > 600) break;
            $lines = $try;
        }
        $body = implode("\n", $lines) . $tail(count($fresh) - count($lines));
        foreach (self::superadminIds() as $uid) {
            try { Notifications::push($uid, 'reminder', count($fresh) . ' queue item' . (count($fresh) === 1 ? '' : 's') . ' ' . self::ESCALATE_DAYS . '+ days late', $body, '/admin/#overview', 'queue-escalate:' . $today); }
            catch (Throwable $e) { error_log('[queue-owners] escalate: ' . $e->getMessage()); }
        }
        if (class_exists('AdminAudit')) {
            try { AdminAudit::log('queues', 'escalate', count($fresh) . ' items', mb_substr(implode('; ', array_map(static fn($r) => $r['queue'] . '#' . $r['id'], $fresh)), 0, 590), null, 'system'); } catch (Throwable $e) {}
        }
        return count($fresh);
    }

    /** One row per item: update it if there, else add it. Portable (SQLite, MySQL, Postgres). */
    private static function upsert(string $queue, int $itemId, array $set): void
    {
        $pdo = Database::pdo();
        $cols = array_keys($set);
        $up = $pdo->prepare('UPDATE queue_owners SET ' . implode(', ', array_map(static fn($c) => $c . ' = ?', $cols)) . ' WHERE queue = ? AND item_id = ?');
        $up->execute([...array_values($set), $queue, $itemId]);
        if ($up->rowCount() > 0) return;
        $chk = $pdo->prepare('SELECT COUNT(*) FROM queue_owners WHERE queue = ? AND item_id = ?');
        $chk->execute([$queue, $itemId]);
        if ((int) $chk->fetchColumn() > 0) return;   // there, and already holding these values
        $pdo->prepare('INSERT INTO queue_owners (queue, item_id, ' . implode(', ', $cols) . ') VALUES (?, ?' . str_repeat(', ?', count($cols)) . ')')
            ->execute([$queue, $itemId, ...array_values($set)]);
    }

    /** Studio admins an item can be given to. */
    public static function assignable(): array
    {
        if (!class_exists('AdminRoles')) return [];
        return array_values(array_map(static fn($r) => ['email' => strtolower((string) $r['email']), 'role' => (string) $r['role']],
            array_filter(AdminRoles::list(), static fn($r) => !empty($r['valid']) && (string) $r['role'] !== 'auditor')));
    }

    private static function superadminIds(): array
    {
        try { return array_map('intval', (class_exists('StaffContacts') ? StaffContacts::superadminIds() : []) ?: []); }
        catch (Throwable $e) { return []; }
    }

    private static function tell(string $email, string $title, string $body): void
    {
        if (!class_exists('Notifications')) return;
        try {
            $st = Database::pdo()->prepare('SELECT id FROM lms_users WHERE lower(email) = ?');
            $st->execute([strtolower($email)]);
            $uid = (int) $st->fetchColumn();
            if ($uid > 0) Notifications::push($uid, 'reminder', $title, $body, '/admin/#overview');
        } catch (Throwable $e) { error_log('[queue-owners] tell: ' . $e->getMessage()); }
    }

    private static function audit(string $action, string $queue, int $id, string $detail, string $by): void
    {
        if (!class_exists('AdminAudit')) return;
        try { AdminAudit::log('queues', $action, $queue . '#' . $id, mb_substr($detail, 0, 300), null, $by); } catch (Throwable $e) {}
    }
}
